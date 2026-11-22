# CloudOps — Complete Reference Documentation

This is the reference documentation of **CloudOps**, a self-hosted hosting control panel. It
describes what the repository implements, written from the code: the Laravel panel (`panel/`),
the Go agent (`agent/`), the operation contracts (`contracts/`), the installers (`scripts/`) and
the server test suites (`agent/test/`). The design and operations documents in `docs/` were used
as guides, but **where a document disagrees with the code, this reference follows the code** and
the difference is listed in [Appendix A — Known discrepancies](#appendix-a--known-discrepancies-between-docs-and-code).

**Scope of this edition**

- Written from the working tree of branch **`no-cloudflare-access`**. That branch contains
  everything on `main` plus **direct mode** (a public panel without Cloudflare Access) and the
  optional **password-only sign-in**. Every feature that exists only on that branch is marked
  **[branch `no-cloudflare-access` only]**. Everything not marked exists on both branches.
- Agent version referenced by the docs and deployed servers: **0.17.0** (the binary carries the
  version given at build time, `-X main.version=…`; the source default is `0.1.0-dev`).
- Every section names the source files it was written from, so a reader can verify it.
- No secret value appears here (the repository contains none; tokens, keys and passwords are
  only ever described by where they live).

**Conventions**

- `<slug>`: a website's identifier (`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`, 3–26 characters).
- `<app>`: `/srv/cloudops/apps/<slug>`, a website's directory on the server.
- `<id>`: a release, deployment or backup id, a UTC timestamp `YYYYMMDDTHHMMSSZ` with an optional
  `-N` suffix (`^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`).
- "Website" and "application" mean the same thing (the panel says *website*, the agent and the
  database say *application*).
- "The panel" is the Laravel application running as the Linux user `cloudops`; "the agent" is
  the Go binary `/usr/local/sbin/cloudops-agent` running as root.

---

## Table of contents

1. [Overview](#1-overview)
2. [Architecture](#2-architecture)
3. [Installation, upgrade, uninstall, packaging and CI](#3-installation-upgrade-uninstall-packaging-and-ci)
4. [Access and authentication](#4-access-and-authentication)
5. [Panel features, page by page](#5-panel-features-page-by-page)
6. [Deployment pipeline](#6-deployment-pipeline)
7. [Agent operations (complete catalogue)](#7-agent-operations-complete-catalogue)
8. [Console commands](#8-console-commands)
9. [Configuration reference](#9-configuration-reference)
10. [Data model](#10-data-model)
11. [Security model and threat boundaries](#11-security-model-and-threat-boundaries)
12. [Operations runbook](#12-operations-runbook)
13. [Glossary](#13-glossary)
14. [MCP access for AI agents](#14-mcp-access-for-ai-agents)
- [Appendix A — Known discrepancies between docs and code](#appendix-a--known-discrepancies-between-docs-and-code)
- [Appendix B — Source map](#appendix-b--source-map)

---

## 1. Overview

Sources: `README.md`, `CLAUDE.md`, `docs/01-overview-and-scope.md`, `docs/HOSTING-PLATFORM.md`,
`agent/internal/apps/apps.go`, `agent/internal/ops/app.go`, `panel/app/Models/Application.php`.

### 1.1 Purpose

CloudOps is a hosting control panel for **one VPS**. From a browser it creates, deploys and
manages many websites — Laravel, plain PHP, static front ends, Next.js websites and generic
Node.js apps — with their domains, HTTPS certificates, MySQL databases, Git deployments,
environment variables, files, queue workers, scheduler, logs and backups, "like shared hosting",
alongside whatever else already runs on the server.

It is the **hosting layer** on top of **CloudForge**, the owner's separate infrastructure tool
(servers, firewall, OS packages, Nginx installation, Docker, Jenkins, Cloudflare zones).
CloudOps never modifies what CloudForge owns and never depends on CloudForge at runtime.

### 1.2 Components

| Component | What it is | Runs as | Where |
|---|---|---|---|
| **Panel** | Laravel 13 application on PHP 8.3: the only user interface, plus console (`artisan cloudops:*`) commands | Linux user `cloudops` (unprivileged) | `/srv/cloudops/panel` (`panel/` in the repository) |
| **Panel PHP-FPM** | The panel's own PHP-FPM master and pool | master root, pool `cloudops` | `cloudops-panel-fpm.service`, socket `/run/cloudops/panel/php-fpm.sock` |
| **Panel queue worker** | Runs deployments, backups, restores and hosting jobs one at a time | `cloudops` | `cloudops-panel-worker.service` |
| **Panel scheduler** | `artisan schedule:run` every minute (health checks, conflict scan, nightly backups, cleanup) | `cloudops` | `cloudops-panel-scheduler.timer` |
| **Agent** | Go binary: the only privileged component; serves a closed list of typed operations on a Unix socket | root | `/usr/local/sbin/cloudops-agent`, `cloudops-agent.service`, socket `/run/cloudops/agent.sock` |
| **Files helper** | The agent binary started as `cloudops-agent files-helper` **as the website's own user** for every File Manager operation and for publishing uploaded files | `co-<slug>` | same binary |
| **Certificate renewal** | Daily `cloudops-agent call tls.renew` | root (as a socket client) | `cloudops-tls-renew.timer` / `.service` |
| **Contracts** | The operation catalogue, the ownership contract, JSON Schemas of every request and result | — | `contracts/` (embedded in the agent at build time) |
| **Installers and tools** | Host bootstrap, agent and panel installers, MySQL account setup, uninstall, packaging, secret scan, read-only audit | root (owner, by hand) | `scripts/` |
| **Server test suites** | Integration and acceptance suites run on a real server | root | `agent/test/` |

Host software CloudOps relies on but does not install at runtime: native **Nginx** (owned by the
infrastructure layer), **MySQL 8.0**, **PHP 8.3** (CLI + FPM), **Composer 2**, **Node.js 24**
(installed by `scripts/bootstrap-host.sh`, reviewed and run by the owner; the agent never installs
packages).

### 1.3 Who it is for

- **The server owner / platform administrator** (`users.is_admin`): runs the server, every
  hosting account, managed domains, certificates, backup storage, invitations.
- **Hosting-account members** with a role in one or more hosting accounts:
  - **Owner**: everything in the account, deletions included;
  - **Developer**: deploy, files, environment, settings, domains, database, workers, logs,
    backups — no deletion of a website, database or backup;
  - **Viewer**: overview, deployments, domains, workers and backups, read-only.
- There is **no public sign-up**. People are created by the owner setup, by invitation, or on the
  server's terminal.

### 1.4 What it can host — website types

The type is chosen at creation (`app.create` parameter `type`; panel `Application::TYPES`). It
cannot be changed afterwards.

| Type (panel label) | Served by | Code source | Document root choices | What a deployment does | Database | Workers / scheduler |
|---|---|---|---|---|---|---|
| `laravel` (Laravel) | Its own PHP-FPM pool; Nginx passes **only `index.php`** to PHP | Git, or a ZIP (upload) | `public` (default) or `.` | clone/publish → check `public/index.php` (or `index.php`), `artisan`, `composer.json` → link `.env` and `storage/` → ensure `APP_KEY` → `composer install --no-dev` → `npm ci` + `npm run build` (if `package-lock.json`, build script, and assets enabled) → `artisan storage:link` → optional `artisan migrate --force` → `artisan optimize` → permissions → FastCGI health check of the new release → switch → restart workers → health check through Nginx → automatic revert on failure | Optional (`co_<slug>`) | Yes (0–4 queue workers, scheduler cron) |
| `php` (Plain PHP) | Its own PHP-FPM pool; **any existing `.php` file** under the document root (`try_files $uri =404`, no path info) | Git, or a ZIP | `.` (default) or `public` | clone/publish → check `index.php` (or `public/index.php`; a document root with `index.html` and no `index.php` is accepted as static) → link `storage/` → `composer install` when `composer.json` exists → optional npm build → permissions → FastCGI health check → switch → Nginx health check → revert on failure | Optional | No |
| `static` (Static site) | **Nginx only**; nothing ever reaches PHP (`.php` → 404); no PHP-FPM pool | Git, or a ZIP of built files | `.` (default), `public`, `dist`, `out`, `build` | clone/publish → check (`<root>/index.html`, or a `build` script in `package.json`) → link `.env` (read by the build only) → `npm ci` + `npm run build` when there is a build script (lockfile required) → `check_output` (`<root>/index.html` must exist) → permissions → switch → health check through Nginx → revert on failure | **None** (`db.create` refuses) | No |
| `nextjs` (Next.js) | Its own Node.js process (`next start`) as `co-<slug>` on `127.0.0.1`, two systemd slot units (blue-green), Nginx proxies | **Git only** | none (the process serves) | clone → check `package.json` (`next` dependency, `build` script) and `package-lock.json` → link `.env` → `npm ci` → `npm run build` → release kept private → start the inactive slot and health-check it on its own port → Nginx switches to it → health check through Nginx → stop the previous slot; on failure traffic returns to the previous slot (still running) | Optional | No (the process itself) |
| `node` (Node.js app) | Its own Node.js process (the project's `npm start`), same supervision as Next.js; must listen on `127.0.0.1:$PORT` | **Git only** | none | as Next.js, but checks a `start` script, runs `npm run build` only when a `build` script exists | Optional | No |

Common to every type: one Linux user and group `co-<slug>`, one directory `<app>`, 1–10
hostnames (the first is primary), release-based deployments with atomic switch and automatic
rollback, HTTPS when the hostname is under a managed domain, logs, local backups (optionally
copied to Cloudflare R2), suspension, File Manager.

Placeholders: until its first deployment, `current` points to the placeholder release
`releases/00000000T000000Z`. For `laravel`/`php` it holds an `index.php` that answers `/up` with
`ok` and states the PHP version and Linux user; for `static`/`nextjs`/`node` an `index.html` "not
published yet" page (`agent/internal/ops/app.go`).

### 1.5 Limits

| Limit | Value | Where enforced |
|---|---|---|
| Supported OS | Ubuntu 24.04 (prerequisite `os.supported`); installers also require **ARM64 / aarch64** | `agent/internal/ops/prerequisites.go`, `scripts/bootstrap-host.sh`, `scripts/install-agent.sh` (override `CLOUDOPS_ALLOW_ARCH`) |
| PHP versions | `8.3` only (schema enum `phpVersion`; `agent.json` `php_versions`) | `contracts/schemas/common.schema.json` |
| Node.js | major 24 (`nodeVersion`: `null` or `"24"`) | same |
| Websites per server | `max_applications`, default **20** (max 500) | `agent/internal/ops/hosting.go` |
| Queue workers | **0–4 per website**; `max_workers` across the server, default **12** (max 200) | `agent/internal/workers/workers.go`, `hosting.go` |
| Hostnames per website | **10** (agent and panel) | schema `maxItems`, `panel/app/Domains/Hostnames.php` |
| Managed domains | **20** per server | `agent/internal/ops/tls.go` (`MaxZones`) |
| Node.js memory per website | 256, **512** (default), 1024 or 2048 MB | `agent/internal/node/node.go` |
| Node.js port pairs | 42000–43999 (pairs on even bases, last pair 43998/43999) | `node.go` |
| PHP-FPM | 5 children per pool (`pm = ondemand`), all pools of a version share a 6 GiB `MemoryMax` | `agent/internal/phpfpm/phpfpm.go` |
| Releases kept | 5 per website (the live one and the previous one are never removed) | `agent/cmd/cloudops-agent/main.go` (`Keep: 5`), `deploy.go` |
| Deployment history | 30 records and logs per website | `deploy.go` (`KeepHistory`) |
| Free disk for a deployment | `deploy_min_free_mb`, default **2048 MB** | `deploy.go`, `config.go` |
| Local backups kept | **7** per website (+ a restore's safety backup) | `agent/internal/backup/backup.go` |
| Off-server copies kept | retention per website, default **14** (1–365) | `panel/app/Models/BackupStorage.php` |
| File Manager upload | 1 GiB per file (agent `files_max_upload_mb`, panel `CLOUDOPS_FILES_MAX_UPLOAD_MB`) | `agent/internal/files/files.go`, `panel/config/cloudops.php` |
| Archive expansion | 2 GiB (`files_max_extract_mb`), 20 000 entries, ratio 1000× for members over 10 MiB | `agent/internal/files` |
| Editor | files up to 2 MiB | same |
| Agent request size | 256 KiB per request line (`max_request_bytes`) | `agent/internal/config/config.go` |
| Concurrent agent requests | 16 (`max_connections`) | same |
| Invitations | valid 1–7 days | `panel/app/Models/Invitation.php` |

### 1.6 What is not built

From `CLAUDE.md` and the code: no organizations above hosting accounts, no emailed invitations
(the panel shows the link; it sends no email), no account owners managing their own members
(administrators do it), no per-domain Origin CA tokens, DNS management only for website address
records (A/AAAA/CNAME), no quotas, no custom cron jobs or deploy hooks, no Let's Encrypt issuance
(`cert.issue` with `method: lets_encrypt` answers `precondition_failed`), no Horizon, a single PHP
version, no multi-server support (the panel–agent interface is transport-agnostic for later).

### 1.7 Relationship with CloudForge (coexistence rules)

- CloudOps writes only paths and names it owns (`contracts/ownership.json`, §2.8); everything
  else is read-only to it.
- It never touches `/etc/nginx` except the single bridge file `/etc/nginx/conf.d/zz-cloudops.conf`,
  never the firewall, packages, Docker, Jenkins, `/opt/cloudforge`, `/var/lib/cloudforge`,
  Cloudflare zone settings, or DNS records it did not create.
- A hostname already served by a non-CloudOps Nginx configuration (CloudForge's or hand-written)
  is refused (`denied_resource`), never taken over.
- The agent publishes a read-only manifest, `/var/lib/cloudops/manifest.json`, describing what
  CloudOps runs (version, Nginx include and sites directory, required ports 80/443, PHP versions,
  applications with type, hostnames, status `created`/`deployed`) for CloudForge or a person
  (`agent/internal/manifest/manifest.go`).

---

## 2. Architecture

Sources: `docs/02-architecture.md`, `agent/README.md`, `agent/cmd/cloudops-agent/main.go`,
`agent/internal/server/server.go`, `agent/internal/audit/audit.go`, `agent/internal/config/config.go`,
`agent/internal/contracts/contracts.go`, `contracts/*`, `agent/internal/system/runner.go`,
`agent/internal/fsx`, `agent/internal/ownership`, `agent/internal/nginx/*.go`,
`agent/internal/phpfpm/phpfpm.go`, `agent/internal/node/node.go`, `agent/internal/workers/workers.go`,
`agent/internal/mysql/mysql.go`, `agent/internal/certs/*.go`, `agent/internal/cfdns/cfdns.go`,
`agent/internal/backup/backup.go`, `agent/internal/remote/remote.go`, `agent/packaging/*`,
`panel/app/Agent/*.php`, `scripts/install-*.sh`.

### 2.1 The big picture

```
Browser ──HTTPS──> Cloudflare (proxy; Access application in the default mode)
                     │
                     ▼
        Nginx (host, native; CloudOps adds sites only through /etc/nginx/conf.d/zz-cloudops.conf)
          ├─ _panel-public.conf   https://<panel hostname>  → panel PHP-FPM  (CLOUDOPS_PUBLIC=1)
          ├─ _panel.conf          127.0.0.1:8090            → panel PHP-FPM  (CLOUDOPS_LOOPBACK=1)
          ├─ <slug>.conf          each website: PHP-FPM pool / static files / proxy to Node.js slot
          ├─ _https-default.conf  port 443 for unknown names: handshake refused, 444
          └─ ~parked.conf         managed domains' apex and www no website serves: "coming soon"
                     │
        Panel (Laravel, user cloudops) ── JSON line ──> /run/cloudops/agent.sock (root:cloudops 0660)
                                                          │  SO_PEERCRED → role panel / root
                                                          │  catalogue allowlist + JSON Schemas
                                                          ▼
                                         cloudops-agent (Go, root, never TCP)
     ┌───────────────┬───────────────┬───────────────┬──────────────┬───────────────┬─────────────┐
  Linux users    /srv/cloudops/   PHP-FPM masters  Nginx sites    MySQL co_*     systemd units,  Cloudflare API
  co-<slug>      apps/<slug>      and pools        (nginx -t)     (cloudops_     cron.d,         (Origin CA,
                 (files helper                                    admin)         logrotate       zone-only DNS),
                  as co-<slug>)                                                                  R2 (S3 API)
```

- The **panel** never runs a privileged command. It contains no `exec`, `shell_exec`, `system`,
  `passthru`, `proc_open`, `popen`, `pcntl_exec` or backticks anywhere in `app/` (enforced by
  `panel/tests/Unit/ArchTest.php`). Every change to the server is one agent operation.
- The **agent** is the only privileged component. It serves only operations listed in the
  catalogue **and** implemented, validates every request and every result against JSON Schemas,
  runs only allowlisted binaries without a shell, writes only CloudOps-owned paths, and runs
  build commands and file operations as the website's own Linux user.

### 2.2 Wire protocol (panel ↔ agent)

Defined in `contracts/schemas/envelope.schema.json`; client `panel/app/Agent/AgentClient.php`;
server `agent/internal/server/server.go`.

- **One request per connection** on the Unix socket. The client writes one JSON object followed
  by a newline; the agent answers with one JSON object and a newline, then closes.
- **Request**: `{"v": 1, "id": "<1-64 of [A-Za-z0-9._:-]>", "op": "<dotted lower-case name>", "params": {…}}`.
  The panel generates ids `panel-<16 hex>`; the CLI `cli-<base36 time>`.
- **Response**: `{"v": 1, "id": "<request id or ->", "ok": true, "result": {…}}` or
  `{"v": 1, "id": …, "ok": false, "error": {"code": …, "message": …, "details": {…}?}}`.
  Messages never contain a secret, a stack trace or a raw command line (≤ 500 characters).
- The panel client: connect timeout `CLOUDOPS_AGENT_CONNECT_TIMEOUT` (5 s), read timeout
  `CLOUDOPS_AGENT_TIMEOUT` (1830 s, enough for `deploy.run`'s 1800 s), response cap 16 MiB, the
  response id must match (or be `-`). Failures become typed exceptions: `AgentUnavailable`
  (socket unreachable), `AgentTimeout`, `AgentProtocolError`, `AgentError` (with the agent's
  error code and message).
- Every panel call is recorded in the panel table `audit_events` (actor, operation, outcome: `ok`
  or the error code) by `App\Agent\Agent::run`.

**Error codes** (`envelope.schema.json` `errorCode`):

| Code | Meaning |
|---|---|
| `bad_request` | Not JSON, invalid envelope, empty request |
| `request_too_large` | Request line over `max_request_bytes` (256 KiB) |
| `unsupported_version` | `v` is not 1 |
| `unknown_operation` | Not in the catalogue, not implemented, no handler, or matches `never_offered` |
| `invalid_params` | Parameters fail the operation's schema or the agent's own re-validation |
| `unauthorized` | Caller uid is neither the panel user nor root (or peer credentials unavailable) |
| `forbidden` | The caller's role may not run the operation |
| `denied_resource` | The target is not CloudOps-owned (a path, user, database, hostname of another owner) |
| `not_found` | No such application, deployment, backup, record… |
| `conflict` | Already exists / already in use / already live |
| `precondition_failed` | A required state is missing (no database, not deployed, suspended, no token, capacity reached…) |
| `busy` | Another change of the same application (or another registry change) is running; or 16 concurrent requests |
| `timeout` | The request was not received within 10 s, or the operation exceeded its catalogue timeout |
| `operation_failed` | The operation ran and failed (message says what was kept or rolled back) |
| `internal` | Agent bug (panic, or a result that does not match its own schema — never sent) |

### 2.3 Request handling pipeline in the agent

`agent/internal/server/server.go`, in this exact order:

1. **Identity first.** Before reading a byte, the caller's uid/gid/pid are read with
   `SO_PEERCRED` (`agent/internal/peercred`). Two layers: the socket is `root:cloudops`, mode
   `0660` (only root and members of group `cloudops` can connect); then only **uid = panel user**
   (role `panel`) or **uid 0** when `root_allowed` (role `root`) are served. Anyone else:
   `unauthorized`.
2. **Bounded read**: one line, at most `max_request_bytes`, within `read_timeout_seconds` (10 s).
3. **Envelope**: protocol version, then the envelope schema.
4. **Allowlist**: the operation must be in `catalogue.json`, status `implemented`, have a handler,
   and not match a `never_offered` pattern. Otherwise `unknown_operation`.
5. **Role**: the catalogue entry's `roles` must include the caller's role (`forbidden`).
6. **Parameters**: validated against `<op>.params` (every object `additionalProperties: false`).
   Errors name locations and keywords, never values.
7. **Run** with the operation's `timeout_seconds` (context cancelled; `timeout` returned).
   Panics become `internal`.
8. **Result check**: the result is validated against `<op>.result`; a mismatch is an agent bug,
   answered `internal`, and nothing is sent.
9. **Audit**: one JSON line per request (including every refusal).

At most `max_connections` (16) requests run at once; beyond that the connection gets `busy`.
In-flight requests finish on `SIGTERM`/`SIGINT` before the agent exits.

### 2.4 The allowlist and the never-offered names

`contracts/catalogue.json` is "the complete, finite list of operations the CloudOps agent may ever
serve". 69 operations, all `implemented`, all callable by roles `panel` and `root` (§7). A test
enforces both directions (every implemented entry has a handler and every handler has an entry).

**Never offered** (refused even if someone added a handler): `shell.*`, `exec`, `exec.*`,
`command.*`, `run.*`, `bash`, `sudo`, `su`, `file.write`, `file.delete`, `path.*`, `docker.*`,
`container.*`, `jenkins.*`, `firewall.*`, `nftables.*`, `iptables.*`, `ufw.*`, `apt.*`,
`package.*`, `dpkg.*`, `nginx.conf.*`, `nginx.install`, `systemd.*`, `service.*`, `user.*`,
`sql.*`, `mysql.root.*`. There is no generic command operation and none may be added.

The contracts directory at the repository root is the single source of truth; the agent embeds an
exact copy in `agent/internal/contracts/data/` (a test fails if they differ; refresh with
`go test ./internal/contracts -run TestEmbeddedCopyMatchesRepository -update`). Each new operation
needs a catalogue entry, `<op>.params` and `<op>.result` schemas, the embedded-copy refresh and a
sample in `panel/tests/Unit/ContractTest.php` (`CLAUDE.md`).

### 2.5 Agent audit log and secret masking

`agent/internal/audit/audit.go`.

- File `/var/log/cloudops/agent-audit.log` (`audit_log`), created `0600` root, one JSON line per
  request: `time`, `request_id`, `caller` (`uid`, `gid`, `pid`, `user`, `role`), `op`, `params`,
  `outcome` (`ok`/`error`), `error_code`, `detail` (internal, secret-free), `duration_ms`.
- Rotated by the agent itself at 10 MiB, 5 files kept (`agent-audit.log.1` … `.5`).
- **Masking**: every parameter named in the operation's `secret_params` is replaced by `***`
  (also when nested); every other string is truncated to 200 characters. Secret parameters in the
  catalogue: `app.env.write.content`, `dns.zone.connect.token`, `backup.remote.key.identity`,
  `access_key_id`/`secret_access_key` on every `backup.remote.*` that takes them, and `identity`
  on `backup.remote.test`, `verify`, `fetch`.

### 2.6 Agent internals that enforce safety

| Package | Property |
|---|---|
| `internal/system` | No shell. A command is an absolute path from a fixed allowlist plus an argument array; clean environment; timeout kills the whole process group; output capped (1 MiB per stream by default). Allowlisted binaries (`ops.Binaries`): `/usr/bin/systemctl`, `/usr/bin/ss`, `/usr/bin/dpkg-query`, `/usr/sbin/nginx`, `/usr/bin/ssh-keygen`, `/usr/bin/git`, `/usr/bin/node`, `/usr/bin/chmod`, `/usr/bin/mysql`, `/usr/bin/mysqldump`, `/usr/bin/tar`, `/usr/bin/journalctl`, the agent itself (`/usr/local/sbin/cloudops-agent`, for the files helper), `useradd`, `usermod`, `gpasswd`, `userdel`, `groupdel`, and per configured PHP version `/usr/bin/php<v>` and `/usr/sbin/php-fpm<v>`. Shells, `env`, `sudo`, `su`, `runuser`, `setpriv` can never be allowlisted |
| `internal/fsx` | The only way the agent changes files: every path checked against `ownership.json`, again after resolving symlinks in the parent; a final symlink is never followed; writes are atomic (temporary file + rename); reads of application-owned files use `O_NOFOLLOW` (`ReadNoFollow`) |
| `internal/ownership` | "Owned AND not denied" (§2.8) |
| `internal/apps` | The registry: one JSON file per application, `/var/lib/cloudops/apps/<slug>.json`, root `0640`; slugs and hostnames re-validated (the agent never trusts the panel's validation) |
| Locks | `appMu` serialises application create/delete/hostname/TLS changes (`busy`: "another application change is in progress"); a per-application deployment lock (`Deploy.TryLock`) serialises deployments, reverts, env writes, database, worker, backup, suspend, restart operations of one application; `dnsMu` serialises DNS changes; Nginx changes hold `/run/lock/nginx-config.lock` (shared with the installers) |
| Start-up refresh | At every start the agent rewrites the manifest and `RefreshApplications`: brings every pool, site, logrotate entry and Node.js unit to what the running version renders (only when different, through `php-fpm --test` / `nginx -t`), re-maps each hostname to the live certificate covering it, writes the HTTPS prerequisites, removes pre-0.6.0 root-written logs from application directories, reconciles the parked site |

### 2.7 Configuration of the agent

`/etc/cloudops/agent.json` (root, `0600`; the agent refuses to start if it is group- or
world-readable; unknown keys are an error). All keys are listed in §9.3. It holds no secret.

### 2.8 Ownership contract

`contracts/ownership.json`: "Every resource has exactly one owner. CloudOps writes a path only if
it matches `owned` AND matches nothing in `denied` (apart from the listed exceptions)."

| Owned | Values |
|---|---|
| Path prefixes | `/srv/cloudops/`, `/etc/cloudops/`, `/var/lib/cloudops/`, `/var/log/cloudops/`, `/run/cloudops/` |
| Exact paths | `/etc/nginx/conf.d/zz-cloudops.conf` |
| Path patterns | `/etc/systemd/system/cloudops-*.service`, `cloudops-*.timer`, `/etc/cron.d/cloudops-<slug>`, `/etc/logrotate.d/cloudops(-*)` |
| Linux users | `cloudops`, `co-<slug>` |
| systemd units | `cloudops-*.service`, `cloudops-*.timer` |
| MySQL databases | `co_<name>` |
| MySQL users | `co_<name>`, `cloudops_admin`, `cloudops_panel` |
| Nginx site files | `/etc/cloudops/nginx/sites/<slug>.conf` |

**Denied** (refused even if a prefix matched): `/etc/nginx/` (except the bridge file),
`/opt/cloudforge/`, `/var/lib/cloudforge/`, `/etc/letsencrypt/`, Docker (`/var/lib/docker/`,
`/etc/docker/`, `/run/docker`), Jenkins, the `nginx`/`mysql`/`docker`/`jenkins` systemd units,
`/etc/apt/`, `/etc/ssh/`, `/etc/sudoers`, `/etc/passwd`, `/etc/shadow`, `/etc/group`,
`/etc/gshadow`, firewall files (`/etc/nftables.conf`, `/etc/iptables/`, `/etc/ufw/`,
`/etc/firewalld/`), `/etc/mysql/`, `/var/lib/mysql/`, `/etc/php/`, `/root/`, `/home/`, `/boot/`,
`/usr/`, `/bin/`, `/sbin/`, `/lib/`, `/lib64/`, `/proc/`, `/sys/`, `/dev/`.

**CloudForge markers** (recognised as CloudForge's): Nginx files `/etc/nginx/conf.d/cloudforge-*.conf`,
the header `# cloudforge-site:`, Docker labels `io.cloudforge.`/`com.cloudforge.`, the DNS comment
"Managed by CloudForge", the firewall comment "CloudForge managed service", the nft table
`inet cloudforge`, Jenkins folders `cloudforge-*`.

### 2.9 Privilege separation

| Identity | Kind | What it can do |
|---|---|---|
| `root` | the agent (`cloudops-agent serve`), the TLS timer's client, the owner's CLI (`cloudops-agent call`, role `root`) | Everything the catalogue allows, nothing else |
| `cloudops` (user and group) | system user, `/usr/sbin/nologin`, home `/srv/cloudops/panel` (not created by useradd) | Runs the panel (FPM pool, queue worker, scheduler, artisan); the only non-root uid the agent serves (role `panel`); member of the socket group |
| `co-<slug>` (user and group) | one system user per website, `/usr/sbin/nologin`, home `<app>`, comment "CloudOps application <slug>" | Runs the website's PHP-FPM pool, Node.js slots, queue workers, scheduler, every build command (git, Composer, npm, artisan, chmod), `tar` for backups/restores, the files helper. Owns `<app>` (`0750`) |
| `www-data` | the Nginx worker user | Added to **each** `co-<slug>` group so Nginx can read a website's document root (only that is group-readable after the permissions step). **Never** added to group `cloudops` (that group opens the agent socket; `install-panel.sh` refuses to run if it is) |
| MySQL `cloudops_admin@localhost` | `auth_socket AS 'root'`: only the root OS user (the agent) can log in, no password | `ALL` on `` `co\_%` ``.* with grant option, `CREATE USER`, `SELECT (User, Host)` on `mysql.user`; no `SYSTEM_USER`, so it cannot change root, `debian-sys-maint` or the panel's account |
| MySQL `cloudops_panel@localhost` | `auth_socket AS 'cloudops'` (no password exists), granted `SYSTEM_USER` so `cloudops_admin` cannot alter it | `ALL` on database `cloudops_panel` |
| MySQL `co_<slug>@localhost` | `caching_sha2_password`, 32-character generated password written to `shared/.env` only | `ALL` on its own database `co_<slug>` only (GRANT wildcards escaped) |
| MySQL `debian-sys-maint@localhost` | switched to `auth_socket AS 'root'` by `setup-mysql.sh` (the password in `/etc/mysql/debian.cnf` stops being a credential) | package maintenance |

### 2.10 Directory layout on the server

```
/srv/cloudops/                              root 0755
├── apps/                                   root 0711
│   └── <slug>/                             co-<slug>:co-<slug> 0750  (one website, §2.11)
└── panel/                                  cloudops:www-data 0710
    ├── releases/<id>/                      0710 (group www-data): public/ readable by www-data, the rest private
    ├── current -> releases/<id>
    ├── shared/.env                         cloudops 0600 (APP_KEY, settings)
    ├── shared/storage/…                    0750
    ├── shared/tmp/                         PHP uploads, sessions, temporary files
    ├── shared/transfer/                    cloudops 0700: File Manager transfer folder
    └── .cache/composer/

/etc/cloudops/                              root 0755
├── agent.json                              root 0600 (agent configuration)
├── cloudflare-token                        root 0600 (Origin CA token, placed by the owner)
├── dns/<zone>.token                        root 0600, folder 0700 (one zone-only DNS token per managed domain)
├── certs/<name>/                           root 0750 (zone-<domain> or host-<hostname>)
│   ├── live -> v<UTC>
│   └── v<UTC>/key.pem (0600) cert.pem (0644) meta.json
├── nginx/sites/                            CloudOps Nginx sites (loaded by the bridge)
│   ├── <slug>.conf  _panel.conf  _panel-public.conf  _https-default.conf  ~parked.conf
├── nginx/cloudflare-realip.conf            Cloudflare ranges + real_ip_header CF-Connecting-IP
├── php/<ver>/php-fpm.conf, php/<ver>/pool.d/<slug>.conf
├── panel/php-fpm.conf                      the panel's FPM master and pool
├── suspended/index.html                    the "temporarily unavailable" page
└── parked/index.html                       the "coming soon" page

/etc/nginx/conf.d/zz-cloudops.conf          the bridge: "include /etc/cloudops/nginx/sites/*.conf;"

/var/lib/cloudops/                          root 0755 (state)
├── apps/<slug>.json                        application registry (0640)
├── deployments/<slug>/<id>.json            deployment records (last 30)
├── backups/<slug>/<id>/                    root 0700: db.sql.gz, shared.tar.gz, source.tar.gz, manifest.json (0600)
├── tls/zones.json, tls/last-run.json       managed domains, last certificate run
└── manifest.json                           read-only description for CloudForge (0644)

/var/log/cloudops/                          root 0750
├── agent-audit.log*                        agent audit (0600, self-rotated 10 MiB × 5)
├── nginx/<slug>-access.log, <slug>-error.log
├── php/<slug>-slow.log                     PHP-FPM slow log
├── php8.3-fpm.log                          CloudOps FPM master error log
├── panel-access.log, panel-error.log       loopback panel site
├── panel-public-access.log, panel-public-error.log
├── panel-fpm.log                           panel FPM master
└── tls.log                                 certificate results, one JSON line each (0600)

/run/cloudops/                              root 0755 (tmpfiles.d)
├── agent.sock                              root:cloudops 0660
├── php/<ver>/<slug>.sock                   www-data 0660 (one per PHP website)
└── panel/php-fpm.sock                      www-data 0660

/etc/systemd/system/cloudops-*.service|timer      units (§2.14)
/etc/cron.d/cloudops-<slug>                        Laravel scheduler entry
/etc/logrotate.d/cloudops, cloudops-<slug>         log rotation
/etc/tmpfiles.d/cloudops.conf                      /run/cloudops, /run/cloudops/php
/usr/local/sbin/cloudops-agent                     the agent binary (0755 root)
```

### 2.11 Per-website layout

Created by `app.create` (`agent/internal/ops/app.go`, `createLayout`), all owned by `co-<slug>`:

```
<app>/                                  0750
├── releases/                           0750
│   ├── 00000000T000000Z/               placeholder release (index.php or index.html)
│   └── <id>/                           one directory per deployment, self-contained
├── current -> releases/<id>            switched atomically (symlink + rename)
├── shared/                             0750, kept across deployments
│   ├── .env                            0600 (Laravel: written by app.create with APP_KEY; static/Next.js/Node.js: created on the first deployment; plain PHP: only when db.create or the Environment page writes one)
│   └── storage/{app/public, framework/{cache/data,sessions,views}, logs}
├── source/                             upload websites: the uploaded files ("Website files"), created by the first upload
├── slots/a, slots/b -> ../releases/<id>   Next.js / Node.js: what each process slot runs
├── logs/                               deploy-<id>.log (0640, group co-<slug>), php-error.log, scheduler.log
├── tmp/                                0700: PHP uploads, sessions, sys_temp_dir
├── .cache/                             0700: Composer and npm caches
└── .ssh/                               0700: id_ed25519 (deploy key, private), id_ed25519.pub, known_hosts (GitHub's pinned host keys)
```

In each release, `storage` → `../../shared/storage` (Laravel and PHP) and `.env` →
`../../shared/.env` (Laravel, static, Next.js, Node.js). After a release goes live, files under
the document root are `u=rwX,g=rX,o=`; the rest of the release is private (`u=rwx,g=x,o=` on the
release root when the document root is a subfolder). Next.js/Node.js releases stay `u=rwx,g=,o=`
(Nginx never reads them; it proxies).

### 2.12 Nginx layout

`agent/internal/nginx/nginx.go`, `parked.go`; panel sites in `scripts/install-panel.sh`.

- **Bridge**: `/etc/nginx/conf.d/zz-cloudops.conf` contains only
  `include /etc/cloudops/nginx/sites/*.conf;`. It is the only CloudOps file inside `/etc/nginx`.
  The agent writes it with the **first** site it applies (an application, the parked site after
  adding a managed domain, …) and `install-panel.sh` refuses to run until it exists. Keeping
  sites outside `/etc/nginx` protects them from CloudForge's whole-tree Nginx rollbacks (D-17).
- **Every change** (site write, removal, certificate switch) runs under the shared lock
  `/run/lock/nginx-config.lock`, then `nginx -t`. A failed test restores the previous file (or
  removes the new one) and **nothing is reloaded**; a passing test reloads gracefully, and the
  reload returns only once Nginx runs workers with the new configuration.
- **Hostname conflicts** are detected across every `server_name` the host serves (`nginx -T`):
  `nginx.hostnames.read` lists each with its owner (`cloudops`, `cloudforge`, `other`), file and
  slug.
- **Per-website site** `/etc/cloudops/nginx/sites/<slug>.conf` (rendered by `RenderSite`):
  - hostnames without a certificate: one `listen 80` server with the type's body;
  - hostnames with a certificate: a `listen 80` server that only redirects (`301 https://$host$request_uri`)
    and one `listen 443 ssl http2` server **per certificate** (`ssl_protocols TLSv1.2 TLSv1.3`,
    shared session cache `cloudops_tls:10m`, `Strict-Transport-Security "max-age=31536000"`);
    for Origin CA certificates (proxied hostnames) it includes `cloudflare-realip.conf`, so the
    client address comes from `CF-Connecting-IP` **only** for connections from Cloudflare's
    published ranges;
  - logs `/var/log/cloudops/nginx/<slug>-{access,error}.log` (root-owned directory: a log swapped
    for a symlink by an application could otherwise make root append to any file);
  - `server_tokens off`, `X-Content-Type-Options: nosniff`, dotfiles (except `.well-known`)
    denied.

| Type | Body of the site |
|---|---|
| `laravel` | `root <app>/current/<docroot>`, `client_max_body_size 16m`, `disable_symlinks if_not_owner`, `X-Frame-Options SAMEORIGIN`, `try_files $uri $uri/ /index.php?$query_string`; **only** `^/index\.php(/\|$)` goes to `fastcgi_pass unix:/run/cloudops/php/8.3/<slug>.sock` with `SCRIPT_FILENAME $realpath_root$fastcgi_script_name` (each release has distinct paths: no OPcache staleness, no FPM reload needed, D-09), `fastcgi_read_timeout 60s`; any other `.php` → 404 |
| `php` | same, but any **existing** `.php` file is executed (`try_files $uri =404`, no path info) |
| `static` | `root <app>/current/<docroot>`, `index index.html`, `disable_symlinks if_not_owner`, `.php` → 404. Without SPA fallback: `try_files $uri $uri.html $uri/index.html =404` and `error_page 404 /404.html`. With SPA fallback: a path with an extension → `try_files $uri =404`; anything else → `try_files $uri $uri/index.html /index.html` |
| `nextjs`, `node` (deployed) | `proxy_pass http://127.0.0.1:<active slot port>`, HTTP/1.1, `Host`, `X-Real-IP`, `X-Forwarded-For/-Proto/-Host`, connect 5 s, read/send 60 s, `client_max_body_size 64m` |
| `nextjs`, `node` (before the first deployment) | the placeholder `index.html` from `current` |
| suspended (any type) | `root /etc/cloudops/suspended`; every request `503` with the neutral "temporarily unavailable" page, `Retry-After: 3600`; nothing reaches PHP or Node.js; HTTPS kept |

- **HTTPS default site** `_https-default.conf`, written with the first HTTPS site unless another
  (non-CloudOps) configuration already has a `default_server` on 443: `listen 443 ssl http2
  default_server`, `ssl_reject_handshake on`, `return 444` — a TLS handshake for a name CloudOps
  does not serve is refused, and a request whose Host is not a CloudOps hostname gets no answer.
- **Parked site** `~parked.conf` (sorts after every website site, so a website taking one of these
  names wins): each managed domain's apex and `www` that no website (and no other site) serves,
  and that a live certificate covers, show a neutral "coming soon" page over HTTPS (HTTP
  redirects to HTTPS). Reconciled after every change to applications, hostnames or domains;
  failures are reported, never fatal.
- **Panel sites** (written by `install-panel.sh`, §3.8): `_panel.conf` on `127.0.0.1:8090` only
  (FastCGI parameter `CLOUDOPS_LOOPBACK 1`), and `_panel-public.conf` on the public hostname
  (HTTP → HTTPS, the managed certificate covering the hostname, real IP from Cloudflare,
  `X-Frame-Options DENY`, `Referrer-Policy same-origin`, `client_max_body_size 12m`,
  `fastcgi_read_timeout 600s`, FastCGI parameter `CLOUDOPS_PUBLIC 1`). In direct mode the public
  site also contains a `geo $realip_remote_addr $cloudops_panel_via_cloudflare` block built from
  Cloudflare's ranges and `if ($cloudops_panel_via_cloudflare = 0) { return 403; }`
  **[branch `no-cloudflare-access` only]**.

### 2.13 PHP-FPM

`agent/internal/phpfpm/phpfpm.go` (D-05: CloudOps runs its own masters; the distro
`php8.3-fpm.service` is stopped and disabled by the bootstrap and never used).

- **Master per PHP version**: `/etc/cloudops/php/<ver>/php-fpm.conf` (`daemonize = no`,
  `process_control_timeout = 30s`, emergency restart 10 in 1 min, `include pool.d/*.conf`, error
  log `/var/log/cloudops/php<ver>-fpm.log`), unit `cloudops-php<ver>-fpm.service` (`Type=notify`,
  `php-fpm --test` before start and before every reload, reload = `USR2`, `MemoryMax=6G`,
  `CPUQuota=180%`, `TasksMax=2048`, `LimitNOFILE=65536`, runtime directory `/run/cloudops/php/<ver>`).
  The master is stopped and disabled when its last pool is removed.
- **Pool per Laravel/PHP website** `/etc/cloudops/php/<ver>/pool.d/<slug>.conf`:

| Setting | Value |
|---|---|
| `user`/`group` | `co-<slug>` |
| `listen` | `/run/cloudops/php/<ver>/<slug>.sock`, owner/group `www-data`, mode `0660` |
| process manager | `pm = ondemand`, `pm.max_children = 5`, `pm.process_idle_timeout = 10s`, `pm.max_requests = 500` |
| timeouts | `request_terminate_timeout = 60s`, `request_slowlog_timeout = 5s`, slow log `/var/log/cloudops/php/<slug>-slow.log` |
| environment | `clear_env = yes`, `security.limit_extensions = .php` |
| `php_admin_*` | `log_errors on`, `display_errors off`, `error_log <app>/logs/php-error.log`, `open_basedir <app>/`, `upload_tmp_dir`/`sys_temp_dir`/`session.save_path` = `<app>/tmp`, `memory_limit 256M`, `upload_max_filesize 16M`, `post_max_size 16M`, `max_execution_time 60` |

  Every pool change is written, the master configuration tested (`php-fpm --test`), and the master
  started or reloaded gracefully; a failed test restores the previous pool file. The agent then
  waits up to 10 s for the socket.
- Static, Next.js and Node.js websites have **no pool**: nothing of them is ever executed by PHP.

### 2.14 systemd units

| Unit | Written by | Runs | Notes |
|---|---|---|---|
| `cloudops-agent.service` | `install-agent.sh` (`agent/packaging/cloudops-agent.service`) | `cloudops-agent serve --config /etc/cloudops/agent.json` as root | `Restart=on-failure`, `UMask=0077`, `NoNewPrivileges`, `RestrictSUIDSGID`, `ProtectHome`, `PrivateTmp`, `ProtectKernel*`, `ProtectControlGroups`, `ProtectClock`, `LockPersonality`, `RestrictRealtime`, `RestrictNamespaces`, `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6 AF_NETLINK`, `MemoryMax=2G`, `CPUQuota=150%`, `TasksMax=512`, `LimitNOFILE=8192` (limits also apply to builds) |
| `cloudops-tls-renew.service` / `.timer` | `install-agent.sh` | `cloudops-agent call -timeout 900s tls.renew` | daily at 04:15 with up to 45 min random delay, `Persistent=true`; a run with a failure exits 1 (visible in `systemctl --failed`); heavily sandboxed client (`ProtectSystem=strict`, `AF_UNIX` only, `MemoryMax=64M`) |
| `cloudops-php<ver>-fpm.service` | agent | CloudOps PHP-FPM master | §2.13 |
| `cloudops-<slug>-worker@.service` (instances `@1`…`@4`) | agent (`worker.apply`) | `php<ver> <app>/current/artisan queue:work --queue=<queues> --sleep=3 --tries=3 --timeout=300 --max-time=3600` as `co-<slug>` in `<app>/current` | `Restart=always`, `KillSignal=SIGTERM` (finishes the current job), `TimeoutStopSec=330`, `ProtectSystem=strict` + `ReadWritePaths=<app>`, `MemoryMax=512M`, `CPUQuota=50%`, `TasksMax=64`; a changed template (queues, PHP version) restarts running instances |
| `cloudops-<slug>-web-a.service`, `-web-b.service` | agent (`app.create`, deployments) | Next.js: `/usr/bin/node <app>/slots/<slot>/node_modules/next/dist/bin/next start --port <p> --hostname 127.0.0.1`; Node.js app: `/usr/bin/node /usr/lib/node_modules/npm/bin/npm-cli.js start` in `<app>/slots/<slot>` | §2.15 |
| `cloudops-panel-fpm.service` | `install-panel.sh` | the panel's PHP-FPM master (pool as `cloudops`, `pm.max_children = 4`, `request_terminate_timeout = 600s`) | `MemoryMax=1G`, `CPUQuota=100%`, `TasksMax=256` |
| `cloudops-panel-worker.service` | `install-panel.sh` | `php8.3 artisan queue:work database --queue=deployments,default --tries=1 --timeout=1900 --sleep=3 --max-time=3600` as `cloudops` | `Restart=always`, `KillSignal=SIGTERM`, `TimeoutStopSec=1950` (a deployment is never cut short), `ProtectSystem=full`, `MemoryMax=512M` |
| `cloudops-panel-scheduler.service` / `.timer` | `install-panel.sh` | `php8.3 artisan schedule:run` as `cloudops`, every minute | oneshot, `TimeoutStartSec=600` |

Cron: `/etc/cron.d/cloudops-<slug>` — `* * * * * co-<slug> cd <app>/current && /usr/bin/php<ver>
artisan schedule:run --no-interaction >> <app>/logs/scheduler.log 2>&1`.

The agent only ever starts, stops, enables, disables or restarts these CloudOps-written units, by
exact name.

### 2.15 Node.js runtime (Next.js and Node.js apps)

`agent/internal/node/node.go`, `agent/internal/ops/node.go`, `agent/internal/deploy/node.go`,
`docs/NODE-RUNTIME.md`.

- **Two slots per website** (blue-green): units `cloudops-<slug>-web-a.service` (port `P`) and
  `-web-b.service` (port `P+1`). `<app>/slots/<slot>` is a symlink to the release the slot runs.
  `P` is allocated at creation: the lowest even port in 42000–43998 whose pair no other website
  uses and nothing listens on; recorded in the application's `runtime` (`port`, `memory_mb`,
  `active_slot` = `a`, `b` or `""` before the first deployment).
- **Unit**: `User/Group=co-<slug>`, `UMask=0027`, `WorkingDirectory=<app>/slots/<slot>`,
  environment `NODE_ENV=production NEXT_TELEMETRY_DISABLED=1 HOME=<app> PORT=<port>
  HOSTNAME=127.0.0.1 HOST=127.0.0.1` (Node.js apps also `npm_config_update_notifier=false
  npm_config_fund=false npm_config_cache=<app>/.cache/npm`), `Restart=always`, `RestartSec=2s`,
  `StartLimitBurst=5` in 120 s, `KillSignal=SIGTERM`, `SuccessExitStatus=143`, `TimeoutStopSec=20`.
- **Hardening**: `NoNewPrivileges`, empty `CapabilityBoundingSet`, `RestrictSUIDSGID`,
  `RestrictNamespaces`, `LockPersonality`, `PrivateTmp`, `ProtectHome`, `ProtectSystem=strict`
  with `ReadWritePaths=<app>`, `InaccessiblePaths=/etc/cloudops /var/lib/cloudops /var/log/cloudops
  /run/cloudops /srv/cloudops/panel`, `ProtectKernelTunables/Modules`, `ProtectControlGroups`,
  `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6`.
- **Limits**: `MemoryMax=<memory_mb>M`, `MemoryHigh` = 90 %, `CPUQuota=100%`, `TasksMax=256`,
  `LimitNOFILE=8192`.
- **Start of a slot**: `reset-failed`, `restart`, then probe `GET http://127.0.0.1:<port><health
  path>` (Host = primary hostname) every second until 200–399, at most **90 s**; a unit that
  failed for good is reported at once. When it answers, the agent reads `/proc/net/tcp` and
  `/proc/net/tcp6`: a process listening on anything but the loopback address is **refused**
  before it takes traffic ("listen on 127.0.0.1").
- **Routing**: Nginx is re-rendered to proxy to the active slot (`nginx -t` gated); the active
  slot is enabled (starts at boot), the other stopped and disabled.
- **Zero-downtime restart** (`app.runtime.restart`, an `.env` change, a memory change, a restore):
  the other slot starts the live release, passes its health check, takes the traffic, then the
  old slot stops. A failure leaves the running process serving.
- State (`app.runtime.status`): `running`, `stopped`, `suspended` or `not_deployed`, the active
  slot, and per slot: unit state, PID, memory, restarts, port.

### 2.16 MySQL

`agent/internal/mysql/mysql.go`, `agent/internal/ops/db.go`, `scripts/setup-mysql.sh`.

- MySQL 8.0 from Ubuntu's repositories, listening on **127.0.0.1 only**, `root@localhost` on
  `auth_socket` (checked by the bootstrap and `setup-mysql.sh`).
- The agent connects as `cloudops_admin` through `/run/mysqld/mysqld.sock`
  (`mysql --no-defaults --protocol=socket --user=cloudops_admin --batch …`). **SQL is sent on
  stdin**, never in arguments, so a generated password never appears in a process list. Names are
  validated against `^co_[a-z][a-z0-9_]{1,24}[a-z0-9]$` before use; MySQL's own messages are never
  passed on.
- `db.create`: database **and** user `co_<slug>` (hyphens become underscores), charset `utf8mb4`,
  collation `utf8mb4_0900_ai_ci`, `IDENTIFIED WITH caching_sha2_password BY '<32 random
  [A-Za-z0-9]>'`, `GRANT ALL PRIVILEGES ON co\_<slug>.*`. An existing database or user of that
  name that CloudOps did not create is **never adopted** (`denied_resource`). On failure, what was
  created is dropped.
- The settings written into `shared/.env` (existing lines replaced in place, missing ones appended
  under `# Database (CloudOps db.create)`): `DB_CONNECTION=mysql`, `DB_HOST=localhost`,
  `DB_PORT=3306`, `DB_SOCKET=/run/mysqld/mysqld.sock`, `DB_DATABASE`, `DB_USERNAME`,
  `DB_PASSWORD`. The password is never returned to the panel. For a Laravel website before its
  first deployment, `db.create` first writes the complete initial `.env` (with its one-time
  `APP_KEY`).
- `db.rotate`: new generated password (`ALTER USER … IDENTIFIED WITH caching_sha2_password`),
  written to `.env`; a deployed Laravel website's configuration cache is rebuilt and its workers
  restarted; a running Node.js process restarts without downtime.
- `db.delete` (confirmation = slug): `DROP DATABASE`, `DROP USER`; the `DB_*` lines stay in
  `.env` without the password.
- `db.status`: whether the database and the user exist, table count, size in bytes.
- The panel's own database `cloudops_panel` is separate (§3.8).

### 2.17 Certificates (HTTPS)

`agent/internal/certs/certs.go`, `store.go`, `agent/internal/ops/tls.go`, `cert.go`, `docs/CERTIFICATES.md`.

- **Issuer**: Cloudflare **Origin CA** (`request_type: origin-ecc`). The ECDSA P-256 private key
  and the CSR are made on the server; the key never leaves it. Cloudflare signs the CSR using
  CloudOps' **own narrow token** (Zone → SSL and Certificates → Edit), read from
  `/etc/cloudops/cloudflare-token` (must be a root-owned regular file, `0600`; reported as `ok`,
  `missing` or `invalid`, never printed). The result must match the key and name every required
  hostname, or it is discarded. Origin CA certificates are trusted by Cloudflare's edge only:
  hostnames must be **proxied** and the zone on SSL/TLS **Full (strict)**.
- **Managed domain** (`tls.zone.add`): one certificate `zone-<domain>` for `<domain>` and
  `*.<domain>` (the wildcard does not cover the apex, so both are in it), shared by every website
  hostname it covers. A hostname deeper than the wildcard (`a.b.example.com`) gets its own
  certificate `host-<hostname>`. A hostname outside every managed domain stays on **HTTP**: an
  HTTPS server is never written with a certificate that does not cover its name. Cloudflare's free
  Universal SSL covers one level only at the edge; deeper hostnames also need an edge certificate
  (Advanced Certificate Manager).
- **Automatic HTTPS**: `app.create` and `app.hostnames.set` map each hostname to the live
  certificate covering it, issuing the zone certificate or the hostname's own first when needed.
  A hostname whose certificate cannot be issued stays on HTTP; the daily run retries.
- **Store** (`/etc/cloudops/certs/<name>/`): each version in `v<UTC>/` (`key.pem` 0600,
  `cert.pem` 0644, `meta.json` with names, dates, serial and Cloudflare's id). Nginx always loads
  `<name>/live/{cert,key}.pem`; `live` is switched with one atomic rename. The live version and the
  previous one are kept; older versions are pruned.
- **Validity**: `tls_validity_days` (default 365; Origin CA accepts 7, 30, 90, 365, 730, 1095,
  5475). **Renewal window**: `tls_renew_before_days` (default 30).
- **Renewal** (`tls.renew`, daily timer, or the panel's "Check and renew now"): renews every
  certificate within the window (all with `force`), issues missing ones, brings every site up to
  date, removes host certificates nothing uses. A certificate in use is switched **under the Nginx
  lock** and kept only when `nginx -t` accepts it; otherwise `live` goes back to the previous
  version and nothing is reloaded. Idempotent: with nothing due, nothing changes.
- **Logs**: `/var/log/cloudops/tls.log` (one JSON line per certificate/site result: time, trigger,
  certificate, application, action, end date, detail), `/var/lib/cloudops/tls/last-run.json`
  (the last run, shown in the panel). Never a key or the token.
- `tls.zone.remove`: refused while a website serves a hostname under the domain, or while a
  CloudOps site (for example the panel's public site) uses its certificate.
- `cert.issue` (the panel's "Enable now" on a pending hostname): serve one hostname over HTTPS now
  (it must be under a managed domain; `method: lets_encrypt` is refused, certbot is not installed).

### 2.18 Cloudflare DNS integration

`agent/internal/cfdns/cfdns.go`, `agent/internal/ops/dns.go`, `panel/app/Domains/*`, `docs/MULTI-DOMAIN.md`.

- **One token per managed domain**, made by the owner from Cloudflare's "Edit zone DNS" template
  restricted to that zone (Zone → DNS → Edit). CloudOps never creates a token and never uses
  CloudForge's.
- `dns.zone.connect` verifies the token against Cloudflare: it must reach **this zone and nothing
  else** and be able to read its records; then it is kept in `/etc/cloudops/dns/<zone>.token`
  (root `0600`, folder `0700`). It is never returned, logged or put in an error; Cloudflare's own
  messages are never passed on. A token widened at Cloudflare later is reported as `broad` and no
  longer used.
- Records shown: A, AAAA, CNAME, TXT, MX, CAA, NS, SRV (up to 500), each marked `managed` when its
  comment is `cloudops`.
- Records created: only website address records (A, AAAA, CNAME), TTL automatic, comment
  `cloudops`. Content validated (no private, loopback or non-global addresses). **Only records
  CloudOps made are ever changed or deleted**; a record someone else made under the same name is
  refused ("not made by CloudOps: change it in Cloudflare", "another record already uses this
  name").
- **DNS follows addresses** (panel, `DnsRecords`): when a website gets an address under a verified,
  non-suspended managed domain with DNS connected and `CLOUDOPS_PUBLIC_IP` set, CloudOps sets
  `A <public IP>`, proxied. When the address is removed or the website deleted, the record
  CloudOps made is deleted — never the domain's apex or `www` (the parked page may serve them).
  Moving an address between websites leaves DNS as it is. Each step is best effort, reported,
  never fatal.

### 2.19 Backups

Local: `agent/internal/backup/backup.go`, `agent/internal/ops/backup.go`. Off-server:
`agent/internal/remote/remote.go`, `agent/internal/ops/remote.go`, `panel/app/Backups/*`,
`panel/app/Models/BackupStorage.php`, `docs/BACKUPS-OFF-SERVER.md`.

**Local backups** (`backup.run`) — `/var/lib/cloudops/backups/<slug>/<id>/` (root `0700`):

| Part | Content | How |
|---|---|---|
| `db.sql.gz` | the website's database, if it has one | `mysqldump` as `cloudops_admin`, gzip |
| `shared.tar.gz` | `shared/` (`.env`, `storage/`), excluding `storage/framework/{cache/data,sessions,views}/*` | `tar` **as the website user** (it can only read what the website can), gzip |
| `source.tar.gz` | upload websites only: `source/` (their only copy of the code) | same |
| `manifest.json` | format, id, slug, creation time, agent version, live release, each part's file/SHA-256/size, optional label `safety` | written last; the backup's `sha256` is the manifest's |

Every part is hashed while written (root `0600`). A failed backup leaves nothing. Retention keeps
the **7** newest; the backup being restored is never pruned during the restore. A Git website's
code comes back from its repository and is not in backups.

**Restore** (`backup.restore`, confirmation = slug): verify every part's checksum (nothing changes
if one fails) → take a **safety backup** of the current state (label `safety`) → recreate the
database and import the dump → extract `shared` (and `source`) as the website user next to the
live directory, then swap atomically → recreate any missing Laravel storage directories → put
back the **live database settings** of `.env` (the database password is not part of a backup) →
refresh the website (Laravel: `artisan optimize`, workers restarted; Node.js: zero-downtime
restart) → health check through Nginx (three attempts). If the restore fails half way, or the
restored website fails its health check, the safety backup is restored at once and the error says
so. A backup holding a database needs the website to have one (`db.create` first). For an upload
website the panel then queues a deployment to publish the restored files.

**Off-server copies** (Cloudflare R2, decision D-23):

- Only Cloudflare R2's S3 endpoints are accepted (`https://<32 hex>.r2.cloudflarestorage.com`, or
  the `eu.`/`fedramp.` jurisdictions); any other host is refused.
- Credentials (Access Key ID, Secret Access Key) are entered in the panel, stored **encrypted**
  (Laravel `encrypted` cast, key = the panel's `APP_KEY`), and passed to the agent with each call
  as **secret parameters**; the agent never stores them.
- Each copy is the backup directory as a tar, **encrypted on the server with age (X25519)** to the
  panel's public **recipient** (`age1…`), uploaded as `<prefix>backups/<slug>/<id>.tar.age`
  (multipart 64 MiB), checked by size, then its metadata and checksums
  `<prefix>backups/<slug>/<id>.json` written **last** (it names the recipient). A copy is
  *complete* only when the metadata exists and matches the data. Only keys of exactly these forms
  (and the connection test's `.connection-test/` object) are ever written or deleted.
- The **recovery key** (age identity `AGE-SECRET-KEY-1…`) is the owner's: shown once when made,
  kept encrypted in the panel to verify and bring copies back, needed to read any copy. Previous
  keys are kept (`backup_keys`) until no copy needs them.
- Connection test (`backup.remote.test`): write a random 64 KiB object under the prefix's
  `.connection-test/`, read it back and compare SHA-256, find it in a listing, delete it, check it
  is gone; with a new key, also encrypt to it and decrypt with it.
- Retention: the newest *N* complete copies per website (default 14), older ones deleted one by one
  by exact id after each upload; nothing is deleted when the listing fails; at least one stays.
- `backup.remote.verify` downloads, decrypts and checks every checksum, writing nothing;
  `backup.remote.fetch` brings a copy back as a local backup (checked first), ready for the usual
  restore.

### 2.20 Queue worker, scheduler and hosting jobs of the panel

`panel/routes/console.php`, `panel/app/Jobs/*`, `scripts/install-panel.sh`.

- **Queue** `database` (`QUEUE_CONNECTION=database`, table `jobs`). The single worker
  (`cloudops-panel-worker.service`) consumes queue `deployments` first, then `default`.
  - `deployments`: `RunDeployment` and `RunBackupTask` (so a backup/restore never runs at the same
    time as a deployment), timeout 1900 s, `tries = 1` (never retried), `failOnTimeout`.
  - `default`: `RunHostingJob` (hosting jobs: `domain.secure`, `certificates.renew`,
    `certificate.issue`, `file.copy`, `file.delete`, `file.archive`, `file.extract`,
    `application.import`), timeout 1900 s, `tries = 1`.
  - `DB_QUEUE_RETRY_AFTER` defaults to 2100 s (above the job timeout).
- **Scheduler** (every minute by `cloudops-panel-scheduler.timer`):

| Schedule | Command | Purpose |
|---|---|---|
| every 5 minutes | `cloudops:monitor` | health check of every non-suspended website; prunes health checks older than 2 days |
| hourly | `cloudops:scan` | hostname conflicts and the Nginx include (read-only) |
| daily 03:30 | `cloudops:backup --all` | queue a local backup of every website (then copied to R2 when on) |
| hourly | `cloudops:files-clean` | remove File Manager transfers older than 6 h |
| daily | `model:prune --model=App\Models\ActivityEntry` | activity log entries older than one year |

  All use `withoutOverlapping()` except `model:prune`.

### 2.21 Monitoring

- **Health checks** (`panel/app/Monitoring/Monitor.php`): `GET <CLOUDOPS_MONITOR_BASE_URL><health
  path>` (default `http://127.0.0.1`) with the website's primary hostname as `Host`, 10 s timeout,
  no redirect following; a `301/308` to `https://<host>/` is followed by a direct HTTPS request to
  `127.0.0.1:443` with the hostname as SNI (certificate not verified: Origin CA, loopback). Healthy
  = HTTP OK (Laravel: exactly 200; others 200–399) **and** all expected queue workers active
  **and** (Next.js/Node.js) runtime state `running`. Stored in `health_checks`; suspended websites
  are skipped.
- **Conflict scan** (`panel/app/Monitoring/ConflictScanner.php`): a hostname served by more than one
  Nginx file; a website hostname not served by its CloudOps site; prerequisite checks
  `nginx.active`, `nginx.conf_d_included`, `nginx.cloudops_include` not ok.
- **Capacity** (`system.capacity.read`, dashboard, administrators): applications and workers
  against their limits, databases, PHP-FPM children, memory, swap, disk under `/srv/cloudops/apps`,
  load, CPUs, and warnings: memory available < 15 %; swap > 50 % used; disk < 10 GiB free or < 10 %;
  applications or workers ≥ 80 % of the limit; PHP-FPM worst case (children × 64 MiB) above the
  6 GiB master limit; Node.js memory limits adding up to more than half the RAM; certificates
  expired or due, a failed last certificate run, hostnames under a managed domain still on HTTP.
  Only `max_applications` and `max_workers` are enforced; memory never refuses anything.
- **Prerequisites** (`system.prerequisites.read`): `os.supported` (Ubuntu 24.04), `docker.absent`
  (no Docker binary and no `docker` group), `nginx.binary`, `nginx.active`, `nginx.conf_d_included`,
  `nginx.cloudops_include` (info), `php.<v>.cli`, `php.<v>.fpm`, `php.<v>.modules` (ctype, curl,
  dom, fileinfo, filter, hash, mbstring, openssl, pcre, PDO, pdo_mysql, session, tokenizer, xml,
  bcmath, intl, zip, gd, Zend OPcache, pcntl…), `php.<v>.distro_fpm_unused`, `mysql.active`,
  `mysql.loopback_only`, `composer`, `node.binary`, `node.version` (info), `git`, `openssl`,
  `unzip`, `panel_user`, `socket_group`, `disk.free` (against the deployment floor), `swap`,
  `port_443` (info). `ready` is true when every required check is ok.

### 2.22 Logs of a website

`agent/internal/ops/logs.go`, `panel/app/Http/Controllers/LogController.php`.

| Source (panel label) | File or journal | Types shown in the panel |
|---|---|---|
| `laravel` (Laravel) | the newest `<app>/shared/storage/logs/laravel*.log` (single or daily channel) | laravel |
| `php-error` (PHP errors) | `<app>/logs/php-error.log` | laravel, php |
| `nginx-access`, `nginx-error` | `/var/log/cloudops/nginx/<slug>-{access,error}.log` | all |
| `php-slow` (PHP slow requests) | `/var/log/cloudops/php/<slug>-slow.log` | laravel, php |
| `worker` (Queue workers) | journal of `cloudops-<slug>-worker@1..4` | laravel |
| `runtime` (Node.js) | journal of `cloudops-<slug>-web-a/-b` (refused for other types) | nextjs, node |

A caller chooses a source, never a path. Files in application directories are read without
following symlinks; the last 2 MiB are read; up to 500 lines (panel: 300) are returned, each at
most 4000 characters, invalid UTF-8 replaced, and **every secret value of the website's `.env`
masked** (keys containing KEY, SECRET, PASSWORD, PASS, TOKEN, PRIVATE or CREDENTIAL, values of 6+
characters, including the base64 part of `base64:` keys).

Log rotation: the website's own logs (`<app>/logs/php-error.log`, `scheduler.log`,
`shared/storage/logs/*.log`) by `/etc/logrotate.d/cloudops-<slug>` **as the website user** (`su
co-<slug> co-<slug>`), weekly, 8 kept, 50 MiB max, compressed, `copytruncate`; root-written logs by
`/etc/logrotate.d/cloudops` (daily, 14 kept, 50 MiB, `copytruncate` so the host Nginx is never
signalled).

---

## 3. Installation, upgrade, uninstall, packaging and CI

Sources: `scripts/bootstrap-host.sh`, `scripts/install-agent.sh`, `scripts/setup-mysql.sh`,
`scripts/package-panel.sh`, `scripts/install-panel.sh`, `scripts/uninstall.sh`,
`scripts/secret-scan.sh`, `scripts/vps-audit.sh`, `agent/packaging/*`, `agent/README.md`,
`.github/workflows/ci.yml`, `agent/test/run-server-suites.sh`, `docs/BOOTSTRAP.md`,
`docs/PANEL-ACCESS.md`, `docs/CLOUDOPS-SERVER-STATE.md` (installation records).

Every installer is run **by the owner, as root, by hand**, after review. Each one is idempotent and
offers a read-only mode. None of them touches the firewall, port 443 or CloudForge's resources.
Shell scripts use `set -Eeuo pipefail`, require bash ≥ 4.4 and must keep LF line endings.

### 3.1 Prerequisites outside CloudOps

| Item | Who provides it | Notes |
|---|---|---|
| Ubuntu 24.04 LTS on ARM64 (aarch64) | the infrastructure layer (CloudForge) | `bootstrap-host.sh` refuses anything else; `install-agent.sh` checks the OS and the architecture (`CLOUDOPS_ALLOW_ARCH` can name another `uname -m`) |
| Native host **Nginx** owning ports 80/443, with `nginx.conf` including `/etc/nginx/conf.d/*.conf` | CloudForge's Nginx profile, or the Ubuntu package (`apt-get install --no-install-recommends nginx`) | CloudOps never installs or configures Nginx itself (D-14) |
| Firewall: TCP 80 and 443 open (preferably to Cloudflare's ranges) | CloudForge (host firewall and cloud security list) | `firewall.*` is never offered by the agent |
| A Cloudflare zone for each domain, hostnames **proxied**, SSL/TLS **Full (strict)** | the owner | needed for Origin CA certificates (and for the direct-mode Nginx rule) |
| Cloudflare **Origin CA token** (Zone → SSL and Certificates → Edit, on the managed zones; client IP limited to the server) | the owner | `/etc/cloudops/cloudflare-token`, root `0600` (copied over SSH stdin, never on a command line) |
| Optionally, one Cloudflare **DNS token per managed domain** (Zone → DNS → Edit, that zone only) | the owner | entered on the domain's page in the panel |
| Optionally, a **Cloudflare R2** bucket and an R2 API token (Object Read & Write on that bucket) | the owner | entered in Settings → Backup storage |
| Optionally, **Cloudflare Access** (Zero Trust application on the panel hostname) | the owner | default mode only |

### 3.2 Installation order

1. `scripts/bootstrap-host.sh --dry-run`, then `--apply`, then `--verify` (§3.3).
2. Native Nginx (outside CloudOps, §3.1).
3. Build the agent binary (§3.5) and run `scripts/install-agent.sh --dry-run`, `--apply`, `--verify` (§3.4).
4. `scripts/setup-mysql.sh --dry-run`, `--apply` (§3.6). Its last grant (`SYSTEM_USER` to
   `cloudops_panel`) needs the panel's MySQL account, which `install-panel.sh` creates: run
   `setup-mysql.sh --apply` **again after step 7**, then `--verify`.
5. Place the Origin CA token in `/etc/cloudops/cloudflare-token` (root `0600`).
6. Make the panel's domain a managed domain:
   `cloudops-agent call tls.zone.add '{"zone":"example.com"}'` (as root). This issues
   `zone-example.com` and, when the domain's apex or `www` is not already served by another
   Nginx configuration, writes the parked "coming soon" site together with
   `cloudflare-realip.conf` and `_https-default.conf`. Applying that first CloudOps site creates
   the bridge `/etc/nginx/conf.d/zz-cloudops.conf` (any first site does, for example the first
   `app.create`). `install-panel.sh` refuses to run while the bridge is missing, and a public
   panel hostname needs a CloudOps certificate covering it.
7. Package the panel on a workstation or in CI (`scripts/package-panel.sh`, §3.7), copy the tarball,
   then `scripts/install-panel.sh --apply --tarball … --sha256 … [options]` (§3.8). It ends with
   its own `--verify`.
8. Create the owner account (§4.5): behind Cloudflare Access, open `https://<panel host>/setup`
   through Access with an address listed in `--owner-emails`; in direct mode, issue a setup code
   with `php artisan cloudops:setup-code` first **[branch `no-cloudflare-access` only]**; or, on
   the terminal, `php artisan cloudops:owner:create <email>`.
9. Create the panel hostname's DNS record at Cloudflare (proxied), configure Cloudflare Access (default
   mode) or leave the hostname proxied without Access (direct mode).
10. Optionally: connect each managed domain's DNS token, Settings → Backup storage (R2), invite
    people.

Artisan commands are run as the panel user, in the live release, for example:
`sudo -u cloudops php8.3 /srv/cloudops/panel/current/artisan cloudops:agent:check`.

### 3.3 `scripts/bootstrap-host.sh` (host runtime, decision D-19)

| Flag | Effect |
|---|---|
| `--dry-run` | Read-only preflight, the current state, and the exact plan (including an `apt-get --simulate`); changes nothing |
| `--apply` | Performs the installation; safe to re-run |
| `--verify` | Read-only check of the end state |

Must be run as root **from a file** (never piped through stdin). Version `1.0.0`. Locks
`/run/lock/cloudops-bootstrap.lock`; reports under `/var/log/cloudops-bootstrap/<UTC>/`.

**Installs**: base packages (`ca-certificates curl gnupg openssl git unzip`); PHP 8.3 CLI + FPM
and extensions (`cli fpm common opcache readline curl mbstring xml mysql zip bcmath intl gd`) from
Ubuntu's repositories; MySQL 8.0 (`mysql-server`) from Ubuntu's repositories, loopback only;
Node.js 24 LTS from **NodeSource** — the only repository added, key fingerprint pinned
(`6F71F525282841EEDAF851B42F59B5F99B1BE0B4`), keyring `/etc/apt/keyrings/nodesource.gpg`, sources
`/etc/apt/sources.list.d/nodesource.sources`, a pin `/etc/apt/preferences.d/nodesource-cloudops`
restricting it to `nodejs`; Composer 2 at `/usr/local/bin/composer` (official installer, signature
checked); a 4 GiB `/swapfile` with `vm.swappiness = 10` (`/etc/sysctl.d/99-cloudops-bootstrap.conf`);
requires 10 GiB free on `/` besides the swap. It **stops and disables the distro
`php8.3-fpm.service`** (not masked, so upgrades keep working).

**Never**: Docker, Docker Compose, containerd, Podman, Jenkins, PostgreSQL, Apache, MariaDB,
NSolid; repositories `ondrej`/`sury.org`, Docker, Jenkins, PostgreSQL, MariaDB or `nginx.org`;
touches `/etc/nginx`, the firewall or port 443; creates CloudOps users, directories, pools, sites,
databases or the agent; generates, reads or prints a secret; reboots; restarts a service it did
not install. `--verify` also checks the PHP modules (Laravel's requirements plus bcmath, intl, zip,
gd, OPcache; CLI-only `pcntl` and `readline`), MySQL (8.0.x, enabled, loopback only, `root` on
`auth_socket`, no anonymous accounts, no `test` database, `debian.cnf` root `0600` and not read),
Node, Composer, the swap and the exclusions. Rollback per step: `docs/BOOTSTRAP.md` §9.

### 3.4 `scripts/install-agent.sh` (agent, Phase 4)

```
sudo bash install-agent.sh --dry-run --binary PATH --sha256 HEX
sudo bash install-agent.sh --apply   --binary PATH --sha256 HEX
sudo bash install-agent.sh --verify
```

Environment: `PACKAGING_DIR` (default `../agent/packaging` next to the script: unit, timer,
tmpfiles entry, logrotate file, default configuration), `CLOUDOPS_ALLOW_ARCH`.

Preflight: root, Ubuntu 24.04, aarch64, packaging files present, the binary's SHA-256 matches and
it is an ELF executable, an existing `cloudops` user with a login shell is refused (never adopted).

**Creates / installs**:

| Item | Detail |
|---|---|
| group and user `cloudops` | system, `/usr/sbin/nologin`, home `/srv/cloudops/panel` (not created) |
| directories | `/etc/cloudops` (0755), `/etc/cloudops/nginx`, `/etc/cloudops/nginx/sites`, `/etc/cloudops/php` (0755), `/var/lib/cloudops` (0755), `/var/log/cloudops` (0750), `/var/log/cloudops/nginx`, `/var/log/cloudops/php` (0750), `/var/lib/cloudops/backups` (0700), `/srv/cloudops` (0755), `/srv/cloudops/apps` (0711), all root |
| `/etc/tmpfiles.d/cloudops.conf` | `/run/cloudops` and `/run/cloudops/php`, 0755 root |
| `/etc/logrotate.d/cloudops` | root-written CloudOps logs (§2.22) |
| `/usr/local/sbin/cloudops-agent` | 0755 root |
| `/etc/cloudops/agent.json` | 0600 root, **only if absent** (an existing configuration is never overwritten) |
| `cloudops-agent.service` | enabled; (re)started when the unit or binary changed |
| `cloudops-tls-renew.service` and `.timer` | timer enabled |

It snapshots `/etc/nginx`, the firewall rules and the listening ports before and after, and fails
if any changed. `--verify` checks: binary and version, unit active/enabled with
`NoNewPrivileges=yes`, timer active, socket `root:cloudops 0660`, configuration `root:root 600`, no
network listener, the panel user can call `system.prerequisites.read`, `nobody` cannot, manifest
`root:root 644`.

### 3.5 Building the agent

From `agent/` (Go version from `agent/go.mod`), a static Linux/ARM64 binary:

```
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=<version>" \
  -o cloudops-agent ./cmd/cloudops-agent
sha256sum cloudops-agent
```

`-X main.version` sets the version reported by `cloudops-agent version`, the prerequisites check
and the manifest (source default `0.1.0-dev`). The contracts are embedded at build time
(`go:embed`), so a contract change needs a rebuild.

### 3.6 `scripts/setup-mysql.sh` (MySQL accounts, Phase 9)

`--dry-run | --apply | --verify`, as root. It changes MySQL **accounts only**: never a file under
`/etc/mysql`, never restarts MySQL, never sets a password. Preflight: `mysql.service` active, MySQL
8.0, `root@localhost` on `auth_socket`, `bind_address = 127.0.0.1`.

Applies:

```sql
CREATE USER IF NOT EXISTS 'cloudops_admin'@'localhost' IDENTIFIED WITH auth_socket AS 'root';
GRANT ALL PRIVILEGES ON `co\_%`.* TO 'cloudops_admin'@'localhost' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'cloudops_admin'@'localhost';
GRANT SELECT (`User`, `Host`) ON `mysql`.`user` TO 'cloudops_admin'@'localhost';
ALTER USER 'debian-sys-maint'@'localhost' IDENTIFIED WITH auth_socket AS 'root';
GRANT SYSTEM_USER ON *.* TO 'cloudops_panel'@'localhost';
```

### 3.7 `scripts/package-panel.sh` (panel release tarball)

`scripts/package-panel.sh [REF] [OUT]` (workstation or CI): `git archive <REF>:panel` (default
`HEAD`; uncommitted changes are never included), removes `tests/`, runs `npm ci` and `npm run build`
(Vite: Tailwind CSS v4, the scripts, CodeMirror), removes `node_modules`, requires
`public/build/manifest.json`, writes `cloudops-panel-<short sha>.tgz` (or `OUT`) and prints its
path and SHA-256. The server never needs Node.js for the panel.

### 3.8 `scripts/install-panel.sh` (panel)

```
sudo bash install-panel.sh --apply --tarball PATH --sha256 HEX [--public-ip IPV4]
     [--public-hostname HOST] [--owner-emails A,B] [--access-team TEAM.cloudflareaccess.com] [--access-aud TAG]
     [--mcp-hostname HOST|none]
     [--access-mode cloudflare|direct] [--remember-days 0-90] [--two-factor required|off]
sudo bash install-panel.sh --verify
```

| Flag | Writes to `shared/.env` | Validation |
|---|---|---|
| `--tarball`, `--sha256` | — | the tarball's SHA-256 must match |
| `--public-ip IPV4` | `CLOUDOPS_PUBLIC_IP` | IPv4 |
| `--public-hostname HOST` | `CLOUDOPS_PANEL_HOSTNAME`, `APP_URL=https://HOST`; writes `_panel-public.conf` | lower-case hostname; must not be served by anything else; a non-expired CloudOps certificate must cover it (zone certificate preferred) |
| `--owner-emails A,B` | `CLOUDOPS_OWNER_EMAILS` (lower-cased, no spaces) | email list |
| `--access-team T.cloudflareaccess.com` | `CLOUDOPS_ACCESS_TEAM_DOMAIN` | `<team>.cloudflareaccess.com` |
| `--access-aud TAG` | `CLOUDOPS_ACCESS_AUD` | 16–128 alphanumerics |
| `--mcp-hostname HOST\|none` | `CLOUDOPS_MCP_HOSTNAME` (`none` removes it); writes `_panel-mcp.conf` (or removes it) | lower-case hostname, not the panel's; must not be served by anything else; a non-expired CloudOps certificate must cover it; `cloudflare-realip.conf` must list Cloudflare's ranges (§14, D-31) |
| `--access-mode cloudflare\|direct` **[branch only]** | `CLOUDOPS_ACCESS_MODE` | — |
| `--remember-days 0-90` **[branch only]** | `CLOUDOPS_REMEMBER_DAYS` | 0–90 |
| `--two-factor required\|off` **[branch only]** | `CLOUDOPS_TWO_FACTOR` | — |

Preflight: root; user `cloudops` exists (`install-agent.sh` first); group `www-data` exists and
`www-data` is **not** a member of group `cloudops`; `cloudops-agent.service` and `mysql.service`
active; `/usr/bin/php8.3`, `/usr/sbin/php-fpm8.3`, `/usr/local/bin/composer` present; the bridge
include present.

**`--apply` steps**:

1. **Database**: `CREATE DATABASE IF NOT EXISTS cloudops_panel` (utf8mb4, `utf8mb4_0900_ai_ci`),
   `CREATE USER IF NOT EXISTS 'cloudops_panel'@'localhost' IDENTIFIED WITH auth_socket AS 'cloudops'`,
   `GRANT ALL` on it. No password exists.
2. **Layout**: `/srv/cloudops/panel` and `releases/` `0710 cloudops:www-data` (Nginx may traverse,
   not list); `shared/`, `shared/tmp`, `.cache/composer` 0750; `shared/transfer` **0700** (the
   agent refuses it otherwise); `shared/storage/{app/public, app/private, framework/{cache/data,
   sessions, views, testing}, logs}`.
3. **Release** `releases/<UTC id>`: the tarball extracted **as `cloudops`** (refused without
   `public/build/manifest.json`), `storage` → `shared/storage`, `.env` → `shared/.env`.
4. **`.env`**: created from `.env.example` on the first install (kept afterwards), mode 0600;
   `APP_URL=http://localhost:8000` (an old default) becomes `http://127.0.0.1:8090`; the flags'
   values are written (`set_env`: replace or append).
5. `composer install --no-dev --optimize-autoloader` as `cloudops` (umask 027).
6. `artisan key:generate` **only while `APP_KEY` is empty** (generated once, never on later
   releases).
7. `artisan migrate --force`, `artisan cloudops:domains:adopt` (the agent's managed domains become
   verified domains of the first hosting account), `artisan optimize` — all as `cloudops`.
8. **Permissions**: the release private to `cloudops` (`u=rwX,g=rX,o=`, release directory group
   `www-data` 0710); only `public/` is group `www-data`.
9. **Switch**: `current` → the new release (symlink + `mv -T`).
10. **Services**: writes `/etc/cloudops/panel/php-fpm.conf` (tested with `php-fpm --test` first) and
    the units `cloudops-panel-fpm.service`, `cloudops-panel-worker.service`,
    `cloudops-panel-scheduler.{service,timer}`; enables and restarts FPM; `artisan queue:restart`
    (a worker running a deployment finishes it first), starts the worker; enables the timer.
11. **Sites**: `_panel.conf` (`127.0.0.1:8090`) and, with a public hostname (flag or existing
    `CLOUDOPS_PANEL_HOSTNAME`), `_panel-public.conf` — each under the Nginx lock, `nginx -t`
    first, previous file restored on failure, graceful reload. In direct mode the Cloudflare ranges
    are copied from the agent's `cloudflare-realip.conf` into the site **at install time**: run
    `--apply` again after the agent updates that file **[branch only]**.
12. **Retention**: keeps the 3 newest panel releases.
13. Runs `--verify`.

**`--verify` checks**: `shared/.env` `cloudops:cloudops 600`; `DB_PASSWORD` empty; `cloudops_panel`
on `auth_socket`; `artisan cloudops:agent:check` succeeds as `cloudops`; `www-data` not in group
`cloudops`; `/srv/cloudops/panel` `cloudops:www-data 710`; `bootstrap/cache/config.php` private
(`6x0`/`7x0` without world access); user `nobody` cannot read the panel's code; FPM and worker units
active, timer active; FPM socket `www-data:www-data 660`; the panel listens on `127.0.0.1:8090`
only and no PHP process listens on the network; `GET /up` → 200; an unsigned webhook → 403; for the
public site: the right site file (Access required, or in direct mode the Cloudflare-only rule),
HTTP → HTTPS 301, a request from an address that is not Cloudflare's and without a token → 403, a
forged Access token or `CF-Connecting-IP` → 403, the managed certificate served; Access configured
(warning if not) or, in direct mode, `CLOUDOPS_OWNER_EMAILS` set.

### 3.9 Upgrades

| Part | How |
|---|---|
| **Agent** | Build the new binary, then `install-agent.sh --apply --binary … --sha256 …`. The unit restarts the agent; at start it refreshes every pool, site, logrotate entry and Node.js unit to what the new version renders (only when different, through `php-fpm --test`/`nginx -t`), re-maps hostnames to live certificates and rewrites the manifest (§2.6). `agent.json` is never overwritten: add new keys by hand when needed. Then `install-agent.sh --verify` |
| **Panel** | `package-panel.sh` → copy → `install-panel.sh --apply --tarball … --sha256 …` with the same options. A new release is built beside the live one, migrated, optimised, then switched atomically; `queue:restart` lets a running deployment finish; 3 releases kept. Rolling back the panel means pointing `current` to the previous release by hand (no panel rollback command), with care for migrations |
| **Host packages** | Ubuntu updates as usual (the distro FPM stays disabled; NodeSource stays pinned to `nodejs`). `bootstrap-host.sh --verify` re-checks the end state |
| **Contracts** | Change `contracts/`, refresh the agent's embedded copy, rebuild the agent, update `panel/tests/Unit/ContractTest.php` |

### 3.10 Uninstall — `scripts/uninstall.sh`

```
sudo bash uninstall.sh --dry-run [--purge]
sudo bash uninstall.sh --apply --confirm=uninstall-cloudops [--purge]
```

Removes what CloudOps created, in this order:

1. every application through the agent's own operations: workers to 0, scheduler off, its
   database dropped (`db.delete`), then `app.delete` (Linux user, files, pool, Nginx site,
   logrotate entry, Node.js units, host certificates); its backups stay under
   `/var/lib/cloudops/backups` unless `--purge`;
2. the panel: its units, the loopback site `_panel.conf` (`nginx -t` before the reload, restored on
   failure), `/etc/cloudops/panel`, `/srv/cloudops/panel`; with `--purge`, the database
   `cloudops_panel` and its user;
3. the CloudOps PHP-FPM masters, the bridge `/etc/nginx/conf.d/zz-cloudops.conf` (`nginx -t`, then
   reload), the TLS timer and service, the agent unit and binary, `/etc/cloudops` (certificates,
   tokens, remaining sites such as `_panel-public.conf` included), tmpfiles and logrotate entries,
   `/run/cloudops`;
4. MySQL: `DROP USER cloudops_admin`;
5. the `cloudops` user and group; `/srv/cloudops` if empty.

Kept unless `--purge`: `/var/lib/cloudops` (backups, deployment records), `/var/log/cloudops`, the
panel database. Never touched: `/etc/nginx` apart from the bridge, the firewall, port 443,
packages (undo the bootstrap per `docs/BOOTSTRAP.md`), `debian-sys-maint`'s authentication,
CloudForge.

### 3.11 Repository tools

- `scripts/secret-scan.sh [--history]`: fails when a credential-shaped string (GitHub tokens,
  private keys, AWS keys, Slack, Stripe live keys, Google API keys, Cloudflare token assignments)
  or a forbidden file (`.env`, `.env.*` except `.env.example`, `id_rsa`, `id_ed25519`, `id_ecdsa`,
  `*.pem`, `*.key`, `token_*.md`, `*.token`, `cloudflare-token`) is tracked (or, with `--history`,
  anywhere in the history). It prints the type, file and line or commit, never the value.
- `scripts/vps-audit.sh` (v1.1): strictly read-only audit of an existing server (Debian/Ubuntu and
  RHEL families, x86_64 and ARM): no writes, no service changes, no package changes, no network
  calls, never prints secrets. Run as `ssh root@server 'bash -s' < scripts/vps-audit.sh > report.txt`.

### 3.12 Continuous integration — `.github/workflows/ci.yml`

Triggers: push to `main`, every pull request, manual dispatch; `contents: read`; one run per ref.

| Job | Steps |
|---|---|
| Repository hygiene | `secret-scan.sh --history`; every text file committed with LF; shell scripts executable and parsing; ShellCheck; no forbidden component in the bootstrap script |
| Detect components | decides whether the agent and panel jobs run |
| Agent (Go) | `gofmt`, `go vet`, golangci-lint v2.14.0, `go test -race -count=1 ./...`, build for `linux/arm64` with `CGO_ENABLED=0` |
| Agent integration | builds a `linux/amd64` agent, installs it with `install-agent.sh` on the runner, runs `agent/test/integration-m1.sh --no-ready` (real cross-user peer credentials) |
| Panel (Laravel) | PHP 8.3, MySQL 8.0 service; `composer validate --strict`, `composer install`, `php -l` on every PHP file, Pint (`--test`), PHPStan/Larastan, Node 22 + `npm ci && npm run build` (must produce `public/build/manifest.json`), Pest (with `.env.example`, TCP instead of the socket) |

There is no release workflow: agent binaries and panel tarballs are built and installed by hand.

### 3.13 Server test suites

`agent/test/run-server-suites.sh [suite …]` (from a workstation, with `CLOUDOPS_SSH=user@server`,
`CLOUDOPS_SSH_KEY=<key file>`, optional `GH`, `FIXTURE_REPO`) copies `agent/test` and `contracts/`
to the server, creates the disposable `test-laravel` fixture (adds its **public** deploy key to the
fixture repository, read-only, with the owner's `gh` login), runs the suites, and always removes
the fixture and the key: production keeps no test application. Suites, in default order: `m1`
(socket boundary), `m2` (provisioning), `panel`, `m3` (deployment and rollback), `webhook`, `db`,
`workers`, `backup`, `remote` (R2; BLOCKED without saved settings), `auth`, `tls`, `dns`, `files`,
`import`, `acceptance` (the 26 V1 items), `hosting` (`run-integration-hosting.sh`), `node`
(`run-integration-node.sh`). Output per suite: `/tmp/cloudops-suite-<suite>.out` on the
workstation. Panel tests: `panel/tests/Feature/*` and `panel/tests/Unit/*` (Pest), run against a
contract-checked simulated agent.

---

## 4. Access and authentication

Sources: `docs/PANEL-ACCESS.md`, `panel/app/Auth/*.php`, `panel/app/Http/Middleware/*.php`,
`panel/app/Http/Controllers/Auth/*.php`, `panel/app/Http/Controllers/InvitationController.php`,
`panel/app/Http/Controllers/AccountController.php`, `panel/app/Policies/*.php`,
`panel/app/Providers/AppServiceProvider.php`, `panel/app/Support/Access.php`,
`panel/app/Http/Controllers/WebhookController.php`, `panel/app/Webhooks/Signature.php`,
`panel/bootstrap/app.php`, `panel/routes/web.php`, `panel/config/cloudops.php`,
`panel/config/session.php`, `panel/.env.example`, `scripts/install-panel.sh`.

### 4.1 The two panel sites

| Site | Address | Who reaches it | FastCGI marker | Access check |
|---|---|---|---|---|
| Loopback | `http://127.0.0.1:8090` (`_panel.conf`) | the server itself, or an SSH tunnel (`ssh -L 8090:127.0.0.1:8090 …`) | `CLOUDOPS_LOOPBACK=1` | never checked; the owner setup is never offered here |
| Public | `https://<CLOUDOPS_PANEL_HOSTNAME>` (`_panel-public.conf`) | browsers through Cloudflare | `CLOUDOPS_PUBLIC=1` | depends on the access mode |

The markers are set by Nginx in the FastCGI parameters, which no client can set. Static assets
(`/build/*`, `favicon.ico`) are served by Nginx directly and hold no data. Webhooks
(`/hooks/{github|gitlab}/{slug}`) are routed outside the `web` middleware group (no session,
cookie, CSRF or Access check; the provider signature is the authentication).

### 4.2 Two access modes

| | **Behind Cloudflare Access** (default; `main` and this branch) | **Direct mode** **[branch `no-cloudflare-access` only]** |
|---|---|---|
| Setting | `CLOUDOPS_ACCESS_MODE` unset or any value other than `direct` (fails safe) | `CLOUDOPS_ACCESS_MODE=direct` (installer `--access-mode direct`) |
| Cloudflare | DNS proxied; a Zero Trust Access application on the panel hostname (e.g. One-time PIN or Cloudflare login; policy listing allowed emails) | DNS proxied; **no** Access application |
| Nginx public site | every connection reaches the panel | only connections whose TCP peer (`$realip_remote_addr`, before `CF-Connecting-IP` replaces it) is in Cloudflare's published ranges; any other gets **403** before PHP |
| Panel gate | every request must carry a valid Access token (§4.3), then password + authenticator | password + authenticator (or password only, §4.7) |
| Owner account in the browser | `/setup` for a request whose Access-verified email is in `CLOUDOPS_OWNER_EMAILS` | `/setup` with an email in `CLOUDOPS_OWNER_EMAILS` **and** a one-time setup code issued on the server |
| Invitations | accepted only by the address Access verified (it must equal the invited email) | the link alone: whoever opens it first creates the account (it works once, expires, can be revoked) |
| "Remember this device" | offered only if `CLOUDOPS_REMEMBER_DAYS` > 0 (the setting exists only on this branch) | offered when `CLOUDOPS_REMEMBER_DAYS` > 0 |

On `main`, the configuration has no `mode`, `two_factor` or `remember_days` keys: the panel always
requires the Access token on the public site, the authenticator at sign-in, and offers no
"Remember this device".

### 4.3 Cloudflare Access verification (default mode)

`panel/app/Http/Middleware/VerifyCloudflareAccess.php`, `panel/app/Auth/AccessJwt.php`.
Prepended to the `web` group:

1. Loopback site → pass. Direct mode → pass **[branch only]**.
2. If `CLOUDOPS_ACCESS_TEAM_DOMAIN` or `CLOUDOPS_ACCESS_AUD` is empty: on the public site, **every
   request is refused (403, "The panel is not open yet: Cloudflare Access is not configured")**
   — fail closed; outside both sites (development and tests only) → pass.
3. The `Cf-Access-Jwt-Assertion` header must be a JWT with `alg = RS256` and a `kid`, signed by one
   of the team's public certificates (fetched from `https://<team>/cdn-cgi/access/certs`, cached
   one hour, refreshed once on an unknown `kid`), with: `aud` containing the configured AUD tag,
   `iss = https://<team>`, `type` absent or `app` (a login-redirect `meta` token is refused), `exp`
   in the future and `nbf` not in the future (30 s leeway). Otherwise 403 ("This panel is reached
   through Cloudflare Access").
4. The verified `email` claim (lower-cased) is kept on the request (`access_email`) for the owner
   setup and invitations.

Owner actions (Cloudflare side, `docs/PANEL-ACCESS.md` §5): add each invited person's email to the
Access policy before they open the invitation; for GitHub/GitLab push webhooks to reach the panel,
add a second Access application on `<panel host>/hooks` with a **Bypass** policy (Everyone) —
webhooks are signed, but without the bypass Access blocks them.

### 4.4 Direct mode **[branch `no-cloudflare-access` only]**

`panel/app/Auth/PanelAccess.php`, `panel/app/Auth/SetupCode.php`, `scripts/install-panel.sh`
(`cloudflare_only_geo`, `write_public_site`), `docs/PANEL-ACCESS.md` §7.

- Install: `install-panel.sh … --public-hostname panel.example.com --owner-emails owner@example.com
  --access-mode direct [--remember-days 30] [--two-factor off]`.
- The panel hostname **must stay proxied** (orange cloud), otherwise Nginx refuses everyone; SSL/TLS
  Full (strict) for that hostname.
- The Cloudflare ranges are copied into the site when the installer runs; after the agent updates
  `/etc/cloudops/nginx/cloudflare-realip.conf`, run `install-panel.sh --apply` again.
- **Setup code** (`php artisan cloudops:setup-code`, as `cloudops`): refused unless direct mode, no
  account exists, and `CLOUDOPS_OWNER_EMAILS` is set. It prints a code of four groups of five
  characters from `ABCDEFGHJKMNPQRSTUVWXYZ23456789` (about 99 bits), valid **24 hours**, usable
  **once**. Only its SHA-256 is kept (in the cache; case, spaces and dashes ignored); issuing a new
  code replaces the previous one; it is forgotten when the account is created. **5 wrong attempts
  (any email/code combination, from anyone) lock the setup for 15 minutes**; an unknown email and a
  wrong code get the same answer. Audit events `panel.owner.setup_code issued`,
  `panel.owner.setup invalid_code|throttled`.

### 4.5 Owner account creation

**In the browser** (`SetupController`): `/setup` exists only while **no account exists**, only on
the public site, and only for a request that proves ownership (§4.2); everyone else gets **404**.
The login page redirects to `/setup` when it is open.

1. Name (≤ 80) and password (**at least 16 characters**, ≤ 1024, confirmed). Direct mode also asks
   the email and the setup code.
2. Authenticator (unless password-only): a 160-bit TOTP secret is generated and kept encrypted in
   the session (pending 15 minutes); the page shows a QR code rendered as inline SVG on the server
   (no script, no third party) and the secret in groups of four; a valid code confirms it.
3. The account is created under a cache lock, in a transaction, only if no user exists: `is_admin =
   true`, attached as **owner** of the first hosting account ("Main", created if needed). Behind
   Access its email is the Access-verified one.
4. **8 recovery codes** are shown once (`/setup/done`), then the dashboard. Audit event
   `panel.owner.setup` (`ok` or `ok_password_only`), activity `auth.setup`.

**On the terminal**: `php artisan cloudops:owner:create <email> [--name=Owner]` — only while no
user exists; prompts for the password (≥ 16) twice and enrols an authenticator on the terminal
(prints the `otpauth://` URI and the secret; three attempts to type a valid code); creates an
administrator and owner of "Main"; prints the recovery codes. (This command always enrols an
authenticator, even when `CLOUDOPS_TWO_FACTOR=off`.)

There is no web page to enrol or change an authenticator: `php artisan cloudops:owner:reset-2fa
<email> --confirm=<email>` enrols a new one, replaces the recovery codes, ends every session of the
user and (branch) clears the remember token.

### 4.6 Sign-in

`LoginController`, `TwoFactor`, `Totp`, `RecoveryCodes`.

1. **Password** (`POST /login`): email + password. The password hash is checked even for an
   unknown email (constant timing). Refused with one generic message ("These credentials do not
   match") when the email is unknown, the password is wrong, or — when the authenticator is
   required — the account has no authenticator. **Per-account limit**: 5 failures → locked
   **5 minutes** (`login|<email>`); per-address limit: 20 requests a minute (`throttle:login`).
2. **Second factor** (`/login/two-factor`, the pending login is valid 5 minutes): a 6-digit TOTP
   code (RFC 6238, HMAC-SHA1, 30-second steps, ±1 step of drift; a step at or before the last used
   one is refused, so **a code works once**), or a **recovery code** (`xxxxx-xxxxx`, base32
   lower-case; consumed when used; the list is bcrypt-hashed). Verification is serialised per user
   (row lock). **Per-account limit**: 5 failures → locked **15 minutes**.
3. On success: `Auth::login`, session regenerated, audit `panel.login ok` (`ok_recovery_code`,
   `ok_password_only`, `…_remembered`), activity `auth.signin`, redirect to the intended page.
4. **Sign out** (`POST /logout`): session invalidated, CSRF token regenerated; signing out also
   cycles the account's remember token, so every remembered device is forgotten.

### 4.7 Password-only sign-in **[branch `no-cloudflare-access` only]**

`CLOUDOPS_TWO_FACTOR=off` (installer `--two-factor off`; any other value keeps the authenticator):
the owner setup and invitations create accounts **without** an authenticator (no QR code, no
recovery codes), sign-in asks only the password, and "Remember this device" moves to the password
form. In direct mode the password is then the only gate (≥ 16 characters, rate-limited per account
and per address, reachable only through Cloudflare). Turning it back to `required` makes accounts
without an authenticator unable to sign in until one is enrolled with `cloudops:owner:reset-2fa`.

### 4.8 "Remember this device" **[branch `no-cloudflare-access` only]**

When `CLOUDOPS_REMEMBER_DAYS` is 1–90 (clamped; 0 = not offered), a checkbox on the last sign-in
step sets Laravel's remember cookie for that many days (Secure on HTTPS, HttpOnly,
SameSite=Strict). Signing out, or `cloudops:owner:reset-2fa`, forgets every remembered device of
the account.

### 4.9 Sessions, cookies and CSRF

| Setting | Value |
|---|---|
| Driver | `database` (table `sessions`), `SESSION_ENCRYPT=true`, lifetime **60 minutes** (`SESSION_LIFETIME`, `.env.example`) |
| Cookie | `HttpOnly` (default), `SameSite=Strict` (`SESSION_SAME_SITE` default `strict`), **`Secure` whenever the request came over HTTPS** (`SecureSessionCookie` middleware, before the session starts); the loopback HTTP site keeps working |
| CSRF | Laravel's token on every form (webhooks excepted) |
| Flashing | `current_password`, `password`, `password_confirmation`, `token`, `access_key_id`, `secret_access_key`, `identity` are never put back into the session after a refused form (`bootstrap/app.php` `dontFlash`) |
| Trimming | the `content` field (File Manager editor, `.env` editor) is saved byte for byte (excluded from `TrimStrings`) |
| Pages | `Cache-Control: no-store, private` on every page; the activity counter polls only while something runs, so an idle page never keeps a session alive |

### 4.10 Security headers

`SecurityHeaders` middleware (appended to `web`):

- `Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'
  data:; media-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri
  'none'` — no inline script, style or event handler anywhere (the views declare behaviour with
  `data-*` attributes; `tests/Feature/DesignSystemTest.php` scans every view). The File Manager's
  editor runs CodeMirror in a shadow root (constructable stylesheets are allowed by the CSP).
  `media-src 'self'` lets the video guide (§5.23) play its video and subtitles from the panel.
- `Cache-Control: no-store, private`.
- `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()`.
- From the Nginx panel sites: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: same-origin`; on the public site `Strict-Transport-Security: max-age=31536000`.

### 4.11 Invitations

`InvitationController` (administrators, `can:admin`, `throttle:20,1`), `InvitationAcceptController`,
`panel/app/Models/Invitation.php`.

- **Invite** (Accounts → Invite someone): email, hosting account, role (owner, developer, viewer),
  validity 1–7 days, optional "platform administrator". Refused if the email already signs in. A
  newer invitation for the same address **revokes** the pending one.
- The token is 32 random bytes, URL-safe base64 (43 characters); **only its SHA-256 is stored**.
  The link `APP_URL/invitations/accept#<token>` is shown **once**, on a page served with
  `Cache-Control: no-store`. The panel sends no email: the administrator sends the link.
- The token sits after `#`: browsers never send it, so it never reaches Nginx, Cloudflare or a log.
  A small script copies it into the form, which posts it.
- **Accept** (`/invitations/accept`, `throttle:login`): code, name, password (≥ 16, confirmed);
  behind Access (public site) the Access-verified email must equal the invited one (otherwise
  refused, audit `wrong_address`); then the authenticator step (as for the owner) and 8 recovery
  codes. The account is created **in the transaction that marks the invitation accepted**, so it
  works once; refused if expired, revoked, used, or if the address already has an account.
- **Revoke**: Accounts → Invitations (`DELETE /accounts/invitations/{id}`).
- Statuses: `pending`, `accepted`, `revoked`, `expired`.

People can also be created on the terminal: `php artisan cloudops:user:create <email> [--name=]
[--account=<name or id>] [--role=developer] [--admin]` (password prompted, authenticator enrolled
on the terminal).

### 4.12 Roles and authorization

**Platform administrator** (`users.is_admin`): every hosting account and the server itself (server
health and capacity, conflict scan, managed-domain verification and suspension, securing domains on
the HTTPS page, renewing every certificate, hosting accounts and invitations, backup storage, kept
backups). Gate `admin`.

**Hosting-account roles** (`hosting_account_user.role`, `HostingAccount::ROLES`):

| Ability | Owner | Developer | Viewer | Policy |
|---|---|---|---|---|
| `view` (overview, deployments, domains tab, workers tab, backups tab, jobs) | yes | yes | yes | `ApplicationPolicy::view`, `DomainPolicy::view` |
| `operate` (deploy, revert, files, environment, settings, domains changes, database create/rotate, workers, logs, certificates, backups, restore, R2 copy/check/bring back, domain secure/records/addresses) | yes | yes | no | `::operate` |
| `delete` (delete or suspend/resume a website, drop a database, delete a backup or R2 copy, connect/disconnect a domain's DNS token, stop managing a domain) | yes | no | no | `::delete` |
| `admin` (domain verify, domain suspend) | administrators only | | | `DomainPolicy::admin` |

Gate `create-website`: the user has at least one account where they are owner or developer
(required for New website, Import, adding a managed domain).

**`AuthorizeWebsite` middleware** — one fail-closed boundary for every route with an
`{application}`, `{deployment}`, `{job}` or `{domain}` parameter (appended to `web`, after route
binding):

- A website, domain, deployment or job **outside the user's accounts answers 404** (as if it did
  not exist); inside, the route's ability must be allowed, otherwise **403**.
- A route about a website or domain that is **missing from the ability map is refused** (403): new
  routes stay closed until listed (`tests/Feature/IsolationTest.php` sweeps every route).
- A server-level job (no website: securing a domain, renewing certificates) is visible to its
  requester and to administrators only.

| Route name (pattern) | Ability |
|---|---|
| `applications.show`, `deployments.index`, `deployments.show`, `domains.index`, `workers.show`, `backups.index`, `jobs.show`, `jobs.status` | `view` |
| `deployments.store`, `deployments.revert`, `domains.*`, `environment.*`, `settings.*`, `databases.*` (except destroy), `workers.*`, `logs.*`, `files.*`, `certificates.*`, `backups.*` (except below), `jobs.cancel` | `operate` |
| `applications.destroy`, `applications.suspend`, `applications.resume`, `databases.destroy`, `backups.destroy`, `backups.remote.destroy` | `delete` |
| `managed.show`, `managed.check` | `view` (domain) |
| `managed.secure`, `managed.records.*`, `managed.hostnames.*` | `operate` (domain) |
| `managed.dns.*`, `managed.destroy` | `delete` (domain) |
| `managed.suspend`, `managed.verify` | `admin` (domain) |

**Scoped lists** (`App\Support\Access`, model scopes `visibleTo`): the dashboard, Websites,
Activity (jobs, deployments, backups and the running counter), the audit log (a member sees their
accounts' entries — deleted websites included — and their own sign-ins), the HTTPS page (a member
sees only their websites' hostnames, the domains and certificates covering them, no last run) and
the Domains page.

**Information hiding**: a hostname used by another website is refused naming that website only when
the user may see it; for non-administrators, agent `conflict` refusals read "That is already in use
on this server" and other refusals "The server refused: …" (administrators see the agent's code
and message).

**Hostname rules for members** (`Access::domainRefusal`): anyone but an administrator can only give
a website an address under a **verified** managed domain of the website's own account; an address
under another account's verified domain, or a suspended domain, is refused for everyone.

### 4.13 Rate limits

| Limit | Key | Value |
|---|---|---|
| `throttle:login` (setup, login, two-factor, invitation pages' POSTs) | per IP | 20 / minute |
| Password failures | per email | 5, then 300 s |
| Second-factor failures | per user | 5, then 900 s |
| Setup code failures **[branch only]** | global | 5, then 900 s |
| Webhooks (`throttle:webhooks`) | per IP | `CLOUDOPS_WEBHOOKS_PER_MINUTE` (30) / minute |
| Managed domain page and "Check again" | per user | 30 / minute |
| Invitations (create) | per user | 20 / minute |
| Backup storage: test, save | per user | 10 / minute |
| Backup storage: show key, import key, new key, forget key | per user | 5 / minute |
| Backup storage: activate key | per user | 10 / minute |
| Kept backups: verify an R2 copy | per user | 10 / minute |

### 4.14 Webhook signatures

`POST /hooks/{github|gitlab}/{slug}` (`WebhookController`, `Signature`), the only route meant for
machines:

- Body limit 1 MiB (413). **GitHub**: `X-Hub-Signature-256: sha256=<hex>` must equal the
  HMAC-SHA256 of the raw body with the website's secret. **GitLab**: `X-Gitlab-Token` must equal the
  secret. Both compared in constant time.
- An unknown website and a bad signature get the **same 403** ("invalid signature"), so the
  endpoint does not reveal which websites exist. Nothing is recorded before the signature is valid;
  payloads are never stored.
- The delivery id (`X-GitHub-Delivery` / `X-Gitlab-Event-UUID`, or the body's SHA-256 when missing)
  is unique per provider: a replay answers 200 "duplicate delivery ignored".
- `ping` → 200 "pong"; events other than `push`/`Push Hook` → 202 ignored; invalid JSON → 400;
  upload websites → 202 ignored; a push to another branch → 202 ignored; a branch deletion
  (`deleted: true` or `after` = 40 zeros) → 202 ignored; otherwise a deployment is queued (trigger
  `webhook`, actor `webhook:<provider>`) → 202 with the deployment id.
- The per-website secret (64 hex characters) is generated at creation, stored **encrypted** with
  the panel's `APP_KEY`, hidden from serialisation, and shown only on the server:
  `php artisan cloudops:app:webhook <slug> [--rotate]` (rotation invalidates the old one at once).
- Webhook deployments run migrations only when the website's `migrate_on_deploy` is on.
- Every delivery is recorded in `webhook_deliveries` with its outcome (`received`, `queued`,
  `ping`, `ignored_event`, `invalid_payload`, `ignored_source`, `ignored_branch`,
  `ignored_deletion`).

### 4.15 Audit trails of the panel

| Trail | Table / file | Content |
|---|---|---|
| **Activity log** (shown as Activity → Audit log) | `activity_log` | Plain-language entries: who (`user:<id>`, `webhook:github`, `cli:<os user>`, the scheduler), action (`website.*`, `deploy.*`, `files.*`, `env.*`, `database.*`, `domain.*`, `workers.*`, `backup.*`, `auth.*`, `job.*`, `account.*`), summary (names only — a file path, a setting's key, a domain — **never a value**), outcome, client IP (none for queued work). Queued work is recorded under the person who asked. Kept one year (`model:prune`). Logging never breaks the action |
| **Audit events** | `audit_events` | Every agent call (`actor`, operation, outcome = `ok` or the error code), sign-ins (`panel.login`), setup, invitations, application deletion, 2FA resets, hosting jobs (`job.<type>`) |
| **Agent audit** | `/var/log/cloudops/agent-audit.log` | Every request with caller and masked parameters (§2.5) |

---

## 5. Panel features, page by page

Sources: `panel/routes/web.php`, `panel/app/Http/Controllers/*.php`, `panel/app/Applications/*`,
`panel/app/Domains/*`, `panel/app/Deployments/Deployer.php`, `panel/app/Files/*`,
`panel/app/Backups/*`, `panel/app/Jobs/**`, `panel/app/Monitoring/*`, `panel/resources/views/**`,
`docs/HOSTING-PLATFORM.md`, `docs/FILE-MANAGER.md`, `docs/MULTI-DOMAIN.md`.

Every page needs a signed-in user (§4). Every page works without JavaScript (confirmations become
plain form posts; the website wizard shows all its steps on one page). Errors from the agent are
shown in the page: administrators see `code: message`, members a neutral sentence (§4.12).

### 5.0 Navigation

Sidebar "Hosting": **Dashboard** (`/`), **Websites** (`/applications`), **Domains & SSL**
(`/domains`, and `/https`), **Activity** (`/activity`, `/activity/log`); for administrators also
**Accounts** (`/accounts`) and **Settings** (`/settings/backup-storage`, `/settings/kept-backups`).
A **New website** button appears for users allowed `create-website`. At the bottom of the sidebar,
above the signed-in person, **Video guide** (`/guide`, §5.23) is there for everyone. The top bar shows "N running"
(polling `/activity/active` while something runs) and the sign-out button.

Website tabs (`resources/views/applications/_header.blade.php`): **Overview**, **Deployments**,
**Files** (operate), **Domains**, **Environment** (operate), **Database** (operate, not for static
websites), **Workers** (Laravel only), **Logs** (operate), **Backups**, **Settings** (operate).
The header carries the **Deploy** button.

### 5.1 Dashboard — `GET /`

`DashboardController`.

| Shown | To | Source |
|---|---|---|
| Websites (the user's), with primary hostname, last health check, last deployment | everyone | `applications`, `health_checks`, `deployments` |
| Recent deployments (10) | everyone | `deployments` |
| Server details: every prerequisite check, `ready` | administrators | `system.prerequisites.read` |
| Server resources: applications/workers vs limits, databases, PHP-FPM children, memory, swap, disk, load, CPUs | administrators | `system.capacity.read` |
| Needs attention: capacity and TLS warnings, conflict-scan findings, backup-storage notes ("Backups are kept on this server only…", failing copies, disabled copies, R2 usage warnings) | administrators | `system.capacity.read`, `ConflictScanner` (`nginx.hostnames.read` + prerequisites), `tls.status`, `BackupStorage::state()/warnings()` |

No action on this page.

### 5.2 Websites — `GET /applications`

The user's websites (`Access::websites()`), with hostnames and the latest deployment. Links to each
website and to New website / Upload a ZIP.

### 5.3 New website (Git) — `GET /applications/create`, `POST /applications`

`ApplicationController::create/store`, `App\Applications\Provisioner::create`. Requires
`create-website`. A wizard: **Your website** → **Source code** → **Domain** → **Options** →
**Review and create**. Administrators see the server's capacity; the domain step suggests
`<slug>.<managed domain>` for the managed domains the user may use. Choosing "Upload a ZIP" in the
source step leads to the import (§5.4).

| Field | Validation (panel; the agent validates again) |
|---|---|
| `name` | optional, ≤ 80 characters (display only) |
| `slug` | required, `^[a-z][a-z0-9-]{1,24}[a-z0-9]$`, not `create`/`import`; the agent also refuses `agent`, `panel`, `cloudops`, an existing slug, an existing Linux user/group `co-<slug>` or directory, and a slug with kept backups (§5.21) |
| `type` | `laravel`, `php`, `static`, `nextjs`, `node` |
| `php_version` | `8.3`, required for laravel/php |
| `repository_url` | required, `https://host[:port]/path` or `git@host:path`, ≤ 300, no `..`, no credentials |
| `branch` | required, `^[A-Za-z0-9_][A-Za-z0-9._/-]{0,99}$`, no `..` (default `main`) |
| `primary_domain` | required lower-case hostname (4–253) |
| `additional_domains` | optional, separated by spaces or commas; each a valid hostname; at most 10 hostnames in all |
| `account` | the hosting account (one where the user is owner or developer; default: their first) |
| `document_root` | laravel/php: `public` or `.`; static: `.`, `public`, `dist`, `out`, `build`; ignored for nextjs/node |
| `spa_fallback` | static only |
| `memory_mb` | nextjs/node: 256, 512, 1024, 2048 |
| `health_path` | optional, `^/[A-Za-z0-9._~/-]{0,199}$`, no `..` (default `/up` for Laravel, `/` otherwise) |
| `database` | checkbox (ignored for static) |
| `migrate_on_deploy` | Laravel: run migrations on webhook deployments |
| `workers` | Laravel: 0–4, started after the first successful deployment |
| `scheduler` | Laravel: on/off, started after the first successful deployment |
| `environment` | optional extra `.env` lines `KEY=VALUE` (≤ 16 000 characters; `APP_KEY` and `***` refused) |
| `adopt_backups` | administrators: reuse the kept backups of an earlier website with this slug |

Before calling the agent, the panel refuses a hostname used by another website, or one under a
managed domain of another account / a suspended domain / (for members) not under a verified domain
of the account (§4.12).

What happens:

1. Unless `adopt_backups`, when off-server storage is connected the panel lists R2 for copies of an
   earlier website with this slug: any found refuses the name (`conflict`); a listing failure
   refuses it too ("try again in a minute").
2. **`app.create`** (§7.2): Linux user and group, directories, deploy key (ed25519, made as the
   website user), Laravel's initial `.env`, PHP-FPM pool (laravel/php), Node.js units and port pair
   (nextjs/node), certificates for hostnames under a managed domain, the Nginx site, the logrotate
   entry, the registry record. Any failure undoes everything already done, in reverse order.
3. The panel records the website (`applications`, status `created`, a new webhook secret,
   `initial_workers`/`initial_scheduler` for Laravel) and its hostnames (the first primary).
4. **DNS follows**: for each hostname under a managed domain with DNS connected, `dns.record.set`
   (A to `CLOUDOPS_PUBLIC_IP`, proxied).
5. Optional `db.create`, then the extra environment lines (`app.env.read` masked →
   `app.env.write` with `preserve_masked`).
6. Follow-up failures do not undo the website; they are shown as warnings (they can be redone from
   the website's pages). Activity `website.create`. Redirect to the Overview, which shows the deploy
   key to add to the repository (read-only), DNS to configure, then **Deploy**.

Nothing is deployed automatically for a Git website: the first deployment is started from the
website's page.

### 5.4 New website from a ZIP (import) — `/applications/import`

`ImportController`, `App\Files\ZipInspector`, `App\Jobs\Hosting\ImportWebsite`. Requires
`create-website`.

1. **Upload** (`POST /applications/import/uploads` then chunks then `/finish`): a `.zip` name (no
   control characters, ≤ 255), size 1 byte to `CLOUDOPS_FILES_MAX_UPLOAD_MB` MiB. The file is
   uploaded in **8 MiB chunks** into the panel's transfer folder under a random 32-hex id, bound to
   the user (6 hours). Each chunk must start exactly where the file ends; a chunk beyond the
   announced size is refused.
2. **Inspection** (nothing extracted; only the central directory and two small files,
   `composer.json` and `.env.example`, are read): refuses a non-ZIP, an empty archive, more than
   20 000 entries, an absolute or `..` member; ignores `__MACOSX`. Recognises **Laravel** (`artisan`,
   `composer.json` requiring `laravel/framework`, `public/index.php`), **PHP** (`public/index.php` or
   `index.php`), **static** (`public/index.html` or `index.html`), or `unknown`; finds the public
   folder, the PHP constraint, whether MySQL is used, and secrets inside the archive (`.env`,
   `auth.json`, never used). A single top folder is treated as a wrapper and stripped.
3. **Review** (`GET /applications/import/{upload}`): name, slug, type (`laravel`, `php` or
   `static` — not Next.js/Node.js), document root (`public` or `.`), PHP version, primary and
   additional domains, account, database, "create the tables" (`migrate`, needs the database),
   workers, scheduler, extra environment, `adopt_backups` (administrators). Laravel requires a
   Laravel archive; static requires an archive without PHP.
4. **Create and publish** (`POST /applications/import/{upload}`): `Provisioner::create` with
   `source = upload` (no repository; branch recorded as `upload`), then the hosting job
   `application.import`:
   1. `filesystem.upload` of the archive into `source/` as `.cloudops-import-<8 hex>.zip`
      (hidden), then the transfer file is deleted;
   2. `filesystem.extract` into `source/` with `strip_root`, as the website user, every member
      checked (§5.7), then the archive is deleted;
   3. `filesystem.detect` recognises the files again (a Laravel website must still look like
      Laravel; `unknown` fails: "no index.php or index.html");
   4. the first deployment is queued (with `migrate` as chosen).

The job page links to the deployment. Abandoned uploads are removed by `cloudops:files-clean`.

### 5.5 Website — Overview — `GET /applications/{slug}`

`ApplicationController::show` (ability `view`). Calls `app.read`, `deploy.list` (5),
`app.deploykey.read`, and `app.runtime.status` for Next.js/Node.js.

Shows: a "Publish your website" checklist for new websites (deploy key, DNS, deploy); the live and
previous release; the latest deployment (started, by, duration, status, failed step); the
Node.js process state (state, active slot, memory, restarts) or the published folder (static);
the latest health check; the 6 latest activity entries; **Connection details**: the deploy key
(public half and fingerprint, with a copy button and the instruction to add it as a **read-only
deploy key**), the push webhook URLs `APP_URL/hooks/github/<slug>` and `APP_URL/hooks/gitlab/<slug>`
(the secret is shown only on the server: `cloudops:app:webhook`), whether webhook deployments run
migrations, and the system user `co-<slug>`. Next.js/Node.js websites have a **Restart** button
beside Deploy (§5.14).

### 5.6 Deployments — `/applications/{slug}/deployments`, `/deployments/{id}`

`DeploymentController`, `Deployer`, `RunDeployment`.

| Action | Route | Ability | Inputs | What happens |
|---|---|---|---|---|
| List | `GET …/deployments` | view | — | the panel's 50 latest deployments and the agent's `deploy.list` (20): live release, retained releases |
| **Deploy now** | `POST …/deployments` | operate | `migrate` (checkbox "Update the database structure"), `skip_assets` ("Skip the front-end build") | refused while suspended; a `pending` deployment is recorded (trigger `manual`, ref = the website's branch, `migrate` = checkbox or the website's `migrate_on_deploy`, `build_assets` = not skipped) and `RunDeployment` queued; redirect to its page; activity `deploy.start` |
| Deployment page | `GET /deployments/{id}` | view | — | status, steps (name, status, duration, detail), error step and message, the agent's log tail (`deploy.read`, secrets masked); the page refreshes every 5 seconds while the deployment runs |
| **Revert** | `POST …/revert` | operate | `release` (optional release id; default: the release before the live one) | `deploy.revert` synchronously; recorded as a deployment with trigger `revert`; activity `deploy.rollback` |

The queue worker claims a `pending` deployment (a job delivered twice never deploys twice), calls
`deploy.run`, and copies the agent's record (id, status, commit, release, steps, error) onto the
row. On success the website's `current_release` and status (`deployed`) are updated and, the first
time, the queue workers and scheduler chosen at creation are started (`worker.apply`,
`scheduler.apply`). An agent refusal (`busy`: another deployment or change was running) or an
interrupted job marks it `failed` (error step `agent` or `queue`). The outcome is logged under the
person (or push) that asked. Pipeline details: §6.

### 5.7 Files (File Manager) — `/applications/{slug}/files`

`FileController`, `App\Files\Areas`, `App\Files\Transfers`, `FileOperation` job; agent
`filesystem.*` (§7.11); `docs/FILE-MANAGER.md`. Ability `operate` for every route.

**Areas**:

| Area | Folder | Use |
|---|---|---|
| Website files (`source`) | `<app>/source` | the website's own files; upload websites are published from here ("Publish changes" = a deployment). Created by the first upload |
| Live version (`live`) | the release `current` points to | what visitors see now; a change applies at once but the next deployment replaces it (the page says so) |
| Storage (`storage`) | `<app>/shared/storage` | files kept across deployments (uploads, Laravel storage) |
| Logs (`logs`) | `<app>/logs` | deployment logs, **read-only** |

The default area is `source` for upload websites or websites never deployed, `live` otherwise.

| Action | Route | Agent operation | Notes |
|---|---|---|---|
| Browse, sort, page | `GET …/files?area=&path=&sort=&page=` | `filesystem.list` | folders first; sort by name, size or modified; 200 entries a page; protected files listed with a lock |
| Search names | same with `q` | `filesystem.search` | case-insensitive, ≤ 100 characters, at most 200 results (50 000 names visited) |
| Open in the editor | `GET …/files/edit` | `filesystem.read` | text files up to 2 MiB (by extension, valid UTF-8); binary or larger files are described, not opened; protected files refused; CodeMirror 6 with highlighting, search/replace, Ctrl+S, unsaved-changes warning |
| Save | `PUT …/files/content` | `filesystem.write` | content via a transfer file, `expected_sha256` = the hash the file was opened with: **refused (409) if the file changed since**; temporary file + rename |
| New folder | `POST …/files/folder` | `filesystem.mkdir` | `0750`, owned by the website user; an existing name is a conflict |
| New empty file | `POST …/files/file` | `filesystem.write` | |
| Rename | `POST …/files/rename` | `filesystem.rename` | never onto an existing or protected name |
| Move | `POST …/files/move` | `filesystem.move` | same area; never over a name, never a folder into itself |
| Upload (chunked) | `POST …/files/uploads`, `/uploads/{id}`, `/uploads/{id}/finish`, `DELETE /uploads/{id}` | `filesystem.upload` | file or folder upload (drag and drop), 8 MiB chunks, ≤ 1 GiB per file, "replace" option, parents created; bound to the user and website (6 h) |
| Upload (no JavaScript) | `POST …/files/upload` | `filesystem.upload` | up to 20 files of 10 MiB |
| Download | `GET …/files/download` | `filesystem.stat` + `filesystem.download` | a file, or a folder as a ZIP (protected files left out); always `Content-Disposition: attachment`, `application/octet-stream`, `nosniff` (never rendered on the panel's origin) |
| Copy, Delete, Compress, Extract | `POST …/files/{copy\|delete\|archive\|extract}` | `filesystem.copy`/`delete`/`archive`/`extract` | run as **hosting jobs** (`file.*`), followed on the job page; extract options: target folder, overwrite, strip the top folder |

Every operation runs in the agent as `cloudops-agent files-helper` **as the website user**, inside
one area (paths resolved with `openat2(RESOLVE_BENEATH|RESOLVE_NO_SYMLINKS|RESOLVE_NO_MAGICLINKS|RESOLVE_NO_XDEV)`,
or an equivalent component-by-component `O_NOFOLLOW` walk under systemd's `RestrictSUIDSGID`).
Symlinks are shown, never followed (deleting one removes the link). **Protected files** are never
read, written, downloaded, renamed, moved, copied or deleted: `.env` and `.env.*` (except
`.env.example`, `.env.dist`, `.env.sample`), `.ssh`, `.git-credentials`, `.netrc`, `.npmrc`,
`.pgpass`, `auth.json`, `.my.cnf`, `.htpasswd`, `.cloudops`, `id_rsa`/`id_dsa`/`id_ecdsa`/`id_ed25519`,
and `*.pem`, `*.key`, `*.p12`, `*.pfx`, `*.jks`, `*.keystore`, `*.gpg`, `*.asc`. A delete that would
remove one is refused as a whole. Extraction refuses absolute/`..`/duplicate members, more than
20 000 entries, more than 2 GiB expanded, a member over 10 MiB expanding more than 1000×, and
never trusts declared sizes; it skips links, devices, protected files and OS metadata; into a new
folder it is all or nothing (staging folder). Free space of 512 MiB is always kept. Activity:
`files.upload`, `files.edit`, `files.download`, `files.create`, folder/rename/move entries, and the
jobs' results.

### 5.8 Domains (website tab) — `/applications/{slug}/domains`

`DomainController`, `App\Domains\Hostnames`, `DnsCheck`, `DnsRecords`.

Shows each hostname (primary first): the DNS record it needs (`A <CLOUDOPS_PUBLIC_IP>`, or "this
server's public IPv4 address" when unset) and what public DNS answers now (status `ok`,
`cloudflare` = proxied, `elsewhere`, `missing`, `unchecked`), and its HTTPS state from `tls.status`
(served over HTTPS with which certificate; **HTTPS pending** with an **Enable now** button when it
is under a managed domain but has no certificate yet; or HTTP only).

| Action | Route | Inputs | What happens |
|---|---|---|---|
| Add a domain | `POST …/domains` | `hostname` (lower-case hostname) | refused if already on this website, 10 already, used by another website, or not allowed by the domain rules (§4.12); `app.hostnames.set` with the new list (the agent refuses a hostname another configuration or website serves, keeps the previous site if `nginx -t` fails, gives HTTPS at once under a managed domain); the panel's rows follow the agent's answer; DNS record created if DNS is connected |
| Make primary | `POST …/domains/primary` | `hostname` | reorders the list (the first is primary; the health checks use it; Laravel's initial `APP_URL` named the first) |
| Remove | `DELETE …/domains` | `hostname` | never the primary; DNS record CloudOps made deleted (never the apex or `www`) |
| Enable now (HTTPS) | `POST …/certificates` | `hostname` (must be one of the website's) | hosting job `certificate.issue` → `cert.issue` (method `origin_ca`) |

Activity: `domain.add`, `domain.remove`, `domain.primary`, `domain.dns`.

### 5.9 Environment — `/applications/{slug}/environment`

`EnvironmentController`, `App\Applications\EnvFile`; agent `app.env.read`, `app.env.write`.

- The page shows `shared/.env` **masked by the agent**: every value of a key containing KEY, SECRET,
  PASSWORD, PASS, TOKEN, PRIVATE or CREDENTIAL is replaced by `***`. The panel never sees those
  values.
- **Edit the file** (`PUT …/environment`, `content` ≤ 64 KiB): every non-blank, non-comment line
  must be `KEY=VALUE` with an upper-case key; `APP_KEY` cannot be dropped when the current file has
  one. Saved with `preserve_masked`: every `KEY=***` line keeps its current value (the n-th masked
  occurrence of a key gets the n-th current value).
- **Set one variable** (`POST …/environment/variable`): `key` `^[A-Z][A-Z0-9_]*$` (≤ 100), `value`
  ≤ 4000 without newlines; `***` refused; `APP_KEY` refused. Values made only of
  `[A-Za-z0-9_./:@+,-]` are written plain, otherwise single-quoted, or double-quoted with escapes
  when they contain a quote. **Remove one variable** (`DELETE …/environment/variable`): never
  `APP_KEY`.
- When the new values take effect (`refreshed` from the agent): a deployed Laravel website rebuilds
  its configuration cache (`artisan optimize`) and restarts its workers at once; a running
  Next.js/Node.js process restarts **without downtime** (a `NEXT_PUBLIC_*` value still needs a new
  deployment, since it is compiled in); a static website uses them at its next build; otherwise
  "from the next deployment".
- Activity records the **names** of the changed or removed keys, never values (`env.file`,
  `env.set`, `env.unset`).
- Caveat: for a **plain PHP** website the deployment does not link `.env` into the release (only
  `storage/` is linked) and its pool runs with `clear_env = yes`, so values saved here are not
  visible to the website's code unless it reads `<app>/shared/.env` itself.

### 5.10 Database — `/applications/{slug}/database`

`DatabaseController` (not shown for static websites); agent `db.status`, `db.create`, `db.rotate`,
`db.delete`.

| Action | Route | Ability | What happens |
|---|---|---|---|
| Status | `GET …/database` | operate | exists, table count, size |
| Create | `POST …/database` | operate | database and user `co_<slug>`; the password goes to `.env` only ("its credentials are in the application's .env") |
| New password | `POST …/database/rotate` | operate | new generated password written to `.env`; the website picks it up (§2.16) |
| Drop | `DELETE …/database` | delete | `confirm_database` must repeat the slug; database and MySQL user dropped |

Activity: `database.create`, `database.rotate`, `database.delete`.

### 5.11 Workers and scheduler — `/applications/{slug}/workers` (Laravel only)

`WorkerController`; agent `worker.status`, `worker.apply`, `worker.restart`, `scheduler.apply`.

| Action | Route | Inputs | What happens |
|---|---|---|---|
| Status | `GET …/workers` (view) | — | each worker unit's state, the queues, whether the scheduler entry exists |
| Apply | `POST …/workers` (operate) | `count` 0–4, `queues` (space/comma separated, each `^[a-z0-9][a-z0-9_-]{0,31}$`, ≤ 5; default `default`) | exactly `count` instances of `cloudops-<slug>-worker@.service` (0 stops them and removes the template); refused beyond `max_workers` across the server, for a non-Laravel website, before the first deployment, or while suspended |
| Restart | `POST …/workers/restart` (operate) | — | graceful restart: each worker finishes its current job first |
| Scheduler | `POST …/scheduler` (operate) | `enabled` | writes or removes `/etc/cron.d/cloudops-<slug>` (`schedule:run` every minute as the website user) |

Activity: `workers.apply`, `workers.restart`, `workers.scheduler`.

### 5.12 Logs — `/applications/{slug}/logs?source=`

`LogController` (ability `operate`); agent `logs.read` with 300 lines. Sources per type (the first
opens by default): Laravel — Laravel, PHP errors, Nginx access, Nginx errors, PHP slow requests,
Queue workers; PHP — Nginx access, PHP errors, Nginx errors, PHP slow requests; static — Nginx
access, Nginx errors; Next.js/Node.js — Node.js, Nginx access, Nginx errors. Every secret value of
the website's `.env` is masked (§2.22).

### 5.13 Backups — `/applications/{slug}/backups`

`BackupController`, `RunBackupTask`, `App\Backups\RemoteBackups`; agent `backup.*`,
`backup.remote.*`.

Shows the local backups (`backup.list`: id, date, database/files/source parts, size, SHA-256,
label "Before a restore" for safety backups, "In R2" when copied), the off-server copies when R2 is
connected (`backup.remote.list` for this slug: complete or not, size, and **"Opens with"**: current
key, previous key `…xxxxxxxx`, or unknown key), and the 10 latest backup/restore runs.

| Action | Route | Ability | Inputs | What happens |
|---|---|---|---|---|
| **Back up now** | `POST …/backups` | operate | — | a `backup_runs` row (`pending`) and `RunBackupTask` on the `deployments` queue → `backup.run`; then, when off-server copies are on, `backup.remote.upload` and the retention (§2.19). Result message: parts and size |
| **Restore** | `POST …/backups/restore` | operate | `backup_id`, `confirm_restore` = slug | queued; `backup.restore` (safety backup first, live DB settings kept, health check, automatic return to the safety backup on failure); for an upload website that is not suspended, a deployment is then queued to publish the restored files |
| Delete | `DELETE …/backups` | delete | `backup_id`, `confirm_delete` = slug | `backup.delete` |
| Copy to R2 now | `POST …/backups/remote/upload` | operate | `backup_id` | for a backup taken before copies were on, or a retry; requires `canUpload()` |
| **Check** an R2 copy | `POST …/backups/remote/verify` | operate | `backup_id` | the key the copy names is picked (current or kept previous); `backup.remote.verify`: download, decrypt, compare every checksum, write nothing |
| **Bring back** an R2 copy | `POST …/backups/remote/fetch` | operate | `backup_id` | `backup.remote.fetch`: decrypted and checked, kept as a local backup (refused if it is already on the server); restore it afterwards as usual |
| Delete an R2 copy | `DELETE …/backups/remote` | delete | `backup_id`, `confirm_delete` = slug | `backup.remote.delete` (exactly its two objects) |

Nightly: `cloudops:backup --all` at 03:30 queues one backup per website. Activity: `backup.start`,
`backup.done`, `backup.restore`, `backup.restored`, `backup.delete`, `backup.remote`.

### 5.14 Settings — `/applications/{slug}/settings`

`SettingsController`, `SuspensionController`, `ApplicationController::destroy`.

| Card | Route | Ability | Inputs | What happens |
|---|---|---|---|---|
| General | `PUT …/settings` | operate | `name` (≤ 80), `repository_url` and `branch` (Git websites only; prohibited for upload websites), `health_path`, `migrate_on_deploy` | a changed repository/branch or health path goes through `app.update` (the deploy key stays; the next deployment uses the new source); name and `migrate_on_deploy` are panel-only |
| Publishing (static) | `PUT …/settings/hosting` | operate | `document_root` (`.`, `public`, `dist`, `out`, `build`), `spa_fallback` | `app.update`; the site is rewritten through `nginx -t` and **applies at once** |
| Memory (Next.js/Node.js) | `PUT …/settings/hosting` | operate | `memory_mb` 256/512/1024/2048 | `app.update`: units rewritten; a running process **restarts without downtime** |
| Restart (Next.js/Node.js) | `POST …/restart` | operate | — | `app.runtime.restart`: the other slot starts the live release, passes its health check, takes the traffic, then the old slot stops; refused when nothing runs |
| Runtime | — | — | — | process state from `app.runtime.status` |
| **Suspend** | `POST …/suspend` | delete | `confirm_suspend` = slug | `app.suspend`: every hostname answers **503** with a neutral "temporarily unavailable" page (HTTPS kept), Node.js slots stopped, queue workers stopped, scheduler entry removed; files, database, backups, certificates, settings and the PHP pool stay. While suspended, deployments, reverts, workers and the scheduler are refused, and monitoring skips the website |
| **Resume** | `POST …/resume` | delete | — | `app.resume`: the Node.js process is started and must be healthy first (otherwise the website stays suspended), then the site, workers and scheduler come back as they were |
| **Delete** | `DELETE /applications/{slug}` | delete | `confirm` = slug, `drop_database` (required when it has one), `delete_backups` | see below |

**Deletion** (`Provisioner::remove`):

1. If the website has a database and "drop the database" is not ticked: refused before anything
   changes.
2. Unless "also delete its backups" is ticked: a **final backup** is taken (`backup.run`) and, when
   off-server copies are on, copied to R2 (best effort). A failed final backup stops the deletion.
3. Workers to 0, scheduler off, `db.delete`.
4. `app.delete` (confirmation = slug): Nginx site, Node.js units, PHP-FPM pool, logrotate entry,
   root-written logs, Linux user and group (and `www-data`'s membership), `<app>`, deployment
   records, the local backups only when `delete_backups`, the registry record, host certificates no
   longer used; the manifest and the parked site are updated.
5. The panel row is deleted (hostnames, deployments, runs cascade) and DNS records CloudOps made
   for its hostnames are removed (never the apex or `www`). Activity `website.delete`.

Kept backups of deleted websites are managed in Settings → Kept backups (§5.21). R2 copies are never
deleted by deleting a website.

### 5.15 Managed domains — Domains & SSL — `/domains`

`ManagedDomainController`, `App\Domains\DomainChecker`, `Hostnames`, `DnsRecords`, `SecureDomain`
job; `docs/MULTI-DOMAIN.md`.

**List** (`GET /domains`): the managed domains the user may see, with account, state and badge.
For administrators, every domain the agent already manages (`tls.status` zones) that the panel
does not know is **adopted** into the first hosting account as verified (also done at install by
`cloudops:domains:adopt`).

**Add a domain** (`POST /domains`, `create-website`): `name` (lower-case domain), `account`.
Refused: a shared public suffix (`co.uk`, `com.au`, `co.ma`, `github.io`, `vercel.app`,
`pages.dev`, `workers.dev`, …); a domain already managed; (for members) a domain the server already
secures or related to one; a domain under a managed domain, or with a verified managed domain under
it; a domain whose addresses already serve websites of another account. **An administrator's domain
is verified at once; a member's starts unverified** (it grants nothing and blocks nobody until its
control is proven).

**Domain page** (`GET /domains/{name}`, view, 30/min; "Check again" `POST …/check`): runs the
checks live and stores the state: nameservers (public DNS; on Cloudflare when every NS ends in
`.ns.cloudflare.com`), `dns.zone.status` and `dns.records.list` when a token is connected, the zone
certificate from `tls.status`, and every website address under it (expected `A <public IP>
(proxied)`, found, status `ok`/`proxied`/`missing`/`elsewhere`/`unchecked`, HTTPS).

| State | Meaning | Next step shown |
|---|---|---|
| `unverified` | added by a member, control not proven | connect a zone-only token, or ask the administrator |
| `pending` | on Cloudflare, not secured | Secure with HTTPS |
| `verifying` | the certificate is being issued | follow the job |
| `active` | on Cloudflare, secured, every address correct | — |
| `cloudflare_error` | nameservers are not Cloudflare's, or none answer | change nameservers at the registrar |
| `ssl_error` | certificate missing or expired | secure again |
| `dns_error` | an address missing or pointing elsewhere, or a token that became broad | create the record / a narrower token |
| `suspended` | suspended by the administrator | — |

| Action | Route | Ability | What happens |
|---|---|---|---|
| **Secure with HTTPS** | `POST …/secure` | operate | refused if suspended or unverified; hosting job `domain.secure` → `tls.zone.add` (certificate for the domain and `*.domain`, then every website hostname under it gets HTTPS) |
| **Connect Cloudflare DNS** | `POST …/dns` | delete | `token` (`^[A-Za-z0-9_-]{20,200}$`) → `dns.zone.connect`; the token is never stored by the panel, flashed or logged. Connecting proves control: an unverified domain becomes **verified** unless it overlaps another account's domain or addresses (then the token is disconnected again) |
| Disconnect DNS | `DELETE …/dns` | delete | `dns.zone.disconnect`; records stay |
| Create / correct a record | `POST …/records` | operate | `hostname` under the domain → `dns.record.set` A `CLOUDOPS_PUBLIC_IP` proxied (refused without `CLOUDOPS_PUBLIC_IP` or while suspended) |
| Delete a record | `DELETE …/records` | operate | `id` (32 hex) → `dns.record.delete` (only CloudOps records) |
| Add an address | `POST …/hostnames` | operate | `label` (`@`/empty for the apex, `www`, `shop`, …) and `website` (one of the account's websites the user may operate) → `Hostnames::attach` (§5.8) |
| Move an address | `POST …/hostnames/move` | operate | removed from the first website then added to the second (same account); if the second step fails it goes back; DNS left as it is |
| Remove an address | `DELETE …/hostnames` | operate | `Hostnames::detach` |
| Verify (approve) | `POST …/verify` | admin | marks the domain verified without a token (refused on overlap) |
| Suspend / resume | `POST …/suspend` | admin | toggles `suspended_at`: existing addresses keep working; nothing can be added or secured |
| **Stop managing** | `DELETE /domains/{name}` | delete | `confirm` = the domain; refused while a website uses an address under it; for a verified domain `tls.zone.remove` (refused while a CloudOps site, such as the panel, uses its certificate), then `dns.zone.disconnect`; records at Cloudflare stay |

Activity: `domain.create`, `domain.dns`, `domain.verify`, `domain.suspend`, `domain.delete`, and
the job result.

### 5.16 HTTPS page — `/https`

`TlsController`, `RenewCertificates`/`SecureDomain` jobs; agent `tls.status`.

Shows (administrators: everything; members: only their websites' hostnames, the managed domains
those are under and the certificates covering them, without the last run): the managed domains,
the Origin CA token state (`ok`, `missing`, `invalid`), validity and renewal window, every
certificate (names, dates, days left, `valid`/`renewal_due`/`expired`, in use), every website
hostname (`https` with its certificate, `pending`, or `http`; "Other addresses" not under a managed
domain are served over HTTP only), and the last renewal run with each result.

| Action | Route | Ability | What happens |
|---|---|---|---|
| Add a domain (secure it) | `POST /https/domains` | admin | `zone` → a managed domain of the first account is created if needed (status `verifying`), then the `domain.secure` job |
| **Check and renew now** | `POST /https/renew` | admin | hosting job `certificates.renew` → `tls.renew` (what the daily timer does) |

### 5.17 Activity — `/activity`, `/jobs/{id}`

`JobController`, `HostingJobs`, `RunHostingJob`.

- **Activity** (`GET /activity`): the user's hosting jobs, deployments and backup runs in one list,
  newest first (60), with status, stage or error, requester.
- **Running counter** (`GET /activity/active`, JSON): number of queued/running operations and the 5
  latest active jobs.
- **Job page** (`GET /jobs/{id}`, view): type, resource, status, stage, progress; polls
  `GET /jobs/{id}/status` (JSON snapshot) every 1.5 s and reloads when finished; a failed job shows
  a plain-language reason and "Technical details" (secrets already masked by the agent).
- **Cancel** (`POST /jobs/{id}/cancel`, operate): only a job still `queued`; a running job is never
  interrupted ("it finishes so that nothing is left half done").

**Hosting job types** (`hosting_jobs.type`): `domain.secure` (Secure a domain), `certificates.renew`
(Check and renew certificates), `certificate.issue` (Issue a certificate), `file.extract`,
`file.archive`, `file.copy`, `file.delete`, `application.import`. One job of a type runs at a time for
the same resource: asking again while it is queued or running returns the existing job. Status:
`queued` → `running` → `successful`, `failed` or `cancelled`. `params` and `result` hold safe
metadata only, never a secret or file contents. Agent calls made by a job are audited under the
person who asked (`requested_by`). A job that dies with its worker is marked failed.

### 5.18 Audit log — `/activity/log`

`AuditController`. The `activity_log` entries the user may read (§4.15), newest first, 50 per page,
filters: website (including deleted ones), kind (`website`, `deploy`, `files`, `env`, `database`,
`domain`, `workers`, `backup`, `auth`, `job`, `account`), free text in the summary.

### 5.19 Accounts and invitations — `/accounts` (administrators)

`AccountController`, `InvitationController`.

| Action | Route | Inputs | What happens |
|---|---|---|---|
| List | `GET /accounts` | — | every hosting account with members (role) and websites; all users; websites without an account; the 20 latest invitations with status |
| Create an account | `POST /accounts` | `name` (unique, ≤ 100) | — |
| Add / change a member | `POST /accounts/{account}/members` | `email` (must already sign in; otherwise "Invite them instead"), `role` | role set or changed |
| Remove a member | `DELETE /accounts/{account}/members/{user}` | — | — |
| Move a website | `POST /accounts/move` | `website` (slug), `account` | refused while one of its hostnames is under a managed domain of another account |
| Delete an account | `DELETE /accounts/{account}` | — | refused while it has websites or managed domains |
| Invite someone | `POST /accounts/invitations` | `email`, `account`, `role`, `days` (1–7), `admin` | §4.11; the link is shown once |
| Revoke an invitation | `DELETE /accounts/invitations/{invitation}` | — | its link stops working |

Activity: `account.create`, `account.member`, `account.move`, `account.delete`, `account.invite`.

### 5.20 Settings → Backup storage — `/settings/backup-storage` (administrators)

`BackupStorageController`, `App\Backups\RecoveryKeys`, `BackupStorage` model; `docs/BACKUPS-OFF-SERVER.md`.

States: **Not configured**, **Configured, not tested**, **Connected** (passed a real test),
**Operational** (and a copy uploaded since), **Needs attention** (last test or copy failed),
**Disabled** (copies off). Opening the page refreshes the usage (objects, bytes under the prefix)
when older than 30 minutes.

| Action | Route | Inputs / validation | What happens |
|---|---|---|---|
| **Test connection** | `POST …/test` | `account_id` (32 hex) or `endpoint` (`https://<32 hex>.[eu.\|fedramp.]r2.cloudflarestorage.com`), `bucket` (`^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$`), `region` (default `auto`), `prefix` (lower-case folders ending with `/`, up to 4 levels, default `cloudops/<server hostname>/`), `access_key_id` (16–128 alphanumerics), `secret_access_key` (16–128); blank key fields use the saved ones | `backup.remote.test`; nothing saved |
| **Test and connect / save** | `POST …/` | same | the same real test first; **on failure nothing changes**; on success the settings are saved (key and secret encrypted; only the last 4 characters of the key are kept in clear as a hint). The first time, the backup encryption key is made (`backup.remote.key`) and the **recovery key page** is shown once |
| Confirm the recovery key is stored | `POST …/key/confirm` | `saved` ticked | `key_confirmed_at`; off-server copies turn **on** |
| Show the recovery key | `POST …/key/reveal` | `password` | the current key and every kept previous key, rendered directly (`no-store`), never stored in the session |
| Use a recovery key from before | `POST …/key/import` | `identity` (`AGE-SECRET-KEY-1…`), `use` = `current` or keep-to-read | as an older key (reads the copies made with it), or as the current key (new copies use it; the replaced key is kept). No key is ever discarded |
| Make a new recovery key | `POST …/key/new` | `password` | a new key, shown once, kept as **pending** (copies keep using the current key) |
| Prove and put the new key in use | `POST …/key/activate` | `saved` ticked | checks both keys (private → public), proves the new one through the bucket (encrypt, upload, read back, decrypt, compare), lists every copy and which key it needs; then, in one transaction re-checked before commit, the current key becomes a kept previous key and the new one current. Any failure changes nothing |
| Discard the new key | `POST …/key/discard` | — | the pending key is dropped |
| Forget a previous key | `DELETE …/key/kept/{id}` | `password` | only when a fresh listing shows no copy needs it (refused if the listing fails or a copy cannot be read) |
| Turn copies on / off | `POST …/toggle` | — | on requires working settings and a confirmed key; off copies nothing more and deletes nothing |
| Retention and warnings | `PUT …/limits` | `retention` 1–365 (default 14), `warn_storage_gb` (default 8), `warn_class_a` (default 800 000), `warn_class_b` (default 8 000 000) | warnings never delete anything |
| **Disconnect** | `DELETE …/` | — | erases the access key and secret from the panel; keeps the recovery key; deletes nothing in R2 |

Usage card: bytes and objects under the prefix (measured by listing) and **estimates** of this
month's Class A (writes, listings) and Class B (reads) requests made by CloudOps (not billing data;
R2's free allowance is 10 GB-month, 1 M Class A, 10 M Class B). Every change is in the activity log
(`backup.storage`), never with a value.

### 5.21 Settings → Kept backups — `/settings/kept-backups` (administrators)

`KeptBackupsController`; agent `backup.kept.list`, `backup.kept.delete`, `backup.remote.*`.

Lists the backups of websites that **no longer exist**: on this server (`backup.kept.list`, by
former website) and in R2 (copies whose slug is not a current website). Actions, each with the
former website's slug typed as confirmation (a slug that belongs to an existing website is refused:
manage it on its own page):

| Action | Route | What happens |
|---|---|---|
| Delete local kept backups | `DELETE …/local` (`slug`, optional `backup_id`, `confirm`) | one backup, or all (the folder goes with the last) |
| Check an R2 copy | `POST …/remote/verify` (`slug`, `backup_id`; 10/min) | download, decrypt with the key it names, compare checksums |
| Delete R2 copies | `DELETE …/remote` (`slug`, optional `backup_id`, `confirm`) | one copy, or every copy of that former website |

A new website **cannot silently take** the name of a deleted website with kept backups (local or in
R2): `app.create` refuses it with `conflict`; only an administrator can reuse them, by ticking
"Reuse the kept backups" (`adopt_backups`) when creating it. Anyone else is told only that the
name is in use.

### 5.22 Other routes

| Route | Purpose |
|---|---|
| `GET /up` | Laravel health route (used by `install-panel.sh --verify`) |
| `POST /hooks/{github\|gitlab}/{slug}` | push webhooks (§4.14) |
| `/login`, `/login/two-factor`, `/logout`, `/setup`, `/setup/two-factor`, `/setup/done`, `/invitations/accept`, `/invitations/two-factor` | §4 |

### 5.23 Video guide — `/guide`

`GuideController`, `resources/views/guide/show.blade.php`; no agent operation.

A video of about six minutes, narrated in French with French subtitles, for everyone signed in (any
role), linked at the bottom of the sidebar. Its chapters: discovering the panel; publishing a website
from Git (the New website wizard, the deploy key, the deployment and its steps, rolling back, a ZIP);
running a website day to day (each tab); domains, HTTPS and activity; administration (accounts,
backup storage); and handing the work to an AI agent through MCP (§14). The chapter list beside the
player jumps to each one.

| Route | Answers |
|---|---|
| `GET /guide` | the page: the player, or "not on this server yet" when `guide.mp4` is missing |
| `GET /guide/video` | `guide.mp4` (`video/mp4`), with byte ranges (`206 Partial Content`) so the player seeks |
| `GET /guide/captions` | `guide.vtt` (`text/vtt`), the French subtitles, shown by default |
| `GET /guide/poster` | `poster.jpg`, the still shown before playing |

The files are **not in the repository** (the video weighs tens of megabytes): they are copied into
`config('cloudops.guide.dir')`, by default the panel's `storage/app/guide`, which on a server is
`/srv/cloudops/panel/shared/storage/app/guide` and so survives every release (§12.8).
`chapters.json` is a list of `{"start": seconds, "title": "…"}`; anything else in it is ignored.
The routes are not MCP tools: an agent reads `cloudops_guide` instead.

---

## 6. Deployment pipeline

Sources: `agent/internal/deploy/deploy.go`, `agent/internal/deploy/node.go`,
`agent/internal/ops/deploy.go`, `agent/internal/ops/node.go`, `agent/internal/fcgi/client.go`,
`agent/internal/files/*` (publish), `panel/app/Deployments/Deployer.php`,
`panel/app/Jobs/RunDeployment.php`, `panel/app/Http/Controllers/WebhookController.php`,
`docs/02-architecture.md` §10, `docs/NODE-RUNTIME.md`.

### 6.1 How a deployment is started and queued

| Trigger | Path | Agent `trigger` | Panel `trigger` |
|---|---|---|---|
| **Deploy** button (Overview header, Deployments page) | `DeploymentController::store` → `Deployer::queue` → `RunDeployment` (queue `deployments`) | `manual` | `manual` |
| **Publish changes** (Files → Website files, upload websites) | same route | `manual` | `manual` |
| GitHub / GitLab push | `WebhookController` → `Deployer::queue` | `webhook` | `webhook` |
| Import from a ZIP (first deployment), restore of an upload website | `ImportWebsite` job / `RunBackupTask` → `Deployer::queue` | `manual` | `manual` |
| `php artisan cloudops:deploy <slug> [--ref=] [--migrate] [--no-assets] [--queue]` | runs in place (or queued with `--queue`), prints the steps; exit 1 when the release did not go live | `manual` | `manual` |
| Revert (Deployments page, `cloudops:deploy:revert`) | `Deployer::revert` → `deploy.revert` (synchronous) | `revert` | `revert` |
| Direct agent call (`cloudops-agent call deploy.run …`) | — | `api` (default) | not recorded in the panel |

- The panel records the deployment `pending` (ref = the website's branch unless given; `migrate` =
  the explicit choice, otherwise the website's `migrate_on_deploy`; `build_assets` default true),
  then the single queue worker runs deployments **one at a time** across the server. The worker
  claims the row atomically (`pending` → `running`), so a job delivered twice never deploys twice.
- The agent holds a **per-website lock**: a second deployment (or any other change of the website)
  while one runs is refused with `busy`.
- A suspended website refuses `deploy.run` and `deploy.revert` (`precondition_failed`); the panel
  refuses earlier ("resume it before deploying").
- **Disk floor**: below `deploy_min_free_mb` (default 2048 MB) free under `/srv/cloudops/apps`, the
  deployment is refused (`precondition_failed`, "nothing was changed"). A measurement failure does
  not block.
- Never retried: a deployment that did not finish is visible as failed; the owner decides whether
  to deploy again.

### 6.2 Common mechanics

- **Release id**: the current UTC time `YYYYMMDDTHHMMSSZ` (with `-N` if it exists); the release
  directory is `<app>/releases/<id>`; the record `/var/lib/cloudops/deployments/<slug>/<id>.json`;
  the log `<app>/logs/deploy-<id>.log` (root-written, group `co-<slug>`, `0640`, the last 2 MiB
  kept).
- **Every build command runs as the website user** (`co-<slug>`) in the release directory with a
  clean environment: `PATH=/usr/local/bin:/usr/bin:/bin`, `HOME=<app>`, `LANG/LC_ALL=C.UTF-8`, `CI=1`,
  `NO_COLOR=1`, `COMPOSER_HOME=<app>/.cache/composer`, `COMPOSER_CACHE_DIR=…/cache`,
  `npm_config_cache=<app>/.cache/npm`, npm notifier and fund off, `GIT_TERMINAL_PROMPT=0`,
  `GIT_CONFIG_NOSYSTEM=1`, `GIT_SSH_COMMAND=ssh -i <app>/.ssh/id_ed25519 -o IdentitiesOnly=yes -o
  StrictHostKeyChecking=yes -o UserKnownHostsFile=<app>/.ssh/known_hosts -o BatchMode=yes -o
  ConnectTimeout=20` (Next.js/static/Node.js add `NEXT_TELEMETRY_DISABLED=1`). Builds inherit the
  agent's umask `0077` (the release starts private) and the agent unit's limits (2 GiB, 150 % CPU).
- **Secret masking**: every value of `shared/.env` whose key looks secret (KEY, SECRET, PASSWORD,
  PASS, TOKEN, PRIVATE, CREDENTIAL; 6+ characters, `base64:` keys also without the prefix) is
  replaced by `***` in the log and in every step detail; ANSI colour sequences are removed.
- **Fetch (Git)**: `git -c protocol.allow=never -c protocol.https.allow=always -c
  protocol.ssh.allow=always clone --depth 1 --single-branch --no-tags --branch <ref> -- <url>
  <release>` (10 min), `git rev-parse HEAD` (the 40-hex commit is recorded), then `.git` is removed.
  Only `https://` and `git@host:path` URLs; GitHub's SSH host keys are pinned in `known_hosts` (no
  trust on first use).
- **Fetch (upload websites)**: "publish" — the files helper, as the website user, copies `source/`
  into the release with the File Manager's rules (symlinks, special and protected files left out;
  20 min); the ref is recorded as `upload`.
- **Step record**: each step has `name`, `status` (`ok`, `failed`, `skipped`), `duration_ms`,
  `detail` (masked, ≤ 300 characters); a failure records `error = {step, message}`.
- **Statuses**: `successful` (the new release is live), `failed` (it never went live; `current`
  was not changed; the release directory is removed, the log kept), `rolled_back` (it went live,
  failed after the switch, and `current` went back to the previous release; the release is kept for
  inspection).

### 6.3 Laravel and plain PHP

| # | Step | Laravel | Plain PHP | Command / detail | Timeout |
|---|---|---|---|---|---|
| 1 | `fetch` | ✔ | ✔ | clone or publish (§6.2) | 10 min (git) / 20 min (publish) |
| 2 | `validate` | ✔ | ✔ | Laravel: `public/index.php` (or `index.php` when the document root is `.`), `artisan`, `composer.json` must be regular files. PHP: `index.php` (or `public/index.php`); a document root with `index.html` and **no** `index.php` is accepted as a static PHP-type website | — |
| 3 | `link_shared` | ✔ | ✔ | `storage` → `../../shared/storage` (the release's own `storage/` removed); Laravel also `.env` → `../../shared/.env` | — |
| 4 | `environment` | ✔ | — | `shared/.env` kept; if it has no `APP_KEY`, one is generated **once** (32 random bytes, `base64:`); if there is no `.env`, the initial one is created (`APP_NAME`, `APP_ENV=production`, `APP_KEY`, `APP_DEBUG=false`, `APP_URL=http://<primary hostname>`, `LOG_CHANNEL=single`, `LOG_LEVEL=info`, `DB_CONNECTION=sqlite`, `DB_DATABASE=<app>/shared/database.sqlite`, `SESSION_DRIVER=file`, `CACHE_STORE=file`, `QUEUE_CONNECTION=sync`). An existing key is **never** replaced | — |
| 5 | `composer` | if `composer.json` | if `composer.json` | `php8.3 /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist` (skipped: "no composer.json") | 15 min |
| 6 | `npm_ci` | if `package-lock.json` and assets enabled | same | `node npm-cli.js ci --no-audit --no-fund` (skipped otherwise) | 15 min |
| 7 | `npm_build` | if a `build` script | same | `npm run build`; then `node_modules` is removed (build-time only) | 15 min |
| 8 | `storage_link` | ✔ | — | `php artisan storage:link --no-interaction` | 2 min |
| 9 | `migrate` | if requested | — | `php artisan migrate --force --no-interaction` (skipped: "migrations not requested"). **Never** `key:generate`, `migrate:fresh`, `migrate:reset`, `db:wipe`; databases are never rolled back, so migrations must stay compatible with the previous release | 10 min |
| 10 | `optimize` | ✔ | — | `php artisan optimize --no-interaction` (caches config, events, routes, views) | 5 min |
| 11 | `permissions` | ✔ | ✔ | as the website user: document root `.` → `chmod -R u=rwX,g=rX,o=` on the release; otherwise the release root `u=rwx,g=x,o=` and `chmod -R u=rwX,g=rX,o=` on the document root only (Nginx, in the website's group, reads the document root and nothing else) | 1–2 min |
| 12 | `pre_switch_health` | ✔ | ✔ | GET `<health path>` **straight to the website's PHP-FPM pool** over FastCGI with the new release's document root (`SCRIPT_FILENAME=<release>/<docroot>/index.php`, `HTTP_HOST` = primary hostname): 3 attempts, 10 s each, 1 s apart; Laravel needs **200**, PHP 200–399. Skipped for a static PHP-type release | ~33 s |
| 13 | `switch` | ✔ | ✔ | `current` → `releases/<id>` (atomic symlink swap) | — |
| 14 | `workers` | if workers > 0 | — | graceful restart of the queue workers (each finishes its job, then starts from the new release) | — |
| 15 | `post_switch_health` | ✔ | ✔ | GET `http://127.0.0.1<health path>` with `Host: <primary hostname>`, no redirect following; a `301/308` to `https://<host>/` is followed by a request to `https://127.0.0.1` with the hostname as SNI (certificate not verified); 3 attempts, 10 s each | ~33 s |
| 16 | `revert` | on failure of 15 | same | `current` → the previous release (or the placeholder), **not rebuilt**; workers restarted; status `rolled_back` | — |
| 17 | `cleanup` | on success | same | keep the 5 newest releases (the new and the previous are never removed); keep the 30 newest deployment records and logs | — |

No PHP-FPM reload is ever needed: Nginx passes `$realpath_root`, so each release has distinct paths
and OPcache cannot serve code from a previous release (D-09). Deploy hooks are not built.

### 6.4 Static websites

| # | Step | Detail |
|---|---|---|
| 1 | `fetch` | clone or publish |
| 2 | `validate` | `package.json` with a `build` script ("builds the website into `<root>/`"), **or** a regular `<root>/index.html` |
| 3 | `link_shared` | `.env` → `shared/.env` (created with a comment line, `0600`, if missing): read by the build only (`VITE_*`, `NEXT_PUBLIC_*` values are compiled into public files — never put a secret there). Nginx never serves dot files |
| 4 | `npm_ci`, `npm_build` | only when `package.json` has a `build` script **and** the build is requested; `package-lock.json` is required; `npm ci` then `npm run build` (15 min each); `node_modules` removed afterwards. Otherwise `npm_build` is skipped ("no build script" / "the build was not requested") |
| 5 | `check_output` | `<root>/index.html` must exist after the build ("check the build output folder in the website's settings") |
| 6 | `permissions` | as for PHP |
| 7 | `pre_switch_health` | skipped: nothing runs on the server |
| 8 | `switch`, `post_switch_health`, `revert`, `cleanup` | as for PHP (health 200–399 through Nginx) |

### 6.5 Next.js websites and Node.js apps

| # | Step | Detail |
|---|---|---|
| 1 | `fetch` | **Git only** |
| 2 | `validate` | Next.js: `package.json` (valid JSON, ≤ 1 MiB) listing `next` in `dependencies`, a `build` script, and `package-lock.json`. Node.js app: a `start` script and `package-lock.json` |
| 3 | `link_shared` | `.env` → `shared/.env` (created if missing); read by Next.js at build and at start, by a Node.js app itself (`node --env-file=.env`, dotenv…) |
| 4 | `npm_ci` | always (15 min) |
| 5 | `npm_build` | Next.js: always (`next build`, 20 min). Node.js app: only when a `build` script exists |
| 6 | `permissions` | the release stays private to the website user (`chmod u=rwx,g=,o=`): Nginx only proxies. `node_modules` is kept (needed by `next start` / `npm start`) |
| 7 | `pre_switch_health` | the **inactive** slot (`a` if none was active) is pointed at the release, started, and must answer its health path on its own port (200–399, up to 90 s) while listening on 127.0.0.1 only. On failure the slot is stopped and the release removed: the live slot never stopped serving |
| 8 | `switch` | Nginx is rewritten to proxy to the new slot (`nginx -t` gated), the slot enabled and recorded active, `current` → the release. If `current` cannot move, traffic is routed back |
| 9 | `post_switch_health` | through Nginx, as for PHP |
| 10 | `revert` (on failure of 9) | Nginx back to the previous slot (still running), `current` back, the new slot stopped; `rolled_back`. On a first deployment, back to the placeholder page |
| 11 | `stop_previous` | the previous slot stopped and disabled (skipped on a first deployment) |
| 12 | `cleanup` | as for every website (each retained release keeps its `node_modules`: several hundred MB) |

### 6.6 Manual revert (`deploy.revert`)

- Target: the given retained release, or the newest release older than the live one (never the
  placeholder). Refused: no retained release (`precondition_failed`), already live (`conflict`),
  suspended.
- PHP/Laravel/static: `switch` (`current` → target), `workers` (restart if any),
  `post_switch_health`; if the check fails, `switch_back` to the release that was live (status
  `failed`). Nothing is rebuilt.
- Next.js/Node.js: the target starts in the inactive slot and is health-checked, Nginx switches to
  it, `post_switch_health`, then `stop_previous`; on failure `switch_back` routes to the previous
  slot.
- Recorded by the agent (trigger `revert`) and by the panel (a deployment row, trigger `revert`).

### 6.7 After the first successful deployment

The panel sets the website `deployed`, records `current_release`, and starts the queue workers and
scheduler chosen at creation (`initial_workers`, `initial_scheduler`; Laravel only). Workers and the
scheduler need a live release: the agent refuses them on the placeholder.

### 6.8 Timeouts summary

| What | Limit |
|---|---|
| `deploy.run` (whole operation, agent) | 1800 s |
| `deploy.revert` | 120 s |
| Panel ↔ agent client | 1830 s |
| `RunDeployment` job, panel worker `--timeout` | 1900 s |
| Panel worker stop timeout | 1950 s |
| Queue `retry_after` | 2100 s |
| Git clone / Composer / npm ci / npm build / Next.js build | 10 / 15 / 15 / 15 / 20 min |
| Publish (upload websites) | 20 min |
| `storage:link` / `migrate` / `optimize` | 2 / 10 / 5 min |
| Health checks | 3 × 10 s (PHP FastCGI and Nginx); Node.js slot: up to 90 s |

### 6.9 Push webhooks in the pipeline

See §4.14 for the signature rules. A valid push to the website's branch queues a deployment with
trigger `webhook`, `migrate` = the website's `migrate_on_deploy`, assets built. Behind Cloudflare
Access, pushes reach the panel only after the owner adds an Access **Bypass** application for
`<panel host>/hooks`.

---

## 7. Agent operations (complete catalogue)

Sources: `contracts/catalogue.json`, `contracts/schemas/operations.schema.json`,
`contracts/schemas/common.schema.json`, `agent/internal/ops/*.go`, `panel/app/Agent/Agent.php`.

All **69** operations are `implemented` and callable by both roles: **`panel`** (the `cloudops`
uid) and **`root`** (uid 0, e.g. `sudo cloudops-agent call …` or the TLS timer). Parameters are
validated by JSON Schema (unknown properties refused) and again in Go. Common parameter types:
`slug` (`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`), `hostname` (lower-case FQDN, punycode for IDN, no
wildcard, 4–253), `confirmation` (must repeat the exact slug), `releaseId`, `gitRef`
(`^[A-Za-z0-9_][A-Za-z0-9._/-]{0,99}$`, never starting with `-`), `gitUrl` (`https://host/path` or
`git@host:path`, ≤ 300, no credentials), `repository` (`{url, branch}`), `healthPath`
(`^/[A-Za-z0-9._~/-]*$`, ≤ 200), `documentRoot` (`public`, `.`, `dist`, `out`, `build`), `appType`,
`appSource` (`git`, `upload`), `phpVersion` (`8.3`), `nodeVersion` (`null`, `24`), `queueName`,
`fsArea` (`source`, `live`, `storage`, `logs`), `fsPath` (≤ 4096), `fsPaths` (1–1000), `fsName`
(1–255), `transferId` (32 hex), `sha256`.

Masking: secret parameters are replaced by `***` in the agent audit log (§2.5) and are never
returned or logged by the panel (PHP `#[SensitiveParameter]` on every method that carries one).

### 7.1 System and Nginx

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `system.prerequisites.read` | Read-only check of the host prerequisites contract (05-cloudforge-integration.md section 7.3). | none | no | 30 s | none | read-only |
| `system.capacity.read` | What the server carries (applications, queue workers, databases, PHP-FPM children, memory, swap, disk, load) against its limits, with warnings. | none | no | 10 s | none | read-only |
| `nginx.hostnames.read` | Every server_name on the host and who owns it (CloudOps, CloudForge, other). Read-only. | none | no | 30 s | none | read-only |

### 7.2 Applications

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `app.list` | Applications recorded by the agent. | none | no | 10 s | none | read-only |
| `app.read` | One application. | `slug`: slug | no | 10 s | none | read-only |
| `app.create` | Create an application: Linux user and group co-<slug>, directory layout, deploy key, PHP-FPM pool, HTTP Nginx site. Refuses hostnames served by any non-CloudOps configuration, and a slug whose earlier website's backups are kept unless adopt_backups. Source git (a repository) or upload (deployed from the files uploaded to <app>/source, phase 16). Types: laravel and php (PHP-FPM), static (files served by Nginx, built from package.json when it has a build script; public folder ., public, dist, out or build; optional spa_fallback), nextjs (its own Node.js process: two systemd slot units on a 127.0.0.1 port pair, memory_mb; Git only; docs/NODE-RUNTIME.md). | `slug`: slug; `type`: appType; `source`?: appSource; `php_version`: phpVersion; `node_version`?: nodeVersion; `hostnames`: array of hostname (max 10); `document_root`?: documentRoot; `health_path`?: healthPath; `repository`?: repository; `adopt_backups`?: boolean; `spa_fallback`?: boolean; `memory_mb`?: enum 256/512/1024/2048 | yes | 120 s | none | Not idempotent: an existing slug is 'conflict'. A failure part-way removes what this call created. |
| `app.update` | Change an application's repository, branch or health path. The next deployment uses them. | `slug`: slug; `repository`?: repository; `health_path`?: healthPath; `document_root`?: documentRoot; `spa_fallback`?: boolean; `memory_mb`?: enum 256/512/1024/2048 | yes | 10 s | none | Idempotent. |
| `app.hostnames.set` | Replace an application's hostnames (the first is the primary). A new hostname is refused when a non-CloudOps configuration or another application serves it; the site is rewritten through nginx -t and the previous site is kept on failure. | `slug`: slug; `hostnames`: array of hostname (max 10) | yes | 60 s | none | Idempotent: the same hostnames give the same site. |
| `app.delete` | Delete an application and everything CloudOps created for it, with its deployment records (and its local backups when delete_backups is true). Requires confirm == slug. Never touches its database (db.delete does). | `slug`: slug; `confirm`: confirmation; `delete_backups`?: boolean | yes | 120 s | none | Unknown slug is 'not_found'. |
| `app.suspend` | Take a website offline without deleting anything: every hostname answers 503 with a neutral page (HTTPS kept), its queue workers stop and its scheduler entry is removed. Files, database, backups, certificates and settings stay; deployments, workers and the scheduler are refused until app.resume. Requires confirm == slug. | `slug`: slug; `confirm`: confirmation | yes | 60 s | none | Idempotent: a suspended website stays suspended (changed false). |
| `app.resume` | Put a suspended website back online: its site, queue workers and scheduler as they were before app.suspend. | `slug`: slug | yes | 60 s | none | Idempotent: a running website is left as it is (changed false). |
| `app.env.read` | shared/.env with every secret-looking value replaced by ***. | `slug`: slug | no | 10 s | none | read-only |
| `app.env.write` | Replace shared/.env (mode 0600, owned by the application user) and refresh the live release's configuration cache. With preserve_masked, every KEY=*** line keeps its current value. | `slug`: slug; `content`: string; `preserve_masked`?: boolean | yes | 60 s | `content` | Idempotent: same content, same result. |
| `app.deploykey.read` | The application's read-only deploy key (public half only; the private key never leaves the server). | `slug`: slug | no | 10 s | none | read-only |
| `app.git.check` | git ls-remote of the configured branch, as the application user. | `slug`: slug | no | 60 s | none | read-only (network) |
| `app.runtime.status` | The Node.js process of a Next.js website or a Node.js app: state (running, stopped, suspended, not_deployed), the active slot, and each slot unit's state, PID, memory, restarts and port. | `slug`: slug | no | 20 s | none | read-only |
| `app.runtime.restart` | Restart a Next.js website or a Node.js app without downtime: the other slot starts the live release and must answer its health path on its own port, then Nginx switches to it (nginx -t gated) and the old slot stops. A failure leaves the running process serving. | `slug`: slug | yes | 180 s | none | Each call swaps the slots; the result is the same release running. |

### 7.3 Deployments

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `deploy.run` | Release-based deployment: lock, fetch, link shared, Composer, npm build, storage:link, opt-in migrations, optimize, pre-switch health check, atomic switch, worker restart, post-switch health check, automatic revert, cleanup. | `slug`: slug; `ref`?: gitRef; `migrate`?: boolean; `build_assets`?: boolean; `trigger`?: enum manual/webhook/api | yes | 1800 s | none | Not idempotent: each call is a new deployment. A second call while one runs is 'busy'. |
| `deploy.revert` | Point current at a retained release (default: the previous one) and restart workers. | `slug`: slug; `release`?: releaseId | yes | 120 s | none | Reverting to the live release is 'conflict'. |
| `deploy.list` | Live release, retained releases and recent deployments. | `slug`: slug; `limit`?: integer 1-50 | no | 10 s | none | read-only |
| `deploy.read` | One deployment record and the tail of its log, secrets masked. | `slug`: slug; `deployment_id`: releaseId | no | 10 s | none | read-only |

### 7.4 Databases

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `db.create` | Create database co_<slug> and user co_<slug>@localhost with a generated password, written to shared/.env and never returned. | `slug`: slug | yes | 300 s | none | An application that already has a database is 'conflict'; a co_ database or user it did not create is 'denied_resource' (never adopted). |
| `db.status` | Whether the application's database exists, its table count and size. | `slug`: slug | no | 20 s | none | read-only |
| `db.rotate` | Give the application's MySQL user a new generated password, written to shared/.env (configuration cache refreshed) and never returned. | `slug`: slug | yes | 300 s | none | Each call is a new password. |
| `db.delete` | Drop database co_<slug> and its user. Requires confirm == slug. | `slug`: slug; `confirm`: confirmation | yes | 60 s | none | Unknown database is 'not_found'. |

### 7.5 Workers and scheduler

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `worker.apply` | Set the number of queue workers (systemd units cloudops-<slug>-worker@<n>.service, running as the application user). | `slug`: slug; `count`: integer 0-4; `queues`?: array of queueName (max 5) | yes | 60 s | none | Idempotent: the result is the requested count. |
| `worker.restart` | Gracefully restart the application's queue workers. | `slug`: slug | yes | 120 s | none | Idempotent. |
| `worker.status` | State of the application's worker units and scheduler entry. | `slug`: slug | no | 10 s | none | read-only |
| `scheduler.apply` | Enable or disable the Laravel scheduler entry /etc/cron.d/cloudops-<slug>. | `slug`: slug; `enabled`: boolean | yes | 20 s | none | Idempotent. |

### 7.6 Logs

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `logs.read` | Tail of one log of one application, secrets masked; can never read outside that application. | `slug`: slug; `source`: enum laravel/nginx-access/nginx-error/php-error/php-slow/worker/runtime; `lines`?: integer 1-500 | no | 10 s | none | read-only |

### 7.7 Local backups

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `backup.run` | Back up the application's database, its shared/ directory (.env, storage) and, for an upload website, its own files (source/), on this server (location 'local'); off-server copies are backup.remote.upload (D-23). | `slug`: slug | yes | 1800 s | none | Each call is a new backup. |
| `backup.list` | The application's backups. | `slug`: slug | no | 10 s | none | read-only |
| `backup.restore` | Restore a backup over the application's database, shared/ directory and (upload websites) source/. Requires confirm == slug. A safety backup of the current state is taken first (label safety, never pruned during the restore); the live database settings of .env are kept; the restored website must pass its health check. If the restore fails half way, or the restored website fails its health check, the safety backup is put back at once (phase 21). | `slug`: slug; `backup_id`: releaseId; `confirm`: confirmation | yes | 1800 s | none | Restoring the same backup twice gives the same state. |
| `backup.delete` | Delete one backup of an application (its directory under /var/lib/cloudops/backups). The confirmation repeats the slug. | `slug`: slug; `backup_id`: releaseId; `confirm`: confirmation | yes | 120 s | none | Not idempotent: a second call finds no backup (not_found). |
| `backup.kept.list` | The backups kept on this server for websites that no longer exist (deleted with their backups kept), by former website. | none | no | 60 s | none | read-only |
| `backup.kept.delete` | Delete kept backups of a website that no longer exists: one (backup_id) or all. Requires confirm == slug; a slug that belongs to an application is refused (backup.delete manages those). | `slug`: slug; `backup_id`?: releaseId; `confirm`: confirmation | yes | 120 s | none | Not idempotent: deleted backups are gone (a second call deletes nothing). |

### 7.8 Off-server backups (R2)

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `backup.remote.key` | Make the backup encryption key (an age X25519 identity and its public recipient), or check a recovery key typed back and give its recipient. The identity is the owner's recovery key: returned only when it is made. | `identity`?: string | no | 10 s | `identity` | A new key each call; checking a key changes nothing. |
| `backup.remote.test` | Prove an off-server storage configuration (Cloudflare R2, S3-compatible) with real, scoped requests: write a random test object under the prefix's connection-test folder, read it back and compare its SHA-256, find it in a listing, delete it and check it is gone. With a recipient and an identity (a new recovery key, before the panel switches to it), the test object is also encrypted to the recipient and, once read back, decrypted with the identity and compared. Nothing else in the bucket is touched; the credentials and the identity are secret parameters and never stored. | `endpoint`: string; `bucket`: string; `region`: string; `prefix`: string; `access_key_id`: string; `secret_access_key`: string; `recipient`?: string; `identity`?: string | no | 120 s | `access_key_id`, `secret_access_key`, `identity` | read-only (the test object is removed) |
| `backup.remote.upload` | Copy one local backup off the server: encrypted on the server to the given public recipient (age), uploaded as <prefix>backups/<slug>/<id>.tar.age, checked by its size, then its metadata and checksums written last. An upload that fails leaves no complete remote backup. | `endpoint`: string; `bucket`: string; `region`: string; `prefix`: string; `access_key_id`: string; `secret_access_key`: string; `recipient`: string; `slug`: slug; `backup_id`: releaseId | yes | 1800 s | `access_key_id`, `secret_access_key` | Idempotent: uploading again replaces the copy. |
| `backup.remote.list` | The remote backups (of one website, or all) under the prefix, each marked complete when its metadata and data match, with the public recipient it is encrypted to (which recovery key opens it), and what the prefix holds (objects, bytes). | `endpoint`: string; `bucket`: string; `region`: string; `prefix`: string; `access_key_id`: string; `secret_access_key`: string; `slug`?: slug | no | 120 s | `access_key_id`, `secret_access_key` | read-only |
| `backup.remote.verify` | Download a remote backup, decrypt it with the recovery key and check every checksum, without writing anything: the restore test that never touches production data. | `endpoint`: string; `bucket`: string; `region`: string; `prefix`: string; `access_key_id`: string; `secret_access_key`: string; `identity`: string; `slug`: slug; `backup_id`: releaseId | no | 1800 s | `access_key_id`, `secret_access_key`, `identity` | read-only |
| `backup.remote.fetch` | Bring a remote backup back as a local backup of the website (decrypted and checked before it is kept), ready for the usual restore, which takes a safety backup first. Nothing live is changed. | `endpoint`: string; `bucket`: string; `region`: string; `prefix`: string; `access_key_id`: string; `secret_access_key`: string; `identity`: string; `slug`: slug; `backup_id`: releaseId | yes | 1800 s | `access_key_id`, `secret_access_key`, `identity` | Refused when the backup is already on the server. |
| `backup.remote.delete` | Delete exactly one remote backup (its data and metadata objects); the slug is repeated as the confirmation. Never anything else in the bucket. | `endpoint`: string; `bucket`: string; `region`: string; `prefix`: string; `access_key_id`: string; `secret_access_key`: string; `slug`: slug; `backup_id`: releaseId; `confirm`: confirmation | yes | 120 s | `access_key_id`, `secret_access_key` | Idempotent once deleted. |

### 7.9 Certificates and managed domains

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `tls.status` | Managed domains, certificates (names, dates, days left, in use) and which application hostnames are served over HTTPS; the last renewal run. Read-only: nothing is sent to Cloudflare. | none | no | 30 s | none | read-only |
| `tls.zone.add` | Make a domain managed: a Cloudflare Origin CA certificate for the domain and its first-level wildcard is issued (the domain is not added when Cloudflare refuses), then every application hostname under it is served over HTTPS. | `zone`: hostname | yes | 600 s | none | Idempotent: adding a managed domain again changes nothing that is valid. |
| `tls.zone.remove` | Stop managing a domain: it leaves the managed domains and its certificate is removed once nothing uses it. Refused while a website still serves a hostname under it. | `zone`: hostname; `confirm`: hostname | yes | 600 s | none | Idempotent: removing a domain that is not managed changes nothing. |
| `tls.renew` | Renew every certificate within the renewal window (or all, with force), issue missing ones, bring every site up to date (nginx -t first; a rejected certificate is replaced by the previous one) and remove certificates nothing uses. Run daily by cloudops-tls-renew.timer. | `force`?: boolean; `renew_before_days`?: integer 1-5475 | yes | 900 s | none | Idempotent: with nothing due, nothing changes. |
| `cert.issue` | Serve one hostname of an application over HTTPS now: the hostname must be under a managed domain; the certificate covering it (the domain's, or the hostname's own) is issued if missing and the site rewritten. Normally automatic. | `slug`: slug; `hostname`: hostname; `method`: enum origin_ca/lets_encrypt | yes | 300 s | none | Re-issuing replaces the certificate. |

### 7.10 Cloudflare DNS

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `dns.zone.connect` | Connect Cloudflare DNS for one managed domain with a token the owner made for that domain only (Zone > DNS > Edit): the token is verified (it must reach this domain and nothing else, and read its records), then kept root-only in /etc/cloudops/dns. It is never returned or logged. | `zone`: hostname; `token`: string | yes | 60 s | `token` | Idempotent: connecting again replaces the kept token. |
| `dns.zone.disconnect` | Forget the Cloudflare DNS token of a domain (records are left as they are). | `zone`: hostname | yes | 10 s | none | Idempotent. |
| `dns.zone.status` | For each domain with a DNS token (or the domains named): whether the token is usable, and the domain's Cloudflare status and nameservers. Read-only. | `zones`?: array of hostname (max 50) | no | 60 s | none | read-only |
| `dns.records.list` | The domain's DNS records (A, AAAA, CNAME, TXT, MX, CAA, NS, SRV), each marked when CloudOps made it. Read-only. | `zone`: hostname | no | 30 s | none | read-only |
| `dns.record.set` | Create or update a website address record (A, AAAA or CNAME) in a connected domain. Only records CloudOps made are ever changed; a record someone else made under the name is refused. | `zone`: hostname; `name`: hostname; `type`: enum A/AAAA/CNAME; `content`: string; `proxied`: boolean | yes | 60 s | none | Idempotent: the same record again changes nothing. |
| `dns.record.delete` | Delete a record CloudOps made. Any other record is refused. | `zone`: hostname; `id`: string | yes | 60 s | none | Idempotent once deleted (not_found). |

### 7.11 File Manager (run by the files helper as the website user)

| Operation | Purpose (catalogue summary) | Parameters (`?` = optional) | Mutating | Timeout | Secret params | Idempotency |
|---|---|---|---|---|---|---|
| `filesystem.list` | List a folder of one website area (source, live, storage, logs), folders first, paged. Run by the files helper as the website's own user; every path stays inside the area (openat2 RESOLVE_BENEATH, no symlinks). Protected files are listed as protected. | `slug`: slug; `area`: enum source/live/storage/logs; `path`?: fsPath; `offset`?: integer 0-1000000; `limit`?: integer 1-1000; `sort`?: enum name/size/modified | no | 30 s | none | read-only |
| `filesystem.stat` | Describe one file or folder of a website area. | `slug`: slug; `area`: enum source/live/storage/logs; `path`?: fsPath | no | 10 s | none | read-only |
| `filesystem.read` | Read a text file for the editor (up to the editor limit) with its SHA-256; a binary or larger file is described, not returned. Protected files (.env, keys, credentials) are refused. | `slug`: slug; `area`: enum source/live/storage/logs; `path`: fsPath | no | 30 s | none | read-only |
| `filesystem.write` | Save a text file from the editor: the content comes from a panel transfer file; with expected_sha256 the save is refused if the file changed since it was opened. Written to a temporary file then renamed: never truncated. | `slug`: slug; `area`: enum source/live/storage/logs; `path`: fsPath; `transfer`: transferId; `expected_sha256`?: sha256; `overwrite`?: boolean | yes | 120 s | none | Idempotent for the same content. |
| `filesystem.upload` | Store an uploaded file (from a panel transfer file) in a website area, creating parent folders on request; an existing file is a conflict unless overwrite. Temporary file then rename: a failed upload leaves nothing. | `slug`: slug; `area`: enum source/live/storage/logs; `path`: fsPath; `transfer`: transferId; `overwrite`?: boolean; `parents`?: boolean | yes | 900 s | none | Not idempotent without overwrite (the second upload is a conflict). |
| `filesystem.download` | Copy a file, or a folder as a ZIP, into a new panel transfer file for the browser to download. Protected files are refused or left out of the ZIP. | `slug`: slug; `area`: enum source/live/storage/logs; `path`?: fsPath; `transfer`: transferId | no | 900 s | none | read-only |
| `filesystem.mkdir` | Create a folder (0750, owned by the website user). | `slug`: slug; `area`: enum source/live/storage/logs; `path`: fsPath; `parents`?: boolean | yes | 10 s | none | Not idempotent: an existing folder is a conflict. |
| `filesystem.rename` | Rename a file or folder in place; never onto an existing name and never to a protected name. | `slug`: slug; `area`: enum source/live/storage/logs; `path`: fsPath; `name`: fsName | yes | 10 s | none | Not idempotent. |
| `filesystem.move` | Move files and folders to another folder of the same area; never over an existing name, never a folder into itself. | `slug`: slug; `area`: enum source/live/storage/logs; `paths`: fsPaths; `to`: fsPath | yes | 60 s | none | Not idempotent. |
| `filesystem.copy` | Copy files and folders within an area (symlinks, special and protected files skipped), within the entry, size and free-space limits. | `slug`: slug; `area`: enum source/live/storage/logs; `paths`: fsPaths; `to`: fsPath | yes | 600 s | none | Not idempotent: copies next to the original get a new name. |
| `filesystem.delete` | Delete files and folders (a symlink, never its target). Refused as a whole if any item holds a protected file. | `slug`: slug; `area`: enum source/live/storage/logs; `paths`: fsPaths | yes | 600 s | none | Idempotent in effect (a second call finds nothing). |
| `filesystem.search` | Find files and folders by name below a folder of an area (case-insensitive; at most 200 results, 50000 names visited). | `slug`: slug; `area`: enum source/live/storage/logs; `path`?: fsPath; `query`: string | no | 60 s | none | read-only |
| `filesystem.archive` | Create a ZIP of a selection in the area (symlinks, special and protected files left out), within the limits. | `slug`: slug; `area`: enum source/live/storage/logs; `paths`: fsPaths; `to`: fsPath | yes | 900 s | none | Not idempotent: an existing archive name is a conflict. |
| `filesystem.extract` | Extract a ZIP of the area into a folder of the area. Every member is checked first: no absolute or parent path, only folders and regular files, protected files skipped, zip bombs and lying sizes refused. Into a new folder it is all or nothing. | `slug`: slug; `area`: enum source/live/storage/logs; `path`: fsPath; `to`: fsPath; `overwrite`?: boolean; `parents`?: boolean; `strip_root`?: boolean | yes | 900 s | none | Not idempotent without overwrite (existing files are a conflict). |
| `filesystem.detect` | Look at a folder of a website area (after an upload, before the first deployment): Laravel, PHP or static, document root, composer.json requirements, package.json, .env.example and whether it uses MySQL. Reads names and two small text files only. | `slug`: slug; `area`: enum source/live/storage/logs; `path`?: fsPath | no | 30 s | none | read-only |

### 7.12 Behaviour notes not visible in the summaries

| Operation | Notes from the handlers |
|---|---|
| `app.create` | Defaults: `document_root` laravel `public`, others `.`; `health_path` laravel `/up`, others `/`; `memory_mb` 512 for nextjs/node. Refused: reserved slug (`agent`, `panel`, `cloudops`), PHP version not in `php_versions`, laravel/php root other than `public`/`.`, an upload source for nextjs/node, `spa_fallback` on a non-static type, `memory_mb` on a non-Node type, an existing slug (`conflict`), kept backups of that slug without `adopt_backups` (`conflict`), an existing user/group `co-<slug>` or directory (`denied_resource`), `max_applications` reached, a hostname served by any non-CloudOps configuration (`denied_resource`) or another CloudOps website or the panel (`conflict`), no free port pair (`precondition_failed`). Steps: `linux_user`, `directories`, `deploy_key`, `environment` (Laravel `.env` with `APP_KEY`), `php_fpm_pool` (laravel/php), `runtime_units` (nextjs/node, stopped and disabled), certificates, `nginx_site`, `logrotate`, `registry`; any failure rolls back every completed step in reverse order. Result: the application record and the deploy key's public half and fingerprint |
| `app.delete` | Refused while the website has a database (`precondition_failed`: `db.delete` first) or workers/a scheduler. Removes, in order: Nginx site, Node.js units, PHP-FPM pool, logrotate entry, root-written logs, Linux user and group, `<app>`, deployment records, local backups (only with `delete_backups`), the registry record, host certificates nothing uses; reports what was removed (on failure, what was already removed) |
| `app.update` | Changing the repository of an upload website makes it a Git website (`source` cleared) from the next deployment (the panel's form does not offer this). A new public folder or SPA fallback rewrites the site at once; a new memory limit rewrites the units and restarts a running process without downtime |
| `app.hostnames.set` | 1–10 unique hostnames, the first primary; certificates assigned (issued if needed) for those under a managed domain; the previous site is kept if `nginx -t` fails; the parked site is reconciled |
| `app.env.write` | NUL bytes refused; a trailing newline added; then the website is refreshed (Laravel deployed: `artisan optimize` + workers restarted; Node.js running: zero-downtime restart). Result `bytes`, `refreshed` |
| `app.env.read` | Result: masked `content`, `masked_keys`, `exists` |
| `app.git.check` | `git ls-remote --heads <url> <branch>` as the website user (45 s). Result `reachable`, `ref`, `commit`, `detail`. Refused for upload websites |
| `deploy.run` | Result: the deployment record. Errors: `busy`, `not_found`, `precondition_failed` (disk floor, suspended), `invalid_params` (ref) |
| `deploy.list` | `limit` default 20; result `current_release` (null on the placeholder), `releases` (newest first, placeholder excluded), `deployments` |
| `deploy.read` | the record and the last 400 lines of its log (already masked when written; lines over 2000 characters cut) |
| `db.create` | Refused for static websites and when a database exists; writes the initial Laravel `.env` first when none exists |
| `worker.apply` | `count` 0–4; `queues` default `["default"]`; a count above 0 is refused for non-Laravel, undeployed or suspended websites, or beyond `max_workers` in total (0 is always allowed). Result `count`, `active` |
| `scheduler.apply` | enabling is refused for non-Laravel, undeployed or suspended websites |
| `logs.read` | `lines` default 100 (max 500); `worker`/`runtime` read the journal (8 s); result `lines`, `truncated` |
| `backup.run` | takes the per-website lock; result: the backup summary (`id`, `created_at`, `database`, `files`, `source`, `size_bytes`, `sha256`, `location`, `label`) |
| `backup.list` | result `backups` and `destination` (`kind`, `off_server`) |
| `backup.kept.delete` | refused for a slug that belongs to an application (use `backup.delete`) |
| `tls.renew` | `renew_before_days` 1–5475 overrides the window; a run with a failure answers `operation_failed` with the results in `details` (the timer unit then fails); result `failed`, `results` (certificate, application, action `issued`/`renewed`/`valid`/`site_updated`/`removed`/`failed`/`site_failed`, not_after, detail) |
| `tls.zone.add` | at most 20 managed domains; a domain covered by an existing managed domain is a `conflict`; Cloudflare refusing the certificate means the domain is not added |
| `dns.zone.status` | per domain: token `ok`/`missing`/`invalid`/`refused`/`unreachable`/`broad`, zone id, Cloudflare status, nameservers (up to 50 domains) |
| `dns.record.set` | result `action` (`created`, `updated`, `unchanged`) and the record |
| `backup.remote.key` | without `identity`: a new age identity and its recipient (the identity is returned **only** here, when made); with `identity`: checks it and returns its recipient |
| `backup.remote.list` | up to 5000 objects; each copy with `slug`, `id`, `size_bytes`, `sha256`, `complete`, `recipient`; `usage` (`objects`, `bytes`) of the prefix |
| `filesystem.*` | the agent checks the website exists and its user resolves, validates the request, opens/creates the transfer file for `write`/`upload`/`download`, then runs the files helper as `co-<slug>` (30 min, 24 MiB output cap) and relays its result or error code. `publish` (copying `source/` into a release) is an **internal** helper operation, never offered |

### 7.13 Panel methods → operations

`panel/app/Agent/Agent.php` (58 public methods; every call is recorded in `audit_events`):

| Method | Operation |
|---|---|
| `prerequisites()` | `system.prerequisites.read` |
| `hostnames()` | `nginx.hostnames.read` |
| `capacity()` | `system.capacity.read` |
| `applications()`, `application($slug)` | `app.list`, `app.read` |
| `createApplication($params)`, `deleteApplication($slug, $confirm, $deleteBackups)` | `app.create`, `app.delete` |
| `setHostnames($slug, $hostnames)` | `app.hostnames.set` |
| `updateApplication($slug, $repository, $healthPath, $options)` | `app.update` |
| `runtimeStatus($slug)`, `runtimeRestart($slug)` | `app.runtime.status`, `app.runtime.restart` |
| `suspendApplication($slug, $confirm)`, `resumeApplication($slug)` | `app.suspend`, `app.resume` |
| `readEnvironment($slug)`, `writeEnvironment($slug, $content, $preserveMasked)` | `app.env.read`, `app.env.write` |
| `deployKey($slug)`, `checkRepository($slug)` | `app.deploykey.read`, `app.git.check` |
| `deploy($slug, $ref, $migrate, $buildAssets, $trigger)`, `revert($slug, $release)` | `deploy.run`, `deploy.revert` |
| `deployments($slug, $limit)`, `deployment($slug, $id)` | `deploy.list`, `deploy.read` |
| `createDatabase`, `rotateDatabasePassword`, `databaseStatus`, `deleteDatabase` | `db.create`, `db.rotate`, `db.status`, `db.delete` |
| `applyWorkers($slug, $count, $queues)`, `restartWorkers`, `workerStatus`, `applyScheduler($slug, $enabled)` | `worker.apply`, `worker.restart`, `worker.status`, `scheduler.apply` |
| `readLog($slug, $source, $lines)` | `logs.read` |
| `runBackup`, `backups`/`backupList`, `restoreBackup`, `deleteBackup` | `backup.run`, `backup.list`, `backup.restore`, `backup.delete` |
| `keptBackups()`, `deleteKeptBackups($slug, $id, $confirm)` | `backup.kept.list`, `backup.kept.delete` |
| `issueCertificate($slug, $hostname, $method)` | `cert.issue` |
| `tlsStatus()`, `addManagedDomain($zone)`, `renewCertificates($force)`, `removeManagedDomain($zone)` | `tls.status`, `tls.zone.add`, `tls.renew`, `tls.zone.remove` |
| `connectDns($zone, $token)`, `disconnectDns`, `dnsStatus($zones)`, `dnsRecords`, `setDnsRecord(…, $proxied = true)`, `deleteDnsRecord` | `dns.zone.connect`, `dns.zone.disconnect`, `dns.zone.status`, `dns.records.list`, `dns.record.set`, `dns.record.delete` |
| `remoteKey($identity)`, `remoteTest($remote)`, `remoteTestKey($remote, $recipient, $identity)`, `remoteUpload`, `remoteList`, `remoteVerify`, `remoteFetch`, `remoteDelete` | `backup.remote.key`, `backup.remote.test` (twice), `backup.remote.upload`, `.list`, `.verify`, `.fetch`, `.delete` |
| `files($op, $slug, $area, $params)` | `filesystem.<op>` for `list`, `stat`, `read`, `write`, `upload`, `download`, `mkdir`, `rename`, `move`, `copy`, `delete`, `search`, `archive`, `extract`, `detect` |

### 7.14 The agent binary's command line

`agent/cmd/cloudops-agent/main.go`:

| Command | Purpose |
|---|---|
| `cloudops-agent serve [-config /etc/cloudops/agent.json]` | run the agent (root, systemd); refuses a group/world-readable configuration |
| `cloudops-agent call [-socket PATH] [-raw] [-timeout 30m] [-id ID] OP [PARAMS-JSON]` | send one request and print the answer; exit 0 ok, 1 error response, 2 connection or usage failure. As root it uses role `root`; as `cloudops` role `panel`; any other user is refused. `-raw` sends stdin unchanged (protocol tests) |
| `cloudops-agent check-config [-config PATH]` | validate a configuration file ("configuration ok") |
| `cloudops-agent version` | print the build version |
| `cloudops-agent files-helper` | internal: started by the agent as a website user for one File Manager operation (reads one JSON request on stdin; refuses to run as root) |

Examples (as root):

```
cloudops-agent call system.prerequisites.read
cloudops-agent call app.read '{"slug":"shop"}'
cloudops-agent call tls.status
cloudops-agent call tls.renew '{"force":true}'
sudo -u cloudops /usr/local/sbin/cloudops-agent call app.list
```

---

## 8. Console commands

Sources: `panel/app/Console/Commands/*.php`, `panel/routes/console.php`.

Run as the panel user in the live release:
`sudo -u cloudops php8.3 /srv/cloudops/panel/current/artisan <command>`. Commands act through the
same agent client and are audited as `cli:<os user>` (the `audit_events` actor and the activity
log).

| Command | Signature | Purpose and behaviour |
|---|---|---|
| Agent check | `cloudops:agent:check` | `system.prerequisites.read` as a table. Exit 0 ready, 1 not ready, 2 refused or unreachable. Used by `install-panel.sh --verify` |
| Create a website | `cloudops:app:create {slug} {hostnames*} {--type=laravel} {--php=8.3} {--repo=} {--branch=main} {--docroot=} {--spa} {--memory=} {--health=}` | `Provisioner::create` for a Git website (Linux user, directories, deploy key, pool or Node.js units, site); prints the deploy key. Types `laravel`, `php`, `static`, `nextjs`, `node`; `--docroot` `public` or `.` (PHP), also `dist`, `out`, `build` (static); `--spa` static only; `--memory` 256/512/1024/2048 (Node types) |
| Delete a website | `cloudops:app:delete {slug} {--confirm=} {--delete-backups}` | `Provisioner::delete` → `app.delete` directly (no final backup, no automatic worker/scheduler/database removal: the agent refuses while they exist); then DNS records CloudOps made are removed. Exit 2 on refusal |
| List websites | `cloudops:app:list` | `app.list` as a table |
| Webhook secret | `cloudops:app:webhook {slug} {--rotate}` | shows the GitHub/GitLab endpoints and the secret (the only place it is shown); `--rotate` replaces it (the old one stops working at once) |
| Queue backups | `cloudops:backup {slug?} {--all}` | creates a `backup_runs` row per website and queues `RunBackupTask` (local backup, then the R2 copy when on). Scheduled daily at 03:30 with `--all` |
| R2 end-to-end check | `cloudops:backup:remote-check {slug} {--restore} {--keep}` | with the saved settings (never prints a credential): connection test, a real backup copied, listed, verified; `--restore` also brings it back, restores it and runs the new-key drill (inside a transaction that is rolled back; **test websites only**); `--keep` keeps the copy in R2 |
| Database | `cloudops:db {slug} {action=status} {--confirm=}` | `status`, `create`, `rotate`, `delete --confirm=<slug>`; passwords go to the website's `.env` only |
| Deploy | `cloudops:deploy {slug} {--ref=} {--migrate} {--no-assets} {--queue}` | runs the deployment in place and prints each step (name, status, duration); exit 1 when the release did not go live; `--queue` queues it instead |
| Deployment list | `cloudops:deploy:list {slug} {--limit=20}` | `deploy.list`: live release, retained releases, recent deployments |
| Revert | `cloudops:deploy:revert {slug} {release?}` | `deploy.revert` (default: the release before the live one), recorded as a deployment |
| Adopt managed domains | `cloudops:domains:adopt` | the agent's managed domains become verified managed domains of the first hosting account (an unverified claim of one is taken back). Run by `install-panel.sh` after the migrations |
| Clean transfers | `cloudops:files-clean {--hours=6}` | removes File Manager/import transfer files older than the given hours (minimum 1). Scheduled hourly |
| Monitor | `cloudops:monitor` | health check of every non-suspended website (§2.21), one line each; deletes health checks older than 2 days. Scheduled every 5 minutes |
| Owner (terminal) | `cloudops:owner:create {email} {--name=Owner}` | creates the first account (only while no user exists), password ≥ 16 prompted twice, authenticator enrolled on the terminal, administrator and owner of "Main"; prints recovery codes |
| Reset 2FA | `cloudops:owner:reset-2fa {email} {--confirm=}` | `--confirm` must repeat the email; enrols a new authenticator, replaces the recovery codes, deletes every session of the user; **[branch]** also clears the remember token (remembered devices stop working). Works for any user, not only the owner |
| Conflict scan | `cloudops:scan` | `ConflictScanner` findings (read-only). Scheduled hourly |
| Setup code **[branch `no-cloudflare-access` only]** | `cloudops:setup-code` | direct mode only, while no account exists and with `CLOUDOPS_OWNER_EMAILS` set: issues the one-time owner setup code (24 h, works once) and prints where to use it |
| Create a user | `cloudops:user:create {email} {--name=} {--account=} {--role=developer} {--admin}` | a panel user with mandatory 2FA enrolled on the terminal, member of an account (by name or id) with the role (without `--account` and without `--admin` it warns that they see no website until an administrator adds them to an account); `--admin` for another platform administrator; the name defaults to the email's local part |
| Workers | `cloudops:workers {slug} {--count=} {--queues=} {--restart} {--scheduler=}` | `worker.apply` (0–4; queues comma-separated), `worker.restart`, `scheduler.apply` (`on`/`off`) |

Laravel's own `model:prune --model=App\Models\ActivityEntry` runs daily (activity entries older
than one year). Scheduling: §2.20.

---

## 9. Configuration reference

Sources: `panel/config/cloudops.php`, `panel/config/*.php`, `panel/.env.example`,
`scripts/install-panel.sh`, `agent/internal/config/config.go`, `agent/packaging/agent.json`,
`agent/internal/files/files.go`.

### 9.1 Panel — `CLOUDOPS_*` variables (`/srv/cloudops/panel/shared/.env`)

After changing `.env` by hand, run `artisan optimize` (as `cloudops`) so the configuration cache
picks it up; `install-panel.sh --apply` does it.

| Variable | Default | Meaning |
|---|---|---|
| `CLOUDOPS_AGENT_SOCKET` | `/run/cloudops/agent.sock` | the agent's socket |
| `CLOUDOPS_AGENT_CONNECT_TIMEOUT` | `5` (seconds) | socket connect timeout |
| `CLOUDOPS_AGENT_TIMEOUT` | `1830` (seconds) | answer timeout (≥ `deploy.run`'s 1800 s) |
| `CLOUDOPS_SERVER_NAME` | `local` (`.env.example`: `always-free-arm`) | the name of the `servers` row created by the first migration |
| `CLOUDOPS_PUBLIC_IP` | empty | this server's public IPv4: the DNS instructions and checks, and the content of the A records CloudOps creates (empty: no record is created) |
| `CLOUDOPS_MONITOR_BASE_URL` | `http://127.0.0.1` | base URL of the health checks (with each website's Host header) |
| `CLOUDOPS_PANEL_HOSTNAME` | empty | the public panel hostname (`install-panel.sh --public-hostname`), for messages and the public site |
| `CLOUDOPS_ACCESS_MODE` **[branch only]** | `cloudflare` | `direct` turns Cloudflare Access off for the panel; any other value means Access |
| `CLOUDOPS_TWO_FACTOR` **[branch only]** | `required` | `off` = password-only sign-in; any other value keeps the authenticator |
| `CLOUDOPS_REMEMBER_DAYS` **[branch only]** | `0` | days "Remember this device" keeps a browser signed in (0: not offered; clamped to 90) |
| `CLOUDOPS_ACCESS_TEAM_DOMAIN` | empty | `<team>.cloudflareaccess.com` (Access mode); empty on the public site = every request refused |
| `CLOUDOPS_ACCESS_AUD` | empty | the Access application's AUD tag |
| `CLOUDOPS_OWNER_EMAILS` | empty | comma-separated addresses allowed to create the owner account in the browser (lower-cased); empty = no browser setup |
| `CLOUDOPS_WEBHOOKS_PER_MINUTE` | `30` | webhook requests per minute per IP |
| `CLOUDOPS_TRANSFER_DIR` | `/srv/cloudops/panel/shared/transfer` | File Manager transfer folder (must match the agent's `transfer_dir`) |
| `CLOUDOPS_FILES_MAX_UPLOAD_MB` | `1024` | largest uploaded file (keep ≤ the agent's `files_max_upload_mb`) |
| `CLOUDOPS_GUIDE_DIR` | `storage/app/guide` | folder of the video guide's files (§5.23) |
| `CLOUDOPS_MCP_HOSTNAME` | empty | the dedicated MCP hostname (`install-panel.sh --mcp-hostname`): the address agents are given (§14) |
| `CLOUDOPS_UI_SNAPSHOTS` | unset | tests only: a directory for `tests/Feature/UiSnapshotTest.php` |

Fixed in `config/cloudops.php`: upload chunk **8 MiB**, editor limit **2 MiB**.

### 9.2 Panel — other relevant `.env` keys

| Key | Production value (`.env.example` / installer) | Notes |
|---|---|---|
| `APP_NAME` | `CloudOps` | |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` | |
| `APP_KEY` | generated once by `install-panel.sh` (`key:generate` only while empty) | **encrypts** the webhook secrets, TOTP secrets, recovery-code lists, R2 credentials and recovery keys stored in the database, and the sessions. Losing it makes those unreadable; never rotate it casually (`APP_PREVIOUS_KEYS` exists in Laravel's config) |
| `APP_URL` | `http://127.0.0.1:8090`, or `https://<panel hostname>` with `--public-hostname` | used for invitation links and the webhook URLs shown |
| `BCRYPT_ROUNDS` | `12` | password hashing |
| `LOG_CHANNEL`, `LOG_STACK`, `LOG_DAILY_DAYS`, `LOG_LEVEL` | `stack`, `daily`, `14`, `info` | the panel's own log under `shared/storage/logs` |
| `DB_CONNECTION`, `DB_SOCKET`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `mysql`, `/var/run/mysqld/mysqld.sock`, `cloudops_panel`, `cloudops_panel`, **empty** (auth_socket) | `--verify` fails if `DB_PASSWORD` is set |
| `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_ENCRYPT` | `database`, `60`, `true` | `SESSION_SAME_SITE` default `strict`; `Secure` set per request on HTTPS |
| `QUEUE_CONNECTION`, `DB_QUEUE_RETRY_AFTER` | `database`, default `2100` | |
| `CACHE_STORE` | `database` | also holds the setup code hash, Access certificates, upload metadata |
| `MAIL_MAILER` | `log` | the panel sends no email |

### 9.3 Agent — `/etc/cloudops/agent.json`

Root `0600` (refused otherwise), strict JSON (unknown keys are an error), no secret. Validate with
`cloudops-agent check-config`. The packaged default sets the first ten keys.

| Key | Default | Validation / meaning |
|---|---|---|
| `socket_path` | `/run/cloudops/agent.sock` | clean absolute path |
| `socket_group` | `cloudops` | group that may connect (socket `0660`) |
| `panel_user` | `cloudops` | the uid served with role `panel` (never `root`) |
| `audit_log` | `/var/log/cloudops/agent-audit.log` | clean absolute path |
| `state_dir` | `/var/lib/cloudops` | registry, deployments, backups, TLS state, manifest |
| `apps_root` | `/srv/cloudops/apps` | websites' directories (several templates still require `/srv/cloudops/apps/<slug>`) |
| `max_request_bytes` | `262144` | 1 KiB – 4 MiB |
| `read_timeout_seconds` | `10` | 1–120 |
| `max_connections` | `16` | 1–256 |
| `php_versions` | `["8.3"]` | non-empty, each `^[0-9]\.[0-9]$` |
| `deploy_min_free_mb` | `0` → 2048 | deployment disk floor |
| `max_applications` | `0` → 20 | 0–500 |
| `max_workers` | `0` → 12 | 0–200, queue workers across the server |
| `tls_validity_days` | `0` → 365 | 7, 30, 90, 365, 730, 1095 or 5475 |
| `tls_renew_before_days` | `0` → 30 | positive and shorter than the validity |
| `root_allowed` | `true` | whether uid 0 may call (role `root`) |
| `transfer_dir` | `/srv/cloudops/panel/shared/transfer` | File Manager transfers (must be private to the panel user, `0700`) |
| `files_max_upload_mb` | `0` → 1024 | 0–65536 |
| `files_max_extract_mb` | `0` → 2048 | 0–65536 |

Built-in agent limits that are not configurable: releases kept 5, deployment history 30, local
backups 7, workers per website 4, worker job timeout 300 s, PHP-FPM children 5 per pool and 6 GiB
per master, Node.js port range 42000–43999, slot start timeout 90 s, managed domains 20, DNS records
listed 500, File Manager editor 2 MiB, entries per operation 20 000 (delete up to 500 000), copy/
archive bytes 2 GiB, names per listing 20 000, reserved free space 512 MiB.

### 9.4 Installer options and environment

See §3: `bootstrap-host.sh --dry-run|--apply|--verify`; `install-agent.sh --dry-run|--apply|--verify
--binary --sha256` (`PACKAGING_DIR`, `CLOUDOPS_ALLOW_ARCH`); `setup-mysql.sh
--dry-run|--apply|--verify`; `install-panel.sh --apply|--verify` and its options (§3.8);
`uninstall.sh --dry-run|--apply --confirm=uninstall-cloudops [--purge]`;
`package-panel.sh [REF] [OUT]`; `secret-scan.sh [--history]`; `run-server-suites.sh` with
`CLOUDOPS_SSH`, `CLOUDOPS_SSH_KEY`, `GH`, `FIXTURE_REPO`.

---

## 10. Data model

Sources: `panel/database/migrations/*.php`, `panel/app/Models/*.php`, `agent/internal/apps/apps.go`,
`agent/internal/deploy/deploy.go`, `agent/internal/backup/backup.go`, `contracts/schemas/common.schema.json`.

### 10.1 Panel database (`cloudops_panel`, MySQL)

```
servers 1─* applications *─1 hosting_accounts 1─* hosting_account_user *─1 users
                │                    │  1─* domains
                ├─* hostnames        └─* invitations (accepted_user_id, invited_by → users)
                ├─* deployments ─1 ◄─ webhook_deliveries.deployment_id
                ├─* webhook_deliveries
                ├─* backup_runs
                ├─* health_checks
                ├─* hosting_jobs (nullable application)
                └─* activity_log (nullable; also hosting_account_id, user_id)
backup_storage (one row)   backup_keys   audit_events   + Laravel: sessions, cache, cache_locks,
                                                          jobs, job_batches, failed_jobs, password_reset_tokens
```

| Table (model) | Key columns | Relations and notes |
|---|---|---|
| `servers` (`Server`) | `name` (unique, from `CLOUDOPS_SERVER_NAME`), `agent_socket`, `cloudforge_target` | one row created by the first migration; has many applications |
| `applications` (`Application`) | `slug` (unique per server), `name`, `type` (`laravel`, `php`, `static`, `nextjs`, `node`), `source` (`git`, `upload`), `php_version`, `node_version`, `document_root`, `health_path`, `repository_url` (empty for uploads), `repository_branch` (`upload` for uploads), `webhook_secret` (**encrypted**, hidden), `migrate_on_deploy`, `initial_workers`, `initial_scheduler`, `status` (`created`, `deployed`), `current_release`, `hosting_account_id`, `suspended_at` | belongs to a server and a hosting account (restrict on delete); has hostnames, deployments, backup runs, hosting jobs, health checks, webhook deliveries. Scope `visibleTo(user)` |
| `hostnames` (`Hostname`) | `application_id`, `hostname` (**unique across the server**), `is_primary` | cascade with the application |
| `deployments` (`Deployment`) | `agent_deployment_id` (the agent's id), `status` (`pending`, `running`, `successful`, `failed`, `rolled_back`), `trigger` (`manual`, `webhook`, `revert`), `ref`, `commit`, `release`, `migrate`, `build_assets`, `requested_by`, `error_step`, `error_message`, `steps` (JSON), `started_at`, `finished_at` | cascade with the application; unique (`application_id`, `agent_deployment_id`) |
| `webhook_deliveries` (`WebhookDelivery`) | `provider`, `delivery_id` (unique per provider), `event`, `outcome`, `deployment_id`, `created_at` | replay protection |
| `backup_runs` (`BackupRun`) | `kind` (`backup`, `restore`), `backup_id`, `status` (`pending`, `running`, `successful`, `failed`), `message`, `requested_by`, `started_at`, `finished_at`, `remote_status` (`uploaded`, `failed`, `skipped`), `remote_message`, `remote_sha256`, `remote_size`, `remote_uploaded_at` | cascade with the application |
| `health_checks` (`HealthCheck`) | `healthy`, `http_status`, `response_ms`, `workers_expected`, `workers_active`, `detail`, `checked_at` | kept 2 days |
| `hosting_jobs` (`HostingJob`) | `application_id` (nullable, null on delete), `type`, `status` (`queued`, `running`, `successful`, `failed`, `cancelled`), `resource`, `stage`, `progress` (0–100), `params` (JSON, safe metadata), `result` (JSON), `error` (plain), `error_detail` (technical), `requested_by`, `started_at`, `finished_at` | indexes on status, application, (type, resource, status) |
| `activity_log` (`ActivityEntry`) | `application_id` (null on delete), `website` (slug kept after deletion), `hosting_account_id`, `user_id`, `actor`, `action`, `summary`, `outcome` (`ok`, `failed`), `ip`, `created_at` | prunable after one year; scope `visibleTo` |
| `audit_events` (`AuditEvent`) | `actor`, `operation`, `outcome`, `created_at` | technical audit of agent calls, sign-ins, setup, jobs |
| `users` (`User`) | `name`, `email` (unique), `password` (bcrypt), `remember_token`, `is_admin`, `two_factor_secret` (**encrypted**), `two_factor_recovery_codes` (**encrypted** list of bcrypt hashes), `two_factor_confirmed_at`, `two_factor_last_step` | many-to-many hosting accounts through `hosting_account_user` |
| `hosting_accounts` (`HostingAccount`) | `name` (unique) | the first one is "Main" (`HostingAccount::main()`); has applications, members, domains |
| `hosting_account_user` (`Membership`) | `hosting_account_id`, `user_id`, `role` (`owner`, `developer`, `viewer`) | unique pair; cascade |
| `domains` (`Domain`) | `name` (unique; route key), `hosting_account_id`, `status` (`unverified`, `pending`, `verifying`, `active`, `dns_error`, `cloudflare_error`, `ssl_error`, `suspended`), `nameserver_status` (`cloudflare`, `other`, `none`, `unknown`), `ssl_status` (`none`, `pending`, `active`, `error`), `dns_status` (`ok`, `issues`, `unknown`), `dns_connected`, `cloudflare_zone_id`, `cloudflare_status`, `nameservers` (JSON), `message`, `checked_at`, `verified_at`, `suspended_at` | belongs to a hosting account (restrict on delete). `Domain::covering($hostname)` = the longest verified domain covering a name |
| `invitations` (`Invitation`) | `email`, `hosting_account_id`, `role`, `is_admin`, `token_hash` (SHA-256, unique, hidden), `expires_at`, `accepted_at`, `accepted_user_id`, `revoked_at`, `invited_by` | status `pending`/`accepted`/`revoked`/`expired` |
| `backup_storage` (`BackupStorage`) | `provider` (`r2`), `account_id`, `endpoint`, `bucket`, `region` (`auto`), `prefix`, `access_key_id` (**encrypted**), `access_key_hint` (last 4), `secret_access_key` (**encrypted**), `enabled`, `connected_at`, `last_test_at/ok/message`, `last_upload_at`, `last_error`, `retention` (14), `recipient`, `identity` (**encrypted** recovery key), `key_created_at`, `key_confirmed_at`, `pending_recipient`, `pending_identity` (**encrypted**), `pending_created_at`, `current_key_copies`, `unknown_key_copies`, `usage_bytes`, `usage_objects`, `usage_checked_at`, `ops_month`, `class_a_ops`, `class_b_ops`, `warn_storage_gb` (8), `warn_class_a` (800 000), `warn_class_b` (8 000 000) | a single row (`BackupStorage::current()`) |
| `backup_keys` (`BackupKey`) | `recipient` (unique), `identity` (**encrypted**, hidden), `origin` (`replaced`, `imported`), `made_at`, `retired_at`, `copies`, `copies_checked_at` | previous recovery keys kept while copies need them |
| Laravel tables | `sessions` (database sessions), `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens` | standard |

### 10.2 Agent state (files, root)

| File | Content |
|---|---|
| `/var/lib/cloudops/apps/<slug>.json` (contract `application`) | `slug`, `type`, `php_version`, `node_version`, `hostnames` (first = primary), `document_root`, `health_path`, `source` (`upload` or absent for Git), `repository` (`{url, branch}` or null), `linux_user`, `created_at`, `current_release` (null before the first deployment), `database` (`{name, user}` or null), `workers` (`{count, queues}`), `scheduler`, `spa_fallback`, `runtime` (`{port, memory_mb, active_slot}`), `suspended`, `tls` (hostname → `{method, not_after, certificate}`). **No secret** |
| `/var/lib/cloudops/deployments/<slug>/<id>.json` (contract `deployment`) | `id`, `slug`, `status`, `trigger`, `ref`, `commit`, `release`, `previous_release`, `started_at`, `finished_at`, `steps[]`, `error` |
| `/var/lib/cloudops/backups/<slug>/<id>/manifest.json` | `format`, `id`, `slug`, `created_at`, `agent_version`, `release`, `database`/`files`/`source` parts (`file`, `sha256`, `size`, `database`), `label` |
| `/var/lib/cloudops/tls/zones.json`, `last-run.json` | managed domains; the last renewal run (`at`, `trigger`, `failed`, `results`) |
| `/var/lib/cloudops/manifest.json` | §1.7 |
| `/etc/cloudops/certs/<name>/v<UTC>/meta.json` | names, dates, serial, Cloudflare's certificate id |

The panel's `applications` row mirrors the agent's record (copied at creation and updated by
deployments, settings and hostname changes); the agent's record is authoritative for what runs.

---

## 11. Security model and threat boundaries

Sources: `docs/SECURITY-MODEL.md`, `docs/HARDENING-CHECKLIST.md`, `contracts/ownership.json`,
`agent/internal/server/server.go`, `agent/internal/system/runner.go`, `agent/internal/fsx`,
`agent/internal/files/*`, `agent/internal/node/node.go`, `agent/internal/phpfpm/phpfpm.go`,
`panel/app/Http/Middleware/*`, `panel/app/Policies/*`, `panel/tests/Unit/ArchTest.php`,
`panel/tests/Feature/IsolationTest.php`.

### 11.1 Boundaries

| Boundary | What protects it |
|---|---|
| **Internet → panel** | Cloudflare proxy; Cloudflare Access verified **again by the panel** on every request, failing closed while not configured (default); or, in direct mode **[branch]**, Nginx admitting only Cloudflare's addresses; password (≥ 16, bcrypt) + TOTP (or password only when the owner chose it **[branch]**); per-account and per-address rate limits; CSRF; strict CSP with no inline code; `Secure`/`HttpOnly`/`SameSite=Strict` cookies; encrypted 60-minute sessions; no public sign-up; owner setup and invitations bound to proven identities |
| **Internet → websites** | Nginx sites written only by the agent, `nginx -t` gated; HTTPS only with certificates that cover the name; unknown names refused on 443 (`ssl_reject_handshake`, 444); real client IP trusted only from Cloudflare's ranges; dotfiles denied; Laravel: only `index.php` executed; static: nothing reaches PHP; Node.js: proxy to loopback only |
| **Internet → webhook endpoint** | HMAC/secret check in constant time, identical 403 for unknown websites, replay protection, 1 MiB limit, 30/min per IP, payload never stored; it can only queue a deployment of the configured branch |
| **Panel → root** | The panel runs as `cloudops` and executes no command. The agent serves a **finite catalogue** of typed operations over a Unix socket only (no TCP), identifies callers by `SO_PEERCRED`, validates parameters and results with JSON Schemas and again in Go, runs only allowlisted binaries without a shell, writes only CloudOps-owned paths (`ownership.json`, symlink-safe), refuses CloudForge's and system resources, audits every call with secrets masked, and has no generic command, SQL, file or path operation |
| **Website ↔ website** | One Linux user per website; `<app>` is `0750` owned by `co-<slug>`; one PHP-FPM pool per website with `open_basedir = <app>/`, its own socket, `clear_env`; Node.js units sandboxed (`ProtectSystem=strict`, `ReadWritePaths=<app>`, CloudOps paths inaccessible, no capabilities); one MySQL user per website with privileges on its own database only; Nginx (`www-data`, in every website group) can read only document roots, and `disable_symlinks if_not_owner` stops a release from making Nginx serve another website's files |
| **Website → CloudOps** | Website users are not in group `cloudops` (no socket access); every build and file operation runs as the website user, never root; root reads application-owned files with `O_NOFOLLOW`; root-written logs live in root-owned directories (a symlink planted by a website cannot redirect them); backups are archived by `tar` as the website user |
| **Person ↔ person (hosting accounts)** | `AuthorizeWebsite` on every website/domain/deployment/job route (404 outside the user's accounts, 403 for an insufficient role, closed for unlisted routes); scoped lists; hostnames only under the account's verified domains; refusals that never name another account's resources |
| **CloudOps ↔ CloudForge** | Ownership contract and markers; `/etc/nginx` untouched except the bridge; hostnames served by other configurations refused; no firewall, package, Docker, Jenkins or zone-setting operation exists; separate Cloudflare tokens; no runtime dependency |

### 11.2 Secrets inventory

| Secret | Where it lives | Readable by | Never |
|---|---|---|---|
| Panel `APP_KEY` | `/srv/cloudops/panel/shared/.env` (cloudops `0600`); the configuration cache (private) | the panel user, root | in the database or logs |
| Panel users' passwords | `users.password` (bcrypt) | — | stored in clear |
| TOTP secrets, recovery codes | `users` (encrypted with `APP_KEY`; codes bcrypt-hashed inside) | the panel | shown again (codes shown once) |
| Webhook secrets | `applications.webhook_secret` (encrypted) | the panel; shown only by `cloudops:app:webhook` | in the browser |
| Invitation tokens | only their SHA-256 in `invitations` | — | stored |
| Owner setup code **[branch]** | only its SHA-256 in the cache, 24 h | — | stored |
| R2 Access Key ID / Secret | `backup_storage` (encrypted); passed per call as agent secret parameters | the panel | shown again (key: last 4 characters only), logged, flashed, stored by the agent |
| Backup recovery key(s) | `backup_storage.identity`, `pending_identity`, `backup_keys.identity` (encrypted); the owner's own copy | the panel; shown once, then only with the password | logged |
| Cloudflare Origin CA token | `/etc/cloudops/cloudflare-token` (root `0600`) | root (agent) | sent to the panel, logged |
| Cloudflare DNS tokens | `/etc/cloudops/dns/<zone>.token` (root `0600`, folder `0700`); typed once in the panel and passed straight to the agent | root (agent) | stored by the panel, returned, logged, flashed |
| Certificate private keys | `/etc/cloudops/certs/<name>/v*/key.pem` (root `0600`) | root, Nginx master | leave the server |
| Websites' `.env` (DB passwords, APP_KEY, API keys) | `<app>/shared/.env` (`co-<slug>` `0600`) | the website user, root | shown to the panel in clear (masked `***`), logged (masked in deployment logs and log views) |
| Website DB passwords | only in the website's `.env` | the website user | returned by any operation |
| Deploy keys (private) | `<app>/.ssh/id_ed25519` | the website user | leave the server (only the public half is shown) |
| MySQL `cloudops_admin`, `cloudops_panel`, `root` | none: `auth_socket` | the matching OS user | — |

### 11.3 Residual risks and documented limits

- **A compromised panel** (code execution as `cloudops`) can call any catalogue operation with role
  `panel` (create, deploy, delete websites, change hostnames, read masked `.env` files) and can
  decrypt what the panel stores with its `APP_KEY` (R2 credentials, recovery keys, webhook secrets,
  TOTP secrets). It cannot run arbitrary commands as root, read websites' secrets in clear, read
  Cloudflare tokens or certificate keys, or touch anything outside CloudOps' namespace.
- **Root CLI**: uid 0 may call every operation (`root_allowed: true` by default); set it to
  `false` in `agent.json` to refuse root callers (the TLS timer then fails).
- **Node.js ports** are on 127.0.0.1: any local process can reach a website's process directly,
  bypassing Nginx (not the Internet).
- **Build-time public variables** (`NEXT_PUBLIC_*`, `VITE_*`) end up in public files.
- **Password-only direct mode [branch]**: the password is the only gate (with rate limits and the
  Cloudflare-only rule).
- **Migrations are never rolled back**: a rollback of code after a breaking migration needs care.
- **Origin CA** certificates are trusted only by Cloudflare's edge: hostnames must stay proxied,
  zones on Full (strict).
- **Panel password recovery**: there is no password change or reset page and no command for it;
  a lost password needs a database-level reset by the server's administrator.

---

## 12. Operations runbook

Sources: the scripts, `docs/CLOUDOPS-SERVER-STATE.md`, `docs/BACKUPS-OFF-SERVER.md`,
`docs/CERTIFICATES.md`, `docs/PANEL-ACCESS.md`, error messages in `agent/internal/ops/*.go` and the
panel controllers.

### 12.1 Verify the installation

```
sudo bash scripts/bootstrap-host.sh --verify
sudo bash scripts/install-agent.sh --verify
sudo bash scripts/setup-mysql.sh --verify
sudo bash scripts/install-panel.sh --verify
sudo /usr/local/sbin/cloudops-agent call system.prerequisites.read      # "ready": true
sudo -u cloudops php8.3 /srv/cloudops/panel/current/artisan cloudops:agent:check
sudo -u cloudops php8.3 /srv/cloudops/panel/current/artisan cloudops:scan
sudo -u cloudops php8.3 /srv/cloudops/panel/current/artisan cloudops:monitor
systemctl status cloudops-agent cloudops-panel-fpm cloudops-panel-worker cloudops-php8.3-fpm
systemctl list-timers 'cloudops-*'
sudo nginx -t
```

The dashboard (administrators) shows the prerequisite checks, capacity warnings, conflict-scan
findings and backup-storage notes.

### 12.2 Where the logs are

| What | Where |
|---|---|
| Every agent call (caller, operation, masked parameters, outcome) | `/var/log/cloudops/agent-audit.log*` (root) |
| The agent process itself | `journalctl -u cloudops-agent` |
| A deployment | panel → Deployments → the deployment; `<app>/logs/deploy-<id>.log`; `/var/lib/cloudops/deployments/<slug>/<id>.json` |
| A website's Nginx logs | `/var/log/cloudops/nginx/<slug>-access.log`, `<slug>-error.log` (panel → Logs) |
| PHP errors / slow requests | `<app>/logs/php-error.log`, `/var/log/cloudops/php/<slug>-slow.log` |
| Laravel | `<app>/shared/storage/logs/laravel*.log` |
| Scheduler | `<app>/logs/scheduler.log` |
| Queue workers | `journalctl -u 'cloudops-<slug>-worker@*'` |
| Node.js process | `journalctl -u cloudops-<slug>-web-a -u cloudops-<slug>-web-b` |
| CloudOps PHP-FPM master | `/var/log/cloudops/php8.3-fpm.log`, `journalctl -u cloudops-php8.3-fpm` |
| Certificates | `/var/log/cloudops/tls.log`, `/var/lib/cloudops/tls/last-run.json`, `journalctl -u cloudops-tls-renew` |
| The panel | `/srv/cloudops/panel/shared/storage/logs/laravel-*.log` (daily, 14 days), `…/php-error.log`, `/var/log/cloudops/panel-*.log`, `journalctl -u cloudops-panel-worker -u cloudops-panel-scheduler` |
| Who did what in the panel | Activity → Audit log (`activity_log`), `audit_events` |
| Bootstrap runs | `/var/log/cloudops-bootstrap/<UTC>/` |

### 12.3 Upgrades

Agent: build, `install-agent.sh --apply --binary … --sha256 …`, `--verify` (§3.9). Panel:
`package-panel.sh`, `install-panel.sh --apply --tarball … --sha256 … <same options>` (it verifies
itself). Re-run `install-panel.sh --apply` after the agent updates Cloudflare's ranges in
`cloudflare-realip.conf` when using direct mode **[branch]**.

### 12.4 Certificates

- Check now: panel → HTTPS → **Check and renew now**, or `sudo systemctl start
  cloudops-tls-renew.service`, or `sudo cloudops-agent call tls.renew` (`'{"force":true}'` to
  reissue everything).
- Status: panel → HTTPS, or `sudo cloudops-agent call tls.status` (token `ok`/`missing`/`invalid`,
  certificates with days left).
- A failed run: `systemctl --failed`, `/var/log/cloudops/tls.log`; the dashboard warns. A
  certificate that fails or that `nginx -t` refuses never replaces the working one.
- A new domain: Domains & SSL → Add a domain → **Secure with HTTPS** (or HTTPS → Add a domain for
  administrators, or `cloudops-agent call tls.zone.add '{"zone":"example.com"}'`).
- One pending hostname: website → Domains → **Enable now**.

### 12.5 Restoring backups

| Situation | Procedure |
|---|---|
| A website on this server | Website → Backups → **Restore** (type the identifier). A safety backup is taken first; the live database settings are kept; if the restore or the health check fails, the safety backup is put back automatically. Upload websites are republished automatically |
| From R2, same server | Website → Backups → Off-server copies → **Check** (optional) → **Bring back** (the right key is chosen) → **Restore** it from the local list |
| A deleted website | Settings → Kept backups shows its backups. Create the website again **with the same identifier**, ticking **Reuse the kept backups** (administrators); then restore from its Backups page. Create its database first if the backup has one |
| A lost server | Install CloudOps on a new server (§3.2); Settings → Backup storage with the **same bucket and folder**; under "Use a recovery key from before" paste the newest recovery key with "Use it for new copies too", then each older key with "Keep it to read the copies made with it"; recreate each website with the same identifier (and its database); Bring back, then Restore. A copy marked "Unknown key …xxxxxxxx" needs a key not added yet |
| Without CloudOps | `age -d -i recovery-key.txt <id>.tar.age \| tar -x` gives `manifest.json`, `db.sql.gz`, `shared.tar.gz` (and `source.tar.gz` for upload websites); the `<id>.json` object names the recipient (which key opens it) and the checksums |

### 12.6 Rotating keys and secrets

| Secret | How |
|---|---|
| A website's webhook secret | `php artisan cloudops:app:webhook <slug> --rotate`, then update the secret at GitHub/GitLab |
| A website's database password | Website → Database → **New password** (or `cloudops:db <slug> rotate`): written to `.env`, picked up at once (Laravel cache rebuilt, workers restarted; Node.js restarted without downtime) |
| R2 credentials | Create a new R2 token in Cloudflare; Settings → Backup storage → replace the key and secret → **Test and save** (nothing changes if the test fails); revoke the old token |
| The backup recovery key | Settings → Backup storage → **Make a new recovery key** (password) → store it → **Prove it and put it in use**; the previous key is kept until no copy needs it, then **Forget it** |
| Origin CA token | Create a new token (SSL and Certificates → Edit, the managed zones, the server's IP); replace `/etc/cloudops/cloudflare-token` (root `0600`, over SSH stdin); check `tls.status` reports `ok`; revoke the old token |
| A domain's DNS token | Domain page → Connect again with the new token (replaces the kept one), or Disconnect then Connect; revoke the old token |
| A user's authenticator | `php artisan cloudops:owner:reset-2fa <email> --confirm=<email>` (new secret, new recovery codes, sessions ended) |
| A website's deploy key | no rotation operation exists; the key stays for the website's lifetime (it is read-only access to its own repository) |
| The panel's `APP_KEY` | do not rotate casually: it encrypts webhook secrets, TOTP secrets, R2 credentials and recovery keys. If it is lost: re-enter the R2 credentials, import the recovery key, rotate every webhook secret, re-enrol every authenticator |
| A website's `APP_KEY` | never changed by CloudOps (generated once); the Environment page refuses to set or remove it |

### 12.8 Installing or updating the video guide

Copy the four files to the server, then put them in place as the panel user (nothing to restart):

```bash
sudo install -d -m 0750 -o cloudops -g cloudops /srv/cloudops/panel/shared/storage/app/guide
sudo install -m 0640 -o cloudops -g cloudops guide.mp4 guide.vtt chapters.json poster.jpg \
  /srv/cloudops/panel/shared/storage/app/guide/
```

The page then shows the player. Removing `guide.mp4` brings back the "not on this server yet" note.

### 12.7 Common errors and fixes

| Symptom / message | Cause | Fix |
|---|---|---|
| "The CloudOps agent is not reachable" (panel) | agent stopped, or socket permissions wrong | `systemctl status cloudops-agent`, `journalctl -u cloudops-agent`; socket must be `root:cloudops 0660`; `install-agent.sh --verify` |
| `unauthorized` from `cloudops-agent call` | called as a user other than `cloudops` or root | run as root or `sudo -u cloudops` |
| `busy` / "another deployment or change of this application is running" | the per-website lock is held | wait for the running operation (Activity) |
| "less free disk space than the deployment floor" | free space under `/srv/cloudops/apps` below `deploy_min_free_mb` | free disk (old releases are cleaned only by deployments), or lower the floor in `agent.json` and restart the agent |
| "this server is configured for at most N applications/queue workers" | `max_applications` / `max_workers` | delete websites, or raise the limit in `agent.json` |
| "hostname X is served by … configuration (file); CloudOps never takes it over" | another Nginx site (CloudForge's or hand-written) serves the name | remove it there, or use another hostname |
| "hostname X is already attached to CloudOps application Y" / "reserved by CloudOps itself (the panel)" | name in use | remove it from the other website first |
| "backups of an earlier website named X are kept on this server…" / "off-server copies … are kept in R2" | kept backups of a deleted website | delete them (Settings → Kept backups) or, as administrator, tick **Reuse the kept backups** |
| "cloudops_admin is missing or lacks privileges (scripts/setup-mysql.sh)" | MySQL accounts not set up | `setup-mysql.sh --apply` |
| "the application has a database: delete it first (db.delete)" (CLI deletion) | `app.delete` refuses websites with a database or workers | use the panel's Delete (it removes them in order), or `cloudops:db <slug> delete --confirm=<slug>` and `cloudops:workers <slug> --count=0 --scheduler=off` first |
| "the hostname is not under a managed domain: add its domain first" | HTTPS requested outside managed domains | Domains & SSL → add and secure the domain |
| "no Cloudflare token" / token `missing` or `invalid` | `/etc/cloudops/cloudflare-token` absent, not root `0600`, or a symlink | place the token file correctly |
| "Cloudflare refused the request (check the token's zone and permission)" | token lacks SSL/Certificates Edit on that zone, or the IP filter excludes the server | fix the token at Cloudflare |
| "Let's Encrypt needs certbot on the server…" | `method: lets_encrypt` is not implemented | use Origin CA (proxied hostnames) |
| Public panel answers 403 "Cloudflare Access is not configured" | `CLOUDOPS_ACCESS_TEAM_DOMAIN`/`CLOUDOPS_ACCESS_AUD` empty (fails closed) | set them (`install-panel.sh --access-team … --access-aud …`) |
| Public panel 403 "This panel is reached through Cloudflare Access" | request without a valid Access token (direct to the origin, wrong application, login token) | go through the Access URL; check the AUD |
| Direct mode: everyone gets 403 **[branch]** | the hostname is DNS-only (not proxied), or Cloudflare's ranges in the site are outdated | proxy the hostname; re-run `install-panel.sh --apply` |
| `/setup` answers 404 | an account exists; or the request is not through Access with an owner email; or (direct mode) no pending setup code; or the loopback site | sign in instead; check `CLOUDOPS_OWNER_EMAILS`; issue `cloudops:setup-code` |
| "These credentials do not match" although the password is right | the account has no authenticator while it is required (e.g. after switching `CLOUDOPS_TWO_FACTOR` back to `required`) | `cloudops:owner:reset-2fa <email> --confirm=<email>` |
| "Too many attempts. Try again in N seconds." | rate limit (5 failures) | wait (5 min password, 15 min second factor or setup code) |
| GitHub/GitLab deliveries fail behind Access | Access blocks `/hooks` | add an Access application on `<host>/hooks` with a Bypass policy |
| Webhook "invalid signature" | secret mismatch or wrong slug | `cloudops:app:webhook <slug>` and update the provider |
| Webhook 202 "push to another branch ignored" | branch differs from the website's | change the branch in Settings, or push to it |
| Deployment fails at `fetch` | deploy key not added to the repository, wrong URL/branch, host key not GitHub's (only GitHub's keys are pinned) | add the public key as a read-only deploy key; check URL/branch |
| `validate`: "artisan … is missing" / "public/index.php is missing" | wrong type or document root | fix the repository or the website settings |
| `npm_ci`: "a package-lock.json is required" | lockfile not committed | commit `package-lock.json` |
| `check_output`: "the public folder X/ has no index.html after the build" | wrong public folder for the build output | Settings → Publishing → set `dist`, `build`, `out`… |
| Laravel `pre_switch_health` / `post_switch_health` failed (not 200) | the health path does not answer 200 (no `/up` route, missing database, `APP_KEY`/config errors) | add the route or change the health path; create the database; read the deployment log and Logs → Laravel |
| Next.js/Node.js `pre_switch_health`: "listen on 127.0.0.1" | the process listens on `0.0.0.0`/`::` | listen on `HOST`/`HOSTNAME` (127.0.0.1) and `PORT` |
| Next.js/Node.js: "slot … stopped: the process exited (see the runtime log)" | the process crashes at start | Logs → Node.js; check `start` script and `.env` |
| `post_switch_health` failed → `rolled_back` | the new release does not work behind Nginx | the previous release is serving; fix and redeploy |
| "the website is suspended: resume it first" | suspended websites refuse deployments, workers, scheduler | Settings → Resume |
| "queue workers and the scheduler are for Laravel applications" / "deploy the application first" | workers need a deployed Laravel website | deploy first |
| `install-panel.sh`: "… is missing: the CloudOps Nginx include is installed in Phase 6" | no CloudOps site yet, so no bridge | `cloudops-agent call tls.zone.add …` (or create a website) first (§3.2) |
| `install-panel.sh`: "no CloudOps certificate covers HOST" | the panel's domain is not managed | `tls.zone.add` for its domain |
| `setup-mysql.sh --apply` fails at the last grant | `cloudops_panel` does not exist yet | run it again after `install-panel.sh` |
| DNS: "the token reaches more than this domain…" / state `dns_error` with a broad token | the DNS token is not zone-restricted | create one from "Edit zone DNS" for that zone only |
| DNS: "this record was not made by CloudOps: change it in Cloudflare" | a record by someone else uses the name | change or remove it at Cloudflare |
| R2: "the R2 endpoint refused the connection: check the Account ID" / "the storage refused the credentials" / "the bucket does not exist or the token does not reach it" | wrong Account ID, key/secret or bucket permission | fix in Settings → Backup storage (nothing changes until a test passes) |
| R2: "This copy was encrypted with a recovery key CloudOps does not have (…xxxxxxxx)" | an older key not imported | Settings → Backup storage → Use a recovery key from before |
| File Manager: "X is protected…" | `.env`, keys and credential files are never handled there | use the Environment page; manage keys outside the panel |
| File Manager: "the file manager needs Linux 5.6 or later" | no `openat2` support and no fallback possible | upgrade the kernel |
| File Manager: transfer refused | the transfer folder is not `0700` owned by `cloudops` | `install-panel.sh --apply` recreates it |
| HTTP 419 in the panel | the session expired (60 minutes) or the CSRF token is stale | reload and sign in again |

---

## 13. Glossary

| Term | Meaning |
|---|---|
| **Agent** | `cloudops-agent`, the Go program running as root that performs every privileged operation |
| **Allowlist / catalogue** | `contracts/catalogue.json`: the finite list of operations the agent may serve |
| **Area** | one part of a website the File Manager shows: `source`, `live`, `storage`, `logs` |
| **Bridge (include)** | `/etc/nginx/conf.d/zz-cloudops.conf`, the only CloudOps file in `/etc/nginx`, including `/etc/cloudops/nginx/sites/*.conf` |
| **CloudForge** | the owner's infrastructure tool (servers, firewall, packages, Nginx installation, Docker, Jenkins, Cloudflare zones); owns everything CloudOps does not |
| **`co-<slug>`** | a website's Linux user and group |
| **`co_<slug>`** | a website's MySQL database and user |
| **Current** | the symlink `<app>/current` pointing to the live release |
| **Deploy key** | a website's ed25519 key pair; the public half is added to the repository as a read-only deploy key |
| **Direct mode** | **[branch]** the public panel without Cloudflare Access (`CLOUDOPS_ACCESS_MODE=direct`) |
| **Files helper** | the agent binary run as `cloudops-agent files-helper` under a website's user for File Manager operations |
| **Hosting account** | a group of websites and managed domains with members (owner, developer, viewer) |
| **Hosting job** | a long panel operation run by the queue worker (securing a domain, renewing certificates, issuing one, file copy/delete/archive/extract, import) |
| **Kept backups** | backups of a website that was deleted with its backups kept |
| **Managed domain** | a domain CloudOps holds a certificate for (`tls.zone.add`), and a panel record (`domains`) owned by a hosting account |
| **Origin CA** | Cloudflare's certificate authority for origin servers; its certificates are trusted by Cloudflare's edge only |
| **Parked site** | `~parked.conf`: "coming soon" for a managed domain's apex and `www` that no website serves |
| **Placeholder release** | `releases/00000000T000000Z`, what a website serves before its first deployment |
| **Pre-/post-switch health check** | the health path requested against the new release before it goes live (FastCGI or the slot's port) and through Nginx after |
| **Recipient / identity / recovery key** | age X25519 public key (`age1…`) used to encrypt off-server copies / the private key (`AGE-SECRET-KEY-1…`) that decrypts them, which the owner keeps |
| **Release** | a self-contained directory `<app>/releases/<id>` built by one deployment |
| **Role `panel` / `root`** | the two kinds of authorised agent callers: the panel's uid, and uid 0 |
| **Safety backup** | the backup a restore takes first (label `safety`), put back if the restore fails |
| **Secret parameter** | an operation parameter masked as `***` in the agent audit log and never returned |
| **Slot (a/b)** | one of a Next.js/Node.js website's two process units; the active slot serves, the other takes the next release |
| **Slug** | a website's identifier |
| **Suspension** | taking a website offline (503 page) without deleting anything |
| **Upload website** | a website whose code comes from its uploaded files (`source/`) instead of Git |
| **Verified domain** | a managed domain whose control is proven (zone-only DNS token accepted) or approved by an administrator |

---

## 14. MCP access for AI agents

An AI agent (Claude Code, Claude Desktop through `mcp-remote`, Cursor, any MCP client) can use the
whole panel through the **MCP endpoint**: `https://<MCP hostname>/mcp` when the server has a
dedicated MCP hostname (below), otherwise `https://<panel hostname>/mcp`. The complete, generated
reference of every tool is **`docs/MCP-API.md`**; this section is the overview. Available on
`main` and on branch `no-cloudflare-access`.

| Part | What it is | Source |
|---|---|---|
| Endpoint | `POST /mcp`, MCP Streamable HTTP, one JSON-RPC 2.0 message per request, JSON answers, stateless; `initialize`, `ping`, `tools/list`, `tools/call`. Outside the web group (no session, cookie or CSRF token), rate-limited to 240 requests per minute per token (`throttle:mcp`). A request whose `Origin` is another site is refused. | `routes/mcp.php`, `app/Http/Controllers/McpEndpointController.php`, `app/Mcp/Server.php` |
| Tokens | Settings → **MCP access** (platform administrators): name, *Full access* or *Read only*, optional expiry (7, 30, 90, 365 days). The token (`cop_mcp_` + 43 characters) is shown once, inside the prompt to give the agent; the panel keeps its SHA-256 (`mcp_tokens`), the last use, the address and the number of calls. Revoking stops it at once; deleting the account deletes its tokens. | `app/Http/Controllers/McpSettingsController.php`, `app/Models/McpToken.php`, `resources/views/settings/mcp*.blade.php` |
| Tools | **116**: one per panel route an account can use (112, `app/Mcp/catalogue.php`) and four of the MCP's own: `cloudops_guide`, `cloudops_whoami`, `deployments_wait`, `jobs_wait`. `McpCatalogueTest` fails when a panel route has no tool or a tool names no route. | `app/Mcp/Tools.php`, `app/Mcp/catalogue.php` |
| How a tool runs | `RouteBridge` runs the tool's panel route **as the token's account, through the route's own middleware** (signed-in account, `can:*` gates, `throttle:*`, `AuthorizeWebsite` with its account boundary, model binding), leaving out only browser layers (cookies, session cookie, CSRF, the Cloudflare Access check). The answer is the panel's: flashed message and field errors, redirect, a page's data as JSON (models without their hidden fields), JSON, or a file (≤ 8 MiB). A read-only token runs only the reading tools; administrator tools are listed only for administrators. | `app/Mcp/RouteBridge.php`, `app/Mcp/Serializer.php`, `app/Mcp/Result.php` |
| Agent prompt | Shown with each new token: how to connect (Claude Code command, JSON configuration with headers, `mcp-remote` for local-only clients), the rules (ask before destructive actions, follow deployments and jobs, no shell, keep secrets out of answers). The server's `initialize` instructions and `cloudops_guide` repeat the essentials and the step-by-step deployment of each kind of application. | `app/Mcp/Handoff.php` |
| Audit | Every call: `audit_events` (`mcp.<tool>`, actor `mcp:<token id>:user:<id>`); the panel action writes its own activity entries as the account; invalid tokens are recorded as `mcp.request invalid_token`. | `app/Mcp/Tools.php` |
| Reference | `php artisan cloudops:mcp:docs` regenerates `docs/MCP-API.md`; a test fails when it is out of date. | `app/Mcp/ApiDocument.php`, `app/Console/Commands/McpDocs.php` |

**A dedicated MCP hostname** (D-31; `install-panel.sh --mcp-hostname mcp.example.com`, its DNS record
proxied by Cloudflare, e.g. made on the managed domain's page): Nginx site
`/etc/cloudops/nginx/sites/_panel-mcp.conf` serves `https://<MCP hostname>/mcp` and nothing else
(every other path 404), is **not** behind Cloudflare Access and admits only Cloudflare's addresses
(a `geo` on `$realip_remote_addr`, the ranges copied from `cloudflare-realip.conf`). PHP always
receives the same request (`/mcp` served by `index.php`, the client's URL is not passed), so no
address reaches another panel page through it. The MCP token alone authenticates an agent; the
panel itself keeps Cloudflare Access and its second factor. Settings → MCP access and the agent
prompt then give this address, without Access headers. `install-panel.sh --verify` checks the
site (only `/mcp`, the Cloudflare-only rule, HTTP → HTTPS, a non-Cloudflare client refused 403,
the managed certificate). `--mcp-hostname none` removes it.

**Without one, behind Cloudflare Access** (default mode) an agent cannot sign in to Access: add an Access
application for `<panel hostname>/mcp` with a *Bypass* policy (the MCP token stays required), or
an Access *service token* allowed by a *Service Auth* policy, whose `CF-Access-Client-Id` and
`CF-Access-Client-Secret` headers the agent sends. Settings → MCP access says so when Access is
configured. In direct mode (branch `no-cloudflare-access`) the endpoint is reached through
Cloudflare like the panel; Nginx's Cloudflare-only rule applies to it too.

**Limits.** No shell and no root: the MCP can do exactly what the panel can (the agent's own
allowlist, the account's permissions). Request bodies are limited to 12 MB by the panel's public
site (base64 makes files a third larger): large files and ZIP imports go through the chunked upload
tools. Through Cloudflare a request is cut after about 100 seconds; long work runs as deployments
and jobs (`deployments_wait`, `jobs_wait`), and the few actions that work inside the request
(deleting a website with its final backup, reverting, off-server backup transfers) keep running if
the connection is cut: check with the matching reading tool before retrying.

## Appendix A — Known discrepancies between docs and code

The code is authoritative; each line names the document and what the code does instead.

| # | Document | Says | The code |
|---|---|---|---|
| 1 | `agent/README.md` (status line) | "agent 0.7.1"; implemented operations end at `cert.issue`; "every other catalogue operation is refused until its phase marks it implemented"; backups "`local` until D-23" | all 69 catalogue operations are implemented (agent 0.17.0 per the docs); off-server copies to R2 exist |
| 2 | `panel/README.md` | panel "served on `127.0.0.1:8090` only… Phase 8 gives it a hostname"; data model lists 5 tables; UI lists a subset of pages | the panel has a public site (Access or direct mode) and 17 models/tables of its own plus Laravel's; many more pages (§5) |
| 3 | `README.md` | repository layout lists only `bootstrap-host.sh` and `vps-audit.sh` under `scripts/`; CI "Go and PHP jobs once their code exists"; the intro omits Node.js apps | `scripts/` has 8 tools (§3); CI runs the Go and PHP jobs; type `node` exists |
| 4 | `CLAUDE.md` ("Not built" list) | "a Node.js runtime" is not built | the Next.js and Node.js runtime is built (types `nextjs`, `node`, §2.15) |
| 5 | `docs/01-overview-and-scope.md` | static sites and Node.js listed as "Later" | both are implemented |
| 6 | `docs/02-architecture.md` §6 (layout) | `<app>/logs/` holds "Nginx access/error logs, PHP-FPM slow log"; release names `20261007110000`; no `source/` or `slots/` | Nginx and slow logs are in `/var/log/cloudops/{nginx,php}/` (root-owned); `<app>/logs` holds deployment logs, `php-error.log`, `scheduler.log`; release ids are `YYYYMMDDTHHMMSSZ[-N]`; `source/` and `slots/` exist |
| 7 | `docs/02-architecture.md` §6 (PHP-FPM, Nginx) | "Per-application overrides are allowed"; `open_basedir` "the application directory and its tmp/"; an HTTP block that redirects "when 'force HTTPS' is on" | no per-website override exists (fixed pool template); `open_basedir = <app>/`; HTTP redirects to HTTPS whenever a certificate covers the hostname (no setting) |
| 8 | `docs/02-architecture.md` §10 (creation-time) | `app.create` checks repository access (`git ls-remote`), always issues the certificate, prepares worker units and the cron entry, generates the webhook secret and starts the first deployment | `app.create` does none of the repository check (`app.git.check` exists but the panel never calls it); certificates only for hostnames under a managed domain; workers/scheduler started by the panel after the first successful deployment; the webhook secret is the panel's; a Git website is never deployed automatically (only imports queue a first deployment) |
| 9 | `docs/02-architecture.md` §10 (plain PHP) | "link the configured shared paths (for example `uploads/` and `.env`)" | plain PHP links only `storage/`; `.env` is **not** linked into PHP releases; no configurable shared paths |
| 10 | `docs/02-architecture.md` §10 (health checks, rollback) | timeout and attempts "configurable"; manual revert "exposed in the UI in a later version" | fixed (3 attempts × 10 s); the Deployments page has Revert |
| 11 | `docs/02-architecture.md` §11 | custom cron jobs stored in the scheduler file; Horizon | not built |
| 12 | `docs/02-architecture.md` §12 (secrets table) | `.env` values and DB passwords in the panel database (encrypted); the Cloudflare token in `/etc/cloudops/agent.json`; the panel key in `/etc/cloudops/panel.key` | the panel stores no `.env` value or DB password (masked by the agent); Origin CA token in `/etc/cloudops/cloudflare-token`, DNS tokens in `/etc/cloudops/dns/<zone>.token`; `agent.json` holds no secret; the panel key is `APP_KEY` in `/srv/cloudops/panel/shared/.env` |
| 13 | `docs/02-architecture.md` §13 (D-10, D-12, D-21) | Let's Encrypt HTTP-01 for DNS-only hostnames accepted; server secrets only in the agent configuration; one token with Zone Read, DNS Read, SSL Edit | `cert.issue` refuses `lets_encrypt` (certbot not installed); separate root-only token files; one Origin CA token (SSL and Certificates Edit) plus one DNS token per zone |
| 14 | `docs/HOSTING-PLATFORM.md` | links to `01-architecture.md` and `03-agent-contracts.md` | those files do not exist (`docs/02-architecture.md`, `contracts/README.md`) |
| 15 | `docs/HOSTING-PLATFORM.md` (websites from a ZIP) | "Giving the website a repository (`app.update`) makes it a Git website" | true in the agent, but the panel's Settings form **prohibits** repository fields for upload websites; only a direct agent call can do it |
| 16 | `docs/NODE-RUNTIME.md` §2 ("Everything else") | Nginx proxies "16 MB bodies" to a Next.js website | `client_max_body_size 64m` for Next.js and Node.js sites (the same document's §2b says 64 MB) |
| 17 | `docs/CERTIFICATES.md` §10 | "CloudOps … does not create DNS records"; header "Agent 0.9.0" | with a zone-only DNS token connected, CloudOps creates and deletes website address records (§2.18) |
| 18 | `docs/BACKUPS-OFF-SERVER.md` ("If the server is lost") | `age -d … \| tar -x` gives `manifest.json`, `db.sql.gz`, `shared.tar.gz` | an upload website's copy also holds `source.tar.gz` |
| 19 | `docs/SECURITY-MODEL.md` | "password plus mandatory TOTP"; "Cloudflare Access in front"; each website has "its own PHP-FPM pool and socket"; `secret-scan.sh` "runs before every commit" | on this branch Access and the authenticator are optional (direct mode, `CLOUDOPS_TWO_FACTOR=off`); static, Next.js and Node.js websites have no pool; the repository contains no commit hook (CI runs the scan) |
| 20 | `docs/HOSTING-WORKFLOW.md` §4 | type "`laravel` or `php`" (state of agent 0.8.0; the document says older sections were not updated) | five types |
| 21 | `docs/PANEL-ACCESS.md` §2 | sign-in "password + TOTP (mandatory)" | mandatory on `main`; optional on this branch (§7 of the same document) |
| 22 | `scripts/uninstall.sh` (header) | the panel step removes "its loopback site" | the public site `_panel-public.conf` is not removed in that step; it disappears with `/etc/cloudops` and the bridge in the next step |

Also observed in the code (no document claims otherwise): `cloudops:owner:create` and
`cloudops:user:create` always enrol an authenticator, even with `CLOUDOPS_TWO_FACTOR=off`
**[branch]**; `cloudops:app:delete` calls `app.delete` directly (no final backup and no automatic
removal of database/workers), unlike the panel's Delete; the panel's Environment page shows and
saves `.env` for plain PHP websites although their releases do not link it.

---

## Appendix B — Source map

| Area | Files |
|---|---|
| Contracts | `contracts/catalogue.json`, `contracts/ownership.json`, `contracts/schemas/{envelope,common,operations}.schema.json`, `contracts/README.md`, `contracts/examples/` |
| Agent entry point | `agent/cmd/cloudops-agent/main.go`, `platform_linux.go` |
| Agent boundary | `agent/internal/server/server.go`, `peercred/`, `audit/audit.go`, `contracts/contracts.go`, `protocol/protocol.go`, `config/config.go` |
| Agent safety primitives | `agent/internal/system/runner.go`, `fsx/`, `ownership/ownership.go`, `users/users.go` |
| Operations | `agent/internal/ops/ops.go` (registry, allowlisted binaries), `app.go`, `hosting.go`, `deploy.go`, `node.go`, `suspend.go`, `db.go`, `workers.go`, `logs.go`, `backup.go`, `remote.go`, `tls.go`, `cert.go`, `dns.go`, `files.go`, `transfer_linux.go`, `parked.go`, `refresh.go`, `prerequisites.go`, `host.go` |
| Subsystems | `agent/internal/apps/apps.go`, `nginx/{nginx,parked,lock_linux}.go`, `phpfpm/phpfpm.go`, `node/node.go`, `workers/workers.go`, `deploy/{deploy,node}.go`, `fcgi/client.go`, `mysql/{mysql,dump}.go`, `backup/{backup,destination}.go`, `remote/remote.go`, `certs/{certs,store}.go`, `cfdns/cfdns.go`, `files/*`, `manifest/manifest.go` |
| Packaging | `agent/packaging/{agent.json, cloudops-agent.service, cloudops-tls-renew.service, cloudops-tls-renew.timer, logrotate.conf, tmpfiles.conf}` |
| Panel routing and middleware | `panel/routes/{web,webhooks,console}.php`, `panel/bootstrap/app.php`, `panel/app/Http/Middleware/*`, `panel/app/Providers/AppServiceProvider.php` |
| Panel auth | `panel/app/Auth/*`, `panel/app/Http/Controllers/Auth/*` |
| Panel controllers | `panel/app/Http/Controllers/*` (26 feature controllers, the base `Controller`, the `Concerns/ReceivesChunks` trait) and `Auth/*` (3 sign-in controllers) |
| Panel domain logic | `panel/app/Agent/{Agent,AgentClient}.php`, `Applications/{Provisioner,EnvFile}.php`, `Deployments/Deployer.php`, `Domains/{Hostnames,DnsRecords,DnsCheck,DomainChecker}.php`, `Files/{Areas,Transfers,ZipInspector}.php`, `Backups/{RemoteBackups,RecoveryKeys}.php`, `Monitoring/{Monitor,ConflictScanner}.php`, `Support/*`, `Policies/*`, `Webhooks/Signature.php` |
| Panel jobs | `panel/app/Jobs/{RunDeployment,RunBackupTask,RunHostingJob}.php`, `panel/app/Jobs/Hosting/*` |
| Panel commands | `panel/app/Console/Commands/*` |
| Panel data | `panel/database/migrations/*`, `panel/app/Models/*` |
| Panel configuration | `panel/config/cloudops.php`, `panel/config/*.php`, `panel/.env.example` |
| Panel views and assets | `panel/resources/views/**`, `panel/resources/css/app.css`, `panel/resources/js/*` |
| Installers and tools | `scripts/*.sh` |
| Tests | `agent/**/*_test.go`, `agent/test/*.sh`, `panel/tests/{Feature,Unit}/*`, `.github/workflows/ci.yml` |
| Design and operations documents | `docs/*.md` |
