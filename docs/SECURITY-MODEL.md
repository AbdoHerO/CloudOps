# CloudOps security model

How CloudOps keeps websites, customers, credentials and the server apart, as implemented. Each
property names where it is enforced and what tests it. Details: [FILE-MANAGER.md](FILE-MANAGER.md),
[MULTI-DOMAIN.md](MULTI-DOMAIN.md), [HOSTING-PLATFORM.md](HOSTING-PLATFORM.md),
[02-architecture.md](02-architecture.md), [PANEL-ACCESS.md](PANEL-ACCESS.md).

```
Browser ── Cloudflare (proxy, Access) ── Nginx ── panel (Laravel, user cloudops, never root)
                                                    │  /run/cloudops/agent.sock (root:cloudops 0660)
                                                    │  typed operations from a finite catalogue
                                                    ▼
                                    agent (Go, root, Unix socket only, never TCP)
                                    ├─ files helper, run as the website's own Linux user
                                    ├─ Nginx sites, PHP-FPM pools, MySQL, systemd units it owns
                                    └─ Cloudflare API (Origin CA, zone-only DNS tokens)
```

## The root boundary

- **One privileged process, a closed list of operations.** The Go agent is the only root
  component. It serves exactly the operations in `contracts/catalogue.json` that it implements.
  There is no generic command, shell, SQL or path operation, and a list of names is never
  offered (`shell.*`, `exec`, `firewall.*`, `sql.*`, `nginx.conf.*`...). A test enforces both
  directions.
- **Validated both ways.** Every request is checked against the operation's JSON Schema before
  the handler runs, and every result after: a result that breaks its contract is not sent.
- **Unix socket only.** `/run/cloudops/agent.sock`, root:cloudops, 0660. The caller is
  identified by `SO_PEERCRED`: the panel user gets the panel role, uid 0 the root role. The agent
  never listens on TCP.
- **Ownership contract.** The agent writes only inside CloudOps' namespace
  (`contracts/ownership.json`: `/srv/cloudops`, `/etc/cloudops`, `/var/lib/cloudops`, its own
  units and Nginx include). Paths are checked lexically and again after resolving symlinks in
  the parent. It refuses CloudForge's paths, Docker, `/etc/nginx` sites it does not own, the
  host firewall and packages.
- **Audit.** Every agent call is recorded in `/var/log/cloudops/agent-audit.log` with its caller
  and outcome. Secret parameters are masked.

## Application isolation

Each website has:

- its own Linux user `co-<slug>`;
- its own directory `/srv/cloudops/apps/<slug>`;
- its own PHP-FPM pool and socket;
- its own MySQL database and user (`co_<slug>`, privileges on that database only);
- its own logs, releases and deployment state.

Composer, npm, artisan and the File Manager run **as the website's user**, never as root. One
website's processes cannot read another's files, socket or database. Deployments never run
`chmod 777` and never regenerate `APP_KEY`; migrations are never rolled back automatically.

## Filesystem sandbox (File Manager)

- **Explicit operations only.** There are 15 `filesystem.*` operations, each run by
  `cloudops-agent files-helper` as `co-<slug>` inside one area of one website: Website files,
  Live release, Storage, or Logs (read-only).
- **Path resolution.** `openat2(RESOLVE_BENEATH | NO_SYMLINKS | NO_MAGICLINKS | NO_XDEV)`. Under
  systemd's `RestrictSUIDSGID`, it falls back to an equivalent component-by-component walk with
  `O_NOFOLLOW` and a device check. `..`, absolute paths, symlinks (even the last component),
  `/proc` magic links and other filesystems are refused.
- **Symlinks** are shown and never followed.
- **Protected files** are never read, written, downloaded, moved or deleted: `.env*` (except the
  examples), private keys and credential files.
- **Writes never truncate:** a temporary file is renamed over the target.
- **Transfers.** Uploads and downloads pass through a 0700 transfer folder. A transfer file must
  be a regular, caller-owned file with a single link, opened `O_NOFOLLOW`, and named by a random
  32-hex id.
- Tests: `agent/internal/files` (traversal, symlink escapes, hard links, protected files, limits),
  server suite `files`, panel `FileManagerTest`.

## Archive security

