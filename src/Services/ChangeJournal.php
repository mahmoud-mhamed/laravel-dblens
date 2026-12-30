<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;
use MahmoudMhamed\DbLens\Support\Access;
use MahmoudMhamed\DbLens\Support\Concerns\AssertsWritable;
use MahmoudMhamed\DbLens\Support\CurrentUser;
use MahmoudMhamed\DbLens\Support\MaskedColumns;
use MahmoudMhamed\DbLens\Support\Row;
use MahmoudMhamed\DbLens\Support\Sql\Literal;
use RuntimeException;

/**
 * Remembers what rows held before the dashboard changed or deleted them, so
 * the change can be undone.
 *
 * Kept apart from the activity log on purpose: that one masks and shortens
 * values, which makes it safe to read but useless for putting them back.
 */
class ChangeJournal
{
    use AssertsWritable;

    /** The change being recorded, or null outside group(). */
    private ?array $open = null;

    public function __construct(
        protected ConnectionManager $cm,
        protected SchemaInspector $schema,
        protected PrivateStore $store,
        protected ActivityLogger $logger,
    ) {}

    /**
     * Run $work and save the rows it records as one change. A group inside
     * another joins it, so a bulk action is undone as a whole. Nothing is
     * saved when $work throws.
     */
    public function group(string $connection, string $type, string $table, callable $work): mixed
    {
        if ($this->open !== null || ! config('dblens.undo.enabled', true)) return $work();

        $this->open = ['type' => $type, 'table' => $table, 'rows' => [], 'incomplete' => null, 'side_effects' => []];
        try {
            $result = $work();
            $change = $this->open;
        } finally {
            $this->open = null;
        }

        if ($change['rows'] !== [] || $change['incomplete']) {
            try {
                $this->save($connection, $change);
            } catch (\Throwable $e) {
                report($e); // The change itself is done; only undoing it isn't possible.
            }
        }

        return $result;
    }

    /** Is there any point in reading rows for record()? */
    public function isRecording(): bool
    {
        return $this->open !== null && $this->open['incomplete'] === null;
    }

    /**
     * @param  array<string,mixed>  $before  the columns that changed, or the whole row when it was deleted
     * @param  array<string,mixed>|null  $after  the same columns afterwards, or null when it was deleted
     */
    public function record(string $table, array $pk, array $before, ?array $after): void
    {
        if (! $this->isRecording()) return;
        if (count($this->open['rows']) >= (int) config('dblens.undo.max_rows', 500)) {
            $this->giveUp('it touched more than ' . (int) config('dblens.undo.max_rows', 500) . ' rows');

            return;
        }
        $this->open['rows'][] = compact('table', 'pk', 'before', 'after');
    }

    /** Note a table whose rows the database itself changed, which can't be undone. */
    public function sideEffect(string $table): void
    {
        if ($this->open !== null) $this->open['side_effects'][$table] = $table;
    }

    private function giveUp(string $why): void
    {
        $this->open['rows'] = [];
        $this->open['incomplete'] = $why;
    }

    private function save(string $connection, array $change): void
    {
        $folder = $this->store->folder('changes', $connection);
        $id = now()->format('YmdHisv') . '-' . Str::lower(Str::random(6));
        $this->store->put("{$folder}/{$id}.rows", $change['rows']);
        // Listing reads only these, not every changed row.
        $this->store->put("{$folder}/{$id}.info", [
            'id' => $id,
            'at' => now()->toIso8601String(),
            'user' => CurrentUser::label(),
            'type' => $change['type'],
            'table' => $change['table'],
            'count' => count($change['rows']),
            'tables' => array_values(array_unique(array_column($change['rows'], 'table'))),
            'sample' => array_slice($change['rows'], -3),
            'incomplete' => $change['incomplete'],
            'side_effects' => array_values($change['side_effects']),
            'undone_at' => null,
        ]);

        foreach (array_slice($this->ids($connection), max(1, (int) config('dblens.undo.keep', 100))) as $old) {
            $this->store->disk()->delete(["{$folder}/{$old}.info", "{$folder}/{$old}.rows"]);
        }
    }

    /** @return array<int,string> newest first */
    private function ids(string $connection): array
    {
        $ids = [];
        foreach ($this->store->disk()->files($this->store->folder('changes', $connection)) as $file) {
            if (str_ends_with($file, '.info')) $ids[] = basename($file, '.info');
        }
        rsort($ids);

        return $ids;
    }

    /**
     * Newest first, with masked values hidden and without changes to hidden tables.
     *
     * @return array<int,array<string,mixed>>
     */
    public function recent(string $connection): array
    {
        $access = Access::on($connection);
        $folder = $this->store->folder('changes', $connection);
        $out = [];
        foreach ($this->ids($connection) as $id) {
            $info = $this->store->get("{$folder}/{$id}.info");
            if (! $info || array_filter([$info['table'], ...$info['tables']], $access->hides(...))) continue;
            $info['side_effects'] = array_filter($info['side_effects'], fn ($t) => ! $access->hides($t));
            $info['sample'] = array_map(fn ($r) => [
                'before' => MaskedColumns::row($r['before']),
                'after' => $r['after'] === null ? null : MaskedColumns::row($r['after']),
            ] + $r, $info['sample']);
            $out[] = $info;
        }

        return $out;
    }

