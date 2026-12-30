<?php

namespace MahmoudMhamed\DbLens\Support\Drivers;

use Generator;
use Illuminate\Database\Connection;
use MahmoudMhamed\DbLens\Support\Drivers\Concerns\DumpsTables;
use MahmoudMhamed\DbLens\Support\Drivers\Concerns\RunsInReadOnlyTransaction;
use MahmoudMhamed\DbLens\Support\Drivers\Concerns\StreamsRows;
use MahmoudMhamed\DbLens\Support\Row;
use MahmoudMhamed\DbLens\Support\Schema\PgsqlTableSql;
use MahmoudMhamed\DbLens\Support\Sql\ReadOnlyGuard;

class PgsqlDriver implements DriverInterface
{
    use DumpsTables, RunsInReadOnlyTransaction;
    use StreamsRows { stream as private streamRows; }

    public function __construct(protected Connection $conn) {}

    public function connection(): Connection { return $this->conn; }

    public function name(): string { return 'pgsql'; }

    public function readOnly(callable $callback, bool $explainsWrite = false): mixed
    {
        return $this->inReadOnlyTransaction($callback, inside: 'SET TRANSACTION READ ONLY');
    }

    public function stream(string $sql, array $bindings = []): Generator
    {
        // PDO loads a whole PostgreSQL result into memory on execute. A cursor
        // avoids that, but needs a transaction and a plain SELECT.
        if ($bindings !== [] || ! $this->conn->getReadPdo()->inTransaction() || ! ReadOnlyGuard::isSelect($sql, 'pgsql')) {
            yield from $this->streamRows($sql, $bindings);

            return;
        }

        $this->conn->getReadPdo()->exec('DECLARE dblens_rows NO SCROLL CURSOR FOR ' . $sql);
        do {
            $batch = $this->conn->select('FETCH FORWARD 500 FROM dblens_rows');
            foreach ($batch as $row) yield Row::from($row);
        } while ($batch !== []);
        $this->conn->getReadPdo()->exec('CLOSE dblens_rows');
    }

    public function withLimits(callable $callback, int $seconds, int $rows): mixed
    {
        $pdo = $this->conn->getReadPdo();
        $previous = $pdo->query("SELECT current_setting('statement_timeout')")->fetchColumn();
        $pdo->exec('SET statement_timeout = ' . $seconds * 1000);

        try {
            return $callback();
        } finally {
            try {
                $pdo->exec('SET statement_timeout = ' . $pdo->quote($previous));
            } catch (\Throwable $e) {
                // The host app's own transaction has failed. Rolling it back,
                // which it now has to do, also restores the setting.
            }
        }
    }

    public function quoteIdentifier(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }

    public function castToText(string $expression): string
    {
        return "({$expression})::text";
    }

    protected function schema(): string
    {
        $cfg = $this->conn->getConfig('search_path') ?: $this->conn->getConfig('schema') ?: 'public';
        if (is_array($cfg)) { $cfg = $cfg[0] ?? 'public'; }
        return (string) $cfg;
    }

