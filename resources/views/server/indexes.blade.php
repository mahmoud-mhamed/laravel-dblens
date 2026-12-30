@extends('dblens::layout')

@section('content')
@php $structure = fn ($name) => route('dblens.table.structure', ['connection' => $connection, 'table' => $name]); @endphp
<div class="space-y-4">
    <section class="bg-white rounded shadow-sm border border-slate-200">
        <h1 class="px-4 py-3 border-b font-semibold">Tables without a primary key <span class="text-xs text-slate-400 font-normal">{{ count($report['without_primary']) }}</span></h1>
        <div class="px-4 py-3 text-sm">
            @forelse ($report['without_primary'] as $name) {{-- Not $table: the layout takes that for the page's table. --}}
                <a href="{{ $structure($name) }}" class="inline-block mono text-sky-600 hover:underline mr-4">{{ $name }}</a>
            @empty
                <span class="text-slate-400">Every table has one.</span>
            @endforelse
        </div>
    </section>

    <section class="bg-white rounded shadow-sm border border-slate-200">
        <h2 class="px-4 py-3 border-b font-semibold">Duplicate indexes <span class="text-xs text-slate-400 font-normal">{{ count($report['duplicates']) }}</span></h2>
        <p class="px-4 pt-3 text-xs text-slate-500">Another index starts with the same columns, so it can serve the same queries. Dropping the duplicate makes writes cheaper.</p>
        @if ($report['duplicates'] === [])
            <p class="px-4 py-3 text-sm text-slate-400">None found.</p>
        @else
            <div class="overflow-x-auto">
            <table class="w-full text-sm mt-2">
                <thead class="bg-slate-50 text-slate-600 text-left text-xs"><tr><th class="px-4 py-2">Table</th><th class="px-4 py-2">Index</th><th class="px-4 py-2">Already covered by</th></tr></thead>
                <tbody>
                    @foreach ($report['duplicates'] as $d)
                        <tr class="border-t">
                            <td class="px-4 py-2 mono"><a href="{{ $structure($d['table']) }}" class="text-sky-600 hover:underline">{{ $d['table'] }}</a></td>
                            <td class="px-4 py-2 mono">{{ $d['name'] }} <span class="text-slate-400">({{ implode(', ', $d['columns']) }})</span></td>
                            <td class="px-4 py-2 mono">{{ $d['covered_by'] }} <span class="text-slate-400">({{ implode(', ', $d['covering_columns']) }})</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </section>

    <section class="bg-white rounded shadow-sm border border-slate-200">
        <h2 class="px-4 py-3 border-b font-semibold">Unused indexes @if ($report['unused'] !== null) <span class="text-xs text-slate-400 font-normal">{{ count($report['unused']) }}</span> @endif</h2>
        @if ($report['unused'] === null)
            <p class="px-4 py-3 text-sm text-slate-500">{{ $report['unused_error'] ?? 'This server keeps no index usage statistics.' }}</p>
        @else
            <p class="px-4 pt-3 text-xs text-slate-500">
                Not read since {{ $report['since'] ?? 'the statistics were last reset' }}. Check that this covers a full cycle of your app, such as monthly reports, before dropping one.
            </p>
            @if ($report['unused'] === [])
                <p class="px-4 py-3 text-sm text-slate-400">None found.</p>
            @else
                <div class="overflow-x-auto">
                <table class="w-full text-sm mt-2">
                    <thead class="bg-slate-50 text-slate-600 text-left text-xs"><tr><th class="px-4 py-2">Table</th><th class="px-4 py-2">Index</th></tr></thead>
                    <tbody>
                        @foreach ($report['unused'] as $u)
                            <tr class="border-t">
                                <td class="px-4 py-2 mono"><a href="{{ $structure($u['table']) }}" class="text-sky-600 hover:underline">{{ $u['table'] }}</a></td>
                                <td class="px-4 py-2 mono">{{ $u['name'] }} <span class="text-slate-400">({{ implode(', ', $u['columns']) }})</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        @endif
    </section>
</div>
@endsection
