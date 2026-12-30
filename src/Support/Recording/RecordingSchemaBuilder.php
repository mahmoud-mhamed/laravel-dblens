<?php

namespace MahmoudMhamed\DbLens\Support\Recording;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\MySqlBuilder;

/** Answers questions about the structure from what the migrations have built so far. */
class RecordingSchemaBuilder extends MySqlBuilder
{
    private function tables(): array
    {
        return $this->connection->reader->tables;
    }

    /** @return array{columns:array,primary:array,indexes:array,foreign_keys:array} */
    private function find($table): array
    {
        $name = $this->connection->getTablePrefix() . last(explode('.', (string) $table));

        return $this->tables()[$name] ?? ['columns' => [], 'primary' => [], 'indexes' => [], 'foreign_keys' => []];
    }

    protected function build(Blueprint $blueprint)
    {
        // Laravel 10 changes a column through Doctrine, which keeps whatever the
        // migration doesn't mention. From 11 on, that is reset instead.
        $keep = [];
        if (version_compare(app()->version(), '11', '<')) {
            foreach ($blueprint->getChangedColumns() as $column) {
                $keep[$column->name] = [$column->getAttributes(), $this->find($blueprint->getTable())['columns'][$column->name] ?? null];
            }
        }

        parent::build($blueprint);

        $table = $this->connection->getTablePrefix() . $blueprint->getTable();
        foreach ($keep as $name => [$given, $old]) {
            $new = $this->tables()[$table]['columns'][$name] ?? null;
            if (! $old || ! $new) continue;
            if (! array_key_exists('nullable', $given)) $new['nullable'] = $old['nullable'];
            if (! array_key_exists('default', $given) && ! ($given['useCurrent'] ?? false)) {
                $new['default'] = $old['default'];
                if (str_contains($old['extra'], 'DEFAULT_GENERATED')) $new['extra'] = trim("DEFAULT_GENERATED {$new['extra']}");
            }
            if (! array_key_exists('unsigned', $given) && str_contains($old['type'], 'unsigned') && preg_match('/int|decimal|float|double/', $new['type'])) $new['type'] .= ' unsigned';
            if (! array_key_exists('autoIncrement', $given) && str_contains($old['extra'], 'auto_increment')) $new['extra'] = trim("{$new['extra']} auto_increment");
            $this->connection->reader->tables[$table]['columns'][$name] = $new;
        }
    }

    public function hasTable($table)
    {
        return $this->find($table)['columns'] !== [];
    }

    public function hasView($view)
    {
        return false;
    }

    public function getColumnListing($table)
    {
        return array_map('strval', array_keys($this->find($table)['columns']));
    }

    public function hasColumn($table, $column)
    {
        return in_array(strtolower($column), array_map('strtolower', $this->getColumnListing($table)), true);
    }

    public function hasColumns($table, array $columns)
    {
        return array_diff(array_map('strtolower', $columns), array_map('strtolower', $this->getColumnListing($table))) === [];
    }

    public function getColumnType($table, $column, $fullDefinition = false)
    {
        $type = $this->find($table)['columns'][$column]['type'] ?? throw new \InvalidArgumentException("There is no column with name '{$column}' on table '{$table}'.");

        return $fullDefinition ? $type : preg_replace('/\W.*$/s', '', $type);
    }

    public function getTables($schema = null)
    {
        return array_map(fn ($name) => ['name' => $name, 'schema' => null, 'schema_qualified_name' => $name, 'size' => 0, 'comment' => null, 'collation' => null, 'engine' => 'InnoDB'], array_keys($this->tables()));
    }

    public function getTableListing($schema = null, $schemaQualified = true)
    {
        return array_keys($this->tables());
    }

    public function getAllTables()
    {
        return array_map(fn ($name) => (object) ['Tables' => $name, 'Table_type' => 'BASE TABLE'], array_keys($this->tables()));
    }

    public function getViews($schema = null)
    {
        return [];
    }

    public function getColumns($table)
    {
        return array_values(array_map(fn ($c) => [
            'name' => $c['name'],
            'type_name' => preg_replace('/\W.*$/s', '', $c['type']),
            'type' => $c['type'],
            'collation' => null,
            'nullable' => $c['nullable'],
            'default' => $c['default'],
            'auto_increment' => str_contains($c['extra'], 'auto_increment'),
            'comment' => $c['comment'],
            'generation' => null,
        ], $this->find($table)['columns']));
    }

    public function getIndexes($table)
    {
        $t = $this->find($table);
        $index = fn ($name, $columns, $unique, $primary) => ['name' => strtolower($name), 'columns' => $columns, 'type' => 'btree', 'unique' => $unique, 'primary' => $primary];

        return array_merge(
            $t['primary'] === [] ? [] : [$index('primary', $t['primary'], true, true)],
            array_values(array_map(fn ($i) => $index($i['name'], $i['columns'], $i['unique'], false), $t['indexes']))
        );
    }

    public function getForeignKeys($table)
    {
        return array_values(array_map(fn ($fk) => [
            'name' => $fk['name'], 'columns' => $fk['columns'], 'foreign_schema' => null, 'foreign_table' => $fk['foreign_table'],
            'foreign_columns' => $fk['foreign_columns'], 'on_update' => strtolower($fk['on_update'] ?? 'no action'), 'on_delete' => strtolower($fk['on_delete'] ?? 'no action'),
        ], $this->find($table)['foreign_keys']));
    }

    public function dropAllTables()
    {
        $this->connection->reader->tables = [];
    }

    public function dropAllViews() {}

    public function withoutForeignKeyConstraints(\Closure $callback)
    {
        return $callback();
    }
}
