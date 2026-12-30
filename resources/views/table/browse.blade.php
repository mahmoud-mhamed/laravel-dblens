@extends('dblens::layout')

@php
    $masked = array_map('strtolower', (array) config('dblens.masked_columns', []));
    $truncate = (int) config('dblens.browse.truncate_cell', 120);
    $readOnly = ! $access->edit();
    $hasPk = ! empty($primary_key);
    $columnNames = array_map(fn ($c) => $c['name'], $columns);
    $storageKey = 'dblens:' . $connection . ':' . $table . ':cols';

    // Current browse query (filters, per_page, page, sort) — appended to
    // mutation form actions so the controller can redirect back to the same
    // filtered/paginated view after the action completes.
    $browseQuery = request()->getQueryString();
    $qs = $browseQuery ? '?' . $browseQuery : '';

    $rowKey = function (array $row) use ($primary_key) {
        if (empty($primary_key)) return null;
        $vals = [];
        foreach ($primary_key as $c) { $vals[$c] = $row[$c] ?? null; }
        if (count($primary_key) === 1) {
            return rawurlencode((string) $vals[$primary_key[0]]);
        }
        return rawurlencode(json_encode($vals));
    };

    $ops = ['=', '!=', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'IS NULL', 'IS NOT NULL'];
    $cleanFilters = [];
    foreach ($filters as $f) {
        if (is_array($f) && ! empty($f['column'])) {
            $cleanFilters[] = [
                'column' => $f['column'],
                'op' => $f['op'] ?? '=',
                'value' => $f['value'] ?? '',
                'enabled' => ! array_key_exists('enabled', $f) || ! in_array($f['enabled'], ['0', 0, false, 'false'], true),
            ];
        }
    }
    $hasFilters = ! empty($cleanFilters);
@endphp

@push('topbar-actions')
    @php
        $hasSelfFk = false;
        foreach (($foreign_keys ?? []) as $fk) {
            if (($fk['foreign_table'] ?? null) === $table) { $hasSelfFk = true; break; }
        }
    @endphp
    @if ($hasSelfFk)
        <a href="{{ route('dblens.table.tree', ['connection' => $connection, 'table' => $table]) }}"
           class="px-2 py-1 rounded text-emerald-700 hover:bg-emerald-50 text-xs font-semibold" title="Hierarchical tree view">🌳 Tree</a>
    @endif
    @unless ($readOnly)
        <a href="{{ route('dblens.row.create', ['connection' => $connection, 'table' => $table]) }}"
           class="px-2 py-1 rounded text-emerald-700 hover:bg-emerald-50 text-xs font-semibold">+ Insert</a>
        @if ($access->generate())
            <form method="POST" action="{{ route('dblens.row.generate', ['connection' => $connection, 'table' => $table]) }}{{ $qs }}"
                  class="inline"
                  data-confirm-title="Generate fake rows"
                  data-confirm="Insert Faker-generated rows into [{{ $table }}]. Foreign keys reuse existing referenced values."
                  data-confirm-text="Generate" data-confirm-danger="false"
                  data-confirm-input-name="count"
                  data-confirm-input-type="number"
                  data-confirm-input-default="10"
                  data-confirm-input-min="1"
                  data-confirm-input-max="1000"
                  data-confirm-input-label="How many rows to insert? (1-1000)">
                @csrf
                <button type="submit" class="px-2 py-1 rounded text-violet-700 hover:bg-violet-50 text-xs font-semibold" title="Generate fake rows with Faker">🎲 Generate</button>
            </form>
        @endif
        @if ($access->truncate())
            @php
                $truncateChoices = [
                    ['value' => 'none',           'label' => 'Plain truncate',     'desc' => 'Fails if another table references this one.'],
                    ['value' => 'disable_checks', 'label' => 'Disable FK checks',  'desc' => 'Force truncate; child rows are kept (orphaned).'],
                    ['value' => 'cascade',        'label' => 'Delete related rows','desc' => 'Delete child rows first, then empty this table.'],
                ];
            @endphp
            <form method="POST" action="{{ route('dblens.table.truncate', ['connection' => $connection, 'table' => $table]) }}{{ $qs }}"
                  class="inline"
                  data-confirm-title="Truncate table"
                  data-confirm="Remove ALL rows from [{{ $table }}]. The table structure is kept. Choose how foreign-key references are handled below."
                  data-confirm-text="Truncate"
                  data-confirm-type="{{ $table }}"
                  data-confirm-choice-name="fk_mode"
                  data-confirm-choice-default="none"
                  data-confirm-choices="{{ json_encode($truncateChoices) }}">
                @csrf
                <input type="hidden" name="confirm" value="1">
                <button type="submit" class="px-2 py-1 rounded text-amber-700 hover:bg-amber-50 text-xs font-semibold" title="Remove ALL rows (keeps the table structure)">⌫ Truncate</button>
            </form>
        @endif
        @if ($access->deleteAll())
            @php
                $deleteAllChoices = [
                    ['value' => 'none',           'label' => 'Plain delete',       'desc' => 'Fails if other tables still reference these rows.'],
                    ['value' => 'disable_checks', 'label' => 'Disable FK checks',  'desc' => 'Force the delete; referencing rows are left orphaned.'],
                    ['value' => 'cascade',        'label' => 'Delete related rows','desc' => 'Also delete all rows in tables that reference this one.'],
                ];
            @endphp
            <form method="POST" action="{{ route('dblens.table.delete-all', ['connection' => $connection, 'table' => $table]) }}{{ $qs }}"
                  class="inline"
                  data-confirm-title="Delete all rows"
                  data-confirm="DELETE every row from [{{ $table }}]. The table structure is kept. Choose how foreign-key references are handled below."
                  data-confirm-text="Delete all"
                  data-confirm-type="{{ $table }}"
                  data-confirm-choice-name="fk_mode"
                  data-confirm-choice-default="none"
                  data-confirm-choices="{{ json_encode($deleteAllChoices) }}">
                @csrf
                <input type="hidden" name="confirm" value="1">
                <button type="submit" class="px-2 py-1 rounded text-orange-700 hover:bg-orange-50 text-xs font-semibold" title="DELETE every row (FK-aware)">🗑 Delete all rows</button>
            </form>
        @endif
    @endunless
