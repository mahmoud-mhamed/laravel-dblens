<?php

namespace MahmoudMhamed\DbLens\Support\Recording;

use PDO;

/**
 * Answers what migrations ask MySQL about its own structure (information_schema,
 * SHOW, DESCRIBE) from the structure read so far. The question is run on a few
 * tables held in memory by SQLite, which reads this much of MySQL's SQL.
 */
final class StructureQueries
{
    private const TABLES = [
        'TABLES' => 'TABLE_SCHEMA, TABLE_NAME, TABLE_TYPE, ENGINE',
        'COLUMNS' => 'TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_DEFAULT, IS_NULLABLE, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLUMN_TYPE, COLUMN_KEY, EXTRA, COLUMN_COMMENT',
        'STATISTICS' => 'TABLE_SCHEMA, TABLE_NAME, NON_UNIQUE, INDEX_SCHEMA, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE',
        'KEY_COLUMN_USAGE' => 'CONSTRAINT_SCHEMA, CONSTRAINT_NAME, TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME',
        'TABLE_CONSTRAINTS' => 'CONSTRAINT_SCHEMA, CONSTRAINT_NAME, TABLE_SCHEMA, TABLE_NAME, CONSTRAINT_TYPE',
        'REFERENTIAL_CONSTRAINTS' => 'CONSTRAINT_SCHEMA, CONSTRAINT_NAME, UPDATE_RULE, DELETE_RULE, TABLE_NAME, REFERENCED_TABLE_NAME',
    ];

    /** Is this about the structure at all? */
    public static function matches(string $sql): bool
    {
        return preg_match('/\binformation_schema\b|^\s*(SHOW|DESC|DESCRIBE)\b/i', $sql) === 1;
    }

    /**
     * @param  array<string,array>  $tables  MySqlDdlReader::$tables
     * @return ?array<int,object> null when the question can't be answered
     */
    public static function answer(string $sql, array $bindings, array $tables, string $database): ?array
    {
        $query = self::translate($sql, $database);
        if ($query === null || ! in_array('sqlite', PDO::getAvailableDrivers(), true)) return null;

        try {
            $db = self::load($tables, $database);
            $statement = $db->prepare($query);
            $statement->execute(array_map(fn ($b) => is_bool($b) ? (int) $b : $b, $bindings));

            return $statement->fetchAll(PDO::FETCH_OBJ);
        } catch (\PDOException $e) {
            return null;
        }
    }

    private static function translate(string $sql, string $database): ?string
    {
        $sql = trim($sql, " \t\r\n;");
        $name = '(?:`?[\w$]+`?\s*\.\s*)?`?([\w$]+)`?(?:\s+(?:FROM|IN)\s+`?[\w$]+`?)?';
        $filter = fn (string $column, string $rest) => match (true) {
            trim($rest) === '' => '',
            (bool) preg_match('/^\s*LIKE\s+(.+)$/is', $rest, $m) => " AND {$column} LIKE {$m[1]}",
            (bool) preg_match('/^\s*WHERE\s+(.+)$/is', $rest, $m) => " AND ({$m[1]})",
            default => null,
        };

        if (preg_match("/^SHOW\s+(?:INDEX|INDEXES|KEYS)\s+(?:FROM|IN)\s+{$name}(.*)$/is", $sql, $m)) {
            $where = $filter('Key_name', $m[2]);

            return $where === null ? null : "SELECT * FROM (SELECT TABLE_NAME AS `Table`, NON_UNIQUE AS Non_unique, INDEX_NAME AS Key_name, SEQ_IN_INDEX AS Seq_in_index, COLUMN_NAME AS Column_name, INDEX_TYPE AS Index_type FROM STATISTICS) WHERE `Table` = '{$m[1]}'{$where}";
        }
        if (preg_match("/^(?:SHOW\s+(?:FULL\s+)?(?:COLUMNS|FIELDS)\s+(?:FROM|IN)|DESC|DESCRIBE)\s+{$name}(.*)$/is", $sql, $m)) {
            $where = $filter('Field', $m[2]);

            return $where === null ? null : "SELECT Field, Type, `Null`, `Key`, `Default`, Extra FROM (SELECT TABLE_NAME AS t, COLUMN_NAME AS Field, COLUMN_TYPE AS Type, IS_NULLABLE AS `Null`, COLUMN_KEY AS `Key`, COLUMN_DEFAULT AS `Default`, EXTRA AS Extra FROM COLUMNS) WHERE t = '{$m[1]}'{$where}";
        }
        if (preg_match('/^SHOW\s+(?:FULL\s+)?TABLES(.*)$/is', $sql, $m)) {
            $where = $filter("`Tables_in_{$database}`", $m[1]);

            return $where === null ? null : "SELECT * FROM (SELECT TABLE_NAME AS `Tables_in_{$database}`, TABLE_TYPE AS Table_type FROM TABLES) WHERE 1 = 1{$where}";
        }
        if (preg_match('/^\s*(SHOW|DESC|DESCRIBE)\b/i', $sql)) return null;

        return preg_replace('/`?information_schema`?\s*\.\s*`?(\w+)`?/i', '$1', $sql);
    }

