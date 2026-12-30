<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\QueryRunner;

beforeEach(function () {
    Schema::connection('sqlite')->create('posts', function ($t) {
        $t->id();
        $t->string('title');
        $t->string('body')->nullable();
    });
    DB::connection('sqlite')->table('posts')->insert([
        ['title' => 'first', 'body' => 'hello world'],
        ['title' => 'second', 'body' => 'hello pest'],
        ['title' => 'third', 'body' => null],
    ]);
});

afterEach(fn () => Schema::connection('sqlite')->dropIfExists('posts'));

it('browses rows with pagination', function () {
    $runner = app(QueryRunner::class);
    $result = $runner->browse('sqlite', 'posts', ['per_page' => 2, 'page' => 1]);

    expect($result['total'])->toBe(3);
    expect($result['rows'])->toHaveCount(2);
    expect($result['approximate'])->toBeFalse();
});

it('applies filters via buildWhere', function () {
    $runner = app(QueryRunner::class);
    $result = $runner->browse('sqlite', 'posts', [
        'filters' => [['column' => 'title', 'op' => '=', 'value' => 'first']],
    ]);
    expect($result['total'])->toBe(1);
    expect($result['rows'][0]['title'])->toBe('first');
});

it('search hits text columns', function () {
    $runner = app(QueryRunner::class);
    $result = $runner->browse('sqlite', 'posts', ['search' => 'hello']);
    expect($result['total'])->toBe(2);
});

it('rejects unknown filter columns', function () {
    $runner = app(QueryRunner::class);
    $result = $runner->browse('sqlite', 'posts', [
        'filters' => [['column' => 'nonexistent', 'op' => '=', 'value' => 'x']],
    ]);
    expect($result['total'])->toBe(3);
});

it('EXPLAIN runs without executing the query', function () {
    $runner = app(QueryRunner::class);
    $result = $runner->explain('sqlite', 'SELECT * FROM posts WHERE id = 1');
    expect($result['type'])->toBe('read');
    expect($result['rows'])->not->toBeEmpty();
});

it('refuses writes hidden behind a read keyword', function (string $sql) {
    config(['dblens.read_only' => true]);

    expect(fn () => app(QueryRunner::class)->runRaw('sqlite', $sql))
        ->toThrow(RuntimeException::class, 'DbLens: write queries are disabled.');
    expect(DB::connection('sqlite')->table('posts')->pluck('title')->all())->toBe(['first', 'second', 'third']);
})->with([
    'WITH … DELETE' => 'WITH x AS (SELECT 1) DELETE FROM posts',
    'WITH … UPDATE' => "WITH x AS (SELECT 1) UPDATE posts SET title = 'x'",
    'WITH … INSERT' => "WITH x AS (SELECT 'x') INSERT INTO posts (title) SELECT * FROM x",
    'leading comment' => '/* SELECT */ DELETE FROM posts',
    'PRAGMA write' => 'PRAGMA user_version = 5',
]);

it('refuses the same writes when only allow_writes is off, and runs them when it is on', function () {
    $sql = 'WITH x AS (SELECT 1 AS id) DELETE FROM posts WHERE id IN (SELECT id FROM x)';
    $runner = app(QueryRunner::class);

    config(['dblens.read_only' => false, 'dblens.sql_editor.allow_writes' => false]);
    expect(fn () => $runner->runRaw('sqlite', $sql))->toThrow(RuntimeException::class);

    // read_only wins over allow_writes.
    config(['dblens.read_only' => true, 'dblens.sql_editor.allow_writes' => true]);
    expect(fn () => $runner->runRaw('sqlite', $sql))->toThrow(RuntimeException::class);
    expect(DB::connection('sqlite')->table('posts')->count())->toBe(3);

    config(['dblens.read_only' => false]);
    $runner->runRaw('sqlite', $sql);
    expect(DB::connection('sqlite')->table('posts')->count())->toBe(2);
});

it('still runs ordinary reads in read-only mode', function (string $sql, int $rows) {
    config(['dblens.read_only' => true]);

    $result = app(QueryRunner::class)->runRaw('sqlite', $sql);
    expect($result['type'])->toBe('read');
    expect($result['rows'])->toHaveCount($rows);
})->with([
    ['SELECT * FROM posts', 3],
    ['WITH x AS (SELECT * FROM posts WHERE id < 3) SELECT * FROM x', 2],
    ["SELECT * FROM posts WHERE title <> 'delete; into'", 3],
    ['-- a note' . "\n" . 'SELECT 1', 1],
    ['PRAGMA table_info(posts)', 3],
    ['EXPLAIN QUERY PLAN SELECT * FROM posts', 1],
]);

it('EXPLAIN never executes a write in read-only mode', function () {
    config(['dblens.read_only' => true]);
    $runner = app(QueryRunner::class);

    expect($runner->explain('sqlite', 'DELETE FROM posts WHERE id = 1')['rows'])->not->toBeEmpty();
    expect(fn () => $runner->explain('sqlite', 'SELECT 1; DELETE FROM posts'))->toThrow(RuntimeException::class);
    expect(DB::connection('sqlite')->table('posts')->count())->toBe(3);
});

it('makes the database refuse writes, then restores the connection', function () {
    $driver = app(ConnectionManager::class)->driver('sqlite');
    $conn = $driver->connection();

    expect(fn () => $driver->readOnly(fn () => $conn->delete('DELETE FROM posts')))
        ->toThrow(Illuminate\Database\QueryException::class, 'readonly');
    expect($conn->table('posts')->count())->toBe(3);

    // The host app can write again, even after the failure above.
    expect($conn->delete('DELETE FROM posts WHERE id = 1'))->toBe(1);
});

it('keeps a connection that was already query_only that way', function () {
    $driver = app(ConnectionManager::class)->driver('sqlite');
    $conn = $driver->connection();
    $conn->statement('PRAGMA query_only = 1');

    $driver->readOnly(fn () => $conn->select('SELECT 1'));
    expect($conn->selectOne('PRAGMA query_only')->query_only)->toBe(1);

    $conn->statement('PRAGMA query_only = 0');
});

it('stops reading at max_rows instead of loading the whole result', function (bool $writes) {
    config(['dblens.sql_editor.max_rows' => 100, 'dblens.sql_editor.allow_writes' => $writes]);

    // Never ends, so this only returns if the rows past the limit aren't read.
    $result = app(QueryRunner::class)->runRaw('sqlite', 'WITH RECURSIVE x(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM x) SELECT n FROM x');

    expect($result['rows'])->toHaveCount(100);
    expect($result['truncated'])->toBeTrue();
    // The abandoned query doesn't hold up the next write.
    expect(DB::connection('sqlite')->table('posts')->delete())->toBe(3);
})->with(['read-only' => false, 'writes allowed' => true]);

it('is not truncated at exactly max_rows', function () {
    config(['dblens.sql_editor.max_rows' => 3]);

    $result = app(QueryRunner::class)->runRaw('sqlite', 'SELECT * FROM posts');
    expect($result['rows'])->toHaveCount(3);
    expect($result['truncated'])->toBeFalse();
});
