@extends('dblens::layout')

@section('content')
<div class="bg-white rounded shadow-sm border border-slate-200 mb-4">
    <form method="POST" action="{{ route('dblens.sql.run', ['connection' => $connection]) }}">
        @csrf
        <textarea name="sql" rows="8" autofocus
                  data-sql-editor="{{ $driver }}" data-schema-url="{{ route('dblens.sql.schema', ['connection' => $connection]) }}"
                  class="w-full p-3 mono text-sm focus:outline-none"
                  placeholder="SELECT * FROM users LIMIT 10;">{{ old('sql', $sql) }}</textarea>
        <div class="px-3 py-2 bg-slate-50 border-t flex flex-wrap items-center justify-between gap-2">
            <span class="text-xs text-slate-500">
                {{ $access->sqlWrites() ? '✏️ Writes ENABLED' : '🔒 Read-only' }}
                · max {{ config('dblens.sql_editor.max_rows', 1000) }} rows
            </span>
            <div class="flex flex-wrap gap-2" x-data>
                <input type="text" name="name" maxlength="120" placeholder="Name to save as…" aria-label="Name to save this query as"
                       @keydown.enter.prevent="$refs.save.click()"
                       class="px-2 py-1.5 border border-slate-300 rounded text-sm w-44">
                <button type="submit" x-ref="save" formaction="{{ route('dblens.sql.saved.store', ['connection' => $connection]) }}"
                        class="px-3 py-1.5 bg-slate-200 text-slate-700 rounded text-sm hover:bg-slate-300">Save</button>
                <span class="border-l border-slate-300"></span>
                <button type="submit" name="action" value="explain"
                        class="px-3 py-1.5 bg-slate-200 text-slate-700 rounded text-sm hover:bg-slate-300"
                        title="Show query plan without executing">EXPLAIN</button>
                <button type="submit" name="action" value="run" title="Ctrl / ⌘ + Enter"
                        class="px-4 py-1.5 bg-sky-600 text-white rounded text-sm hover:bg-sky-700">Run</button>
            </div>
        </div>
    </form>
</div>

<script defer src="{{ \MahmoudMhamed\DbLens\Http\Controllers\AssetController::url('sql-editor') }}"></script>

@if ($error)
    <div class="bg-red-50 border border-red-200 text-red-800 rounded p-3 mono text-sm">{{ $error }}</div>
@endif

