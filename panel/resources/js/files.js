// File Manager behaviour: selection, dialogs, row menus, and chunked uploads with progress.
// Without this script the listing, navigation, editing and downloads still work, and a plain
// form uploads small files.
const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

const fm = $('[data-file-manager]');
const csrf = $('meta[name="csrf-token"]')?.content ?? '';

// ---- selection ---------------------------------------------------------------------------------
const boxes = () => $$('[data-select]', fm ?? document).filter((b) => !b.disabled);
const selected = () => boxes().filter((b) => b.checked).map((b) => b.value);
const bar = $('[data-selection-bar]');
const all = $('[data-select-all]');

function refreshSelection() {
    const paths = selected();
    if (bar) {
        bar.hidden = paths.length === 0;
        $('[data-selection-count]', bar).textContent = paths.length === 1 ? '1 selected' : `${paths.length} selected`;
        const dl = $('[data-selection-download]', bar);
        if (dl) dl.hidden = paths.length !== 1;
    }
    boxes().forEach((b) => b.closest('tr')?.classList.toggle('is-selected', b.checked));
    if (all) {
        all.checked = paths.length > 0 && paths.length === boxes().length;
        all.indeterminate = paths.length > 0 && paths.length < boxes().length;
    }
}
fm?.addEventListener('change', (e) => {
    if (e.target.matches('[data-select-all]')) boxes().forEach((b) => (b.checked = e.target.checked));
    if (e.target.matches('[data-select], [data-select-all]')) refreshSelection();
});
$('[data-selection-clear]')?.addEventListener('click', () => {
    boxes().forEach((b) => (b.checked = false));
    refreshSelection();
});
$('[data-selection-download]')?.addEventListener('click', () => {
    const [path] = selected();
    if (!path) return;
    const url = new URL(window.location.href);
    url.pathname = url.pathname.replace(/\/files\/?$/, '/files/download');
    url.search = new URLSearchParams({ area: fm.dataset.area, path }).toString();
    window.location.href = url.toString();
});
// The selection's delete form carries the selected paths.
$$('[data-selection-form]').forEach((form) => {
    form.addEventListener('submit', () => {
        $$('input[name="paths[]"]', form).forEach((i) => i.remove());
        selected().forEach((p) => form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'paths[]', value: p })));
    }, true);
});

// ---- dialogs and menus -------------------------------------------------------------------------
document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-dialog-open]');
    if (opener) {
        const dialog = $(opener.dataset.dialogOpen);
        if (!dialog) return;
        const form = $('form', dialog);
        const holder = $('[data-dialog-paths]', dialog);
        if (holder) holder.replaceChildren();
        let count = 0;
        const addPath = (p) => {
            holder?.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'paths[]', value: p }));
            count++;
        };
        if (opener.dataset.dialogSelection !== undefined) selected().forEach(addPath);
        if (opener.dataset.dialogValues) {
            const values = JSON.parse(opener.dataset.dialogValues);
            Object.entries(values).forEach(([name, value]) => {
                if (name === 'paths[]') addPath(value);
                else {
                    const input = form?.elements.namedItem(name);
                    if (input) input.value = value;
                }
            });
        }
        const summary = $('[data-dialog-summary]', dialog);
        if (summary) summary.textContent = count === 1 ? '1 item selected.' : `${count} items selected.`;
        opener.closest('details.menu')?.removeAttribute('open');
        dialog.showModal();
        const first = $('input:not([type=hidden]):not([type=checkbox])', dialog);
        if (first) {
            first.focus();
            const dot = first.value.lastIndexOf('.');
            first.setSelectionRange(0, first.name === 'name' && dot > 0 ? dot : first.value.length);
        }
        return;
    }
    if (e.target.closest('[data-dialog-close]')) {
        e.target.closest('dialog')?.close();
        return;
    }
    // A click outside an open row menu closes it.
    $$('details.menu[open]').forEach((m) => {
        if (!m.contains(e.target)) m.removeAttribute('open');
    });
});
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') $$('details.menu[open]').forEach((m) => m.removeAttribute('open'));
});
// A row menu opens upwards when there is no room below it; only one is open at a time.
$$('details.menu').forEach((menu) => {
    menu.addEventListener('toggle', () => {
        if (!menu.open) return;
        $$('details.menu[open]').forEach((m) => m !== menu && m.removeAttribute('open'));
        menu.classList.remove('menu-up');
        const list = $('.menu-list', menu);
        if (list && list.getBoundingClientRect().bottom > window.innerHeight - 8) menu.classList.add('menu-up');
    });
});