    /** Put every row of a change back, or none when one of them changed since. */
    public function undo(string $connection, string $id): int
    {
        $this->assertWritable($connection);
        $folder = $this->store->folder('changes', $connection);
        $info = preg_match('/^\d+-[a-z0-9]+$/', $id) ? $this->store->get("{$folder}/{$id}.info") : null;
        $rows = $info ? $this->store->get("{$folder}/{$id}.rows") : null;
        if (! $rows) throw new RuntimeException('This change is no longer available to undo.');
        if ($info['undone_at']) throw new RuntimeException('This change was already undone.');
        $access = Access::on($connection);
        if (array_filter($info['tables'], $access->hides(...))) throw new RuntimeException('This change is no longer available to undo.');

        $conn = $this->cm->connection($connection);
        $conn->transaction(function () use ($connection, $rows) {
            // Backwards: a cascading delete removed the referencing rows first.
            foreach (array_reverse($rows) as $row) {
                $row['after'] === null ? $this->restoreDeleted($connection, $row) : $this->restoreUpdated($connection, $row);
            }
        });

        try {
            $this->store->put("{$folder}/{$id}.info", ['undone_at' => now()->toIso8601String()] + $info);
        } catch (\Throwable $e) {
            report($e); // The rows are back; undoing them again is refused, since they changed.
        }
        $this->logger->log('row_restored', 'Undid a change to ' . count($rows) . " row(s) of {$info['table']}", [
            'connection' => $connection, 'table' => $info['table'], 'count' => count($rows), 'change' => $id,
        ]);

        return count($rows);
    }

    private function restoreUpdated(string $connection, array $row): void
    {
        $current = $this->cm->table($connection, $row['table'])->where($row['pk'])->lockForUpdate()->first();
        if (! $current) throw new RuntimeException($this->describe($row) . ' no longer exists. Nothing was changed.');
        $current = Row::from($current);
        foreach ($row['after'] as $column => $value) {
            if (! $this->same($current[$column] ?? null, $value)) {
                throw new RuntimeException($this->describe($row) . " was changed again since ([{$column}]). Nothing was changed.");
            }
        }
        $this->cm->table($connection, $row['table'])->where($row['pk'])->update($this->writable($connection, $row['table'], $row['before']));
    }

    private function restoreDeleted(string $connection, array $row): void
    {
        if ($row['pk'] !== [] && $this->cm->table($connection, $row['table'])->where($row['pk'])->exists()) {
            throw new RuntimeException($this->describe($row) . ' exists again. Nothing was changed.');
        }
        $values = array_diff_key($row['before'], array_flip($this->schema->generatedColumns($connection, $row['table'])));
        $this->insert($connection, $row['table'], $this->writable($connection, $row['table'], $values));
    }

    /** Insert a row with the number it had, which some databases only take when asked to. */
    private function insert(string $connection, string $table, array $values): void
    {
        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();
        $query = $this->cm->table($connection, $table);
        $numbered = array_filter($this->schema->columns($connection, $table), fn ($c) => str_contains((string) $c['extra'], 'auto_increment')) !== [];

        if ($numbered && $driver->name() === 'pgsql') {
            $sql = preg_replace('/\) values \(/', ') overriding system value values (', $query->getGrammar()->compileInsert($query, $values), 1);
            $conn->insert($sql, array_values(array_filter($values, fn ($v) => ! $v instanceof Expression)));
        } elseif ($numbered && $driver->name() === 'sqlsrv') {
            $name = $driver->quoteIdentifier($table);
            $conn->unprepared("SET IDENTITY_INSERT {$name} ON");
            try {
                $query->insert($values);
            } finally {
                $conn->unprepared("SET IDENTITY_INSERT {$name} OFF");
            }
        } else {
            $query->insert($values);
        }
    }

    /** PostgreSQL takes binary values only when written as such. */
    private function writable(string $connection, string $table, array $values): array
    {
        $driver = $this->cm->driver($connection);
        $values = Row::exact($values);
        if ($driver->name() !== 'pgsql') return $values;
        foreach ($this->schema->columns($connection, $table) as $c) {
            if ($c['type'] === 'bytea' && isset($values[$c['name']])) $values[$c['name']] = new Expression(Literal::of($driver, $values[$c['name']], 'bytea'));
        }

        return $values;
    }

    private function same(mixed $a, mixed $b): bool
    {
        [$a, $b] = Row::exact([$a, $b]);

        return ($a === null) === ($b === null) && (string) $a === (string) $b;
    }

    private function describe(array $row): string
    {
        return "Row " . json_encode(MaskedColumns::row($row['pk']), JSON_UNESCAPED_UNICODE) . " of [{$row['table']}]";
    }
}
