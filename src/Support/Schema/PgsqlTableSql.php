<?php

namespace MahmoudMhamed\DbLens\Support\Schema;

use Illuminate\Database\Connection;

/**
 * PostgreSQL has no SHOW CREATE TABLE, so this writes one from the catalog,
 * with the parts of a table that live outside of it: sequences, enum types,
 * extensions, indexes, foreign keys and comments.
 *
 * Statements never use dollar quotes, and name objects without their schema,
 * so that a dump can be restored into another one.
 */
final class PgsqlTableSql
{
    public function __construct(private readonly Connection $conn, private readonly string $schema) {}

    /** @return array{drop:array<int,string>,create:array<int,string>,indexes:array<int,string>,keys:array<int,string>}|null */
    public function for(string $table): ?array
    {
        $t = $this->conn->selectOne(
            "SELECT c.oid, c.relpersistence AS persistence, obj_description(c.oid, 'pg_class') AS comment,
                    EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid) AS child
             FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind = 'r'",
            [$this->schema, $table]
        );
        // A partition can't be created without its parent.
        if (! $t || $t->child) return null;

        $name = $this->quote($table);
        [$columns, $before, $after] = $this->columns((int) $t->oid, $name);
        $keys = $drop = [];
        foreach ($this->constraints((int) $t->oid) as $c) {
            $definition = "CONSTRAINT {$this->quote($c->name)} {$c->definition}";
            if ($c->type !== 'f') {
                $columns[] = $definition;
                continue;
            }
            $on = $c->incoming ? $this->quote($c->table) : $name;
            // The other table may be missing where this is restored.
            $keys[] = $this->unless('undefined_table', "ALTER TABLE {$on} ADD {$definition}");
            if ($c->incoming || $c->self) $drop[] = "ALTER TABLE IF EXISTS {$on} DROP CONSTRAINT IF EXISTS {$this->quote($c->name)}";
        }

        $create = [
            ...$before,
            'CREATE ' . ($t->persistence === 'u' ? 'UNLOGGED ' : '') . "TABLE {$name} (\n  " . implode(",\n  ", $columns) . "\n)",
            ...$after,
        ];
        if ($t->comment !== null) $create[] = "COMMENT ON TABLE {$name} IS {$this->string($t->comment)}";

