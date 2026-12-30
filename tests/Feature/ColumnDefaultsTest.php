<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\QueryRunner;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Support\Schema\ColumnDefault;

/* Every database prints a column's default its own way. */
beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    $this->on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    if ($this->on === 'server') useServer();
    $this->db = DB::connection($this->on);
    $this->driver = $this->db->getDriverName();
    Schema::connection($this->on)->dropIfExists('dblens_defaults');
    Schema::connection($this->on)->create('dblens_defaults', function ($t) {
        $t->id();
        $t->string('text')->default(DB::raw("'it''s \"q\"'"));
        $t->string('looks')->default('now()');
        $t->string('digits', 10)->default('007');
        $t->string('blank', 10)->default('');
        $t->integer('number')->default(-5);
        $t->boolean('off')->default(false);
        $t->decimal('price', 8, 2)->default(1.5);
        $t->string('none')->nullable();
        $t->timestamp('at')->useCurrent();
        $t->json('meta')->nullable();
    });
    $this->columns = function () {
        app(SchemaInspector::class)->flush($this->on);

        return array_column(app(SchemaInspector::class)->columns($this->on, 'dblens_defaults'), null, 'name');
    };
    $this->url = "/dblens/{$this->on}/t/dblens_defaults";
});

afterEach(fn () => Schema::connection($this->on)->dropIfExists('dblens_defaults'));

it('reads the value itself, and knows an expression from text', function () {
    $columns = ($this->columns)();
    $defaults = array_map(fn ($c) => $c['default'] === null ? null : (is_numeric($c['default']) && $c['name'] !== 'digits' ? (float) $c['default'] : $c['default']), $columns);

    expect($defaults)->toMatchArray(['text' => 'it\'s "q"', 'looks' => 'now()', 'digits' => '007', 'blank' => '', 'number' => -5.0, 'price' => 1.5, 'none' => null]);
    expect($defaults['off'])->toBeIn([0.0, 'false']);
    expect(array_keys(array_filter($columns, ColumnDefault::isExpression(...))))->toBe($this->driver === 'pgsql' ? ['id', 'at'] : ['at']);
});

it('offers those values in the form, and the database fills in the rest', function () {
    $page = $this->get("{$this->url}/create")->assertOk()->getContent();
    expect($page)->toContain('value="it&#039;s &quot;q&quot;"')->toContain('value="007"')->toContain('value="now()"')->toContain('<option value="0" selected>')->toContain('empty = <span');

    // What the browser sends for that form, with nothing changed.
    $this->post("{$this->url}/create", ['row' => ['text' => 'it\'s "q"', 'looks' => 'now()', 'digits' => '007', 'blank' => '', 'number' => '-5', 'off' => '0', 'price' => '1.5', 'none' => '', 'at' => '', 'meta' => '']])
        ->assertSessionMissing('dblens.error');
    $row = $this->db->table('dblens_defaults')->first();
    expect([$row->text, $row->looks, $row->digits, $row->blank, (int) $row->number, (int) $row->off, $row->none, $row->meta])->toBe(['it\'s "q"', 'now()', '007', '', -5, 0, null, null]);
    expect(Illuminate\Support\Carbon::parse($row->at)->diffInDays(now(), true))->toBeLessThan(2);
});

it('changes a column without touching the default it already has', function () {
    $before = ($this->columns)();
    foreach (['text', 'looks', 'digits', 'blank', 'number', 'off', 'price', 'none', 'at'] as $name) {
        $c = $before[$name];
        // The structure page's form, with only "nullable" changed.
        $this->put("{$this->url}/columns/{$name}", ['type' => $c['type'], 'default' => $c['default'], 'nullable' => 1, 'comment' => $c['comment']])->assertSessionMissing('dblens.error');
    }
    $after = ($this->columns)();
    expect(array_map(fn ($c) => $c['default'], $after))->toBe(array_map(fn ($c) => $c['default'], $before));
    expect($after['number']['nullable'])->toBeTrue();

    $this->put("{$this->url}/columns/digits", ['type' => $before['digits']['type'], 'default' => '0042', 'nullable' => 1]);
    $this->put("{$this->url}/columns/text", ['type' => $before['text']['type'], 'default' => '', 'nullable' => 1]);
    expect(($this->columns)()['digits']['default'])->toBe('0042')->and(($this->columns)()['text']['default'])->toBeNull();

    // The key goes on counting.
    $this->put("{$this->url}/columns/id", ['type' => $before['id']['type'], 'default' => $before['id']['default']]);
    $this->db->table('dblens_defaults')->insert(['none' => 'x']);
    expect((int) $this->db->table('dblens_defaults')->value('id'))->toBe(1);
})->skip(fn () => ! getenv('DBLENS_TEST_DB_URL'), 'SQLite cannot change a column.');

it('finds text in any kind of column, whatever its case', function () {
    $this->db->table('dblens_defaults')->insert(['none' => 'Needle', 'meta' => '{"k":"needle"}']);

    expect(app(QueryRunner::class)->globalSearch($this->on, 'nEEdle', ['dblens_defaults']))->toHaveKey('dblens_defaults');
    $this->get("{$this->url}?search=NEEDLE")->assertOk()->assertSee('Needle');
    $this->get("{$this->url}?search=nothing-like-it")->assertOk()->assertSee('No rows.');
});
