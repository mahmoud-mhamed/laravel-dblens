<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Services\ActivityLogger;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\IndexAdvisor;
use MahmoudMhamed\DbLens\Services\MigrationStatus;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Services\SchemaSnapshot;
use MahmoudMhamed\DbLens\Services\ServerMonitor;
use MahmoudMhamed\DbLens\Support\Access;
use MahmoudMhamed\DbLens\Support\Schema\MigrationWriter;
use MahmoudMhamed\DbLens\Support\Schema\SchemaDiff;

/** Read-only reports about a connection, plus stopping a running query. */
class ServerController extends Controller
{
    public function __construct(protected ConnectionManager $cm, protected SchemaInspector $schema) {}

    public function migrations(string $connection, MigrationStatus $status)
    {
        return $this->page($connection, 'dblens::server.migrations', $status->for($connection));
    }

    public function indexes(string $connection, IndexAdvisor $advisor)
    {
        return $this->page($connection, 'dblens::server.indexes', ['report' => $advisor->report($connection)]);
    }

    /** What this connection needs to match another one, as a list and as a migration. */
    public function compare(string $connection, Request $request, SchemaSnapshot $snapshot)
    {
        $this->cm->assertAllowed($connection);
        $driver = $this->cm->driver($connection)->name();
        $others = array_values(array_filter(
            $this->cm->available(),
            fn ($c) => $c !== $connection && Access::on($c)->allows('view') && $this->sameKind($driver, (string) config("database.connections.{$c}.driver"))
        ));
        $with = $request->query('with');
        $data = ['others' => $others, 'with' => null, 'lines' => [], 'migration' => null, 'error' => null];

        if (in_array($with, $others, true)) {
            $data['with'] = $with;
            try {
                $diff = new SchemaDiff($snapshot->take($connection), $snapshot->take($with));
                $data['lines'] = $diff->lines();
                if (! $diff->isEmpty()) $data['migration'] = MigrationWriter::for($this->cm->driver($connection))->forDiff($diff);
            } catch (\Throwable $e) {
                $data['error'] = $e->getMessage();
            }
        }

        return $this->page($connection, 'dblens::server.compare', $data);
    }

    private function sameKind(string $driver, string $other): bool
    {
        return ($other === 'mariadb' ? 'mysql' : $other) === $driver;
    }

    public function activity(string $connection, Request $request, ServerMonitor $monitor)
    {
        $sort = $request->query('sort') === 'avg' ? 'avg' : 'total';
        // The two lists need different privileges, so one may fail alone.
        $read = function (callable $list) {
            try {
                return ['rows' => $list(), 'error' => null];
            } catch (\Throwable $e) {
                return ['rows' => [], 'error' => $e->getMessage()];
            }
        };

        return $this->page($connection, 'dblens::server.activity', [
            'running' => $read(fn () => $monitor->running($connection)),
            'slow' => $read(fn () => $monitor->slow($connection, $sort)),
            'sort' => $sort,
        ]);
    }

    public function stop(string $connection, int $id, Request $request, ServerMonitor $monitor, ActivityLogger $logger)
    {
        $this->cm->assertAllowed($connection);
        $access = Access::on($connection);
        abort_if($access->readOnly(), 403, 'DbLens is in read-only mode.');
        abort_unless($access->flag('allow_kill'), 403, 'Stopping queries is disabled.');
        abort_if(config('dblens.confirm_destructive', true) && ! $request->boolean('confirm'), 422, 'Confirmation required.');

        $close = $request->boolean('close');
        try {
            $monitor->stop($connection, $id, $close);
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }
        $logger->log('query_stopped', ($close ? 'Closed session' : 'Stopped the query of session') . " {$id}", ['connection' => $connection, 'session' => $id]);

        return back()->with('dblens.success', $close ? "Session {$id} closed." : "The query of session {$id} was stopped.");
    }

    protected function page(string $connection, string $view, array $data)
    {
        $this->cm->assertAllowed($connection);

        return view($view, $data + [
            'connection' => $connection,
            'connections' => $this->cm->available(),
            'database' => $this->cm->databaseName($connection),
            'tables' => $this->schema->tables($connection),
        ]);
    }
}
