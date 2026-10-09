# File Manager

The File Manager lets the owner manage a website's files from the browser, with no FTP, SFTP or
SSH. It is the **Files** tab of every website. This document covers what it can do, how it is
kept safe, and how it is built.

## What it shows

| Area | Folder on the server | Use |
|---|---|---|
| **Website files** (`source`) | `/srv/cloudops/apps/<slug>/source` | The website's own files. A website imported from a ZIP is published from here (M6). The area is created by the first upload |
| **Live version** (`live`) | The release `current` points to | What visitors see now. A change applies at once, but the next deployment replaces it, and the panel says so |
| **Storage** (`storage`) | `/srv/cloudops/apps/<slug>/shared/storage` | Files kept across deployments: uploads and Laravel storage |
| **Logs** (`logs`) | `/srv/cloudops/apps/<slug>/logs` | Deployment logs, read-only |

**Actions available:**

- Browse with breadcrumbs. Sort by name, size or date, page through 200 entries at a time, and
  search names (case-insensitive, at most 200 results).
- Create a folder or an empty file.
- Upload files or a whole folder (button, or drag and drop), with progress.
- Rename, move, copy, compress to a ZIP, extract a ZIP, delete.
- Download a file, or a folder as a ZIP.
- Edit text files in the editor.

**Long operations run as hosting jobs** (Activity): copy, delete, compress and extract.

**The editor** is CodeMirror 6. It supports:

- Syntax highlighting for PHP, Blade, HTML, CSS, JS/TS, JSON, YAML, XML, Markdown and SQL.
- Line numbers, search and replace, Ctrl+S.
- A warning before leaving with unsaved changes.
- Files up to 2 MB; binary files are described instead of opened.
- A save is **refused if the file changed since it was opened** (a deployment, another window).
  The panel sends the SHA-256 the file was read with, and the agent compares it.

**Without JavaScript**, browsing, downloading, editing and a plain form upload (up to 10 MB per
file) still work.

## Security model

Every operation is an allowlisted agent operation (`filesystem.*`, catalogue phase 15). There
is no generic file or command access.

1. **Runs as the website's user, never root.** The agent validates the request and starts
   `cloudops-agent files-helper` with the website user's identity (`co-<slug>`). New files
   belong to that user, with no chown, no chmod 777 and no root-owned files in the website.
   Another website's folder (0750, another user) is out of reach even if a check were wrong. The
   helper refuses to run as root.
2. **Paths are confined to one area.**
   - The panel checks paths lexically: relative, no `..`, no control characters.
   - The helper checks them again, then resolves each one from the area's directory descriptor
     with `openat2(RESOLVE_BENEATH|RESOLVE_NO_SYMLINKS|RESOLVE_NO_MAGICLINKS|RESOLVE_NO_XDEV)`.
     A `..`, an absolute path, a symlink (even as the last component), a `/proc` magic link or a
     mount point never leads out.
   - The agent's systemd unit (`RestrictSUIDSGID=yes`) blocks `openat2`, because systemd cannot
     inspect its flags. In that case the helper resolves one component at a time with
     `openat(O_NOFOLLOW)`, enforcing the same rules: same errors, same filesystem. Every security
     test runs both ways.
   - Renames, deletions and creations use `*at()` calls on directory descriptors, never paths.
   - The website folder itself must be a real directory owned by the website user. The live area
     must be a release (`releases/<timestamp>`).
3. **Symlinks are shown, never followed.** Deleting a symlink removes the link, never its target.
   Copies and archives leave symlinks out.
4. **Protected files are never read, written, downloaded, renamed, moved, copied or deleted.**
   These are `.env` and `.env.*` (except `.env.example`, `.env.dist` and `.env.sample`), private
   keys (`*.pem`, `*.key`, `id_rsa`…), and credential files (`auth.json`, `.npmrc`,
   `.git-credentials`, `.netrc`, `.htpasswd`…).
   - They are listed with a lock. `.env` points to the Environment page, where settings are
     managed with secrets masked.
   - A delete that would remove one is refused as a whole, before anything is deleted.
   - Archives and folder downloads leave them out. Extraction skips them and says so.
5. **Writes never truncate.**
   - Uploads, saves and extracted files go to a temporary file in the same folder. It is renamed
     over the target only once complete.
   - An upload that is short of its announced size, or longer than the limit, leaves nothing
     behind.
   - Without "replace", an existing name is a conflict (`RENAME_NOREPLACE`).
6. **Extraction checks the whole archive first:**
   - It refuses an absolute path, a `..` member (zip-slip), an invalid name and duplicates.
   - It skips symlinks, devices, protected files and macOS/Windows metadata.
   - It refuses more than 20,000 entries, an expansion beyond 2 GiB, and a member over 10 MiB
     that expands more than 1000×.
   - It **never trusts the declared size**: each member is read one byte past its declared size
     and refused if longer.
   - Into a new folder it is all or nothing: a staging folder is renamed into place at the end.
     Into an existing folder, the files created so far are removed on failure.
