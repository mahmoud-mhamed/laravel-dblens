<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Http\Concerns\ReadsExportTables;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\PrivateStore;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Services\Transfers;
use MahmoudMhamed\DbLens\Support\Access;

/** The user's background exports and imports. */
class TransferController extends Controller
{
    use ReadsExportTables;

    public function __construct(protected ConnectionManager $cm, protected Transfers $transfers) {}

    public function index(string $connection, Request $request, SchemaInspector $schema)
    {
        $this->cm->assertAllowed($connection);
        $mine = $this->transfers->mine($connection);
        if ($request->expectsJson()) return response()->json($mine);

        return view('dblens::transfers.index', [
            'connection' => $connection,
            'connections' => $this->cm->available(),
            'database' => $this->cm->databaseName($connection),
            'tables' => $schema->tables($connection),
            'transfers' => $mine,
        ]);
    }

    public function export(string $connection, Request $request)
    {
        abort_unless(Access::on($connection)->flag('allow_export'), 403, 'Export is disabled.');
        $this->cm->assertAllowed($connection);
        [$structure, $data, $format, $error] = $this->exportTables($request);
        if ($error) return back()->with('dblens.error', $error);

        try {
            $this->transfers->startExport($connection, $structure, $data, $format);
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return redirect()->route('dblens.transfers.index', ['connection' => $connection])->with('dblens.success', 'Export started.');
    }

    public function download(string $connection, string $id, PrivateStore $store)
    {
        abort_unless(Access::on($connection)->flag('allow_export'), 403, 'Export is disabled.');
        $this->cm->assertAllowed($connection);
        try {
            [$path, $name] = $this->transfers->download($connection, $id);
        } catch (\RuntimeException $e) {
            abort(404, $e->getMessage());
        }

        return $store->disk()->download($path, $name, ['Cache-Control' => 'no-store']);
    }

    public function destroy(string $connection, string $id)
    {
        $this->cm->assertAllowed($connection);
        try {
            $this->transfers->remove($connection, $id);
        } catch (\RuntimeException $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return back()->with('dblens.success', 'Removed.');
    }
}
