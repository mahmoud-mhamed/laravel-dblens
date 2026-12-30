<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MahmoudMhamed\DbLens\Services\Exporter;
use MahmoudMhamed\DbLens\Services\Importer;

/* A PostgreSQL dump holds the structure too. Fixtures/postgres.sql has one of everything. */
beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    useServer('pgsql');
    emptyDatabase('source', 'dblens_dump');
    emptyDatabase('target', 'dblens_dump2');
    config(['dblens.masked_columns' => []]);
    DB::connection('source')->unprepared(file_get_contents(__DIR__ . '/../Fixtures/postgres.sql'));
    $this->file = tempnam(sys_get_temp_dir(), 'dblens-dump-');
    $this->tables = array_column(DB::connection('source')->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'"), 'tablename');
    $this->dump = function (?array $structure = null, ?array $data = null, string $from = 'source') {
        app(Exporter::class)->writeCustom($this->file, $from, $structure ?? $this->tables, $data ?? $this->tables, 'sql');

        return preg_replace('/^-- (Database|Generated).*\n/m', '', file_get_contents($this->file));
    };
    $this->import = fn (string $into, ?string $sql = null) => app(Importer::class)->importSql($into, $sql === null ? $this->file : tap($this->file, fn ($f) => file_put_contents($f, $sql)));
    // What the catalog says of a database, apart from how the exporter reads it.
    $this->facts = fn (string $on) => collect([
        'columns' => "SELECT table_name, column_name, ordinal_position, udt_name, column_default, is_nullable, is_identity, identity_generation, identity_start, identity_increment, generation_expression, collation_name, character_maximum_length, datetime_precision FROM information_schema.columns WHERE table_schema = 'public' ORDER BY 1, 3",
        'constraints' => "SELECT conrelid::regclass::text AS t, conname, pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conrelid <> 0 AND connamespace = 'public'::regnamespace ORDER BY 1, 2",
        'indexes' => "SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' ORDER BY 1",
        'sequences' => "SELECT sequencename, data_type::text, start_value, increment_by, last_value FROM pg_sequences ORDER BY 1",
        'owners' => "SELECT objid::regclass::text AS s, refobjid::regclass::text AS t, refobjsubid, deptype FROM pg_depend WHERE classid = 'pg_class'::regclass AND deptype IN ('a', 'i') AND objid IN (SELECT seqrelid FROM pg_sequence) ORDER BY 1",
        'views' => "SELECT relname, relkind, pg_get_viewdef(oid) AS d FROM pg_class WHERE relkind IN ('v', 'm') AND relnamespace = 'public'::regnamespace ORDER BY 1",
        'types' => "SELECT t.typname, string_agg(enumlabel, '|' ORDER BY enumsortorder) AS l FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid GROUP BY 1",
        'comments' => 'SELECT objoid::regclass::text AS o, objsubid, description FROM pg_description WHERE classoid = \'pg_class\'::regclass AND objoid IN (SELECT oid FROM pg_class WHERE relnamespace = \'public\'::regnamespace) ORDER BY 1, 2',
        'unlogged' => "SELECT relname FROM pg_class WHERE relpersistence = 'u' ORDER BY 1",
    ] + array_combine($this->tables, array_map(fn ($t) => "SELECT row_to_json(_row)::text AS r FROM \"{$t}\" _row ORDER BY 1", $this->tables)))->map(fn ($sql) => array_map(fn ($r) => (array) $r, DB::connection($on)->select($sql)))->all();
});

afterEach(function () {
    if (! isset($this->file)) return;
    foreach (['source' => 'dblens_dump', 'target' => 'dblens_dump2'] as $name => $database) {
        DB::purge($name);
        dropDatabase($database);
    }
    unlink($this->file);
});