    public function tables(): array
    {
        $rows = $this->conn->select(
            "SELECT c.relname as name,
                    c.reltuples::bigint as rows,
                    pg_total_relation_size(c.oid) as size,
                    NULL as engine,
                    NULL as collation,
                    obj_description(c.oid) as comment
             FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relkind = 'r'
             ORDER BY c.relname",
            [$this->schema()]
        );
        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'rows' => (int) ($r->rows ?? 0),
            'size' => (int) ($r->size ?? 0),
            'engine' => null,
            'collation' => null,
            'comment' => $r->comment ?? null,
        ], $rows);
    }

    public function tableInfo(string $table): array
    {
        $r = $this->conn->selectOne(
            "SELECT c.reltuples::bigint as rows,
                    pg_total_relation_size(c.oid) as size,
                    obj_description(c.oid) as comment
             FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ?",
            [$this->schema(), $table]
        );
        return [
            'rows' => (int) ($r->rows ?? 0),
            'size' => (int) ($r->size ?? 0),
            'engine' => null,
            'collation' => null,
            'comment' => $r->comment ?? null,
            'auto_increment' => null,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    public function columns(string $table): array
    {
        $rows = $this->conn->select(
            "SELECT column_name as name, udt_name || (CASE WHEN character_maximum_length IS NOT NULL THEN '('||character_maximum_length||')'
                                      WHEN udt_name = 'numeric' AND numeric_precision IS NOT NULL THEN '('||numeric_precision||','||numeric_scale||')'
                                      ELSE '' END) as type,
                    is_nullable as nullable, column_default as \"default\",
                    NULL as key,
                    CASE WHEN is_generated = 'ALWAYS' THEN 'STORED GENERATED'
                         WHEN is_identity = 'YES' OR column_default LIKE 'nextval(%' THEN 'auto_increment' END as extra,
                    col_description(format('%I.%I', table_schema, table_name)::regclass, ordinal_position) as comment
             FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ?
             ORDER BY ordinal_position",
            [$this->schema(), $table]
        );
        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'type' => (string) $r->type,
            'nullable' => strtoupper((string) $r->nullable) === 'YES',
            'default' => $r->default,
            'key' => $r->key ?: null,
            'extra' => $r->extra ?: null,
            'comment' => $r->comment ?: null,
        ], $rows);
    }

    public function indexes(string $table): array
    {
        $rows = $this->conn->select(
            "SELECT i.relname as name, a.attname as column_name, ix.indisunique as is_unique, ix.indisprimary as is_primary,
                    array_position(ix.indkey, a.attnum) as seq
             FROM pg_class t
             JOIN pg_namespace n ON n.oid = t.relnamespace
             JOIN pg_index ix ON ix.indrelid = t.oid
             JOIN pg_class i ON i.oid = ix.indexrelid
             JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(ix.indkey)
             WHERE n.nspname = ? AND t.relname = ?
             ORDER BY i.relname, seq",
            [$this->schema(), $table]
        );
        $grouped = [];
        foreach ($rows as $r) {
            $grouped[$r->name]['name'] = $r->name;
            $grouped[$r->name]['unique'] = (bool) $r->is_unique;
            $grouped[$r->name]['primary'] = (bool) $r->is_primary;
            $grouped[$r->name]['columns'][] = (string) $r->column_name;
        }
        return array_values($grouped);
    }

    public function foreignKeys(string $table): array
    {
        $rows = $this->conn->select(
            "SELECT con.conname as name,
                    att.attname as \"column\",
                    cl_f.relname as foreign_table,
                    att_f.attname as foreign_column,
                    con.confupdtype as on_update,
                    con.confdeltype as on_delete
             FROM pg_constraint con
             JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace ns ON ns.oid = cl.relnamespace
             JOIN pg_class cl_f ON cl_f.oid = con.confrelid
             JOIN pg_attribute att ON att.attrelid = cl.oid AND att.attnum = ANY(con.conkey)
             JOIN pg_attribute att_f ON att_f.attrelid = cl_f.oid AND att_f.attnum = ANY(con.confkey)
             WHERE con.contype = 'f' AND ns.nspname = ? AND cl.relname = ?
             ORDER BY con.conname",
            [$this->schema(), $table]
        );
        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'column' => (string) $r->column,
            'foreign_table' => (string) $r->foreign_table,
            'foreign_column' => (string) $r->foreign_column,
            'on_update' => $r->on_update ?? null,
            'on_delete' => $r->on_delete ?? null,
        ], $rows);
    }

    public function incomingForeignKeys(string $table): array
    {
        $rows = $this->conn->select(
            "SELECT con.conname as name,
                    cl.relname as \"table\",
                    att.attname as \"column\",
                    att_f.attname as foreign_column
             FROM pg_constraint con
             JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace ns ON ns.oid = cl.relnamespace
             JOIN pg_class cl_f ON cl_f.oid = con.confrelid
             JOIN pg_attribute att ON att.attrelid = cl.oid AND att.attnum = ANY(con.conkey)
             JOIN pg_attribute att_f ON att_f.attrelid = cl_f.oid AND att_f.attnum = ANY(con.confkey)
             WHERE con.contype = 'f' AND ns.nspname = ? AND cl_f.relname = ?",
            [$this->schema(), $table]
        );
        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'table' => (string) $r->table,
            'column' => (string) $r->column,
            'foreign_column' => (string) $r->foreign_column,
        ], $rows);
    }

    public function primaryKey(string $table): array
    {
        $rows = $this->conn->select(
            "SELECT a.attname as name
             FROM pg_index ix
             JOIN pg_class c ON c.oid = ix.indrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = ANY(ix.indkey)
             WHERE ix.indisprimary AND n.nspname = ? AND c.relname = ?",
            [$this->schema(), $table]
        );
        return array_map(fn ($r) => (string) $r->name, $rows);
    }

    public function approximateRowCount(string $table): ?int
    {
        $r = $this->conn->selectOne(
            "SELECT c.reltuples::bigint as c
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ?",
            [$this->schema(), $table]
        );
        if (! $r || $r->c === null) return null;
        $est = (int) $r->c;
        // -1 means "never analyzed" — treat as unknown.
        return $est < 0 ? null : $est;
    }

    public function dropForeignKey(string $table, string $fkName): void
    {
        $t = $this->quoteIdentifier($table);
        $fk = $this->quoteIdentifier($fkName);
        $this->conn->statement("ALTER TABLE {$t} DROP CONSTRAINT {$fk}");
    }

    protected function columnSpec(array $def): string
    {
        $sql = (string) $def['type'];
        $sql .= (! empty($def['nullable']) ? '' : ' NOT NULL');
        if (array_key_exists('default', $def) && $def['default'] !== null && $def['default'] !== '') {
            $d = $def['default'];
            if (preg_match('/^(CURRENT_TIMESTAMP|NOW\(\)|NULL|TRUE|FALSE)$/i', $d) || is_numeric($d)) {
                $sql .= ' DEFAULT ' . $d;
            } else {
                $sql .= ' DEFAULT ' . $this->conn->getPdo()->quote($d);
            }
        }
        return $sql;
    }

    public function addColumn(string $table, string $column, array $def): void
    {
        $this->conn->statement("ALTER TABLE {$this->quoteIdentifier($table)} ADD COLUMN {$this->quoteIdentifier($column)} {$this->columnSpec($def)}");
        if (! empty($def['comment'])) {
            $this->conn->statement("COMMENT ON COLUMN {$this->quoteIdentifier($table)}.{$this->quoteIdentifier($column)} IS " . $this->conn->getPdo()->quote($def['comment']));
        }
    }

    public function modifyColumn(string $table, string $column, array $def): void
    {
        $t = $this->quoteIdentifier($table);
        $c = $this->quoteIdentifier($column);
        $this->conn->statement("ALTER TABLE {$t} ALTER COLUMN {$c} TYPE " . $def['type']);
        $this->conn->statement("ALTER TABLE {$t} ALTER COLUMN {$c} " . (empty($def['nullable']) ? 'SET NOT NULL' : 'DROP NOT NULL'));
        if (array_key_exists('default', $def)) {
            if ($def['default'] === null || $def['default'] === '') {
                $this->conn->statement("ALTER TABLE {$t} ALTER COLUMN {$c} DROP DEFAULT");
            } else {
                $d = $def['default'];
                $dQuoted = (preg_match('/^(CURRENT_TIMESTAMP|NOW\(\)|NULL|TRUE|FALSE)$/i', $d) || is_numeric($d)) ? $d : $this->conn->getPdo()->quote($d);
                $this->conn->statement("ALTER TABLE {$t} ALTER COLUMN {$c} SET DEFAULT {$dQuoted}");
            }
        }
    }

    public function renameColumn(string $table, string $from, string $to): void
    {
        $this->conn->statement("ALTER TABLE {$this->quoteIdentifier($table)} RENAME COLUMN {$this->quoteIdentifier($from)} TO {$this->quoteIdentifier($to)}");
    }

    public function dropColumn(string $table, string $column): void
    {
        $this->conn->statement("ALTER TABLE {$this->quoteIdentifier($table)} DROP COLUMN {$this->quoteIdentifier($column)}");
    }

    public function addIndex(string $table, string $name, array $columns, bool $unique = false): void
    {
        $cols = implode(', ', array_map(fn ($c) => $this->quoteIdentifier($c), $columns));
        $kw = $unique ? 'UNIQUE INDEX' : 'INDEX';
        $this->conn->statement("CREATE {$kw} {$this->quoteIdentifier($name)} ON {$this->quoteIdentifier($table)} ({$cols})");
    }

    public function dropIndex(string $table, string $name): void
    {
        $this->conn->statement("DROP INDEX {$this->quoteIdentifier($name)}");
    }

    public function addForeignKey(string $table, string $name, string $column, string $refTable, string $refColumn, ?string $onUpdate = null, ?string $onDelete = null): void
    {
        $sql = "ALTER TABLE {$this->quoteIdentifier($table)} ADD CONSTRAINT {$this->quoteIdentifier($name)} "
            . "FOREIGN KEY ({$this->quoteIdentifier($column)}) REFERENCES {$this->quoteIdentifier($refTable)} ({$this->quoteIdentifier($refColumn)})";
        if ($onUpdate) $sql .= " ON UPDATE {$onUpdate}";
        if ($onDelete) $sql .= " ON DELETE {$onDelete}";
        $this->conn->statement($sql);
    }

    public function truncateTable(string $table): void
    {
        $this->conn->statement("TRUNCATE TABLE {$this->quoteIdentifier($table)}");
    }

    public function analyzeTable(string $table): void
    {
        $this->conn->statement("ANALYZE {$this->quoteIdentifier($table)}");
    }

    public function dropTable(string $table): void
    {
        $this->conn->statement("DROP TABLE {$this->quoteIdentifier($table)}");
    }

    public function renameTable(string $from, string $to): void
    {
        $this->conn->statement("ALTER TABLE {$this->quoteIdentifier($from)} RENAME TO {$this->quoteIdentifier($to)}");
    }

    public function allColumns(): array
    {
        $out = [];
        foreach ($this->tables() as $t) {
            $out[$t['name']] = array_map(fn ($c) => [
                'name' => $c['name'],
                'type' => $c['type'],
                'nullable' => $c['nullable'],
                'key' => $c['key'],
            ], $this->columns($t['name']));
        }
        return $out;
    }

    public function allForeignKeys(): array
    {
        $out = [];
        foreach ($this->tables() as $t) {
            foreach ($this->foreignKeys($t['name']) as $fk) {
                $out[] = [
                    'table' => $t['name'],
                    'name' => $fk['name'],
                    'column' => $fk['column'],
                    'foreign_table' => $fk['foreign_table'],
                    'foreign_column' => $fk['foreign_column'],
                ];
            }
        }
        return $out;
    }

    public function tableSql(string $table): ?array
    {
        return (new PgsqlTableSql($this->conn, $this->schema()))->for($table);
    }

    public function sequenceSql(string $table): array
    {
        return (new PgsqlTableSql($this->conn, $this->schema()))->sequenceValues($table);
    }

    public function viewSql(array $tables): array
    {
        return (new PgsqlTableSql($this->conn, $this->schema()))->views($tables);
    }

    public function createTable(string $name, array $columns): void
    {
        $cols = [];
        $pks = [];
        foreach ($columns as $c) {
            $type = $c['type'];
            if (! empty($c['auto_increment'])) {
                $type = stripos($type, 'bigint') !== false ? 'BIGSERIAL' : 'SERIAL';
            }
            $line = $this->quoteIdentifier($c['name']) . ' ' . $type;
            $line .= (! empty($c['nullable']) ? '' : ' NOT NULL');
            if (empty($c['auto_increment']) && array_key_exists('default', $c) && $c['default'] !== null && $c['default'] !== '') {
                $d = $c['default'];
                if (preg_match('/^(CURRENT_TIMESTAMP|NOW\(\)|NULL|TRUE|FALSE)$/i', $d) || is_numeric($d)) {
                    $line .= ' DEFAULT ' . $d;
                } else {
                    $line .= ' DEFAULT ' . $this->conn->getPdo()->quote($d);
                }
            }
            $cols[] = $line;
            if (! empty($c['primary'])) $pks[] = $this->quoteIdentifier($c['name']);
        }
        if (! empty($pks)) {
            $cols[] = 'PRIMARY KEY (' . implode(', ', $pks) . ')';
        }
        $sql = "CREATE TABLE {$this->quoteIdentifier($name)} (\n  " . implode(",\n  ", $cols) . "\n)";
        $this->conn->statement($sql);
    }

    public function views(): array
    {
        $rows = $this->conn->select(
            "SELECT viewname as name, definition FROM pg_views WHERE schemaname = ? ORDER BY viewname",
            [$this->schema()]
        );
        return array_map(fn ($r) => ['name' => (string) $r->name, 'definition' => $r->definition ?? null], $rows);
    }

    public function routines(): array
    {
        $rows = $this->conn->select(
            "SELECT p.proname as name,
                    CASE p.prokind WHEN 'f' THEN 'FUNCTION' WHEN 'p' THEN 'PROCEDURE' ELSE 'FUNCTION' END as type,
                    pg_get_functiondef(p.oid) as definition
             FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = ? AND p.prokind IN ('f','p')
             ORDER BY p.proname",
            [$this->schema()]
        );
        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'type' => (string) $r->type,
            'definition' => $r->definition ?? null,
        ], $rows);
    }

    public function triggers(): array
    {
        $rows = $this->conn->select(
            "SELECT trigger_name as name, event_object_table as \"table\",
                    event_manipulation as event, action_timing as timing, action_statement as definition
             FROM information_schema.triggers
             WHERE trigger_schema = ? ORDER BY event_object_table, trigger_name",
            [$this->schema()]
        );
        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'table' => (string) $r->table,
            'event' => (string) $r->event,
            'timing' => (string) $r->timing,
            'definition' => $r->definition ?? null,
        ], $rows);
    }

    public function events(): array
    {
        return []; // PostgreSQL has no built-in event scheduler; pg_cron is external.
    }

    public function dropView(string $name): void
    {
        $this->conn->statement('DROP VIEW ' . $this->quoteIdentifier($name));
    }

    public function dropRoutine(string $name, string $type): void
    {
        $type = strtoupper($type) === 'PROCEDURE' ? 'PROCEDURE' : 'FUNCTION';
        $this->conn->statement("DROP {$type} " . $this->quoteIdentifier($name));
    }

    public function dropTrigger(string $name): void
    {
        throw new \RuntimeException('PostgreSQL triggers must be dropped with a table reference: DROP TRIGGER name ON table.');
    }

    public function dropEvent(string $name): void
    {
        throw new \RuntimeException('PostgreSQL has no built-in events.');
    }
}
