<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use MahmoudMhamed\DbLens\Services\ChangeJournal;
use MahmoudMhamed\DbLens\Services\RowEditor;

beforeEach(function () {
    Gate::define('viewDbLens', fn ($user = null) => true);
    $this->on = getenv('DBLENS_TEST_DB_URL') ? 'server' : 'sqlite';
    if ($this->on === 'server') useServer();
    $schema = Schema::connection($this->on);
    foreach (['dblens_u_logs', 'dblens_u_posts', 'dblens_u_users'] as $t) $schema->dropIfExists($t);
    $schema->create('dblens_u_users', function ($t) { $t->id(); $t->string('name'); $t->string('password'); $t->decimal('balance', 8, 2)->nullable(); $t->timestamp('deleted_at')->nullable(); });
    $schema->create('dblens_u_posts', function ($t) { $t->id(); $t->foreignId('user_id')->constrained('dblens_u_users'); $t->string('title'); });
    $schema->create('dblens_u_logs', function ($t) { $t->id(); $t->foreignId('post_id')->constrained('dblens_u_posts')->cascadeOnDelete(); });
    $this->db = DB::connection($this->on);
    $this->db->table('dblens_u_users')->insert([['name' => 'ali', 'password' => 'SECRET-1', 'balance' => 10.5], ['name' => 'omar', 'password' => 'SECRET-2', 'balance' => null]]);
    $this->db->table('dblens_u_posts')->insert([['user_id' => 1, 'title' => 'p1'], ['user_id' => 1, 'title' => 'p2']]);
    $this->db->table('dblens_u_logs')->insert([['post_id' => 1], ['post_id' => 2]]);
    $this->all = fn () => collect(['users', 'posts', 'logs'])->map(fn ($t) => $this->db->table("dblens_u_{$t}")->orderBy('id')->get()->toArray())->all();
    $this->before = ($this->all)();
    $this->journal = app(ChangeJournal::class);
    $this->editor = app(RowEditor::class);
    $this->undoLast = fn () => $this->journal->undo($this->on, $this->journal->recent($this->on)[0]['id']);
});

afterEach(function () {
    foreach (['dblens_u_logs', 'dblens_u_posts', 'dblens_u_users'] as $t) Schema::connection($this->on)->dropIfExists($t);
});

it('undoes edits and deletes as one change each', function (Closure $change, int $rows) {
    if ($this->dataName() === 'dataset "edit of the key itself"' && $this->db->getDriverName() === 'sqlsrv') $this->markTestSkipped('SQL Server never changes a number it handed out.');
    $change->call($this);
    expect(($this->all)())->not->toEqual($this->before);
    expect($this->journal->recent($this->on))->toHaveCount(1);

    expect(($this->undoLast)())->toBe($rows);
    expect(($this->all)())->toEqual($this->before);

    expect($this->undoLast)->toThrow(RuntimeException::class, 'already undone');
})->with([
    'edit' => [fn () => $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['name' => 'x', 'password' => 'new', 'balance' => '99.9']), 1],
    'edit to NULL' => [fn () => $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['balance' => null]), 1],
    'edit of the key itself' => [fn () => $this->editor->update($this->on, 'dblens_u_users', ['id' => 2], ['id' => 50, 'name' => 'x']), 1],
    'bulk edit' => [fn () => $this->editor->bulkUpdate($this->on, 'dblens_u_users', [['id' => 1], ['id' => 2]], 'name', 'same'), 2],
    'soft delete' => [fn () => $this->editor->bulkSoftDelete($this->on, 'dblens_u_users', [['id' => 1]]), 1],
    'delete' => [fn () => $this->editor->delete($this->on, 'dblens_u_users', ['id' => 2]), 1],
    'cascading delete' => [fn () => $this->editor->delete($this->on, 'dblens_u_users', ['id' => 1], 'cascade'), 5],
    'bulk delete' => [fn () => $this->editor->bulkDelete($this->on, 'dblens_u_users', [['id' => 1], ['id' => 2]], 'cascade'), 6],
]);

