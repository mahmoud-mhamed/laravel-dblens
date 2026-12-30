<?php

namespace MahmoudMhamed\DbLens\Console\Commands;

use Illuminate\Console\Command;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\MigrationSandbox;
use MahmoudMhamed\DbLens\Services\SchemaSnapshot;
use MahmoudMhamed\DbLens\Support\Schema\MigrationWriter;
use MahmoudMhamed\DbLens\Support\Schema\SchemaDiff;

class DbLensDiffCommand extends Command
{
    protected $signature = 'dblens:diff
        {connection? : The connection to compare (defaults to the app\'s default)}
        {--with= : Another connection. The migration makes the first one match it}
        {--write : Write the differences as a migration}
        {--path= : Output directory (defaults to database/migrations)}
        {--fail : Exit with an error when there are differences, for CI}';

    protected $description = 'Compare a database with what the app\'s migrations build, or with another connection';

    public function handle(ConnectionManager $cm, SchemaSnapshot $snapshot, MigrationSandbox $sandbox): int
    {
        $connection = (string) ($this->argument('connection') ?: config('database.default'));
        $other = $this->option('with');

        try {
            $current = $snapshot->take($connection, includeHidden: true);
            if ($other) {
                if ($cm->driver($connection)->name() !== $cm->driver($other)->name()) {
                    $this->error('Both connections must use the same kind of database.');

                    return self::FAILURE;
                }
                $diff = new SchemaDiff($current, $snapshot->take($other, includeHidden: true));
                $this->info("What [{$connection}] needs to match [{$other}]:");
            } else {
                $this->line('Running the migrations on a temporary, empty database…');
                $diff = new SchemaDiff($sandbox->structure($connection), $current);
                $this->info("What [{$connection}] has beyond the migrations:");
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($diff->isEmpty()) {
            $this->info('No differences.');

            return self::SUCCESS;
        }
        $marks = ['added' => '<fg=green>+</>', 'removed' => '<fg=red>-</>', 'changed' => '<fg=yellow>~</>'];
        foreach ($diff->lines() as [$kind, $table, $what]) $this->line("  {$marks[$kind]} <options=bold>{$table}</>  {$what}");

        if ($this->option('write')) {
            $dir = rtrim((string) ($this->option('path') ?: database_path('migrations')), '/');
            if (! is_dir($dir)) mkdir($dir, 0755, true);
            $path = "{$dir}/" . date('Y_m_d_His') . '_match_' . ($other ?: "{$connection}_database") . '.php';
            file_put_contents($path, (new MigrationWriter($cm->driver($connection)->name() === 'mysql'))->forDiff($diff));
            $this->info("✓ {$path}");
            if (! $other) $this->line("  [{$connection}] already looks like this. Running it there would fail: add it to the migrations table instead.");
        }

        return $this->option('fail') ? self::FAILURE : self::SUCCESS;
    }
}
