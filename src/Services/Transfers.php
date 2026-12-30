<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use MahmoudMhamed\DbLens\Jobs\RunTransfer;
use MahmoudMhamed\DbLens\Support\CurrentUser;
use RuntimeException;

/**
 * Exports and imports that run in a queued job, with progress. Each has a
 * folder on the private disk with its state and its file, both removed after
 * `background.keep_hours`. People only see their own.
 */
class Transfers
{
    /** Seconds without progress after which a running one may have been killed. */
    private const STALLED_AFTER = 120;

    public function __construct(
        protected ConnectionManager $cm,
        protected PrivateStore $store,
        protected SchemaInspector $schema,
        protected Exporter $exporter,
        protected Importer $importer,
    ) {}

    public function startExport(string $connection, array $structure, array $data, string $format): string
    {
        $rows = array_column($this->schema->tables($connection), 'rows', 'name');
        $tables = array_unique(array_merge($format === 'sql' ? $structure : [], $data));

        return $this->start($connection, [
            'kind' => 'export',
            'label' => count($tables) . ' table(s) as ' . strtoupper($format),
            'unit' => 'rows',
            'total' => (int) array_sum(array_intersect_key($rows, array_flip($data))),
            'params' => compact('structure', 'data', 'format'),
            'file' => "{$connection}-" . date('Ymd-His') . '.' . ($format === 'csv' ? 'zip' : $format),
        ]);
    }

    /** @param  array<string,mixed>  $params  for a CSV file: table, has_header, delimiter */
    public function startImport(string $connection, UploadedFile $upload, array $params = []): string
    {
        return $this->start($connection, [
            'kind' => isset($params['table']) ? 'import_csv' : 'import_sql',
            'label' => $upload->getClientOriginalName() . (isset($params['table']) ? " into {$params['table']}" : ''),
            'unit' => 'bytes',
            'total' => (int) $upload->getSize(),
            'params' => $params,
            'file' => null,
        ], $upload);
    }

    private function start(string $connection, array $state, ?UploadedFile $upload = null): string
    {
        $this->assertPrivateDisk();
        $this->prune($connection);
        $id = Str::lower(Str::random(24));
        if ($upload) {
            $this->storeFile($this->path($connection, $id, 'data'), $upload->getRealPath());
        }
        $this->save($connection, $state + [
            'id' => $id, 'user' => CurrentUser::key(), 'status' => 'waiting', 'done' => 0, 'message' => null,
            'started_at' => now()->toIso8601String(), 'finished_at' => null, 'size' => null,
        ]);

        $job = new RunTransfer($connection, $id);
        $queue = config('dblens.background.connection') ?: config('queue.default');
        if (config("queue.connections.{$queue}.driver") === 'sync') {
            // No queue to hand it to: at least let the page load first.
            Bus::dispatchAfterResponse($job);
        } else {
            Bus::dispatch($job->onConnection($queue)->onQueue(config('dblens.background.queue')));
        }

        return $id;
    }

    /** Called by the job. */
    public function run(string $connection, string $id): void
    {
        $state = $this->store->get($this->path($connection, $id, 'state'));
        if (! $state || $state['status'] !== 'waiting') return;
        $state['status'] = 'running';
        $this->save($connection, $state);

        $saved = microtime(true);
        $progress = function (int $done) use (&$state, &$saved, $connection) {
            $state['done'] = $done;
            if (microtime(true) - $saved < 1) return;
            $saved = microtime(true);
            try {
                $this->save($connection, $state);
            } catch (\Throwable) {
                // The work matters more than showing how far it is.
            }
        };

        $local = tempnam(sys_get_temp_dir(), 'dblens-transfer-');
        try {
            $state['message'] = $state['kind'] === 'export'
                ? $this->export($connection, $state, $local, $progress)
                : $this->import($connection, $state, $local, $progress);
            $state['size'] = $state['kind'] === 'export' ? filesize($local) : null;
            $state['total'] = $state['done'] = max($state['total'], $state['done']);
            $state['status'] = 'done';
        } catch (\Throwable $e) {
            $state['status'] = 'failed';
            $state['message'] = $e->getMessage();
        } finally {
            @unlink($local);
        }
        $state['finished_at'] = now()->toIso8601String();
        $this->save($connection, $state);
    }

    private function export(string $connection, array $state, string $local, callable $progress): string
    {
        $params = $state['params'];
        $rows = $this->exporter->writeCustom($local, $connection, $params['structure'], $params['data'], $params['format'], $progress);

        $this->storeFile($this->path($connection, $state['id'], 'data'), $local);

        return number_format($rows) . ' row(s)';
    }