it('puts back all rows or none when one changed since', function () {
    $this->editor->bulkUpdate($this->on, 'dblens_u_users', [['id' => 1], ['id' => 2]], 'name', 'same');
    $this->db->table('dblens_u_users')->where('id', 1)->update(['name' => 'newer']);

    expect($this->undoLast)->toThrow(RuntimeException::class, 'changed again');
    expect($this->db->table('dblens_u_users')->orderBy('id')->pluck('name')->all())->toBe(['newer', 'same']);
});

it('says which rows the database removed on its own', function () {
    $this->editor->delete($this->on, 'dblens_u_posts', ['id' => 1]);

    expect($this->journal->recent($this->on)[0]['side_effects'])->toBe(['dblens_u_logs']);
    $this->get("/dblens/{$this->on}/changes")->assertOk()->assertSee('The database also changed rows in dblens_u_logs');
});

it('records nothing for a change that failed, or that changed nothing', function () {
    try { $this->editor->delete($this->on, 'dblens_u_users', ['id' => 1]); } catch (Throwable) {}
    try { $this->editor->bulkDelete($this->on, 'dblens_u_users', [['id' => 2], ['id' => 1]]); } catch (Throwable) {}
    $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['name' => 'ali']);

    expect($this->journal->recent($this->on))->toBe([])->and(($this->all)())->toEqual($this->before);
});

it('never shows or stores masked values in the clear', function () {
    $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['password' => 'NEW-SECRET']);

    $this->get("/dblens/{$this->on}/changes")->assertOk()->assertSee('password')->assertDontSee('SECRET');
    foreach (Storage::disk('local')->allFiles() as $file) expect(Storage::disk('local')->get($file))->not->toContain('SECRET');
});

it('undoes from the page, unless the connection is read-only', function () {
    $this->editor->delete($this->on, 'dblens_u_users', ['id' => 2]);
    $id = $this->journal->recent($this->on)[0]['id'];

    config(['dblens.read_only' => true]);
    $this->post("/dblens/{$this->on}/changes/{$id}/undo")->assertForbidden();
    expect(fn () => $this->journal->undo($this->on, $id))->toThrow(RuntimeException::class, 'read-only');
    config(['dblens.read_only' => false]);
    $this->post("/dblens/{$this->on}/changes/..%2F{$id}/undo");
    $this->post("/dblens/{$this->on}/changes/{$id}/undo")->assertSessionHas('dblens.success');
    expect(($this->all)())->toEqual($this->before);
});

it('hides changes to hidden tables, and refuses to undo them', function () {
    $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['name' => 'x']);
    $id = $this->journal->recent($this->on)[0]['id'];
    config(['dblens.hidden_tables' => ['*_users']]);

    expect($this->journal->recent($this->on))->toBe([]);
    expect(fn () => $this->journal->undo($this->on, $id))->toThrow(RuntimeException::class);
});

it('keeps to its limits, and can be turned off', function () {
    config(['dblens.undo.max_rows' => 1, 'dblens.undo.keep' => 2]);
    $this->editor->bulkUpdate($this->on, 'dblens_u_users', [['id' => 1], ['id' => 2]], 'name', 'same');
    expect($this->journal->recent($this->on)[0])->toMatchArray(['count' => 0, 'incomplete' => 'it touched more than 1 rows']);
    $this->get("/dblens/{$this->on}/changes")->assertSee("Can't be undone", false);

    foreach (['a', 'b', 'c'] as $name) $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['name' => $name]);
    expect($this->journal->recent($this->on))->toHaveCount(2);
    expect(Storage::disk('local')->allFiles())->toHaveCount(4);

    config(['dblens.undo.enabled' => false]);
    $this->editor->update($this->on, 'dblens_u_users', ['id' => 1], ['name' => 'd']);
    expect($this->journal->recent($this->on))->toHaveCount(2);
});

it('works on a connection with a table prefix', function () {
    $this->db->setTablePrefix('dblens_');
    $row = ['id' => 1];

    $this->editor->update($this->on, 'dblens_u_users', $row, ['name' => 'x']);
    $this->editor->delete($this->on, 'dblens_u_users', $row, 'cascade');
    expect($this->db->table('u_users')->pluck('id')->all())->toEqual([2])->and($this->db->table('u_posts')->count())->toBe(0);
    $changes = $this->journal->recent($this->on);
    expect($this->journal->undo($this->on, $changes[0]['id']))->toBe(5);
    $this->journal->undo($this->on, $changes[1]['id']);

    $this->db->setTablePrefix('');
    expect(($this->all)())->toEqual($this->before);
});

