<?php

namespace MahmoudMhamed\DbLens\Services;

/** Finds tables without a primary key, and indexes that cost writes without helping reads. */
class IndexAdvisor
{
    public function __construct(protected SchemaInspector $schema, protected ServerMonitor $monitor) {}

    /**
     * @return array{
     *     without_primary:array<int,string>,
     *     duplicates:array<int,array{table:string,name:string,columns:array<int,string>,covered_by:string,covering_columns:array<int,string>}>,
     *     unused:array<int,array{table:string,name:string,columns:array<int,string>}>|null,
     *     since:?string,
     *     unused_error:?string,
     * }
     */
    public function report(string $connection): array
    {
        $special = array_map(fn ($i) => "{$i['table']}\0{$i['name']}", $this->monitor->specialIndexes($connection));
        try {
            $unread = $this->monitor->unreadIndexes($connection);
            $error = null;
        } catch (\Throwable $e) {
            [$unread, $error] = [null, $e->getMessage()];
        }
        $unreadKeys = array_map(fn ($i) => "{$i['table']}\0{$i['name']}", $unread['indexes'] ?? []);

        $report = ['without_primary' => [], 'duplicates' => [], 'unused' => $unread === null ? null : [], 'since' => $unread['since'] ?? null, 'unused_error' => $error];

        foreach (array_column($this->schema->tables($connection), 'name') as $table) {
            if ($this->schema->primaryKey($connection, $table) === []) $report['without_primary'][] = $table;

            $indexes = array_values(array_filter(
                $this->schema->indexes($connection, $table),
                fn ($i) => ! in_array("{$table}\0{$i['name']}", $special, true) && ! in_array('', $i['columns'], true)
            ));
            $foreignKeys = array_column($this->schema->foreignKeys($connection, $table), 'column');

            foreach ($indexes as $index) {
                if ($cover = $this->coveredBy($index, $indexes)) {
                    $report['duplicates'][] = [
                        'table' => $table, 'name' => $index['name'], 'columns' => $index['columns'],
                        'covered_by' => $cover['name'], 'covering_columns' => $cover['columns'],
                    ];
                } elseif (! $index['unique'] && ! $index['primary']
                    && in_array("{$table}\0{$index['name']}", $unreadKeys, true)
                    // MySQL needs an index on a foreign key's column.
                    && ! in_array($index['columns'][0], $foreignKeys, true)) {
                    $report['unused'][] = ['table' => $table, 'name' => $index['name'], 'columns' => $index['columns']];
                }
            }
        }

        return $report;
    }

    /**
     * Another index that already does this one's job: it starts with the same
     * columns in the same order. A unique index also enforces a rule, so only
     * one on exactly the same columns can stand in for it.
     */
    protected function coveredBy(array $index, array $indexes): ?array
    {
        if ($index['primary']) return null;

        foreach ($indexes as $other) {
            if ($other['name'] === $index['name']) continue;
            $same = $other['columns'] === $index['columns'];
            if (! $same && ($index['unique'] || array_slice($other['columns'], 0, count($index['columns'])) !== $index['columns'])) continue;
            if ($same && $index['unique'] && ! $other['unique']) continue;
            // Of two equals, keep the stronger one, then the first by name.
            $rank = fn ($i) => [$i['primary'] ? 0 : 1, $i['unique'] ? 0 : 1, $i['name']];
            if ($same && ($rank($other) <=> $rank($index)) > 0) continue;

            return $other;
        }

        return null;
    }
}
