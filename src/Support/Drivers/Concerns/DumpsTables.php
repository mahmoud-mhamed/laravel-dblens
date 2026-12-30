<?php

namespace MahmoudMhamed\DbLens\Support\Drivers\Concerns;

/** What most databases need in a SQL dump: little beyond the CREATE TABLE. */
trait DumpsTables
{
    public function sequenceSql(string $table): array
    {
        return [];
    }

    public function viewSql(array $tables): array
    {
        return ['drop' => [], 'create' => []];
    }
}
