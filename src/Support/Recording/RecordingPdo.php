<?php

namespace MahmoudMhamed\DbLens\Support\Recording;

use PDO;
use PDOStatement;
use RuntimeException;

/** A PDO without a server. It knows the version to answer with, and refuses to run anything. */
class RecordingPdo extends PDO
{
    /** @var array<int,string> kept as well as thrown, since a migration may catch what is thrown */
    public array $refusals = [];

    public function __construct(private readonly string $version) {}

    private function refuse(string $sql): never
    {
        $this->refusals[] = $why = 'It uses PDO directly, which can\'t be followed. In: ' . mb_strimwidth(trim($sql), 0, 160, '…');
        throw new RuntimeException($why);
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_SERVER_VERSION ? $this->version : null;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return '1';
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'" . addslashes($string) . "'";
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }

    public function exec(string $statement): int|false
    {
        $this->refuse($statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->refuse($query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->refuse($query);
    }
}
