<?php

namespace MahmoudMhamed\DbLens\Services;

use MahmoudMhamed\DbLens\Support\Access;

/**
 * A database's structure in one normal form, so that two servers' different
 * ways of saying the same thing (int(11) / int, 'x' / x, r / RESTRICT) compare
 * as equal.
 *
 * Shape: table => [
 *   'columns' => name => {name, type, nullable, default, expression, auto, on_update, comment, generated},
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
        $special = array_map(fn ($i) => "{$i['table']}\0{$i['name']}", $this->monitor->specialIndexes($connection));
        $migrations = config('database.migrations');
        $migrations = is_array($migrations) ? ($migrations['table'] ?? 'migrations') : $migrations;

        $out = [];
        foreach (array_column($driver->tables(), 'name') as $table) {
            if ($table === $migrations || (! $includeHidden && $access->hides($table))) continue;
            $primary = $driver->primaryKey($table);

            $columns = [];
            foreach ($driver->columns($table) as $c) $columns[$c['name']] = $this->column($c, $driver->name(), $primary);

            $indexes = [];
            foreach ($driver->indexes($table) as $i) {
                if ($i['primary']) continue;
                $isSpecial = in_array("{$table}\0{$i['name']}", $special, true) || in_array('', $i['columns'], true);
                $key = $isSpecial ? "special:{$i['name']}" : ($i['unique'] ? 'unique' : 'index') . ':' . implode(',', $i['columns']);
                $indexes[$key] = ['name' => $i['name'], 'columns' => $i['columns'], 'unique' => $i['unique'], 'special' => $isSpecial];
            }

            $foreignKeys = [];
            foreach ($driver->foreignKeys($table) as $fk) {
                if (! $includeHidden && $access->hides($fk['foreign_table'])) continue;
                $fk['on_update'] = $this->rule($fk['on_update']);
                $fk['on_delete'] = $this->rule($fk['on_delete']);
                $key = "{$fk['column']}>{$fk['foreign_table']}.{$fk['foreign_column']}:{$fk['on_update']}:{$fk['on_delete']}";
                $foreignKeys[$key] = $fk;
            }

            $out[$table] = ['columns' => $columns, 'primary' => $primary, 'indexes' => $indexes, 'foreign_keys' => $foreignKeys];
        }

        return $out;
    }

    /** RESTRICT and NO ACTION, the default, behave alike here; both become null. */
    private function rule(?string $rule): ?string
    {
        $rule = strtoupper(self::RULES[$rule ?? ''] ?? (string) $rule);

        return in_array($rule, ['', 'NO ACTION', 'RESTRICT'], true) ? null : $rule;
    }

    private function column(array $c, string $driver, array $primary): array
    {
        $type = strtolower(trim($c['type']));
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
        } elseif (preg_match("/^'(.*)'(::[\w\s\"\[\]()]+)?$/s", $default, $m)) {
            $default = str_replace("''", "'", $m[1]);
        } elseif ($driver !== 'mysql' && preg_match('/[()]|::/', $default)) {
            $expression = true;
        }

        $isInt = (bool) preg_match('/int|serial/', $type);

        return [
            'name' => $c['name'],
            'type' => $type,
            'nullable' => (bool) $c['nullable'],
            'default' => $default,
            'expression' => $expression,
            'auto' => str_contains($extra, 'auto_increment') || $serial
                || ($driver !== 'mysql' && $isInt && $primary === [$c['name']] && $default === null),
            'on_update' => str_contains($extra, 'on update current_timestamp'),
            'comment' => ($c['comment'] ?? null) ?: null,
            'generated' => (bool) preg_match('/(stored|virtual) generated/', $extra),
        ];
    }
}