    private function storeFile(string $path, string $local): void
    {
        $stream = fopen($local, 'rb');
        $stored = $this->store->disk()->writeStream($path, $stream);
        if (is_resource($stream)) fclose($stream);
        // Disks return false instead of throwing, unless they are set to `throw`.
        if (! $stored) throw new RuntimeException('The file could not be written to the storage disk.');
    }

    private function import(string $connection, array $state, string $local, callable $progress): string
    {
        $path = $this->path($connection, $state['id'], 'data');
        $from = $this->store->disk()->readStream($path);
        $to = fopen($local, 'wb');
        stream_copy_to_stream($from, $to);
        fclose($to);
        if (is_resource($from)) fclose($from);

        try {
            if ($state['kind'] === 'import_sql') {
                return number_format($this->importer->importSql($connection, $local, $progress)['executed']) . ' statement(s)';
            }
            $params = $state['params'];

            return number_format($this->importer->importCsv($connection, $params['table'], $local, [], $params['has_header'], $params['delimiter'], $progress)['inserted']) . ' row(s)';
        } finally {
            $this->store->disk()->delete($path);
        }
    }

    /** The job died without reaching the end of run(), such as at its time limit. */
    public function fail(string $connection, string $id, ?string $why, bool $evenIfRunning = true): void
    {
        $state = $this->store->get($this->path($connection, $id, 'state'));
        if (! $state || in_array($state['status'], ['done', 'failed'], true)) return;
        if ($state['status'] === 'running' && ! $evenIfRunning) return;
        $this->save($connection, ['status' => 'failed', 'message' => $why ?: 'The job stopped.', 'finished_at' => now()->toIso8601String()] + $state);
    }

    /** @return array<int,array<string,mixed>> the current user's, newest first */
    public function mine(string $connection): array
    {
        $this->prune($connection);
        $out = array_filter($this->all($connection), fn ($s) => $s['user'] === CurrentUser::key());
        usort($out, fn ($a, $b) => strcmp($b['started_at'], $a['started_at']));

        return array_map(function ($s) {
            unset($s['params'], $s['user'], $s['seen']);

            return $s;
        }, $out);
    }

    /** @return array{0:string,1:string} the finished export's path on the disk, and its file name */
    public function download(string $connection, string $id): array
    {
        $state = $this->own($connection, $id);
        if ($state['kind'] !== 'export' || $state['status'] !== 'done') throw new RuntimeException('This export has no file.');

        return [$this->path($connection, $id, 'data'), $state['file']];
    }

    public function remove(string $connection, string $id): void
    {
        $state = $this->own($connection, $id);
        if ($state['status'] === 'running' && ! $state['stalled']) throw new RuntimeException('It is still running.');
        $this->store->disk()->deleteDirectory(dirname($this->path($connection, $id, 'state')));
    }

    private function own(string $connection, string $id): array
    {
        $state = preg_match('/^[a-z0-9]{24}$/', $id) ? $this->read($this->path($connection, $id, 'state')) : null;
        if (! $state || $state['user'] !== CurrentUser::key()) throw new RuntimeException('Not found. It may have been removed already.');

        return $state;
    }

    /** A state as it is now: a process that was killed couldn't write that it stopped. */
    private function read(string $path): ?array
    {
        $state = $this->store->get($path);
        if (! $state || $state['status'] !== 'running') return $state;

        $silent = now()->getTimestamp() - $state['seen'];
        $limit = (int) config('dblens.background.timeout', 3600);
        if ($limit > 0 && $silent > max($limit, self::STALLED_AFTER)) {
            return ['status' => 'failed', 'message' => 'The process stopped before it was finished.'] + $state;
        }

        return ['stalled' => $silent > self::STALLED_AFTER] + $state;
    }

    private function all(string $connection): array
    {
        return array_values(array_filter(array_map(
            fn ($dir) => $this->read("{$dir}/state"),
            $this->store->disk()->directories($this->store->folder('transfers', $connection))
        )));
    }

    private function prune(string $connection): void
    {
        $before = now()->subHours(max(1, (int) config('dblens.background.keep_hours', 24)));
        foreach ($this->all($connection) as $state) {
            if ($before->gt($state['started_at'])) $this->store->disk()->deleteDirectory(dirname($this->path($connection, $state['id'], 'state')));
        }
    }

    private function save(string $connection, array $state): void
    {
        $this->store->put($this->path($connection, $state['id'], 'state'), ['seen' => now()->getTimestamp()] + $state);
    }

    private function path(string $connection, string $id, string $file): string
    {
        return $this->store->folder('transfers', $connection) . "/{$id}/{$file}";
    }

    /** These files hold table data as it is, so a web-readable disk won't do. */
    private function assertPrivateDisk(): void
    {
        $disk = config('dblens.storage.disk') ?: config('filesystems.default');
        if ($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public') {
            throw new RuntimeException("The [{$disk}] disk is public. Set dblens.storage.disk to a private one to work in the background.");
        }
    }
}
