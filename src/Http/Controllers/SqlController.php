<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\Exporter;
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

    /** Download the result of a read as CSV or JSON. */
    public function export(string $connection, Request $request, ConnectionManager $cm, QueryRunner $runner, Exporter $exporter)
    {
        $this->assertEnabled($connection);
        abort_unless(Access::on($connection)->flag('allow_export'), 403, 'Export is disabled.');
        $cm->assertAllowed($connection);

        $sql = (string) $request->input('sql', '');
        $format = $request->input('format') === 'json' ? 'json' : 'csv';
        // Written to a file first, so an error is shown in the editor rather than in the download.
        $path = tempnam(sys_get_temp_dir(), 'dblens-sql-');
        $stream = fopen($path, 'w');

        try {
            $count = $runner->exportRaw($connection, $sql, fn ($rows) => $exporter->writeRows($stream, $rows, $format));
        } catch (\Throwable $e) {
            fclose($stream);
            @unlink($path);

            return redirect()->route('dblens.sql.show', ['connection' => $connection])
                ->with('dblens.sql', $sql)
                ->with('dblens.sql_error', $e->getMessage());
        }
        fclose($stream);

        // Say so in the name when the row limit may have cut the result short.
        $cut = $count >= (int) config('dblens.sql_editor.export_max_rows', 100000) ? "-first-{$count}" : '';

        return response()
            ->download($path, "{$connection}-query-" . date('Ymd-His') . "{$cut}.{$format}", ['Cache-Control' => 'no-store'])
            ->deleteFileAfterSend();
    }
}
