// Highlighting and completion for the SQL editor. The textarea stays in the
// form and keeps the text, so the page still works if this script doesn't.
import { basicSetup, EditorView } from 'codemirror';
import { Compartment, Prec } from '@codemirror/state';
import { keymap } from '@codemirror/view';
import { sql, MySQL, PostgreSQL, SQLite, MSSQL, StandardSQL } from '@codemirror/lang-sql';

const dialects = { mysql: MySQL, pgsql: PostgreSQL, sqlite: SQLite, sqlsrv: MSSQL };
const area = document.querySelector('textarea[data-sql-editor]');

if (area) {
    const dialect = dialects[area.dataset.sqlEditor] || StandardSQL;
    const language = new Compartment();
    const support = (schema) => sql({ dialect, schema, upperCaseKeywords: true });

    const view = new EditorView({
        doc: area.value,
        extensions: [
            Prec.highest(keymap.of([{ key: 'Mod-Enter', run: () => { area.form.requestSubmit(area.form.querySelector('[value=run]')); return true; } }])),
            basicSetup,
            language.of(support({})),
            EditorView.lineWrapping,
            EditorView.updateListener.of((u) => { if (u.docChanged) area.value = u.state.doc.toString(); }),
            EditorView.contentAttributes.of({ 'aria-label': 'SQL' }),
            EditorView.theme({
                '&': { fontSize: '0.875rem' },
                '&.cm-focused': { outline: 'none' },
                '.cm-scroller': { minHeight: '11rem', maxHeight: '60vh', overflow: 'auto', fontFamily: 'ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace' },
            }),
        ],
    });
    area.before(view.dom);
    area.hidden = true;
    view.focus();

    document.addEventListener('click', (e) => {
        const button = e.target.closest('[data-load-sql]');
        if (! button) return;
        view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: button.dataset.loadSql } });
        view.focus();
        window.scrollTo({ top: 0 });
    });

    // Table and column names, once the page is usable.
    fetch(area.dataset.schemaUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then((r) => (r.ok ? r.json() : null))
        .then((schema) => { if (schema) view.dispatch({ effects: language.reconfigure(support(schema)) }); })
        .catch(() => {});
}
