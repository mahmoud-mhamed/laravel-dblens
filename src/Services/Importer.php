<?php

namespace MahmoudMhamed\DbLens\Services;

use Generator;
use Illuminate\Database\Connection;
use MahmoudMhamed\DbLens\Support\Concerns\AssertsWritable;
use RuntimeException;
use SplFileObject;

class Importer
{
    use AssertsWritable;

    protected int $chunkBytes = 1 << 20;

    public function __construct(protected ConnectionManager $cm, protected SchemaInspector $schema) {}

    /**
     * Execute an uploaded SQL dump file, one statement at a time, so its size
     * doesn't matter to memory. Strings and comments may contain `;`.
     *
     * A failed import is undone as a whole where that is possible. On MySQL and
     * MariaDB a CREATE or DROP commits by itself, and SQLite can't turn foreign
     * keys off inside a transaction. A file with those runs without one there,
     * and the error says how many statements stay applied.
     *
     * @return array{statements:int,executed:int}
     */
    public function importSql(string $connection, string $path, ?callable $progress = null): array
    {
        $this->assertWritable($connection);
        $conn = $this->cm->connection($connection);

        $maxBytes = (int) config('dblens.import.max_sql_bytes', 50 * 1024 * 1024);
        if ($maxBytes > 0 && @filesize($path) > $maxBytes) {
            $mb = (int) round($maxBytes / (1024 * 1024));
            throw new RuntimeException("SQL file exceeds the {$mb} MB import limit (configure dblens.import.max_sql_bytes to change).");
        }

        $escapes = in_array($conn->getDriverName(), ['mysql', 'mariadb'], true);
        $useTransaction = $this->fitsInTransaction($path, $conn->getDriverName());
        $executed = 0;

        $restore = $this->sessionSettings($conn);
        if ($useTransaction) $conn->beginTransaction();
        try {
            foreach ($this->statements($path, $escapes) as $offset => $sql) {
                // SQL Server forgets a SET when the prepared statement around it ends.
                $conn->getDriverName() === 'sqlsrv' ? $conn->unprepared($sql) : $conn->statement($sql);
                $executed++;
                if ($progress) $progress($offset);
            }
            if ($useTransaction) $conn->commit();
        } catch (\Throwable $e) {
            if ($useTransaction) {
                try { $conn->rollBack(); } catch (\Throwable $ignore) {}
                throw $e;
            }
            throw new RuntimeException("Stopped after {$executed} statement(s), which stay applied: {$e->getMessage()}", 0, $e);
        } finally {
            foreach ($restore as $sql) $conn->unprepared($sql);
        }

        return ['statements' => $executed, 'executed' => $executed];
    }

    /**
     * Statements that put back what dumps change for the time of their import.
     * One that stops halfway doesn't get to do so, and a queue worker goes on
     * with the same connection.
     *
     * @return array<int,string>
     */
    private function sessionSettings(Connection $conn): array
    {
        return match ($conn->getDriverName()) {
            'mysql', 'mariadb' => array_map(
                function ($name) use ($conn) {
                    $value = (string) $conn->scalar("SELECT @@SESSION.{$name}");

                    return "SET SESSION {$name} = " . (is_numeric($value) ? $value : $conn->getPdo()->quote($value));
                },
                ['foreign_key_checks', 'unique_checks', 'sql_mode', 'time_zone']
            ),
            'sqlite' => ['PRAGMA foreign_keys = ' . (int) $conn->scalar('PRAGMA foreign_keys')],
            default => [],
        };
    }

    protected function fitsInTransaction(string $path, string $driver): bool
    {
        $outside = $driver === 'pgsql'
            ? '/^(BEGIN|START|COMMIT|END|ROLLBACK|ABORT|VACUUM|(CREATE|DROP|ALTER)\s+(DATABASE|TABLESPACE|SYSTEM))\b|^(CREATE|DROP|REINDEX)\b.*\bCONCURRENTLY\b/is'
            : '/^(CREATE|ALTER|DROP|TRUNCATE|RENAME)\b/i';
        foreach ($this->statements($path, in_array($driver, ['mysql', 'mariadb'], true)) as $sql) {
            if (preg_match($outside, $sql)) return false;
        }

        return true;
    }

    /**
     * Import a CSV file into an existing table.
     * If $columnMap is empty, the CSV header row is used as the column list.
     *
     * @param  array<string,string>  $columnMap  csv_header => table_column
     * @return array{inserted:int}
     */
    public function importCsv(string $connection, string $table, string $path, array $columnMap = [], bool $hasHeader = true, string $delimiter = ',', ?callable $progress = null): array
    {
        $this->assertWritable($connection);
        $driver = $this->cm->driver($connection);
        if (! $this->schema->tableExists($connection, $table)) {
            throw new RuntimeException("Table [{$table}] not found.");
        }
        $tableColumns = array_column($this->schema->writableColumns($connection, $table), 'name');

        $file = new SplFileObject($path);
        $file->setCsvControl($delimiter, '"', '');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD);

        $header = null;
        if ($hasHeader) {
            $header = $file->current();
            $file->next();
        }

        // Determine target columns
        $targetColumns = [];
        if (! empty($columnMap)) {
            foreach ($columnMap as $csvName => $tableCol) {
                if (in_array($tableCol, $tableColumns, true)) {
                    $targetColumns[$csvName] = $tableCol;
                }
            }
        } elseif ($header) {
            foreach ($header as $h) {
                if (in_array($h, $tableColumns, true)) {
                    $targetColumns[$h] = $h;
                }
            }
        } else {
            // Without a header: the file's N columns are the table's first N, not counting computed ones.
            $targetColumns = array_slice($tableColumns, 0, count((array) $file->current()));
        }

