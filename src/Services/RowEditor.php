<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Hash;
use MahmoudMhamed\DbLens\Support\ColumnFaker;
use MahmoudMhamed\DbLens\Support\Concerns\AssertsWritable;
use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;
use MahmoudMhamed\DbLens\Support\Row;
use MahmoudMhamed\DbLens\Support\Schema\ColumnDefault;
use MahmoudMhamed\DbLens\Support\Sql\Literal;
use MahmoudMhamed\DbLens\Support\Sql\PkClause;
use RuntimeException;

class RowEditor
{
    use AssertsWritable;

    public function __construct(
        protected ConnectionManager $cm,
        protected SchemaInspector $schema,
        protected ?ActivityLogger $logger = null,
        protected ?ModelCastResolver $casts = null,
    ) {}

    protected function casts(): ModelCastResolver
    {
        return $this->casts ??= app(ModelCastResolver::class);
    }

    /**
     * Bcrypt any payload columns whose Eloquent model declares a `hashed` cast.
     * Skips values that already look hashed (bcrypt / argon prefixes) so re-saving
     * an existing row doesn't double-hash. Disable via `dblens.auto_hash`.
     */
    protected function applyHashedCasts(string $table, array $payload): array
    {
        if (! config('dblens.auto_hash', true)) {
            return $payload;
        }
        $hashed = $this->casts()->hashedColumns($table);
        if (empty($hashed)) {
            return $payload;
        }
        foreach ($hashed as $col => $_) {
            if (! array_key_exists($col, $payload)) continue;
            $val = $payload[$col];
            if ($val === null || $val === '') continue;
            if (! is_string($val)) continue;
            if (preg_match('/^\$(2[aby]|argon2(i|id)?)\$/', $val)) continue;
            $payload[$col] = Hash::make($val);
        }
        return $payload;
    }

    protected function logger(): ActivityLogger
    {
        return $this->logger ??= app(ActivityLogger::class);
    }

    /** Best-effort refresh of the engine's cached row-count / size stats. */
    protected function refreshStats(string $connection, string $table): void
    {
        try {
            $this->cm->driver($connection)->analyzeTable($table);
        } catch (\Throwable $e) {
            // Non-fatal.
        }
    }

    /**
     * Coerce a posted form value to a PHP value appropriate for binding.
     * - Empty string + nullable column => NULL
     * - "NULL" sentinel => NULL
     * - Empty string for non-string column => NULL
     */
    protected function coerce(array $column, mixed $value): mixed
    {
        if ($value === null) {
            return $column['nullable'] ? null : '';
        }
        if (is_array($value)) {
            $value = (string) ($value['value'] ?? '');
        }
        $type = strtolower($column['type']);
        $isString = (bool) preg_match('/char|text|enum|json|uuid|blob|binary/i', $type);

        if ($value === '' || $value === '__NULL__') {
            return $column['nullable'] ? null : ($isString ? '' : null);
        }
        return $value;
    }

    /**
     * Filter posted payload so only real columns are kept. Auto-increment
     * empty values are dropped so the DB can assign them.
     */
    protected function preparePayload(array $columns, array $input): array
    {
        $payload = [];
        foreach ($columns as $c) {
            if (! array_key_exists($c['name'], $input)) continue;
            $val = $this->coerce($c, $input[$c['name']]);
            $isAutoInc = stripos((string) ($c['extra'] ?? ''), 'auto_increment') !== false;
            if ($isAutoInc && ($val === null || $val === '')) {
                continue;
            }
            $payload[$c['name']] = $val;
        }
        return $payload;
    }

    /** SQL Server takes no bound NULL for a binary column. */
    private function withNulls(DriverInterface $driver, array $columns, array $payload): array
    {
        foreach ($columns as $c) {
            if (array_key_exists($c['name'], $payload) && $payload[$c['name']] === null) $payload[$c['name']] = Literal::bindable($driver, null, (string) $c['type']);
        }

        return $payload;
    }

    protected function journal(): ChangeJournal
    {
        return app(ChangeJournal::class);
    }

    protected function readRow(string $connection, string $table, array $pkValues): ?array
    {
        $row = $this->cm->table($connection, $table)->where($pkValues)->first();

        return $row ? Row::from($row) : null;
    }

