<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const SECRET = 'HASH-value-1';

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    Schema::connection('sqlite')->create('users', function ($t) {
        $t->id();
        $t->string('name');
        $t->string('password');
        $t->string('API_token')->nullable();
    });
    // Sorts before `users`, which it references.
    Schema::connection('sqlite')->create('cats', function ($t) {
        $t->id();
        $t->text('name');
        $t->foreignId('user_id')->constrained('users');
        $t->foreignId('parent_id')->nullable()->constrained('cats');
    });
    DB::table('users')->insert(['name' => 'ali', 'password' => SECRET, 'API_token' => SECRET]);
    DB::table('cats')->insert(['name' => "{\"a\":\"x\\\"y\"},\n\\", 'user_id' => 1]);
});

/** Every page and file DbLens can produce with a GET request. */
dataset('pages', [
    '', '/t/users', '/t/users?search=ali', '/t/users/structure', '/t/users/info', '/t/users/r/1', '/t/users/r/1/edit',
    '/t/users/r/1/snippet', '/t/users/create', '/t/cats', '/t/cats/r/1', '/t/cats/tree', '/t/cats/fk-options?column=user_id',
    '/search?q=ali', '/er', '/objects', '/sql', '/create-table', '/import', '/t/users/import',
    '/export', '/t/users/export?format=sql', '/t/users/export?format=csv', '/t/users/export?format=json',
]);

function body($response): string
{
    return $response->baseResponse instanceof Symfony\Component\HttpFoundation\StreamedResponse
        ? $response->streamedContent()
        : $response->getContent();
}

it('renders without errors and without masked values', function (string $page) {
    $response = $this->get("/dblens/sqlite{$page}")->assertOk();

    expect(body($response))->not->toBeEmpty()->not->toContain(SECRET);
})->with('pages');

it('masks SQL editor results by column name', function () {
    $this->followingRedirects()
        ->post('/dblens/sqlite/sql', ['sql' => 'SELECT * FROM users'])
        ->assertSee('ali')->assertSee('••••••')->assertDontSee(SECRET);
});

it('cannot be used to guess a masked value', function () {
    $browse = fn (array $query) => $this->get('/dblens/sqlite/t/users?' . http_build_query($query))->assertOk()->viewData('total');

    expect($browse(['search' => 'HASH']))->toBe(0);
    expect($browse(['col_filters' => ['password' => 'HASH']]))->toBe(0);
    expect($browse(['filters' => [['column' => 'password', 'op' => 'LIKE', 'value' => 'HASH%']]]))->toBe(0);
    expect($browse(['filters' => [['column' => 'API_token', 'op' => 'IS NOT NULL']]]))->toBe(1);
    expect($this->get('/dblens/sqlite/search?q=HASH')->viewData('results'))->toBe([]);

    DB::table('users')->insert(['name' => 'omar', 'password' => 'A']);
    $rows = $this->get('/dblens/sqlite/t/users?order_by=password')->viewData('rows');
    expect(array_column($rows, 'name'))->toBe(['ali', 'omar']);
});

it('keeps a masked value the edit form leaves empty, and replaces one it fills in', function () {
    $update = fn (array $row) => $this->put('/dblens/sqlite/t/users/r/1', ['row' => $row])->assertSessionHas('dblens.success');

    $update(['name' => 'sara', 'password' => '', 'API_token' => '••••••']);
    expect((array) DB::table('users')->first())->toMatchArray(['name' => 'sara', 'password' => SECRET, 'API_token' => SECRET]);

    $update(['name' => 'sara', 'password' => Hash::make('new')]);
    expect(Hash::check('new', DB::table('users')->value('password')))->toBeTrue();
});

it('duplicates a row with its real masked value', function () {
    $this->post('/dblens/sqlite/t/users/r/1/duplicate')->assertSessionHas('dblens.success');

    expect(DB::table('users')->pluck('password')->all())->toBe([SECRET, SECRET]);
});

it('exports the data in every format', function () {
    $json = json_decode($this->get('/dblens/sqlite/t/users/export?format=json')->streamedContent(), true);
    expect($json)->toBe([['id' => 1, 'name' => 'ali', 'password' => '••••••', 'API_token' => '••••••']]);

    expect($this->get('/dblens/sqlite/t/users/export?format=csv')->streamedContent())
        ->toBe("id,name,password,API_token\n1,ali,••••••,••••••\n");

    // NOT NULL and nullable columns get a value an INSERT accepts.
    expect($this->get('/dblens/sqlite/t/users/export?format=sql')->streamedContent())
        ->toContain('dblens.mask_exports): password, API_token')
        ->toContain("(1, 'ali', '', NULL)");

    config(['dblens.mask_exports' => false]);
    expect($this->get('/dblens/sqlite/t/users/export?format=sql')->streamedContent())->toContain("'" . SECRET . "'");
    expect($this->get('/dblens/sqlite/t/users/export?format=csv')->streamedContent())->toContain(SECRET);
});

it('exports a selection of tables in every format', function () {
    $export = fn (string $format) => $this->post('/dblens/sqlite/export-custom', [
        'format' => $format, 'tables_structure' => ['users'], 'tables_data' => ['cats', 'users'],
    ])->assertOk()->streamedContent();

    expect($export('sql'))->toContain('CREATE TABLE "users"')->not->toContain('CREATE TABLE "cats"')->toContain('INSERT INTO "cats"');
    expect(array_keys(json_decode($export('json'), true)))->toBe(['cats', 'users']);

    $path = tempnam(sys_get_temp_dir(), 'dblens-test-');
    file_put_contents($path, $export('csv'));
    $zip = new ZipArchive();
    expect($zip->open($path))->toBeTrue();
    expect([$zip->getNameIndex(0), $zip->getNameIndex(1)])->toBe(['cats.csv', 'users.csv']);
    expect($zip->getFromName('users.csv'))->toStartWith('id,name,password');
    $zip->close();
    unlink($path);
    expect(glob(sys_get_temp_dir() . '/dblens-csv-*'))->toBe([]);
});