it('restores into an empty database, and over the one it came from', function () {
    $facts = ($this->facts)('source');
    expect($facts['constraints'])->not->toBeEmpty()->and($facts['sequences'])->not->toBeEmpty();
    $dump = ($this->dump)();

    ($this->import)('target');
    expect(($this->facts)('target'))->toEqual($facts);
    ($this->import)('source');
    expect(($this->facts)('source'))->toEqual($facts);
    expect(($this->dump)(from: 'target'))->toBe($dump);

    // It counts on from where it was: row 3 had been deleted.
    expect(DB::connection('target')->scalar("INSERT INTO \"Users\" (email) VALUES ('n@x.test') RETURNING id"))->toBe(4);
});

it('restores one table under the keys and views that lead to it', function () {
    $facts = ($this->facts)('source');
    ($this->dump)(['Users'], ['Users']);

    ($this->import)('source');
    expect(($this->facts)('source'))->toEqual($facts);

    // Elsewhere, the tables on the other side of those keys may not exist.
    ($this->dump)(['accounts'], []);
    ($this->import)('target');
    expect(DB::connection('target')->table('accounts')->count())->toBe(0);
});

it('writes data alone in an order the foreign keys accept', function () {
    $facts = ($this->facts)('source');
    $tables = array_values(array_diff($this->tables, ['circle_a', 'circle_b']));
    ($this->dump)([], $tables);
    DB::connection('source')->unprepared('TRUNCATE ' . implode(', ', array_map(fn ($t) => "\"{$t}\"", $tables)) . ' RESTART IDENTITY');

    ($this->import)('source');
    expect(($this->facts)('source'))->toEqual($facts);
});

it('undoes all of an import that fails', function () {
    ($this->import)('target', "CREATE TABLE kept (id int); INSERT INTO kept VALUES (1);");
    expect(fn () => ($this->import)('target', 'DROP TABLE kept; CREATE TABLE new_one (id int); SELECT * FROM nope;'))->toThrow(Exception::class, 'nope');

    expect(array_column(DB::connection('target')->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'"), 'tablename'))->toBe(['kept']);
    expect(DB::connection('target')->table('kept')->count())->toBe(1);
});

it('names no hidden table, and says what it leaves out', function () {
    DB::connection('source')->unprepared('CREATE FUNCTION touch() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END $$; CREATE TRIGGER touch_zz BEFORE UPDATE ON zz FOR EACH ROW EXECUTE FUNCTION touch(); CREATE TABLE logs (id int, day date) PARTITION BY RANGE (day); CREATE TABLE logs_26 PARTITION OF logs FOR VALUES FROM (\'2026-01-01\') TO (\'2027-01-01\')');
    config(['dblens.hidden_tables' => ['accounts', 'a_child']]);

    $dump = ($this->dump)([...$this->tables, 'logs_26'], ['zz', 'Users']);
    expect($dump)->toContain('CREATE TABLE "Users"')->not->toContain('accounts')->not->toContain('a_child');
    expect($dump)->toContain('-- Triggers are left out: touch_zz')->toContain("logs_26 ─────────\n-- Its structure is left out.");
});

it('opens a table with capital letters', function () {
    foreach (['', '/structure', '/info', '/r/1', '/r/1/edit', '/create', '/export?format=sql'] as $page) {
        $this->get("/dblens/source/t/Users{$page}")->assertOk();
    }
    $this->post('/dblens/source/import', ['sql_file' => UploadedFile::fake()->createWithContent('a.sql', "UPDATE \"Users\" SET name = 'x;y' WHERE id = 1")])->assertSessionHas('dblens.success');
    expect(DB::connection('source')->table('Users')->find(1)->name)->toBe('x;y');
});

it('undoes a delete from a table that hands out its own numbers', function () {
    $facts = ($this->facts)('source')['accounts'];
    app(MahmoudMhamed\DbLens\Services\RowEditor::class)->delete('source', 'accounts', ['id' => 1]);
    $journal = app(MahmoudMhamed\DbLens\Services\ChangeJournal::class);
    $journal->undo('source', $journal->recent('source')[0]['id']);

    expect(($this->facts)('source')['accounts'])->toEqual($facts);
});