- **The panel inspects a ZIP before anything is created** (`ZipInspector`). Unsafe names, `..`
  and absolute members, and files that are not ZIPs are refused.
- **The agent checks the whole archive before extracting:**
  - zip-slip, absolute and duplicate members are refused;
  - symlinks, devices, protected files and OS metadata are skipped (a `.env` in an upload never
    lands);
  - more than 20,000 entries, more than 2 GiB expanded, or a ratio over 1000× is refused;
  - declared sizes are never trusted.
- **All or nothing:** extraction goes through a staging folder.
- Tests: `files_linux_test.go` (zip bombs, lying sizes, zip-slip), panel `ImportTest`, server
  suite `import`.

## Hosting accounts (people isolation)

- **Ownership.** Websites and managed domains belong to hosting accounts. People are members with
  a role: owner, developer or viewer. Platform administrators run the server.
- **One fail-closed boundary.** The `AuthorizeWebsite` middleware sits on every route about a
  website, domain, deployment or job:
  - outside the user's accounts the answer is **404**;
  - a role that does not allow the route gets **403**;
  - a route missing from its ability map is refused.
- **Scoped everywhere else:** lists, the activity feed, the audit log, the HTTPS page and the
  running-jobs counter are scoped to the user's accounts. Uploads stay bound to the user and
  website that started them.
- Tests: `IsolationTest` sweeps every website and domain route:
  - as a member of another account: 404, and the agent is never called;
  - as a viewer: 403 on every change;
  - as a developer: 403 on deleting a website, database, backup or domain, on Cloudflare
    tokens and on administration. Removing an address or a record CloudOps made stays a
    developer's task.

## Domain isolation

- **Proven control.** A domain added by a member is **not verified**: it grants nothing and
  blocks nobody until its control is proven.
  - The proof is a Cloudflare token made for that zone only, which Cloudflare accepts. An
    administrator can also approve it.
  - Shared suffixes (`co.ma`, `github.io`...) and the domains the server already secures cannot
    be claimed.
  - The server's existing domains are adopted into the first account at install
    (`cloudops:domains:adopt`).
- **No address outside one's own domains.** A member can only give a website an address under a
  verified domain of its account. A name that belongs to someone else cannot be taken just
  because it is under no managed domain yet. Administrators keep full control.
- A verified managed domain belongs to one account. An address under it can only be given to a
  website of that account, on every path:
  - creating a website;
  - importing one;
  - the website's Domains tab;
  - the domain page.
- A hostname used by another website is refused without naming that website unless the user may
  see it. Agent conflicts reach members as "already in use", so nobody learns what else the
  server hosts.
- A domain cannot be added or verified over another account's domain or addresses. A website
  cannot be moved to another account while it has addresses under its domain.
- A domain page never names another account's website.
- Stopping an unverified domain never touches the server's certificates. The agent also refuses
  to drop a domain whose certificate a CloudOps site (the panel itself) uses.
- Tests: `ManagedDomainTest`, `IsolationTest`.

## Cloudflare credential separation

- **CloudOps never uses CloudForge's credentials and never creates a token.**
- **Origin CA token** (certificates): `/etc/cloudops/cloudflare-token`, root 0600, made by the
  owner.
- **DNS tokens, one per managed domain, restricted to that zone:**
  `/etc/cloudops/dns/<domain>.token`, root 0600, in a 0700 folder.
  - On connect, and again on every later use, the agent lists the zones the token reaches. It
    refuses the token unless that is exactly this domain. A token widened at Cloudflare later
    stops being used, and the panel says so.
  - The check covers zones only. Making the token from the "Edit zone DNS" template, for one
    specific zone, keeps it free of account-level permissions; the domain page gives those
    steps.
- **Token files are checked before use:** regular, root-owned, 0600, not a symlink.
- **DNS changes are limited to CloudOps' own records:** only records CloudOps created (comment
  `cloudops`) are changed or deleted; anyone else's record is shown, never touched.

## Secret protection

- **Never shown or logged.** No secret is printed, logged, committed or sent to the browser. The
  agent returns `.env` with secrets masked (`***`) and puts them back on save. Database passwords
  are generated on the server and never displayed. Webhook secrets are encrypted at rest and
  shown only on the server.
