<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use MahmoudMhamed\DbLens\Jobs\RunTransfer;
use MahmoudMhamed\DbLens\Services\Importer;
use MahmoudMhamed\DbLens\Services\PrivateStore;
use MahmoudMhamed\DbLens\Services\Transfers;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    config(['queue.default' => 'sync']);
    Schema::create('users', function ($t) { $t->id(); $t->string('name'); $t->string('password')->default(''); });
    DB::table('users')->insert([['name' => 'ali', 'password' => 'SECRET'], ['name' => 'omar', 'password' => 'SECRET']]);
    $this->mine = fn () => $this->getJson('/dblens/sqlite/transfers')->assertOk()->json();
    $this->sql = fn (string $sql) => UploadedFile::fake()->createWithContent('dump.sql', $sql);
});

it('exports in the background and offers the file', function (string $format, string $extension) {
    $this->post('/dblens/sqlite/transfers', ['format' => $format, 'tables_structure' => ['users'], 'tables_data' => ['users']])
        ->assertRedirect('/dblens/sqlite/transfers');

    [$t] = ($this->mine)();
    expect($t)->toMatchArray(['kind' => 'export', 'status' => 'done', 'message' => '2 row(s)'])->and($t)->not->toHaveKey('user');
    $download = $this->get("/dblens/sqlite/transfers/{$t['id']}/download")->assertOk();
    expect($download->headers->get('Content-Disposition'))->toContain(".{$extension}");
    $body = $download->streamedContent();
    expect(strlen($body))->toBe($t['size']);
    if ($format !== 'csv') expect($body)->toContain('omar')->not->toContain('SECRET');

    $this->delete("/dblens/sqlite/transfers/{$t['id']}")->assertSessionHas('dblens.success');
    expect(($this->mine)())->toBe([])->and(Storage::disk('local')->allFiles('dblens/transfers'))->toBe([]);
})->with([['sql', 'sql'], ['json', 'json'], ['csv', 'zip']]);

it('imports in the background', function () {
    $this->post('/dblens/sqlite/import', ['background' => 1, 'sql_file' => ($this->sql)("INSERT INTO users (name) VALUES ('a;b'); INSERT INTO users (name) VALUES ('c')")])
        ->assertRedirect('/dblens/sqlite/transfers');
    $csv = UploadedFile::fake()->createWithContent('u.csv', "7;x\n8;y\n");
    $this->post('/dblens/sqlite/t/users/import-csv', ['background' => 1, 'csv_file' => $csv, 'has_header' => 0, 'delimiter' => ';']);

    expect(array_column(($this->mine)(), 'message'))->toEqualCanonicalizing(['2 statement(s)', '2 row(s)']);
    expect(DB::table('users')->pluck('name')->all())->toBe(['ali', 'omar', 'a;b', 'c', 'x', 'y']);
    expect(collect(Storage::disk('local')->allFiles('dblens/transfers'))->filter(fn ($f) => str_ends_with($f, '/data')))->toBeEmpty();
});

it('shows why one failed, and undoes a data-only import', function () {
    $this->post('/dblens/sqlite/import', ['background' => 1, 'sql_file' => ($this->sql)("INSERT INTO users (name) VALUES ('a'); INSERT INTO nope VALUES (1)")]);

    [$t] = ($this->mine)();
    expect($t['status'])->toBe('failed')->and($t['message'])->toContain('nope');
    expect(DB::table('users')->count())->toBe(2);
    $this->get("/dblens/sqlite/transfers/{$t['id']}/download")->assertNotFound();
});

it('hands the job to the configured queue, and marks one that dies as failed', function () {
    Queue::fake();
    config(['queue.default' => 'database', 'dblens.background.queue' => 'slow']);
    $this->post('/dblens/sqlite/transfers', ['format' => 'sql', 'tables_data' => ['users']]);

    Queue::assertPushedOn('slow', RunTransfer::class, function ($job) {
        expect(($this->mine)()[0]['status'])->toBe('waiting');
        $job->failed(new Exception('timed out'));

        return true;
    });
    expect(($this->mine)()[0])->toMatchArray(['status' => 'failed', 'message' => 'timed out']);
});

