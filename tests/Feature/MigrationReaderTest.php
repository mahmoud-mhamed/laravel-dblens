<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\MigrationReader;
use MahmoudMhamed\DbLens\Services\MigrationSandbox;
use MahmoudMhamed\DbLens\Support\Schema\SchemaDiff;

/* Reading migrations, checked against what the same ones really build on a server. */
beforeEach(function () {
    $this->conn = useServer('mysql|mariadb');
    $this->conn->unprepared('DROP DATABASE IF EXISTS dblens_read');
    $this->conn->unprepared('CREATE DATABASE dblens_read');
    $config = ['database' => 'dblens_read', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'] + $this->conn->getConfig();
    unset($config['url'], $config['name']);
    config(['database.connections.live' => $config]);
    DB::purge('live');

    $this->dir = sys_get_temp_dir() . '/dblens-read-' . uniqid();
    mkdir($this->dir);
    $this->add = function (string $name, string $body) {
        file_put_contents("{$this->dir}/{$name}.php", "<?php\nuse Illuminate\\Support\\Facades\\{DB, Schema};\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {\n{$body}\n    }\n};\n");
        app('migrator')->path($this->dir);
    };
    $this->read = fn () => app(MigrationReader::class)->read('live');
    $this->diff = function (array $options = []) {
        Illuminate\Support\Facades\Artisan::call('dblens:diff', ['connection' => 'live'] + $options);

        return Illuminate\Support\Facades\Artisan::output();
    };
});

afterEach(function () {
    DB::purge('live');
    if (isset($this->conn)) DB::connection('server')->unprepared('DROP DATABASE IF EXISTS dblens_read');
    if (isset($this->dir)) (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->dir);
});

it('reads the same structure that running the migrations builds', function () {
    app('migrator')->path(__DIR__ . '/../Fixtures/migrations');
    $built = app(MigrationSandbox::class)->structure('live');
    $read = ($this->read)();

    expect($read['problems'])->toBe([]);
    expect((new SchemaDiff($built, $read['structure']))->lines())->toBe([]);
    expect(array_keys($read['structure']))->toEqualCanonicalizing(array_keys($built));
    foreach ($built as $table => $t) expect(array_keys($read['structure'][$table]['columns']))->toBe(array_keys($t['columns']));
    expect($read['origins']['customers'])->toBe('2026_01_01_000000_create_shop')
        ->and($read['origins']['customers|column|phone'])->toBe('2026_01_02_000000_change_shop')
        ->and($read['origins']['customers|column|status'])->toBe('2026_01_03_000000_raw_sql');
});

it('changes nothing on the server, and needs no right to', function () {
    ($this->add)('2026_01_01_000000_books', <<<'PHP'
        Schema::create('books', function ($t) { $t->id(); $t->string('title'); });
        DB::table('books')->insertGetId(['title' => 'x']);
        DB::statement('DROP TABLE IF EXISTS precious');
        Schema::connection('server')->dropIfExists('precious');
        DB::transaction(fn () => DB::table('precious')->truncate());
    PHP);
    Schema::connection('live')->create('precious', fn ($t) => $t->id());
    DB::connection('live')->table('precious')->insert(['id' => 1]);
    // A user that may only read, as production may give.
    $this->conn->unprepared("CREATE USER IF NOT EXISTS 'dblens_reader'@'%'; ");
    $this->conn->unprepared("GRANT SELECT ON dblens_read.* TO 'dblens_reader'@'%'");
    config(['database.connections.live.username' => 'dblens_reader', 'database.connections.live.password' => '']);
    DB::purge('live');
    $before = config()->all();
    $manager = app('db');
    $databases = $this->conn->select('SHOW DATABASES');

    $output = ($this->diff)();

    expect($output)->toContain('Read 1 migration(s)')->toContain('books')->toContain('Not from any migration')->toContain('precious');
    expect(DB::connection('live')->table('precious')->count())->toBe(1);
    expect(Schema::connection('live')->hasTable('books'))->toBeFalse();
    expect($this->conn->select('SHOW DATABASES'))->toEqual($databases);
    // Everything is put back as it was.
    expect(app('db'))->toBe($manager)->and(config()->all())->toBe($before)->and(DB::getDefaultConnection())->toBe('sqlite');
    expect(Illuminate\Database\Eloquent\Model::getConnectionResolver())->toBe($manager);
    $this->conn->unprepared("DROP USER 'dblens_reader'@'%'");
});

it('refuses code that still holds the real connection', function () {
    app()->instance('held', DB::connection('live'));
    app()->instance('held.manager', app('db'));
    Schema::connection('live')->create('precious', fn ($t) => $t->id());
    ($this->add)('2026_01_01_000000_open', "app('held')->statement('DROP TABLE precious');");
    ($this->add)('2026_01_02_000000_new', "app('held.manager')->connection('server')->statement('DROP TABLE dblens_read.precious');");
    DB::purge('server');

    $problems = ($this->read)()['problems'];
    expect($problems)->toHaveCount(2);
    foreach ($problems as $problem) expect($problem[0])->toContain('reached for the real database');
    expect(Schema::connection('live')->hasTable('precious'))->toBeTrue();
    // Only while reading.
    app('held')->statement('DROP TABLE precious');
    expect(DB::connection('server')->select('SELECT 1 AS one')[0]->one)->toBe(1);
});

it('puts each difference next to the migration it belongs to', function () {
    ($this->add)('2026_01_01_000000_create_books', "Schema::create('books', function (\$t) { \$t->id(); \$t->string('title'); \$t->string('isbn')->nullable(); });");
    ($this->add)('2026_01_02_000000_add_pages', "Schema::table('books', function (\$t) { \$t->integer('pages')->nullable(); \$t->index('title'); });");
    ($this->add)('2026_01_03_000000_create_shelves', "Schema::create('shelves', fn (\$t) => \$t->id());");
    Schema::connection('live')->create('books', function ($t) { $t->id(); $t->string('title', 100); $t->string('isbn')->nullable(); $t->string('by_hand')->nullable(); });
    Schema::connection('live')->create('migrations', function ($t) { $t->id(); $t->string('migration'); $t->integer('batch'); });
    DB::connection('live')->table('migrations')->insert([['migration' => '2026_01_01_000000_create_books', 'batch' => 1], ['migration' => '2026_01_02_000000_add_pages', 'batch' => 2]]);

    $output = preg_replace('/\s+/', ' ', ($this->diff)());
    expect($output)
        ->toContain('2026_01_01_000000_create_books the database differs from it changed books column title: varchar(255) not null → varchar(100) not null')
        ->toContain('2026_01_02_000000_add_pages the database differs from it missing books column pages int null missing books index books_title_index (title)')
        ->toContain('2026_01_03_000000_create_shelves has not run yet missing shelves table')
        ->toContain('Not from any migration + books column by_hand varchar(255) null');

    // Bringing the database in line leaves nothing to report.
    Schema::connection('live')->table('books', function ($t) { $t->string('title')->change(); $t->integer('pages')->nullable(); $t->index('title'); $t->dropColumn('by_hand'); });
    Schema::connection('live')->create('shelves', fn ($t) => $t->id());
    expect(($this->diff)(['--fail' => true]))->toContain('No differences.');
});

it('knows the default connection\'s migrations when it reads through another user', function () {
    config(['database.connections.writer' => config('database.connections.live'), 'database.default' => 'writer']);
    file_put_contents("{$this->dir}/2026_01_01_000000_named.php", "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    protected \$connection = 'writer';\n    public function up(): void { Illuminate\\Support\\Facades\\Schema::create('named', fn (\$t) => \$t->id()); }\n};\n");
    ($this->add)('2026_01_02_000000_unnamed', "Schema::create('unnamed', fn (\$t) => \$t->id());");

    expect(array_keys(($this->read)()['structure']))->toBe(['named', 'unnamed']);
    config(['database.connections.live.database' => 'dblens_test']);
    expect(array_keys(($this->read)()['structure']))->toBe(['unnamed']);
    config(['database.default' => 'sqlite']);
});

it('says what it could not follow, and goes on with the rest', function () {
    ($this->add)('2026_01_01_000000_needs_a_row', "Schema::create('a', fn (\$t) => \$t->id());\n        \$id = DB::table('users')->where('email', 'x')->firstOrFail()->id;\n        Schema::create('never', fn (\$t) => \$t->id());");
    ($this->add)('2026_01_02_000000_asks_the_server', "if (count(DB::select('SHOW CREATE TABLE a')) === 0) DB::statement('ALTER TABLE a ADD COLUMN i INT, ADD INDEX i (i)');");
    ($this->add)('2026_01_03_000000_wrong_table', "DB::statement('ALTER TABLE missing ADD COLUMN x INT');");
    ($this->add)('2026_01_04_000000_uses_pdo', "echo 'noise'; DB::connection()->getPdo()->exec('DROP TABLE a');");
    ($this->add)('2026_01_04_500000_hides_it', "try { DB::connection()->getPdo()->query('SELECT 1'); } catch (Throwable) {}");
    ($this->add)('2026_01_05_000000_fine', "Schema::create('b', fn (\$t) => \$t->id());");

    $read = ($this->read)();
    expect(array_keys($read['structure']))->toBe(['a', 'b'])->and(array_keys($read['structure']['a']['columns']))->toBe(['id', 'i']);
    expect($read['problems']['2026_01_01_000000_needs_a_row'][0])->toContain('It stopped at line 6');
    expect($read['problems']['2026_01_02_000000_asks_the_server'][0])->toContain('told there is nothing');
    expect($read['problems']['2026_01_03_000000_wrong_table'][0])->toContain("Table [missing] doesn't exist");
    expect($read['problems']['2026_01_04_000000_uses_pdo'][0])->toContain('PDO directly');
    expect($read['problems']['2026_01_04_000000_uses_pdo'])->toHaveCount(1);
    expect($read['problems']['2026_01_04_500000_hides_it'][0])->toContain('PDO directly');
    expect($read['problems'])->not->toHaveKey('2026_01_05_000000_fine');
    expect(($this->diff)())->toContain('5 migration(s) could not be followed')->toContain('--sandbox')->not->toContain('noise');
});

it('answers what a migration asks about the structure', function () {
    ($this->add)('2026_01_01_000000_tables', "Schema::create('a', function (\$t) { \$t->id(); \$t->string('code', 30)->index(); });\n Schema::create('b', function (\$t) { \$t->id(); \$t->foreignId('a_id')->constrained('a')->cascadeOnDelete(); });");
    ($this->add)('2026_01_02_000000_asks', <<<'PHP'
        $keys = DB::select('SELECT CONSTRAINT_NAME AS name, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL', ['b', 'a_id']);
        foreach ($keys as $key) if ($key->REFERENCED_TABLE_NAME === 'a') DB::statement("ALTER TABLE b DROP FOREIGN KEY `{$key->name}`");
        $has = DB::table('information_schema.TABLE_CONSTRAINTS')->where('TABLE_SCHEMA', DB::getDatabaseName())->where('table_name', 'b')->where('CONSTRAINT_TYPE', 'FOREIGN KEY')->exists();
        if (! $has) Schema::table('b', fn ($t) => $t->string('no_key')->nullable());
        if (DB::select("SHOW INDEX FROM `a` WHERE Key_name = 'a_code_index'")) Schema::table('a', fn ($t) => $t->dropIndex('a_code_index'));
        if (! DB::select("SHOW COLUMNS FROM a LIKE 'nope'") && DB::select('DESCRIBE a')[1]->Type === 'varchar(30)') Schema::table('a', fn ($t) => $t->string('asked')->nullable());
        $wait = DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS value')->value;
        if ($wait > 0 && DB::selectOne('SELECT VERSION() AS v')->v && DB::selectOne('SELECT COUNT(*) AS total FROM b')->total === 0) DB::statement('ALTER TABLE a ADD INDEX waited (asked), ALGORITHM=INPLACE, LOCK=NONE');
        // Counts on the error for a key that isn't there.
        try { Schema::table('b', fn ($t) => $t->dropForeign(['a_id'])); } catch (Illuminate\Database\QueryException) { Schema::table('b', fn ($t) => $t->string('caught')->nullable()); }
    PHP);

    $read = ($this->read)();
    expect($read['problems'])->toBe([]);
    expect((new SchemaDiff(app(MigrationSandbox::class)->structure('live'), $read['structure']))->lines())->toBe([]);
    expect(array_keys($read['structure']['b']['columns']))->toBe(['id', 'a_id', 'no_key', 'caught']);
    expect(array_keys($read['structure']['a']['columns']))->toBe(['id', 'code', 'asked'])->and(array_keys($read['structure']['a']['indexes']))->toBe(['index:asked']);
});

it('starts from a squashed schema, and skips the migrations in it', function () {
    ($this->add)('2026_01_01_000000_squashed', "Schema::create('books', fn (\$t) => \$t->id());");
    ($this->add)('2026_01_02_000000_after', "Schema::table('books', fn (\$t) => \$t->string('title')->nullable());");
    if (! is_dir(database_path('schema'))) mkdir(database_path('schema'));
    file_put_contents($dump = database_path('schema/live-schema.sql'), <<<'SQL'
    /*!40101 SET @saved_cs_client     = @@character_set_client */;
    DROP TABLE IF EXISTS `books`;
    /*!50503 SET character_set_client = utf8mb4 */;
    CREATE TABLE `books` (
      `id` bigint unsigned NOT NULL AUTO_INCREMENT,
      `note` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT 'a;b',
      PRIMARY KEY (`id`),
      KEY `books_note_index` (`note`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'2026_01_01_000000_squashed',1);
    SQL);

    try {
        $read = ($this->read)();
        expect($read['problems'])->toBe([])->and($read['count'])->toBe(1);
        expect(array_keys($read['structure']['books']['columns']))->toBe(['id', 'note', 'title']);
        expect($read['origins'])->toMatchArray(['books' => 'the schema dump', 'books|column|title' => '2026_01_02_000000_after']);
    } finally {
        unlink($dump);
    }
});

it('keeps tables of other connections out, and still offers the sandbox', function () {
    file_put_contents("{$this->dir}/2026_01_01_000000_elsewhere.php", "<?php\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    protected \$connection = 'server';\n    public function up(): void { Illuminate\\Support\\Facades\\Schema::create('elsewhere', fn (\$t) => \$t->id()); }\n};\n");
    app('migrator')->path($this->dir);

    expect(($this->read)()['structure'])->toBe([]);
    $this->artisan('dblens:diff', ['connection' => 'live', '--sandbox' => true])
        ->expectsOutputToContain('temporary, empty database')->expectsOutputToContain('elsewhere')->assertExitCode(0);
});