        if (empty($targetColumns)) {
            throw new RuntimeException('No matching columns between CSV and table.');
        }

        $qCols = implode(', ', array_map(fn ($c) => $driver->quoteIdentifier($c), array_values($targetColumns)));
        $placeholders = '(' . implode(',', array_fill(0, count($targetColumns), '?')) . ')';
        $numbered = array_filter($this->schema->columns($connection, $table), fn ($c) => stripos((string) ($c['extra'] ?? ''), 'auto_increment') !== false && in_array($c['name'], $targetColumns, true)) !== [];
        $sqlPrefix = 'INSERT INTO ' . $driver->quoteIdentifier($table) . ' (' . $qCols . ')' . ($numbered ? $driver->overriding() : '') . ' VALUES ';
        $insert = fn (array $batch, array $bindings) => $numbered
            ? $driver->withOwnNumbers($table, fn () => $driver->connection()->insert($sqlPrefix . implode(',', $batch), $bindings))
            : $driver->connection()->insert($sqlPrefix . implode(',', $batch), $bindings);

        $inserted = 0;
        $batch = [];
        $bindings = [];
        $batchSize = max(1, (int) config('dblens.import.csv_batch_size', 200));
        $conn = $driver->connection();

        // Build header-index lookup for fast column extraction
        $indexMap = []; // tableColumn => csv-row index
        if ($header) {
            $headerMap = array_flip(array_map('strval', $header));
            foreach ($targetColumns as $csvKey => $tableCol) {
                $indexMap[$tableCol] = $headerMap[$csvKey] ?? null;
            }
        } else {
            foreach ($targetColumns as $idx => $tableCol) {
                $indexMap[$tableCol] = (int) $idx;
            }
        }

        $conn->beginTransaction();
        try {
            while (! $file->eof()) {
                $row = $file->current();
                $file->next();
                if (! is_array($row) || $row === [null]) continue;
                $values = [];
                foreach ($indexMap as $i) {
                    $values[] = $i === null ? null : ($row[$i] ?? null);
                }
                $batch[] = $placeholders;
                array_push($bindings, ...$values);

                if (count($batch) >= $batchSize) {
                    $insert($batch, $bindings);
                    $inserted += count($batch);
                    $batch = []; $bindings = [];
                    if ($progress) $progress((int) $file->ftell());
                }
            }
            if (! empty($batch)) {
                $insert($batch, $bindings);
                $inserted += count($batch);
            }
            // The next row that brings no number must not meet one of these.
            if ($numbered) foreach ($driver->sequenceSql($table) as $sql) $conn->statement($sql);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        return ['inserted' => $inserted];
    }

    /**
     * Read a SQL file statement by statement, without its comments.
     *
     * @param  bool  $mysql  a backslash escapes the next character inside quotes,
     *                       and `#` starts a comment
     * @return Generator<int,string>  byte offset after the statement => statement
     */
    protected function statements(string $path, bool $mysql): Generator
    {
        $file = fopen($path, 'rb');
        $statement = '';
        $data = '';
        $base = 0;      // offset of $data in the file
        $quote = null;  // the quote we are inside of
        $stops = "'\"`;-/" . ($mysql ? '#' : '');

        try {
            // $need: how many characters the next step must be able to look at.
            $fill = function (int &$i, int $need) use ($file, &$data, &$base) {
                while (strlen($data) - $i < $need && ! feof($file)) {
                    $base += $i;
                    $data = substr($data, $i) . fread($file, $this->chunkBytes);
                    $i = 0;
                }
                return strlen($data) - $i;
            };

            for ($i = 0; $fill($i, 2) > 0;) {
                if ($quote !== null) {
                    $plain = strcspn($data, $quote . ($mysql && $quote !== '`' ? '\\' : ''), $i);
                    $statement .= substr($data, $i, $plain);
                    $i += $plain;
                    if ($fill($i, 2) === 0) break;
                    if ($plain > 0 && $i === 0) continue;
                    $ch = $data[$i];
                    if ($ch === '\\' && $mysql && $quote !== '`') {
                        $statement .= substr($data, $i, 2);
                        $i += 2;
                    } elseif ($ch === $quote) {
                        // A doubled quote closes and opens again, which comes to the same.
                        $statement .= $ch;
                        $i++;
                        $quote = null;
                    }
                    continue;
                }

                $plain = strcspn($data, $stops, $i);
                if ($plain > 0) {
                    $statement .= substr($data, $i, $plain);
                    $i += $plain;
                    continue;
                }

                $ch = $data[$i];
                $two = substr($data, $i, 2);
                if ($two === '--' || $ch === '#' || $two === '/*') {
                    $end = $two === '/*' ? '*/' : "\n";
                    $i += $two === '/*' ? 2 : 1;
                    while (($at = strpos($data, $end, $i)) === false) {
                        // Keep the last character: it may be the first half of `*/`.
                        $i = max($i, strlen($data) - 1);
                        $had = strlen($data) - $i;
                        if ($fill($i, $had + 1) <= $had) {
                            $at = strlen($data);
                            break;
                        }
                    }
                    $i = min(strlen($data), $at + strlen($end));
                    $statement .= ' ';
                } elseif ($ch === ';') {
                    $i++;
                    if (trim($statement) !== '') yield $base + $i => trim($statement);
                    $statement = '';
                } else {
                    if ($ch !== '-' && $ch !== '/') $quote = $ch;
                    $statement .= $ch;
                    $i++;
                }
            }
            if (trim($statement) !== '') yield $base + $i => trim($statement);
        } finally {
            fclose($file);
        }
    }
}
