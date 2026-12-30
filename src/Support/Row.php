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

    /** The value for display: a binary one as its size. */
    public static function shown(mixed $value): mixed
    {
        return self::isBinary($value) ? '(binary, ' . number_format(strlen($value)) . ' bytes)' : $value;
    }
}
