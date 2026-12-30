<?php

namespace MahmoudMhamed\DbLens\Support\Recording;

use Illuminate\Database\DatabaseManager;

/** Stands in for the app's database manager, so that every connection it hands out is a recording one. */
class RecordingDatabaseManager extends DatabaseManager
{
    private string $version = '8.4.0';

    private ?\Closure $askServer = null;

    /**
     * @param  string  $version  the real server's, which decides some of the SQL Laravel writes
     * @param  \Closure(string):array  $askServer  answers a question about its settings
     */
    public function useServer(string $version, \Closure $askServer): static
    {
        [$this->version, $this->askServer] = [$version, $askServer];

        return $this;
    }

    /** Make one name give another name's connection. */
    public function alias(string $name, string $of): void
    {
        $this->connections[$name] = $this->connection($of);
    }

    public function connection($name = null)
    {
        $name = (string) ($name instanceof \UnitEnum ? ($name->value ?? $name->name) : $name) ?: $this->getDefaultConnection();
        $name = explode('::', $name)[0];
        if (isset($this->connections[$name])) return $this->connections[$name];

        $config = (array) config("database.connections.{$name}", []);
        $connection = new RecordingConnection(['name' => $name] + $config, $this->version, $this->askServer);
        $connection->setEventDispatcher($this->app['events']);

        return $this->connections[$name] = $connection;
    }

    public function purge($name = null) {}

    public function disconnect($name = null) {}

    public function reconnect($name = null)
    {
        return $this->connection($name);
    }
}
