<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\QueryRunner;
use MahmoudMhamed\DbLens\Services\RowEditor;
use MahmoudMhamed\DbLens\Support\Access;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    Schema::create('users', function ($t) { $t->id(); $t->string('name'); });
    Schema::create('secrets', function ($t) { $t->id(); $t->string('name'); $t->foreignId('user_id')->constrained('users'); });
    Schema::create('notes', function ($t) { $t->id(); $t->string('name'); $t->foreignId('secret_id')->nullable()->constrained('secrets'); });
    DB::table('users')->insert(['name' => 'ali']);
    DB::table('secrets')->insert(['name' => 'needle', 'user_id' => 1]);
    DB::table('notes')->insert(['name' => 'n', 'secret_id' => 1]);
});

it('checks one ability per operation', function (string $operation, array $request) {
    [$method, $uri] = $request;
    config(["dblens.abilities.{$operation}" => 'my-ability']);

    // Not defined anywhere: denied rather than ignored.
    $this->call($method, "/dblens/sqlite{$uri}", ['confirm' => 1])->assertForbidden();

    Gate::define('my-ability', fn ($user = null, $connection = null) => $connection === 'sqlite');
    expect($this->call($method, "/dblens/sqlite{$uri}", ['confirm' => 1])->baseResponse->getStatusCode())->not->toBe(403);
})->with([
    ['view', ['GET', '']],
    ['view', ['GET', '/t/users']],
    ['edit', ['GET', '/t/users/create']],
    ['edit', ['POST', '/t/users/r/1/duplicate']],
    ['edit', ['POST', '/t/users/bulk-delete']],
    ['edit', ['GET', '/t/users/import']],
    ['schema', ['GET', '/create-table']],
    ['schema', ['DELETE', '/t/users/columns/name']],
    ['schema', ['GET', '/import']],
    ['edit', ['POST', '/import']],
    ['sql', ['GET', '/sql']],
    ['sql', ['POST', '/sql']],
    ['export', ['GET', '/export']],
    ['export', ['GET', '/t/users/export']],
]);

it('covers every route that writes or exports with an operation', function () {
    $open = collect(app('router')->getRoutes())
        ->filter(fn ($r) => str_starts_with((string) $r->getName(), 'dblens.') && str_contains($r->uri(), '{connection}'))
        ->filter(fn ($r) => array_diff($r->methods(), ['GET', 'HEAD']) !== [])
        ->reject(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && preg_match('/CheckOperation:(edit|schema|sql|export)/', $m)))
        ->map->getName()->values()->all();

    // A viewer may only store diagram layouts, and remove their own background files.
    expect($open)->toBe(['dblens.transfers.destroy', 'dblens.er.view.save', 'dblens.er.view.delete']);
});

it('hides buttons for operations the user may not do', function () {
    config(['dblens.allow_truncate' => true]);
    $this->get('/dblens/sqlite/t/users')->assertSee('+ Insert')->assertSee('Export');

    config(['dblens.abilities' => ['edit' => 'no', 'schema' => 'no', 'export' => 'no', 'sql' => 'no']]);
    $this->get('/dblens/sqlite/t/users')->assertOk()->assertDontSee('+ Insert')->assertDontSee('⬇ Export')->assertDontSee('row.bulk');
    $this->get('/dblens/sqlite')->assertOk()->assertDontSee('SQL Editor')->assertDontSee('+ Create table')->assertDontSee('truncate</button>', false);
    $this->get('/dblens/sqlite/t/users/structure')->assertOk()->assertDontSee('Rename table');
});

it('needs edit and schema to write with SQL', function (string $denied) {
    config(['dblens.sql_editor.allow_writes' => true, "dblens.abilities.{$denied}" => 'no']);

    expect(fn () => app(QueryRunner::class)->runRaw('sqlite', 'DELETE FROM notes'))->toThrow(RuntimeException::class);
    expect(DB::table('notes')->count())->toBe(1);
})->with(['edit', 'schema']);

