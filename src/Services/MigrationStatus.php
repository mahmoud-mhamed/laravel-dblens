<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Database\Migrations\Migrator;

/** Which of the app's migrations have run on a connection. Reads only. */
class MigrationStatus
{
    protected Migrator $migrator;

    public function __construct()
    {
        $this->migrator = app('migrator');
    }

    /**
     * Newest first. `path` is null for a migration that ran but whose file is gone.
     *
     * @return array{installed:bool,migrations:array<int,array{name:string,batch:?int,path:?string}>}
     */
    public function for(string $connection): array
    {
        $files = $this->migrator->getMigrationFiles(array_merge([database_path('migrations')], $this->migrator->paths()));

        [$installed, $batches] = $this->migrator->usingConnection($connection, function () {
            $repository = $this->migrator->getRepository();

            return $repository->repositoryExists() ? [true, $repository->getMigrationBatches()] : [false, []];
        });

        $out = [];
        foreach (array_unique(array_merge(array_keys($files), array_keys($batches))) as $name) {
            $path = $files[$name] ?? null;
            $out[] = [
                'name' => $name,
                'batch' => isset($batches[$name]) ? (int) $batches[$name] : null,
                'path' => $path === null ? null : ltrim(str_replace(base_path(), '', $path), '/\\'),
            ];
        }
        usort($out, fn ($a, $b) => strcmp($b['name'], $a['name']));

        return ['installed' => $installed, 'migrations' => $out];
    }
}
