{{-- One editor and one row preview for the whole table. Rows and cells only carry their key and text (table/rows.blade.php). --}}
@php
    $meta = array_map(function ($c) use ($foreign_keys, $enum_casts, $connection) {
        $fk = $foreign_keys[$c['name']] ?? null;

        return \MahmoudMhamed\DbLens\Support\CellKind::describe($c, $fk, $enum_casts[$c['name']] ?? null) + ($fk ? [
            'fkColumn' => $fk['foreign_column'],
            'fkUrl' => route('dblens.table.browse', ['connection' => $connection, 'table' => $fk['foreign_table']]) . '/r/',
        ] : []);
    }, $columns);
    $tableUrl = route('dblens.table.browse', ['connection' => $connection, 'table' => $table]);
@endphp

<div id="dblens-cell" x-data="dbLensCells(@js([
        'columns' => $meta,
        'offset' => $hasPk && ! $readOnly ? 2 : 1,
        'url' => $tableUrl,
        'query' => $qs,
        'table' => $table,
        'truncate' => $truncate,
        'hasDeletedAt' => in_array('deleted_at', $columnNames, true),
        'fkChoices' => $fkRowChoices,
        // Without a primary key a row can't be asked for again, so it comes along.
        'rows' => $hasPk ? [] : array_map(fn ($r) => array_map(fn ($v) => is_string($v) ? mb_substr(\MahmoudMhamed\DbLens\Support\Row::shown($v), 0, 300) : $v, $r), $rows),
    ]))">
    {{-- Inline editor. Moved into the cell being edited; the inner x-data keeps this component in reach from there. --}}
    <div x-ref="editor" x-show="open && kind !== 'json'" x-cloak>
    <div x-data="{}" class="flex items-center gap-1" @keydown.escape.stop="close()">
        <template x-if="open && kind === 'fk'">
            <div class="relative flex-1 min-w-[200px]" @click.outside="fkOpen = false">
                <input data-input type="text" x-model="fkSearch" :disabled="saving" @focus="fkOpen = true" @input.debounce.250ms="loadOptions(fkSearch)" @keydown.enter.prevent="save()"
                       class="w-full px-2 py-0.5 border border-sky-400 rounded text-xs mono" placeholder="Search…">
                <div x-show="fkOpen" class="absolute left-0 right-0 mt-1 bg-white text-slate-800 border border-slate-200 rounded-lg shadow-xl z-30 max-h-64 overflow-y-auto scroll-thin">
                    <div x-show="fkOptions === null" class="px-3 py-2 text-xs text-slate-400">Loading…</div>
                    <div x-show="fkOptions !== null && fkOptions.length === 0" class="px-3 py-2 text-xs text-slate-400">No matches.</div>
                    <div x-show="col.nullable" @click="value = ''; fkSearch = '— NULL —'; fkOpen = false" class="px-3 py-1.5 text-xs italic text-slate-500 hover:bg-slate-50 cursor-pointer">— NULL —</div>
                    <template x-for="o in (fkOptions || [])" :key="o.value">
                        <div @click="value = String(o.value); fkSearch = o.label; fkOpen = false" class="px-3 py-1.5 text-xs mono cursor-pointer"
                             :class="String(o.value) === value ? 'bg-sky-50 text-sky-700' : 'hover:bg-slate-50'" x-text="o.label"></div>
                    </template>
                </div>
            </div>
        </template>
        <template x-if="open && kind === 'select'">
            <select data-input :disabled="saving" @change="value = $event.target.value" class="px-1 py-0.5 border border-sky-400 rounded text-xs mono">
                <template x-if="col.nullable"><option value="" :selected="value === ''">— NULL —</option></template>
                <template x-for="o in choices()" :key="o[0]"><option :value="o[0]" :selected="o[0] === value" x-text="o[1]"></option></template>
            </select>
        </template>
        <template x-if="open && kind === 'textarea'">
            <textarea data-input x-model="value" :disabled="saving" rows="3" @keydown.enter.ctrl.prevent="save()" class="px-1 py-0.5 border border-sky-400 rounded text-xs mono w-full min-w-[240px]"></textarea>
        </template>
        <template x-if="open && ['text', 'number', 'date', 'datetime'].includes(kind)">
            <input data-input :type="kind === 'datetime' ? 'datetime-local' : kind" :step="{ number: 'any', datetime: 1 }[kind]" x-model="value" :disabled="saving" @keydown.enter.prevent="save()"
                   class="px-1 py-0.5 border border-sky-400 rounded text-xs mono min-w-[160px]">
        </template>
        <button type="button" x-show="col.nullable" @click="value = ''; save(true)" :disabled="saving" class="px-1.5 text-slate-400 hover:text-amber-600" title="Set to NULL">∅</button>
        <button type="button" @click="save()" :disabled="saving" class="px-1.5 text-emerald-600 hover:text-emerald-800" title="Save (Enter)">✓</button>
        <button type="button" @click="close()" :disabled="saving" class="px-1.5 text-slate-400 hover:text-slate-600" title="Cancel (Esc)">✕</button>
        <span x-show="error" x-text="error" class="text-xs text-red-600 ml-1 whitespace-normal"></span>
    </div>
    </div>

    {{-- JSON editor --}}
    <template x-if="open && kind === 'json'">
        <div class="fixed inset-0 z-[120] bg-black/40 flex items-center justify-center p-4" x-data="{ expanded: false }" @keydown.escape.window="close()" @click.self="close()">
            <div class="bg-white rounded-lg shadow-2xl flex flex-col transition-all" :class="expanded ? 'w-[98vw] h-[95vh] max-h-[95vh]' : 'w-[min(720px,95vw)] max-h-[90vh]'"
                 x-data="dbLensJsonEditor()" x-init="init($refs.json, () => value, v => value = v)">
                <div class="px-4 py-2 border-b flex items-center gap-2 text-xs flex-wrap">
                    <span class="text-slate-700 font-semibold">{ } JSON editor</span>
                    <span class="mono text-slate-600" x-text="col.name"></span>
                    <span class="mono text-[10px] px-1.5 py-0.5 bg-slate-100 text-slate-600 rounded" x-text="'#' + decodeURIComponent(key)"></span>
                    <button type="button" @click="format()" :disabled="saving" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 rounded text-slate-700 ml-2" title="Pretty-print">⇲ Format</button>
                    <button type="button" @click="minify()" :disabled="saving" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 rounded text-slate-700" title="Minify">⇱ Minify</button>
                    <span class="ml-auto mono" :class="valid ? 'text-emerald-600' : 'text-red-600'" x-text="valid ? '✓ valid' : '✗ ' + jsonError"></span>
                    <button type="button" @click="expanded = !expanded" class="px-2 py-1 bg-slate-100 hover:bg-slate-200 rounded text-slate-700" :title="expanded ? 'Restore' : 'Maximize'" x-text="expanded ? '🗗' : '⛶'"></button>
                </div>
                <textarea x-ref="json" x-model="value" :disabled="saving" @input="validate()" spellcheck="false"
                          class="flex-1 min-h-[300px] px-3 py-2 text-xs mono w-full leading-relaxed focus:outline-none border-0 resize-none" :class="valid ? '' : 'bg-red-50'"
                          @keydown.enter.ctrl.prevent="minify(); if (valid) save()" @keydown.tab.prevent="insertTab($event)"></textarea>
                <p x-show="error" x-text="error" class="px-4 py-2 text-xs text-red-700 border-t"></p>
                <div class="px-4 py-2 border-t bg-slate-50 flex items-center justify-end gap-2">
                    <button type="button" x-show="col.nullable" @click="value = ''; save(true)" :disabled="saving" class="px-3 py-1.5 text-slate-500 hover:text-amber-600 text-sm" title="Set to NULL">∅ NULL</button>
                    <button type="button" @click="close()" :disabled="saving" class="px-3 py-1.5 text-slate-600 hover:text-slate-800 text-sm">Cancel</button>
                    <button type="button" @click="minify(); save()" :disabled="saving || !valid" title="Ctrl+Enter · auto-minifies on save"
                            class="px-4 py-1.5 bg-sky-600 text-white rounded text-sm hover:bg-sky-700 disabled:opacity-50 disabled:cursor-not-allowed">Save</button>
                </div>
            </div>
        </div>
    </template>

    {{-- Row preview --}}
    <template x-if="preview">
        <div @click.outside="preview = null" @keydown.escape.window="preview = null" :style="`top: ${preview.top}px; left: ${preview.left}px;`"
             class="fixed z-[110] w-96 max-h-96 overflow-y-auto bg-white border border-slate-200 rounded-lg shadow-2xl p-2 text-xs">
            <div class="flex justify-between items-center pb-1 mb-1 border-b">
                <span class="font-semibold text-slate-600">Row preview</span>
                <button type="button" @click="preview = null" class="text-slate-400 hover:text-slate-600" aria-label="Close">✕</button>
            </div>
            <div class="flex items-center gap-1 mb-1">
                <input type="search" x-model="previewQuery" placeholder="Search column or value…" class="flex-1 px-1.5 py-0.5 border border-slate-200 rounded text-xs mono focus:border-sky-400 focus:outline-none">
                <label class="flex items-center gap-1 text-[10px] text-slate-500 cursor-pointer select-none" :class="previewFilled ? 'text-emerald-600 font-semibold' : ''">
                    <input type="checkbox" x-model="previewFilled" class="accent-emerald-600"> not null
                </label>
            </div>
            <p x-show="preview.error" x-text="preview.error" class="text-red-600 p-1"></p>
            <p x-show="! preview.values && ! preview.error" class="text-slate-400 p-1">Loading…</p>
            <table class="w-full">
                <template x-for="c in previewRows()" :key="c.name">
                    <tr class="align-top">
                        <td class="text-slate-500 pr-2 mono whitespace-nowrap" x-text="c.name"></td>
                        <td class="mono break-all"><span x-show="c.value === null" class="text-slate-400 italic">NULL</span><span x-text="c.value === null ? '' : String(c.value).slice(0, 300) + (String(c.value).length > 300 ? '…' : '')"></span></td>
                    </tr>
                </template>
            </table>
        </div>
    </template>
