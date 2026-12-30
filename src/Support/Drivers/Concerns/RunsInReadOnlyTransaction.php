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
     * @param  ?string  $before  run before the transaction starts, unless one is open already
     * @param  ?string  $inside  run first thing in it, or in the savepoint
     */
    protected function inReadOnlyTransaction(callable $callback, ?string $before = null, ?string $inside = null): mixed
    {
        $conn = $this->conn;
        // The PDO that Connection::select() is about to use, which may be a replica.
        $pdo = $conn->getReadPdo();
        $nested = $conn->transactionLevel() > 0;
        if (! $nested && $pdo->inTransaction()) {
            throw new \RuntimeException('DbLens: this connection has a transaction that Laravel does not know of, so nothing can be read safely in it.');
        }

        // Laravel has to know of the transaction. Outside of one, it takes the
        // database's refusal of a write for a lost connection, opens a new one,
        // and runs the statement again there, where nothing refuses it.
        $write = $conn->getRawPdo();
        if (! $nested && $pdo !== $write) $conn->setPdo($pdo);
        $level = $conn->transactionLevel();

        try {
            if ($before && ! $nested) $pdo->exec($before);
            $conn->beginTransaction();
            if ($inside) $pdo->exec($inside);

            return $callback();
        } finally {
            try {
                if ($conn->transactionLevel() > $level) $conn->rollBack($level);
                if (! $nested && $pdo !== $write) $conn->setPdo($write);
            } catch (\Throwable $e) {
                // The connection is gone or unusable. Drop it, so the host app
                // reconnects instead of inheriting a read-only transaction.
                $conn->disconnect();
            }
        }
    }
}
