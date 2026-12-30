<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\RowEditor;
use MahmoudMhamed\DbLens\Services\SchemaInspector;

/* A column the database computes can be read, but never written. */
beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    $this->on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    if ($this->on === 'server') useServer();
    $this->db = DB::connection($this->on);
    Schema::connection($this->on)->dropIfExists('dblens_g_lines');
    Schema::connection($this->on)->create('dblens_g_lines', function ($t) {
        $t->id();
        $t->integer('qty');
        $t->integer('price');
        $this->db->getDriverName() === 'sqlsrv' ? $t->computed('total', 'qty * price') : $t->integer('total')->nullable()->storedAs('qty * price');
        $t->string('note')->nullable();
    });
    $this->db->table('dblens_g_lines')->insert([['qty' => 2, 'price' => 5, 'note' => 'a'], ['qty' => 3, 'price' => 5, 'note' => 'b']]);
    $this->url = "/dblens/{$this->on}/t/dblens_g_lines";
    $this->key = rawurlencode(json_encode(['id' => 1]));
    $this->totals = fn () => $this->db->table('dblens_g_lines')->orderBy('id')->pluck('total')->map(fn ($v) => (int) $v)->all();
});

afterEach(fn () => Schema::connection($this->on)->dropIfExists('dblens_g_lines'));

it('knows and shows them', function () {
    expect(app(SchemaInspector::class)->generatedColumns($this->on, 'dblens_g_lines'))->toBe(['total']);
    $this->get($this->url)->assertOk()->assertSee('total');
    foreach (["{$this->url}/create", "{$this->url}/r/{$this->key}/edit"] as $form) {
        expect($this->get($form)->assertOk()->getContent())->toContain('name="row[qty]"')->not->toContain('name="row[total]"');
    }
});

it('leaves them out of inserts, edits, copies and fake rows', function () {
    $this->put("{$this->url}/r/{$this->key}", ['row' => ['id' => 1, 'qty' => 4, 'price' => 5, 'total' => 10, 'note' => 'a']])->assertSessionMissing('dblens.error');
    $this->post("{$this->url}/create", ['row' => ['qty' => 1, 'price' => 7, 'total' => 99]])->assertSessionMissing('dblens.error');
    $this->post("{$this->url}/r/{$this->key}/duplicate")->assertSessionMissing('dblens.error');
    expect(($this->totals)())->toBe([20, 15, 7, 20]);

    $this->patchJson("{$this->url}/cell", ['row_key' => json_encode(['id' => 1]), 'column' => 'total', 'value' => 1])->assertStatus(422);
    expect(fn () => app(RowEditor::class)->bulkUpdate($this->on, 'dblens_g_lines', [['id' => 1]], 'total', '1'))->toThrow(RuntimeException::class, 'computed');
    app(RowEditor::class)->generateFake($this->on, 'dblens_g_lines', 3);
    expect(($this->totals)())->toHaveCount(7);
});

it('writes a dump and a CSV file that can be imported again', function () {
    $sql = $this->post("/dblens/{$this->on}/export-custom", ['format' => 'sql', 'tables_structure' => ['dblens_g_lines'], 'tables_data' => ['dblens_g_lines']])->assertOk()->streamedContent();
    $csv = $this->get("{$this->url}/export?format=csv")->assertOk()->streamedContent();
    $before = ($this->totals)();

    // PostgreSQL dumps hold data only, so the table stays and has to be emptied.
    $this->db->table('dblens_g_lines')->delete();
    $this->post("/dblens/{$this->on}/import", ['sql_file' => UploadedFile::fake()->createWithContent('d.sql', $sql)])->assertSessionMissing('dblens.error');
    expect(($this->totals)())->toBe($before);

    $this->db->table('dblens_g_lines')->delete();
    $this->post("{$this->url}/import-csv", ['csv_file' => UploadedFile::fake()->createWithContent('d.csv', $csv), 'has_header' => 1, 'delimiter' => ','])->assertSessionMissing('dblens.error');
    expect(($this->totals)())->toBe($before);
});
