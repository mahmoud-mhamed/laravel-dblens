<?php

namespace MahmoudMhamed\DbLens\Support\Schema;

/**
 * Reads a column's default as its database prints it. Only MySQL gives the
 * value itself and says when it is an expression; this makes the others do so.
 */
final class ColumnDefault
{
    /** In `extra`, as MySQL has it. */
    private const FLAG = 'DEFAULT_GENERATED';

    /**
     * The column with the plain value in `default`, or with an expression there
     * and the flag in `extra`.
     *
     * @param  string  $dialect  mariadb, pgsql, sqlite or sqlsrv
     */
    public static function read(array $column, string $dialect): array
    {
        if ($column['default'] === null) return $column;
        [$column['default'], $isExpression] = self::parse(trim((string) $column['default']), $dialect);
        if ($isExpression) $column['extra'] = trim(($column['extra'] ?? '') . ' ' . self::FLAG);

        return $column;
    }

    public static function isExpression(array $column): bool
    {
        return stripos((string) ($column['extra'] ?? ''), self::FLAG) !== false;
    }

    /** @return array{0:?string,1:bool} */
    private static function parse(string $default, string $dialect): array
    {
        if ($dialect === 'sqlsrv') $default = self::withoutParentheses($default);
        if ($dialect === 'pgsql') $default = preg_replace('/^(NULL|(?:B|E)?\'(?:[^\']|\'\')*\')::[\w\s"\[\],().]+$/s', '$1', $default);

        if (strcasecmp($default, 'NULL') === 0) return [null, false];
        if (preg_match('/^N?\'((?:[^\']|\'\')*)\'$/s', $default, $m)) {
            $value = str_replace("''", "'", $m[1]);

            return [$dialect === 'mariadb' ? preg_replace('/\\\\(.)/s', '$1', $value) : $value, false];
        }
        if ($dialect === 'sqlite' && preg_match('/^"((?:[^"]|"")*)"$/s', $default, $m)) return [str_replace('""', '"', $m[1]), false];
        if (is_numeric($default) || preg_match('/^(true|false|[bx]\'[0-9a-f]*\')$/i', $default)) return [$default, false];

        return [$default, true];
    }

    /** ((0)) → 0, but (a) + (b) stays. */
    private static function withoutParentheses(string $sql): string
    {
        while (str_starts_with($sql, '(') && str_ends_with($sql, ')')) {
            $depth = 0;
            // Quoted text may hold parentheses of its own.
            foreach (str_split(preg_replace_callback("/'(?:[^']|'')*'/", fn ($m) => str_repeat('_', strlen($m[0])), $sql)) as $i => $ch) {
                $depth += ['(' => 1, ')' => -1][$ch] ?? 0;
                if ($depth === 0 && $i < strlen($sql) - 1) return $sql;
            }
            $sql = trim(substr($sql, 1, -1));
        }

        return $sql;
    }
}