it('makes one connection stricter without touching the others', function () {
    config(['database.connections.prod' => config('database.connections.sqlite')]);
    config(['dblens.connections' => ['settings' => ['prod' => ['read_only' => true, 'allow_export' => false, 'sql_editor' => ['enabled' => false]]]]]);

    expect(Access::on('prod')->readOnly())->toBeTrue()->and(Access::on('sqlite')->readOnly())->toBeFalse();
    $this->post('/dblens/prod/create-table', ['name' => 'x', 'columns' => [['name' => 'id', 'type' => 'int']]])->assertForbidden();
    $this->get('/dblens/prod/export')->assertForbidden();
    $this->get('/dblens/prod/sql')->assertForbidden();
    $this->get('/dblens/sqlite/sql')->assertOk();
    expect(fn () => app(RowEditor::class)->insert('prod', 'users', ['name' => 'x']))->toThrow(RuntimeException::class, 'read-only');
    app(RowEditor::class)->insert('sqlite', 'users', ['name' => 'x']);
});

it('cannot loosen a global setting for one connection', function () {
    config(['dblens.read_only' => true, 'dblens.allow_drop_table' => false]);
    config(['dblens.connections' => ['settings' => ['sqlite' => ['read_only' => false, 'allow_drop_table' => true]]]]);

    expect(Access::on('sqlite')->readOnly())->toBeTrue()->and(Access::on('sqlite')->flag('allow_drop_table'))->toBeFalse();
});

it('keeps delete-all off by default', function () {
    $this->post('/dblens/sqlite/t/notes/delete-all', ['confirm' => 1])->assertForbidden();
    $this->get('/dblens/sqlite/t/notes')->assertDontSee('delete-all');
    expect(DB::table('notes')->count())->toBe(1);

    config(['dblens.allow_delete_all' => true]);
    $this->post('/dblens/sqlite/t/notes/delete-all', ['confirm' => 1])->assertSessionHas('dblens.success');
    expect(DB::table('notes')->count())->toBe(0);
});

it('leaves hidden tables out of every page', function (array $config) {
    config($config);

    foreach (['', '/t/users', '/t/users/structure', '/t/users/info', '/t/users/r/1', '/t/notes', '/t/notes/r/1', '/t/notes/r/1/edit', '/t/notes/structure', '/er', '/objects', '/search?q=needle'] as $page) {
        $html = $this->get("/dblens/sqlite{$page}")->assertOk()->getContent();
        expect($html)->not->toContain('secrets');
    }
    foreach (['/t/secrets', '/t/secrets/r/1', '/t/secrets/r/1/snippet', '/t/secrets/structure', '/t/secrets/export'] as $page) {
        $this->get("/dblens/sqlite{$page}")->assertNotFound();
    }
    $this->get('/dblens/sqlite/t/notes/fk-options?column=secret_id')->assertStatus(422);
    expect($this->get('/dblens/sqlite/export')->streamedContent())->toContain('"notes"')->not->toContain('INSERT INTO "secrets"');
})->with([
    'everywhere' => [['dblens.hidden_tables' => ['SECR*']]],
    'on this connection' => [['dblens.connections' => ['settings' => ['sqlite' => ['hidden_tables' => ['secrets']]]]]],
]);

it('refuses SQL that names a hidden table', function (string $sql) {
    config(['dblens.hidden_tables' => ['secrets']]);
    $runner = app(QueryRunner::class);

    expect(fn () => $runner->runRaw('sqlite', $sql))->toThrow(RuntimeException::class, 'hidden');
    expect(fn () => $runner->explain('sqlite', $sql))->toThrow(RuntimeException::class, 'hidden');
    expect($runner->runRaw('sqlite', 'SELECT * FROM users')['rows'])->toHaveCount(1);
})->with(['SELECT * FROM secrets', 'SELECT * FROM "SECRETS"', 'SELECT (SELECT name FROM/**/secrets) FROM users']);

it('still cascades a delete through a hidden table', function () {
    config(['dblens.hidden_tables' => ['secrets']]);
    app(RowEditor::class)->delete('sqlite', 'users', ['id' => 1], 'cascade');

    expect(DB::table('secrets')->count())->toBe(0)->and(DB::table('notes')->count())->toBe(0);
});
