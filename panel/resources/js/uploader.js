// Chunked uploads to the panel (File Manager and website import): the file goes in chunks of a
// few MiB, each sent where the server's copy ends, retried on a network error, with progress.
// The server streams each chunk to its transfer folder and refuses anything out of order or
// beyond the announced size.

export const human = (b) =>
    b >= 1073741824 ? `${(b / 1073741824).toFixed(1)} GB` : b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.ceil(b / 1024))} KB`;

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

async function postJson(url, body) {
    const res = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' }, body });
    const data = await res.json().catch(() => ({}));
    return { res, data };
}

// XMLHttpRequest reports upload progress (fetch does not).
function sendChunk(url, blob, onProgress) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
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
            else reject(Object.assign(new Error(data.message || `the server answered ${xhr.status}`), { received: data.received }));
        };
        xhr.onerror = () => reject(new Error('the connection was interrupted'));
        xhr.send(blob);
    });
}

/**
 * Upload one file. startUrl answers {upload, chunk_bytes}; chunks go to `${baseUrl}/${upload}`
 * and the upload ends with `${baseUrl}/${upload}/finish`, whose JSON answer is returned.
 */
export async function uploadFile(file, { startUrl, baseUrl, fields = {}, maxBytes, onProgress = () => {}, onStatus = () => {} }) {
    if (maxBytes && file.size > maxBytes) throw new Error(`larger than the ${human(maxBytes)} allowed`);
    const form = new FormData();
    Object.entries({ ...fields, size: String(file.size) }).forEach(([k, v]) => form.append(k, v));
    const start = await postJson(startUrl, form);
    if (!start.res.ok) throw new Error(start.data.message || 'the upload could not start');
    const base = `${baseUrl}/${start.data.upload}`;
    const chunk = start.data.chunk_bytes;
    let offset = 0;
    onStatus(`uploading · 0 of ${human(file.size)}`);
    while (offset < file.size) {
        const end = Math.min(offset + chunk, file.size);
        for (let attempt = 1; ; attempt++) {
            try {
                const r = await sendChunk(`${base}?offset=${offset}`, file.slice(offset, end), (loaded) => {
                    onProgress(offset + loaded);
                    onStatus(`uploading · ${human(offset + loaded)} of ${human(file.size)}`);
                });
                offset = r.received;
                break;
            } catch (err) {
                // The server says where its copy ends: resume from there.
                if (typeof err.received === 'number') offset = err.received;
                if (attempt >= 3) {
                    await fetch(base, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' } }).catch(() => {});
                    throw err;
                }
                await new Promise((r) => setTimeout(r, 1000 * attempt));
            }
        }
    }
    onStatus('checking on the server…');
    const finish = await postJson(`${base}/finish`);
    if (!finish.res.ok) throw new Error(finish.data.message || 'the file could not be saved');
    return finish.data;
}
