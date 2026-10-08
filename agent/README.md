# agent/ — CloudOps agent (Go)

**Status: agent 0.7.1 — Phases 4–7, 9, 10, 11 (local) VERIFIED ON VPS, 2026-10-08; `cert.issue` (Phase 8) implemented and unit-tested, waiting on the owner's token.** Implemented: `system.prerequisites.read`,
`nginx.hostnames.read`, `app.list`, `app.read`, `app.create`, `app.delete`, `app.env.write`,
`app.deploykey.read`, `app.git.check`, `deploy.run`, `deploy.revert`, `deploy.list`, `deploy.read`,
`db.create`, `db.rotate`, `db.status`, `db.delete`, `worker.apply`, `worker.restart`,
`worker.status`, `scheduler.apply`, `logs.read`, `backup.run`, `backup.list`, `backup.restore`, `cert.issue`.
Every other catalogue operation is refused until its phase marks it implemented.

The agent is the only privileged CloudOps component. It runs as root under systemd
(`cloudops-agent.service`), listens on the Unix socket `/run/cloudops/agent.sock`, and serves
only the operations that `contracts/catalogue.json` marks `implemented` **and** that have a
handler. It never listens on TCP.

## How a request is handled (`internal/server`)

1. **Identity first.** The caller's uid, gid and pid come from the kernel (`SO_PEERCRED`) before a
   byte of the request is read. Two layers: the socket is `root:cloudops 0660`, so only root and
   the `cloudops` group can connect; then only the panel user's uid (role `panel`) or uid 0 (role
   `root`) is served. Anyone else is `unauthorized`.
2. **Bounded read:** one JSON line, at most 256 KiB, within 10 s (`request_too_large`, `timeout`).
3. **Envelope:** protocol version, then the envelope schema (`bad_request`).
4. **Allowlist:** in the catalogue, `implemented`, handled, and not `never_offered`
   (`unknown_operation`).
5. **Role:** the catalogue's `roles` (`forbidden`).
6. **Parameters:** the operation's schema (`invalid_params`). Errors name locations and keywords,
   never values.
7. **Run** with the operation's timeout (`timeout`).
8. **Result check:** the result must match its own schema; otherwise `internal` and nothing is
   sent.
9. **Audit:** one JSON line per request in `/var/log/cloudops/agent-audit.log` (root, 0600,
   rotated at 10 MiB × 5), secret parameters masked. Refusals are audited too.

## Safety properties built into the code

| Package | Property |
|---|---|
| `internal/system` | No shell. A command is an absolute path from a fixed allowlist plus an argument array. Shells, `env`, `sudo`, `su`, `runuser` and `setpriv` can never be allowlisted. Clean environment, timeout that kills the whole process group, output capped |
| `internal/mysql` | Application databases as `cloudops_admin` (auth_socket as root, no password; `scripts/setup-mysql.sh`): names only in the `co_` namespace, SQL on the client's stdin (never in argv), GRANT wildcards escaped, a database or user CloudOps did not create never adopted, MySQL messages never passed on |
| `internal/workers` | Queue workers as instances of a CloudOps-written systemd template (`cloudops-<slug>-worker@.service`, as `co-<slug>`, `ProtectSystem=strict`, limits, a stop timeout above the job timeout) and the scheduler entry `/etc/cron.d/cloudops-<slug>`; only these units are ever started, stopped or restarted, by exact name |
| `internal/backup` | `mysqldump` as `cloudops_admin` and `tar` of `shared/` **as the application user**, streamed through gzip and SHA-256 into root-only `/var/lib/cloudops/backups/<slug>/<id>/` (7 kept, `local` until D-23); a restore verifies every checksum first, recreates the database, extracts as the application user and swaps `shared/` atomically |
| Logs | Nginx's and PHP-FPM's root masters write only to root-owned `/var/log/cloudops/{nginx,php}/` (never into an application directory); `logs.read` serves fixed sources, without following symlinks, with every `.env` secret masked; logrotate rotates an application's own logs as that user |
| `internal/certs` | Cloudflare Origin CA: key and CSR made on the server, CloudOps' own narrow token from a root-only file, the certificate checked against the key and the hostname; HTTPS sites (`listen 443 ssl http2`, HSTS, real IP from Cloudflare's ranges only) |
| `internal/fsx` | The only way to change files. Every path is checked against `contracts/ownership.json`, again after resolving symlinks in the parent; a final symlink is never followed; writes are atomic |
| `internal/ownership` | "Owned AND not denied." `/etc/nginx` (except `conf.d/zz-cloudops.conf`), CloudForge's paths, Docker, Jenkins, the firewall, apt, SSH, sudoers, MySQL's files, `/usr`, `/home`, `/root`… are refused |
| `internal/contracts` | Embeds `contracts/`; a test fails if the embedded copy differs |
| `internal/users` | Only `co-<slug>`; an existing user or group of that name is never adopted; `www-data` joins the app group so Nginx can read static files |
| `internal/phpfpm` | CloudOps' own master per version (`cloudops-php<ver>-fpm.service`); pool per app as `co-<slug>`, `open_basedir` = the app directory, socket `/run/cloudops/php/<ver>/<slug>.sock`; `php-fpm --test` before every graceful reload, previous pool restored on failure |
| `internal/nginx` | Sites only in `/etc/cloudops/nginx/sites/`, one bridge include; `nginx -t` before every reload, previous file restored on failure and no reload; a reload returns only once Nginx runs workers with the new configuration; shared lock `/run/lock/nginx-config.lock` (F3); hostname conflicts detected across every `server_name` (`nginx -T`), CloudForge's included; `disable_symlinks if_not_owner` on every site |
| `internal/deploy` | Release directories, shared `.env`/`storage`, Git (deploy key, `protocol.allow=never` except https/ssh, `.git` removed), Composer and npm **as the application user** (`node_modules` removed after the build), `storage:link`, `optimize`, opt-in migrations, a permissions step (only the document root becomes readable by the web server), pre-switch health check **straight to the application's PHP-FPM pool** (FastCGI, `internal/fcgi`), atomic `current` switch, post-switch health check **through Nginx** on 127.0.0.1, automatic revert to the previous release **without a rebuild**, retention (5; the live and previous releases are never removed), one deployment per application at a time, step logs with every `.env` secret value masked |

