<?php

namespace MahmoudMhamed\DbLens\Http\Concerns;

use Illuminate\Http\Request;

/** Reads the export dialog: which tables' structure and data, and the format. */
trait ReadsExportTables
{
    /** @return array{0:array<int,string>,1:array<int,string>,2:string,3:?string} structure, data, format, error */
    protected function exportTables(Request $request): array
    {
        $decode = function ($v) {
            if (is_string($v) && $v !== '') $v = json_decode($v, true);

            return is_array($v) ? array_values(array_filter(array_map('strval', array_filter($v, 'is_scalar')))) : [];
        };
        $structure = $decode($request->input('tables_structure_json', $request->input('tables_structure', [])));
        $data = $decode($request->input('tables_data_json', $request->input('tables_data', [])));

        $format = strtolower((string) $request->input('format', 'sql'));
        if (! in_array($format, ['sql', 'csv', 'json'], true)) $format = 'sql';

        // CSV and JSON hold data only.
        $error = match (true) {
            $format === 'sql' && $structure === [] && $data === [] => 'No tables selected.',
            $format !== 'sql' && $data === [] => 'Select at least one Data table for ' . strtoupper($format) . ' export.',
            default => null,
        };

        return [$structure, $data, $format, $error];
    }
}
