@extends('dblens::layout')

@php
    $labels = [
        'update' => 'Edited', 'delete' => 'Deleted', 'bulk_update' => 'Bulk edit',
        'bulk_delete' => 'Bulk delete', 'bulk_soft_delete' => 'Soft-deleted',
    ];
    $text = fn ($v) => $v === null ? 'NULL' : \Illuminate\Support\Str::limit(is_scalar($v) ? (string) \MahmoudMhamed\DbLens\Support\Row::shown($v) : json_encode($v), 80);
@endphp

@section('content')
<div class="bg-white rounded shadow-sm border border-slate-200">
    <div class="px-4 py-3 border-b">
        <h1 class="font-semibold">Recent changes</h1>
        <p class="text-xs text-slate-500 mt-1">
            Edits and deletes made from this dashboard. The last {{ (int) config('dblens.undo.keep', 100) }} are kept.
            Undoing one puts back all of its rows, or none if any of them changed since.
        </p>
    </div>
    @if (! config('dblens.undo.enabled', true))
        <p class="px-4 py-3 text-sm text-amber-800 bg-amber-50 border-b border-amber-200">Undo is turned off, so new changes aren't recorded.</p>
    @endif
    <div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-slate-600 text-left text-xs">
            <tr><th class="px-4 py-2">When</th><th class="px-4 py-2">Who</th><th class="px-4 py-2">What</th><th class="px-4 py-2">Values</th><th class="px-4 py-2"></th></tr>
        </thead>
        <tbody>
            @forelse ($changes as $c)
                <tr class="border-t align-top {{ $c['undone_at'] ? 'text-slate-400' : '' }}">
                    <td class="px-4 py-2 text-xs whitespace-nowrap" title="{{ $c['at'] }}">{{ \Illuminate\Support\Carbon::parse($c['at'])->diffForHumans() }}</td>
                    <td class="px-4 py-2 text-xs">{{ $c['user'] ?? '—' }}</td>
                    <td class="px-4 py-2">
                        {{ $labels[$c['type']] ?? $c['type'] }}
                        <a href="{{ route('dblens.table.browse', ['connection' => $connection, 'table' => $c['table']]) }}" class="mono text-sky-600 hover:underline">{{ $c['table'] }}</a>
                        @if ($c['count'] > 0) <span class="text-xs text-slate-500">{{ number_format($c['count']) }} row(s){{ count($c['tables']) > 1 ? ' in ' . implode(', ', $c['tables']) : '' }}</span> @endif
                    </td>
                    <td class="px-4 py-2 text-xs mono">
                        @foreach ($c['sample'] as $r)
                            <div class="break-all">
                                <span class="text-slate-400">{{ $r['table'] !== $c['table'] ? $r['table'] . ' ' : '' }}{{ implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($r['pk']), $r['pk'])) }}</span>
                                @foreach (array_slice($r['before'], 0, 4, true) as $column => $old)
                                    <span class="ml-2">{{ $column }}: <span class="{{ $c['undone_at'] ? '' : 'text-red-700' }}">{{ $text($old) }}</span>@if ($r['after'] !== null) → <span class="{{ $c['undone_at'] ? '' : 'text-emerald-700' }}">{{ $text($r['after'][$column]) }}</span>@endif</span>
                                @endforeach
                                @if (count($r['before']) > 4) <span class="text-slate-400 ml-2">+{{ count($r['before']) - 4 }} more</span> @endif
                            </div>
                        @endforeach
                        @if ($c['side_effects'])
                            <div class="text-amber-700 font-sans mt-1">The database also changed rows in {{ implode(', ', $c['side_effects']) }}. Those can't be undone here.</div>
                        @endif
                    </td>
                    <td class="px-4 py-2 text-xs text-right whitespace-nowrap">
                        @if ($c['undone_at'])
                            Undone {{ \Illuminate\Support\Carbon::parse($c['undone_at'])->diffForHumans() }}
                        @elseif ($c['incomplete'])
                            <span class="text-slate-500 whitespace-normal">Can't be undone: {{ $c['incomplete'] }}</span>
                        @elseif ($access->edit())
                            <form method="POST" action="{{ route('dblens.changes.undo', ['connection' => $connection, 'id' => $c['id']]) }}"
                                  data-confirm-title="Undo this change"
                                  data-confirm="Puts back {{ $c['count'] }} row(s) as they were before."
                                  data-confirm-text="Undo" data-confirm-danger="false">
                                @csrf
                                <button class="px-3 py-1 bg-slate-700 text-white rounded hover:bg-slate-800">↩ Undo</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-4 py-6 text-center text-slate-400">No edits or deletes yet.</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>
</div>
@endsection