it('goes on when the queue hands a running one out again, and notices one that died', function () {
    Queue::fake();
    config(['queue.default' => 'database', 'dblens.background.timeout' => 600]);
    $this->post('/dblens/sqlite/transfers', ['format' => 'sql', 'tables_data' => ['users']]);
    $id = ($this->mine)()[0]['id'];
    $store = app(PrivateStore::class);
    $path = $store->folder('transfers', 'sqlite') . "/{$id}/state";
    $running = ['status' => 'running', 'seen' => now()->getTimestamp()] + $store->get($path);
    $store->put($path, $running);
    $job = new RunTransfer('sqlite', $id);

    $job->failed(new MaxAttemptsExceededException('has been attempted too many times'));
    expect(($this->mine)()[0])->toMatchArray(['status' => 'running', 'stalled' => false])->not->toHaveKey('seen');
    $this->delete("/dblens/sqlite/transfers/{$id}")->assertSessionHas('dblens.error', 'It is still running.');

    $this->travel(5)->minutes();
    expect(($this->mine)()[0])->toMatchArray(['status' => 'running', 'stalled' => true]);
    $this->travel(6)->minutes();
    expect(($this->mine)()[0])->toMatchArray(['status' => 'failed', 'message' => 'The process stopped before it was finished.']);
    $this->travelBack();

    $job->failed(new TimeoutExceededException('has timed out'));
    expect(($this->mine)()[0])->toMatchArray(['status' => 'failed', 'message' => 'has timed out']);

    $store->put($path, $running);
    $this->travel(5)->minutes();
    $this->delete("/dblens/sqlite/transfers/{$id}")->assertSessionHas('dblens.success');
    expect(($this->mine)())->toBe([]);
});

it('leaves no time limit on the queue worker', function () {
    $before = ini_get('max_execution_time');
    (new RunTransfer('sqlite', 'none'))->handle(app(Transfers::class));
    expect(ini_get('max_execution_time'))->toBe($before);
});

it('fails when the disk refuses the file', function () {
    $root = config('filesystems.disks.local.root');
    Queue::fake();
    config(['queue.default' => 'database']);
    $this->post('/dblens/sqlite/transfers', ['format' => 'sql', 'tables_data' => ['users']]);
    $id = ($this->mine)()[0]['id'];

    // A folder where the file should go: the state can be written, the export can't.
    mkdir($root . '/' . app(PrivateStore::class)->folder('transfers', 'sqlite') . "/{$id}/data");
    app(Transfers::class)->run('sqlite', $id);
    expect(($this->mine)()[0])->toMatchArray(['status' => 'failed', 'message' => 'The file could not be written to the storage disk.']);

    mkdir("{$root}/taken");
    expect(fn () => app(PrivateStore::class)->put('taken', []))->toThrow(RuntimeException::class, 'could not write');
});

it('keeps them to their owner, and only for a while', function () {
    $user = fn (int $id) => tap(new User(), fn ($u) => $u->forceFill(['id' => $id]));
    $this->actingAs($user(1))->post('/dblens/sqlite/transfers', ['format' => 'sql', 'tables_data' => ['users']]);
    $id = ($this->mine)()[0]['id'];

    $this->actingAs($user(2));
    expect(($this->mine)())->toBe([]);
    $this->get("/dblens/sqlite/transfers/{$id}/download")->assertNotFound();
    $this->delete("/dblens/sqlite/transfers/{$id}")->assertSessionHas('dblens.error');

    $this->actingAs($user(1));
    expect(($this->mine)())->toHaveCount(1);
    $this->travel(25)->hours();
    expect(($this->mine)())->toBe([])->and(Storage::disk('local')->allFiles('dblens/transfers'))->toBe([]);
});

it('refuses a public disk, a read-only import and a disabled export', function () {
    config(['filesystems.disks.local.visibility' => 'public']);
    $this->post('/dblens/sqlite/transfers', ['format' => 'sql', 'tables_data' => ['users']])->assertSessionHas('dblens.error', fn ($e) => str_contains($e, 'public'));
    config(['filesystems.disks.local.visibility' => null]);

    // Turned on after the upload, before the job ran.
    Queue::fake();
    config(['queue.default' => 'database']);
    $this->post('/dblens/sqlite/import', ['background' => 1, 'sql_file' => ($this->sql)('DELETE FROM users')]);
    config(['dblens.read_only' => true]);
    app(Transfers::class)->run('sqlite', ($this->mine)()[0]['id']);
    expect(($this->mine)()[0])->toMatchArray(['status' => 'failed', 'message' => 'DbLens is in read-only mode.']);
    expect(DB::table('users')->count())->toBe(2);

    config(['dblens.allow_export' => false]);
    $this->post('/dblens/sqlite/transfers', ['format' => 'sql', 'tables_data' => ['users']])->assertForbidden();
});

