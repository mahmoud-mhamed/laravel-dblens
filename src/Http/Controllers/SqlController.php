<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\QueryRunner;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Support\Access;

class SqlController extends Controller
{
    protected function assertEnabled(string $connection): void
    {
        abort_unless(Access::on($connection)->flag('sql_editor.enabled'), 403, 'The SQL editor is disabled.');
    }

    public function show(string $connection, ConnectionManager $cm, SchemaInspector $schema)
    {
        $this->assertEnabled($connection);
        $cm->assertAllowed($connection);
        return view('dblens::sql.editor', [
            'connection' => $connection,
            'connections' => $cm->available(),
            'database' => $cm->databaseName($connection),
            'tables' => $schema->tables($connection),
            'sql' => session('dblens.sql', ''),
            'result' => session('dblens.sql_result'),
            'error' => session('dblens.sql_error'),
        ]);
    }

    public function run(string $connection, Request $request, ConnectionManager $cm, QueryRunner $runner)
    {
        $this->assertEnabled($connection);
        $cm->assertAllowed($connection);
        $sql = (string) $request->input('sql', '');
        $action = $request->input('action', 'run');
        $error = null;
        $result = null;
        try {
            $result = $action === 'explain'
                ? $runner->explain($connection, $sql)
                : $runner->runRaw($connection, $sql);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        return redirect()
            ->route('dblens.sql.show', ['connection' => $connection])
            ->with('dblens.sql', $sql)
            ->with('dblens.sql_result', $result)
            ->with('dblens.sql_error', $error)
            ->with('dblens.sql_action', $action);
    }
}