7. **Large data never crosses the agent socket.**
   - Uploads and downloads pass through the transfer folder
     `/srv/cloudops/panel/shared/transfer`, which is 0700 and owned by the panel user.
   - The agent accepts the folder only if it belongs to the caller and nobody else can enter it.
   - It accepts a transfer file only if it is a regular file owned by the caller with a single
     link. The file is opened relative to the verified folder with `O_NOFOLLOW`, so a symlink or
     hard link swapped in is refused.
   - Names are random 32-hex identifiers, never a name the browser chose.
   - Downloads are created with `O_EXCL`, given to the panel user (0600), and renamed into place
     once complete.
8. **Downloads are attachments.** They are sent as `application/octet-stream` with `nosniff`, so
   a website's HTML or SVG is never rendered on the panel's origin (no stored XSS on the panel).
9. **Uploads belong to whoever started them.** Each upload session is tied to the user and the
   website that started it. A chunk must start exactly where the file ends, and a chunk beyond
   the announced size is refused.
10. **Audit.** The agent logs every operation with its parameters (paths, never contents). The
    panel's audit log records it under the person who asked.

## Limits

| Limit | Default | Where |
|---|---|---|
| Largest uploaded file | 1 GiB | agent `files_max_upload_mb`, panel `CLOUDOPS_FILES_MAX_UPLOAD_MB` (keep them equal) |
| Largest expansion of one archive | 2 GiB | agent `files_max_extract_mb` |
| Largest file in the editor | 2 MiB | built in |
| Entries per copy, archive or extract | 20,000 | built in (a delete may remove up to 500,000) |
| Bytes per copy or archive | 2 GiB | built in |
| Names read from one folder | 20,000 | built in (beyond, the listing says so: search instead) |
| Free space always kept | 512 MiB | built in: an upload, copy or extract that would leave less is refused |
| Upload chunk | 8 MiB | panel; the panel's PHP pool accepts 12 MiB bodies, its sites `client_max_body_size 12m`, and its requests may last 600 s |
| Abandoned transfers removed after | 6 hours | `cloudops:files-clean`, hourly |

## How it is built

- **Agent.**
  - `agent/internal/files` holds the helper: lexical checks, area roots, `openat2` and walk
    resolution, the operations, archives.
  - `agent/internal/ops/files.go` holds the handlers. They check that the website exists, look up
    its user, prepare the transfer, run the helper and relay its answer and error codes.
  - `agent/internal/ops/transfer_linux.go` handles the transfer folder.
  - The contracts are in `contracts/schemas/operations.schema.json` (`filesystem.*`).
- **Panel.**
  - `App\Http\Controllers\FileController` serves the pages, uploads, downloads and the editor's
    save.
  - `App\Files\Transfers` handles the transfer folder, and `App\Files\Areas` holds the area list
    and the lexical checks.
  - `App\Jobs\Hosting\FileOperation` runs copy, delete, compress and extract as jobs.
  - The front end is in `resources/js/files.js` and `resources/js/editor.js`.
  - **The editor runs in a shadow root.** There, CodeMirror adds its styles as constructable
    stylesheets, which the CSP allows. In the main document it would insert a `<style>` element
    that `style-src 'self'` blocks.

## Tests

- **`agent/internal/files`** (Linux, unprivileged; every security test also runs without
  `openat2`): traversal, symlink escapes, a symlinked website folder, protected files,
  all-or-nothing uploads, conflict detection, zip-slip, absolute members, lying sizes, zip bombs,
  extraction limits, archives and downloads without protected files.
- **`agent/internal/ops`**:
  - the handlers run the helper as the website user;
  - an unknown website never starts it;
  - the transfer folder refuses symlinks, hard links, an open folder and a path as id;
  - downloads are handed over or removed.
- **Panel**: `tests/Feature/FileManagerTest.php`:
  - listing, search, the editor's conflict-aware save (byte for byte), attachments, jobs;
  - chunked uploads with offsets and limits;
  - uploads tied to their user and website, and the no-JavaScript form.
- **Server suite `files`** (`agent/test/integration-files.sh`, 45 checks, on the CloudOps
  server):
  - real users, real permissions and real `openat2`;
  - symlinks and hard links planted by the website's own user, and a swapped transfer file;
  - protected files and hostile ZIP members;
  - a 64 MiB upload;
  - no root-owned file left in the website.
- **UI**: `tests/Feature/UiSnapshotTest.php` and `scripts/ui-snapshots.mjs` render and screenshot
  the File Manager and the editor under the panel's real CSP. The check fails on a script error,
  a CSP violation, horizontal overflow or an off-centre dialog.
