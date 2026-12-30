<?php

namespace MahmoudMhamed\DbLens\Support\Schema;

/**
 * What the structure $from needs to become the structure $to. Both come from
 * SchemaSnapshot. A rename can't be told from a drop and an add, so it shows
 * up as those two.
 */
final class SchemaDiff
{
    /** @var array<string,array> tables only in $to */
    public array $create = [];

    /** @var array<string,array> tables only in $from */
    public array $drop = [];

    /** @var array<string,array<string,array>> table => what differs */
    public array $alter = [];

    public function __construct(array $from, array $to)
    {
        ksort($from);
        ksort($to);
        $this->create = array_diff_key($to, $from);
        $this->drop = array_diff_key($from, $to);

        foreach (array_intersect_key($to, $from) as $table => $new) {
            $old = $from[$table];
            $change = [
                'add_columns' => array_diff_key($new['columns'], $old['columns']),
                'drop_columns' => array_diff_key($old['columns'], $new['columns']),
                'change_columns' => [],
                'add_indexes' => array_diff_key($new['indexes'], $old['indexes']),
                'drop_indexes' => array_diff_key($old['indexes'], $new['indexes']),
                'add_foreign_keys' => array_diff_key($new['foreign_keys'], $old['foreign_keys']),
                'drop_foreign_keys' => array_diff_key($old['foreign_keys'], $new['foreign_keys']),
                'primary' => $old['primary'] === $new['primary'] ? [] : ['from' => $old['primary'], 'to' => $new['primary']],
            ];
            foreach (array_intersect_key($new['columns'], $old['columns']) as $name => $column) {
                $what = [];
                foreach (['type', 'nullable', 'default_key', 'auto', 'on_update', 'generated'] as $key) {
                    if ($column[$key] !== $old['columns'][$name][$key]) $what[] = $key;
                }
                if ($what !== []) $change['change_columns'][$name] = ['from' => $old['columns'][$name], 'to' => $column, 'what' => $what];
            }
            if (array_filter($change) !== []) {
                // The whole new column list, to place added columns.
                $this->alter[$table] = $change + ['order' => array_keys($new['columns'])];
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->create === [] && $this->drop === [] && $this->alter === [];
    }

    /** @return array<int,array{0:string,1:string,2:string,3:string}> [added|removed|changed, table, what, key] */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->create as $table => $t) $lines[] = ['added', $table, 'table with ' . count($t['columns']) . ' column(s)', $table];
        foreach ($this->drop as $table => $t) $lines[] = ['removed', $table, 'table with ' . count($t['columns']) . ' column(s)', $table];
        foreach ($this->alter as $table => $c) {
            foreach (['add' => 'added', 'drop' => 'removed'] as $action => $kind) {
                foreach ($c["{$action}_columns"] as $name => $column) $lines[] = [$kind, $table, "column {$name} " . self::describe($column), "{$table}|column|{$name}"];
                foreach ($c["{$action}_indexes"] as $key => $i) $lines[] = [$kind, $table, ($i['unique'] ? 'unique index ' : 'index ') . "{$i['name']} (" . implode(', ', $i['columns']) . ')', "{$table}|index|{$key}"];
                foreach ($c["{$action}_foreign_keys"] as $key => $fk) {
                    $rules = ($fk['on_delete'] ? " on delete {$fk['on_delete']}" : '') . ($fk['on_update'] ? " on update {$fk['on_update']}" : '');
                    $lines[] = [$kind, $table, "foreign key {$fk['column']} → {$fk['foreign_table']}.{$fk['foreign_column']}" . strtolower($rules), "{$table}|foreign_key|{$key}"];
                }
            }
            foreach ($c['change_columns'] as $name => $ch) $lines[] = ['changed', $table, "column {$name}: " . self::describe($ch['from']) . ' → ' . self::describe($ch['to']), "{$table}|column|{$name}"];
            if ($c['primary']) $lines[] = ['changed', $table, 'primary key: (' . implode(', ', $c['primary']['from']) . ') → (' . implode(', ', $c['primary']['to']) . ')', "{$table}|primary"];
        }

        return $lines;
    }

    private static function describe(array $c): string
    {
        return $c['type'] . ($c['nullable'] ? ' null' : ' not null')
            . ($c['default'] !== null ? " default {$c['default']}" : '')
            . ($c['on_update'] ? ' on update now' : '') . ($c['auto'] ? ' auto-increment' : '') . ($c['generated'] ? ' generated' : '');
    }
}
