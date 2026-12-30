<?php

namespace MahmoudMhamed\DbLens\Support\Sql;

/**
 * Decides whether a raw SQL string is a single, read-only statement.
 *
 * The check is deliberately strict: anything it can't recognise as a read is
 * treated as a write. It is the first of two layers — the statement also runs
 * inside DriverInterface::readOnly(), where the database itself refuses writes
 * the text can't reveal (e.g. a stored function that updates a table).
 */
class ReadOnlyGuard
{
    /** Stand-ins for quoted text, so its content is never read as SQL. */
    private const STRING = "''";
    private const IDENTIFIER = '""';

    /** SQLite pragmas that only report, even when given an argument. */
    private const PRAGMAS_WITH_ARGUMENT = [
        'table_info', 'table_xinfo', 'table_list', 'index_list', 'index_info', 'index_xinfo',
        'foreign_key_list', 'foreign_key_check', 'integrity_check', 'quick_check',
    ];

    /** SQLite pragmas that report when bare, but change a setting when given a value. */
    private const PRAGMAS_BARE = [
        'application_id', 'auto_vacuum', 'automatic_index', 'busy_timeout', 'cache_size', 'cell_size_check',
        'collation_list', 'compile_options', 'data_version', 'database_list', 'defer_foreign_keys', 'encoding',
        'foreign_keys', 'freelist_count', 'function_list', 'ignore_check_constraints', 'journal_mode',
        'journal_size_limit', 'legacy_alter_table', 'locking_mode', 'max_page_count', 'mmap_size', 'module_list',
        'page_count', 'page_size', 'pragma_list', 'query_only', 'read_uncommitted', 'recursive_triggers',
        'reverse_unordered_selects', 'schema_version', 'secure_delete', 'synchronous', 'temp_store', 'threads',
        'trusted_schema', 'user_version', 'wal_autocheckpoint',
    ];

    /**
     * T-SQL runs several statements without a `;` between them, so a batch
     * that starts with SELECT can carry any of these further along.
     */
    private const SQLSRV_FORBIDDEN = 'ALTER|BACKUP|BEGIN|BULK|COMMIT|CREATE|DBCC|DENY|DROP|EXEC|EXECUTE'
        . '|GRANT|KILL|OPENDATASOURCE|OPENQUERY|OPENROWSET|RECONFIGURE|RESTORE|REVERT|REVOKE|ROLLBACK|SAVE|SET'
        . '|SHUTDOWN|TRUNCATE|UPDATETEXT|USE|WRITETEXT';

    public static function isRead(string $sql, string $driver): bool
    {
        $code = self::code($sql, $driver);
        if ($code === null) return false;

        // One statement only: `SELECT 1; DELETE …` runs both wherever the
        // host app has PDO's emulated prepares turned on.
        $code = rtrim($code, "; \t\n\r\0\x0B");
        if (str_contains($code, ';')) return false;

        if (! preg_match('/^[\s(]*([a-z]+)\b/i', $code, $m)) return false;

        return match (strtoupper($m[1])) {
            'SELECT', 'WITH' => ! self::writes($code, $driver),
            'EXPLAIN', 'DESC', 'DESCRIBE' => $driver !== 'sqlsrv' && self::explainIsRead($code, $driver),
            'SHOW' => $driver !== 'sqlsrv' && ! self::writes($code, $driver),
            'PRAGMA' => $driver === 'sqlite' && self::pragmaIsRead($code),
            default => false,
        };
    }

    /** Is this a read that returns rows from a SELECT, rather than SHOW or EXPLAIN? */
    public static function isSelect(string $sql, string $driver): bool
    {
        return self::isRead($sql, $driver)
            && preg_match('/^[\s(]*(SELECT|WITH)\b/i', (string) self::code($sql, $driver)) === 1;
    }

    /** Is this an EXPLAIN that shows the plan of a write, without running it? */
    public static function explainsWrite(string $sql, string $driver): bool
    {
        $code = self::code($sql, $driver);

        return $code !== null
            && preg_match('/^\s*(EXPLAIN|DESC|DESCRIBE)\b/i', $code)
            && self::isRead($sql, $driver)
            && self::writes($code, $driver);
    }

    /**
     * The statement with a `?` for every string and number, and without
     * comments. Text the server cut short is fine. Null when it can't be read.
     */
    public static function withoutValues(string $sql, string $driver): ?string
    {
        $code = self::code($sql, $driver, forDisplay: true);

        return $code === null ? null : trim(preg_replace('/(?<![\w$\x80-\xff])(?:0x[0-9a-f]+|\d+(?:\.\d+)?(?:e[+-]?\d+)?)(?![\w$\x80-\xff])/i', '?', $code));
    }

    /**
     * Does the statement contain a write verb outside quotes and comments?
     * Covers `WITH … DELETE`, data-modifying CTEs and `SELECT … INTO`.
     */
    private static function writes(string $code, string $driver): bool
    {
        if ($driver === 'sqlsrv') {
            return (bool) preg_match('/\b(INSERT|UPDATE|DELETE|MERGE|INTO|' . self::SQLSRV_FORBIDDEN . ')\b/i', $code);
        }

        // Row locks are part of a SELECT, and `t.update` is a column.
        $code = preg_replace('/\bFOR\s+(NO\s+KEY\s+)?UPDATE\b/i', ' ', $code);
        $code = preg_replace('/(?:\b[a-z_]\w*|' . self::IDENTIFIER . ')(?:\s*\.\s*\w+)+/i', ' ', $code);

        // INSERT(…) and REPLACE(…) are string functions. Only PostgreSQL has MERGE.
        $merge = $driver === 'pgsql' ? 'MERGE|' : '';
        return (bool) preg_match('/\b(UPDATE|DELETE|' . $merge . 'INTO|(INSERT|REPLACE)\b(?!\s*\())\b/i', $code);
    }

