<?php

namespace MahmoudMhamed\DbLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MahmoudMhamed\DbLens\Services\ConnectionManager;
use MahmoudMhamed\DbLens\Services\ModelCastResolver;
use MahmoudMhamed\DbLens\Services\QueryRunner;
use MahmoudMhamed\DbLens\Services\RowEditor;
use MahmoudMhamed\DbLens\Services\SchemaInspector;
use MahmoudMhamed\DbLens\Support\Access;
use MahmoudMhamed\DbLens\Support\Concerns\AssertsWritable;
use MahmoudMhamed\DbLens\Support\MaskedColumns;
use MahmoudMhamed\DbLens\Support\Row;
use MahmoudMhamed\DbLens\Support\Sql\Literal;

class RowController extends Controller
{
    use AssertsWritable;

    protected bool $writableFailsWith403 = true;

    public function show(string $connection, string $table, string $rowKey, ConnectionManager $cm, SchemaInspector $schema, QueryRunner $runner)
    {
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        $pkCols = $schema->primaryKey($connection, $table);
        $pkValues = $this->decodeRowKey($rowKey, $pkCols);
        if (empty($pkValues)) abort(404);

        $row = $runner->findRow($connection, $table, $pkValues);
        abort_if($row === null, 404);

        $columns = $schema->columns($connection, $table);
        $foreignKeys = $schema->foreignKeyByColumn($connection, $table);
        $incoming = $schema->visibleForeignKeys($connection, $schema->incomingForeignKeys($connection, $table));

        $incomingCounts = [];
        $incomingPreviews = [];
        $previewLimit = (int) config('dblens.row.related_preview_limit', 5);
        $driver = $cm->driver($connection);
        foreach ($incoming as $fk) {
            $foreignVal = $row[$fk['foreign_column']] ?? null;
            $incomingCounts[$fk['name']] = 0;
            $incomingPreviews[$fk['name']] = ['columns' => [], 'rows' => [], 'pk' => []];
            if ($foreignVal === null) continue;
            try {
                $qt = $driver->quoteIdentifier($fk['table']);
                $qc = $driver->quoteIdentifier($fk['column']);
                $incomingCounts[$fk['name']] = (int) ($driver->connection()->selectOne("SELECT COUNT(*) as c FROM {$qt} WHERE {$qc} = ?", [$foreignVal])->c ?? 0);
                if ($incomingCounts[$fk['name']] > 0) {
                    $childCols = $schema->columns($connection, $fk['table']);
                    $childPk = $schema->primaryKey($connection, $fk['table']);
                    // Pick a small, useful subset of columns to preview.
                    $pickNames = [];
                    foreach (['id','name','title','label','code','email','created_at','status','type'] as $cand) {
                        foreach ($childCols as $c) if ($c['name'] === $cand) { $pickNames[$cand] = true; break; }
                    }
                    foreach ($childPk as $c) $pickNames[$c] = true;
                    $pickNames[$fk['column']] = true;
                    $pick = array_keys($pickNames);
                    $qcols = implode(',', array_map(fn ($c) => $driver->quoteIdentifier($c), $pick));
                    $previewRows = $driver->connection()->select(
                        "SELECT {$qcols} FROM {$qt} WHERE {$qc} = ?" . $driver->page($previewLimit),
                        [$foreignVal]
                    );
                    $incomingPreviews[$fk['name']] = [
                        'columns' => $pick,
                        'rows' => array_map(fn ($r) => MaskedColumns::row(Row::from($r)), $previewRows),
                        'pk' => $childPk,
                    ];
                }
            } catch (\Throwable $e) {
                $incomingCounts[$fk['name']] = null;
            }
        }

        return view('dblens::row.show', [
            'connection' => $connection,
            'connections' => $cm->available(),
            'database' => $cm->databaseName($connection),
            'tables' => $schema->tables($connection),
            'table' => $table,
            'columns' => $columns,
            'row' => $row,
            'primary_key' => $pkCols,
            'pk_values' => $pkValues,
            'row_key' => $this->encodeRowKey($pkValues),
            'foreign_keys' => $foreignKeys,
            'incoming_fks' => $incoming,
            'incoming_counts' => $incomingCounts,
            'incoming_previews' => $incomingPreviews,
            'preview_limit' => $previewLimit,
            'read_only' => ! Access::on($connection)->edit(),
        ]);
    }

