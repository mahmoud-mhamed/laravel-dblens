<?php

namespace MahmoudMhamed\DbLens\Support\Drivers\Concerns;

use Generator;
use MahmoudMhamed\DbLens\Support\Row;

trait StreamsRows
{
    public function stream(string $sql, array $bindings = []): Generator
    {
        foreach ($this->conn->cursor($sql, $bindings) as $row) {
            yield Row::from($row);
        }
    }

    public function withLimits(callable $callback, int $seconds, int $rows): mixed
    {
        return $callback();
    }
}