@endpush

@section('content')
{{-- Remember this table's view (per_page, filters, sort) across visits.
     Runs before render: persist the current query, or restore the last one
     when the table is opened fresh (no query string). --}}
<script>
(function () {
    try {
        var key = 'dblens:view:' + @json($connection) + ':' + @json($table);
        var search = window.location.search;
        if (search.length > 1) {
            var p = new URLSearchParams(search);
            p.delete('page'); // always reopen on page 1 — saved page may be stale
            var s = p.toString();
            if (s) localStorage.setItem(key, s); else localStorage.removeItem(key);
        } else {
            var saved = localStorage.getItem(key);
            if (saved) window.location.replace(window.location.pathname + '?' + saved);
        }
    } catch (e) {}
})();
</script>
<div x-data="dbLensBrowse({
        columns: {{ json_encode($columnNames) }},
        offset: {{ $hasPk && ! $readOnly ? 2 : 1 }},
        storageKey: @js($storageKey),
        filters: {{ json_encode($cleanFilters) }},
        showFilters: {{ $hasFilters ? 'true' : 'false' }},
        ops: {{ json_encode($ops) }}
     })" x-init="init()"
     @submit="if (! $event.target.dataset.confirm || $event.target.dataset.confirmed === '1') navigating = true"
     @dblens-confirm-cancelled.window="navigating = false"
     @click="if ($event.target.closest('a[href]') && !$event.target.closest('a[href]').href.startsWith('javascript:')) navigating = true">

    {{-- ─── Navigation overlay (page reload / filter apply / pagination) ─── --}}
    <div x-show="navigating" x-cloak class="fixed inset-0 bg-slate-900/30 backdrop-blur-[1px] z-[90] flex items-center justify-center pointer-events-none">
        <div class="bg-white shadow-2xl rounded-lg px-5 py-3 flex items-center gap-3 border border-slate-200">
            <svg class="animate-spin h-5 w-5 text-sky-600" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-opacity="0.25" stroke-width="4"></circle>
                <path d="M12 2a10 10 0 0 1 10 10" stroke="currentColor" stroke-width="4" stroke-linecap="round"></path>
            </svg>
            <span class="text-sm text-slate-700">Loading…</span>
        </div>
    </div>

    {{-- ─── Initial render skeleton — shown until Alpine has applied column visibility ─── --}}
    <div x-show="!ready" class="bg-white rounded shadow-sm border border-slate-200 p-8 flex flex-col items-center justify-center text-slate-400">
        <svg class="animate-spin h-6 w-6 text-slate-400 mb-2" viewBox="0 0 24 24" fill="none">
            <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-opacity="0.25" stroke-width="4"></circle>
            <path d="M12 2a10 10 0 0 1 10 10" stroke="currentColor" stroke-width="4" stroke-linecap="round"></path>
        </svg>
        <span class="text-xs">Preparing table…</span>
    </div>

    <div x-show="ready" x-cloak class="flex flex-col" style="min-height: calc(100vh - 6rem); max-height: calc(100vh - 6rem);">

    {{-- ─── Filters bar ─────────────────────────────────────────── --}}
    <div class="bg-white rounded shadow-sm border border-slate-200 mb-3 p-3">
        {{-- Empty form lives alongside the inputs; we associate them via the
             `form="dblensFilterForm"` HTML attribute. This lets the Truncate
             form (which is also a <form>) sit next to ours without nesting. --}}
        <form id="dblensFilterForm" method="GET"></form>

        <div class="flex flex-wrap gap-2 items-center">
            <input form="dblensFilterForm" type="text" name="search" value="{{ $search }}" placeholder="🔍 Search in this table…"
                   class="flex-1 min-w-[200px] px-3 py-2 border border-slate-300 rounded text-sm">
            <button type="button" @click="showFilters = !showFilters"
                    class="px-3 py-2 border border-slate-300 rounded text-sm hover:bg-slate-50"
                    :class="filters.length ? 'bg-sky-50 border-sky-300 text-sky-700' : ''">
                ⚙ Filters <span x-show="filters.length" x-text="`(${filters.length})`" class="ml-1"></span>
            </button>

            {{-- Live column filter (always keeps the first column visible) --}}
            <input type="search" x-model="colFilterQuery"
                   placeholder="🔎 Filter columns…"
                   title="Show only columns whose name matches (the first column stays visible for context)"
                   class="px-3 py-2 border border-slate-300 rounded text-sm w-40 focus:border-sky-400 focus:outline-none">

            {{-- Column visibility --}}
            <div class="relative" @click.outside="showColsPanel = false">
                <button type="button" @click="showColsPanel = !showColsPanel"
                        class="px-3 py-2 border border-slate-300 rounded text-sm hover:bg-slate-50"
                        :class="visibleCount() < columns.length ? 'bg-amber-50 border-amber-300 text-amber-700' : ''">
                    👁 Columns (<span x-text="visibleCount()"></span>/{{ count($columnNames) }})
                </button>
                <div x-show="showColsPanel" x-cloak
                     class="absolute right-0 mt-1 w-64 bg-white border border-slate-200 rounded-lg shadow-xl z-20 max-h-96 flex flex-col">
                    <div class="px-3 py-2 border-b bg-slate-50 flex items-center justify-between">
                        <span class="text-xs font-semibold text-slate-600 uppercase tracking-wide">Visible columns</span>
                        <div class="text-xs flex gap-2">
                            <button type="button" @click="selectAllVisible(); persistCols()" class="text-sky-600 hover:underline" title="Select all matching the filter">All</button>
                            <button type="button" @click="clearAllVisible(); persistCols()" class="text-slate-500 hover:underline" title="Clear all matching the filter">None</button>
                        </div>
                    </div>
                    <div class="px-2 py-2 border-b">
                        <input type="text" x-model="colSearch" placeholder="🔍 Search columns…"
                               class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
                    </div>
                    <div class="p-1 overflow-y-auto flex-1 scroll-thin">
                        <template x-for="c in filteredColumns()" :key="c">
                            <label class="flex items-center gap-2 px-2 py-1 hover:bg-slate-50 rounded cursor-pointer text-sm">
                                <input type="checkbox" :value="c" x-model="visibleCols" @change="persistCols()">
                                <span class="mono truncate" x-text="c"></span>
                            </label>
                        </template>
                        <div x-show="filteredColumns().length === 0" class="px-2 py-3 text-center text-xs text-slate-400">No columns match.</div>
                    </div>
                </div>
            </div>

            <input form="dblensFilterForm" type="hidden" name="per_page" value="{{ (int) request('per_page', config('dblens.browse.per_page')) }}">
            <input form="dblensFilterForm" type="hidden" name="order_by" value="{{ $order_by }}">
            <input form="dblensFilterForm" type="hidden" name="order_dir" value="{{ $order_dir }}">
            @if ($search !== '' || $hasFilters)
                <a href="{{ route('dblens.table.browse', ['connection' => $connection, 'table' => $table]) }}" class="text-xs text-slate-500 hover:underline">Clear</a>
            @endif
            <span class="text-xs text-slate-500 ml-auto" @if (! empty($approximate)) title="Estimated from engine statistics — exact COUNT(*) skipped for performance" @endif>
                @if (! empty($approximate))~@endif{{ number_format($total) }} row(s)
            </span>
        </div>

        <div x-show="showFilters" x-cloak class="mt-3 border-t pt-3 space-y-2">
            <template x-for="(f, i) in filters" :key="i">
                <div class="flex flex-wrap gap-2 items-center" :class="f.enabled ? '' : 'opacity-50'">
                    {{-- On/Off toggle --}}
                    <label class="inline-flex items-center cursor-pointer shrink-0" :title="f.enabled ? 'Filter is ON — click to disable' : 'Filter is OFF — click to enable'">
                        <input type="checkbox" class="sr-only" x-model="f.enabled">
                        <span class="relative w-9 h-5 rounded-full transition-colors"
                              :class="f.enabled ? 'bg-emerald-500' : 'bg-slate-300'">
                            <span class="absolute top-0.5 bg-white w-4 h-4 rounded-full transition-transform shadow"
                                  :class="f.enabled ? 'translate-x-[1.125rem]' : 'translate-x-0.5'"></span>
                        </span>
                    </label>
                    <input form="dblensFilterForm" type="hidden" :name="`filters[${i}][enabled]`" :value="f.enabled ? '1' : '0'">

                    <select form="dblensFilterForm" :name="`filters[${i}][column]`" x-model="f.column" class="px-2 py-1 border border-slate-300 rounded text-sm mono w-44">
                        @foreach ($columns as $c)
                            <option value="{{ $c['name'] }}">{{ $c['name'] }}{{ in_array(strtolower($c['name']), $masked, true) ? ' (hidden, NULL checks only)' : '' }}</option>
                        @endforeach
                    </select>
                    <select form="dblensFilterForm" :name="`filters[${i}][op]`" x-model="f.op" class="px-2 py-1 border border-slate-300 rounded text-sm mono w-32">
                        {{-- Render options server-side: <template x-for> inside <select>
                             populates options too late for x-model to pick the correct
                             one on first render, so values like "IS NULL" appeared as "=". --}}
                        @foreach ($ops as $op)
                            <option value="{{ $op }}">{{ $op }}</option>
                        @endforeach
                    </select>
                    <input form="dblensFilterForm" :name="`filters[${i}][value]`" x-model="f.value" type="text"
                           :disabled="['IS NULL','IS NOT NULL'].includes(f.op)"
                           :placeholder="['IS NULL','IS NOT NULL'].includes(f.op) ? '— no value —' : 'value'"
                           class="flex-1 min-w-[160px] px-2 py-1 border border-slate-300 rounded text-sm mono disabled:bg-slate-100 disabled:text-slate-400">
                    <button type="button" @click="removeFilter(i)" class="text-red-500 hover:text-red-700 px-2" title="Remove">✕</button>
                </div>
            </template>
            <div class="flex flex-wrap items-center gap-2">
                <button form="dblensFilterForm" type="submit" class="px-4 py-1 bg-sky-600 text-white rounded text-sm hover:bg-sky-700 font-semibold">Apply</button>
                <button type="button" @click="addFilter()" class="px-3 py-1 bg-slate-100 hover:bg-slate-200 text-sm rounded text-slate-700">+ Add filter</button>
                @php
                    $hasDeletedAt = false;
                    foreach (($columns ?? []) as $col) {
                        if ($col['name'] === 'deleted_at') { $hasDeletedAt = true; break; }
                    }
                @endphp
                @if ($hasDeletedAt)
                    <button type="button" @click="addNotDeletedFilter()"
                            class="px-3 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-sm rounded inline-flex items-center gap-1"
                            title="Hide soft-deleted rows (deleted_at IS NULL)">⊘ Not deleted</button>
                @endif
                <button type="button" x-show="filters.length > 0" @click="clearAllFilters()"
                        class="px-3 py-1 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 text-sm rounded">
                    Clear all filters
                </button>
                <span x-show="filters.length > 0" class="text-xs text-slate-500 ml-2">
                    <span x-text="filters.filter(f => f.enabled).length"></span> active /
                    <span x-text="filters.length"></span> total
                </span>
            </div>
            <p class="text-xs text-slate-500">All filters are combined with <span class="mono">AND</span>. Use <span class="mono">LIKE</span> with <span class="mono">%</span> wildcards for substring match. Toggle off a filter to keep it but skip applying it.</p>
        </div>
    </div>

    {{-- ─── Bulk form / table ───────────────────────────────────── --}}
    @php
        $hasSoftDelete = false;
        foreach (($columns ?? []) as $col) {
            if (($col['name'] ?? null) === 'deleted_at') { $hasSoftDelete = true; break; }
        }
        $fkRowChoices = [
            ['value' => 'none',           'label' => 'Plain delete',        'desc' => 'Fails if other rows still reference it.'],
            ['value' => 'disable_checks', 'label' => 'Disable FK checks',   'desc' => 'Force the delete; referencing rows are left orphaned.'],
            ['value' => 'cascade',        'label' => 'Delete related rows', 'desc' => 'Also delete rows in other tables that reference it.'],
        ];
    @endphp
    <form method="POST" action="{{ route('dblens.row.bulk-destroy', ['connection' => $connection, 'table' => $table]) }}{{ $qs }}"
          x-data="{ selected: [] }" id="bulk-form"
          @change="if ($event.target.name === 'keys[]') selected = [...document.querySelectorAll('input[name=\'keys[]\']:checked')].map(b => b.value)"
          class="flex-1 flex flex-col min-h-0"
          @submit.prevent="
              if ($el.dataset.confirmed === '1') { $el.submit(); return; }
              $dispatch('open-confirm', {
                  title: 'Delete selected rows',
                  message: `Delete ${selected.length} row(s) from [{{ $table }}]?`,
                  confirmText: 'Delete',
                  @if ($hasSoftDelete) softField: 'soft', @endif
                  choices: {{ Illuminate\Support\Js::from($fkRowChoices) }},
                  choiceDefault: 'none',
                  onConfirm: (res) => {
                      let sf = $el.querySelector('input[name=\'soft\'][data-soft-flag=\'1\']');
                      if (res && res.soft) {
                          if (! sf) { sf = document.createElement('input'); sf.type = 'hidden'; sf.name = 'soft'; sf.dataset.softFlag = '1'; $el.appendChild(sf); }
                          sf.value = '1';
                      } else if (sf) { sf.remove(); }
                      let fm = $el.querySelector('input[name=\'fk_mode\'][data-fk-flag=\'1\']');
                      if (res && res.choice && ! (res && res.soft)) {
                          if (! fm) { fm = document.createElement('input'); fm.type = 'hidden'; fm.name = 'fk_mode'; fm.dataset.fkFlag = '1'; $el.appendChild(fm); }
                          fm.value = res.choice;
                      } else if (fm) { fm.remove(); }
                      $el.dataset.confirmed = '1'; $el.submit();
                  }
              });
          ">
        @csrf
        <input type="hidden" name="confirm" value="1">

        <div class="bg-white rounded shadow-sm border border-slate-200 flex-1 min-h-0 overflow-auto scroll-thin">
            <table class="w-full text-sm" id="dblens-table">
                <thead class="bg-slate-50 text-slate-600 sticky top-0 z-10 shadow-sm">
                    <tr>
                        @if ($hasPk && ! $readOnly)
                            <th class="px-3 py-2 w-8">
                                <input type="checkbox" @click="
                                    const boxes = document.querySelectorAll('input[name=\'keys[]\']');
                                    boxes.forEach(b => b.checked = $event.target.checked);
                                    selected = [...boxes].filter(b => b.checked).map(b => b.value);
                                ">
                            </th>
                        @endif
                        <th class="px-3 py-2 text-left"></th>
                        @foreach ($columns as $c)
                            @php
                                $dir = ($order_by === $c['name'] && strtoupper($order_dir) === 'ASC') ? 'DESC' : 'ASC';
                                $isPk = in_array($c['name'], $primary_key, true);
                                $isFk = isset($foreign_keys[$c['name']]);
                                $isSorted = $order_by === $c['name'];
                                $sortIcon = $isSorted ? (strtoupper($order_dir) === 'ASC' ? '▲' : '▼') : '⇅';
                                $sortClass = $isSorted ? 'text-sky-600' : 'text-slate-300';
                            @endphp
                            <th class="px-3 py-2 text-left mono whitespace-nowrap align-top">
                                @if (in_array(strtolower($c['name']), $masked, true))
                                    <span title="Hidden column: can't be sorted, searched or filtered by value">{{ $c['name'] }}</span>
                                @else
                                <a href="{{ request()->fullUrlWithQuery(['order_by' => $c['name'], 'order_dir' => $dir]) }}"
                                   class="inline-flex items-center gap-1 hover:text-sky-600 group">
                                    <span>{{ $c['name'] }}</span>
                                    <span class="{{ $sortClass }} group-hover:text-sky-600 text-xs">{{ $sortIcon }}</span>
                                </a>
                                @endif
                                @if ($isPk) <span class="text-amber-600" title="Primary key">🔑</span> @endif
                                @if ($isFk) <span class="text-violet-600" title="FK → {{ $foreign_keys[$c['name']]['foreign_table'] }}.{{ $foreign_keys[$c['name']]['foreign_column'] }}">🔗</span> @endif
                                <div class="text-xs text-slate-400 font-normal">{{ $c['type'] }}</div>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                @include('dblens::table.rows')
            </table>
        </div>

        @if ($hasPk && ! $readOnly)
            <div class="mt-3 flex flex-wrap items-center gap-3" x-show="selected.length > 0" x-cloak>
                <span class="text-sm text-slate-600"><span x-text="selected.length"></span> selected</span>
                <button type="submit" class="px-3 py-1.5 bg-red-600 text-white rounded text-sm hover:bg-red-700">Delete selected</button>

                {{-- Bulk edit: set one column to a value across all selected rows --}}
                <div x-data="{ col: '', val: '' }" class="flex items-center gap-1.5 border-l border-slate-200 pl-3">
                    <span class="text-xs text-slate-500">Set</span>
                    <select x-model="col" class="px-2 py-1 border border-slate-300 rounded text-xs mono">
                        <option value="">column…</option>
                        @foreach ($columns as $c)
                            @if (! in_array($c['name'], $primary_key, true) && ! \MahmoudMhamed\DbLens\Services\SchemaInspector::isGenerated($c))
                                <option value="{{ $c['name'] }}">{{ $c['name'] }}</option>
                            @endif
                        @endforeach
                    </select>
                    <span class="text-xs text-slate-500">=</span>
                    <input x-model="val" type="text" placeholder="value"
                           class="px-2 py-1 border border-slate-300 rounded text-xs mono w-36">
                    <button type="button" @click="val = '__NULL__'"
                            class="px-2 py-1 text-xs text-slate-500 hover:text-slate-700" title="Set NULL">∅</button>
                    <button type="button" :disabled="!col"
                            @click="window.dbLensBulkEdit({
                                url: @js(route('dblens.row.bulk-update', ['connection' => $connection, 'table' => $table]) . $qs),
                                keys: selected, column: col, value: val, count: selected.length, table: @js($table),
                            })"
                            class="px-3 py-1.5 bg-sky-600 text-white rounded text-xs hover:bg-sky-700 disabled:bg-slate-300 disabled:cursor-not-allowed">Apply</button>
                </div>
            </div>
        @endif
    </form>

    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
        <form method="GET" class="flex items-center gap-2">
            @foreach (request()->except(['per_page', 'page']) as $qk => $qv)
                @if (is_array($qv))
                    @foreach ($qv as $i => $sub)
                        @if (is_array($sub))
                            @foreach ($sub as $sk => $sv)
                                <input type="hidden" name="{{ $qk }}[{{ $i }}][{{ $sk }}]" value="{{ $sv }}">
                            @endforeach
                        @else
                            <input type="hidden" name="{{ $qk }}[{{ $i }}]" value="{{ $sub }}">
                        @endif
                    @endforeach
                @else
                    <input type="hidden" name="{{ $qk }}" value="{{ $qv }}">
                @endif
            @endforeach
            <label class="text-xs text-slate-500">Rows per page</label>
            <select name="per_page" onchange="this.form.submit()" class="px-2 py-1 border border-slate-300 rounded text-sm">
                @foreach (config('dblens.browse.per_page_options', [10,30,50,100,200]) as $p)
                    <option value="{{ $p }}" {{ (int) request('per_page', config('dblens.browse.per_page')) === $p ? 'selected' : '' }}>{{ $p }}</option>
                @endforeach
            </select>
        </form>
        @if ($hasPk && ! $readOnly)
            <span class="text-xs text-slate-400">Double-click a cell to edit it.</span>
        @endif
        <div>{{ $paginator->withQueryString()->links('dblens::partials.pagination') }}</div>
    </div>

    <details class="mt-3 text-xs text-slate-500">
        <summary class="cursor-pointer">SQL</summary>
        <pre class="mt-2 p-3 bg-slate-50 border rounded overflow-x-auto mono">{{ $sql }}</pre>
    </details>
    </div> {{-- /x-show="ready" --}}

    @include('dblens::table.cell-editor')