    public function create(string $connection, string $table, ConnectionManager $cm, SchemaInspector $schema, ModelCastResolver $casts)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        return view('dblens::row.form', [
            'connection' => $connection,
            'connections' => $cm->available(),
            'database' => $cm->databaseName($connection),
            'tables' => $schema->tables($connection),
            'table' => $table,
            'columns' => $schema->columns($connection, $table),
            'foreign_keys' => $schema->foreignKeyByColumn($connection, $table),
            'primary_key' => $schema->primaryKey($connection, $table),
            'enum_casts' => $this->enumCastsForTable($casts, $table),
            'mode' => 'create',
            'row' => [],
            'row_key' => null,
        ]);
    }

    public function store(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        try {
            $pkValues = $editor->insert($connection, $table, (array) $request->input('row', []), emptyIsDefault: true);
        } catch (\Throwable $e) {
            return back()->withInput()->with('dblens.error', $e->getMessage());
        }

        if (! empty($pkValues)) {
            return redirect()
                ->route('dblens.row.show', ['connection' => $connection, 'table' => $table, 'rowKey' => $this->encodeRowKey($pkValues)])
                ->with('dblens.success', 'Row inserted.');
        }
        return redirect()
            ->route('dblens.table.browse', ['connection' => $connection, 'table' => $table])
            ->with('dblens.success', 'Row inserted.');
    }

    public function edit(string $connection, string $table, string $rowKey, ConnectionManager $cm, SchemaInspector $schema, QueryRunner $runner, ModelCastResolver $casts)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        $pkCols = $schema->primaryKey($connection, $table);
        $pkValues = $this->decodeRowKey($rowKey, $pkCols);
        if (empty($pkValues)) abort(404);

        $row = $runner->findRow($connection, $table, $pkValues);
        abort_if($row === null, 404);

        return view('dblens::row.form', [
            'connection' => $connection,
            'connections' => $cm->available(),
            'database' => $cm->databaseName($connection),
            'tables' => $schema->tables($connection),
            'table' => $table,
            'columns' => $schema->columns($connection, $table),
            'foreign_keys' => $schema->foreignKeyByColumn($connection, $table),
            'primary_key' => $pkCols,
            'enum_casts' => $this->enumCastsForTable($casts, $table),
            'mode' => 'edit',
            'row' => $row,
            'pk_values' => $pkValues,
            'row_key' => $this->encodeRowKey($pkValues),
        ]);
    }

    /**
     * @return array<string,array<int,array{value:mixed,name:string,label:string}>>
     *         column => cases
     */
    protected function enumCastsForTable(ModelCastResolver $resolver, string $table): array
    {
        $byColumn = $resolver->getEnumCasts()[$table] ?? [];
        $out = [];
        foreach ($byColumn as $col => $enumClass) {
            $out[$col] = $resolver->enumCases($enumClass);
        }
        return $out;
    }

    public function update(string $connection, string $table, string $rowKey, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        $pkCols = $schema->primaryKey($connection, $table);
        $pkValues = $this->decodeRowKey($rowKey, $pkCols);
        if (empty($pkValues)) abort(404);

        $input = (array) $request->input('row', []);
        // The form never shows a masked value, so an untouched field means "keep it".
        foreach ($input as $col => $value) {
            if (MaskedColumns::has((string) $col) && in_array($value, [null, '', MaskedColumns::TEXT], true)) unset($input[$col]);
        }

        try {
            $editor->update($connection, $table, $pkValues, $input);
        } catch (\Throwable $e) {
            return back()->withInput()->with('dblens.error', $e->getMessage());
        }

        // If the user edited PK column(s), redirect to the new row key so the
        // resulting "show" page doesn't 404 against the old key.
        $newPkValues = [];
        foreach ($pkCols as $col) {
            $newPkValues[$col] = array_key_exists($col, $input) && $input[$col] !== '' && $input[$col] !== null
                ? $input[$col]
                : $pkValues[$col];
        }
        $newRowKey = $this->encodeRowKey($newPkValues);

        return redirect()
            ->route('dblens.row.show', ['connection' => $connection, 'table' => $table, 'rowKey' => $newRowKey])
            ->with('dblens.success', 'Row updated.');
    }

    public function destroy(string $connection, string $table, string $rowKey, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);
        if (config('dblens.confirm_destructive', true) && ! $request->boolean('confirm')) {
            abort(422, 'Confirmation required.');
        }

        $pkCols = $schema->primaryKey($connection, $table);
        $pkValues = $this->decodeRowKey($rowKey, $pkCols);
        if (empty($pkValues)) abort(404);

        try {
            $editor->delete($connection, $table, $pkValues, $this->fkMode($request));
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return redirect()
            ->route('dblens.table.browse', array_merge($request->query(), ['connection' => $connection, 'table' => $table]))
            ->with('dblens.success', 'Row deleted.');
    }

    public function duplicate(string $connection, string $table, string $rowKey, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        $pkValues = $this->decodeRowKey($rowKey, $schema->primaryKey($connection, $table));
        if (empty($pkValues)) abort(404);

        try {
            $editor->duplicate($connection, $table, $pkValues);
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return redirect()
            ->route('dblens.table.browse', array_merge($request->query(), ['connection' => $connection, 'table' => $table]))
            ->with('dblens.success', 'Row duplicated.');
    }

    public function generate(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        abort_unless(Access::on($connection)->flag('allow_generate'), 403, 'Row generation is disabled.');
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);

        $count = (int) $request->input('count', 10);
        if ($count < 1 || $count > 1000) $count = 10;

        try {
            $n = $editor->generateFake($connection, $table, $count);
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return redirect()
            ->route('dblens.table.browse', array_merge($request->query(), ['connection' => $connection, 'table' => $table]))
            ->with('dblens.success', "Generated {$n} fake row(s).");
    }

    /**
     * A row's stored values for the browse page's editor and preview. They are
     * strings, since JavaScript rounds large integers and decimals.
     */
    public function values(string $connection, string $table, string $rowKey, ConnectionManager $cm, SchemaInspector $schema, QueryRunner $runner)
    {
        $cm->assertAllowed($connection);
        if (! $schema->tableExists($connection, $table)) return response()->json(['message' => 'Table not found.'], 404);
        $pkValues = $this->decodeRowKey($rowKey, $schema->primaryKey($connection, $table));
        $row = $pkValues === [] ? null : $runner->findRow($connection, $table, $pkValues);
        if ($row === null) return response()->json(['message' => 'Row not found. It may have been deleted.'], 404);

        $values = $binary = [];
        foreach ($row as $column => $value) {
            if (Row::isBinary($value)) {
                $binary[] = $column;
                $value = '(binary)';
            }
            $values[$column] = $value === null ? null : (string) Row::shown($value);
        }

        return response()->json(['values' => (object) $values, 'binary' => $binary]);
    }

    /** Return a single row as a pretty JSON object and an INSERT statement (for copy-to-clipboard). */
    public function snippet(string $connection, string $table, string $rowKey, ConnectionManager $cm, SchemaInspector $schema)
    {
        $cm->assertAllowed($connection);
        if (! $schema->tableExists($connection, $table)) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $pkValues = $this->decodeRowKey($rowKey, $schema->primaryKey($connection, $table));
        if (empty($pkValues)) {
            return response()->json(['message' => 'Invalid row key.'], 422);
        }

        $driver = $cm->driver($connection);
        [$where, $bindings] = \MahmoudMhamed\DbLens\Support\Sql\PkClause::build($driver, $pkValues);
        $row = $driver->connection()->selectOne(
            'SELECT * FROM ' . $driver->quoteIdentifier($table) . ' WHERE ' . $where . $driver->page(1),
            $bindings
        );
        if (! $row) {
            return response()->json(['message' => 'Row not found.'], 404);
        }

        $data = Row::from($row);
        $json = MaskedColumns::row($data);
        $columns = $schema->columns($connection, $table);
        $data = MaskedColumns::forInsert(array_diff_key($data, array_flip($schema->generatedColumns($connection, $table))), $columns);
        $types = array_column($columns, 'type', 'name');
        $cols = array_map(fn ($c) => $driver->quoteIdentifier($c), array_keys($data));
        $vals = [];
        foreach ($data as $column => $v) {
            // Keep clean integer/decimal strings unquoted.
            $vals[] = is_string($v) && preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $v) && ! preg_match('/char|text|json|bytea/i', $types[$column] ?? '') ? $v : Literal::of($driver, $v, $types[$column] ?? '');
        }

        $numbered = $schema->isNumbered($connection, $table);
        $insert = 'INSERT INTO ' . $driver->quoteIdentifier($table)
            . ' (' . implode(', ', $cols) . ')' . ($numbered ? $driver->overriding() : '') . ' VALUES (' . implode(', ', $vals) . ');';
        if ($numbered && $driver->name() === 'sqlsrv') {
            $switch = 'SET IDENTITY_INSERT ' . $driver->quoteIdentifier($table);
            $insert = "{$switch} ON;\n{$insert}\n{$switch} OFF;";
        }

        return response()->json([
            'json' => json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            'sql' => $insert,
        ]);
    }

    public function bulkDestroy(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);
        if (config('dblens.confirm_destructive', true) && ! $request->boolean('confirm')) {
            abort(422, 'Confirmation required.');
        }

        $pkCols = $schema->primaryKey($connection, $table);
        $keys = (array) $request->input('keys', []);
        $sets = [];
        foreach ($keys as $k) {
            $vals = $this->decodeRowKey((string) $k, $pkCols);
            if (! empty($vals)) $sets[] = $vals;
        }
        if (empty($sets)) {
            return back()->with('dblens.error', 'No rows selected.');
        }

        $colNames = array_map(fn ($c) => $c['name'], $schema->columns($connection, $table));
        $soft = $request->boolean('soft') && in_array('deleted_at', $colNames, true);

        try {
            $count = $soft
                ? $editor->bulkSoftDelete($connection, $table, $sets)
                : $editor->bulkDelete($connection, $table, $sets, $this->fkMode($request));
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return redirect()
            ->route('dblens.table.browse', array_merge($request->query(), ['connection' => $connection, 'table' => $table]))
            ->with('dblens.success', $soft ? "{$count} row(s) soft-deleted." : "{$count} row(s) deleted.");
    }

    public function bulkUpdate(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        $this->assertWritable($connection);
        $cm->assertAllowed($connection);
        abort_unless($schema->tableExists($connection, $table), 404);
        if (config('dblens.confirm_destructive', true) && ! $request->boolean('confirm')) {
            abort(422, 'Confirmation required.');
        }

        $column = (string) $request->input('column', '');
        $colNames = array_map(fn ($c) => $c['name'], $schema->columns($connection, $table));
        abort_unless($column !== '' && in_array($column, $colNames, true), 422, 'Unknown column.');

        // Never bulk-overwrite a primary-key column — it would collide / orphan rows.
        abort_if(in_array($column, $schema->primaryKey($connection, $table), true), 422, 'Cannot bulk-edit a primary-key column.');

        $value = $request->input('value');

        $pkCols = $schema->primaryKey($connection, $table);
        $keys = (array) $request->input('keys', []);
        $sets = [];
        foreach ($keys as $k) {
            $vals = $this->decodeRowKey((string) $k, $pkCols);
            if (! empty($vals)) $sets[] = $vals;
        }
        if (empty($sets)) {
            return back()->with('dblens.error', 'No rows selected.');
        }

        try {
            $count = $editor->bulkUpdate($connection, $table, $sets, $column, $value);
        } catch (\Throwable $e) {
            return back()->with('dblens.error', $e->getMessage());
        }

        return redirect()
            ->route('dblens.table.browse', array_merge($request->query(), ['connection' => $connection, 'table' => $table]))
            ->with('dblens.success', "Updated [{$column}] on {$count} row(s).");
    }

    public function updateCell(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema, RowEditor $editor)
    {
        if (Access::on($connection)->readOnly()) {
            return response()->json(['message' => 'DbLens is in read-only mode.'], 403);
        }
        $cm->assertAllowed($connection);
        if (! $schema->tableExists($connection, $table)) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $rowKey = (string) $request->input('row_key', '');
        $column = (string) $request->input('column', '');
        $value = $request->input('value');

        $pkCols = $schema->primaryKey($connection, $table);
        $pkValues = $this->decodeRowKey($rowKey, $pkCols);
        if (empty($pkValues)) {
            return response()->json(['message' => 'Invalid row key.'], 422);
        }

        $columns = $schema->columns($connection, $table);
        $colNames = array_map(fn ($c) => $c['name'], $columns);
        if (! in_array($column, $colNames, true)) {
            return response()->json(['message' => 'Unknown column.'], 422);
        }
        try {
            $editor->update($connection, $table, $pkValues, [$column => $value]);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'value' => $value]);
    }

    public function fkOptions(string $connection, string $table, Request $request, ConnectionManager $cm, SchemaInspector $schema)
    {
        $cm->assertAllowed($connection);
        if (! $schema->tableExists($connection, $table)) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $column = (string) $request->query('column', '');
        $search = trim((string) $request->query('q', ''));

        $fks = $schema->foreignKeyByColumn($connection, $table);
        if (! isset($fks[$column])) {
            return response()->json(['message' => 'Column is not a foreign key.'], 422);
        }
        $fk = $fks[$column];
        $foreignTable = $fk['foreign_table'];
        $foreignCol = $fk['foreign_column'];

        $foreignCols = $schema->columns($connection, $foreignTable);
        $foreignColNames = array_map(fn ($c) => $c['name'], $foreignCols);

        // Pick a "label" column heuristically (in priority order)
        $labelCandidates = [
            'name', 'title', 'full_name', 'display_name', 'fullname', 'displayname',
            'label', 'subject', 'username', 'email', 'slug', 'code', 'reference', 'identifier',
            'first_name', 'description',
        ];
        $labelCol = null;
        foreach ($labelCandidates as $cand) {
            if (in_array($cand, $foreignColNames, true) && ! MaskedColumns::has($cand)) { $labelCol = $cand; break; }
        }

        $driver = $cm->driver($connection);
        $qt = $driver->quoteIdentifier($foreignTable);
        $qFc = $driver->quoteIdentifier($foreignCol);

        $select = [$qFc];
        if ($labelCol !== null && $labelCol !== $foreignCol) {
            $select[] = $driver->quoteIdentifier($labelCol) . ' as label';
        }
        $sql = 'SELECT ' . implode(', ', $select) . " FROM {$qt}";
        $bindings = [];
        if ($search !== '') {
            $like = $driver->name() === 'pgsql' ? 'ILIKE' : 'LIKE';
            $sql .= ' WHERE ' . $driver->castToText($qFc) . " {$like} ?";
            $bindings[] = "%{$search}%";
            if ($labelCol !== null && $labelCol !== $foreignCol) {
                $sql .= ' OR ' . $driver->castToText($driver->quoteIdentifier($labelCol)) . " {$like} ?";
                $bindings[] = "%{$search}%";
            }
        }
        $limit = max(1, (int) config('dblens.browse.fk_options_limit', 100));
        $sql .= $driver->page($limit, ordered: str_contains($sql, ' ORDER BY '));

        try {
            $rows = $driver->connection()->select($sql, $bindings);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $options = array_map(function ($r) use ($foreignCol, $labelCol) {
            $arr = (array) $r;
            $val = $arr[$foreignCol] ?? null;
            $label = $labelCol && isset($arr['label']) ? (string) $arr['label'] : null;
            return [
                'value' => $val,
                'label' => $label !== null ? ($val . ' — ' . $label) : (string) $val,
            ];
        }, $rows);

        return response()->json([
            'options' => $options,
            'label_column' => $labelCol,
            'foreign_table' => $foreignTable,
            'foreign_column' => $foreignCol,
        ]);
    }

    /** Read & whitelist the foreign-key handling mode from the request. */
    protected function fkMode(Request $request): string
    {
        $mode = (string) $request->input('fk_mode', 'none');
        return in_array($mode, ['none', 'disable_checks', 'cascade'], true) ? $mode : 'none';
    }

    /**
     * Decode a URL row key into a `[pkColumn => value]` map.
     *
     * Composite keys arrive JSON-encoded. We require the decoded keys to
     * exactly match the table's primary-key columns — otherwise a request
     * like `/r/{"email":"…"}` could be used to mutate rows by a non-PK
     * column, bypassing the implicit PK lookup the rest of the controller
     * assumes.
     */
    protected function decodeRowKey(string $rowKey, array $pkCols): array
    {
        if (empty($pkCols)) return [];
        $decoded = rawurldecode($rowKey);
        $json = json_decode($decoded, true);
        if (is_array($json)) {
            $expected = $pkCols;
            $actual = array_keys($json);
            sort($expected);
            sort($actual);
            if ($expected !== $actual) return [];
            // Preserve the table's PK ordering for downstream SQL.
            $ordered = [];
            foreach ($pkCols as $col) {
                $ordered[$col] = $json[$col];
            }
            return $ordered;
        }
        if (count($pkCols) === 1) return [$pkCols[0] => $decoded];
        return [];
    }

    protected function encodeRowKey(array $pkValues): string
    {
        if (count($pkValues) === 1) {
            return rawurlencode((string) reset($pkValues));
        }
        return rawurlencode(json_encode($pkValues));
    }
}