it('leaves out columns the database computes', function () {
    Schema::connection($this->on)->table('dblens_u_users', fn ($t) => $this->db->getDriverName() === 'sqlsrv' ? $t->computed('label', "name + '!'") : $t->string('label', 80)->nullable()->virtualAs(in_array($this->db->getDriverName(), ['mysql', 'mariadb'], true) ? "concat(name, '!')" : "name || '!'"));
    $before = ($this->all)();

    $this->editor->update($this->on, 'dblens_u_users', ['id' => 2], ['name' => 'x']);
    expect($this->db->table('dblens_u_users')->find(2)->label)->toBe('x!');
    expect(array_keys($this->journal->recent($this->on)[0]['sample'][0]['before']))->toBe(['name']);
    ($this->undoLast)();
    $this->editor->delete($this->on, 'dblens_u_users', ['id' => 2]);
    ($this->undoLast)();
    expect(($this->all)())->toEqual($before);
})->skip(fn () => str_starts_with((string) getenv('DBLENS_TEST_DB_URL'), 'pgsql'), 'PostgreSQL has only stored ones before version 18.');

it('puts binary values back as they were', function () {
    Schema::connection($this->on)->table('dblens_u_users', fn ($t) => $t->binary('avatar')->nullable());
    $bytes = "\x89PNG\0\xff'\\";
    $literal = bytesIn($this->db, $bytes);
    $this->db->statement("UPDATE dblens_u_users SET avatar = {$literal} WHERE id = 2");
    $avatar = fn () => is_resource($v = $this->db->table('dblens_u_users')->find(2)->avatar) ? stream_get_contents($v) : $v;

    $this->editor->update($this->on, 'dblens_u_users', ['id' => 2], ['name' => 'x']);
    expect(($this->undoLast)())->toBe(1);
    $this->editor->delete($this->on, 'dblens_u_users', ['id' => 2]);
    expect(($this->undoLast)())->toBe(1);
    expect($this->db->table('dblens_u_users')->find(2)->name)->toBe('omar')->and($avatar())->toBe($bytes);

    // The form shows that it is there, and saving the form leaves it alone.
    $url = "/dblens/{$this->on}/t/dblens_u_users/r/" . rawurlencode(json_encode(['id' => 2]));
    $page = $this->get("{$url}/edit")->assertOk()->assertSee('(binary, 8 bytes)')->getContent();
    expect($page)->not->toContain('name="row[avatar]"')->toContain('name="row[name]"');
    $this->get("/dblens/{$this->on}/changes")->assertOk();
    foreach ([$url, "/dblens/{$this->on}/t/dblens_u_users"] as $page) $this->get($page)->assertOk()->assertSee('(binary, 8 bytes)')->assertDontSee('PNG');
    $this->getJson("{$url}/values")->assertOk()->assertJsonPath('binary', ['avatar']);
    $this->get("{$url}/snippet")->assertOk()->assertSee(bin2hex($bytes), false);
    expect($avatar())->toBe($bytes);
});

it('logs old values only when told to', function (bool $capture) {
    config(['dblens.activity_log.capture_old_values' => $capture]);
    $logger = new class extends MahmoudMhamed\DbLens\Services\ActivityLogger {
        public array $logged = [];

        public function __construct() {}

        public function isEnabled(): bool { return true; }

        public function log(string $event, string $description, array $properties = []): void { $this->logged[$event] = $properties; }
    };
    app()->instance(MahmoudMhamed\DbLens\Services\ActivityLogger::class, $logger);
    foreach ([ChangeJournal::class, RowEditor::class] as $class) app()->forgetInstance($class);
    $editor = app(RowEditor::class);

    $editor->update($this->on, 'dblens_u_users', ['id' => 2], ['name' => 'x']);
    $editor->delete($this->on, 'dblens_u_users', ['id' => 2]);

    expect($logger->logged)->toHaveCount(2)->and(str_contains(json_encode($logger->logged), 'omar'))->toBe($capture);
    expect(app(ChangeJournal::class)->recent($this->on))->toHaveCount(2);
})->with([true, false]);
