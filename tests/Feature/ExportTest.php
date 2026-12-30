<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    Schema::create('users', function ($t) { $t->id(); $t->string('name'); $t->string('password'); });
    foreach (['ali', 'omar', 'alia'] as $name) DB::table('users')->insert(['name' => $name, 'password' => 'HASH']);
});

it('exports only the rows the browse page shows', function (array $query, array $names) {
    $page = $this->get('/dblens/sqlite/t/users?' . http_build_query($query))->assertOk()->assertSee('Filtered rows');
    expect(array_column($page->viewData('rows'), 'name'))->toBe($names);

    // Follow the page's own link.
    preg_match_all('/href="([^"]+export[^"]+)"/', $page->getContent(), $m);
    $url = fn (string $format) => html_entity_decode(collect($m[1])->first(fn ($u) => str_contains($u, "format={$format}")));

    expect(array_column(json_decode($this->get($url('json'))->streamedContent(), true), 'name'))->toBe($names);
    expect(substr_count($this->get($url('csv'))->streamedContent(), "\n"))->toBe(count($names) + 1);
    // Restoring a partial dump must not drop the table.
    expect($this->get($url('sql'))->streamedContent())->toContain('INSERT INTO')->not->toContain('DROP TABLE')->not->toContain('CREATE TABLE');
})->with([
    'search' => [['search' => 'ali'], ['ali', 'alia']],
    'filter' => [['filters' => [['column' => 'name', 'op' => '=', 'value' => 'omar', 'enabled' => '1']]], ['omar']],
    'column filter' => [['col_filters' => ['name' => 'lia']], ['alia']],
]);

it('exports the whole table when nothing is filtered', function (string $query) {
    $this->get("/dblens/sqlite/t/users{$query}")->assertDontSee('Filtered rows');

    expect($this->get("/dblens/sqlite/t/users/export{$query}")->streamedContent())->toContain('DROP TABLE')->toContain('omar');
})->with(['', '?filters[0][column]=name&filters[0][op]==&filters[0][value]=ali&filters[0][enabled]=0']);

it('downloads the result of a query', function () {
    config(['dblens.sql_editor.max_rows' => 1]);
    $export = fn (string $sql, string $format) => $this->post('/dblens/sqlite/sql/export', compact('sql', 'format'));

    $csv = $export('SELECT name, password FROM users ORDER BY id', 'csv')->assertDownload();
    expect(file_get_contents($csv->getFile()->getPathname()))->toBe("name,password\nali,••••••\nomar,••••••\nalia,••••••\n");
    $json = $export("SELECT name FROM users WHERE name = 'omar'", 'json')->assertDownload();
    expect(json_decode(file_get_contents($json->getFile()->getPathname()), true))->toBe([['name' => 'omar']]);
    expect(json_decode(file_get_contents($export('SELECT name FROM users WHERE id = 0', 'json')->getFile()->getPathname())))->toBe([]);

    config(['dblens.sql_editor.export_max_rows' => 2]);
    $cut = $export('SELECT id FROM users', 'json');
    expect(json_decode(file_get_contents($cut->getFile()->getPathname())))->toHaveCount(2);
    expect($cut->headers->get('Content-Disposition'))->toContain('-first-2.json');
    array_map('unlink', glob(sys_get_temp_dir() . '/dblens-sql-*'));
});

it('never writes through a query export, and shows its errors in the editor', function (string $sql) {
    config(['dblens.sql_editor.allow_writes' => true]);
    $files = glob(sys_get_temp_dir() . '/dblens-sql-*');

    $this->post('/dblens/sqlite/sql/export', ['sql' => $sql, 'format' => 'csv'])
        ->assertRedirect('/dblens/sqlite/sql')->assertSessionHas('dblens.sql', $sql)->assertSessionHas('dblens.sql_error');
    expect(DB::table('users')->count())->toBe(3);
    expect(glob(sys_get_temp_dir() . '/dblens-sql-*'))->toBe($files);
})->with(['DELETE FROM users', 'WITH x AS (SELECT 1) DELETE FROM users', 'SELECT * FROM missing']);

it('offers the query export only to those who may export', function () {
    $run = fn () => $this->followingRedirects()->post('/dblens/sqlite/sql', ['sql' => 'SELECT 1 AS one']);
    $run()->assertSee('sql/export');

    config(['dblens.allow_export' => false]);
    $run()->assertDontSee('sql/export');
    $this->post('/dblens/sqlite/sql/export', ['sql' => 'SELECT 1'])->assertForbidden();
});
