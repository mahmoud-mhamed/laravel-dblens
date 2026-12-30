<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\QueryRunner;
use MahmoudMhamed\DbLens\Services\ServerMonitor;

/* What SQL Server does its own way. The other tests run on it as well. */
beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    $this->conn = useServer('sqlsrv');
    $this->clean = fn () => array_map(fn ($t) => Schema::connection('server')->dropIfExists($t), ['dblens_s_lines', 'dblens_s_teams']);
    ($this->clean)();
    Schema::connection('server')->create('dblens_s_teams', function ($t) { $t->id(); $t->string('name'); $t->string('password')->nullable(); $t->foreignId('parent_id')->nullable()->constrained('dblens_s_teams'); });
    Schema::connection('server')->create('dblens_s_lines', function ($t) { $t->id(); $t->foreignId('team_id')->constrained('dblens_s_teams'); $t->string('title'); $t->text('body')->nullable(); $t->decimal('price', 8, 2)->default(0); $t->boolean('paid')->default(false); $t->timestamps(); $t->softDeletes(); });
    $this->conn->table('dblens_s_teams')->insert([['name' => 'أحمر', 'password' => 'PWNED', 'parent_id' => null], ['name' => 'Blue', 'password' => 'PWNED', 'parent_id' => 1]]);
    foreach (array_chunk(range(1, 120), 60) as $ids) $this->conn->table('dblens_s_lines')->insert(array_map(fn ($i) => ['team_id' => $i % 2 + 1, 'title' => "line {$i}", 'price' => $i], $ids));
});

afterEach(function () {
    if (isset($this->conn)) ($this->clean)();
});

it('opens every page', function () {
    $lines = '/t/dblens_s_lines';
    $filter = http_build_query(['filters' => [['column' => 'price', 'op' => '>', 'value' => '100']]]);
    foreach (['', $lines, "{$lines}?page=3&per_page=50", "{$lines}?order_by=price&order_dir=desc", "{$lines}?search=line+11", "{$lines}?{$filter}", "{$lines}/structure", "{$lines}/info", "{$lines}/create", "{$lines}/r/7", "{$lines}/r/7/edit", "{$lines}/r/7/values", "{$lines}/r/7/snippet", "{$lines}/fk-options?column=team_id&q=blu", "{$lines}/export?format=csv", "{$lines}/export?format=json", "{$lines}/export?format=sql", '/t/dblens_s_teams', '/t/dblens_s_teams/tree', '/t/dblens_s_teams/r/1', '/search?q=line', '/sql', '/sql/schema', '/er', '/objects', '/migrations', '/index-check', '/activity', '/changes', '/compare', '/transfers', '/import', '/create-table', '/export'] as $uri) {
        $response = $this->get("/dblens/server{$uri}");
        $body = $response->baseResponse instanceof Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : $response->getContent();
        expect($response->getStatusCode())->toBe(200, $uri . ' ' . ($response->baseResponse->exception ?? null)?->getMessage());
        expect($body)->not->toContain('PWNED')->not->toContain('SQLSTATE');
    }

    $this->get("/dblens/server{$lines}?page=3&per_page=50")->assertSee('line 101')->assertDontSee('line 100<', false);
    $this->get("/dblens/server{$lines}?order_by=price&order_dir=desc&per_page=10")->assertSee('line 120')->assertDontSee('line 110<', false);
    $this->get("/dblens/server{$lines}?{$filter}")->assertSee('20 row(s)');
    $this->get('/dblens/server/t/dblens_s_teams')->assertSee('أحمر');
    $this->getJson("/dblens/server{$lines}/fk-options?column=team_id&q=blu")->assertJsonPath('options.0.label', '2 — Blue')->assertJsonCount(1, 'options');
});

it('reads, but does not write, in the SQL editor', function () {
    config(['dblens.sql_editor.max_rows' => 10]);
    $runner = app(QueryRunner::class);

    $result = $runner->runRaw('server', 'SELECT * FROM dblens_s_lines ORDER BY id');
    expect($result['rows'])->toHaveCount(10)->and($result['truncated'])->toBeTrue();
    foreach (['DELETE FROM dblens_s_lines', 'SELECT 1 DELETE FROM dblens_s_lines', "SELECT 1 EXEC('DELETE FROM dblens_s_lines')", 'SELECT * INTO copy FROM dblens_s_lines'] as $sql) {
        expect(fn () => $runner->runRaw('server', $sql))->toThrow(RuntimeException::class, 'write queries are disabled');
    }

    // Were one to get past the text check, it would be rolled back.
    app(ConnectionManager::class)->driver('server')->readOnly(fn () => $this->conn->delete('DELETE FROM dblens_s_lines'));
    expect($this->conn->table('dblens_s_lines')->count())->toBe(120)->and($this->conn->transactionLevel())->toBe(0);
});

it('cancels a read at timeout_seconds, and sets the limit back', function () {
    config(['dblens.sql_editor.timeout_seconds' => 1]);
    $timeout = fn () => $this->conn->getPdo()->getAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT);
    $before = $timeout();
    $many = 'sys.all_columns a, sys.all_columns b, sys.all_columns c';

    $start = microtime(true);
    expect(fn () => app(QueryRunner::class)->runRaw('server', "SELECT COUNT_BIG(*) AS c FROM {$many} WHERE a.name + b.name + c.name = 'x'"))->toThrow(PDOException::class);
    expect(microtime(true) - $start)->toBeLessThan(20)->and($timeout())->toBe($before);
});

it('lists slow queries and indexes', function () {
    Schema::connection('server')->table('dblens_s_lines', function ($t) { $t->index(['title'], 'dblens_s_one'); $t->index(['title', 'price'], 'dblens_s_two'); });
    $this->conn->select('SELECT title FROM dblens_s_lines WITH (INDEX(dblens_s_two)) WHERE title = ?', ['line 1']);

    $report = app(MahmoudMhamed\DbLens\Services\IndexAdvisor::class)->report('server');
    expect($report['unused_error'])->toBeNull()->and($report['since'])->toMatch('/^\d{4}-/');
    expect(array_column($report['duplicates'], 'covered_by', 'name'))->toBe(['dblens_s_one' => 'dblens_s_two']);
    expect(app(ServerMonitor::class)->slow('server'))->toBeArray();
});
