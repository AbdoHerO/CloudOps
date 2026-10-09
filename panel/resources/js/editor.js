// The File Manager's code editor (CodeMirror 6). It replaces the plain textarea, which stays the
// fallback without JavaScript. Saving sends the content with the SHA-256 it was opened with: the
// server refuses the save if the file changed meanwhile (a deployment, another window).
import { EditorView, basicSetup } from 'codemirror';
import { EditorState, Compartment } from '@codemirror/state';
import { keymap } from '@codemirror/view';
import { indentWithTab } from '@codemirror/commands';
import { HighlightStyle, syntaxHighlighting } from '@codemirror/language';
import { tags as t } from '@lezer/highlight';

const languages = {
    php: () => import('@codemirror/lang-php').then((m) => m.php()),
    html: () => import('@codemirror/lang-html').then((m) => m.html()),
    css: () => import('@codemirror/lang-css').then((m) => m.css()),
    javascript: () => import('@codemirror/lang-javascript').then((m) => m.javascript({ typescript: true, jsx: true })),
    json: () => import('@codemirror/lang-json').then((m) => m.json()),
    xml: () => import('@codemirror/lang-xml').then((m) => m.xml()),
    yaml: () => import('@codemirror/lang-yaml').then((m) => m.yaml()),
    markdown: () => import('@codemirror/lang-markdown').then((m) => m.markdown()),
    sql: () => import('@codemirror/lang-sql').then((m) => m.sql()),
};

// Syntax colours are CSS variables (--hl-*, light and dark sets in app.css).
const highlight = HighlightStyle.define([
    { tag: [t.keyword, t.modifier, t.controlKeyword, t.operatorKeyword, t.definitionKeyword], color: 'var(--hl-keyword)' },
    { tag: [t.string, t.special(t.string), t.regexp], color: 'var(--hl-string)' },
    { tag: [t.comment, t.docComment], color: 'var(--hl-comment)', fontStyle: 'italic' },
    { tag: [t.number, t.bool, t.null, t.atom], color: 'var(--hl-number)' },
    { tag: [t.function(t.variableName), t.function(t.propertyName)], color: 'var(--hl-function)' },
    { tag: [t.typeName, t.className, t.namespace], color: 'var(--hl-type)' },
    { tag: [t.tagName], color: 'var(--hl-tag)' },
    { tag: [t.attributeName, t.propertyName], color: 'var(--hl-property)' },
    { tag: [t.processingInstruction, t.meta], color: 'var(--hl-meta)' },
    { tag: [t.heading], color: 'var(--hl-keyword)', fontWeight: '600' },
    { tag: [t.link, t.url], color: 'var(--hl-function)', textDecoration: 'underline' },
    { tag: [t.invalid], color: 'var(--bad)' },
]);

// Colours come from the panel's tokens, so light and dark follow the system setting.
const theme = EditorView.theme({
    '&': { backgroundColor: 'var(--surface)', color: 'var(--text)', height: 'min(72vh, 900px)', fontSize: '13px' },
    '&.cm-focused': { outline: 'none' },
    '.cm-scroller': { overflow: 'auto' },
    '.cm-content': { fontFamily: 'var(--font-mono)', caretColor: 'var(--brand)' },
    '.cm-gutters': { backgroundColor: 'var(--surface-2)', color: 'var(--text-3)', borderRight: '1px solid var(--line)' },
    '.cm-activeLine': { backgroundColor: 'color-mix(in srgb, var(--brand-soft) 45%, transparent)' },
    '.cm-activeLineGutter': { backgroundColor: 'var(--surface-3)', color: 'var(--text)' },
    '&.cm-focused .cm-selectionBackground, .cm-selectionBackground, ::selection': { backgroundColor: 'color-mix(in srgb, var(--brand) 25%, transparent)' },
    '.cm-cursor': { borderLeftColor: 'var(--brand)' },
    '.cm-panels': { backgroundColor: 'var(--surface-2)', color: 'var(--text)', borderTop: '1px solid var(--line)' },
    '.cm-panel input, .cm-panel button': { fontSize: '13px' },
    '.cm-searchMatch': { backgroundColor: 'color-mix(in srgb, var(--warn) 30%, transparent)' },
    '.cm-tooltip': { backgroundColor: 'var(--surface)', border: '1px solid var(--line)' },
});

const form = document.querySelector('[data-editor-form]');
const textarea = form?.querySelector('textarea[data-editor]');
if (form && textarea) {
    const status = document.querySelector('[data-editor-status]');
    const shaInput = form.querySelector('input[name="sha256"]');
    const saveButton = form.querySelector('[data-editor-save]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    let saved = textarea.value;
    let saving = false;
    const language = new Compartment();

    const setStatus = (text, tone = 'muted') => {
        if (!status) return;
        status.textContent = text;
        status.className = `text-xs ${tone === 'ok' ? 'text-ok' : tone === 'bad' ? 'text-bad' : tone === 'warn' ? 'text-warn' : 'muted'}`;
    };
    const dirty = () => view.state.doc.toString() !== saved;

    const save = async () => {
        if (saving) return true;
        saving = true;
        saveButton?.setAttribute('disabled', '');
        setStatus('Saving…');
        const content = view.state.doc.toString();
        try {
            const body = new FormData(form);
            body.set('content', content);
            body.set('_method', 'PUT');
            const res = await fetch(form.action, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                setStatus(data.message || `Not saved: the server answered ${res.status}.`, 'bad');
                return true;
            }
            saved = content;
            shaInput.value = data.sha256;
            setStatus(`Saved at ${new Date().toLocaleTimeString()}`, 'ok');
        } catch {
            setStatus('Not saved: the connection was interrupted.', 'bad');
        } finally {
            saving = false;
            saveButton?.removeAttribute('disabled');
        }
        return true;
    };

    // The editor lives in a shadow root: there CodeMirror adds its styles as constructable
    // stylesheets, which the panel's strict Content-Security-Policy (style-src 'self') allows,
    // instead of a <style> element it would block. CSS variables still inherit, for the theme.
    const host = document.createElement('div');
    host.className = 'cm-host';
    textarea.after(host);
    const shadow = host.attachShadow({ mode: 'open' });
    const view = new EditorView({
        parent: shadow,
        root: shadow,
        state: EditorState.create({
            doc: textarea.value,
            extensions: [
                basicSetup,
                keymap.of([indentWithTab, { key: 'Mod-s', preventDefault: true, run: () => (save(), true) }]),
                language.of([]),
                theme,
                syntaxHighlighting(highlight),
                EditorView.updateListener.of((u) => {
                    if (u.docChanged && !saving) setStatus(dirty() ? 'Unsaved changes' : 'No changes', dirty() ? 'warn' : 'muted');
                }),
                EditorView.contentAttributes.of({ 'aria-label': textarea.getAttribute('aria-label') || 'File content' }),
            ],
        }),
    });
    textarea.hidden = true;
    textarea.removeAttribute('name');
    const load = languages[textarea.dataset.language];
    if (load) load().then((ext) => view.dispatch({ effects: language.reconfigure(ext) })).catch(() => {});

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        save();
    });
    window.addEventListener('beforeunload', (e) => {
        if (dirty()) e.preventDefault();
    });
    view.focus();
}