// ---- uploads -------------------------------------------------------------------------------------
const list = $('[data-upload-list]');
const human = (b) => (b >= 1073741824 ? `${(b / 1073741824).toFixed(1)} GB` : b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.ceil(b / 1024)} KB`);

function post(url, body, headers = {}) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json', ...headers }, body });
}

// XMLHttpRequest reports upload progress (fetch does not).
function sendChunk(url, blob, onProgress) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('Content-Type', 'application/octet-stream');
        xhr.upload.onprogress = (e) => onProgress(e.loaded);
        xhr.onload = () => {
            let data = {};
            try {
                data = JSON.parse(xhr.responseText);
            } catch {
                /* not JSON */
            }
            if (xhr.status >= 200 && xhr.status < 300) resolve(data);
            else reject(new Error(data.message || `the server answered ${xhr.status}`));
        };
        xhr.onerror = () => reject(new Error('the connection was interrupted'));
        xhr.send(blob);
    });
}

function row(name, size) {
    const item = document.createElement('div');
    item.className = 'upload-item';
    const label = document.createElement('span');
    label.className = 'min-w-0 truncate';
    label.textContent = name;
    const status = document.createElement('span');
    status.className = 'text-xs muted';
    status.textContent = `waiting · ${human(size)}`;
    const bar = document.createElement('progress');
    bar.className = 'progress';
    bar.max = Math.max(size, 1);
    bar.value = 0;
    item.append(label, status, bar);
    list.append(item);
    return { item, status, bar };
}

async function upload(file, name, ui) {
    const max = Number(fm.dataset.max);
    if (file.size > max) throw new Error(`larger than the ${human(max)} allowed`);
    const form = new FormData();
    Object.entries({ area: fm.dataset.area, dir: fm.dataset.dir, name, size: String(file.size) }).forEach(([k, v]) => form.append(k, v));
    const startRes = await post(fm.dataset.uploadUrl, form);
    const start = await startRes.json().catch(() => ({}));
    if (!startRes.ok) throw new Error(start.message || 'the upload could not start');
    const base = `${fm.dataset.uploadBase}/${start.upload}`;
    const chunk = start.chunk_bytes || Number(fm.dataset.chunk);
    let offset = 0;
    ui.status.textContent = `uploading · 0 of ${human(file.size)}`;
    while (offset < file.size) {
        const end = Math.min(offset + chunk, file.size);
        let attempt = 0;
        for (;;) {
            try {
                const r = await sendChunk(`${base}?offset=${offset}`, file.slice(offset, end), (loaded) => {
                    ui.bar.value = offset + loaded;
                    ui.status.textContent = `uploading · ${human(offset + loaded)} of ${human(file.size)}`;
                });
                offset = r.received;
                break;
            } catch (err) {
                if (++attempt >= 3) {
                    await fetch(base, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' } }).catch(() => {});
                    throw err;
                }
                await new Promise((r) => setTimeout(r, 1000 * attempt));
            }
        }
    }
    ui.status.textContent = 'saving on the server…';
    const finish = await post(`${base}/finish`);
    const done = await finish.json().catch(() => ({}));
    if (!finish.ok) throw new Error(done.message || 'the file could not be saved');
    return done;
}

async function uploadAll(files) {
    if (!fm || fm.dataset.readonly !== undefined || files.length === 0) return;
    list.hidden = false;
    let ok = 0;
    const rows = files.map(({ file, name }) => ({ file, name, ui: row(name, file.size) }));
    for (const { file, name, ui } of rows) {
        try {
            await upload(file, name, ui);
            ui.bar.value = ui.bar.max;
            ui.status.textContent = 'uploaded';
            ui.status.className = 'text-xs text-ok';
            ok++;
        } catch (err) {
            ui.status.textContent = err.message;
            ui.status.className = 'text-xs text-bad';
        }
    }
    if (ok === rows.length) setTimeout(() => window.location.reload(), 600);
    else {
        const again = document.createElement('button');
        again.type = 'button';
        again.className = 'btn btn-secondary btn-sm justify-self-start';
        again.textContent = 'Refresh the folder';
        again.addEventListener('click', () => window.location.reload());
        list.append(again);
    }
}

$$('[data-upload-input]').forEach((input) => {
    input.addEventListener('change', () => {
        uploadAll([...input.files].map((file) => ({ file, name: file.webkitRelativePath || file.name })));
        input.value = '';
    });
});

if (fm && fm.dataset.readonly === undefined) {
    let depth = 0;
    fm.addEventListener('dragenter', (e) => {
        if (![...(e.dataTransfer?.types ?? [])].includes('Files')) return;
        e.preventDefault();
        depth++;
        fm.classList.add('is-dropping');
    });
    fm.addEventListener('dragover', (e) => {
        if ([...(e.dataTransfer?.types ?? [])].includes('Files')) e.preventDefault();
    });
    fm.addEventListener('dragleave', () => {
        if (--depth <= 0) {
            depth = 0;
            fm.classList.remove('is-dropping');
        }
    });
    fm.addEventListener('drop', (e) => {
        e.preventDefault();
        depth = 0;
        fm.classList.remove('is-dropping');
        uploadAll([...(e.dataTransfer?.files ?? [])].map((file) => ({ file, name: file.name })));
    });
}
