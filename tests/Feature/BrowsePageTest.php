<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Support\CellKind;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    Schema::create('users', function ($t) { $t->id(); $t->string('name'); $t->string('password'); $t->text('bio')->nullable(); $t->bigInteger('big')->nullable(); $t->binary('blob')->nullable(); $t->timestamp('deleted_at')->nullable(); });
    Schema::create('cats', function ($t) { $t->id(); $t->foreignId('user_id')->constrained('users'); });
    Schema::create('loose', fn ($t) => $t->string('note'));
});

it('stays small however many cells it shows', function () {
    $size = function (int $rows) {
        DB::table('users')->delete();
        DB::table('users')->insert(array_map(fn ($i) => ['name' => "User {$i}", 'password' => 'x', 'bio' => 'b', 'big' => $i], range(1, $rows)));

        return strlen($this->get("/dblens/sqlite/t/users?per_page={$rows}")->assertOk()->getContent());
    };
    [$ten, $fifty] = [$size(10), $size(50)];

    // It used to be over 120 KB per row.
    expect(($fifty - $ten) / 40)->toBeLessThan(2000);
    expect($fifty)->toBeLessThan(250 * 1024);
});

it('shows short cells, and gives the full values on request', function () {
    $long = str_repeat('long <b> ', 100);
    DB::table('users')->insert(['name' => '<script>x</script>', 'password' => 'SECRET', 'bio' => $long, 'big' => 9007199254740993, 'blob' => "\xff\x00"]);

    $html = $this->get('/dblens/sqlite/t/users')->assertOk()->getContent();
    expect($html)->toContain('&lt;script&gt;x')->not->toContain('<script>x</script>')->not->toContain($long)->toContain('<i>NULL</i>');

    $this->getJson('/dblens/sqlite/t/users/r/1/values')->assertOk()->assertExactJson([
        'values' => ['id' => '1', 'name' => '<script>x</script>', 'password' => '••••••', 'bio' => $long, 'big' => '9007199254740993', 'blob' => '(binary)', 'deleted_at' => null],
        'binary' => ['blob'],
    ]);
    $this->getJson('/dblens/sqlite/t/users/r/9/values')->assertNotFound();
});

it('links foreign keys, marks deleted rows, and offers edits only where they work', function () {
    DB::table('users')->insert([['name' => 'a', 'password' => 'x', 'deleted_at' => null], ['name' => 'b', 'password' => 'x', 'deleted_at' => '2026-01-01 00:00:00']]);
    DB::table('cats')->insert(['user_id' => 2]);
    DB::table('loose')->insert(['note' => 'n1']);

    preg_match('#href="([^"]+/t/users/r/[^"]+)"#', $this->get('/dblens/sqlite/t/cats')->getContent(), $m);
    $this->get($m[1])->assertOk()->assertViewHas('pk_values', ['id' => 2]);
    $html = $this->get('/dblens/sqlite/t/users')->getContent();
    expect(substr_count($html, 'data-d title='))->toBe(1)->and(substr_count($html, 'data-a="delete"'))->toBe(2);
    // No primary key: a preview, but nothing that needs to find the row again.
    $html = $this->get('/dblens/sqlite/t/loose')->getContent();
    expect($html)->toContain('data-a="preview"')->toContain('n1')->not->toContain('data-a="delete"')->not->toContain('class="v e"');

    config(['dblens.read_only' => true]);
    expect($this->get('/dblens/sqlite/t/users')->getContent())->toContain('data-a="copy"')->not->toContain('data-a="delete"')->not->toContain('class="v e"')->not->toContain('name="keys[]" value');
});

it('reaches rows whose key has special characters', function (string $key) {
    Schema::create('codes', fn ($t) => $t->string('code')->primary());
    DB::table('codes')->insert([['code' => $key], ['code' => 'other']]);

    preg_match_all('#<a class="(?:open|edit)" href="([^"]+)"#', $this->get('/dblens/sqlite/t/codes')->getContent(), $m);
    foreach (array_slice($m[1], $key < 'other' ? 0 : 2, 2) as $url) $this->get($url)->assertOk()->assertViewHas('pk_values', ['code' => $key]);
})->with(['a/b', 'x%2Fy', 'q?#z', 'é ü', '100%', '{"a":1}x', "it's"]);

it('picks an input for each kind of column', function (string $type, string $kind, array $options = []) {
    $column = ['name' => 'c', 'type' => $type, 'nullable' => true];
    expect(CellKind::describe($column, null, null))->toMatchArray(['kind' => $kind, 'options' => $options]);
})->with([
    ['varchar(255)', 'text'], ['longtext', 'textarea'], ['json', 'json'], ['jsonb', 'json'], ['bigint unsigned', 'number'], ['int8', 'number'],
    ['decimal(8,2)', 'number'], ['datetime', 'datetime'], ['timestamptz', 'datetime'], ['date', 'date'], ['point', 'text'], ['interval', 'text'],
    ['tinyint(1)', 'select', [['0', '0'], ['1', '1']]], ['bool', 'select', [['0', '0'], ['1', '1']]],
    ["enum('a','it''s, ok')", 'select', [['a', 'a'], ["it's, ok", "it's, ok"]]],
]);

it('never sends a masked column\'s choices or value', function () {
    expect(CellKind::describe(['name' => 'password', 'type' => "enum('a')", 'nullable' => false], null, null))->toMatchArray(['kind' => 'text', 'masked' => true, 'options' => []]);
});
