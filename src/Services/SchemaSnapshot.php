<?php

namespace MahmoudMhamed\DbLens\Services;

use MahmoudMhamed\DbLens\Support\Access;
use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;
use MahmoudMhamed\DbLens\Support\Drivers\MySqlDriver;

/**
 * A database's structure in one normal form, so that two servers' different
 * ways of saying the same thing (int(11) / int, 'x' / x, r / RESTRICT) compare
 * as equal.
 *
 * Shape: table => [
 *   'columns' => name => {name, type, nullable, default, default_key (to compare by), expression, auto, on_update, comment, generated},
 *   'primary' => columns, 'indexes' => signature => {name, columns, unique, special},
 *   'foreign_keys' => signature => {name, column, foreign_table, foreign_column, on_update, on_delete},
 * ]
 */
class SchemaSnapshot
{
    private const RULES = ['a' => 'NO ACTION', 'r' => 'RESTRICT', 'c' => 'CASCADE', 'n' => 'SET NULL', 'd' => 'SET DEFAULT'];

    public function __construct(protected ConnectionManager $cm, protected ServerMonitor $monitor) {}

    /** @return array<string,array<string,mixed>> */
    public function take(string $connection, bool $includeHidden = false): array
    {
        $driver = $this->cm->driver($connection);
        $access = Access::on($connection);
        $raw = array_filter(
            $driver instanceof MySqlDriver ? $driver->structure() : $this->tableByTable($connection, $driver),
            fn ($table) => $includeHidden || ! $access->hides($table),
            ARRAY_FILTER_USE_KEY
        );
        if (! $includeHidden) {
            foreach ($raw as &$t) $t['foreign_keys'] = array_filter($t['foreign_keys'], fn ($fk) => ! $access->hides($fk['foreign_table']));
            unset($t);
        }

        return $this->normalise($raw, $driver->name(), $this->cm->connection($connection)->getTablePrefix());
    }

    private function tableByTable(string $connection, DriverInterface $driver): array
    {
        $special = array_map(fn ($i) => "{$i['table']}\0{$i['name']}", $this->monitor->specialIndexes($connection));
        $raw = [];
        foreach (array_column($driver->tables(), 'name') as $table) {
            $raw[$table] = [
                'columns' => $driver->columns($table),
                'primary' => $driver->primaryKey($table),
                'indexes' => array_map(
                    fn ($i) => $i + ['special' => in_array("{$table}\0{$i['name']}", $special, true)],
                    array_filter($driver->indexes($table), fn ($i) => ! $i['primary'])
                ),
                'foreign_keys' => $driver->foreignKeys($table),
            ];
        }

        return $raw;
    }

    /**
     * @param  array<string,array{columns:array,primary:array<int,string>,indexes:array,foreign_keys:array}>  $raw
     *         as the drivers describe them, each index with a `special` flag
     * @return array<string,array<string,mixed>>
     */
    public function normalise(array $raw, string $driver, string $prefix = ''): array
    {
        $migrations = config('database.migrations');
        unset($raw[$prefix . (is_array($migrations) ? ($migrations['table'] ?? 'migrations') : $migrations)]);

        $out = [];
        foreach ($raw as $table => $t) {
            $columns = [];
            foreach ($t['columns'] as $c) $columns[$c['name']] = $this->column($c, $driver, $t['primary']);

            $indexes = [];
            foreach ($t['indexes'] as $i) {
                $isSpecial = $i['special'] || in_array('', $i['columns'], true);
                $key = $isSpecial ? "special:{$i['name']}" : ($i['unique'] ? 'unique' : 'index') . ':' . implode(',', $i['columns']);
                $indexes[$key] = ['name' => $i['name'], 'columns' => $i['columns'], 'unique' => $i['unique'], 'special' => $isSpecial];
            }

            $foreignKeys = [];
            foreach ($t['foreign_keys'] as $fk) {
                $fk['on_update'] = $this->rule($fk['on_update']);
                $fk['on_delete'] = $this->rule($fk['on_delete']);
                $key = "{$fk['column']}>{$fk['foreign_table']}.{$fk['foreign_column']}:{$fk['on_update']}:{$fk['on_delete']}";
                $foreignKeys[$key] = $fk;
            }

            $out[$table] = ['columns' => $columns, 'primary' => $t['primary'], 'indexes' => $indexes, 'foreign_keys' => $foreignKeys];
        }

        return $out;
    }

