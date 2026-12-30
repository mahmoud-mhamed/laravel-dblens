<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Http\Concerns\ReadsExportTables;
use MahmoudMhamed\DbLens\Http\Concerns\ReadsTableFilters;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\Exporter;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Support\Access;

class ExportController extends Controller
{
    use ReadsExportTables, ReadsTableFilters;

    protected function assertEnabled(string $connection): void
    {
        abort_unless(Access::on($connection)->flag('allow_export'), 403, 'Export is disabled.');
    }

    public function table(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema, Exporter $exporter)
    {
        $this->assertEnabled($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        $format = strtolower((string) $request->query('format', 'sql'));
        if (! in_array($format, ['sql', 'csv', 'json'], true)) {
            abort(422, 'Unsupported format.');
        }
        $filters = $this->tableFilters($request, $schema, $connection, $table);

        return $exporter->tableResponse($connection, $table, $format, $this->isFiltered($filters) ? $filters : []);
    }

    public function database(string $connection, ConnectionManager $cm, Exporter $exporter)
    {
        $this->assertEnabled($connection);
        $cm->assertAllowed($connection);
        return $exporter->databaseResponse($connection);
    }

    public function custom(string $connection, Request $request, ConnectionManager $cm, Exporter $exporter)
    {
        $this->assertEnabled($connection);
        $cm->assertAllowed($connection);

        [$structure, $data, $format, $error] = $this->exportTables($request);
        if ($error) return back()->with('dblens.error', $error);

        return $exporter->custom($connection, $structure, $data, $format);
    }
}
