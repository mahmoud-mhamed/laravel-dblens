<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use MahmoudMhamed\DbLens\Services\QueryLibrary;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    Schema::create('users', function ($t) { $t->id(); $t->string('email'); });
    Schema::create('secrets', fn ($t) => $t->id());
    $this->run = fn (string $sql) => $this->post('/dblens/sqlite/sql', ['sql' => $sql]);
    $this->library = fn () => app(QueryLibrary::class)->for('sqlite');
});

it('remembers queries, newest first and once each', function () {
    config(['dblens.sql_editor.history' => 3]);
    foreach (['SELECT 1', 'SELECT 2', 'SELECT nope', 'SELECT 1', '  '] as $sql) ($this->run)($sql);

    $history = ($this->library)()['history'];
    expect(array_column($history, 'sql'))->toBe(['SELECT 1', 'SELECT nope', 'SELECT 2']);
    expect($history[1]['error'])->toContain('nope')->and($history[0]['rows'])->toBe(1);
    ($this->run)('SELECT 4');
    expect(array_column(($this->library)()['history'], 'sql'))->toBe(['SELECT 4', 'SELECT 1', 'SELECT nope']);

    $this->get('/dblens/sqlite/sql')->assertOk()->assertSee('data-load-sql="SELECT 4"', false);
    $this->delete('/dblens/sqlite/sql/history')->assertSessionHas('dblens.success');
    expect(($this->library)()['history'])->toBe([]);

    config(['dblens.sql_editor.history' => 0]);
    ($this->run)('SELECT 5');
    expect(($this->library)()['history'])->toBe([]);
});

it('saves, replaces and removes named queries, keeping the text in the editor', function () {
    $save = fn ($name, $sql) => $this->post('/dblens/sqlite/sql/saved', compact('name', 'sql'));
    $save('Beta', 'SELECT 1')->assertRedirect('/dblens/sqlite/sql')->assertSessionHas('dblens.sql', 'SELECT 1');
    $save('alpha', 'SELECT "two"');
    $save('Beta', 'SELECT 3');
    $save('', 'SELECT 4')->assertSessionHas('dblens.error');

    expect(array_column(($this->library)()['saved'], 'sql', 'name'))->toBe(['alpha' => 'SELECT "two"', 'Beta' => 'SELECT 3']);
    $this->delete('/dblens/sqlite/sql/saved/' . ($this->library)()['saved'][0]['id']);
    expect(array_column(($this->library)()['saved'], 'name'))->toBe(['Beta']);
});

it('keeps each user and each database apart, and encrypted', function () {
    $user = fn (int $id) => tap(new User(), fn ($u) => $u->forceFill(['id' => $id]));
    $this->actingAs($user(1))->post('/dblens/sqlite/sql', ['sql' => 'SELECT 111']);
    $this->actingAs($user(2));
    expect(($this->library)()['history'])->toBe([]);

    $this->actingAs($user(1));
    expect(($this->library)()['history'])->toHaveCount(1);
    touch($file = sys_get_temp_dir() . '/dblens-other-' . getmypid() . '.sqlite');
    config(['database.connections.other' => ['database' => $file] + config('database.connections.sqlite')]);
    expect(app(QueryLibrary::class)->for('other')['history'])->toBe([]);
    unlink($file);
    foreach (Storage::disk('local')->allFiles() as $file) expect(Storage::disk('local')->get($file))->not->toContain('111');
});

it('gives the editor the visible tables and columns', function () {
    config(['dblens.hidden_tables' => ['secrets']]);
    $this->getJson('/dblens/sqlite/sql/schema')->assertOk()->assertExactJson(['users' => ['id', 'email']]);
    $this->get('/dblens/sqlite/sql')->assertSee('data-sql-editor="sqlite"', false)->assertSee('assets/sql-editor');
    $this->get('/dblens/assets/sql-editor')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');

    config(['dblens.sql_editor.enabled' => false]);
    $this->getJson('/dblens/sqlite/sql/schema')->assertForbidden();
    $this->post('/dblens/sqlite/sql/saved', ['name' => 'x', 'sql' => 'SELECT 1'])->assertForbidden();
});