it('imports its own full SQL dump and CSV files back', function (string $kind) {
    config(['dblens.mask_exports' => false]);
    $before = [DB::table('users')->get()->toArray(), DB::table('cats')->get()->toArray()];

    if ($kind === 'sql') {
        $dump = UploadedFile::fake()->createWithContent('dump.sql', $this->get('/dblens/sqlite/export')->streamedContent());
        DB::table('cats')->update(['name' => 'changed']);
        DB::table('users')->update(['name' => 'changed']);
        $this->post('/dblens/sqlite/import', ['sql_file' => $dump])->assertSessionMissing('dblens.error');
    } else {
        $csv = UploadedFile::fake()->createWithContent('cats.csv', $this->get('/dblens/sqlite/t/cats/export?format=csv')->streamedContent());
        DB::table('cats')->delete();
        // An empty CSV field is '' rather than NULL, so leave that column out.
        $csv = UploadedFile::fake()->createWithContent('cats.csv', str_replace('parent_id', 'unused', $csv->getContent()));
        $this->post('/dblens/sqlite/t/cats/import-csv', ['csv_file' => $csv, 'has_header' => 1])->assertSessionMissing('dblens.error');
    }

    expect([DB::table('users')->get()->toArray(), DB::table('cats')->get()->toArray()])->toEqual($before);
})->with(['sql', 'csv']);

it('serves its own CSS and JS, and loads nothing from another site', function () {
    config(['dblens.viewer.password' => 'pw']);
    $login = $this->get('/dblens/login')->assertOk()->getContent();
    config(['dblens.viewer.password' => null]);
    $page = $this->get('/dblens/sqlite/t/users')->assertOk()->getContent();

    foreach ([$login, $page] as $html) {
        expect($html)->not->toMatch('/<(script|link|img)[^>]+(src|href)="(https?:)?\/\/(?!localhost)/');
    }
    preg_match('/<link rel="stylesheet" href="([^"]+)"/', $page, $css);
    preg_match('/<script defer src="([^"]+)"/', $page, $js);

    // Reachable without passing the password screen, which is styled by them.
    config(['dblens.viewer.password' => 'pw']);
    $this->get($css[1])->assertOk()->assertHeader('Content-Type', 'text/css; charset=UTF-8');
    $this->get($js[1])->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
    $this->get('/dblens/assets/other')->assertNotFound();
});

it('has a rule for every colour class the views use', function () {
    $css = str_replace('\\', '', file_get_contents(__DIR__ . '/../../resources/dist/dblens.css'));
    $views = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../resources/views')) as $file) {
        if ($file->isFile()) $views .= file_get_contents($file);
    }
    preg_match_all('/(?<![\w-])(?:[a-z-]+:)*(?:bg|text|border|ring|accent|divide)-(?:slate|sky|red|amber|emerald|violet|green|white|black)(?:-\d+)?(?:\/\d+)?(?![\w-])/', $views, $m);

    // Run `npm run build` when this fails.
    $missing = array_filter(array_unique($m[0]), fn ($class) => ! str_contains($css, ".{$class}"));
    expect($missing)->toBe([]);
});

it('paginates with its own view, whatever the host app uses', function () {
    Illuminate\Pagination\Paginator::useBootstrapFive();
    DB::table('users')->insert(array_fill(0, 24, ['name' => 'x', 'password' => 'x']));

    $this->get('/dblens/sqlite/t/users?per_page=10&page=2')->assertOk()
        ->assertSee('aria-current="page"', false)->assertSee('rel="next"', false)->assertSee('per_page=10&amp;page=3', false)
        ->assertDontSee('page-item');
});

it('says why a foreign key could not be dropped', function () {
    $this->delete('/dblens/sqlite/t/users/fk/any', ['confirm' => 1])->assertRedirect()->assertSessionHas('dblens.error', fn ($e) => str_contains($e, 'SQLite'));
});

it('keeps wide tables from widening the page on a phone', function () {
    foreach (Symfony\Component\Finder\Finder::create()->files()->in(__DIR__ . '/../../resources/views')->name('*.blade.php') as $view) {
        // The first is inside a popup of fixed width, the second scrolls in a box of its own.
        if (in_array($view->getRelativePathname(), ['table/cell-editor.blade.php', 'table/browse.blade.php'], true)) continue;
        preg_match_all('/^.*\n(?= *<table)/m', $view->getContents(), $before);
        foreach ($before[0] as $line) expect($line)->toMatch('/overflow-(x-|y-)?auto/', $view->getRelativePathname());
    }
    $this->get('/dblens/sqlite')->assertSee('aria-controls="dblens-menu"', false)->assertSee('id="dblens-menu"', false);
});

it('opens the form of a column in the same scope as its button', function () {
    preg_match_all('/<tbody x-data="\{ editing: false.*?<\/tbody>/s', $this->get('/dblens/sqlite/t/users/structure')->getContent(), $bodies);

    expect($bodies[0])->not->toBeEmpty();
    foreach ($bodies[0] as $body) expect($body)->toContain('@click="editing = !editing"')->toContain('x-show="editing"');
});
