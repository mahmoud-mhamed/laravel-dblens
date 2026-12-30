<?php

namespace MahmoudMhamed\DbLens\Support;

/**
 * Hides the values of `dblens.masked_columns` on the server, so they never
 * reach the browser. Matching is by column name, ignoring case.
 */
final class MaskedColumns
{
    public const TEXT = '••••••';

    public static function has(string $column): bool
    {
        return in_array(strtolower($column), array_map('strtolower', (array) config('dblens.masked_columns', [])), true);
    }

    /** Replace masked values for display. NULL and '' stay as they are. */
    public static function row(array $row): array
    {
        foreach ($row as $column => $value) {
            if ($value !== null && $value !== '' && self::has((string) $column)) $row[$column] = self::TEXT;
        }

        return $row;
    }

    /**
     * Replace masked values in a row bound for an INSERT statement: NULL where
     * the column allows it, else '' — so the placeholder is never restored as data.
     *
     * @param  array<int,array{name:string,nullable:bool}>  $columns
     */
    public static function forInsert(array $row, array $columns): array
    {
        foreach ($columns as $c) {
            if (isset($row[$c['name']]) && self::has($c['name'])) $row[$c['name']] = $c['nullable'] ? null : '';
        }

        return $row;
    }
}