</div>

<script>
function dbLensBrowse(cfg) {
    return {
        columns: cfg.columns,
        storageKey: cfg.storageKey,
        filters: cfg.filters,
        showFilters: cfg.showFilters,
        ops: cfg.ops,
        showColsPanel: false,
        visibleCols: [],
        colSearch: '',
        colFilterQuery: '',
        ready: false,
        navigating: false,

        init() {
            let restored = false;
            try {
                const saved = localStorage.getItem(this.storageKey);
                if (saved !== null) {
                    const arr = JSON.parse(saved);
                    if (Array.isArray(arr)) {
                        // Keep only columns that still exist in the table schema
                        this.visibleCols = arr.filter(c => this.columns.includes(c));
                        restored = true;
                    }
                }
            } catch (e) { /* ignore corrupt entry */ }
            if (! restored) {
                this.visibleCols = [...this.columns];
            }
            // Mark ready so the table becomes visible after column visibility
            // has been applied — eliminates the flash of hidden columns.
            this.$nextTick(() => { this.ready = true; });
            // One rule per hidden column, instead of a check in every cell.
            const rules = document.head.appendChild(document.createElement('style'));
            this.$watch('hiddenRules()', (css) => { rules.textContent = css; });
            rules.textContent = this.hiddenRules();
            // Reset overlay when the browser restores the page from bfcache
            window.addEventListener('pageshow', () => { this.navigating = false; });
        },
        persistCols() {
            try {
                localStorage.setItem(this.storageKey, JSON.stringify(this.visibleCols));
            } catch (e) { /* storage full or disabled */ }
        },
        visible(col) {
            if (! this.visibleCols.includes(col)) return false;
            const q = (this.colFilterQuery || '').trim().toLowerCase();
            if (q === '') return true;
            // Always keep the first column for editing context.
            return col === this.columns[0] || col.toLowerCase().includes(q);
        },
        hiddenRules() {
            return this.columns
                .map((c, i) => this.visible(c) ? '' : `#dblens-table tr > :nth-child(${i + cfg.offset + 1}):not([colspan]){display:none}`)
                .join('');
        },
        visibleCount() { return this.visibleCols.length; },
        filteredColumns() {
            const q = (this.colSearch || '').trim().toLowerCase();
            return q === '' ? this.columns : this.columns.filter(c => c.toLowerCase().includes(q));
        },
        selectAllCols() { this.visibleCols = [...this.columns]; },
        clearAllCols() { this.visibleCols = []; },
        // All/None scoped to the current filter (so users with many columns
        // can tick or clear only the matched subset without losing the rest)
        selectAllVisible() {
            const matched = this.filteredColumns();
            const set = new Set([...this.visibleCols, ...matched]);
            this.visibleCols = [...set];
        },
        clearAllVisible() {
            const matched = new Set(this.filteredColumns());
            this.visibleCols = this.visibleCols.filter(c => ! matched.has(c));
        },
        addFilter() {
            this.filters.push({ column: this.columns[0] || '', op: '=', value: '', enabled: true });
            this.showFilters = true;
        },
        addNotDeletedFilter() {
            // Already applied?  Just bail (idempotent — also prevents dupes).
            if (this.filters.some(f => f.column === 'deleted_at' && f.op === 'IS NULL' && f.enabled)) return;
            // Navigate directly so we don't have to wait for Alpine to render
            // the new <template x-for> row + its hidden inputs before submit.
            const u = new URL(window.location.href);
            const p = u.searchParams;
            p.delete('page');
            // Re-emit all currently-known filters (so we keep them) plus the new one.
            // Strip any pre-existing filters[*] keys first.
            for (const k of [...p.keys()]) if (k.startsWith('filters[')) p.delete(k);
            const all = [...this.filters, { column: 'deleted_at', op: 'IS NULL', value: '', enabled: true }];
            all.forEach((f, i) => {
                p.append(`filters[${i}][column]`, f.column);
                p.append(`filters[${i}][op]`, f.op);
                p.append(`filters[${i}][value]`, f.value ?? '');
                p.append(`filters[${i}][enabled]`, f.enabled ? '1' : '0');
            });
            window.location.assign(u.toString());
        },
        removeFilter(i) { this.filters.splice(i, 1); },
        clearAllFilters() {
            this.filters = [];
            // Auto-apply: navigate to the same URL stripped of all filters[] params
            // so it takes effect without an extra click on Apply.
            const u = new URL(window.location.href);
            for (const k of [...u.searchParams.keys()]) {
                if (k.startsWith('filters[') || k.startsWith('col_filters[')) u.searchParams.delete(k);
            }
            u.searchParams.delete('page');
            window.location.assign(u.toString());
        },
    }
}

