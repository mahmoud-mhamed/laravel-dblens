@extends('dblens::layout')

@php
    $pending = array_filter($migrations, fn ($m) => $m['batch'] === null);
    $missing = array_filter($migrations, fn ($m) => $m['path'] === null);
@endphp

@section('content')
<div class="bg-white rounded shadow-sm border border-slate-200" x-data="{ q: '', only: '' }">
    <div class="px-4 py-3 border-b flex flex-wrap items-center justify-between gap-2">
        <h1 class="font-semibold">Migrations</h1>
        <div class="flex flex-wrap items-center gap-2 text-xs">
            <select x-model="only" class="px-2 py-1.5 border border-slate-300 rounded">
                <option value="">All ({{ count($migrations) }})</option>
                <option value="pending">Pending ({{ count($pending) }})</option>
                <option value="missing">File missing ({{ count($missing) }})</option>
            </select>
            <input type="search" x-model="q" placeholder="Search migrations…" class="px-2 py-1.5 border border-slate-300 rounded mono w-64">
        </div>
    </div>
    @unless ($installed)
        <p class="px-4 py-3 text-sm text-amber-800 bg-amber-50 border-b border-amber-200">This connection has no migrations table, so nothing has been migrated here.</p>
    @endunless
    <div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-slate-600 text-left text-xs">
            <tr><th class="px-4 py-2">Migration</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Batch</th><th class="px-4 py-2">File</th></tr>
        </thead>
        <tbody>
            @forelse ($migrations as $m)
                @php $state = $m['path'] === null ? 'missing' : ($m['batch'] === null ? 'pending' : 'ran'); @endphp
                <tr class="border-t" x-show="(only === '' || only === '{{ $state }}') && @js(strtolower($m['name'])).includes(q.toLowerCase())">
                    <td class="px-4 py-2 mono">{{ $m['name'] }}</td>
                    <td class="px-4 py-2 text-xs whitespace-nowrap">
                        @if ($state === 'pending') <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-700">Pending</span>
                        @elseif ($state === 'missing') <span class="px-2 py-0.5 rounded bg-red-100 text-red-700">Ran, file missing</span>
                        @else <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-700">Ran</span> @endif
                    </td>
                    <td class="px-4 py-2 mono text-slate-500">{{ $m['batch'] ?? '—' }}</td>
                    <td class="px-4 py-2 mono text-xs text-slate-500">{{ $m['path'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="px-4 py-6 text-center text-slate-400">No migrations found.</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>
</div>
@endsection
