<?php

namespace MahmoudMhamed\DbLens\Console\Commands;

use Illuminate\Console\Command;
use MahmoudMhamed\DbLens\Console\Concerns\GeneratesFromTable;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Services\SchemaSnapshot;
use MahmoudMhamed\DbLens\Support\Schema\MigrationWriter;

class DbLensMakeMigrationCommand extends Command
{
    use GeneratesFromTable;

    protected $signature = 'dblens:make-migration
        {table : Table name to reverse-engineer}
        {--connection= : Connection name (defaults to config dblens.connections[0] or db default)}
        {--path= : Output directory (defaults to database/migrations)}';

    protected $description = 'Generate a Laravel migration file from an existing table';

    public function handle(ConnectionManager $cm, SchemaInspector $schema, SchemaSnapshot $snapshot): int
    {
        $connection = (string) ($this->option('connection') ?: ($cm->available()[0] ?? config('database.default')));
        $table = $this->argument('table');

        if (! $schema->tableExists($connection, $table, includeHidden: true)) {
            $this->error("Table [{$table}] not found on connection [{$connection}].");
            return self::FAILURE;
        }

        $structure = $snapshot->take($connection, includeHidden: true)[$table];
        $stub = MigrationWriter::for($cm->driver($connection))->forTable($table, $structure);
        $path = (string) ($this->option('path') ?: database_path('migrations'));
        if (! is_dir($path)) mkdir($path, 0755, true);

        $filename = date('Y_m_d_His')."_create_{$this->withoutPrefix($table, $connection)}_table.php";
        $full = rtrim($path, '/').'/'.$filename;
        file_put_contents($full, $stub);

        $this->info("✓ Created {$full}");
        return self::SUCCESS;
    }
}