it('splits a file into the same statements whatever the read size', function (bool $mysql) {
    $importer = new class(app(MahmoudMhamed\DbLens\Services\ConnectionManager::class), app(MahmoudMhamed\DbLens\Services\SchemaInspector::class)) extends Importer {
        public function read(string $path, bool $mysql, int $chunk): array
        {
            $this->chunkBytes = $chunk;

            return iterator_to_array($this->statements($path, $mysql));
        }
    };
    mt_srand(7);
    $path = tempnam(sys_get_temp_dir(), 'dblens-split-');
    $strings = $mysql ? ["'a;b'", "'it\\'s; --'", "'back\\\\'", '"x;\\"y"', '`c;d`', "'dou''ble;'"] : ["'a;b'", "'back\\'", "'dou''ble;'", '"x;y"', "'/* no */ -- no'"];
    $comments = array_merge(["-- a ' comment;\n", "/* a \" * / comment; */", '/**/'], $mysql ? ["# it's;\n"] : []);

    for ($round = 0; $round < 150; $round++) {
        $text = '';
        $expected = [];
        foreach (range(1, mt_rand(1, 5)) as $_) {
            $statement = '';
            foreach (range(1, mt_rand(1, 6)) as $__) {
                $word = [' SELECT ', ' 5-3 ', ' 4/2 ', $strings[array_rand($strings)]][mt_rand(0, 3)];
                $statement .= $word;
                $text .= $word;
                if (mt_rand(0, 2) === 0) {
                    $text .= $comments[array_rand($comments)];
                    $statement .= ' ';
                }
            }
            $expected[] = trim($statement);
            $text .= mt_rand(0, 3) === 0 ? ";;\n" : ';';
        }
        file_put_contents($path, $text);
        foreach ([1, 2, 3, 7, 1 << 20] as $chunk) {
            $got = $importer->read($path, $mysql, $chunk);
            expect(array_values($got))->toBe($expected);
            expect(array_key_last($got))->toBeLessThanOrEqual(strlen($text));
        }
    }
    unlink($path);
})->with(['MySQL' => true, 'others' => false]);

it('restores rows alone whatever their order, and leaves the connection as it was', function () {
    $on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    $conn = $on === 'server' ? useServer('mysql|mariadb') : DB::connection();
    $drop = fn () => array_map(fn ($t) => Schema::connection($on)->dropIfExists($t), ['dblens_t_a', 'dblens_t_b']);
    $drop();
    Schema::connection($on)->create('dblens_t_b', fn ($t) => $t->id());
    Schema::connection($on)->create('dblens_t_a', function ($t) { $t->id(); $t->foreignId('b_id')->constrained('dblens_t_b'); });
    $conn->table('dblens_t_b')->insert(['id' => 1]);
    $conn->table('dblens_t_a')->insert(['id' => 1, 'b_id' => 1]);
    $file = tempnam(sys_get_temp_dir(), 'dblens-order-');
    try {
        app(MahmoudMhamed\DbLens\Services\Exporter::class)->writeCustom($file, $on, [], ['dblens_t_a', 'dblens_t_b'], 'sql');
        $conn->table('dblens_t_a')->delete();
        $conn->table('dblens_t_b')->delete();
        app(Importer::class)->importSql($on, $file);
        expect($conn->table('dblens_t_a')->count())->toBe(1);

        file_put_contents($file, 'CREATE TABLE dblens_t_c (id int); DROP TABLE dblens_t_c; ' . ($on === 'server' ? 'SET FOREIGN_KEY_CHECKS = 0, SQL_MODE = \'\';' : 'PRAGMA foreign_keys = OFF;') . ' SELECT * FROM nope;');
        expect(fn () => app(Importer::class)->importSql($on, $file))->toThrow(RuntimeException::class, 'nope');
        expect(fn () => $conn->table('dblens_t_a')->insert(['b_id' => 99]))->toThrow(Illuminate\Database\QueryException::class);
    } finally {
        unlink($file);
        $drop();
    }
});