function dbLensJsonEditor() {
    return {
        valid: true,
        jsonError: '',
        _get: null,
        _set: null,
        init(textarea, getter, setter) {
            this._get = getter;
            this._set = setter;
            // Pretty-print on open if it's a single-line / minified blob.
            try {
                const raw = getter() ?? '';
                if (raw.trim() !== '' && ! raw.includes('\n')) {
                    setter(JSON.stringify(JSON.parse(raw), null, 2));
                }
            } catch (e) { /* leave as-is if not valid JSON */ }
            this.validate();
            this.$nextTick(() => textarea?.focus());
        },
        validate() {
            const v = (this._get?.() ?? '').trim();
            if (v === '') { this.valid = true; this.jsonError = ''; return; }
            try { JSON.parse(v); this.valid = true; this.jsonError = ''; }
            catch (e) { this.valid = false; this.jsonError = e.message.replace(/^JSON\.parse: /, ''); }
        },
        format() {
            try {
                this._set(JSON.stringify(JSON.parse(this._get() ?? ''), null, 2));
                this.validate();
            } catch (e) { this.valid = false; this.jsonError = e.message; }
        },
        minify() {
            try {
                this._set(JSON.stringify(JSON.parse(this._get() ?? '')));
                this.validate();
            } catch (e) { this.valid = false; this.jsonError = e.message; }
        },
        insertTab(e) {
            const t = e.target;
            const s = t.selectionStart, en = t.selectionEnd;
            const v = t.value;
            t.value = v.substring(0, s) + '  ' + v.substring(en);
            t.selectionStart = t.selectionEnd = s + 2;
            this._set(t.value);
        },
    };
}
</script>
@endsection
