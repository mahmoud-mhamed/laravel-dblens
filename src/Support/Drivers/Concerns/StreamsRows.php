<?php

namespace MahmoudMhamed\DbLens\Support\Drivers\Concerns;

use Generator;

trait StreamsRows
{
    public function stream(string $sql, array $bindings = []): Generator
    {
        foreach ($this->conn->cursor($sql, $bindings) as $row) {
            yield (array) $row;
        }
    }

    public function withLimits(callable $callback, int $seconds, int $rows): mixed
    {
        return $callback();
    }
}
