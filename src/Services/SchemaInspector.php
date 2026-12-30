<?php

namespace MahmoudMhamed\DbLens\Services;

use MahmoudMhamed\DbLens\Support\Access;

class SchemaInspector
{
    /** @var array<string,array{value:mixed,expires_at:int}> */
    protected array $cache = [];

    public function __construct(protected ConnectionManager $cm) {}

    protected function remember(string $key, \Closure $cb)
    {
        $ttl = (int) config('dblens.schema_cache.ttl_seconds', 60);
        $now = time();
        if (isset($this->cache[$key])) {
            $entry = $this->cache[$key];
            if ($ttl <= 0 || $entry['expires_at'] > $now) {
                return $entry['value'];
            }
        }
        $value = $cb();
        $this->cache[$key] = [
            'value' => $value,
            'expires_at' => $ttl > 0 ? $now + $ttl : PHP_INT_MAX,
        ];
        return $value;
    }

    /**
     * Drop all cached schema lookups. Call after DDL so the next read sees
     * the new structure.
     */
    public function flush(?string $connection = null): void
    {
        if ($connection === null) {
            $this->cache = [];
            return;
        }
        foreach (array_keys($this->cache) as $key) {
            if (str_contains($key, ":{$connection}:") || str_ends_with($key, ":{$connection}")) {
                unset($this->cache[$key]);
            }
        }
    }

    /** The tables the dashboard shows, without the hidden ones. */
    public function tables(string $connection): array
    {
        $access = Access::on($connection);

        return array_values(array_filter($this->allTables($connection), fn ($t) => ! $access->hides($t['name'])));
    }

    /** Every table, hidden ones included. */
    public function allTables(string $connection): array
    {
        return $this->remember("tables:{$connection}", fn () => $this->cm->driver($connection)->tables());
    }

    /** Does this SQL name a hidden table anywhere, even in a string? */
    public function mentionsHidden(string $connection, string $sql): bool
    {
        $access = Access::on($connection);
        if (! $access->hidesAny()) return false;
        // PostgreSQL's U&"…" can spell a name with escapes.
        if (stripos($sql, 'U&"') !== false) return true;

        $hidden = array_filter(array_column($this->allTables($connection), 'name'), $access->hides(...));
        $names = implode('|', array_map(fn ($name) => preg_quote($name, '/'), $hidden));

        // No `u` modifier: it would fail, and so find nothing, on invalid UTF-8.
        return $names !== '' && preg_match("/(?<![\\w$])(?:{$names})(?![\\w$])/i", $sql) === 1;
    }

    /**
     * Leave out foreign keys that lead to or come from a hidden table.
     *
     * @param  array<int,array<string,mixed>>  $foreignKeys
     */
    public function visibleForeignKeys(string $connection, array $foreignKeys): array
    {
        $access = Access::on($connection);

        return array_values(array_filter($foreignKeys, fn ($fk) => ! $access->hides($fk['foreign_table'] ?? '') && ! $access->hides($fk['table'] ?? '')));
    }

    public function tableInfo(string $connection, string $table): array
    {
        return $this->remember("info:{$connection}:{$table}", fn () => $this->cm->driver($connection)->tableInfo($table));
    }

    public function columns(string $connection, string $table): array
    {
        return $this->remember("cols:{$connection}:{$table}", fn () => $this->cm->driver($connection)->columns($table));
    }

    /** @return array<int,string> columns the database computes, which can't be written */
    public function generatedColumns(string $connection, string $table): array
    {
        return array_column(array_filter($this->columns($connection, $table), self::isGenerated(...)), 'name');
    }

    /** @return array<int,array<string,mixed>> the columns without those */
    public function writableColumns(string $connection, string $table): array
    {
        return array_values(array_filter($this->columns($connection, $table), fn ($c) => ! self::isGenerated($c)));
    }

    /** Does it have a column that counts by itself? */
    public function isNumbered(string $connection, string $table): bool
    {
        return array_filter($this->columns($connection, $table), fn ($c) => stripos((string) ($c['extra'] ?? ''), 'auto_increment') !== false) !== [];
    }

    public static function isGenerated(array $column): bool
    {
        return preg_match('/(STORED|VIRTUAL) GENERATED/i', (string) ($column['extra'] ?? '')) === 1;
    }

    public function indexes(string $connection, string $table): array
    {
        return $this->remember("idx:{$connection}:{$table}", fn () => $this->cm->driver($connection)->indexes($table));
    }

    public function foreignKeys(string $connection, string $table): array
    {
        return $this->remember("fk:{$connection}:{$table}", fn () => $this->cm->driver($connection)->foreignKeys($table));
    }

    public function incomingForeignKeys(string $connection, string $table): array
    {
        return $this->remember("ifk:{$connection}:{$table}", fn () => $this->cm->driver($connection)->incomingForeignKeys($table));
    }

    public function primaryKey(string $connection, string $table): array
    {
        return $this->remember("pk:{$connection}:{$table}", fn () => $this->cm->driver($connection)->primaryKey($table));
    }

    public function tableExists(string $connection, string $table, bool $includeHidden = false): bool
    {
        foreach ($includeHidden ? $this->allTables($connection) : $this->tables($connection) as $t) {
            if ($t['name'] === $table) return true;
        }
        return false;
    }

    /**
     * Map column-name => foreign-key array for a table (for quick FK lookups in views).
     * Keys that lead to a hidden table are left out.
     */
    public function foreignKeyByColumn(string $connection, string $table): array
    {
        return array_column($this->visibleForeignKeys($connection, $this->foreignKeys($connection, $table)), null, 'column');
    }
}