    /** EXPLAIN only plans a statement, unless ANALYZE makes it run for real. */
    private static function explainIsRead(string $code, string $driver): bool
    {
        // Everything between EXPLAIN and the statement it explains.
        $options = preg_split('/\b(SELECT|WITH|INSERT|UPDATE|DELETE|REPLACE|MERGE)\b/i', $code, 2)[0];
        $options = preg_replace('/\bANALY[ZS]E\s+(FALSE|OFF|0)\b/i', ' ', $options);

        // A quoted name may be "analyze", so it counts as one.
        if (! preg_match('/\bANALY[ZS]E\b|' . self::IDENTIFIER . '/i', $options)) return true;

        return ! self::writes($code, $driver)
            && ! preg_match('/\b(CREATE|REFRESH|EXECUTE|DECLARE)\b/i', $options);
    }

    private static function pragmaIsRead(string $code): bool
    {
        if (! preg_match('/^\s*PRAGMA\s+(?:\w+\s*\.\s*)?(\w+)\s*(\(.*\))?\s*$/is', $code, $m)) return false;

        $name = strtolower($m[1]);
        if (in_array($name, self::PRAGMAS_WITH_ARGUMENT, true)) return true;

        return empty($m[2]) && in_array($name, self::PRAGMAS_BARE, true);
    }

    /**
     * The statement with comments removed and quoted text blanked out, using
     * the driver's own quoting rules. Null when it can't be read reliably.
     *
     * @param  bool  $forDisplay  keep quoted names, show strings as `?`, and take
     *         a statement that ends inside a quote or comment as cut short
     */
    private static function code(string $sql, string $driver, bool $forDisplay = false): ?string
    {
        // Databases disagree on whether these end a comment or the statement.
        if (preg_match('/\0|\r(?!\n)/', $sql)) return null;

        $out = '';
        $len = strlen($sql);
        $mysql = $driver === 'mysql';
        $string = $forDisplay ? '?' : self::STRING;

        for ($i = 0; $i < $len;) {
            $ch = $sql[$i];
            $two = substr($sql, $i, 2);

            // Line comments. MySQL needs whitespace after `--`: `1--1` is maths.
            if (($two === '--' && (! $mysql || $i + 2 >= $len || ctype_space($sql[$i + 2]) || ctype_cntrl($sql[$i + 2])))
                || ($mysql && $ch === '#')) {
                $i += strcspn($sql, "\n", $i);
                $out .= ' ';
                continue;
            }

            if ($two === '/*') {
                // MySQL executes the content of /*! … */ (and MariaDB /*M! … */).
                if ($mysql && preg_match('/\G\/\*M?!/', $sql, $m, 0, $i)) return null;
                $end = self::blockCommentEnd($sql, $i, in_array($driver, ['pgsql', 'sqlsrv'], true));
                if ($end === null) return $forDisplay ? $out . '…' : null;
                $i = $end;
                $out .= ' ';
                continue;
            }

            if ($driver === 'pgsql' && $ch === '$'
                && ! preg_match('/[\w$\x80-\xff]/', substr($out, -1))
                && preg_match('/\G\$(?:[a-z_\x80-\xff][\w\x80-\xff]*)?\$/i', $sql, $m, 0, $i)) {
                $end = strpos($sql, $m[0], $i + strlen($m[0]));
                if ($end === false) return $forDisplay ? "{$out}?…" : null;
                $i = $end + strlen($m[0]);
                $out .= $string;
                continue;
            }

            $close = match (true) {
                $ch === "'", $ch === '"' => $ch,
                $ch === '`' && in_array($driver, ['mysql', 'sqlite'], true) => '`',
                $ch === '[' && in_array($driver, ['sqlite', 'sqlsrv'], true) => ']',
                default => null,
            };
            if ($close === null) {
                $out .= $ch;
                $i++;
                continue;
            }

            $escapes = ($mysql && $ch !== '`')
                || ($driver === 'pgsql' && $ch === "'" && preg_match('/(?:^|[^\w$\x80-\xff])E$/i', substr($out, -2)));
            $end = self::quoteEnd($sql, $i + 1, $close, $escapes);
            // In MySQL "…" is a string too.
            $isString = $ch === "'" || ($forDisplay && $mysql && $ch === '"');
            if ($end === null) return $forDisplay ? $out . ($isString ? '?' : '') . '…' : null;
            $out .= $isString ? $string : ($forDisplay ? substr($sql, $i, $end - $i) : self::IDENTIFIER);
            $i = $end;
        }

        return $out;
    }

    /** Offset just past the closing quote, honouring doubled and escaped quotes. */
    private static function quoteEnd(string $sql, int $i, string $close, bool $escapes): ?int
    {
        for ($len = strlen($sql); $i < $len; $i++) {
            if ($escapes && $sql[$i] === '\\') {
                $i++;
            } elseif ($sql[$i] === $close) {
                if (($sql[$i + 1] ?? '') !== $close) return $i + 1;
                $i++;
            }
        }

        return null;
    }

    /** Offset just past the comment opened at $i. PostgreSQL and SQL Server nest them. */
    private static function blockCommentEnd(string $sql, int $i, bool $nested): ?int
    {
        $depth = 0;
        for ($len = strlen($sql); $i < $len; $i++) {
            $two = substr($sql, $i, 2);
            if ($two === '/*' && ($depth === 0 || $nested)) {
                $depth++;
                $i++;
            } elseif ($two === '*/') {
                $i++;
                if (--$depth === 0) return $i + 1;
            }
        }

        return null;
    }
}