- **Cloudflare tokens:**
  - they travel once, from the form to the agent, as a secret parameter;
  - the panel never stores them, never logs them (operation names only), never flashes them back
    after an error (`dontFlash`), and keeps them out of job metadata;
  - the agent never returns them and never passes Cloudflare's messages on.
- **Logs stay plain:** the audit log keeps names only (a file path, a setting's key), never a
  value. A test edits secrets and checks they never appear.
- **Panel access:**
  - Cloudflare Access in front, verified by the panel, which fails closed;
  - password plus mandatory TOTP, rate limits, CSRF;
  - a strict CSP with no inline script or style;
  - `Secure`, `HttpOnly`, `SameSite=Strict` cookies.
- **Repository:** `scripts/secret-scan.sh` runs before every commit and in CI.

## Backup storage credentials and backup encryption

- **Credentials encrypted at rest.** The R2 Access Key ID and Secret Access Key are entered in
  Settings → Backup storage (administrators only) and stored with Laravel's encrypter. The key,
  `APP_KEY`, is in the panel's private `.env`, separate from the database.
- **Never shown back or leaked.**
  - The key is shown by its last four characters; the secret never.
  - Neither is in an API response, a log, an audit entry or a refused form's session.
  - Neither ever goes to the browser, the File Manager or a website.
- **Passed to the agent per call**, as secret parameters that are masked in its audit log. The
  agent never stores them and sends them only to an R2 endpoint (any other host is refused).
- **Replaced only after a real test.** New settings take effect only after a real test passes; a
  failure keeps the working ones; an empty field keeps the saved key.
- **Backups encrypted before they leave the server**, with age (X25519).
  - The agent needs only the public key to encrypt.
  - The private key is the owner's **recovery key**: shown once, kept by the owner, and stored
    encrypted in the panel to verify and bring back copies. Showing it again needs the password.
  - Without it, the copies cannot be read by anyone.
- **A new recovery key, never a lost one.**
  - The owner can make a new key with the password. It is shown once and put in use only after
    the owner confirms it is stored and the panel proves it through the bucket.
  - The previous key is kept, encrypted, so the copies made with it stay readable. It can be
    forgotten only when a fresh listing shows that no copy needs it.
  - Copies in R2 are never changed by this. Each copy names the public key it was encrypted to.
- **Deletes are exact.** Remote deletes name one backup's two objects. Nothing outside the
  configured folder is written or deleted. Disabling or disconnecting deletes nothing.

## Invitations, kept backups and suspension

- **Invitations:**
  - Only administrators make them.
  - The token is 32 random bytes; only its SHA-256 is stored.
  - It works once, expires within 1 to 7 days, and can be revoked.
  - Its code sits after `#` in the link, so it never reaches a server log.
  - On the public panel, only the address Cloudflare Access verified can accept it.
  - Accepting needs a 16-character password and a confirmed authenticator.
- **Kept backups are never adopted silently.** A new website cannot take the name of a deleted
  website whose backups are kept, on the server or in R2: they would appear as its own, and
  could hand over another account's data and `.env`. Only an administrator can reuse them,
  explicitly. Anyone else learns only that the name is in use.
- **Suspension** keeps every file and certificate. A suspended site answers 503 without reaching
  PHP, and deployments and workers are refused until it is resumed.
- **Restores keep working credentials.** The live database settings of `.env` survive a restore,
  and a restored website that fails its health check is rolled back to the safety backup.

## Recovery

- **Deployments** switch atomically and roll back automatically when the new release fails its
  health check.
- **Restores** verify checksums, take a safety backup first, and put it back if the restore
  fails.
- **Hostname and certificate changes** keep the previous Nginx site when `nginx -t` refuses the
  new one.

## Boundaries CloudOps keeps

- **Host firewall and Nginx installation:** CloudForge's. CloudOps reads and writes neither.
- **Cloudflare zones, registrars, the cloud security list:** the owner's.
- **Off-server backups:** in the owner's Cloudflare R2 bucket (D-23,
  [BACKUPS-OFF-SERVER.md](BACKUPS-OFF-SERVER.md)). CloudOps writes and deletes only under its
  folder, and never makes the bucket public.
