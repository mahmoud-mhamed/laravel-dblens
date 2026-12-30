<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\QueryRunner;

/* Read-only mode against a real MySQL / MariaDB / PostgreSQL server; see useServer(). */
beforeEach(function () {
    $this->conn = useServer();
    config(['dblens.read_only' => true]);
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
        ? 'CREATE FUNCTION dblens_ro_wipe() RETURNS bigint LANGUAGE sql AS $$ DELETE FROM dblens_ro_posts RETURNING id $$'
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

it('has the database refuse a write the text check cannot see', function (string $sql) {
    if (str_starts_with($sql, 'EXPLAIN ANALYZE') && str_contains($this->conn->scalar('SELECT VERSION()'), 'MariaDB')) $this->markTestSkipped('MariaDB spells it ANALYZE, which is refused.');
    $session = fn () => $this->conn->scalar($this->pgsql ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()');
    $before = $session();
    expect(fn () => app(QueryRunner::class)->runRaw('server', $sql))->toThrow(QueryException::class, $this->pgsql ? 'read-only transaction' : 'READ ONLY transaction');
    expect($this->conn->table('dblens_ro_posts')->count())->toBe(2);
    // Laravel takes the refusal for a lost connection, and would run it again on a new one.
    expect($session())->toBe($before);
})->with(['SELECT dblens_ro_wipe()', 'EXPLAIN ANALYZE SELECT dblens_ro_wipe()']);

it('reads from the replica of a split connection, and leaves both ends as they were', function () {
    $config = $this->conn->getConfig();
    $host = ['host' => $config['host']];
    config(['database.connections.split' => ['read' => $host, 'write' => $host, 'sticky' => true] + Illuminate\Support\Arr::except($config, ['url', 'name', 'host'])]);
    $split = DB::connection('split');
    $id = $this->pgsql ? 'pg_backend_pid()' : 'CONNECTION_ID()';
    $ids = fn () => [$split->selectOne("SELECT {$id} AS id")->id, $split->selectOne("SELECT {$id} AS id", [], false)->id];
    [$read, $write] = $before = $ids();
    expect($read)->not->toBe($write);

    expect(app(QueryRunner::class)->runRaw('split', "SELECT {$id} AS id")['rows'][0]['id'])->toBe($read);
    expect(fn () => app(QueryRunner::class)->runRaw('split', 'SELECT dblens_ro_wipe()'))->toThrow(QueryException::class);
    expect($ids())->toBe($before)->and($split->transactionLevel())->toBe(0);
    expect($split->table('dblens_ro_posts')->insert(['title' => 'c']))->toBeTrue();
    expect($this->conn->table('dblens_ro_posts')->count())->toBe(3);
    DB::purge('split');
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

it('never loads more than max_rows of a big result', function (string $limit) {
    config(['dblens.sql_editor.max_rows' => 100]);
    // 4^9 = 262,144 rows of 200 bytes.
    $digits = '(SELECT 1 AS d UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4)';
    $sql = "SELECT repeat('x', 200) AS v FROM " . implode(', ', array_map(fn ($i) => "{$digits} t{$i}", range(1, 9))) . $limit;

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $result = app(QueryRunner::class)->runRaw('server', $sql);

    expect($result['rows'])->toHaveCount(100);
    expect($result['truncated'])->toBeTrue();
    expect(memory_get_peak_usage() - $before)->toBeLessThan(2 * 1024 * 1024);
})->with(['no LIMIT' => '', 'a LIMIT of its own' => ' LIMIT 1000000']);

it('cancels a read at timeout_seconds', function () {
    config(['dblens.sql_editor.timeout_seconds' => 1]);
    $rows = '(SELECT 1 AS d' . str_repeat(' UNION ALL SELECT 1', 40) . ')';
    $sql = 'SELECT COUNT(*) FROM ' . implode(', ', array_map(fn ($i) => "{$rows} t{$i}", range(1, 8)));

    $start = microtime(true);
    expect(fn () => app(QueryRunner::class)->runRaw('server', $sql))->toThrow(PDOException::class);
    // Generous, for a busy machine. Left alone it would run for hours.
    expect(microtime(true) - $start)->toBeLessThan(20);
});

it('restores the connection settings it changes', function (string $sql) {
    $settings = fn () => $this->pgsql
        ? $this->conn->select("SELECT current_setting('statement_timeout') AS t, current_setting('transaction_read_only') AS r")
        : [
            $this->conn->select("SHOW SESSION VARIABLES WHERE Variable_name IN ('sql_select_limit', 'max_execution_time', 'max_statement_time', 'transaction_read_only')"),
            $this->conn->getPdo()->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY),
        ];
    $this->conn->statement($this->pgsql ? "SET statement_timeout = '7s'" : 'SET SESSION sql_select_limit = 5000');
    $before = $settings();

    config(['dblens.sql_editor.max_rows' => 1]);
    try { app(QueryRunner::class)->runRaw('server', $sql); } catch (PDOException) {}

    expect($settings())->toEqual($before);
})->with(['SELECT * FROM dblens_ro_posts', 'SELECT * FROM no_such_table', 'SELECT dblens_ro_wipe()']);

it('exports a table without loading it, and imports the full dump back', function () {
    config(['dblens.read_only' => false]);
    Illuminate\Support\Facades\Gate::define('viewDbLens', fn ($user = null) => true);
    // Sorts first and references dblens_ro_posts, so table order alone can't restore it.
    Schema::connection('server')->dropIfExists('dblens_ro_child');
    Schema::connection('server')->create('dblens_ro_child', function ($t) {
        $t->id();
        $t->foreignId('post_id')->constrained('dblens_ro_posts');
        $t->text('body');
    });

    try {
        $this->conn->table('dblens_ro_child')->insert(array_fill(0, 2000, ['post_id' => 1, 'body' => str_repeat("é'\\;\n", 1000) . '\\']));
        $before = $this->conn->selectOne('SELECT COUNT(*) AS c, MIN(body) AS lo, MAX(body) AS hi FROM dblens_ro_child');

        // The table holds 12 MB. A first, small export loads the classes involved.
        foreach (['dblens_ro_posts', 'dblens_ro_child'] as $table) {
            memory_reset_peak_usage();
            $usage = memory_get_usage();
            ob_start(fn () => '', 4096); // Discard the output instead of collecting it.
            $this->get("/dblens/server/t/{$table}/export?format=json")->baseResponse->sendContent();
            ob_end_clean();
        }
        if (! $this->pgsql) expect(memory_get_peak_usage() - $usage)->toBeLessThan(2 * 1024 * 1024);

        $dump = Illuminate\Http\UploadedFile::fake()->createWithContent('dump.sql', $this->get('/dblens/server/export')->streamedContent());
        if ($this->pgsql) return; // Its dumps hold data only, so there is nothing to restore into.

        Schema::connection('server')->disableForeignKeyConstraints();
        Schema::connection('server')->drop('dblens_ro_child');
        Schema::connection('server')->drop('dblens_ro_posts');
        Schema::connection('server')->enableForeignKeyConstraints();

        $this->post('/dblens/server/import', ['sql_file' => $dump]);
        expect(session('dblens.error'))->toBeNull();
        expect($this->conn->selectOne('SELECT COUNT(*) AS c, MIN(body) AS lo, MAX(body) AS hi FROM dblens_ro_child'))->toEqual($before);
        expect($this->conn->selectOne('SELECT @@SESSION.foreign_key_checks AS v')->v)->toBe(1);
    } finally {
        Schema::connection('server')->dropIfExists('dblens_ro_child');
    }
});
