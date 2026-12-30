@extends('dblens::layout')

@section('content')
<div class="bg-white rounded shadow-sm border border-slate-200" x-data="dbLensTransfers(@js($transfers))">
    <div class="px-4 py-3 border-b">
        <h1 class="font-semibold">Background exports and imports</h1>
        <p class="text-xs text-slate-500 mt-1">Yours only. Files are removed after {{ (int) config('dblens.background.keep_hours', 24) }} hours.</p>
    </div>
    <p x-show="stuck()" x-cloak class="px-4 py-3 text-sm text-amber-800 bg-amber-50 border-b border-amber-200">
        One has been waiting for a while. Check that a queue worker is running: <code class="mono">php artisan queue:work</code>
    </p>
    <p x-show="items.length === 0" class="px-4 py-6 text-center text-sm text-slate-400">
        Nothing here yet. Start one with “Run in background” in the export dialog or on the import page.
    </p>
    <ul class="divide-y">
        <template x-for="t in items" :key="t.id">
            <li class="px-4 py-3 text-sm">
                <div class="flex items-center gap-3">
                    <span x-text="t.kind === 'export' ? '⬇ Export' : '⬆ Import'" class="font-semibold whitespace-nowrap"></span>
                    <span x-text="t.label" class="mono text-xs text-slate-600 flex-1 min-w-0 truncate"></span>
                    <span class="text-xs whitespace-nowrap" :class="{ 'text-emerald-700': t.status === 'done', 'text-red-700': t.status === 'failed', 'text-slate-500': active(t) }" x-text="status(t)"></span>
                    <a x-show="t.kind === 'export' && t.status === 'done'" :href="'{{ route('dblens.transfers.index', ['connection' => $connection]) }}/' + t.id + '/download'"
                       class="px-3 py-1 bg-sky-600 text-white rounded text-xs hover:bg-sky-700" x-text="'Download ' + size(t.size)"></a>
                    <form method="POST" :action="'{{ route('dblens.transfers.index', ['connection' => $connection]) }}/' + t.id" x-show="t.status !== 'running' || t.stalled">
                        @csrf @method('DELETE')
                        <button class="text-xs text-red-600 hover:underline">Remove</button>
                    </form>
                </div>
                <div x-show="active(t)" class="mt-2 h-2 bg-slate-100 rounded overflow-hidden" role="progressbar" :aria-valuenow="percent(t)" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-full bg-sky-600 transition-all" :style="`width: ${percent(t)}%`"></div>
                </div>
                <p x-show="t.stalled" class="mt-1 text-xs text-amber-800">No progress for over two minutes. It may be on a long step, or its process was stopped. Removing it here doesn't stop it.</p>
                <p x-show="t.message" x-text="t.message" class="mt-1 text-xs" :class="t.status === 'failed' ? 'text-red-700 mono' : 'text-slate-500'"></p>
            </li>
        </template>
    </ul>
</div>
<script>
function dbLensTransfers(items) {
    return {
        items,
        active: (t) => t.status === 'waiting' || t.status === 'running',
        // The total is an estimate, so only a finished one may say 100.
        percent: (t) => t.total > 0 ? Math.min(99, Math.floor(t.done / t.total * 100)) : 0,
        size: (b) => b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round((b || 0) / 1024)) + ' KB',
        status(t) { return { waiting: 'Waiting…', running: this.percent(t) + '%', done: 'Done', failed: 'Failed' }[t.status]; },
        stuck() { return this.items.some((t) => t.status === 'waiting' && Date.now() - Date.parse(t.started_at) > 30000); },
        init() { if (this.items.some((t) => this.active(t))) setTimeout(() => this.refresh(), 1500); },
        async refresh() {
            try {
                const r = await fetch(location.href, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (r.ok) this.items = await r.json();
            } catch (e) { /* Try again below. */ }
            this.init();
        },
    };
}
</script>
@endsection
