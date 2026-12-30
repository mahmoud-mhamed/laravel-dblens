<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\SchemaInspector;

/* The structure pages, with what their own forms offer on each database. */
beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    config(['dblens.allow_drop_table' => true, 'dblens.allow_truncate' => true]);
    $this->on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    if ($this->on === 'server') useServer();
    $this->driver = DB::connection($this->on)->getDriverName();
    $this->clean = fn () => array_map(fn ($t) => Schema::connection($this->on)->dropIfExists($t), ['dblens_c_child', 'dblens_c_made', 'dblens_c_named']);
    ($this->clean)();
    $this->url = "/dblens/{$this->on}";
    $this->do = function (string $method, string $uri, array $data = []) {
        $this->call($method, $this->url . $uri, $data + ['confirm' => 1])->assertSessionHasNoErrors()->assertRedirect();
        expect(session()->pull('dblens.error'))->toBeNull();
    };
    $this->columns = fn (string $table = 'dblens_c_made') => array_column(app(SchemaInspector::class)->columns($this->on, $table), null, 'name');
});

afterEach(fn () => ($this->clean)());

it('creates a table with every type the form offers', function () {
    $page = $this->get("{$this->url}/create-table")->assertOk()->getContent();
    preg_match_all('/<option value="([^"_]+)">/', $page, $m);
    expect(count($m[1]))->toBeGreaterThan(15);
    preg_match("/name: 'id', type: '([^']+)'/", $page, $id);
    preg_match("/name: 'created_at', type: '([^']+)'/", $page, $time);

    $columns = [['name' => 'id', 'type' => $id[1], 'primary' => 1, 'auto_increment' => 1], ['name' => 'created_at', 'type' => $time[1], 'nullable' => 1, 'default' => 'CURRENT_TIMESTAMP']];
    foreach (array_unique($m[1]) as $i => $type) $columns[] = ['name' => "c{$i}", 'type' => html_entity_decode($type), 'nullable' => 1];
    ($this->do)('POST', '/create-table', ['name' => 'dblens_c_made', 'columns' => $columns]);
    expect(($this->columns)())->toHaveCount(count($columns));

    // And each of them can be shown, filled in and saved.
    foreach (['', '/structure', '/info', '/create'] as $uri) $this->get("{$this->url}/t/dblens_c_made{$uri}")->assertOk();
    ($this->do)('POST', '/t/dblens_c_made/generate', ['count' => 20]);
    expect(DB::connection($this->on)->table('dblens_c_made')->whereNotNull('created_at')->count())->toBe(20);
    $this->get("{$this->url}/t/dblens_c_made/r/1/edit")->assertOk();
});

it('adds, renames and drops columns, indexes and keys', function () {
    Schema::connection($this->on)->create('dblens_c_made', function ($t) { $t->id(); $t->string('name', 50); $t->unsignedBigInteger('parent_id')->nullable(); });
    $text = $this->driver === 'sqlsrv' ? 'NVARCHAR(30)' : 'VARCHAR(30)';
    ($this->do)('POST', '/t/dblens_c_made/columns', ['name' => 'note', 'type' => $text, 'default' => "it's", 'nullable' => 1]);
    expect(($this->columns)()['note']['default'])->toBe("it's");
    ($this->do)('POST', '/t/dblens_c_made/columns/note/rename', ['to' => 'remark']);
    expect(($this->columns)())->toHaveKey('remark')->not->toHaveKey('note');
    ($this->do)('POST', '/t/dblens_c_made/indexes', ['name' => 'made_names', 'columns' => ['name', 'remark'], 'unique' => 1]);
    $indexes = array_column(app(SchemaInspector::class)->indexes($this->on, 'dblens_c_made'), null, 'name');
    expect($indexes['made_names'])->toMatchArray(['columns' => ['name', 'remark'], 'unique' => true]);
    ($this->do)('DELETE', '/t/dblens_c_made/indexes/made_names');
    ($this->do)('DELETE', '/t/dblens_c_made/columns/remark');
    expect(array_keys(($this->columns)()))->toBe(['id', 'name', 'parent_id']);

    if ($this->driver !== 'sqlite') {
        ($this->do)('POST', '/t/dblens_c_made/foreign-keys', ['name' => 'made_parent', 'column' => 'parent_id', 'foreign_table' => 'dblens_c_made', 'foreign_column' => 'id']);
        expect(array_column(app(SchemaInspector::class)->foreignKeys($this->on, 'dblens_c_made'), 'foreign_table', 'name'))->toBe(['made_parent' => 'dblens_c_made']);
        ($this->do)('DELETE', '/t/dblens_c_made/fk/made_parent');
    }
    ($this->do)('POST', '/t/dblens_c_made/rename', ['to' => 'dblens_c_named']);
    DB::connection($this->on)->table('dblens_c_named')->insert(['name' => 'x']);
    ($this->do)('POST', '/t/dblens_c_named/truncate');
    expect(DB::connection($this->on)->table('dblens_c_named')->count())->toBe(0);
    ($this->do)('DELETE', '/t/dblens_c_named');
    expect(Schema::connection($this->on)->hasTable('dblens_c_named'))->toBeFalse();
});
