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
| Local backups | `/var/lib/cloudops/backups/<website>/<id>/` | root 0700, checksums |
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
key shown or imported, each copy and each retention removal.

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

- **From a backup on the server**: as before. **Restore** takes a safety backup first, and puts
  it back by itself if the restore fails.
- **From R2**, on the website's **Backups** page:
  - **Check**: downloads the copy, decrypts it and compares every checksum, writing nothing.
    This is the safe test of a backup.
  - **Bring back**: downloads, decrypts and checks the copy, then keeps it as a local backup.
    It then appears in the list above: **Restore** it as usual, with the safety backup first.
    Nothing live changes until you restore.

## If the server is lost

1. Install CloudOps on the new server (CloudForge, then `install-agent.sh` and
   `install-panel.sh`), and create the owner account in the browser.
2. **Settings → Backup storage**: enter the R2 settings, with the **same folder** as the old
   server (for example `cloudops/always-free-arm/`), and **Test and connect**. A new backup key
   is made: keep its recovery key too.
3. Under **Use a recovery key from before**, paste the **old** recovery key and tick *Replace the
   current key*.
4. Create each website again with the **same identifier** (and its database).
5. On its **Backups** page, the copies in R2 are listed: **Bring back** the newest, then
   **Restore** it.

Without CloudOps, a copy can still be read with the open-source `age` tool:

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

**Tests:**

- `agent/internal/remote` against an S3 fake.
- `agent/internal/ops/remote_linux_test.go`: the operations end to end, every result checked
  against its contract and for credentials.
- `panel/tests/Feature/BackupStorageTest.php`.
- `agent/test/integration-remote.sh`, the live check on the server with the saved settings:
  1. the connection test;
  2. a wrong secret refused;
  3. a real backup copied, listed, verified, brought back and restored into the disposable test
     website, then deleted from R2;
  4. a backup queued as the nightly one is, copied to R2 by the panel's worker, then deleted;
  5. the secret and the recovery key searched for in logs, the journal, the database and files.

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
| `backup.remote.test` | The real connection test above |
| `backup.remote.upload` | Encrypt and copy one local backup |
| `backup.remote.list` | The copies under the folder, complete or not, and the folder's usage |
| `backup.remote.verify` | Download, decrypt, check (nothing written) |
| `backup.remote.fetch` | Bring a copy back as a local backup (checked) |
| `backup.remote.delete` | Delete one copy's two objects (the website repeated as confirmation) |
