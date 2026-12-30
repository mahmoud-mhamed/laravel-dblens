@extends('dblens::layout')

@php
    $canStop = $access->flag('allow_kill') && ! $access->readOnly();
    $auto = request()->boolean('auto');
    $idle = count(array_filter($running['rows'] ?? [], fn ($r) => $r['idle']));
    $ms = fn (float $v) => $v >= 1000 ? number_format($v / 1000, 2) . ' s' : number_format($v, $v < 10 ? 2 : 0) . ' ms';
@endphp

@section('content')
@if ($auto)
    <script>setInterval(() => { if (! document.querySelector('[data-confirm-open]')) location.reload(); }, 5000);</script>
@endif
<div class="space-y-4" x-data="{ idle: false }">
    <section class="bg-white rounded shadow-sm border border-slate-200">
        <div class="px-4 py-3 border-b flex items-center justify-between">
            <h1 class="font-semibold">Running queries</h1>
            <div class="flex items-center gap-4 text-xs">
                @if ($idle > 0)
                    <label class="flex items-center gap-1 cursor-pointer"><input type="checkbox" x-model="idle"> Show {{ $idle }} idle session(s)</label>
                @endif
                <a href="{{ request()->fullUrlWithQuery(['auto' => $auto ? null : 1]) }}" class="text-sky-600 hover:underline">{{ $auto ? 'Stop refreshing' : 'Refresh every 5 s' }}</a>
                <a href="{{ request()->fullUrl() }}" class="text-sky-600 hover:underline">Refresh</a>
            </div>
        </div>
        @if ($running['error'])
            <p class="px-4 py-3 text-sm text-red-700">{{ $running['error'] }}</p>
        @elseif ($running['rows'] === null)
            <p class="px-4 py-3 text-sm text-slate-500">This database has no server process to list queries from.</p>
        @elseif (count($running['rows']) === $idle)
            <p class="px-4 py-3 text-sm text-slate-400" x-show="! idle">Nothing is running in this database right now.</p>
        @endif
        @if (! empty($running['rows']))
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left text-xs">
                    <tr><th class="px-4 py-2">Session</th><th class="px-4 py-2">User</th><th class="px-4 py-2">Time</th><th class="px-4 py-2">State</th><th class="px-4 py-2">Query</th>@if ($canStop)<th class="px-4 py-2"></th>@endif</tr>
                </thead>
                <tbody>
                    @foreach ($running['rows'] as $r)
                        <tr class="border-t align-top" @if ($r['idle']) x-show="idle" x-cloak @endif>
                            <td class="px-4 py-2 mono">{{ $r['id'] }}</td>
                            <td class="px-4 py-2 mono text-xs">{{ $r['user'] }}</td>
                            <td class="px-4 py-2 mono whitespace-nowrap {{ ! $r['idle'] && $r['seconds'] >= 10 ? 'text-red-600 font-semibold' : '' }}">{{ number_format($r['seconds']) }} s</td>
                            <td class="px-4 py-2 text-xs text-slate-500">{{ $r['state'] }}</td>
                            <td class="px-4 py-2 mono text-xs break-all">{{ \Illuminate\Support\Str::limit((string) $r['query'], 1000) }}</td>
                            @if ($canStop)
                                <td class="px-4 py-2 text-xs whitespace-nowrap text-right">
                                    @foreach ($r['idle'] ? [1 => 'Close session'] : [0 => 'Stop query', 1 => 'Close session'] as $close => $label)
                                        <form method="POST" action="{{ route('dblens.server.stop', ['connection' => $connection, 'id' => $r['id']]) }}" class="inline"
                                              data-confirm-title="{{ $label }}"
                                              data-confirm="{{ $close ? 'Closes the connection and undoes its open transaction.' : 'Cancels the query this session is running. The session stays connected.' }}"
                                              data-confirm-text="{{ $label }}">
                                            @csrf
                                            <input type="hidden" name="confirm" value="1">
                                            <input type="hidden" name="close" value="{{ $close }}">
                                            <button class="{{ $close ? 'text-red-600' : 'text-amber-600' }} hover:underline ml-2">{{ $label }}</button>
                                        </form>
                                    @endforeach
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </section>

    <section class="bg-white rounded shadow-sm border border-slate-200">
        <div class="px-4 py-3 border-b flex items-center justify-between">
            <h2 class="font-semibold">Slowest queries</h2>
            <div class="text-xs flex gap-3">
                @foreach (['total' => 'By total time', 'avg' => 'By average time'] as $key => $label)
                    <a href="{{ request()->fullUrlWithQuery(['sort' => $key]) }}" class="{{ $sort === $key ? 'font-semibold text-slate-700' : 'text-sky-600 hover:underline' }}">{{ $label }}</a>
                @endforeach
            </div>
        </div>
        @if ($slow['error'])
            <p class="px-4 py-3 text-sm text-amber-800">{{ $slow['error'] }}</p>
        @elseif ($slow['rows'] === null)
            <p class="px-4 py-3 text-sm text-slate-500">This database keeps no query statistics.</p>
        @elseif ($slow['rows'] === [])
            <p class="px-4 py-3 text-sm text-slate-400">No statistics for this database yet.</p>
        @else
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left text-xs">
                    <tr><th class="px-4 py-2">Query</th><th class="px-4 py-2 text-right">Calls</th><th class="px-4 py-2 text-right">Average</th><th class="px-4 py-2 text-right">Slowest</th><th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2 text-right" title="Rows examined, returned or pages read per call, depending on the server">Rows / call</th></tr>
                </thead>
                <tbody>
                    @foreach ($slow['rows'] as $r)
                        <tr class="border-t align-top">
                            <td class="px-4 py-2 mono text-xs break-all">{{ \Illuminate\Support\Str::limit($r['query'], 1000) }}</td>
                            <td class="px-4 py-2 mono text-right">{{ number_format($r['calls']) }}</td>
                            <td class="px-4 py-2 mono text-right whitespace-nowrap">{{ $ms($r['avg_ms']) }}</td>
                            <td class="px-4 py-2 mono text-right whitespace-nowrap">{{ $ms($r['max_ms']) }}</td>
                            <td class="px-4 py-2 mono text-right whitespace-nowrap">{{ $ms($r['total_ms']) }}</td>
                            <td class="px-4 py-2 mono text-right">{{ number_format($r['rows']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </section>
</div>
@endsection