        return ['drop' => [...$drop, "DROP TABLE IF EXISTS {$name}"], 'create' => $create, 'indexes' => $this->indexes((int) $t->oid, $name), 'keys' => $keys];
    }

    /** @return array{0:array<int,string>,1:array<int,string>,2:array<int,string>} the columns, and what goes before and after the table */
    private function columns(int $oid, string $name): array
    {
        $before = array_map(
            fn ($r) => "CREATE EXTENSION IF NOT EXISTS {$this->quote($r->name)}",
            $this->conn->select(
                "SELECT DISTINCT e.extname AS name FROM pg_depend d
                 JOIN pg_depend x ON x.classid = d.refclassid AND x.objid = d.refobjid AND x.deptype = 'e'
                 JOIN pg_extension e ON e.oid = x.refobjid
                 WHERE (d.classid = 'pg_class'::regclass AND (d.objid = ? OR d.objid IN (SELECT indexrelid FROM pg_index WHERE indrelid = ?)))
                    OR (d.classid = 'pg_attrdef'::regclass AND d.objid IN (SELECT oid FROM pg_attrdef WHERE adrelid = ?))
                    OR (d.classid = 'pg_constraint'::regclass AND d.objid IN (SELECT oid FROM pg_constraint WHERE conrelid = ?))
                 ORDER BY 1",
                [$oid, $oid, $oid, $oid]
            )
        );
        $rows = $this->conn->select(
            "SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS required, a.attidentity AS identity, a.attgenerated AS generated,
                    pg_get_expr(d.adbin, d.adrelid) AS expression, col_description(a.attrelid, a.attnum) AS comment,
                    CASE WHEN a.attcollation <> t.typcollation THEN (SELECT quote_ident(collname) FROM pg_collation WHERE oid = a.attcollation) END AS collation,
                    CASE WHEN COALESCE(e.typtype, t.typtype) = 'e' THEN COALESCE(e.oid, t.oid) END AS enum
             FROM pg_attribute a
             JOIN pg_type t ON t.oid = a.atttypid
             LEFT JOIN pg_type e ON e.oid = t.typelem AND t.typcategory = 'A'
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             WHERE a.attrelid = ? AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum",
            [$oid]
        );

        $sequences = $this->sequences($oid);
        $columns = $after = [];
        foreach ($rows as $c) {
            $column = $this->quote($c->name);
            if ($c->enum) $before[] = $this->enum((int) $c->enum);
            $line = "{$column} {$c->type}";
            if ($c->collation) $line .= " COLLATE {$c->collation}";
            if ($c->generated !== '') {
                $line .= " GENERATED ALWAYS AS ({$c->expression}) " . ($c->generated === 'v' ? 'VIRTUAL' : 'STORED');
            } elseif ($c->identity !== '') {
                $line .= ' GENERATED ' . ($c->identity === 'a' ? 'ALWAYS' : 'BY DEFAULT') . ' AS IDENTITY';
                foreach ($sequences as $s) if ($s->column === $c->name && [$s->step, $s->start] != [1, 1]) $line .= " (INCREMENT BY {$s->step} START WITH {$s->start})";
            } elseif ($c->expression !== null) {
                $line .= " DEFAULT {$c->expression}";
            }
            $columns[] = $line . ($c->required ? ' NOT NULL' : '');
            if ($c->comment !== null) $after[] = "COMMENT ON COLUMN {$name}.{$column} IS {$this->string($c->comment)}";
        }

        foreach ($sequences as $s) {
            if ($s->identity) continue; // Comes with its column.
            $sequence = $this->quote($s->name);
            $before[] = "CREATE SEQUENCE IF NOT EXISTS {$sequence} AS {$s->type} INCREMENT BY {$s->step} MINVALUE {$s->min} MAXVALUE {$s->max} START WITH {$s->start}" . ($s->cycles ? ' CYCLE' : '');
            if ($s->owner !== null) $after[] = "ALTER SEQUENCE {$sequence} OWNED BY {$name}.{$this->quote($s->owner)}";
        }

        return [$columns, array_values(array_unique($before)), $after];
    }

    /**
     * The sequences its columns take their numbers from.
     *
     * @return array<int,object>
     */
    private function sequences(int $oid): array
    {
        return $this->conn->select(
            "SELECT DISTINCT ON (s.seqrelid) c.relname AS name, a.attname AS \"column\", own.attname AS owner, a.attidentity <> '' AS identity,
                    format_type(s.seqtypid, NULL) AS type, s.seqincrement AS step, s.seqmin AS min, s.seqmax AS max, s.seqstart AS start, s.seqcycle AS cycles,
                    CASE WHEN has_sequence_privilege(s.seqrelid, 'SELECT,USAGE') THEN pg_sequence_last_value(s.seqrelid) END AS last
             FROM pg_attribute a
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             JOIN pg_depend x ON (x.classid = 'pg_attrdef'::regclass AND x.objid = d.oid AND x.refclassid = 'pg_class'::regclass)
                              OR (x.classid = 'pg_class'::regclass AND x.refclassid = 'pg_class'::regclass AND x.refobjid = a.attrelid AND x.refobjsubid = a.attnum AND x.deptype = 'i')
             JOIN pg_sequence s ON s.seqrelid = CASE WHEN x.classid = 'pg_attrdef'::regclass THEN x.refobjid ELSE x.objid END
             JOIN pg_class c ON c.oid = s.seqrelid
             LEFT JOIN pg_depend o ON o.classid = 'pg_class'::regclass AND o.objid = s.seqrelid AND o.deptype = 'a' AND o.refobjid = a.attrelid
             LEFT JOIN pg_attribute own ON own.attrelid = o.refobjid AND own.attnum = o.refobjsubid
             WHERE a.attrelid = ? AND a.attnum > 0 AND NOT a.attisdropped",
            [$oid]
        );
    }

    /**
     * Statements that set its sequences past the rows just restored, so that
     * the next insert doesn't meet a number that is taken.
     *
     * @return array<int,string>
     */
    public function sequenceValues(string $table): array
    {
        $oid = $this->conn->scalar(
            "SELECT c.oid FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ? AND c.relkind = 'r'",
            [$this->schema, $table]
        );
        $name = $this->quote($table);

        return $oid === null ? [] : array_map(function ($s) use ($name) {
            $max = "MAX({$this->quote($s->column)})";
            $sequence = $s->identity
                ? "pg_get_serial_sequence({$this->string($name)}, {$this->string($s->column)})"
                : $this->string($this->quote($s->name));

            return $s->last === null
                ? "SELECT setval({$sequence}, {$max}) FROM {$name} HAVING {$max} IS NOT NULL"
                : 'SELECT setval(' . $sequence . ', ' . ($s->step > 0 ? 'GREATEST' : 'LEAST') . "({$max}, {$s->last})) FROM {$name}";
        }, $this->sequences((int) $oid));
    }

    private function enum(int $oid): string
    {
        $type = $this->conn->selectOne(
            'SELECT t.typname AS name, string_agg(quote_literal(e.enumlabel), \', \' ORDER BY e.enumsortorder) AS labels
             FROM pg_type t JOIN pg_enum e ON e.enumtypid = t.oid WHERE t.oid = ? GROUP BY t.typname',
            [$oid]
        );

        return $this->unless('duplicate_object', "CREATE TYPE {$this->quote($type->name)} AS ENUM ({$type->labels})");
    }

    /** @return array<int,object> its own constraints, and the foreign keys that lead to it */
    private function constraints(int $oid): array
    {
        return $this->conn->select(
            "SELECT con.conname AS name, con.contype AS type, pg_get_constraintdef(con.oid) AS definition, cl.relname AS table,
                    con.conrelid <> ? AS incoming, con.conrelid = con.confrelid AS self
             FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             WHERE (con.conrelid = ? AND con.contype IN ('p', 'u', 'c', 'x', 'f'))
                OR (con.confrelid = ? AND con.contype = 'f' AND cl.relnamespace = (SELECT relnamespace FROM pg_class WHERE oid = con.confrelid))
             ORDER BY array_position(ARRAY['p', 'u', 'c', 'x', 'f']::\"char\"[], con.contype), con.conname",
            [$oid, $oid, $oid]
        );
    }

    /** @return array<int,string> those that no constraint creates */
    private function indexes(int $oid, string $name): array
    {
        return array_map(
            // The definition always names the table with its schema.
            fn ($r) => preg_replace('/ ON (ONLY )?' . preg_quote($r->full_name, '/') . ' /', ' ON ' . addcslashes($name, '\\$') . ' ', $r->definition, 1),
            $this->conn->select(
                "SELECT pg_get_indexdef(i.indexrelid) AS definition, quote_ident(n.nspname) || '.' || quote_ident(t.relname) AS full_name
                 FROM pg_index i JOIN pg_class t ON t.oid = i.indrelid JOIN pg_namespace n ON n.oid = t.relnamespace JOIN pg_class c ON c.oid = i.indexrelid
                 WHERE i.indrelid = ? AND NOT EXISTS (SELECT 1 FROM pg_constraint x WHERE x.conindid = i.indexrelid AND x.contype IN ('p', 'u', 'x'))
                 ORDER BY c.relname",
                [$oid]
            )
        );
    }

    /**
     * Views that read these tables, directly or through another view. A table
     * can't be dropped while they exist.
     *
     * @param  array<int,string>  $tables
     * @return array{drop:array<int,string>,create:array<int,string>}
     */
    public function views(array $tables): array
    {
        if ($tables === []) return ['drop' => [], 'create' => []];
        $rows = $this->conn->select(
            "WITH RECURSIVE over AS (
                 SELECT c.oid, 0 AS depth FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = ? AND c.relname IN (" . implode(', ', array_fill(0, count($tables), '?')) . ")
                 UNION
                 SELECT r.ev_class, o.depth + 1 FROM over o
                 JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = o.oid AND d.classid = 'pg_rewrite'::regclass
                 JOIN pg_rewrite r ON r.oid = d.objid AND r.ev_class <> o.oid
             )
             SELECT c.relname AS name, c.relkind AS kind, pg_get_viewdef(c.oid) AS definition, MAX(o.depth) AS depth
             FROM over o JOIN pg_class c ON c.oid = o.oid WHERE c.relkind IN ('v', 'm') GROUP BY c.oid, c.relname, c.relkind ORDER BY depth, name",
            [$this->schema, ...array_values($tables)]
        );
        $word = fn ($r) => $r->kind === 'm' ? 'MATERIALIZED VIEW' : 'VIEW';

        return [
            'drop' => array_map(fn ($r) => "DROP {$word($r)} IF EXISTS {$this->quote($r->name)}", array_reverse($rows)),
            'create' => array_map(fn ($r) => "CREATE {$word($r)} {$this->quote($r->name)} AS " . rtrim(trim($r->definition), ';'), $rows),
        ];
    }

    /** Runs a statement that may fail for one known reason. */
    private function unless(string $condition, string $sql): string
    {
        return 'DO ' . $this->string("BEGIN {$sql}; EXCEPTION WHEN {$condition} THEN NULL; END");
    }

    private function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    private function string(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
