<?php

namespace MahmoudMhamed\DbLens\Support;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * What the current user may do on one connection: the global settings, the
 * connection's own settings (`connections.settings`) and the Gate abilities
 * (`abilities`) combined. A connection's settings can only be stricter than
 * the global ones, so `read_only => true` always wins.
 */
final class Access
{
    private function __construct(private readonly ?string $connection) {}

    public static function on(?string $connection): self
    {
        return new self($connection);
    }

    /** Does the user's Gate ability for this operation pass? No ability configured means yes. */
    public function allows(string $operation): bool
    {
        $ability = config("dblens.abilities.{$operation}");

        return ! $ability || Gate::check($ability, [$this->connection]);
    }

    /** An on/off setting, which must be on both globally and for the connection. */
    public function flag(string $key, bool $default = true): bool
    {
        return (bool) config("dblens.{$key}", $default) && (bool) $this->own($key, true);
    }

    public function readOnly(): bool
    {
        return (bool) config('dblens.read_only', false) || (bool) $this->own('read_only', false);
    }

    /** Change rows. */
    public function edit(): bool
    {
        return ! $this->readOnly() && $this->allows('edit');
    }

    /** Change tables, columns, indexes, keys and other objects. */
    public function schema(): bool
    {
        return ! $this->readOnly() && $this->allows('schema');
    }

    public function sql(): bool
    {
        return $this->flag('sql_editor.enabled') && $this->allows('sql');
    }

    /** SQL can change both rows and structure, so writing with it takes both rights. */
    public function sqlWrites(): bool
    {
        return $this->flag('sql_editor.allow_writes', false) && $this->edit() && $this->schema();
    }

    public function export(): bool
    {
        return $this->flag('allow_export') && $this->allows('export');
    }

    public function import(): bool
    {
        return $this->flag('allow_import') && $this->edit();
    }

    public function truncate(): bool
    {
        return $this->flag('allow_truncate', false) && $this->edit();
    }

    public function deleteAll(): bool
    {
        return $this->flag('allow_delete_all', false) && $this->edit();
    }

    public function dropTable(): bool
    {
        return $this->flag('allow_drop_table', false) && $this->schema();
    }

    public function generate(): bool
    {
        return $this->flag('allow_generate') && $this->edit();
    }

    /** Is this table kept out of the dashboard on this connection? */
    public function hides(string $table): bool
    {
        $patterns = array_merge((array) config('dblens.hidden_tables', []), (array) $this->own('hidden_tables', []));

        return $patterns !== [] && Str::is(array_map('strtolower', $patterns), strtolower($table));
    }

    public function hidesAny(): bool
    {
        return (array) config('dblens.hidden_tables', []) !== [] || (array) $this->own('hidden_tables', []) !== [];
    }

    private function own(string $key, mixed $default): mixed
    {
        return $this->connection === null
            ? $default
            : data_get(config('dblens.connections.settings', []), "{$this->connection}.{$key}", $default);
    }
}
