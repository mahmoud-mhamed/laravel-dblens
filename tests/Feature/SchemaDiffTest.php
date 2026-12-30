<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use MahmoudMhamed\DbLens\Services\MigrationSandbox;
use MahmoudMhamed\DbLens\Services\SchemaSnapshot;
use MahmoudMhamed\DbLens\Support\Schema\MigrationWriter;
use MahmoudMhamed\DbLens\Support\Schema\SchemaDiff;

/* `left` and `right` are two empty databases: SQLite files, or on the server in DBLENS_TEST_DB_URL. */
beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    $this->dir = sys_get_temp_dir() . '/dblens-diff-' . uniqid();
    mkdir("{$this->dir}/migrations", 0755, true);
    $this->server = (bool) getenv('DBLENS_TEST_DB_URL');
    $this->driver = $this->server ? useServer()->getDriverName() : 'sqlite';
    $this->mysql = in_array($this->driver, ['mysql', 'mariadb'], true);
    foreach (['left', 'right'] as $side) {
        if ($this->server) {
            emptyDatabase($side, "dblens_{$side}");
            continue;
        }
        touch("{$this->dir}/{$side}.sqlite");
        config(["database.connections.{$side}" => ['driver' => 'sqlite', 'database' => "{$this->dir}/{$side}.sqlite", 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge($side);
    }
    $this->take = fn (string $side) => app(SchemaSnapshot::class)->take($side);
    // Run one method of a generated migration on a connection.
    $this->migrate = function (string $code, string $method, string $side) {
        file_put_contents($file = "{$this->dir}/" . uniqid() . '.php', $code);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($side);
        try { (require $file)->{$method}(); } finally { DB::setDefaultConnection($default); }
    };
    $this->writer = new MigrationWriter($this->mysql);

    $this->base = function (string $side) {
        Schema::connection($side)->create('zones', function ($t) { $t->increments('id'); $t->string('code', 10)->unique(); });
        // Sorts before `zones`, which it references.
        Schema::connection($side)->create('orders', function ($t) {
            $t->id();
            $t->unsignedInteger('zone_id')->nullable();
            $t->foreign('zone_id')->references('id')->on('zones')->onDelete('set null');
            $t->string('name', 80)->default(DB::raw("'it''s'"));
            $t->string('digits')->default('007');
            $t->decimal('total', 12, 3)->default(0);
            $t->boolean('paid')->default(false);
            $t->enum('state', ['new', 'on hold'])->default('new');
            $t->text('note')->nullable()->comment("the 'note'");
            $t->json('meta')->nullable();
            $t->date('day')->nullable();
            $t->time('at')->nullable();
            $t->double('ratio')->nullable();
            $t->smallInteger('small')->default(-1);
            $t->unsignedTinyInteger('tiny')->nullable();
            $t->char('iso', 2)->nullable();
            $t->longText('long')->nullable();
            $t->binary('blob')->nullable();
            $t->uuid('ref')->nullable();
            $t->timestamp('seen_at')->useCurrent();
            $t->dateTime('ends_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['name', 'total'], 'orders_name_total');
        });
        Schema::connection($side)->create('pairs', function ($t) { $t->integer('a'); $t->string('b', 20); $t->primary(['a', 'b']); });
        Schema::connection($side)->create('codes', function ($t) { $t->string('code', 20)->primary(); });
    };
});

afterEach(function () {
    foreach (['left', 'right'] as $side) {
        DB::purge($side);
        if ($this->server) dropDatabase("dblens_{$side}");
    }
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->dir);
});

it('writes a migration that rebuilds a database exactly, and its reverse', function () {
    ($this->base)('left');
    $left = ($this->take)('left');
    $code = $this->writer->forDiff(new SchemaDiff([], $left));

    ($this->migrate)($code, 'up', 'right');
    expect((new SchemaDiff($left, ($this->take)('right')))->lines())->toBe([]);

    ($this->migrate)($code, 'down', 'right');
    expect(($this->take)('right'))->toBe([]);
});

it('creates tables after the ones they reference, even in a circle', function () {
    Schema::connection('left')->create('z_parent', function ($t) { $t->id(); $t->foreignId('self_id')->nullable()->constrained('z_parent'); });
    Schema::connection('left')->create('a_child', function ($t) { $t->id(); $t->foreignId('z_id')->constrained('z_parent'); });
    $code = $this->writer->forDiff(new SchemaDiff([], ($this->take)('left')));
    expect(strpos($code, "create('z_parent'"))->toBeLessThan(strpos($code, "create('a_child'"))->and($code)->not->toContain('Schema::table');
    ($this->migrate)($code, 'up', 'right');
    expect((new SchemaDiff(($this->take)('left'), ($this->take)('right')))->lines())->toBe([]);
    ($this->migrate)($code, 'down', 'right');
    expect(($this->take)('right'))->toBe([]);

    if (! $this->server) return; // SQLite can't add a key to a table that exists.
    Schema::connection('left')->table('z_parent', fn ($t) => $t->foreignId('child_id')->nullable()->constrained('a_child'));
    $code = $this->writer->forDiff(new SchemaDiff([], ($this->take)('left')));
    ($this->migrate)($code, 'up', 'right');
    expect((new SchemaDiff(($this->take)('left'), ($this->take)('right')))->lines())->toBe([]);
    ($this->migrate)($code, 'down', 'right');
    expect(($this->take)('right'))->toBe([]);
});

it('brings a changed table in line, and leaves removals to you', function () {
    if (! $this->server && version_compare(app()->version(), '12', '<')) $this->markTestSkipped('Laravel 10 and 11 rebuild a SQLite table to change a column, and get the defaults of others wrong.');
    ($this->base)('left');
    ($this->base)('right');
    Schema::connection('right')->table('orders', function ($t) {
        $t->string('phone', 30)->nullable()->after('name');
        $t->string('name', 120)->nullable()->change();
        $t->index(['paid'], 'orders_paid');
    });
    Schema::connection('right')->create('extra', fn ($t) => $t->id());
    Schema::connection('left')->table('orders', fn ($t) => $t->string('old_name')->nullable());
    Schema::connection('left')->create('legacy', fn ($t) => $t->id());

    $before = ($this->take)('left');
    $diff = new SchemaDiff($before, ($this->take)('right'));
    expect(collect($diff->lines())->map(fn ($l) => "{$l[0]} {$l[1]} " . strtok($l[2], ':'))->map(fn ($l) => preg_replace('/ (n?varchar|not|\(paid).*$/', '', $l))->sort()->values()->all())->toBe([
        'added extra table with 1 column(s)',
        'added orders column phone',
        'added orders index orders_paid',
        'changed orders column name',
        'removed legacy table with 1 column(s)',
        'removed orders column old_name',
    ]);

    $code = $this->writer->forDiff($diff);
    expect($code)->toContain("// Schema::dropIfExists('legacy');")->toContain("//     \$table->dropColumn(['old_name']);");
    ($this->migrate)($code, 'up', 'left');
    $left = new SchemaDiff(($this->take)('left'), ($this->take)('right'));
    expect(array_column($left->lines(), 0))->toBe(['removed', 'removed']);

    if ($this->driver === 'sqlsrv') return; // It doesn't narrow a column that is in an index.
    ($this->migrate)($code, 'down', 'left');
    expect((new SchemaDiff($before, ($this->take)('left')))->lines())->toBe([]);
});

it('finds what a database has beyond its migrations in a sandbox, without touching any real database', function () {
    file_put_contents("{$this->dir}/migrations/2026_01_01_000000_create_books.php", <<<'PHP'
    <?php
    return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void {
            Schema::create('books', function ($t) { $t->id(); $t->string('title'); });
            // Names a real connection, which must not be reached.
            Schema::connection('right')->create('escaped', fn ($t) => $t->id());
            DB::table('books')->insert(['title' => 'seeded']);
            dispatch(fn () => throw new Exception('a job ran'));
        }
    };
    PHP);
    app('migrator')->path("{$this->dir}/migrations");
    Schema::connection('left')->create('books', function ($t) { $t->id(); $t->string('title'); $t->integer('pages')->nullable(); });
    Schema::connection('left')->create('escaped', fn ($t) => $t->id());
    DB::connection('left')->table('books')->insert(['title' => 'mine']);
    $config = config('database.connections');
    $databases = fn () => $this->server ? databasesLike('dblens_scratch') : glob(sys_get_temp_dir() . '/dblens_scratch*');

    $this->artisan('dblens:diff', ['connection' => 'left', '--sandbox' => true, '--write' => true, '--path' => "{$this->dir}/out", '--fail' => true])
        ->expectsOutputToContain('column pages')->assertExitCode(1);

    expect(file_get_contents(glob("{$this->dir}/out/*.php")[0]))->toContain("\$table->integer('pages')->nullable()->after('title');");
    expect(config('database.connections'))->toBe($config);
    expect($databases())->toBe([]);
    expect(($this->take)('right'))->toBe([]);
    expect(DB::connection('left')->table('books')->pluck('title')->all())->toBe(['mine']);

    DB::connection('left')->statement('ALTER TABLE books DROP COLUMN pages');
    $this->artisan('dblens:diff', ['connection' => 'left', '--sandbox' => true, '--fail' => true])->expectsOutputToContain('No differences.')->assertExitCode(0);
});

