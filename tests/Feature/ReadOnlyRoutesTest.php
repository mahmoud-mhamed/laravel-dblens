<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\RowEditor;
use MahmoudMhamed\DbLens\Services\TableEditor;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    Schema::connection('sqlite')->create('widgets', function ($t) {
        $t->id();
        $t->string('name');
        $t->timestamp('deleted_at')->nullable();
    });
    DB::connection('sqlite')->table('widgets')->insert([['name' => 'a'], ['name' => 'b']]);
    // Everything else is switched on, so only read_only can be what refuses.
    config([
        'dblens.read_only' => true,
        'dblens.allow_truncate' => true,
        'dblens.allow_drop_table' => true,
        'dblens.sql_editor.allow_writes' => true,
    ]);
});

afterEach(fn () => Schema::connection('sqlite')->dropIfExists('widgets'));

function widgets(): array
{
    return DB::connection('sqlite')->table('widgets')->get()->map(fn ($r) => (array) $r)->all();
}

it('refuses every row and table write route in read-only mode', function (string $method, string $uri, array $data) {
    $before = widgets();

    $this->call($method, "/dblens/sqlite/t/widgets{$uri}", $data + ['confirm' => 1])->assertForbidden();

    expect(widgets())->toBe($before);
})->with([
    'store' => ['POST', '/create', ['row' => ['name' => 'c']]],
    'update' => ['PUT', '/r/1', ['row' => ['name' => 'c']]],
    'update cell' => ['PATCH', '/cell', ['row_key' => '1', 'column' => 'name', 'value' => 'c']],
    'destroy' => ['DELETE', '/r/1', []],
    'duplicate' => ['POST', '/r/1/duplicate', []],
    'bulk update' => ['POST', '/bulk-update', ['keys' => ['1'], 'column' => 'name', 'value' => 'c']],
    'bulk delete' => ['POST', '/bulk-delete', ['keys' => ['1']]],
    'bulk soft delete' => ['POST', '/bulk-delete', ['keys' => ['1'], 'soft' => 1]],
    'generate' => ['POST', '/generate', ['count' => 1]],
    'delete all' => ['POST', '/delete-all', []],
    'truncate' => ['POST', '/truncate', []],
    'truncate cascade' => ['POST', '/truncate', ['fk_mode' => 'cascade']],
    'drop' => ['DELETE', '', []],
]);

it('refuses the same writes when the services are called directly', function (Closure $write) {
    $before = widgets();

    expect($write)->toThrow(RuntimeException::class, 'DbLens is in read-only mode.');

    expect(widgets())->toBe($before);
})->with([
    'duplicate' => [fn () => app(RowEditor::class)->duplicate('sqlite', 'widgets', ['id' => 1])],
    'bulkUpdate' => [fn () => app(RowEditor::class)->bulkUpdate('sqlite', 'widgets', [['id' => 1]], 'name', 'c')],
    'bulkDelete' => [fn () => app(RowEditor::class)->bulkDelete('sqlite', 'widgets', [['id' => 1]])],
    'bulkSoftDelete' => [fn () => app(RowEditor::class)->bulkSoftDelete('sqlite', 'widgets', [['id' => 1]])],
    'generateFake' => [fn () => app(RowEditor::class)->generateFake('sqlite', 'widgets', 1)],
    'deleteAllRows' => [fn () => app(TableEditor::class)->deleteAllRows('sqlite', 'widgets')],
    'truncate' => [fn () => app(TableEditor::class)->truncate('sqlite', 'widgets')],
]);

it('the SQL editor refuses WITH … DELETE in read-only mode', function () {
    $this->post('/dblens/sqlite/sql', ['sql' => 'WITH x AS (SELECT 1) DELETE FROM widgets'])
        ->assertSessionHas('dblens.sql_error', fn ($e) => str_contains($e, 'write queries are disabled'));

    expect(widgets())->toHaveCount(2);
});

it('sql_editor.enabled = false closes the editor routes and hides the link', function () {
    $this->get('/dblens/sqlite')->assertOk()->assertSee('SQL Editor');
    $this->get('/dblens/sqlite/sql')->assertOk();

    config(['dblens.sql_editor.enabled' => false]);

    $this->get('/dblens/sqlite')->assertOk()->assertDontSee('SQL Editor');
    $this->get('/dblens/sqlite/sql')->assertForbidden();
    $this->post('/dblens/sqlite/sql', ['sql' => 'SELECT 1'])
        ->assertForbidden()
        ->assertSessionMissing('dblens.sql_result');
});
