<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\QueryRunner;

/*
 * Read-only mode against a real MySQL / MariaDB / PostgreSQL server. Skipped
 * unless DBLENS_TEST_DB_URL points at a scratch database, e.g.
 *
 *   DBLENS_TEST_DB_URL=mysql://root@127.0.0.1:3306/dblens_test vendor/bin/pest
 */
beforeEach(function () {
    $url = getenv('DBLENS_TEST_DB_URL');
    if (! $url) $this->markTestSkipped('DBLENS_TEST_DB_URL is not set.');

    config([
        'database.connections.server' => ['url' => $url, 'driver' => strstr($url, ':', true), 'prefix' => ''],
        'dblens.read_only' => true,
    ]);

    $this->conn = DB::connection('server');
    $this->pgsql = $this->conn->getDriverName() === 'pgsql';

    Schema::connection('server')->dropIfExists('dblens_ro_posts');
    Schema::connection('server')->create('dblens_ro_posts', function ($t) {
        $t->id();
        $t->string('title');
    });
    $this->conn->table('dblens_ro_posts')->insert([['title' => 'a'], ['title' => 'b']]);

    // A write no text check can see: SELECT calling a function that deletes.
    $this->conn->unprepared('DROP FUNCTION IF EXISTS dblens_ro_wipe');
    $this->conn->unprepared($this->pgsql
        ? 'CREATE FUNCTION dblens_ro_wipe() RETURNS int LANGUAGE plpgsql AS $$ BEGIN DELETE FROM dblens_ro_posts; RETURN 1; END $$'
        : 'CREATE FUNCTION dblens_ro_wipe() RETURNS int DETERMINISTIC MODIFIES SQL DATA BEGIN DELETE FROM dblens_ro_posts; RETURN 1; END');
});

afterEach(function () {
    if (! isset($this->conn)) return;
    $this->conn->unprepared('DROP FUNCTION IF EXISTS dblens_ro_wipe');
    Schema::connection('server')->dropIfExists('dblens_ro_posts');
});

it('refuses a write behind WITH', function () {
    $runner = app(QueryRunner::class);

    foreach ([
        'WITH x AS (SELECT 1) DELETE FROM dblens_ro_posts',
        "WITH x AS (SELECT 1) UPDATE dblens_ro_posts SET title = 'x'",
        'WITH d AS (DELETE FROM dblens_ro_posts RETURNING *) SELECT * FROM d',
        'SELECT 1; DELETE FROM dblens_ro_posts',
    ] as $sql) {
        expect(fn () => $runner->runRaw('server', $sql))
            ->toThrow(RuntimeException::class, 'DbLens: write queries are disabled.');
    }
    expect($this->conn->table('dblens_ro_posts')->pluck('title')->all())->toBe(['a', 'b']);
});

it('has the database refuse a write the text check cannot see', function () {
    expect(fn () => app(QueryRunner::class)->runRaw('server', 'SELECT dblens_ro_wipe()'))
        ->toThrow(QueryException::class);
    expect($this->conn->table('dblens_ro_posts')->count())->toBe(2);
});

it('leaves the connection writable, with no transaction open', function () {
    $runner = app(QueryRunner::class);
    $runner->runRaw('server', 'SELECT * FROM dblens_ro_posts');
    try { $runner->runRaw('server', 'SELECT dblens_ro_wipe()'); } catch (QueryException) {}

    expect($this->conn->getPdo()->inTransaction())->toBeFalse();
    expect($this->conn->transactionLevel())->toBe(0);
    expect($this->conn->table('dblens_ro_posts')->insert(['title' => 'c']))->toBeTrue();
    expect($this->conn->table('dblens_ro_posts')->count())->toBe(3);
});

it('keeps the host transaction open and intact', function () {
    $runner = app(QueryRunner::class);
    $this->conn->beginTransaction();
    $this->conn->table('dblens_ro_posts')->insert(['title' => 'pending']);

    expect($runner->runRaw('server', 'SELECT * FROM dblens_ro_posts')['rows'])->toHaveCount(3);
    // PostgreSQL refuses this one; MySQL runs it, then the savepoint undoes it.
    try { $runner->runRaw('server', 'SELECT dblens_ro_wipe()'); } catch (QueryException) {}

    expect($this->conn->transactionLevel())->toBe(1);
    $this->conn->table('dblens_ro_posts')->insert(['title' => 'after']);
    $this->conn->commit();
    expect($this->conn->table('dblens_ro_posts')->orderBy('id')->pluck('title')->all())
        ->toBe(['a', 'b', 'pending', 'after']);
});

it('still runs ordinary reads', function () {
    $runner = app(QueryRunner::class);
    $reads = [
        'WITH x AS (SELECT * FROM dblens_ro_posts) SELECT * FROM x',
        "SELECT * FROM dblens_ro_posts WHERE title <> 'delete; into'",
        '/* note */ (SELECT 1) UNION (SELECT 2)',
        'EXPLAIN SELECT * FROM dblens_ro_posts',
        'EXPLAIN DELETE FROM dblens_ro_posts',
        ...($this->pgsql ? ['SHOW server_version'] : ['SHOW TABLES', 'SHOW CREATE TABLE dblens_ro_posts', 'DESC dblens_ro_posts']),
    ];

    foreach ($reads as $sql) {
        expect($runner->runRaw('server', $sql)['rows'])->not->toBeEmpty();
    }
    expect($runner->explain('server', 'DELETE FROM dblens_ro_posts')['rows'])->not->toBeEmpty();
    expect($this->conn->table('dblens_ro_posts')->count())->toBe(2);
});

it('makes the database refuse a plain DELETE', function () {
    $driver = app(ConnectionManager::class)->driver('server');

    expect(fn () => $driver->readOnly(fn () => $this->conn->delete('DELETE FROM dblens_ro_posts')))
        ->toThrow(QueryException::class);
    expect($this->conn->table('dblens_ro_posts')->count())->toBe(2);
});
