<?php

namespace MahmoudMhamed\DbLens\Http\Concerns;

use Illuminate\Http\Request;
use MahmoudMhamed\DbLens\Services\SchemaInspector;

/** Reads the browse page's search and filters, so an export can use the same ones. */
trait ReadsTableFilters
{
    /** @return array{search:string,filters:array<int,array<string,mixed>>} */
    protected function tableFilters(Request $request, SchemaInspector $schema, string $connection, string $table): array
    {
        $filters = array_values(array_filter((array) $request->query('filters', []), 'is_array'));
        $colFilters = array_filter((array) $request->query('col_filters', []), fn ($v) => is_scalar($v) && $v !== '');

        if ($colFilters !== []) {
            $types = array_column($schema->columns($connection, $table), 'type', 'name');
            foreach ($colFilters as $col => $value) {
                if (! isset($types[$col])) continue;
                $isText = preg_match('/char|text|enum|json|uuid/i', $types[$col]);
                $filters[] = ['column' => $col, 'op' => $isText ? 'LIKE' : '=', 'value' => $isText ? "%{$value}%" : $value, 'enabled' => '1'];
            }
        }

        return ['search' => trim((string) $request->query('search', '')), 'filters' => $filters];
    }

    /** Would these filters leave rows out? Disabled filters don't. */
    protected function isFiltered(array $options): bool
    {
        return $options['search'] !== ''
            || array_filter($options['filters'], fn ($f) => ! in_array($f['enabled'] ?? '1', ['0', 0, false, 'false'], true)) !== [];
    }
}