</div>

<script>
function dbLensCells(cfg) {
    const body = () => document.getElementById('dblens-rows');
    return {
        open: false, saving: false, error: '', kind: 'text', col: {}, key: '', value: '', original: null,
        fkOptions: null, fkSearch: '', fkOpen: false, latest: 0,
        preview: null, previewQuery: '', previewFilled: false,

        init() {
            body().addEventListener('dblclick', (e) => {
                const td = e.target.closest('td.e');
                if (td && ! td.classList.contains('editing')) this.edit(td);
            });
            body().addEventListener('click', (e) => {
                const button = e.target.closest('[data-a]');
                if (button) this[button.dataset.a === 'preview' ? 'showPreview' : button.dataset.a](button.closest('tr'), button);
            });
        },
        rowUrl(tr) { return `${cfg.url}/r/${encodeURIComponent(tr.dataset.k)}`; },

        // The stored values, which the cells may show shortened.
        async values(tr) {
            if (! tr.dataset.k) return { values: cfg.rows[tr.dataset.i], binary: [] };
            const r = await fetch(`${this.rowUrl(tr)}/values`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await r.json().catch(() => ({}));
            if (! r.ok) throw new Error(data.message || `HTTP ${r.status}`);
            return data;
        },

        async edit(td) {
            if (this.saving) return;
            this.close();
            const tr = td.closest('tr');
            const col = cfg.columns[td.cellIndex - cfg.offset];
            if (col.computed) return window.alert(`${col.name} is computed by the database, so it can't be changed.`);
            // Another cell may be opened before this one's value arrives.
            const call = ++this.latest;
            td.style.opacity = .5;
            try {
                const { values, binary } = await this.values(tr);
                if (call !== this.latest) return;
                if (binary.includes(col.name)) throw new Error('This holds binary data, which can\'t be edited here.');
                this.original = col.masked ? null : values[col.name];
            } catch (e) {
                if (call === this.latest) window.alert(e.message);
                return;
            } finally {
                td.style.opacity = '';
            }
            Object.assign(this, { col, key: tr.dataset.k, kind: this.kindOf(col, this.original), value: this.toInput(col, this.original), error: '', fkOptions: null, fkSearch: '', td });
            this.original = this.value;
            if (this.kind !== 'json') {
                td.classList.add('editing');
                this.shown = [...td.childNodes];
                Alpine.mutateDom(() => td.replaceChildren(this.$refs.editor));
            }
            this.open = true;
            if (this.kind === 'fk') {
                this.fkSearch = this.value;
                await this.loadOptions('');
                this.fkSearch = (this.fkOptions.find((o) => String(o.value) === this.value) || { label: this.value }).label;
            }
            this.$nextTick(() => this.$refs.editor?.querySelector('[data-input]')?.focus());
        },
        // Text that holds a JSON object or list gets the JSON editor too.
        kindOf(col, value) {
            if ((col.kind === 'text' || col.kind === 'textarea') && /^\s*[[{]/.test(value ?? '')) {
                try { if (typeof JSON.parse(value) === 'object') return 'json'; } catch (e) { /* Just text. */ }
            }
            return col.kind;
        },
        toInput(col, value) {
            if (value === null || value === undefined) return '';
            return col.kind === 'datetime' ? String(value).replace(' ', 'T').slice(0, 19) : String(value);
        },
        // Keep a stored value that isn't among the options, instead of showing the first one.
        choices() {
            const known = this.value === '' && this.col.nullable || this.col.options.some((o) => o[0] === this.value);
            return known ? this.col.options : [[this.value, this.value], ...this.col.options];
        },
        async loadOptions(q) {
            this.fkOptions = null;
            try {
                const r = await fetch(`${cfg.url}/fk-options?column=${encodeURIComponent(this.col.name)}&q=${encodeURIComponent(q || '')}`, { credentials: 'same-origin' });
                this.fkOptions = (await r.json()).options || [];
            } catch (e) {
                this.fkOptions = [];
                this.error = 'Failed to load options.';
            }
        },
        async save(toNull = false) {
            if (this.saving) return;
            // A masked cell starts empty, so empty means "leave it".
            if (! toNull && this.value === this.original) return this.close();
            this.saving = true;
            this.error = '';
            const value = this.value === '' && this.col.nullable ? null : this.value;
            try {
                const r = await fetch(`${cfg.url}/cell`, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '' },
                    body: JSON.stringify({ row_key: this.key, column: this.col.name, value }),
                });
                const data = await r.json().catch(() => ({}));
                if (! r.ok) throw new Error(data.message || `HTTP ${r.status}`);
                const { td, col } = this;
                this.close();
                this.show(td, col, value);
            } catch (e) {
                this.error = e.message;
            }
            this.saving = false;
        },
        close() {
            if (! this.open) return;
            this.open = false;
            if (this.kind !== 'json') {
                Alpine.mutateDom(() => {
                    this.$root.append(this.$refs.editor);
                    this.td.replaceChildren(...this.shown);
                });
                this.td.classList.remove('editing');
            }
        },
        show(td, col, value) {
            if (value !== null && col.kind === 'datetime') value = value.replace('T', ' ');
            const text = value === null ? null : (col.masked && value !== '' ? '••••••' : (value.length > cfg.truncate ? value.slice(0, cfg.truncate) + '...' : value));
            let node = document.createTextNode(text ?? '');
            if (text === null) {
                node = document.createElement('i');
                node.textContent = 'NULL';
            } else if (col.fkUrl && value !== '') {
                node = document.createElement('a');
                node.href = col.fkUrl + encodeURIComponent(encodeURIComponent(JSON.stringify({ [col.fkColumn]: value })));
                node.textContent = text;
            }
            td.replaceChildren(node);
            td.classList.add('saved');
            setTimeout(() => td.classList.remove('saved'), 700);
            if (col.name === 'deleted_at') {
                const tr = td.closest('tr');
                tr.toggleAttribute('data-d', value !== null);
                tr.title = value === null ? '' : `Soft-deleted at ${value}`;
                tr.querySelector('[data-a=restore]').hidden = value === null;
            }
        },

        async showPreview(tr, button) {
            const box = button.getBoundingClientRect();
            const top = Math.max(8, Math.min(box.bottom + 6, window.innerHeight - 392));
            // Wait for this click to end, or the popover would close on it.
            await new Promise((r) => setTimeout(r));
            this.preview = { top, left: box.left, values: null, error: '' };
            this.previewQuery = '';
            const opened = this.preview;
            try {
                opened.values = (await this.values(tr)).values;
            } catch (e) {
                opened.error = e.message;
            }
        },
        previewRows() {
            const q = this.previewQuery.toLowerCase();
            return Object.entries(this.preview?.values || {})
                .map(([name, value]) => ({ name, value }))
                .filter((c) => ! (this.previewFilled && (c.value === null || c.value === '')))
                .filter((c) => q === '' || c.name.toLowerCase().includes(q) || String(c.value ?? '').toLowerCase().includes(q));
        },
        copy(tr) { window.dbLensCopyRow(`${this.rowUrl(tr)}/snippet`); },
        duplicate(tr) { window.dbLensDuplicateRow(`${this.rowUrl(tr)}/duplicate${cfg.query}`, cfg.table); },
        restore(tr) { window.dbLensRestoreRow(`${cfg.url}/cell`, tr.dataset.k); },
        delete(tr) {
            const soft = cfg.hasDeletedAt && ! tr.hasAttribute('data-d');
            window.dbLensDeleteRow({
                url: this.rowUrl(tr) + cfg.query, table: cfg.table, choices: cfg.fkChoices,
                softDeleteUrl: soft ? `${cfg.url}/cell` : null, softDeleteRowKey: soft ? tr.dataset.k : null,
            });
        },
    };
}
</script>
