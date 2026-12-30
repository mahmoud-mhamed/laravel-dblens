<?php

namespace MahmoudMhamed\DbLens\Services;

use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;
use MahmoudMhamed\DbLens\Support\MaskedColumns;
use MahmoudMhamed\DbLens\Support\Sql\ReadOnlyGuard;
use RuntimeException;

/**
 * What the database server is doing: running queries, the slowest ones since
 * its statistics were reset, and which indexes nothing has read.
 *
 * Every method covers the connection's own database only. The lists are null
 * where the driver has no such statistics.
 */
class ServerMonitor
{
    public function __construct(protected ConnectionManager $cm, protected SchemaInspector $schema) {}

    /** @return array<int,array{id:int,user:?string,state:?string,seconds:int,query:?string,idle:bool}>|null */
    public function running(string $connection): ?array
    {
        $driver = $this->cm->driver($connection);
        $rows = match ($driver->name()) {
            'mysql' => $driver->connection()->select(
                "SELECT ID AS id, USER AS user, COALESCE(NULLIF(STATE, ''), COMMAND) AS state, TIME AS seconds, INFO AS query, COMMAND = 'Sleep' AS idle
                 FROM information_schema.PROCESSLIST
                 WHERE DB = ? AND ID <> CONNECTION_ID() ORDER BY COMMAND = 'Sleep', TIME DESC",
                [$driver->connection()->getDatabaseName()]
            ),
            'pgsql' => $driver->connection()->select(
                "SELECT pid AS id, usename AS user, concat_ws(' · ', state, wait_event_type) AS state,
                        GREATEST(0, EXTRACT(EPOCH FROM now() - COALESCE(query_start, backend_start)))::int AS seconds, query,
                        CASE WHEN state = 'idle' THEN 1 ELSE 0 END AS idle
                 FROM pg_stat_activity
                 WHERE datname = current_database() AND pid <> pg_backend_pid() AND state IS NOT NULL ORDER BY idle, seconds DESC"
            ),
            'sqlsrv' => $driver->connection()->select(
                'SELECT r.session_id AS id, s.login_name AS [user], r.status AS state, r.total_elapsed_time / 1000 AS seconds, t.text AS query, 0 AS idle
                 FROM sys.dm_exec_requests r
                 JOIN sys.dm_exec_sessions s ON s.session_id = r.session_id
                 CROSS APPLY sys.dm_exec_sql_text(r.sql_handle) t
                 WHERE r.database_id = DB_ID() AND r.session_id <> @@SPID ORDER BY r.total_elapsed_time DESC'
            ),
            default => null,
        };

        return $rows === null ? null : array_map(fn ($r) => [
            'id' => (int) $r->id,
            'user' => $r->user,
            'state' => $r->state,
            'seconds' => (int) $r->seconds,
            'query' => $this->shown($connection, $r->query),
            'idle' => (bool) $r->idle,
        ], $rows);
    }

    /**
     * Statements grouped by shape, without their values.
     *
     * @return array<int,array{query:string,calls:int,avg_ms:float,max_ms:float,total_ms:float,rows:float}>|null
     */
    public function slow(string $connection, string $sort = 'total', int $limit = 50): ?array
    {
        $driver = $this->cm->driver($connection);
        $order = $sort === 'avg' ? 'avg_ms' : 'total_ms';
        $rows = match ($driver->name()) {
            'mysql' => $this->slowMySql($driver, $order, $limit),
            'pgsql' => $this->slowPgsql($driver, $order, $limit),
            'sqlsrv' => $driver->connection()->select(
                "SELECT TOP {$limit} t.text AS query, q.execution_count AS calls, q.total_elapsed_time / 1000.0 / q.execution_count AS avg_ms,
                        q.max_elapsed_time / 1000.0 AS max_ms, q.total_elapsed_time / 1000.0 AS total_ms, q.total_logical_reads * 1.0 / q.execution_count AS [rows]
                 FROM sys.dm_exec_query_stats q CROSS APPLY sys.dm_exec_sql_text(q.sql_handle) t
                 WHERE t.dbid = DB_ID() ORDER BY {$order} DESC"
            ),
            default => null,
        };

        return $rows === null ? null : array_map(fn ($r) => [
            'query' => (string) $this->shown($connection, $r->query),
            'calls' => (int) $r->calls,
            'avg_ms' => (float) $r->avg_ms,
            'max_ms' => (float) $r->max_ms,
            'total_ms' => (float) $r->total_ms,
            'rows' => (float) $r->rows,
        ], $rows);
    }

