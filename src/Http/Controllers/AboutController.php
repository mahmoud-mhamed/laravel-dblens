<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Composer\InstalledVersions;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use MahmoudMhamed\DbLens\Services\ActivityLogger;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\SchemaInspector;

class AboutController extends Controller
{
    public function show(ConnectionManager $cm, SchemaInspector $schema)
    {
        $connection = $cm->default();
        $database = null;
        $tables = [];
        $driverName = null;
        $serverVersion = null;
        $totalSize = 0;
        try {
            $database = $cm->databaseName($connection);
            $tables = $schema->tables($connection);
            $conn = $cm->connection($connection);
            $driverName = $conn->getDriverName();
            $serverVersion = $this->serverVersion($conn);
            foreach ($tables as $t) {
                $totalSize += (int) ($t['size'] ?? 0);
            }
        } catch (\Throwable $e) {
            // Don't crash the about page just because the DB is unreachable.
        }

        return view('dblens::about', [
            'connection' => $connection,
            'connections' => $cm->available(),
            'database' => $database,
            'tables' => $tables,
            'driver_name' => $driverName,
            'server_version' => $serverVersion,
            'total_size_bytes' => $totalSize,
            'version' => $this->packageVersion(),
            'activity_log_stats' => $this->activityLogStats(),
        ]);
    }

    protected function activityLogStats(): array
    {
        $logger = app(ActivityLogger::class);
        if (! $logger->isEnabled()) {
            return ['enabled' => false];
        }
        $connection = config('dblens.activity_log.connection')
            ?: config('activitylog.database_connection')
            ?: config('database.default');
        $table = (string) config('activitylog.table_name', 'activity_log');

        try {
            $log = fn () => DB::connection($connection)->table($table);
            return [
                'enabled' => true,
                'total' => $log()->count(),
                'last_24h' => $log()->where('created_at', '>=', now()->subDay())->count(),
                'latest_at' => $log()->orderByDesc('id')->value('created_at'),
                'log_name' => (string) config('dblens.activity_log.log_name', 'dblens'),
            ];
        } catch (\Throwable $e) {
            return ['enabled' => true, 'error' => $e->getMessage()];
        }
    }

    protected function serverVersion($conn): ?string
    {
        try {
            return (string) $conn->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function packageVersion(): string
    {
        try {
            return ltrim((string) InstalledVersions::getPrettyVersion('mahmoud-mhamed/laravel-dblens'), 'v') ?: 'dev';
        } catch (\OutOfBoundsException) {
            return 'dev'; // The package's own checkout.
        }
    }
}
