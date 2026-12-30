<?php

use Illuminate\Support\Facades\Route;
use MahmoudMhamed\DbLens\Http\Controllers\AboutController;
use MahmoudMhamed\DbLens\Http\Controllers\AuthController;
use MahmoudMhamed\DbLens\Http\Controllers\ChangeController;
use MahmoudMhamed\DbLens\Http\Controllers\DashboardController;
use MahmoudMhamed\DbLens\Http\Controllers\DatabaseController;
use MahmoudMhamed\DbLens\Http\Controllers\DbObjectsController;
use MahmoudMhamed\DbLens\Http\Controllers\ErController;
use MahmoudMhamed\DbLens\Http\Controllers\ExportController;
use MahmoudMhamed\DbLens\Http\Controllers\ImportController;
use MahmoudMhamed\DbLens\Http\Controllers\RowController;
use MahmoudMhamed\DbLens\Http\Controllers\SchemaController;
use MahmoudMhamed\DbLens\Http\Controllers\ServerController;
use MahmoudMhamed\DbLens\Http\Controllers\SqlController;
use MahmoudMhamed\DbLens\Http\Controllers\TableController;
use MahmoudMhamed\DbLens\Http\Controllers\TransferController;
use MahmoudMhamed\DbLens\Http\Middleware\CheckOperation;

// Connection slug pattern — keep URLs safe against path traversal / odd chars.
Route::pattern('connection', '[A-Za-z0-9_\-]+');

// Auth
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'authenticate'])
    ->middleware('throttle:5,1')
    ->name('login.submit');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/about', [AboutController::class, 'show'])->name('about');

// Everything below works on one connection and needs the `view` operation there.
// Routes that do more name what else they need (see `dblens.abilities`).
$can = fn (string $operations) => CheckOperation::class . ':' . $operations;

