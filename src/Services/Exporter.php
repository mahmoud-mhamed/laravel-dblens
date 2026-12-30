<?php

namespace MahmoudMhamed\DbLens\Services;

use Generator;
use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;
use MahmoudMhamed\DbLens\Support\MaskedColumns;
use MahmoudMhamed\DbLens\Support\Row;
use MahmoudMhamed\DbLens\Support\Sql\Literal;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Exporter
{
    /** Binary values would otherwise make json_encode() fail and drop the row. */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private ?\Closure $onRow = null;

    public function __construct(
        protected ConnectionManager $cm,
        protected SchemaInspector $schema,
        protected QueryRunner $runner,
    ) {}

    public function tableResponse(string $connection, string $table, string $format, array $options = []): StreamedResponse
    {
        $format = strtolower($format);
        $suffix = ! empty($options['filters']) || ! empty($options['search']) ? '-filtered' : '';
        $filename = sprintf('%s-%s%s-%s.%s', $connection, $table, $suffix, date('Ymd-His'), $format);
        $mime = match ($format) {
            'csv' => 'text/csv',
            'json' => 'application/json',
            default => 'application/sql',
        };

        // Resolve filter SQL once so we can reuse during streaming. A filtered SQL
        // dump has no DROP / CREATE: restoring it would lose the rows left out.
        [$whereSql, $bindings] = $this->resolveWhere($connection, $table, $options);

        return new StreamedResponse(function () use ($connection, $table, $format, $whereSql, $bindings) {
            $stream = fopen('php://output', 'w');
            match ($format) {
                'csv' => $this->writeCsv($stream, $connection, $table, $whereSql, $bindings),
                'json' => $this->writeJson($stream, $connection, $table, $whereSql, $bindings),
                default => $this->writeSqlTables($stream, $connection, $whereSql === '' ? [$table] : [], [$table], $whereSql, $bindings),
            };
            fclose($stream);
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    protected function resolveWhere(string $connection, string $table, array $options): array
    {
        $filters = (array) ($options['filters'] ?? []);
        $search = (string) ($options['search'] ?? '');
        if (empty($filters) && $search === '') {
            return ['', []];
        }
        $driver = $this->cm->driver($connection);
        $columns = $this->schema->columns($connection, $table);
        return $this->runner->buildWhere($driver, $columns, $filters, $search);
    }

    /**
     * Write already-fetched rows to a file as CSV or JSON, one at a time.
     *
     * @param  iterable<int,array<string,mixed>>  $rows
     */
    public function writeRows($stream, iterable $rows, string $format): int
    {
        $count = 0;
        if ($format === 'json') fwrite($stream, '[');
        foreach ($rows as $row) {
            if ($format === 'json') {
                fwrite($stream, ($count ? ",\n  " : "\n  ") . $this->json($row));
            } else {
                if ($count === 0) fputcsv($stream, array_keys($row), escape: '');
                fputcsv($stream, array_map($this->csvValue(...), $row), escape: '');
            }
            $count++;
        }
        if ($format === 'json') fwrite($stream, "\n]\n");

        return $count;
    }

    /**
     * Dispatch to the right format-specific custom exporter.
     */
    public function custom(string $connection, array $structureTables, array $dataTables, string $format = 'sql')
    {
        $format = strtolower($format);
        return match ($format) {
            'csv' => $this->customCsvZipResponse($connection, $dataTables),
            'json' => $this->customJsonResponse($connection, $dataTables),
            default => $this->customResponse($connection, $structureTables, $dataTables),
        };
    }

    /**
     * Stream a customized SQL dump.
     *
     * @param  array<int,string>  $structureTables  tables whose CREATE TABLE should be included
     * @param  array<int,string>  $dataTables       tables whose INSERTs should be included
     */
    public function customResponse(string $connection, array $structureTables, array $dataTables): StreamedResponse
    {
        $filename = sprintf('%s-%s-%s.sql', $connection, $this->cm->databaseName($connection), date('Ymd-His'));

        return new StreamedResponse(function () use ($connection, $structureTables, $dataTables) {
            $stream = fopen('php://output', 'w');
            $this->writeSqlDump($stream, $connection, $structureTables, $dataTables);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/sql',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Build a ZIP of CSV files (one per selected table) and stream it.
     * @param  array<int,string>  $dataTables
     */
    public function customCsvZipResponse(string $connection, array $dataTables): StreamedResponse
    {
        $filename = sprintf('%s-%s-%s.zip', $connection, $this->cm->databaseName($connection), date('Ymd-His'));
        $tablesAll = array_map(fn ($t) => $t['name'], $this->schema->tables($connection));
        $valid = array_values(array_intersect($dataTables, $tablesAll));

        return new StreamedResponse(function () use ($connection, $valid) {
            $tmp = tempnam(sys_get_temp_dir(), 'dblens-csv-');
            $this->writeCsvZip($tmp, $connection, $valid);
            readfile($tmp);
            @unlink($tmp);
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Stream a single JSON file like { "tableA": [...], "tableB": [...] }.
     * @param  array<int,string>  $dataTables
     */
    public function customJsonResponse(string $connection, array $dataTables): StreamedResponse
    {
        $filename = sprintf('%s-%s-%s.json', $connection, $this->cm->databaseName($connection), date('Ymd-His'));
        $tablesAll = array_map(fn ($t) => $t['name'], $this->schema->tables($connection));
        $valid = array_values(array_intersect($dataTables, $tablesAll));

        return new StreamedResponse(function () use ($connection, $valid) {
            $stream = fopen('php://output', 'w');
            $this->writeJsonDump($stream, $connection, $valid);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Write a custom export to a file instead of a response.
     *
     * @param  ?callable(int):void  $progress  told how many rows are done
     * @return int rows written
     */
    public function writeCustom(string $path, string $connection, array $structureTables, array $dataTables, string $format, ?callable $progress = null): int
    {
        $rows = 0;
        $this->onRow = function () use (&$rows, $progress) {
            if (++$rows % 200 === 0 && $progress) $progress($rows);
        };
        $valid = array_values(array_intersect($dataTables, array_column($this->schema->tables($connection), 'name')));

        try {
            if ($format === 'csv') {
                $this->writeCsvZip($path, $connection, $valid);
            } else {
                $stream = fopen($path, 'wb');
                $format === 'json'
                    ? $this->writeJsonDump($stream, $connection, $valid)
                    : $this->writeSqlDump($stream, $connection, $structureTables, $dataTables);
                fclose($stream);
            }
        } finally {
            $this->onRow = null;
        }

        return $rows;
    }

    protected function writeSqlDump($stream, string $connection, array $structureTables, array $dataTables): void
    {
        $tables = array_column($this->schema->tables($connection), 'name');
        $structure = array_values(array_intersect(array_unique($structureTables), $tables));
        $data = array_values(array_intersect(array_unique($dataTables), $tables));

        fwrite($stream, "-- DbLens export\n-- Database: {$this->cm->databaseName($connection)}\n-- Generated: " . date('c') . "\n");
        fwrite($stream, "-- Structure: " . count($structure) . " table(s) · Data: " . count($data) . " table(s)\n\n");

        $this->writeSqlTables($stream, $connection, $structure, $data);
    }

    protected function writeJsonDump($stream, string $connection, array $valid): void
    {
        fwrite($stream, "{\n");
        $firstTable = true;
        foreach ($valid as $table) {
            $prefix = $firstTable ? '' : ",\n";
            fwrite($stream, $prefix . '  ' . json_encode($table) . ": [");
            $firstRow = true;
            foreach ($this->rowGenerator($connection, $table) as $row) {
                $sep = $firstRow ? "\n" : ",\n";
                fwrite($stream, $sep . '    ' . $this->json($row));
                $firstRow = false;
            }
            fwrite($stream, ($firstRow ? '' : "\n  ") . ']');
            $firstTable = false;
        }
        fwrite($stream, "\n}\n");
    }

    /** A ZIP with one CSV file per table. */
    protected function writeCsvZip(string $path, string $connection, array $valid): void
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $parts = [];
        foreach ($valid as $table) {
            $parts[] = $part = tempnam(sys_get_temp_dir(), 'dblens-csv-row-');
            $stream = fopen($part, 'w');
            $this->writeCsv($stream, $connection, $table);
            fclose($stream);
            $zip->addFile($part, $table . '.csv');
        }
        $zip->close();
        // Read by close(), so not before it. Only this request's: another export may be running.
        foreach ($parts as $part) @unlink($part);
    }

    public function databaseResponse(string $connection): StreamedResponse
    {
        $filename = sprintf('%s-%s-%s.sql', $connection, $this->cm->databaseName($connection), date('Ymd-His'));
        $tables = array_map(fn ($t) => $t['name'], $this->schema->tables($connection));

        return new StreamedResponse(function () use ($connection, $tables) {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "-- DbLens export\n-- Database: {$this->cm->databaseName($connection)}\n-- Generated: " . date('c') . "\n\n");
            $this->writeSqlTables($stream, $connection, $tables, $tables);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/sql',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** JSON has no NaN or Infinity, and json_encode() gives up on them. */
    private function json(array $row): string
    {
        return json_encode(array_map(fn ($v) => is_float($v) && ! is_finite($v) ? Row::float($v) : $v, $row), self::JSON_FLAGS);
    }

    /** PHP writes false as nothing, and a float with 14 digits. */
    private function csvValue(mixed $value): mixed
    {
        return is_bool($value) ? (int) $value : (is_float($value) ? Row::float($value) : $value);
    }

    protected function writeCsv($stream, string $connection, string $table, string $whereSql = '', array $bindings = []): void
    {
        $columns = $this->schema->columns($connection, $table);
        $colNames = array_map(fn ($c) => $c['name'], $columns);
        fputcsv($stream, $colNames, escape: '');
        foreach ($this->rowGenerator($connection, $table, $whereSql, $bindings) as $row) {
            $out = [];
            foreach ($colNames as $c) {
                $out[] = $this->csvValue($row[$c] ?? '');
            }
            fputcsv($stream, $out, escape: '');
        }
    }

    protected function writeJson($stream, string $connection, string $table, string $whereSql = '', array $bindings = []): void
    {
        fwrite($stream, "[");
        $first = true;
        foreach ($this->rowGenerator($connection, $table, $whereSql, $bindings) as $row) {
            $prefix = $first ? "\n" : ",\n";
            fwrite($stream, $prefix . '  ' . $this->json($row));
            $first = false;
        }
        fwrite($stream, "\n]\n");
    }

    /**
     * Turn foreign-key checks off around a dump. Tables are written by name, so
     * a table can come before the one it references, or be dropped after it.
     */
    protected function withoutForeignKeys($stream, string $connection, callable $write): void
    {
        $driver = $this->cm->driver($connection);
        [$off, $restore] = match ($driver->name()) {
            'mysql' => [
                'SET @DBLENS_FK = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0',
                'SET FOREIGN_KEY_CHECKS = @DBLENS_FK',
            ],
            'sqlite' => [
                // The first does nothing inside a transaction, the second nothing outside of one.
                "PRAGMA foreign_keys = OFF;\nPRAGMA defer_foreign_keys = ON",
                'PRAGMA foreign_keys = ' . (int) $driver->connection()->scalar('PRAGMA foreign_keys'),
            ],
            default => [null, null],
        };

        if ($off) fwrite($stream, "{$off};\n");
        $write();
        if ($restore) fwrite($stream, "{$restore};\n");
    }

    /**
     * Write tables as SQL. Whatever ties them together, such as foreign keys and
     * views, goes around all of them, so that they can be restored in any order.
     *
     * @param  array<int,string>  $structure  tables to drop and create
     * @param  array<int,string>  $data  tables whose rows to write
     */
    protected function writeSqlTables($stream, string $connection, array $structure, array $data, string $whereSql = '', array $bindings = []): void
    {
        $driver = $this->cm->driver($connection);
        $tables = array_values(array_unique(array_merge($structure, $data)));
        $views = $driver->viewSql($structure);
        $triggers = $structure === [] ? [] : $this->triggers($driver);
        $keys = [];

        $this->withoutForeignKeys($stream, $connection, function () use ($stream, $connection, $driver, $tables, $structure, $data, $whereSql, $bindings, $views, $triggers, &$keys) {
            $this->writeStatements($stream, $connection, $views['drop']);
            foreach ($this->parentsFirst($driver, $tables) as $table) {
                fwrite($stream, "\n-- ───────── {$table} ─────────\n");
                $sql = in_array($table, $structure, true) ? $driver->tableSql($table) : null;
                if ($sql) {
                    $this->writeStatements($stream, $connection, array_slice($sql['drop'], 0, -1));
                    foreach ([end($sql['drop']), ...$sql['create']] as $statement) fwrite($stream, rtrim($statement, ";\n") . ";\n");
                    fwrite($stream, "\n");
                    if (isset($triggers[$table])) fwrite($stream, '-- Triggers are left out: ' . implode(', ', $triggers[$table]) . "\n");
                } elseif (in_array($table, $structure, true)) {
                    fwrite($stream, "-- Its structure is left out.\n");
                }
                if (in_array($table, $data, true)) $this->writeSqlRows($stream, $connection, $table, $whereSql, $bindings);
                if ($sql) {
                    foreach ($sql['indexes'] as $statement) fwrite($stream, "{$statement};\n");
                    array_push($keys, ...$sql['keys']);
                }
            }
            // A key between two of the tables belongs to both.
            if ($keys !== [] || $views['create'] !== []) fwrite($stream, "\n");
            $this->writeStatements($stream, $connection, array_unique($keys));
            $this->writeStatements($stream, $connection, $views['create']);
        });
    }

    /** Statements that involve other tables, without those that would name a hidden one. */
    private function writeStatements($stream, string $connection, array $statements): void
    {
        foreach ($statements as $sql) {
            fwrite($stream, $this->schema->mentionsHidden($connection, $sql) ? "-- A statement is left out here, since it names a hidden table.\n" : "{$sql};\n");
        }
    }

    /** @return array<string,array<int,string>> table => names */
    private function triggers(DriverInterface $driver): array
    {
        $names = [];
        try {
            foreach ($driver->triggers() as $trigger) $names[$trigger['table']][$trigger['name']] = $trigger['name'];
        } catch (\Throwable) {
            // Seeing them can take a right of its own.
        }

        return $names;
    }

    /**
     * Where foreign keys can't be turned off, a table has to come after those it references.
     *
     * @param  array<int,string>  $tables
     * @return array<int,string>
     */
    private function parentsFirst(DriverInterface $driver, array $tables): array
    {
        if (! in_array($driver->name(), ['pgsql', 'sqlsrv'], true)) return $tables;
        $parents = [];
        foreach ($driver->allForeignKeys() as $fk) $parents[$fk['table']][] = $fk['foreign_table'];

        $sorted = $seen = [];
        $add = function (string $table) use (&$add, &$sorted, &$seen, $parents, $tables) {
            if (isset($seen[$table]) || ! in_array($table, $tables, true)) return;
            $seen[$table] = true;
            foreach ($parents[$table] ?? [] as $parent) $add($parent);
            $sorted[] = $table;
        };
        array_map($add, $tables);

        return $sorted;
    }

    private function writeSqlRows($stream, string $connection, string $table, string $whereSql = '', array $bindings = []): void
    {
        $driver = $this->cm->driver($connection);
        $columns = $this->schema->writableColumns($connection, $table);
        $colNames = array_map(fn ($c) => $c['name'], $columns);
        $types = array_column($columns, 'type', 'name');
        $identity = array_filter($columns, fn ($c) => str_contains((string) $c['extra'], 'auto_increment'));
        $into = 'INSERT INTO ' . $driver->quoteIdentifier($table) . ' (' . implode(', ', array_map(fn ($c) => $driver->quoteIdentifier($c), $colNames)) . ')'
            // GENERATED ALWAYS AS IDENTITY takes no other values without this.
            . ($driver->name() === 'pgsql' && $identity !== [] ? ' OVERRIDING SYSTEM VALUE' : '') . " VALUES\n  ";

        $hidden = config('dblens.mask_exports', true) ? array_filter($colNames, MaskedColumns::has(...)) : [];
        if ($hidden !== []) {
            fwrite($stream, '-- Values left out (dblens.mask_exports): ' . implode(', ', $hidden) . "\n");
        }

        $identityInsert = $driver->name() === 'sqlsrv' && $identity !== [] ? 'SET IDENTITY_INSERT ' . $driver->quoteIdentifier($table) : null;
        if ($identityInsert) fwrite($stream, "{$identityInsert} ON;\n");

        $batch = [];
        $batchSize = 100;
        foreach ($this->rowGenerator($connection, $table, $whereSql, $bindings, mask: false) as $row) {
            if ($hidden !== []) $row = MaskedColumns::forInsert($row, $columns);
            $vals = [];
            foreach ($colNames as $c) {
                $vals[] = Literal::of($driver, $row[$c] ?? null, $types[$c]);
            }
            $batch[] = '(' . implode(', ', $vals) . ')';
            if (count($batch) >= $batchSize) {
                fwrite($stream, $into . implode(",\n  ", $batch) . ";\n");
                $batch = [];
            }
        }
        if (! empty($batch)) {
            fwrite($stream, $into . implode(",\n  ", $batch) . ";\n");
        }
        if ($identityInsert) fwrite($stream, "{$identityInsert} OFF;\n");
        // Some of the rows say nothing about where the numbers are at.
        if ($whereSql === '') foreach ($driver->sequenceSql($table) as $sql) fwrite($stream, "{$sql};\n");
        fwrite($stream, "\n");
    }

    /**
     * Yield rows one at a time to keep memory low, with masked columns hidden.
     */
    protected function rowGenerator(string $connection, string $table, string $whereSql = '', array $bindings = [], bool $mask = true): Generator
    {
        $driver = $this->cm->driver($connection);
        $mask = $mask && config('dblens.mask_exports', true);

        foreach ($driver->stream('SELECT * FROM ' . $driver->quoteIdentifier($table) . $whereSql, $bindings) as $row) {
            yield $mask ? MaskedColumns::row($row) : $row;
            if ($this->onRow) ($this->onRow)();
        }
    }
}
