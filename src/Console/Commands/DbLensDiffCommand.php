<?php

namespace MahmoudMhamed\DbLens\Console\Commands;

use Illuminate\Console\Command;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\MigrationReader;
use MahmoudMhamed\DbLens\Services\MigrationSandbox;
use MahmoudMhamed\DbLens\Services\MigrationStatus;
use MahmoudMhamed\DbLens\Services\SchemaSnapshot;
use MahmoudMhamed\DbLens\Support\Schema\MigrationWriter;
use MahmoudMhamed\DbLens\Support\Schema\SchemaDiff;

class DbLensDiffCommand extends Command
{
    protected $signature = 'dblens:diff
        {connection? : The connection to compare (defaults to dblens.connections.default)}
        {--with= : Another connection. The migration makes the first one match it}
        {--sandbox : Run the migrations on a temporary database instead of reading them. Exact, but the user must be allowed to create one}
        {--write : Write the differences as a migration}
        {--path= : Output directory (defaults to database/migrations)}
        {--fail : Exit with an error when there are differences, for CI}';

    protected $description = 'Compare a database with what the app\'s migrations build, or with another connection';

    public function handle(ConnectionManager $cm, SchemaSnapshot $snapshot, MigrationSandbox $sandbox, MigrationReader $reader, MigrationStatus $status): int
    {
        $connection = (string) ($this->argument('connection') ?: $cm->default());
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
            } elseif ($this->option('sandbox') || $cm->driver($connection)->name() !== 'mysql') {
                $this->line('Running the migrations on a temporary, empty database…');
                $diff = new SchemaDiff($sandbox->structure($connection), $current);
            } else {
                $read = $reader->read($connection);
                $this->line("Read {$read['count']} migration(s) without running them on any database.");
                $diff = new SchemaDiff($read['structure'], $current);
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (isset($read)) $this->showByMigration($diff, $read, $status->for($connection));
        else $this->showLines($diff->lines());
        if ($diff->isEmpty()) {
            $this->info('No differences.');

            return self::SUCCESS;
        }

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

    private function showLines(array $lines): void
    {
        $marks = ['added' => '<fg=green>+</>', 'removed' => '<fg=red>-</>', 'changed' => '<fg=yellow>~</>'];
        foreach ($lines as [$kind, $table, $what]) $this->line("  {$marks[$kind]} <options=bold>{$table}</>  {$what}");
    }

    /** Differences next to the migration they belong to, then what no migration explains. */
    private function showByMigration(SchemaDiff $diff, array $read, array $status): void
    {
        $ran = array_column($status['migrations'], 'batch', 'name');
        $groups = [];
        $extra = [];
        foreach ($diff->lines() as $line) {
            [$kind, $table, , $key] = $line;
            $origin = $kind === 'added' ? null : ($read['origins'][$key] ?? $read['origins'][$table] ?? null);
            if ($origin === null) $extra[] = $line;
            else $groups[$origin][] = $line;
        }
        ksort($groups);

        foreach ($groups as $migration => $lines) {
            $pending = array_key_exists($migration, $ran) && $ran[$migration] === null;
            $this->newLine();
            $this->line("<options=bold>{$migration}</>  " . ($pending ? '<fg=yellow>has not run yet</>' : '<fg=red>the database differs from it</>'));
            foreach ($lines as [$kind, $table, $what]) {
                $this->line($kind === 'removed' ? "  <fg=red>missing</>  {$table}  {$what}" : "  <fg=yellow>changed</>  {$table}  {$what}");
            }
        }
        if ($extra !== []) {
            $this->newLine();
            $this->line('<options=bold>Not from any migration</>');
            $this->showLines($extra);
        }
        if ($read['problems'] !== []) {
            $this->newLine();
            $this->warn(count($read['problems']) . ' migration(s) could not be followed completely, so differences in their tables may not be real:');
            foreach ($read['problems'] as $migration => $problems) {
                $this->line("  <options=bold>{$migration}</>");
                foreach (array_unique($problems) as $problem) $this->line("    {$problem}");
            }
            $this->line('  Add --sandbox for an exact answer, where a temporary database can be created.');
        }
        $this->newLine();
    }
}