@if ($result)
    <div class="bg-white rounded shadow-sm border border-slate-200">
        <div class="px-4 py-2 border-b bg-slate-50 text-xs text-slate-500 flex justify-between">
            <span>
                @if ($result['type'] === 'read')
                    {{ count($result['rows']) }} row(s){{ $result['truncated'] ? ' (truncated)' : '' }}
                @else
                    {{ $result['affected'] }} affected
                @endif
            </span>
            <span class="flex items-center gap-3">
                @if ($result['type'] === 'read' && $access->export() && session('dblens.sql_action') !== 'explain')
                    <form method="POST" action="{{ route('dblens.sql.export', ['connection' => $connection]) }}" class="inline-flex items-center gap-2">
                        @csrf
                        <input type="hidden" name="sql" value="{{ $sql }}">
                        <span>⬇ Export</span>
                        <button name="format" value="csv" class="text-sky-600 hover:underline">CSV</button>
                        <button name="format" value="json" class="text-sky-600 hover:underline">JSON</button>
                    </form>
                @endif
                <span>{{ $result['duration_ms'] }} ms</span>
            </span>
        </div>
        @if ($result['type'] === 'read' && ! empty($result['rows']))
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600 text-left">
                        <tr>
                            @foreach ($result['columns'] as $col)
                                <th class="px-3 py-2 mono">{{ $col }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($result['rows'] as $r)
                            <tr class="border-t">
                                @foreach ($result['columns'] as $col)
                                    <td class="px-3 py-1 mono truncate-cell">
                                        @php $v = $r[$col] ?? null; @endphp
                                        @if ($v === null)
                                            <span class="text-slate-400 italic">NULL</span>
                                        @else
                                            {{ (string) \MahmoudMhamed\DbLens\Support\Row::shown($v) }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif ($result['type'] === 'read')
            <div class="p-4 text-center text-slate-400 text-sm">No rows.</div>
        @endif
    </div>
@endif

@if ($library['saved'] !== [] || $library['history'] !== [])
    <div class="bg-white rounded shadow-sm border border-slate-200 mt-4" x-data="{ tab: '{{ $library['saved'] !== [] ? 'saved' : 'history' }}', q: '' }">
        <div class="px-4 py-2 border-b flex flex-wrap items-center gap-4 text-sm">
            @foreach (['saved' => 'Saved', 'history' => 'History'] as $key => $label)
                <button type="button" @click="tab = '{{ $key }}'" :class="tab === '{{ $key }}' ? 'font-semibold text-slate-800' : 'text-slate-500 hover:text-slate-700'">{{ $label }} <span class="text-xs text-slate-400">{{ count($library[$key]) }}</span></button>
            @endforeach
            <input type="search" x-model="q" placeholder="Search queries…" class="ml-auto px-2 py-1 border border-slate-300 rounded text-xs mono w-56">
            @if ($library['history'] !== [])
                <form method="POST" action="{{ route('dblens.sql.history.clear', ['connection' => $connection]) }}" x-show="tab === 'history'"
                      data-confirm-title="Clear history" data-confirm="Removes your query history for this database. Saved queries stay." data-confirm-text="Clear">
                    @csrf @method('DELETE')
                    <button class="text-xs text-red-600 hover:underline">Clear history</button>
                </form>
            @endif
        </div>
        <ul x-show="tab === 'saved'" class="divide-y text-sm">
            @forelse ($library['saved'] as $s)
                <li class="px-4 py-2 flex items-start gap-3" x-show="@js(mb_strtolower($s['name'] . ' ' . $s['sql'])).includes(q.toLowerCase())">
                    <button type="button" data-load-sql="{{ $s['sql'] }}" class="flex-1 min-w-0 text-left hover:text-sky-700" title="Open in the editor">
                        <span class="font-semibold">{{ $s['name'] }}</span>
                        <span class="block mono text-xs text-slate-500 truncate">{{ \Illuminate\Support\Str::limit($s['sql'], 300) }}</span>
                    </button>
                    <form method="POST" action="{{ route('dblens.sql.saved.destroy', ['connection' => $connection, 'id' => $s['id']]) }}"
                          data-confirm-title="Remove saved query" data-confirm="Removes [{{ $s['name'] }}] from your saved queries." data-confirm-text="Remove">
                        @csrf @method('DELETE')
                        <button class="text-xs text-red-600 hover:underline">Remove</button>
                    </form>
                </li>
            @empty
                <li class="px-4 py-3 text-slate-400">No saved queries yet.</li>
            @endforelse
        </ul>
        <ul x-show="tab === 'history'" x-cloak class="divide-y text-sm">
            @forelse ($library['history'] as $h)
                <li class="px-4 py-2" x-show="@js(mb_strtolower($h['sql'])).includes(q.toLowerCase())">
                    <button type="button" data-load-sql="{{ $h['sql'] }}" class="w-full text-left hover:text-sky-700" title="Open in the editor">
                        <span class="block mono text-xs truncate">{{ \Illuminate\Support\Str::limit($h['sql'], 300) }}</span>
                        <span class="text-xs {{ $h['error'] ? 'text-red-600' : 'text-slate-400' }}">
                            {{ \Illuminate\Support\Carbon::parse($h['at'])->diffForHumans() }} · {{ $h['error'] ?? number_format($h['rows'] ?? 0) . ' row(s) in ' . $h['ms'] . ' ms' }}
                        </span>
                    </button>
                </li>
            @empty
                <li class="px-4 py-3 text-slate-400">No queries run yet.</li>
            @endforelse
        </ul>
    </div>
@endif
@endsection
