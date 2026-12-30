<?php

namespace MahmoudMhamed\DbLens\Support\Sql;

use Illuminate\Database\Query\Expression;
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
        if (Row::isBinary($value) || self::isBinaryType($driver, $type)) {
            $hex = bin2hex($value);

            return match ($driver->name()) {
                'pgsql' => "'\\x{$hex}'",
                'sqlite' => "X'{$hex}'",
                'sqlsrv' => "0x{$hex}",
                default => $hex === '' ? "''" : "0x{$hex}",
            };
        }

        $quoted = $driver->connection()->getPdo()->quote((string) $value);

        // Without the N, SQL Server reads the text in the database's own code page.
        return $driver->name() === 'sqlsrv' && ! str_starts_with($quoted, 'N') ? "N{$quoted}" : $quoted;
    }

    /**
     * The value as it can be bound. A few databases take a binary one only when
     * it is written out in the statement.
     */
    public static function bindable(DriverInterface $driver, mixed $value, string $type): mixed
    {
        if ($value === null && $driver->name() !== 'sqlsrv') return null;

        return ($value === null || is_string($value)) && self::isBinaryType($driver, $type) ? new Expression(self::of($driver, $value, $type)) : $value;
    }

    private static function isBinaryType(DriverInterface $driver, string $type): bool
    {
        return match ($driver->name()) {
            'pgsql' => strtolower($type) === 'bytea',
            'sqlsrv' => preg_match('/binary|^image$/i', $type) === 1,
            default => false,
        };
    }
}
