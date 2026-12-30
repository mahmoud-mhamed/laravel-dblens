<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\IndexAdvisor;
use MahmoudMhamed\DbLens\Services\MigrationStatus;
use MahmoudMhamed\DbLens\Services\ServerMonitor;

beforeEach(fn () => Gate::define('viewDbLens', fn ($user = null) => true));

it('lists migrations that ran, wait, or lost their file', function () {
    $dir = sys_get_temp_dir() . '/dblens-migrations-' . uniqid();
    mkdir($dir);
    foreach (['2026_01_01_000000_one', '2026_01_02_000000_two'] as $name) touch("{$dir}/{$name}.php");
    app('migrator')->path($dir);

    $this->get('/dblens/sqlite/migrations')->assertOk()->assertSee('no migrations table')->assertSee('2026_01_01_000000_one');

    app('migration.repository')->createRepository();
    DB::table('migrations')->insert([['migration' => '2026_01_01_000000_one', 'batch' => 3], ['migration' => '2025_01_01_000000_gone', 'batch' => 1]]);

    $status = collect(app(MigrationStatus::class)->for('sqlite')['migrations'])->keyBy('name');
    expect($status['2026_01_01_000000_one']['batch'])->toBe(3);
    expect($status['2026_01_02_000000_two']['batch'])->toBeNull();
    expect($status['2025_01_01_000000_gone']['path'])->toBeNull();
    $this->get('/dblens/sqlite/migrations')->assertOk()->assertSee('Pending')->assertSee('Ran, file missing');
    expect(DB::getDefaultConnection())->toBe('sqlite');

    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});

it('finds duplicate indexes and tables without a primary key', function () {
    Schema::create('plain', fn ($t) => $t->string('a'));
    Schema::create('orders', function ($t) {
        $t->id();
        $t->integer('a'); $t->integer('b'); $t->integer('c'); $t->integer('d');
        $t->index(['a'], 'prefix_of_ab');
        $t->index(['a', 'b'], 'ab');
        $t->index(['b', 'a'], 'other_order');
        $t->index(['c'], 'c_plain');
        $t->unique(['c'], 'c_unique');
        $t->unique(['d'], 'unique_prefix');
        $t->index(['d', 'a'], 'd_wide');
    });
    DB::statement('CREATE INDEX partial_a ON orders (a) WHERE a > 5');

    $report = app(IndexAdvisor::class)->report('sqlite');

    expect($report['without_primary'])->toBe(['plain']);
    // A unique index is a rule, and a partial one is smaller on purpose: neither is a duplicate.
    expect(array_map(fn ($d) => "{$d['name']} < {$d['covered_by']}", $report['duplicates']))->toEqualCanonicalizing(['prefix_of_ab < ab', 'c_plain < c_unique']);
    expect($report['unused'])->toBeNull();
    $this->get('/dblens/sqlite/index-check')->assertOk()->assertSee('prefix_of_ab')->assertSee('no index usage statistics')->assertDontSee('Structure</a>', false);
});

it('explains what a database without a server cannot show', function () {
    $this->get('/dblens/sqlite/activity')->assertOk()->assertSee('no server process')->assertSee('no query statistics');
    $this->post('/dblens/sqlite/activity/5/stop', ['confirm' => 1])->assertSessionHas('dblens.error');
});

it('refuses to stop queries when it is off, unconfirmed or read-only', function (array $config, array $data, int $status) {
    config($config);
    $this->post('/dblens/sqlite/activity/5/stop', $data)->assertStatus($status);
})->with([
    [['dblens.allow_kill' => false], ['confirm' => 1], 403],
    [['dblens.read_only' => true], ['confirm' => 1], 403],
    [['dblens.abilities.sql' => 'nobody'], ['confirm' => 1], 403],
    [[], [], 422],
]);