it('cleans up after migrations that fail', function () {
    file_put_contents("{$this->dir}/migrations/2026_01_01_000000_broken.php", "<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { throw new Exception('broken migration'); } };");
    app('migrator')->path("{$this->dir}/migrations");

    expect(fn () => app(MigrationSandbox::class)->structure('left'))->toThrow(Exception::class, 'broken migration');
    expect($this->server ? databasesLike('dblens_scratch') : glob(sys_get_temp_dir() . '/dblens_scratch*'))->toBe([]);
    expect(DB::connection('left')->getDatabaseName())->toBe(config('database.connections.left.database'));
});

it('compares two connections from the page and the console', function () {
    ($this->base)('left');
    Schema::connection('right')->create('secrets', fn ($t) => $t->id());

    $this->get('/dblens/right/compare')->assertOk()->assertSee('dblens:diff right');
    $this->get('/dblens/right/compare?with=left')->assertOk()->assertSee('orders')->assertSee("Schema::create(&#039;orders&#039;", false)->assertSee('secrets')
        ->assertDontSee('Structure</a>', false); // The page isn't about one table.
    Schema::connection('right')->create('notes', function ($t) { $t->id(); $t->foreignId('secret_id')->constrained('secrets'); });
    config(['dblens.hidden_tables' => ['secrets']]);
    $this->get('/dblens/right/compare?with=left')->assertOk()->assertSee('notes')->assertDontSee('secrets');
    $this->get('/dblens/left/compare?with=right')->assertOk()->assertSee('notes')->assertDontSee('&#039;secrets&#039;', false);
    config(['dblens.connections' => ['allowed' => ['right']]]);
    $this->get('/dblens/right/compare?with=left')->assertOk()->assertDontSee('orders');
    config(['dblens.connections' => []]);
    $this->artisan('dblens:diff', ['connection' => 'right', '--with' => 'left'])->expectsOutputToContain('orders')->assertExitCode(0);
});

