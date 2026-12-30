<?php

namespace MahmoudMhamed\DbLens\Support\Sql;

use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;
use MahmoudMhamed\DbLens\Support\Row;

/** A value written into an INSERT statement for dumps and copied rows. */
final class Literal
{
    /** @param  string  $type  the column's type */
    public static function of(DriverInterface $driver, mixed $value, string $type = ''): string
    {
        $pgsql = $driver->name() === 'pgsql';
        if ($value === null) return 'NULL';
        if (is_bool($value)) return $pgsql ? ($value ? 'true' : 'false') : ($value ? '1' : '0');
        if (is_int($value)) return (string) $value;
        // PostgreSQL has NaN and Infinity as values, but not as numbers in SQL.
        if (is_float($value)) return is_finite($value) ? Row::float($value) : "'" . Row::float($value) . "'";
        if (Row::isBinary($value) || ($pgsql && strtolower($type) === 'bytea')) {
            $hex = bin2hex($value);

            return match ($driver->name()) {
                'pgsql' => "'\\x{$hex}'",
                'sqlite' => "X'{$hex}'",
                default => $hex === '' ? "''" : "0x{$hex}",
            };
        }

        return $driver->connection()->getPdo()->quote((string) $value);
    }
}
