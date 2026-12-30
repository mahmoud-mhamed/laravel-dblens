<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Support\Str;

/** The current user's query history and saved queries, for one database. */
class QueryLibrary
{
    private const MAX_LENGTH = 20000;

    public function __construct(protected PrivateStore $store) {}

    /** @return array{history:array<int,array<string,mixed>>,saved:array<int,array{id:string,name:string,sql:string}>} newest first */
    public function for(string $connection): array
    {
        return ($this->store->get($this->store->userFile('queries', $connection)) ?? []) + ['history' => [], 'saved' => []];
    }

    public function remember(string $connection, string $sql, ?array $result, ?string $error): void
    {
        $keep = (int) config('dblens.sql_editor.history', 50);
        $sql = trim($sql);
        if ($keep <= 0 || $sql === '' || strlen($sql) > self::MAX_LENGTH) return;

        $this->change($connection, function (array $data) use ($sql, $result, $error, $keep) {
            // Running a query again moves it to the top.
            $others = array_filter($data['history'], fn ($q) => $q['sql'] !== $sql);
            array_unshift($others, [
                'id' => Str::lower(Str::random(10)),
                'sql' => $sql,
                'at' => now()->toIso8601String(),
                'ms' => $result['duration_ms'] ?? null,
                'rows' => $result === null ? null : ($result['affected'] ?? count($result['rows'])),
                'error' => $error === null ? null : Str::limit($error, 200),
            ]);

            return ['history' => array_slice($others, 0, $keep)] + $data;
        });
    }

    public function clearHistory(string $connection): void
    {
        $this->change($connection, fn (array $data) => ['history' => []] + $data);
    }

    /** Saving under a name that exists replaces that query. */
    public function save(string $connection, string $name, string $sql): void
    {
        $this->change($connection, function (array $data) use ($name, $sql) {
            $others = array_filter($data['saved'], fn ($q) => $q['name'] !== $name);
            $others[] = ['id' => Str::lower(Str::random(10)), 'name' => $name, 'sql' => $sql];
            usort($others, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

            return ['saved' => $others] + $data;
        });
    }

    public function forget(string $connection, string $id): void
    {
        $this->change($connection, fn (array $data) => ['saved' => array_values(array_filter($data['saved'], fn ($q) => $q['id'] !== $id))] + $data);
    }

    private function change(string $connection, callable $change): void
    {
        $this->store->put($this->store->userFile('queries', $connection), $change($this->for($connection)));
    }
}