it('make-migration writes a table that round-trips', function (string $table) {
    ($this->base)('left');
    Schema::connection('right')->create('zones', function ($t) { $t->increments('id'); $t->string('code', 10)->unique(); });
    $this->artisan('dblens:make-migration', ['table' => $table, '--connection' => 'left', '--path' => $this->dir])->assertExitCode(0);

    ($this->migrate)(file_get_contents(glob("{$this->dir}/*_create_{$table}_table.php")[0]), 'up', 'right');
    expect(($this->take)('right')[$table])->toEqual(($this->take)('left')[$table]);
})->with(['orders', 'pairs', 'codes']);

it('changes the type of an auto-increment id both ways', function () {
    Schema::connection('left')->create('items', function ($t) { $t->increments('id'); $t->string('name'); });
    Schema::connection('right')->create('items', function ($t) { $t->id(); $t->string('name'); });
    $left = ($this->take)('left');
    $code = $this->writer->forDiff(new SchemaDiff($left, ($this->take)('right')));
    expect($code)->toContain("\$table->bigIncrements('id')->nullable(false)->change();")->not->toContain('$table->id()');

    ($this->migrate)($code, 'up', 'left');
    expect((new SchemaDiff(($this->take)('left'), ($this->take)('right')))->lines())->toBe([]);
    ($this->migrate)($code, 'down', 'left');
    expect((new SchemaDiff($left, ($this->take)('left')))->lines())->toBe([]);
})->skip(fn () => ! getenv('DBLENS_TEST_DB_URL') || str_starts_with(getenv('DBLENS_TEST_DB_URL'), 'sqlsrv'), 'SQLite has one integer type, and SQL Server does not change a column under its key.');

it('keeps the text of a default that is an expression', function () {
    Schema::connection('left')->create('plans', function ($t) {
        $t->id();
        $t->dateTime('ends_at')->default(DB::raw(match (true) { $this->mysql => '(now() + interval 1 day)', $this->driver === 'pgsql' => "now() + '1 day'::interval", $this->driver === 'sqlsrv' => 'dateadd(day, 1, getdate())', default => "(datetime('now', '+1 day'))" }));
        $t->string('label')->default(DB::raw(match (true) { $this->mysql => "(concat('a b', 'c'))", $this->driver === 'sqlsrv' => "concat('a b', 'c')", default => "('a b' || 'c')" }));
    });
    $left = ($this->take)('left');
    $code = $this->writer->forDiff(new SchemaDiff([], $left));
    expect($code)->toContain('a b');

    ($this->migrate)($code, 'up', 'right');
    expect((new SchemaDiff($left, ($this->take)('right')))->lines())->toBe([]);
    DB::connection('right')->table('plans')->insert(['ends_at' => now()]);
    expect(DB::connection('right')->table('plans')->first()->label)->toBe('a bc');
});