    /** @return array<int,string> tables with a row that points at this one */
    protected function referencingTables(string $connection, string $table, array $row): array
    {
        $tables = [];
        foreach ($this->schema->incomingForeignKeys($connection, $table) as $fk) {
            $value = $row[$fk['foreign_column']] ?? null;
            if ($value !== null && $this->cm->table($connection, $fk['table'])->where($fk['column'], $value)->exists()) $tables[] = $fk['table'];
        }

        return $tables;
    }

    /**
     * SELECT the current row before mutating it, so we can record the
     * pre-image in the activity log.  Returns null on any failure, and when the
     * log isn't to hold old values. $known is the row if it was read already.
     */
    protected function fetchRow(string $connection, string $table, array $pkValues, ?array $known = null): ?array
    {
        if (! $this->logger()->isEnabled() || ! config('dblens.activity_log.capture_old_values', true)) {
            return null;
        }
        if ($known !== null) return $known;
        try {
            $driver = $this->cm->driver($connection);
            [$where, $bindings] = PkClause::build($driver, $pkValues);
            $sql = 'SELECT * FROM ' . $driver->quoteIdentifier($table)
                . ' WHERE ' . $where . $driver->page(1);
            $row = $driver->connection()->selectOne($sql, $bindings);
            return $row ? Row::from($row) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @param  bool  $emptyIsDefault  leave a column out that is empty, when its default is an expression */
    public function insert(string $connection, string $table, array $input, bool $emptyIsDefault = false): array
    {
        $this->assertWritable($connection);
        $driver = $this->cm->driver($connection);
        $columns = $this->schema->writableColumns($connection, $table);
        if ($emptyIsDefault) {
            foreach ($columns as $c) {
                if (($input[$c['name']] ?? '') === '' && ColumnDefault::isExpression($c)) unset($input[$c['name']]);
            }
        }
        $payload = $this->preparePayload($columns, $input);
        if (empty($payload)) {
            throw new RuntimeException('No values provided.');
        }
        $payload = $this->applyHashedCasts($table, $payload);
        $cols = array_map(fn ($c) => $driver->quoteIdentifier($c), array_keys($payload));
        $payload = $this->withNulls($driver, $columns, $payload);
        $isSql = fn ($value) => $value instanceof Expression;
        $placeholders = array_map(fn ($v) => $isSql($v) ? $v->getValue($driver->connection()->getQueryGrammar()) : '?', array_values($payload));
        $sql = 'INSERT INTO ' . $driver->quoteIdentifier($table)
            . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $driver->connection()->insert($sql, array_values(array_filter($payload, fn ($v) => ! $isSql($v))));

        // Try to return the PK of the inserted row
        $pk = $this->schema->primaryKey($connection, $table);
        $pkValues = [];
        if (count($pk) === 1 && ! isset($payload[$pk[0]])) {
            $id = $driver->connection()->getPdo()->lastInsertId();
            if ($id) $pkValues[$pk[0]] = $id;
        } else {
            foreach ($pk as $c) {
                if (array_key_exists($c, $payload)) $pkValues[$c] = $payload[$c];
            }
        }

        $this->logger()->log('row_created', "Inserted row into {$table}", [
            'connection' => $connection,
            'table' => $table,
            'pk' => $pkValues,
            'attributes' => array_map(fn ($v) => $isSql($v) ? '(binary)' : $v, $payload),
        ]);

        return $pkValues;
    }

    public function update(string $connection, string $table, array $pkValues, array $input): int
    {
        $this->assertWritable($connection);

        return $this->journal()->group($connection, 'update', $table, fn () => $this->applyUpdate($connection, $table, $pkValues, $input));
    }

    protected function applyUpdate(string $connection, string $table, array $pkValues, array $input): int
    {
        if (empty($pkValues)) throw new RuntimeException('Cannot update: no primary key.');
        $driver = $this->cm->driver($connection);
        $columns = $this->schema->writableColumns($connection, $table);
        // The form sends every column, so a computed one is only wrong on its own.
        $computed = $this->schema->generatedColumns($connection, $table);
        if ($computed !== [] && $input !== [] && array_diff(array_keys($input), $computed) === []) {
            throw new RuntimeException('[' . implode(', ', array_keys($input)) . '] is computed by the database, so it can\'t be changed.');
        }
        $pkCols = array_keys($pkValues);

        $payload = $this->preparePayload($columns, $input);
        // Don't touch PK columns in SET unless user explicitly changed them.
        foreach ($pkCols as $c) {
            if (array_key_exists($c, $payload) && (string) $payload[$c] === (string) $pkValues[$c]) {
                unset($payload[$c]);
            }
        }
        if (empty($payload)) {
            return 0;
        }

        $payload = $this->applyHashedCasts($table, $payload);
        $before = $this->journal()->isRecording() ? $this->readRow($connection, $table, $pkValues) : null;
        $oldRow = $this->fetchRow($connection, $table, $pkValues, $before);

        $sets = [];
        $bindings = [];
        foreach ($this->withNulls($driver, $columns, $payload) as $col => $val) {
            $isSql = $val instanceof Expression;
            $sets[] = $driver->quoteIdentifier($col) . ' = ' . ($isSql ? $val->getValue($driver->connection()->getQueryGrammar()) : '?');
            if (! $isSql) $bindings[] = $val;
        }
        [$whereSql, $pkBindings] = PkClause::build($driver, $pkValues);
        $sql = 'UPDATE ' . $driver->quoteIdentifier($table)
            . ' SET ' . implode(', ', $sets)
            . ' WHERE ' . $whereSql;
        $affected = $driver->connection()->update($sql, array_merge($bindings, $pkBindings));

        if ($affected > 0 && $before !== null) {
            // Compare what the database stored, including columns it set itself.
            $newPk = array_merge($pkValues, array_intersect_key($payload, $pkValues));
            $after = $this->readRow($connection, $table, $newPk);
            if ($after !== null) {
                // A generated column follows by itself, and can't be written back.
                $changed = array_filter(
                    array_diff_key($before, array_flip($computed)),
                    fn ($old, $col) => $old !== $after[$col],
                    ARRAY_FILTER_USE_BOTH
                );
                if ($changed !== []) $this->journal()->record($table, $newPk, $changed, array_intersect_key($after, $changed));
            }
        }

        if ($affected > 0) {
            // Spatie convention: only the columns that actually changed end up
            // in the log, mirrored across `attributes` (new) and `old`.
            $changedNew = [];
            $changedOld = [];
            foreach ($payload as $col => $newVal) {
                $oldVal = $oldRow[$col] ?? null;
                if ((string) $oldVal !== (string) $newVal) {
                    $changedNew[$col] = $newVal;
                    $changedOld[$col] = $oldVal;
                }
            }
            if (! empty($changedNew)) {
                $this->logger()->log('row_updated', "Updated row in {$table}", [
                    'connection' => $connection,
                    'table' => $table,
                    'pk' => $pkValues,
                    'attributes' => $changedNew,
                    'old' => $changedOld,
                    'affected' => $affected,
                ]);
            }
        }
        return $affected;
    }

    /**
     * Delete a single row. $fkMode controls foreign-key handling:
     *   'none'           — plain DELETE (errors if referenced elsewhere).
     *   'disable_checks' — turn FK constraint checks off for the delete; rows
     *                      in other tables that referenced it are orphaned.
     *   'cascade'        — first delete rows in other tables that reference
     *                      THIS row (recursively), then the row itself.
     */
    public function delete(string $connection, string $table, array $pkValues, string $fkMode = 'none'): int
    {
        $this->assertWritable($connection);
        if (empty($pkValues)) throw new RuntimeException('Cannot delete: no primary key.');

        return $this->journal()->group($connection, 'delete', $table, fn () => $this->applyDelete($connection, $table, $pkValues, $fkMode));
    }

    protected function applyDelete(string $connection, string $table, array $pkValues, string $fkMode): int
    {
        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();

        $before = $this->journal()->isRecording() ? $this->readRow($connection, $table, $pkValues) : null;
        $oldRow = $this->fetchRow($connection, $table, $pkValues, $before);
        // Rows the database itself will delete or unlink along with this one.
        $linked = $before !== null && $fkMode === 'none' ? $this->referencingTables($connection, $table, $before) : [];

        [$where, $bindings] = PkClause::build($driver, $pkValues);
        $sql = 'DELETE FROM ' . $driver->quoteIdentifier($table) . ' WHERE ' . $where;

        $related = [];
        if ($fkMode === 'cascade') {
            $affected = (int) $conn->transaction(function () use ($connection, $table, $pkValues, $sql, $bindings, $conn, &$related) {
                foreach ($this->schema->incomingForeignKeys($connection, $table) as $fk) {
                    $child = $fk['table'] ?? null;
                    if (! $child || $child === $table) continue;
                    // The value referenced by the child rows — read straight from
                    // the row (independent of activity logging / capture_old_values).
                    $refVal = $this->cm->table($connection, $table)->where($pkValues)->value($fk['foreign_column']);
                    if ($refVal === null) continue;
                    $n = $this->deleteWhereCascade($connection, $child, $fk['column'], $refVal, [$table]);
                    if ($n > 0) $related[$child] = ($related[$child] ?? 0) + $n;
                }
                return $conn->delete($sql, $bindings);
            });
        } elseif ($fkMode === 'disable_checks') {
            $affected = (int) $conn->getSchemaBuilder()->withoutForeignKeyConstraints(fn () => $conn->delete($sql, $bindings));
        } else {
            $affected = (int) $conn->delete($sql, $bindings);
        }

        if ($affected > 0) {
            if ($before !== null) {
                $this->journal()->record($table, $pkValues, $before, null);
                // Still pointing here means they were left alone, as with checks turned off.
                foreach (array_diff($linked, $this->referencingTables($connection, $table, $before)) as $child) {
                    $this->journal()->sideEffect($child);
                }
            }
            $this->logger()->log('row_deleted', "Deleted row from {$table}", array_merge([
                'connection' => $connection,
                'table' => $table,
                'pk' => $pkValues,
                'old' => $oldRow,
                'affected' => $affected,
                'fk_mode' => $fkMode,
            ], $related ? ['related' => $related] : []));
        }
        return $affected;
    }

    /**
     * Recursively delete rows in $table where $column = $value, deleting any
     * rows that reference them first. $stack guards against FK cycles.
     */
    protected function deleteWhereCascade(string $connection, string $table, string $column, mixed $value, array $stack): int
    {
        $conn = $this->cm->driver($connection)->connection();

        if (! in_array($table, $stack, true)) {
            foreach ($this->schema->incomingForeignKeys($connection, $table) as $fk) {
                $child = $fk['table'] ?? null;
                if (! $child || $child === $table) continue;
                $refVals = $this->cm->table($connection, $table)->where($column, $value)->distinct()->pluck($fk['foreign_column'])->all();
                foreach ($refVals as $rv) {
                    if ($rv === null) continue;
                    $this->deleteWhereCascade($connection, $child, $fk['column'], $rv, array_merge($stack, [$table]));
                }
            }
        }

        if ($this->journal()->isRecording()) {
            $pk = array_flip($this->schema->primaryKey($connection, $table));
            $limit = (int) config('dblens.undo.max_rows', 500) + 1;
            foreach ($this->cm->table($connection, $table)->where($column, $value)->limit($limit)->get() as $row) {
                $row = Row::from($row);
                $this->journal()->record($table, array_intersect_key($row, $pk), $row, null);
            }
        }

        return (int) $this->cm->table($connection, $table)->where($column, $value)->delete();
    }

    /**
     * Bulk delete using a list of PK value sets. Wrapped in a transaction.
     * @param  array<int,array<string,mixed>>  $pkSets
     */
    public function bulkDelete(string $connection, string $table, array $pkSets, string $fkMode = 'none'): int
    {
        $this->assertWritable($connection);

        return $this->journal()->group($connection, 'bulk_delete', $table, fn () => $this->applyBulkDelete($connection, $table, $pkSets, $fkMode));
    }

    protected function applyBulkDelete(string $connection, string $table, array $pkSets, string $fkMode): int
    {
        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();
        $deleted = 0;
        // disable_checks is applied once around the whole loop; cascade is
        // handled per-row by ::delete(); 'none' deletes plainly.
        $perRow = $fkMode === 'cascade' ? 'cascade' : 'none';
        $loop = function () use (&$deleted, $pkSets, $connection, $table, $perRow) {
            foreach ($pkSets as $pk) {
                if (!is_array($pk) || empty($pk)) continue;
                $deleted += $this->delete($connection, $table, $pk, $perRow);
            }
        };

        $conn->beginTransaction();
        try {
            if ($fkMode === 'disable_checks') {
                $conn->getSchemaBuilder()->withoutForeignKeyConstraints($loop);
            } else {
                $loop();
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        // Single aggregate entry alongside the per-row entries already logged
        // by ::delete() — useful for "bulk operation" auditing without losing
        // detail.
        $this->logger()->log('row_bulk_deleted', "Bulk-deleted {$deleted} row(s) from {$table}", [
            'connection' => $connection,
            'table' => $table,
            'count' => $deleted,
            'fk_mode' => $fkMode,
            'pk_sample' => array_slice($pkSets, 0, 10),
        ]);

        $this->refreshStats($connection, $table);
        return $deleted;
    }

    /**
     * Soft-delete a set of rows: set the soft-delete column to NOW() instead
     * of removing them. Mirrors the single-row soft delete (cell update) for
     * each selected row, wrapped in one transaction.
     *
     * @param  array<int,array<string,mixed>>  $pkSets
     */
    public function bulkSoftDelete(string $connection, string $table, array $pkSets, string $column = 'deleted_at'): int
    {
        $this->assertWritable($connection);

        return $this->journal()->group($connection, 'bulk_soft_delete', $table, fn () => $this->applyBulkSoftDelete($connection, $table, $pkSets, $column));
    }

    protected function applyBulkSoftDelete(string $connection, string $table, array $pkSets, string $column): int
    {
        $driver = $this->cm->driver($connection);
        $now = now()->format('Y-m-d H:i:s');
        $affected = 0;
        $driver->connection()->beginTransaction();
        try {
            foreach ($pkSets as $pk) {
                if (!is_array($pk) || empty($pk)) continue;
                $affected += $this->update($connection, $table, $pk, [$column => $now]);
            }
            $driver->connection()->commit();
        } catch (\Throwable $e) {
            $driver->connection()->rollBack();
            throw $e;
        }

        $this->logger()->log('row_bulk_soft_deleted', "Soft-deleted {$affected} row(s) in {$table}", [
            'connection' => $connection,
            'table' => $table,
            'column' => $column,
            'count' => $affected,
            'pk_sample' => array_slice($pkSets, 0, 10),
        ]);

        $this->refreshStats($connection, $table);
        return $affected;
    }

    /**
     * Insert a copy of an existing row. Auto-increment / single-column integer
     * primary keys are dropped so the database assigns fresh ones. Returns the
     * new row's primary-key map (same shape as ::insert()).
     */
    public function duplicate(string $connection, string $table, array $pkValues): array
    {
        $this->assertWritable($connection);
        $driver = $this->cm->driver($connection);
        [$where, $bindings] = PkClause::build($driver, $pkValues);
        $row = $driver->connection()->selectOne(
            'SELECT * FROM ' . $driver->quoteIdentifier($table) . ' WHERE ' . $where . $driver->page(1),
            $bindings
        );
        if (! $row) {
            throw new RuntimeException('Row not found.');
        }

        $data = Row::exact(Row::from($row));
        $pk = $this->schema->primaryKey($connection, $table);
        foreach ($this->schema->columns($connection, $table) as $c) {
            $name = $c['name'];
            $isAutoInc = stripos((string) ($c['extra'] ?? ''), 'auto_increment') !== false;
            $isIntPk = count($pk) === 1 && in_array($name, $pk, true) && preg_match('/int/i', (string) $c['type']);
            if ($isAutoInc || $isIntPk) {
                unset($data[$name]);
            } elseif (array_key_exists($name, $data)) {
                $data[$name] = Literal::bindable($driver, $data[$name], (string) $c['type']);
            }
        }

        return $this->insert($connection, $table, $data);
    }

    /**
     * Set a single column to the same value across a set of rows. Each row is
     * routed through ::update() (so casts / hashing / coercion apply), wrapped
     * in one transaction. Returns the number of rows actually changed.
     *
     * @param  array<int,array<string,mixed>>  $pkSets
     */
    public function bulkUpdate(string $connection, string $table, array $pkSets, string $column, mixed $value): int
    {
        $this->assertWritable($connection);

        return $this->journal()->group($connection, 'bulk_update', $table, fn () => $this->applyBulkUpdate($connection, $table, $pkSets, $column, $value));
    }

    protected function applyBulkUpdate(string $connection, string $table, array $pkSets, string $column, mixed $value): int
    {
        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();
        $affected = 0;
        $conn->beginTransaction();
        try {
            foreach ($pkSets as $pk) {
                if (!is_array($pk) || empty($pk)) continue;
                $affected += $this->update($connection, $table, $pk, [$column => $value]);
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $this->logger()->log('row_bulk_updated', "Bulk-updated {$column} on {$affected} row(s) in {$table}", [
            'connection' => $connection,
            'table' => $table,
            'column' => $column,
            'value' => $value,
            'count' => $affected,
            'pk_sample' => array_slice($pkSets, 0, 10),
        ]);

        return $affected;
    }

    /**
     * Insert $count rows of Faker-generated data. Auto-increment keys are left
     * to the DB; foreign-key columns are filled with a random existing value
     * from the referenced table (or NULL when nullable). Batched in one
     * transaction. Requires fakerphp/faker.
     */
    public function generateFake(string $connection, string $table, int $count): int
    {
        $this->assertWritable($connection);
        $count = max(1, min($count, 1000));

        if (! class_exists(\Faker\Factory::class)) {
            throw new RuntimeException('Faker is not installed. Run: composer require fakerphp/faker --dev');
        }
        $faker = \Faker\Factory::create();

        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();
        $columns = $this->schema->writableColumns($connection, $table);
        $pk = $this->schema->primaryKey($connection, $table);
        $fkByCol = array_column($this->schema->foreignKeys($connection, $table), null, 'column');

        // Pre-fetch candidate values for each FK column once.
        $fkCandidates = [];
        foreach ($fkByCol as $col => $fk) {
            $fkCandidates[$col] = $this->cm->table($connection, $fk['foreign_table'])->limit(500)->pluck($fk['foreign_column'])->all();
        }

        // Columns the DB assigns itself.
        $skip = [];
        foreach ($columns as $c) {
            $name = $c['name'];
            $isAutoInc = stripos((string) ($c['extra'] ?? ''), 'auto_increment') !== false;
            $isIntPk = count($pk) === 1 && in_array($name, $pk, true) && preg_match('/int/i', (string) $c['type']);
            if ($isAutoInc || $isIntPk) $skip[$name] = true;
        }

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $row = $this->fakeRow($faker, $columns, $skip, $fkByCol, $fkCandidates);
            foreach ($columns as $c) if (array_key_exists($c['name'], $row)) $row[$c['name']] = Literal::bindable($driver, $row[$c['name']], (string) $c['type']);
            $rows[] = $row;
        }

        $conn->beginTransaction();
        try {
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->cm->table($connection, $table)->insert($chunk);
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $this->logger()->log('row_generated', "Generated {$count} fake row(s) in {$table}", [
            'connection' => $connection,
            'table' => $table,
            'count' => $count,
        ]);

        $this->refreshStats($connection, $table);
        return $count;
    }

    /**
     * @param  array<int,array<string,mixed>>  $columns
     * @param  array<string,true>  $skip
     */
    protected function fakeRow(\Faker\Generator $faker, array $columns, array $skip, array $fkByCol, array $fkCandidates): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $row = [];
        foreach ($columns as $c) {
            $name = $c['name'];
            if (isset($skip[$name]) || $name === 'deleted_at') continue;
            if (in_array($name, ['created_at', 'updated_at'], true)) {
                $row[$name] = $now;
                continue;
            }
            if (isset($fkByCol[$name])) {
                $cands = $fkCandidates[$name] ?? [];
                if (! empty($cands)) {
                    $row[$name] = $cands[array_rand($cands)];
                } elseif (! empty($c['nullable'])) {
                    $row[$name] = null;
                } else {
                    throw new RuntimeException("Cannot generate rows: referenced table for [{$name}] is empty.");
                }
                continue;
            }
            $val = ColumnFaker::value($faker, $c);
            // Respect a declared string length, e.g. varchar(20).
            // The number in datetime(3) is something else.
            $length = preg_match('/^tiny(text|blob)/i', (string) $c['type']) ? 255 : (preg_match('/(?:char|binary)\w*\((\d+)\)/i', (string) $c['type'], $m) ? (int) $m[1] : null);
            if (is_string($val) && $length !== null) $val = mb_substr($val, 0, $length);
            $row[$name] = $val;
        }

        return $row;
    }
}
