<?php

namespace MahmoudMhamed\DbLens\Support;

/** Rows as plain arrays of values. */
final class Row
{
    /** PostgreSQL gives binary columns as streams, which can be read only once. */
    public static function from(object|array $row): array
    {
        return array_map(fn ($v) => is_resource($v) ? (string) stream_get_contents($v) : $v, (array) $row);
    }

    /** Can this be shown and edited as text? */
    public static function isBinary(mixed $value): bool
    {
        return is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'));
    }

    /** The value for display: a binary one as its size, and false, which PHP writes as nothing, as 0. */
    public static function shown(mixed $value): mixed
    {
        if (is_float($value)) return self::float($value);
        if (is_bool($value)) return (int) $value;

        return self::isBinary($value) ? '(binary, ' . number_format(strlen($value)) . ' bytes)' : $value;
    }

    /** Every digit of it. A cast to string, which PDO does too, rounds to 14. */
    public static function float(float $value): string
    {
        return match (true) {
            is_nan($value) => 'NaN',
            is_infinite($value) => $value < 0 ? '-Infinity' : 'Infinity',
            default => json_encode($value),
        };
    }

    /** The row with its floats as text, to be bound or written without rounding them. */
    public static function exact(array $row): array
    {
        return array_map(fn ($v) => is_float($v) ? self::float($v) : $v, $row);
    }
}
