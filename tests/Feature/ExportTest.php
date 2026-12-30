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

it('writes booleans, binary values and backslashes that read back the same', function () {
    $on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    if ($on === 'server') useServer();
    Schema::connection($on)->dropIfExists('dblens_x_files');
    Schema::connection($on)->create('dblens_x_files', function ($t) { $t->id(); $t->boolean('shared'); $t->binary('body')->nullable(); $t->string('path'); });
    $db = DB::connection($on);
    $body = bytesIn($db, "\x89\0\xff'");
    $db->table('dblens_x_files')->insert(['shared' => false, 'body' => DB::raw($body), 'path' => "C:\\it's\\"]);
    // The form sends an empty field for the second one's body.
    $this->post("/dblens/{$on}/t/dblens_x_files/create", ['row' => ['shared' => '1', 'body' => '', 'path' => '07']])->assertSessionMissing('dblens.error');
    $this->put("/dblens/{$on}/t/dblens_x_files/r/2", ['row' => ['shared' => '1', 'body' => '', 'path' => '007']])->assertSessionMissing('dblens.error');
    $rows = fn () => $db->table('dblens_x_files')->orderBy('id')->get()->map(fn ($r) => MahmoudMhamed\DbLens\Support\Row::from($r))->all();
    $before = $rows();
    try {
        $sql = $this->post("/dblens/{$on}/export-custom", ['format' => 'sql', 'tables_data' => ['dblens_x_files']])->streamedContent();
        $db->table('dblens_x_files')->delete();
        $this->post("/dblens/{$on}/import", ['sql_file' => Illuminate\Http\UploadedFile::fake()->createWithContent('d.sql', $sql)])->assertSessionMissing('dblens.error');
        expect($rows())->toBe($before);

        // The copied INSERT statement, and a copy of the row.
        $url = "/dblens/{$on}/t/dblens_x_files/r/" . rawurlencode(json_encode(['id' => 1]));
        $insert = $this->getJson("{$url}/snippet")->assertOk()->json('sql');
        $db->table('dblens_x_files')->where('id', 1)->delete();
        $db->unprepared($insert);
        expect($rows())->toBe($before);
        if ($db->getDriverName() === 'pgsql') $db->statement("SELECT setval(pg_get_serial_sequence('dblens_x_files', 'id'), 10)");
        $this->post("{$url}/duplicate")->assertSessionMissing('dblens.error');
        expect(array_diff_key($rows()[2], ['id' => 0]))->toBe(array_diff_key($before[0], ['id' => 0]));
    } finally {
        Schema::connection($on)->dropIfExists('dblens_x_files');
    }
});

it('keeps every digit of a float, and shows false as 0', function () {
    $on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    if ($on === 'server') useServer();
    Schema::connection($on)->dropIfExists('dblens_x_points');
    Schema::connection($on)->create('dblens_x_points', function ($t) { $t->id(); $t->double('lat'); $t->boolean('seen')->nullable(); $t->string('name'); });
    $db = DB::connection($on);
    try {
        $exact = '0.1234567890123456';
        $db->statement("INSERT INTO dblens_x_points (lat, seen, name) VALUES ({$exact}, " . ($db->getDriverName() === 'pgsql' ? 'false' : '0') . ", 'a')");
        $stored = $db->table('dblens_x_points')->value('lat');
        $isExact = fn () => expect($db->table('dblens_x_points')->where('id', 1)->value('lat'))->toBe($stored);
        $url = "/dblens/{$on}/t/dblens_x_points";

        // SQL Server prints the same number with one digit more.
        if ($db->getDriverName() === 'sqlsrv') $exact = $stored;
        $this->getJson("{$url}/r/1/values")->assertJsonPath('values.lat', $exact)->assertJsonPath('values.seen', '0');
        $this->get("{$url}/r/1/edit")->assertOk()->assertSee('value="' . $exact . '"', false)->assertSee('<option value="0" selected>', false);
        foreach (['csv', 'json', 'sql'] as $format) expect($this->get("{$url}/export?format={$format}")->streamedContent())->toContain($exact);
        expect($this->getJson("{$url}/r/1/snippet")->json('sql'))->toContain($exact);

        $editor = app(MahmoudMhamed\DbLens\Services\RowEditor::class);
        $journal = app(MahmoudMhamed\DbLens\Services\ChangeJournal::class);
        $editor->update($on, 'dblens_x_points', ['id' => 1], ['lat' => '5']);
        $journal->undo($on, $journal->recent($on)[0]['id']);
        $isExact();
        $editor->delete($on, 'dblens_x_points', ['id' => 1]);
        $journal->undo($on, $journal->recent($on)[0]['id']);
        $isExact();
        $copy = $editor->duplicate($on, 'dblens_x_points', ['id' => 1]);
        expect($db->table('dblens_x_points')->where('id', $copy['id'])->value('lat'))->toBe($stored);
    } finally {
        Schema::connection($on)->dropIfExists('dblens_x_points');
    }
});
