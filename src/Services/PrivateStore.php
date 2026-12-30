<?php

namespace MahmoudMhamed\DbLens\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use MahmoudMhamed\DbLens\Support\CurrentUser;
use RuntimeException;

/**
 * Small encrypted files on the app's own disk, for data the database being
 * browsed shouldn't have to hold: undo information and saved queries.
 */
class PrivateStore
{
    public function __construct(protected ConnectionManager $cm) {}

    public function disk(): Filesystem
    {
        return Storage::disk(config('dblens.storage.disk'));
    }

    /**
     * A folder for one database. The database name is part of it because a
     * connection name can point at different ones, as with tenants.
     */
    public function folder(string $kind, string $connection): string
    {
        $root = trim((string) config('dblens.storage.path', 'dblens'), '/');
        $database = substr(sha1($this->cm->databaseName($connection)), 0, 12);

        return ltrim("{$root}/{$kind}/{$connection}-{$database}", '/');
    }

    /** The current user's own file in that folder. */
    public function userFile(string $kind, string $connection): string
    {
        return $this->folder($kind, $connection) . '/' . CurrentUser::key();
    }

    public function put(string $path, array $data): void
    {
        // Disks return false instead of throwing, unless they are set to `throw`.
        if (! $this->disk()->put($path, Crypt::encrypt($data))) {
            throw new RuntimeException('DbLens could not write to its storage disk.');
        }
    }

    /** Null when the file is missing, or was written with another APP_KEY. */
    public function get(string $path): ?array
    {
        try {
            $raw = $this->disk()->exists($path) ? $this->disk()->get($path) : null;

            return $raw ? Crypt::decrypt($raw) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