it('reports indexes on a real server', function () {
    $conn = useServer('mysql|mariadb|pgsql');
    Schema::connection('server')->dropIfExists('dblens_idx_child');
    Schema::connection('server')->dropIfExists('dblens_idx');
    Schema::connection('server')->create('dblens_idx', function ($t) {
        $t->id();
        $t->integer('a'); $t->integer('b'); $t->text('body');
        $t->index(['a'], 'dblens_dup');
        $t->index(['a', 'b'], 'dblens_ab');
        $t->index(['b'], 'dblens_unread');
        $t->fullText('body', 'dblens_text');
    });
    Schema::connection('server')->create('dblens_idx_child', function ($t) { $t->id(); $t->foreignId('dblens_idx_id')->constrained('dblens_idx'); });
    $conn->table('dblens_idx')->insert(['a' => 1, 'b' => 1, 'body' => 'x']);
    // The server chooses the wider index for this, so force a read of it.
    if ($conn->getDriverName() !== 'pgsql') $conn->select('SELECT a, b FROM dblens_idx FORCE INDEX (dblens_ab) WHERE a = 1');

    try {
        $report = app(IndexAdvisor::class)->report('server');
        expect(array_column($report['duplicates'], 'covered_by', 'name'))->toBe(['dblens_dup' => 'dblens_ab']);
        $unused = array_column($report['unused'], 'name');
        expect($unused)->toContain('dblens_unread')->not->toContain('dblens_text');
        if ($conn->getDriverName() !== 'pgsql') expect($unused)->not->toContain('dblens_ab');
        expect(array_column($report['unused'], 'table'))->not->toContain('dblens_idx_child');
        // PostgreSQL has none until its statistics are reset for the first time.
        if ($conn->getDriverName() !== 'pgsql' || $report['since'] !== null) expect($report['since'])->toMatch('/^\d{4}-/');
        $this->get('/dblens/server/index-check')->assertOk()->assertSee('dblens_unread');
    } finally {
        Schema::connection('server')->drop('dblens_idx_child');
        Schema::connection('server')->drop('dblens_idx');
    }
});

it('lists running and slow queries on a real server, and stops one', function (bool $close) {
    $conn = useServer();
    $sleep = match ($conn->getDriverName()) {
        'pgsql' => "SELECT pg_sleep(20), 'TOKEN-1' AS api_token",
        'sqlsrv' => "DECLARE @t int; WAITFOR DELAY '00:00:20'; SELECT 'TOKEN-1' AS api_token",
        default => "SELECT SLEEP(20), 'TOKEN-1' AS api_token",
    };
    // A second process, so that something is running while this one looks.
    $worker = proc_open([PHP_BINARY, '-r', '$u = parse_url($argv[1]); $d = ltrim($u["path"], "/"); $p = new PDO($u["scheme"] === "sqlsrv" ? "sqlsrv:Server={$u["host"]},{$u["port"]};Database={$d};TrustServerCertificate=1" : str_replace("mariadb", "mysql", $u["scheme"]).":host={$u["host"]};port={$u["port"]};dbname={$d}", $u["user"], $u["pass"] ?? ""); $s = microtime(true); try { $p->query($argv[2])->fetchAll(); } catch (PDOException $e) {} echo round(microtime(true) - $s);', getenv('DBLENS_TEST_DB_URL'), $sleep], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    $monitor = app(ServerMonitor::class);
    $find = fn () => collect($monitor->running('server'))->first(fn ($r) => preg_match('/(sleep\(\?\), |WAITFOR DELAY .*)\? AS api_token/is', (string) $r['query']) === 1);
    for ($i = 0; $i < 50 && ! $find(); $i++) usleep(100000);
    $session = $find();
    expect($session)->not->toBeNull()->and($session['idle'])->toBeFalse();
    $this->get('/dblens/server/activity')->assertOk()->assertSee((string) $session['id'])->assertSee('Stop query')->assertDontSee('TOKEN-1');

    $this->post("/dblens/server/activity/{$session['id']}/stop", ['confirm' => 1, 'close' => (int) $close])->assertSessionHas('dblens.success');
    expect((int) stream_get_contents($pipes[1]))->toBeLessThan(15);
    proc_close($worker);
    // The server takes a moment to forget a session that has ended.
    for ($i = 0; $i < 50 && in_array($session['id'], array_column($monitor->running('server'), 'id'), true); $i++) usleep(100000);
    expect(fn () => $monitor->stop('server', $session['id'], true))->toThrow(RuntimeException::class);

    if (! in_array($conn->getDriverName(), ['pgsql', 'sqlsrv'], true)) {
        $slow = $monitor->slow('server');
        expect($slow)->not->toBeEmpty()->and($slow[0]['total_ms'])->toBeGreaterThan(0);
        expect(array_column($slow, 'total_ms'))->toBe(collect($slow)->pluck('total_ms')->sortDesc()->values()->all());
        expect(collect($slow)->contains(fn ($r) => preg_match('/sleep\W+\?/i', $r['query']) === 1))->toBeTrue();
    }
})->with(['stop the query' => false, 'close the session' => true]);