    /** RESTRICT and NO ACTION, the default, behave alike here; both become null. */
    private function rule(?string $rule): ?string
    {
        $rule = strtoupper(self::RULES[$rule ?? ''] ?? (string) $rule);

        return in_array($rule, ['', 'NO ACTION', 'RESTRICT'], true) ? null : $rule;
    }

    /** MySQL's other names for a type, and the sizes it leaves out. */
    private function mysqlType(string $type): string
    {
        $type = preg_replace([
            '/^(bool|boolean)$/', '/^integer\b/', '/^(dec|numeric|fixed)\b/', '/^double precision\b/', '/^real\b/', '/^float\((2[5-9]|[345]\d)\)/', '/^float\(\d+\)/',
            '/^decimal(?!\()/', '/^decimal\((\d+)\)/', '/^char(?!\()/', '/^binary(?!\()/', '/^(datetime|timestamp|time)\(0\)/', '/^year\(4\)/', '/ zerofill$/', '/^character varying\b/',
        ], [
            'tinyint(1)', 'int', 'decimal', 'double', 'double', 'double', 'float',
            'decimal(10,0)', 'decimal($1,0)', 'char(1)', 'binary(1)', '$1', 'year', '', 'varchar',
        ], $type);

        return $type;
    }

    private function column(array $c, string $driver, array $primary): array
    {
        // Values keep their case: enum('New') isn't enum('new').
        $type = preg_replace_callback("/'(?:[^']|'')*'|[^']+/", fn ($m) => $m[0][0] === "'" ? $m[0] : strtolower(str_replace(', ', ',', $m[0])), trim($c['type']));
        if ($driver === 'mysql') $type = $this->mysqlType($type);
        // Display widths mean nothing, except tinyint(1), which is Laravel's boolean.
        $type = preg_replace('/^((?:small|medium|big)?int(?:eger)?|tinyint)\((?!1\))\d+\)/', '$1', $type);
        $type = preg_replace('/^(?!tinyint)(\w*int(?:eger)?)\(1\)/', '$1', $type);
        $extra = strtolower((string) ($c['extra'] ?? ''));
        $default = $c['default'] === null ? null : (string) $c['default'];
        $expression = str_contains($extra, 'default_generated');

        $serial = $default !== null && str_starts_with(strtolower($default), 'nextval(');
        if ($serial || $default === null || strtoupper($default) === 'NULL') {
            $default = null;
            $expression = false;
        } elseif (preg_match('/^(current_timestamp|now)(\((\d*)\))?$/i', $default, $m)) {
            $default = 'CURRENT_TIMESTAMP' . (($m[3] ?? '') !== '' ? "({$m[3]})" : '');
            $expression = true;
        } elseif (preg_match("/^'((?:[^']|'')*)'(::[\w\s\"\[\]()]+)?$/s", $default, $m)) {
            $default = str_replace("''", "'", $m[1]);
        } elseif ($driver !== 'mysql' && preg_match("/[()']|::/", $default)) {
            $expression = true;
        }

        $key = null;
        if ($expression && ! str_starts_with($default, 'CURRENT_TIMESTAMP')) {
            // Servers print the same expression with different spacing and quoting.
            $default = preg_replace(['/_utf8mb[34](?=\\\\?\')/', '/\\\\(?=\')/'], '', $default);
            $key = preg_replace('/\s+/', '', $default);
        } elseif ($default !== null && preg_match('/^(\w*int|decimal|numeric|float|double|real)/', $type) && preg_match('/^-?\d+\.\d*$/', $default)) {
            $default = rtrim(rtrim($default, '0'), '.'); // decimal(8,2) stores '0' as 0.00
        }

        $isInt = (bool) preg_match('/int|serial/', $type);

        return [
            'name' => $c['name'],
            'type' => $type,
            'nullable' => (bool) $c['nullable'],
            'default' => $default,
            'default_key' => $key ?? $default,
            'expression' => $expression,
            'auto' => str_contains($extra, 'auto_increment') || $serial
                || ($driver !== 'mysql' && $isInt && $primary === [$c['name']] && $default === null),
            'on_update' => str_contains($extra, 'on update current_timestamp'),
            'comment' => ($c['comment'] ?? null) ?: null,
            'generated' => (bool) preg_match('/(stored|virtual) generated/', $extra),
        ];
    }
}
