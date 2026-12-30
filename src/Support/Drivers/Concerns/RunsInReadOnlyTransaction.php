<?php

namespace MahmoudMhamed\DbLens\Support\Drivers\Concerns;

/**
 * Runs a callback in a read-only transaction that is always rolled back.
 *
 * The connection belongs to the host app, so a transaction it already has open
 * is never committed or closed: a savepoint is used inside it instead.
 */
trait RunsInReadOnlyTransaction
{
    /**
     * @param  string  $begin   opens a read-only transaction
     * @param  ?string $nested  makes a savepoint read-only, where supported
     */
    protected function inReadOnlyTransaction(callable $callback, string $begin, ?string $nested = null): mixed
    {
        // The PDO that Connection::select() is about to use.
        $pdo = $this->conn->getReadPdo();

        if ($pdo->inTransaction()) {
            $open = ['SAVEPOINT dblens_read_only', $nested];
            $close = ['ROLLBACK TO SAVEPOINT dblens_read_only', 'RELEASE SAVEPOINT dblens_read_only'];
        } else {
            $open = [$begin];
            $close = ['ROLLBACK'];
        }

        foreach (array_filter($open) as $sql) $pdo->exec($sql);

        try {
            return $callback();
        } finally {
            try {
                foreach ($close as $sql) $pdo->exec($sql);
            } catch (\Throwable $e) {
                // The connection is gone or unusable. Drop it, so the host app
                // reconnects instead of inheriting a read-only transaction.
                $this->conn->disconnect();
            }
        }
    }
}
