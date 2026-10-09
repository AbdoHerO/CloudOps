// Upload a website's ZIP: chunked, with progress; the panel then looks inside it and shows what
// it found (the review page). Without this script, the page explains how to use Git instead.
import { uploadFile, human } from './uploader.js';

const box = document.querySelector('[data-import]');
if (box) {
    const input = box.querySelector('[data-import-input]');
    const drop = box.querySelector('[data-drop]');
    const progress = box.querySelector('[data-import-progress]');
    const bar = box.querySelector('[data-import-bar]');
    const status = box.querySelector('[data-import-status]');
    const errorBox = box.querySelector('[data-import-error]');
    let busy = false;

    const start = async (file) => {
        if (busy || !file) return;
        errorBox.hidden = true;
        if (!file.name.toLowerCase().endsWith('.zip')) {
            errorBox.querySelector('[data-import-error-text]').textContent = 'Choose a .zip file of your website.';
            errorBox.hidden = false;
            return;
        }
        busy = true;
        drop.hidden = true;
        progress.hidden = false;
        box.querySelector('[data-import-name]').textContent = `${file.name} · ${human(file.size)}`;
        bar.max = Math.max(file.size, 1);
        try {
            const done = await uploadFile(file, {
                startUrl: box.dataset.uploadUrl,
                baseUrl: box.dataset.uploadBase,
                fields: { name: file.name },
                maxBytes: Number(box.dataset.max),
                onProgress: (bytes) => (bar.value = bytes),
                onStatus: (text) => (status.textContent = text === 'checking on the server…' ? 'looking inside the archive…' : text),
            });
            window.location.href = done.redirect;
        } catch (err) {
            errorBox.querySelector('[data-import-error-text]').textContent = `The upload did not work: ${err.message}.`;
            errorBox.hidden = false;
            drop.hidden = false;
            progress.hidden = true;
            busy = false;
        }
    };

    input.addEventListener('change', () => start(input.files[0]));
    ['dragenter', 'dragover'].forEach((t) => drop.addEventListener(t, (e) => {
        e.preventDefault();
        drop.classList.add('border-brand');
    }));
    drop.addEventListener('dragleave', () => drop.classList.remove('border-brand'));
    drop.addEventListener('drop', (e) => {
        e.preventDefault();
        drop.classList.remove('border-brand');
        start(e.dataTransfer?.files?.[0]);
    });
}

// Cancel on the review page: the uploaded archive is deleted.
document.querySelectorAll('[data-import-cancel]').forEach((button) => {
    button.addEventListener('click', async () => {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        await fetch(button.dataset.importCancel, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' } }).catch(() => {});
        window.location.href = button.closest('form')?.dataset.cancelTo || '/applications/import';
    });
});
