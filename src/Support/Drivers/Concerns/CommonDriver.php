<?php

namespace MahmoudMhamed\DbLens\Support\Drivers\Concerns;

/** What most databases have in common. */
trait CommonDriver
{
    public function page(int $limit, int $offset = 0, bool $ordered = false): string
    {
        return " LIMIT {$limit}" . ($offset > 0 ? " OFFSET {$offset}" : '');
    }

    public function overriding(): string
    {
        return '';
    }

    public function withOwnNumbers(string $table, callable $insert): mixed
    {
        return $insert();
    }

    public function sequenceSql(string $table): array
    {
        return [];
    }

    public function viewSql(array $tables): array
    {
        return ['drop' => [], 'create' => []];
    }

    /**
     * What goes after DEFAULT, or null for no default.
     *
     * @param  array{type:string,default?:?string,default_is?:?string}  $def  default_is: `expression`
     *         or `literal` where that is known, rather than told by how the text looks
     * @param  string  $keywords  a pattern for what this database takes unquoted
     */
    protected function defaultSql(array $def, string $keywords): ?string
    {
        $default = $def['default'] ?? null;
        $is = $def['default_is'] ?? null;
        if ($default === null || ($default === '' && $is !== 'literal')) return null;
        if ($is === 'expression') return $default;
        $isText = preg_match('/char|text|enum|^set|string|json|uuid/i', $def['type']) === 1;
        // MySQL 5.7 doesn't say that the current time isn't text.
        $mayBeKeyword = $is !== 'literal' || preg_match('/^(timestamp|datetime)/i', $def['type']) === 1;
        if ($mayBeKeyword && preg_match("/^({$keywords})$/i", $default)) return $default;
        if (is_numeric($default) && ! $isText) return $default;
        if (preg_match('/^bit/i', $def['type']) && preg_match("/^b'[01]*'$/i", $default)) return $default;

        return $this->conn->getPdo()->quote($default);
    }
}