    private static function load(array $tables, string $database): PDO
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['database', 'schema'] as $function) $db->sqliteCreateFunction($function, fn () => $database, 0);
        $db->sqliteCreateFunction('concat', fn (...$parts) => in_array(null, $parts, true) ? null : implode('', $parts));
        foreach (self::TABLES as $table => $columns) {
            $db->exec("CREATE TABLE {$table} (" . implode(' COLLATE NOCASE, ', explode(', ', $columns)) . ' COLLATE NOCASE)');
        }
        $insert = [];
        foreach (self::TABLES as $table => $columns) $insert[$table] = $db->prepare("INSERT INTO {$table} VALUES (" . implode(', ', array_fill(0, substr_count($columns, ',') + 1, '?')) . ')');

        $db->beginTransaction();
        foreach ($tables as $name => $t) {
            $insert['TABLES']->execute([$database, $name, 'BASE TABLE', 'InnoDB']);
            $position = 0;
            foreach ($t['columns'] as $c) {
                $key = in_array($c['name'], $t['primary'], true) ? 'PRI' : '';
                foreach ($t['indexes'] as $i) if ($key === '' && ($i['columns'][0] ?? null) === $c['name']) $key = $i['unique'] && count($i['columns']) === 1 ? 'UNI' : 'MUL';
                $length = preg_match('/^(?:var)?char\((\d+)\)/', $c['type'], $m) ? (int) $m[1] : null;
                $insert['COLUMNS']->execute([$database, $name, $c['name'], ++$position, $c['default'], $c['nullable'] ? 'YES' : 'NO', preg_replace('/\W.*$/s', '', $c['type']), $length, $c['type'], $key, $c['extra'], (string) $c['comment']]);
            }
            $indexes = $t['primary'] === [] ? [] : [['name' => 'PRIMARY', 'columns' => $t['primary'], 'unique' => true]];
            foreach ([...$indexes, ...array_values($t['indexes'])] as $i) {
                foreach ($i['columns'] as $seq => $column) $insert['STATISTICS']->execute([$database, $name, $i['unique'] ? 0 : 1, $database, $i['name'], $seq + 1, $column, 'BTREE']);
                if (! $i['unique']) continue;
                $insert['TABLE_CONSTRAINTS']->execute([$database, $i['name'], $database, $name, $i['name'] === 'PRIMARY' ? 'PRIMARY KEY' : 'UNIQUE']);
                foreach ($i['columns'] as $seq => $column) $insert['KEY_COLUMN_USAGE']->execute([$database, $i['name'], $database, $name, $column, $seq + 1, null, null, null]);
            }
            foreach ($t['foreign_keys'] as $fk) {
                $insert['TABLE_CONSTRAINTS']->execute([$database, $fk['name'], $database, $name, 'FOREIGN KEY']);
                $insert['REFERENTIAL_CONSTRAINTS']->execute([$database, $fk['name'], $fk['on_update'] ?? 'NO ACTION', $fk['on_delete'] ?? 'NO ACTION', $name, $fk['foreign_table']]);
                foreach ($fk['columns'] as $seq => $column) $insert['KEY_COLUMN_USAGE']->execute([$database, $fk['name'], $database, $name, $column, $seq + 1, $database, $fk['foreign_table'], $fk['foreign_columns'][$seq] ?? null]);
            }
        }
        $db->commit();

        return $db;
    }
}