## Build, install, test

```bash
# build (from agent/) — static linux/arm64 binary
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=0.3.0" -o cloudops-agent ./cmd/cloudops-agent

# install on the server (root): dry run first
sudo bash scripts/install-agent.sh --dry-run --binary ./cloudops-agent --sha256 "$(sha256sum cloudops-agent | cut -d' ' -f1)"
sudo bash scripts/install-agent.sh --apply   --binary ./cloudops-agent --sha256 "$(sha256sum cloudops-agent | cut -d' ' -f1)"
sudo bash scripts/install-agent.sh --verify

# M1 boundary test (root): real calls as cloudops, root, nobody and a stranger uid
sudo bash agent/test/integration-m1.sh
# panel <-> agent (Phase 5), application provisioning (M2, Phase 6), deployment and rollback
# (M3, Phase 7; needs the application test-laravel, see docs/CLOUDOPS-SERVER-STATE.md)
sudo bash agent/test/integration-panel.sh
sudo bash agent/test/integration-m2.sh
sudo bash agent/test/integration-m3.sh
sudo bash agent/test/integration-webhook.sh
sudo bash agent/test/integration-auth.sh     # panel sign-in, 2FA and UI (Phase 8)
sudo bash agent/test/integration-db.sh       # databases (Phase 9; after scripts/setup-mysql.sh --apply)
sudo bash agent/test/integration-workers.sh  # queue workers and the scheduler (Phase 10)
sudo bash agent/test/integration-backup.sh   # logs, disk floor, backups, restore drill (Phase 11)
sudo bash agent/test/acceptance-v1.sh        # the 26 V1 acceptance items, end to end

# talk to it
sudo -u cloudops /usr/local/sbin/cloudops-agent call system.prerequisites.read
```

`scripts/install-agent.sh` creates the `cloudops` user and group (system, `/usr/sbin/nologin`), the
CloudOps base directories, `/etc/tmpfiles.d/cloudops.conf`, `/usr/local/sbin/cloudops-agent`,
`/etc/cloudops/agent.json` (0600, only if absent) and the hardened unit
(`agent/packaging/cloudops-agent.service`: `NoNewPrivileges`, `ProtectHome`, `PrivateTmp`,
`ProtectKernel*`, `RestrictSUIDSGID`, memory/CPU/task limits). It proves `/etc/nginx`, the firewall
and the listening ports unchanged.

## Tests

| Where | What |
|---|---|
| `go test ./...` (CI, with `-race`) | contracts, ownership (every deny-list entry), fsx (symlink escapes), runner (allowlist, timeout, output cap), audit (masking, rotation, mode), config, prerequisites (fake host), server (every refusal path on a real socket) |
| CI job *Agent integration* | the installer and `integration-m1.sh` on a real systemd runner, with real cross-user peer credentials |
| The CloudOps server | the same, plus `ready=true` — recorded in `docs/CLOUDOPS-SERVER-STATE.md`, Phase 4 |

## Configuration

`/etc/cloudops/agent.json` (root, 0600; the agent refuses a group- or world-readable file).
Unknown keys are an error. It holds no secret in V1. See `agent/packaging/agent.json`.
