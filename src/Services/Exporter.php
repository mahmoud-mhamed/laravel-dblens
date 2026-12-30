<?php

namespace MahmoudMhamed\DbLens\Services;

use Generator;
use MahmoudMhamed\DbLens\Support\MaskedColumns;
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
                default => $this->withoutForeignKeys($stream, $connection, fn () => $this->writeSqlTable($stream, $connection, $table, $whereSql === '', true, $whereSql, $bindings)),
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
                fwrite($stream, ($count ? ",\n  " : "\n  ") . json_encode($row, self::JSON_FLAGS));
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
        $structureSet = array_flip($structureTables);
        $dataSet = array_flip($dataTables);
        $order = array_values(array_unique(array_merge($structureTables, $dataTables)));
        $tablesAll = array_map(fn ($t) => $t['name'], $this->schema->tables($connection));
        $valid = array_intersect($order, $tablesAll);

        fwrite($stream, "-- DbLens export\n-- Database: {$this->cm->databaseName($connection)}\n-- Generated: " . date('c') . "\n");
        fwrite($stream, "-- Structure: " . count($structureSet) . " table(s) · Data: " . count($dataSet) . " table(s)\n\n");

        $this->withoutForeignKeys($stream, $connection, function () use ($stream, $connection, $valid, $structureSet, $dataSet) {
            foreach ($valid as $t) {
                $withCreate = isset($structureSet[$t]);
                $withData = isset($dataSet[$t]);
                fwrite($stream, "\n-- ───────── {$t} ─────────\n");
                $this->writeSqlTable($stream, $connection, $t, $withCreate, $withData);
            }
        });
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
                fwrite($stream, $sep . '    ' . json_encode($row, self::JSON_FLAGS));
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
            $this->withoutForeignKeys($stream, $connection, function () use ($stream, $connection, $tables) {
                foreach ($tables as $t) {
                    fwrite($stream, "\n-- ───────── {$t} ─────────\n");
                    $this->writeSqlTable($stream, $connection, $t, true);
                }
            });
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/sql',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** PHP writes false as nothing, which reads back as empty. */
    private function csvValue(mixed $value): mixed
    {
        return is_bool($value) ? (int) $value : $value;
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
            fwrite($stream, $prefix . '  ' . json_encode($row, self::JSON_FLAGS));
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
                'PRAGMA foreign_keys = OFF',
                'PRAGMA foreign_keys = ' . (int) $driver->connection()->scalar('PRAGMA foreign_keys'),
            ],
            default => [null, null],
        };

        if ($off) fwrite($stream, "{$off};\n");
        $write();
        if ($restore) fwrite($stream, "{$restore};\n");
    }

    protected function writeSqlTable($stream, string $connection, string $table, bool $withCreate, bool $withData = true, string $whereSql = '', array $bindings = []): void
    {
        $driver = $this->cm->driver($connection);
        $qt = $driver->quoteIdentifier($table);

        if ($withCreate) {
            $ddl = $driver->createTableSql($table);
            if ($ddl) {
                fwrite($stream, "DROP TABLE IF EXISTS {$qt};\n");
                fwrite($stream, rtrim($ddl, ";\n") . ";\n\n");
            }
        }

        if (! $withData) {
            return;
        }

        $columns = $this->schema->writableColumns($connection, $table);
        $colNames = array_map(fn ($c) => $c['name'], $columns);
        $quotedCols = implode(', ', array_map(fn ($c) => $driver->quoteIdentifier($c), $colNames));
        $types = array_column($columns, 'type', 'name');

        $hidden = config('dblens.mask_exports', true) ? array_filter($colNames, MaskedColumns::has(...)) : [];
        if ($hidden !== []) {
            fwrite($stream, '-- Values left out (dblens.mask_exports): ' . implode(', ', $hidden) . "\n");
        }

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
                fwrite($stream, "INSERT INTO {$qt} ({$quotedCols}) VALUES\n  " . implode(",\n  ", $batch) . ";\n");
                $batch = [];
            }
        }
        if (! empty($batch)) {
            fwrite($stream, "INSERT INTO {$qt} ({$quotedCols}) VALUES\n  " . implode(",\n  ", $batch) . ";\n");
        }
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
