<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Services\ChangeJournal;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Support\Access;

/** Lists recent edits and deletes, and undoes them. */
class ChangeController extends Controller
{
    public function index(string $connection, ConnectionManager $cm, SchemaInspector $schema, ChangeJournal $journal)
    {
        $cm->assertAllowed($connection);

        return view('dblens::changes.index', [
            'connection' => $connection,
            'connections' => $cm->available(),
            'database' => $cm->databaseName($connection),
            'tables' => $schema->tables($connection),
            'changes' => $journal->recent($connection),
        ]);
    }

    public function undo(string $connection, string $id, ConnectionManager $cm, ChangeJournal $journal)
    {
        $cm->assertAllowed($connection);
        abort_if(Access::on($connection)->readOnly(), 403, 'DbLens is in read-only mode.');
        try {
            $count = $journal->undo($connection, $id);
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return back()->with('dblens.success', "Undone: {$count} row(s) put back.");
    }
}