Route::middleware($can('view'))->group(function () use ($can) {

// Global search across tables of the active connection
Route::get('/{connection}/search', [DatabaseController::class, 'search'])->name('search');

// Export / Import (database level)
Route::get('/{connection}/export', [ExportController::class, 'database'])->name('database.export')->middleware($can('export'));
Route::post('/{connection}/export-custom', [ExportController::class, 'custom'])->name('database.export.custom')->middleware($can('export'));
Route::get('/{connection}/import', [ImportController::class, 'form'])->name('database.import.form')->middleware($can('edit,schema'));
Route::post('/{connection}/import', [ImportController::class, 'importSql'])->name('database.import')->middleware($can('edit,schema'));

// Background exports and imports. Each user only reaches their own.
Route::get('/{connection}/transfers', [TransferController::class, 'index'])->name('transfers.index');
Route::post('/{connection}/transfers', [TransferController::class, 'export'])->name('transfers.export')->middleware($can('export'));
Route::get('/{connection}/transfers/{id}/download', [TransferController::class, 'download'])->name('transfers.download')->middleware($can('export'));
Route::delete('/{connection}/transfers/{id}', [TransferController::class, 'destroy'])->name('transfers.destroy');

// ER diagram
Route::get('/{connection}/er', [ErController::class, 'show'])->name('er.show');
Route::post('/{connection}/er/views', [ErController::class, 'saveView'])->name('er.view.save');
Route::delete('/{connection}/er/views/{id}', [ErController::class, 'deleteView'])->name('er.view.delete');

// Database objects (views/routines/triggers/events)
Route::get('/{connection}/objects', [DbObjectsController::class, 'index'])->name('objects.index');
Route::delete('/{connection}/objects/{kind}/{name}', [DbObjectsController::class, 'destroy'])
    ->where('kind', 'view|routine|trigger|event')
    ->name('objects.destroy')->middleware($can('schema'));

// Undo
Route::get('/{connection}/changes', [ChangeController::class, 'index'])->name('changes.index')->middleware($can('edit'));
Route::post('/{connection}/changes/{id}/undo', [ChangeController::class, 'undo'])->name('changes.undo')->middleware($can('edit'));

// Reports on the connection
Route::get('/{connection}/migrations', [ServerController::class, 'migrations'])->name('server.migrations');
Route::get('/{connection}/index-check', [ServerController::class, 'indexes'])->name('server.indexes');
Route::get('/{connection}/compare', [ServerController::class, 'compare'])->name('server.compare');
Route::get('/{connection}/activity', [ServerController::class, 'activity'])->name('server.activity')->middleware($can('sql'));
Route::post('/{connection}/activity/{id}/stop', [ServerController::class, 'stop'])
    ->where('id', '[0-9]+')
    ->name('server.stop')->middleware($can('sql'));

// Database / connection level
Route::get('/{connection}', [DatabaseController::class, 'show'])->name('database.show');

// SQL editor
Route::get('/{connection}/sql', [SqlController::class, 'show'])->name('sql.show')->middleware($can('sql'));
Route::post('/{connection}/sql', [SqlController::class, 'run'])->name('sql.run')->middleware($can('sql'));
Route::post('/{connection}/sql/export', [SqlController::class, 'export'])->name('sql.export')->middleware($can('sql,export'));
Route::get('/{connection}/sql/schema', [SqlController::class, 'schema'])->name('sql.schema')->middleware($can('sql'));
Route::post('/{connection}/sql/saved', [SqlController::class, 'save'])->name('sql.saved.store')->middleware($can('sql'));
Route::delete('/{connection}/sql/saved/{id}', [SqlController::class, 'forget'])->name('sql.saved.destroy')->middleware($can('sql'));
Route::delete('/{connection}/sql/history', [SqlController::class, 'clearHistory'])->name('sql.history.clear')->middleware($can('sql'));

// Table level
Route::get('/{connection}/t/{table}', [TableController::class, 'browse'])->name('table.browse');
Route::get('/{connection}/t/{table}/structure', [TableController::class, 'structure'])->name('table.structure');
Route::get('/{connection}/t/{table}/tree', [TableController::class, 'tree'])->name('table.tree');
Route::get('/{connection}/t/{table}/info', [TableController::class, 'info'])->name('table.info');
Route::get('/{connection}/t/{table}/export', [ExportController::class, 'table'])->name('table.export')->middleware($can('export'));
Route::get('/{connection}/t/{table}/import', [ImportController::class, 'form'])->name('table.import.form')->middleware($can('edit'));
Route::post('/{connection}/t/{table}/import-csv', [ImportController::class, 'importCsv'])->name('table.import.csv')->middleware($can('edit'));
Route::delete('/{connection}/t/{table}/fk/{fk}', [TableController::class, 'dropForeignKey'])->name('table.fk.drop')->middleware($can('schema'));

// Schema mutations
Route::get('/{connection}/create-table', [SchemaController::class, 'createTableForm'])->name('table.create.form')->middleware($can('schema'));
Route::post('/{connection}/create-table', [SchemaController::class, 'createTable'])->name('table.create')->middleware($can('schema'));

Route::post('/{connection}/t/{table}/columns', [SchemaController::class, 'addColumn'])->name('column.add')->middleware($can('schema'));
Route::put('/{connection}/t/{table}/columns/{column}', [SchemaController::class, 'modifyColumn'])->name('column.modify')->middleware($can('schema'));
Route::post('/{connection}/t/{table}/columns/{column}/rename', [SchemaController::class, 'renameColumn'])->name('column.rename')->middleware($can('schema'));
Route::delete('/{connection}/t/{table}/columns/{column}', [SchemaController::class, 'dropColumn'])->name('column.drop')->middleware($can('schema'));

Route::post('/{connection}/t/{table}/indexes', [SchemaController::class, 'addIndex'])->name('index.add')->middleware($can('schema'));
Route::delete('/{connection}/t/{table}/indexes/{index}', [SchemaController::class, 'dropIndex'])->name('index.drop')->middleware($can('schema'));

Route::post('/{connection}/t/{table}/foreign-keys', [SchemaController::class, 'addForeignKey'])->name('fk.add')->middleware($can('schema'));

Route::post('/{connection}/t/{table}/truncate', [SchemaController::class, 'truncate'])->name('table.truncate')->middleware($can('edit'));
Route::post('/{connection}/t/{table}/delete-all', [SchemaController::class, 'deleteAllRows'])->name('table.delete-all')->middleware($can('edit'));
Route::delete('/{connection}/t/{table}', [SchemaController::class, 'dropTable'])->name('table.drop')->middleware($can('schema'));
Route::post('/{connection}/t/{table}/rename', [SchemaController::class, 'renameTable'])->name('table.rename')->middleware($can('schema'));

// Row level
Route::get('/{connection}/t/{table}/create', [RowController::class, 'create'])->name('row.create')->middleware($can('edit'));
Route::post('/{connection}/t/{table}/create', [RowController::class, 'store'])->name('row.store')->middleware($can('edit'));
Route::post('/{connection}/t/{table}/bulk-delete', [RowController::class, 'bulkDestroy'])->name('row.bulk-destroy')->middleware($can('edit'));
Route::post('/{connection}/t/{table}/bulk-update', [RowController::class, 'bulkUpdate'])->name('row.bulk-update')->middleware($can('edit'));
Route::post('/{connection}/t/{table}/generate', [RowController::class, 'generate'])->name('row.generate')->middleware($can('edit'));
Route::patch('/{connection}/t/{table}/cell', [RowController::class, 'updateCell'])->name('row.cell.update')->middleware($can('edit'));
Route::get('/{connection}/t/{table}/fk-options', [RowController::class, 'fkOptions'])->name('row.fk.options');

// IMPORTANT: register /edit FIRST so the greedy {rowKey} on row.show
// doesn't swallow the trailing "/edit" segment.
Route::get('/{connection}/t/{table}/r/{rowKey}/edit', [RowController::class, 'edit'])
    ->where('rowKey', '[^/]+')
    ->name('row.edit')->middleware($can('edit'));
Route::get('/{connection}/t/{table}/r/{rowKey}/snippet', [RowController::class, 'snippet'])
    ->where('rowKey', '[^/]+')
    ->name('row.snippet');
Route::get('/{connection}/t/{table}/r/{rowKey}/values', [RowController::class, 'values'])
    ->where('rowKey', '[^/]+')
    ->name('row.values');
Route::post('/{connection}/t/{table}/r/{rowKey}/duplicate', [RowController::class, 'duplicate'])
    ->where('rowKey', '[^/]+')
    ->name('row.duplicate')->middleware($can('edit'));
Route::put('/{connection}/t/{table}/r/{rowKey}', [RowController::class, 'update'])
    ->where('rowKey', '[^/]+')
    ->name('row.update')->middleware($can('edit'));
Route::delete('/{connection}/t/{table}/r/{rowKey}', [RowController::class, 'destroy'])
    ->where('rowKey', '[^/]+')
    ->name('row.destroy')->middleware($can('edit'));
Route::get('/{connection}/t/{table}/r/{rowKey}', [RowController::class, 'show'])
    ->where('rowKey', '[^/]+')
    ->name('row.show');

});