    protected function slowMySql(DriverInterface $driver, string $order, int $limit): array
    {
        if (! $driver->connection()->scalar('SELECT @@performance_schema')) {
            throw new RuntimeException('performance_schema is off on this server, so it keeps no query statistics.');
        }

        return $driver->connection()->select(
            "SELECT DIGEST_TEXT AS query, COUNT_STAR AS calls, AVG_TIMER_WAIT / 1e9 AS avg_ms, MAX_TIMER_WAIT / 1e9 AS max_ms,
                    SUM_TIMER_WAIT / 1e9 AS total_ms, SUM_ROWS_EXAMINED / COUNT_STAR AS `rows`
             FROM performance_schema.events_statements_summary_by_digest
             WHERE SCHEMA_NAME = ? AND DIGEST_TEXT IS NOT NULL ORDER BY {$order} DESC LIMIT {$limit}",
            [$driver->connection()->getDatabaseName()]
        );
    }

    protected function slowPgsql(DriverInterface $driver, string $order, int $limit): array
    {
        $conn = $driver->connection();
        $version = $conn->scalar("SELECT extversion FROM pg_extension WHERE extname = 'pg_stat_statements'");
        if (! $version) {
            throw new RuntimeException('The pg_stat_statements extension is not installed in this database, so it keeps no query statistics.');
        }
        // Renamed in version 1.8, which came with PostgreSQL 13.
        $time = version_compare($version, '1.8', '>=') ? 'exec_time' : 'time';

        return $conn->select(
            "SELECT query, calls, mean_{$time} AS avg_ms, max_{$time} AS max_ms, total_{$time} AS total_ms, rows::float / GREATEST(calls, 1) AS rows
             FROM pg_stat_statements WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
             ORDER BY {$order} DESC LIMIT {$limit}"
        );
    }

    /** Stop what a session is running, or close the session altogether. */
    public function stop(string $connection, int $id, bool $close): void
    {
        // Only sessions listed here: the server may hold other databases too.
        if (! in_array($id, array_column($this->running($connection) ?? [], 'id'), true)) {
            throw new RuntimeException("Session {$id} is no longer connected to this database.");
        }

        $conn = $this->cm->connection($connection);
        match ($this->cm->driver($connection)->name()) {
            'mysql' => $conn->unprepared($close ? "KILL {$id}" : "KILL QUERY {$id}"),
            'pgsql' => $conn->select($close ? 'SELECT pg_terminate_backend(?)' : 'SELECT pg_cancel_backend(?)', [$id]),
            'sqlsrv' => $conn->unprepared("KILL {$id}"),
        };
    }

