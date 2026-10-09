# Off-server backups — Cloudflare R2 (D-23)

Every backup CloudOps takes on the server can also be **encrypted on the server and copied to
your private Cloudflare R2 bucket**. If the server is lost, the websites can be restored from
there. Local backups keep working as before; off-server copies are added on top.

## What is stored where

| What | Where | Protection |
|---|---|---|
| R2 Account ID, endpoint, bucket, region, folder | Panel database (`backup_storage`) | Not secret |
| **Access Key ID and Secret Access Key** (the R2 API token's S3 credentials) | Panel database | **Encrypted at rest** with Laravel's encrypter (AES-256-CBC + HMAC). The key, `APP_KEY`, is in the panel's private `.env` (`/srv/cloudops/panel/shared/.env`, cloudops 0600), not in the database |
| **Recovery key** (the private half of the backup encryption key, age X25519) | Panel database, and **your own copy** | Encrypted at rest like the secret. Shown to you once to keep |
| Public half of the backup key (`age1…`) | Panel database | Public: it can only encrypt |
| Local backups: the database, `.env` and `storage/`, and for a website published from uploaded files, those files (`source.tar.gz`) | `/var/lib/cloudops/backups/<website>/<id>/` | root 0700, checksums |
| Off-server copies | `<bucket>/<folder>backups/<website>/<id>.tar.age` and `<id>.json` | Encrypted **before** they leave the server; bucket private |

**How the credentials are handled:**

- They never leave the panel except to go to the agent, for one call at a time. They are
  *secret parameters*: the agent masks them in its audit log, never stores them and never
  returns them.
- They are never shown again after saving. The key is shown by its last four characters only,
  never in API responses, logs or audit entries, and never sent to the browser.
- The agent sends them only to an R2 endpoint (`https://<32 hex>.r2.cloudflarestorage.com`, or
  the EU or FedRAMP endpoint); any other endpoint is refused.
- Website users, the File Manager and the websites' runtime never see them.

## Setting up (the owner, once)

You need, from Cloudflare:

- the **Account ID** (R2 → Overview, on the right);
- the bucket name (`cloudops-backups`);
- an **R2 API token** with **Object Read & Write** on that bucket only. When it is created,
  Cloudflare shows its **Access Key ID** and **Secret Access Key** once.

In CloudOps, signed in as the administrator:

1. **Settings → Backup storage.**
2. Fill in **Account ID**, **Bucket** (`cloudops-backups`), **Region** (`auto`) and
   **Folder in the bucket** (pre-filled `cloudops/<server name>/`), plus the **Access Key ID**
   and the **Secret Access Key**.
3. **Test connection** (optional): a real test against the bucket.
   - A 64 KiB random object is written under the folder's `.connection-test/`, read back and
     compared by SHA-256, found in a listing, deleted, and confirmed gone.
   - Nothing is saved.
4. **Test and connect**: the same test, then the settings are saved, and the **recovery key** is
   shown once.
5. Copy the recovery key into your password manager. Tick *I stored the recovery key…* and
   press **Done: turn off-server copies on**.

From then on, every backup (nightly at 03:30, and every **Back up now**) is copied after it is
taken. The website's **Backups** page shows *In R2* next to each copied backup.

## Changing, rotating, disabling

- **Change a setting** (folder, bucket…): edit the field, then **Test and save**. Leave the key
  fields empty: the saved key is kept, never overwritten with an empty value.
- **Rotate the credentials:**
  1. Create a new R2 API token in Cloudflare.
  2. In CloudOps, open **Replace the key or the secret** and paste the new Access Key ID and
     Secret Access Key.
  3. **Test and save**. The new key is tested against the bucket first. If the test fails,
     nothing changes and the working key stays.
  4. Revoke the old token in Cloudflare.

  Backups already in R2 stay readable: they are encrypted with the backup key, not with the
  access key.
- **Turn off-server copies off / on**: the button on the same page. Turning them off copies
  nothing more; it never deletes anything in R2.
- **Disconnect**:
  - erases the access key and the secret from CloudOps;
  - keeps the recovery key, so the remote copies stay readable;
  - deletes nothing in R2.

  Revoke the token in Cloudflare if it is no longer needed.
- **Retention**: the newest *N* complete copies per website are kept (default 14, at least 1).
  - Older ones are deleted after each new copy, one by one, by exact name, and only under the
    configured folder. Nothing is deleted when the listing fails.
  - Copies are never deleted to stay within a free allowance.

Every change is in the **audit log** (Activity → Audit log), in plain words, never with a value:
connected, key replaced, secret replaced, test refused, copies on or off, disconnected, recovery
key shown, made, put in use, discarded, taken back or forgotten, each copy and each retention
removal.

## Making a new recovery key

For when the recovery key may have been seen by someone else, or simply to change it.

**Before you start:** keep your copy of the current recovery key. The copies already in R2 were
made with it and open only with it, until the retention removes them (14 days at the default
retention of 14 daily copies).

1. **Settings → Backup storage → Recovery key → Make a new recovery key.** Enter your password.
2. The new key is shown **once**, on a page the browser does not keep. Store it in your password
   manager, next to the current one.
   - Nothing changes yet: copies are still encrypted to the current key.
   - The key waits, encrypted, as *A new recovery key waits* on the Settings page.
   - It is never shown again: if you did not store it, **Discard it** and make another.
3. Tick *I stored the new recovery key…* and press **Prove it and put it in use**. CloudOps first:
   - checks the new key and the current key: each private half must give its public half;
   - proves the new key through your bucket: a test object is encrypted to it, written, read
     back, decrypted with it and compared;
   - lists every copy in R2 and notes which key each one needs.
4. Then, in one database transaction:
   - the current key is kept as a **previous key**, encrypted like the current one;
   - the new key becomes current;
   - both are read back from the database and checked again before the transaction is
     committed.

   If any step fails, nothing changes: the current key stays in use and the new one keeps
   waiting.
5. From then on, new copies are encrypted to the new key. The page lists each previous key with
   the number of copies that still need it.

**Nothing in R2 is changed.** No copy is re-encrypted, moved or deleted. Each copy's metadata
names the public key it was encrypted to, so CloudOps always uses the right key to check or bring
back a copy. The website's **Backups** page shows it in the *Opens with* column: *Current key*,
*Previous key …xxxxxxxx*, or *Unknown key …xxxxxxxx* (a key CloudOps does not have).

**Forgetting a previous key.** Once the retention has removed every copy made with a previous
key, the page shows *no copy needs it* and offers **Forget it** (with your password). CloudOps
lists the bucket again first. It refuses when:

- any copy still names that key;
- a copy cannot be read to tell which key it needs, such as an incomplete upload;
- the listing fails.

You can also keep a previous key indefinitely: it does no harm.

Copies of a website deleted from CloudOps stay in R2: deleting a website never deletes its
off-server copies. They count too. **Settings → Kept backups** lists them by former website,
checks them, and deletes them (one, or all with the website's name typed).

**Showing the keys again.** *Show the recovery key* (with your password) shows the current key
and every previous key kept. A new key waiting for confirmation is never shown again.

## Status

| State | Meaning |
|---|---|
| Not configured | No bucket or no key saved |
| Configured, not tested | Saved, but not yet proven by a test |
| Connected | The saved settings passed a real test |
| Operational | And a backup was copied since |
| Needs attention | The last test or copy failed (the message says why; local backups are not affected) |
| Disabled | Copies are off |

The dashboard's *Needs attention* list tells the administrator when backups are local only, when
copies fail, and when usage passes a warning level.

## Restoring

- **From a backup on the server**: **Restore** takes a safety backup first. It keeps the live
  database settings of `.env`, then checks that the restored website answers. If the restore
  fails, or that check does, it puts the safety backup back by itself. A website published from
  uploaded files gets its files back too, and the panel publishes them.
- **From R2**, on the website's **Backups** page:
  - **Check**: downloads the copy, decrypts it and compares every checksum, writing nothing.
    This is the safe test of a backup.
  - **Bring back**: downloads, decrypts and checks the copy, then keeps it as a local backup.
    It then appears in the list above: **Restore** it as usual, with the safety backup first.
    Nothing live changes until you restore.

**Websites that were deleted.** Deleting a website with its backups kept takes a final backup
first (copied to R2 too). Those backups, and any R2 copies of websites that no longer exist, are
on **Settings → Kept backups**. To bring such a website back, an administrator creates it again
with the same identifier and ticks *Reuse the kept backups*; they then appear on its Backups
page. Without that tick the name is refused, so a new website never sees another website's
backups by accident.

## Recovery procedure

Each copy opens with the key it was made with. After a new recovery key, the copies made before
it need the previous key, and the copies made after it need the new one.

**On the same server** (CloudOps still has every key):

1. The website's **Backups** page lists the copies in R2, with the key each one opens with.
2. **Check** a copy first if you like: it is downloaded, decrypted and every checksum is
   compared, writing nothing.
3. **Bring back** the copy you want. CloudOps picks the right key by itself.
4. **Restore** it from the local list. A safety backup of the current state is taken first, and
   put back automatically if the restore fails.

**On a new server** (the old one is lost):

1. Install CloudOps, create the owner account, and connect the bucket in **Settings → Backup
   storage** with the **same folder** as before. CloudOps makes a new key for this server.
2. Under **Use a recovery key from before**, paste your **newest** recovery key and choose *Use
   it for new copies too*. The key made in step 1 is kept, not discarded.
3. Paste each **older** recovery key you still have, choosing *Keep it to read the copies made
   with it*.
4. Create each website again with the **same identifier** (and its database).
5. On its **Backups** page, every copy shows the key it opens with. A copy marked *Unknown key*
   needs a key you have not added yet: the fingerprint (`…xxxxxxxx`, the end of its public half)
   says which.
6. **Bring back** the newest copy, then **Restore** it.

## If the server is lost

Follow *On a new server* above:

1. Install CloudOps on the new server (CloudForge, then `install-agent.sh` and
   `install-panel.sh`).
2. Connect the bucket with the same folder (for example `cloudops/always-free-arm/`).
3. Take back your recovery keys, newest first.
4. Bring back and restore each website.

Without CloudOps, a copy can still be read with the open-source `age` tool. The `recipient`
in its `<id>.json` object says which key it needs:

```
age -d -i recovery-key.txt <id>.tar.age | tar -x
```

This gives `manifest.json`, `db.sql.gz` (a MySQL dump) and `shared.tar.gz` (the website's
`.env` and storage), with their SHA-256 in `manifest.json` and in the `<id>.json` object.

## If a key is lost

| Lost | Effect | What to do |
|---|---|---|
| The panel's `APP_KEY` (`.env`) | The saved R2 credentials and recovery key can no longer be decrypted | Enter the R2 credentials again, and import your copy of the recovery key |
| The R2 credentials | Copies stop | Create a new R2 API token and enter it (rotation above) |
| **Your copy of the recovery key** while the server still has it | Nothing yet | Show it again (Settings → Backup storage, with your password) and store it |
| The recovery key **may have been seen** by someone else | Anyone with it *and* your R2 credentials could read the copies | Make a new recovery key (above). The copies made before stay encrypted to the old key until the retention removes them; if the R2 credentials may have been seen too, replace them as well |
| **The recovery key everywhere** | **The copies in R2 cannot be read, by anyone** | Make new backups. The old copies are useless; delete them in R2 |

## Free tier and usage

R2's free allowance, as Cloudflare publishes it:

- 10 GB-month of storage;
- 1 million Class A requests (writes, lists) a month;
- 10 million Class B requests (reads) a month;
- egress is free.

The **Usage** card shows:

- **Stored under the folder**: measured by listing the folder (objects and bytes). Exact for
  CloudOps' folder; other data in the bucket is not counted.
- **Requests this month**: **estimates** of the requests CloudOps itself made (about 2–3 Class A
  and 1 Class B per copy, plus the listings). Not billing data.

Cloudflare's dashboard (R2 → Metrics, Billing) is authoritative: the S3 API does not report
account-wide usage or billing. The warning levels are set on the same page (default 8 GB, 800,000
Class A, 8 million Class B). A warning never deletes anything.

At about 20 MB per website backup and 14 copies kept, a few websites stay well inside 10 GB.

## Security properties (tested)

| Property | How |
|---|---|
| Credentials encrypted at rest, key separate | Laravel `encrypted` casts; `APP_KEY` in the private `.env`; tests read the raw database value |
| Never displayed, flashed, logged or audited | Hidden on the model. Refused forms keep no secret (`withInput` filters the secret fields, `dontFlash`). Agent secret parameters are masked. Tests search the activity log, the audit events, the backup runs and the session |
| New settings replace working ones only after a real test | `save` tests first; a failure changes nothing |
| An empty field keeps the saved key | Tested |
| Administrators only | `can:admin` on every Settings route; owners, developers and viewers get 403 (tested) |
| Copies encrypted before upload | age X25519; the uploaded data starts with `age-encryption.org/v1` and contains no plaintext (tested) |
| Incomplete uploads never count | Data first, checked by size, metadata last; listing marks data without matching metadata *incomplete* (tested) |
| Deletes are exact | Only `<folder>backups/<website>/<id>.{tar.age,json}`; ids and names validated (tested) |
| Checksums end to end | Each part's SHA-256 and the encrypted object's SHA-256, verified on check and bring-back (a corrupted copy is refused, tested) |
| Provider errors not passed on | Errors are mapped to plain messages; the agent never relays R2's text (tested) |
| Disabling or disconnecting deletes nothing remote | Tested |
| A new recovery key is proven before it is used | Both keys checked, the new one encrypted and decrypted through the bucket, then the switch in one transaction with both keys read back; any failure changes nothing (tested, including a rollback) |
| No key is discarded while a copy needs it | The previous key is kept, encrypted. Forgetting it is refused while a copy names it, while a copy cannot be read to tell, or when the listing fails. Taking a key back never discards the current one (tested) |
| Each copy opens with its own key | Copies name the public key they were encrypted to; copies made before and after a new key are both brought back and restored (tested in Go with real encryption, in the panel against the simulated server, and live with the drill) |
| A new key is shown once | Rendered directly, `Cache-Control: no-store`, never in the session or on the Settings page again; the password is required to make one (tested) |

**Tests:**

- `agent/internal/remote` against an S3 fake.
- `agent/internal/ops/remote_linux_test.go`: the operations end to end, every result checked
  against its contract and for credentials.
- `panel/tests/Feature/BackupStorageTest.php`, and `RecoveryKeyRotationTest.php` for a new
  recovery key, against the simulated server, whose copies open only with their own key.
- `agent/internal/remote/rotation_test.go`: copies made before and after a new key, with real
  age encryption; the key-checked connection test.
- `agent/test/integration-remote.sh`, the live check on the server with the saved settings:
  1. the connection test;
  2. a wrong secret refused;
  3. a real backup copied, listed, verified, brought back and restored into the disposable test
     website, then deleted from R2;
  4. a backup queued as the nightly one is, copied to R2 by the panel's worker, then deleted;
  5. the new-key drill, inside a database transaction that is always rolled back:
     - a new key is made, proven and put in use;
     - a copy is made with it;
     - the copy made before (previous key) and the one made after (new key) are both brought
       back and restored;
     - the saved keys are checked unchanged afterwards.
  6. the secret and the recovery key searched for in logs, the journal, the database and files.

### Live verification of a new recovery key (2026-10-09, 14:48 UTC)

The new-key drill passed against `cloudops-backups` (`remote` 32/32, agent 0.14.3):

- The copy made before a new key was brought back with the previous key and restored.
- The copy made after it was brought back with the new key and restored.
- The owner's saved key was unchanged afterwards: the drill runs in a transaction that is rolled
  back.

Details: [CLOUDOPS-SERVER-STATE.md](CLOUDOPS-SERVER-STATE.md), last section.

### Live verification (2026-10-09)

The owner entered the settings in the panel at 13:39 UTC. `remote` passed 27/27 against
`cloudops-backups`:

| Check (13:46–13:47 UTC, `run-server-suites.sh db remote`) | Result |
|---|---|
| Connection test: a 64 KiB object written, read back with a matching SHA-256, listed, deleted, gone | pass, 4 steps in 2.2 s |
| A deliberately wrong secret | refused ("the storage refused the credentials…"); the saved settings unchanged |
| A backup of the test website (database and files), copied encrypted | `cloudops/always-free-arm/backups/test-laravel/20261009T134654Z.tar.age`, 9 KiB, listed complete (data + metadata) |
| Downloaded, decrypted with the recovery key, every checksum compared | pass, nothing written |
| The local copy deleted, brought back from R2, restored into the test website | database yes, files yes, safety backup `20261009T134658Z` taken first |
| A backup queued as the nightly one is (`cloudops:backup`) | taken, then copied to R2 by the panel's worker, its SHA-256 recorded on the run, listed complete |
| Every copy made by the check | deleted from R2; the folder holds 0 objects afterwards |
| The secret and the recovery key | in no log, not in the journal, not in the database in clear, not in the panel's files; masked as `***` in the agent audit log |

## Agent operations (phase 21)

| Operation | Does |
|---|---|
| `backup.remote.key` | Make the backup key, or give the public half of a recovery key typed back |
| `backup.remote.test` | The real connection test above; with `recipient` and `identity` (a new recovery key), the test object is also encrypted and decrypted with it (step `decrypt`) |
| `backup.remote.upload` | Encrypt and copy one local backup |
| `backup.remote.list` | The copies under the folder, complete or not, each with the public key it is encrypted to (`recipient`), and the folder's usage |
| `backup.remote.verify` | Download, decrypt, check (nothing written) |
| `backup.remote.fetch` | Bring a copy back as a local backup (checked) |
| `backup.remote.delete` | Delete one copy's two objects (the website repeated as confirmation) |