    /**
     * Indexes nothing has read since the statistics started.
     *
     * @return array{since:?string,indexes:array<int,array{table:string,name:string}>}|null
     */
    public function unreadIndexes(string $connection): ?array
    {
        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();

        switch ($driver->name()) {
            case 'mysql':
                if (! $conn->scalar('SELECT @@performance_schema')) return null;
                $uptime = (int) (array_values((array) $conn->selectOne("SHOW GLOBAL STATUS LIKE 'Uptime'"))[1] ?? 0);

                return ['since' => now()->subSeconds($uptime)->toDateTimeString(), 'indexes' => $this->tableAndName($conn->select(
                    'SELECT OBJECT_NAME AS `table`, INDEX_NAME AS name FROM performance_schema.table_io_waits_summary_by_index_usage
                     WHERE OBJECT_SCHEMA = ? AND INDEX_NAME IS NOT NULL AND COUNT_STAR = 0',
                    [$conn->getDatabaseName()]
                ))];
            case 'pgsql':
                return [
                    'since' => $conn->scalar('SELECT stats_reset::timestamp(0)::text FROM pg_stat_database WHERE datname = current_database()'),
                    'indexes' => $this->tableAndName($conn->select(
                        'SELECT relname AS table, indexrelname AS name FROM pg_stat_user_indexes WHERE schemaname = ANY (current_schemas(false)) AND idx_scan = 0'
                    )),
                ];
            case 'sqlsrv':
                return [
                    'since' => $conn->scalar('SELECT CONVERT(varchar(19), sqlserver_start_time, 120) FROM sys.dm_os_sys_info'),
                    'indexes' => $this->tableAndName($conn->select(
                        'SELECT o.name AS [table], i.name AS name FROM sys.indexes i JOIN sys.tables o ON o.object_id = i.object_id
                         LEFT JOIN sys.dm_db_index_usage_stats u ON u.object_id = i.object_id AND u.index_id = i.index_id AND u.database_id = DB_ID()
                         WHERE i.name IS NOT NULL AND COALESCE(u.user_seeks + u.user_scans + u.user_lookups, 0) = 0'
                    )),
                ];
        }

        return null;
    }

    /**
     * Indexes that columns alone don't describe: full-text, spatial, on part of
     * a value, on an expression, or on some of the rows.
     *
     * @return array<int,array{table:string,name:string}>
     */
    public function specialIndexes(string $connection): array
    {
        $driver = $this->cm->driver($connection);
        $conn = $driver->connection();

        return $this->tableAndName(match ($driver->name()) {
            'mysql' => $conn->select(
                "SELECT DISTINCT TABLE_NAME AS `table`, INDEX_NAME AS name FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = ? AND (INDEX_TYPE <> 'BTREE' OR SUB_PART IS NOT NULL OR COLUMN_NAME IS NULL)",
                [$conn->getDatabaseName()]
            ),
            'pgsql' => $conn->select(
                "SELECT t.relname AS table, i.relname AS name FROM pg_index x
                 JOIN pg_class i ON i.oid = x.indexrelid JOIN pg_class t ON t.oid = x.indrelid JOIN pg_am a ON a.oid = i.relam
                 WHERE a.amname <> 'btree' OR x.indpred IS NOT NULL OR x.indexprs IS NOT NULL OR x.indnkeyatts < x.indnatts"
            ),
            'sqlsrv' => $conn->select(
                'SELECT DISTINCT o.name AS [table], i.name AS name FROM sys.indexes i JOIN sys.tables o ON o.object_id = i.object_id
                 JOIN sys.index_columns c ON c.object_id = i.object_id AND c.index_id = i.index_id
                 WHERE i.has_filter = 1 OR i.type NOT IN (1, 2) OR c.is_included_column = 1'
            ),
            'sqlite' => $conn->select("SELECT m.name AS \"table\", l.name AS name FROM sqlite_master m JOIN pragma_index_list(m.name) l WHERE m.type = 'table' AND l.partial = 1"),
        });
    }

    private function tableAndName(array $rows): array
    {
        return array_map(fn ($r) => ['table' => (string) $r->table, 'name' => (string) $r->name], $rows);
    }

    /**
     * A statement's text, unless it names a hidden table. Without its values
     * when it names a masked column, or is an INSERT, which needn't name any.
     */
    private function shown(string $connection, ?string $query): ?string
    {
        if ($query === null) return null;
        if ($this->schema->mentionsHidden($connection, $query)) return '(uses a hidden table)';
        if (! MaskedColumns::mayBeIn($query)) return $query;

        return ReadOnlyGuard::withoutValues($query, $this->cm->driver($connection)->name()) ?? '(uses a masked column)';
    }
}
