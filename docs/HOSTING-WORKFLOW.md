# CloudOps — hosting workflow

What happens, step by step, when an administrator hosts a Laravel application for
`example.com` with CloudOps, and how each part works. State: agent 0.8.0, 2026-10-08. Verified
end to end on the CloudOps server by `agent/test/integration-hosting.sh` (H1–H25, 123/123) and
`agent/test/acceptance-v1.sh` (24 pass, 2 blocked on owner actions).

> **Since then (2026-10-09, agent 0.15.0):**
> - Acceptance: 26/26.
> - Hosting suite: H1–H27; H26 is suspension, H27 is backups kept after a website is deleted.
> - Off-server backups (D-23): done, to Cloudflare R2 ([BACKUPS-OFF-SERVER.md](BACKUPS-OFF-SERVER.md)).
> - Upload websites' files are in every backup. A restore keeps the live database settings,
>   checks the website's health, and rolls back to the safety backup when that check fails.
> - Websites can be suspended, and people invited from the panel ([HOSTING-PLATFORM.md](HOSTING-PLATFORM.md)).
>
> The sections below describe 0.8.0 where they were not updated.

Contents: 1 Architecture · 2 Agent security boundary · 3 Application lifecycle · 4 Hosting
workflow (example.com) · 5 Domains · 6 DNS · 7 PHP-FPM · 8 Nginx boundary · 9 MySQL ·
10 Environment · 11 Deployment · 12 Rollback · 13 Workers · 14 Scheduler · 15 Logs · 16 Backups ·
17 Capacity · 18 Deletion · 19 CloudForge integration · 20 HTTPS and certificates ·
21 Security model · 22 Disaster recovery limits · 23 Production checklist · 24 Tests

---

## 1. Architecture

```
Browser ──HTTP──> Nginx (CloudForge-owned) ──> panel site 127.0.0.1:8090 (CloudOps)
                                                │  Laravel 13 panel, user cloudops, no privileges
                                                │  JSON lines over a Unix socket
                                                ▼
                                    /run/cloudops/agent.sock (root:cloudops 0660)
                                                │
                                    cloudops-agent (Go, root): a finite list of operations
                                                │
        ┌──────────────┬───────────────┬────────┴──────┬───────────────┬──────────────┐
   Linux users    /srv/cloudops    PHP-FPM pools   Nginx sites      MySQL        systemd/cron
   co-<slug>      apps/<slug>      /etc/cloudops/  /etc/cloudops/   co_<slug>    cloudops-<slug>-*
                                   php/8.3/pool.d  nginx/sites
```

- The **panel** is the only user interface. It never runs a privileged command; every change
  to the server is an agent operation.
- The **agent** is the only privileged component. It serves only the operations in
  `contracts/catalogue.json`, validates every request and result against
  `contracts/schemas/`, and refuses anything CloudOps does not own (`contracts/ownership.json`).
- **CloudForge** owns the host: `/etc/nginx`, the firewall, port 443, Docker, Jenkins and the
  cloud account. CloudOps changes none of it (section 19).

## 2. Agent security boundary

| Property | How |
|---|---|
| Unix socket only, never TCP | `/run/cloudops/agent.sock`, `root:cloudops 0660` |
| Who may call | `SO_PEERCRED`: the panel user (`cloudops`) and root; everyone else refused and audited |
| What may be called | the catalogue only; `shell.*`, `exec`, `file.write`, `docker.*`, `firewall.*`, `systemd.*`, `sql.*`... are listed as never offered |
| Parameters | JSON Schema with `additionalProperties: false`, re-validated in Go (slugs, hostnames, git URLs, branches, paths) |
| Commands | absolute, allowlisted binaries only, never a shell; build steps run as the application user |
| Files | only inside CloudOps-owned paths; root reads of application-owned files use `openat(O_NOFOLLOW)` and refuse FIFOs |
| Audit | every call in `/var/log/cloudops/agent-audit.log` (root 0600) with secret parameters masked |

## 3. Application lifecycle

An application is a record in the agent's registry (`/var/lib/cloudops/apps/<slug>.json`) and
in the panel's database, plus the resources below. Nothing is shared between two applications.

| Resource | Name | Owner |
|---|---|---|
| Linux user and group | `co-<slug>` (no shell, no password) | CloudOps |
| Directory | `/srv/cloudops/apps/<slug>/` (`co-<slug>` 0750): `releases/`, `current ->`, `shared/{.env,storage}`, `logs/`, `tmp/`, `.ssh/` | CloudOps |
| Deploy key | `.ssh/id_ed25519` (0600, the application's own); GitHub host keys pinned in `.ssh/known_hosts` | CloudOps |
| PHP-FPM pool | `/etc/cloudops/php/8.3/pool.d/<slug>.conf`, socket `/run/cloudops/php/8.3/<slug>.sock` | CloudOps |
| Nginx site | `/etc/cloudops/nginx/sites/<slug>.conf` | CloudOps |
| Database and user | `co_<slug>` (dashes become underscores) | CloudOps |
| Queue workers | `cloudops-<slug>-worker@N.service` | CloudOps |
| Scheduler | `/etc/cron.d/cloudops-<slug>` | CloudOps |
| Logs | `apps/<slug>/logs/` (written by the application), `/var/log/cloudops/{nginx,php}/<slug>-*.log` (written by root processes) | CloudOps |
| Deployment records, backups | `/var/lib/cloudops/deployments/<slug>/`, `/var/lib/cloudops/backups/<slug>/` | CloudOps |

The database name deviates from `cloudops_<slug>`: the approved ownership model reserves the
`co_` prefix for application databases and `cloudops_*` for CloudOps' own accounts
(`cloudops_admin`, `cloudops_panel`); `cloudops_admin` is granted on `co\_%` only.

## 4. Hosting workflow: `example.com` with a Laravel application

**In the panel: Applications → New application.**

| Field | Example | Validation (panel, then agent again) |
|---|---|---|
| Name | Shop | 80 characters, display only |
| Slug | `shop` | `^[a-z][a-z0-9-]{1,24}[a-z0-9]$`, not reserved (`agent`, `panel`, `cloudops`) |
| Type | Laravel | `laravel` or `php` |
| PHP | 8.3 | installed versions only |
| Repository | `git@github.com:owner/shop.git` | `https://host/path` or `git@host:path`; no credentials, no `file://`, no `..` |
| Branch | `main` | git ref pattern; never starts with `-` |
| Primary domain | `example.com` | lower-case hostname (punycode for IDN), no wildcard |
| Additional domains | `www.example.com` | same; 10 in all |
| Document root | default (`public/`) | `public` or the repository root |
| Health path | `/up` | `/` followed by safe characters |
| Database | ticked | |
| Webhook migrations | off | |
| Queue workers / scheduler | 1 / on | 0–4; started after the first successful deployment |
| Extra .env lines | `MAIL_HOST=smtp.example.com` | `KEY=VALUE`; `APP_KEY` refused |

**What CloudOps does on Create** (`app.create`, then the panel's follow-ups):

1. Refuses when the server is at `max_applications` (default 20), the slug exists, a `co-shop`
   user exists that CloudOps did not create (never adopted), or **any** configuration on the
   host already serves `example.com` or `www.example.com` (every `server_name` in `/etc/nginx`
   and in CloudOps' sites is read: `nginx.hostnames.read`).
2. Creates `co-shop`, the directory tree, the deploy key and `known_hosts`.
3. Writes `shared/.env` (0600, `co-shop`) with `APP_KEY` generated **once**, `APP_ENV=production`,
   `APP_DEBUG=false`, `APP_URL=http://example.com`.
4. Writes the PHP-FPM pool (`php-fpm --test`, then reload) and the Nginx site (`nginx -t`, then a
   graceful reload); writes the logrotate entry; records the application.
   Any failure undoes every step already done, in reverse order.
5. Panel: records the application and its domains; creates the database (`db.create`: database,
   user, 32-character password written into `.env` only); merges the extra `.env` lines
   (`app.env.read` masked → `app.env.write preserve_masked`).
6. Shows the **deploy key** (public half) to add to the repository as a read-only deploy key,
   and the **DNS record** to create (section 6).

**Then: Deploy now** (Overview or Deployments). The deployment is queued and run by the panel's
worker (section 11). On success the chosen workers and scheduler start. `http://example.com`
answers as soon as DNS points at the server; until then the site is reachable on the server
with the `Host` header (`curl -H 'Host: example.com' http://127.0.0.1/`).

## 5. Domains

- An application has a primary domain (first; `APP_URL` follows it) and up to 9 more.
- **Domains** page: add, remove (not the primary), make primary. Each change is one
  `app.hostnames.set`: new hostnames are checked against every `server_name` on the host; the
  site is re-rendered, tested with `nginx -t` and applied with a graceful reload that returns
  only when no old Nginx worker still accepts connections. On a failed test the previous site
  stays and nothing is reloaded. A removed hostname's certificate is deleted with it.
- `APP_URL` is rewritten when the primary changes, only if it still named the old primary.
- One application can never take another's hostname, CloudForge's, or the panel's.

## 6. DNS

CloudOps configures domains; it does **not** manage DNS. For each domain the Domains page shows
the record to create and checks where the name points now (`dns_get_record`, A records):

| Domain | Type | Name (in zone) | Value |
|---|---|---|---|
| `example.com` | A | `@` (example.com) | server's public IPv4 (`CLOUDOPS_PUBLIC_IP`, here 51.170.131.166) |
| `www.example.com` | A | `www` | same |
| `api.example.com` | A | `api` | same |

Status: **Correct** (points here, or proxied by Cloudflare: Cloudflare's published ranges),
**Pending** (no A record yet), **Incorrect** (points elsewhere). `CLOUDOPS_PUBLIC_IP` is set by
`install-panel.sh --public-ip`; without it the page gives the instructions without the check.

## 7. PHP-FPM

- One pool per application on the CloudOps PHP 8.3 master (`cloudops-php8.3-fpm.service`; the
  distribution's `php8.3-fpm` stays inactive). The master is root; pools run as `co-<slug>`.
- Socket `/run/cloudops/php/8.3/<slug>.sock`, `www-data:www-data 0660` (only Nginx connects).
- `pm = ondemand`, `pm.max_children = 5`, 500 requests per child, 60 s request timeout,
  `memory_limit = 256M`, `clear_env = yes`, `open_basedir` = the application's directory,
  `display_errors = off`, temporary and session files in `apps/<slug>/tmp`.
- The master (all pools together) is capped by systemd: `MemoryMax=6G`, `CPUQuota=180%`,
  `TasksMax=2048`. Slow logs are written by the master to `/var/log/cloudops/php/`.

## 8. Nginx boundary

CloudForge owns `/etc/nginx`. CloudOps owns one file there, the bridge
`/etc/nginx/conf.d/zz-cloudops.conf` (`include /etc/cloudops/nginx/sites/*.conf;`), and its own
sites under `/etc/cloudops/nginx/sites/`. Every change: write atomically → `nginx -t` → on
failure put the previous file back and do not reload → graceful reload (never a restart).

A Laravel site sends only `/index.php` to PHP; a plain PHP site runs existing `.php` files only
(no path info). Dotfiles are denied; `disable_symlinks if_not_owner` stops a release from making
Nginx serve another application's files. Access and error logs go to `/var/log/cloudops/nginx/`.

## 9. MySQL

- MySQL 8.0, loopback only (`bind_address` and `mysqlx_bind_address` = 127.0.0.1).
- CloudOps administers through `cloudops_admin` (`auth_socket`, connectable only by root, rights
  on `co\_%` only). The panel has no database password (`auth_socket` as `cloudops`).
- `db.create`: database `co_<slug>`, user `co_<slug>`@`localhost` with all privileges on that
  database only and no global privilege; a random 32-character password written into
  `shared/.env` (`DB_CONNECTION=mysql`, `DB_HOST=localhost`, `DB_SOCKET`, `DB_PORT=3306`,
  `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). The password is never returned or logged.
- **Reset password** (`db.rotate`): new password, written to `.env`, the live release reloaded.
- **Drop** (`db.delete`): requires the slug typed again.

## 10. Environment (`shared/.env`)

- Owned by `co-<slug>`, 0600; linked into every release. The panel user cannot read it.
- `APP_KEY` is generated once at creation. A deployment never regenerates it; it only adds one
  when the key is missing (an `.env` written by hand), never replacing an existing key.
- The **Environment** page shows the file with every secret-looking value (a key containing KEY,
  SECRET, PASSWORD, PASS, TOKEN, PRIVATE or CREDENTIAL) replaced by `***` (`app.env.read`). Saving
  sends the edited text with `preserve_masked`: each `KEY=***` keeps its current value (a key
  defined twice keeps each value in place). `APP_KEY` cannot be removed from the page.
- Writes are atomic; the live release's configuration cache is rebuilt after a change.

## 11. Deployment

`deploy.run` (from **Deploy now**, a signed GitHub/GitLab push webhook, or the console) under the
application's deployment lock:

| Step | What |
|---|---|
| fetch | `git clone --depth 1 --branch <ref>` as `co-<slug>` with its deploy key (only https and ssh), into `releases/<UTC id>/`; `.git` removed |
| validate | `public/index.php`, `artisan`, `composer.json` must be regular files |
| link_shared | `.env` and `storage/` from `shared/` |
| environment | `.env` kept (APP_KEY only added if missing) |
| composer | `install --no-dev --optimize-autoloader` as the application user |
| npm_ci, npm_build | when `package-lock.json` and a `build` script exist (skippable per deployment) |
| storage_link | `artisan storage:link` |
| migrate | only when asked (`migrate --force`); never reversed automatically |
| optimize | `artisan optimize` |
| permissions | release readable by Nginx (group), never by others |
| pre_switch_health | the health path through the application's own PHP-FPM socket (FastCGI), before anyone sees the release |
| switch | `current` replaced atomically (`rename`) |
| workers | queue workers restarted (each finishes its job first) |
| post_switch_health | the health path through Nginx |
| revert | only when the post-switch check fails (section 12) |
| cleanup | the 5 newest releases kept; 30 deployment records |

A release that fails before the switch never goes live: `current` is unchanged and the failed
release directory is removed (its log is kept). Deployments, with release, commit, start, end,
duration, status, actor (`user:<id>`, `webhook:github`) and the masked log, are on the
**Deployments** page.

## 12. Rollback

- **Automatic**: a release that fails the post-switch check is reverted to the previous release
  (the same directory, not rebuilt), workers restarted; the deployment is `rolled_back` and the
  failed release kept for inspection.
- **Manual** (`deploy.revert`): Overview → *Roll back to <previous>*, or any retained release on
  the Deployments page. Under the deployment lock: the target must be a retained release other than the live one;
  `current` is switched atomically, workers restarted, the health checked.
- **Database migrations are never rolled back.** Schema changes must stay backward compatible
  with the previous release (expand, deploy, contract).

## 13. Workers

`worker.apply` writes the template `cloudops-<slug>-worker@.service` (root 0644) and runs
instances `@1..@N` (N ≤ 4 per application, `max_workers` = 12 on the server):
`artisan queue:work` from `current/` as `co-<slug>`, `Restart=always`, `NoNewPrivileges`,
`ProtectSystem=strict`, `MemoryMax=512M`, `CPUQuota=50%`. A deployment restarts them gracefully
(the running job finishes). Only these units are ever touched, by exact name; an application
user cannot stop another application's workers (hosting suite, isolation checks).

## 14. Scheduler

`scheduler.apply` writes `/etc/cron.d/cloudops-<slug>` (root 0644):
`* * * * * co-<slug> cd …/current && php8.3 artisan schedule:run >> …/logs/scheduler.log`.
It runs as the application user with the application's own `.env`, never as root (H16).

## 15. Logs

**Logs** page, through `logs.read` (fixed sources only, the last lines, secret values of the
`.env` masked): Laravel (`storage/logs`), PHP errors, Nginx access and errors, PHP slow requests,
queue workers (journal of the application's units). Deployment logs are on each deployment.
Root processes (Nginx, the PHP-FPM master) write only under `/var/log/cloudops/`, never into a
directory an application can write; logrotate rotates the application's own logs as the
application user.

## 16. Backups

- `backup.run` (on demand, and every night at 03:30 for every application): `mysqldump` of the
  database and a `tar` of `shared/` (made as the application user), each with its SHA-256 in
  `manifest.json`, in `/var/lib/cloudops/backups/<slug>/<id>/` (root 0700). The 7 newest are kept.
- `backup.restore` (slug typed again): every checksum is verified **before** anything changes;
  the database and `shared/` are replaced, the live release reloaded.
- **Off the server (D-23, done):** the panel copies every backup, encrypted on the server with
  age, to the owner's private Cloudflare R2 bucket. The credentials are managed in the panel
  (encrypted at rest), and the recovery key is the owner's. `backup.list` still reports the agent's
  own destination as `local`: the copies are made by `backup.remote.upload`. See
  [BACKUPS-OFF-SERVER.md](BACKUPS-OFF-SERVER.md).

## 17. Capacity

The server (2 OCPU, 12 GB RAM, 4 GB swap) is sized for `max_applications` = 20 and
`max_workers` = 12 (agent configuration); the agent refuses beyond them. `system.capacity.read`
(dashboard) reports applications, workers, databases, PHP-FPM processes at full load against the
6 GiB cap, memory, swap, disk and load, and warns when memory available < 15 %, swap > 50 %,
disk < 10 GiB or 10 %, applications or workers ≥ 80 % of the limit, or 5 × 64 MiB × applications
exceeds the PHP-FPM cap. Creating an application is not a promise that it fits: watch the warnings.

## 18. Deletion

Settings → Delete (slug typed again). The panel runs the cascade the agent requires: workers to
0, scheduler off, the database (only when ticked: the delete is refused before anything is
stopped otherwise), then `app.delete`: Nginx site (tested, reloaded), PHP-FPM pool, logrotate
entry, root-written logs, certificates, Linux user and group, the directory, deployment records,
the registry record, and the local backups when ticked. H22 checks that nothing is left: user,
group, directory, pool, socket, site, database, database user, worker units, cron, logrotate,
logs, records, backups, certificates, the hostname, and no secret on disk.

## 19. CloudForge integration

CloudOps runs beside CloudForge on the same host and never manages what CloudForge owns:
`/etc/nginx` (except the bridge file), the host firewall (`nft`), port 443, Docker, Jenkins, the
OCI account and CloudForge's credentials. Every integration test fingerprints `/etc/nginx` and
the firewall before and after and fails on any difference; nothing listens on 443. A hostname
served by any non-CloudOps configuration is refused, never taken over.

## 20. HTTPS and certificates

Full description: [CERTIFICATES.md](CERTIFICATES.md). In short: a **managed domain**
(`tls.zone.add`, panel → HTTPS) gets one Cloudflare Origin CA certificate for the domain and
`*.domain`; every application hostname under it is served over HTTPS **as soon as it is assigned**
(creating `shop.example.com` issues nothing new); a deeper hostname (`a.b.example.com`) gets a
certificate of its own automatically; a hostname outside every managed domain stays on HTTP.
Certificates are renewed automatically 30 days before they end by `cloudops-tls-renew.timer`
(daily), switched atomically, kept only when `nginx -t` accepts them. Keys stay on the server
(root 0600); CloudOps uses its own narrow Cloudflare token, never CloudForge's.

Remaining production steps: open 443 through CloudForge (CloudOps never touches the firewall),
SSL/TLS mode Full (strict), then Cloudflare Access for the panel hostname with a bypass for
`/hooks/*` (the webhooks are signed).

## 21. Security model (summary)

- Least privilege: the panel is unprivileged; the agent does a finite set of checked things.
- Isolation per application: Linux user, directory (0750), PHP-FPM pool with `open_basedir`,
  database user, units, cron entry, deploy key, `.env`; verified by H23 and the isolation tests
  (another application cannot read the `.env`, list the directory, stop a worker or open the
  database; its PHP cannot read another application's files or the agent configuration).
- Secrets: generated on the server, stored only where needed (`.env` 0600, panel `.env` 0600),
  masked in logs, audit and the UI; H25 searches the audit log, the journal, deployment logs,
  Nginx/PHP logs, the panel logs and agent answers for the APP_KEY and the database password.
- Panel: password + mandatory TOTP (enrolled on the terminal), CSRF, strict CSP, rate limits.

## 22. Disaster recovery limits

- Backups are on the same server (section 16): losing the server loses them.
- No second server and no restore drill on a fresh server yet.
- The panel database (`cloudops_panel`) and the agent state (`/var/lib/cloudops`) are not yet
  backed up off the server either.
- Rebuilding: `bootstrap-host.sh` → `setup-mysql.sh` → `install-agent.sh` → `install-panel.sh`,
  then recreate applications and restore their backups (possible only if the backups survived).

## 23. Production checklist

| Item | State |
|---|---|
| Domain bought, on Cloudflare, proxied records | done (`abdocloud.com`) |
| CloudOps Cloudflare token; certificates; port 443 via CloudForge | done |
| Cloudflare Access on the panel hostname | done (`panel.abdocloud.com`) |
| Off-server backup destination and key custody (D-23) | done (Cloudflare R2, the owner's recovery key) |
| First real application (Phase 12) | owner choice |
| Owner account (created in the browser, with TOTP) | done |
| `CLOUDOPS_PUBLIC_IP` set | done (51.170.131.166) |
| Capacity limits reviewed for the real workload | review with the first application |

## 24. Tests

| Suite | Where | Result (2026-10-08, agent 0.8.0) |
|---|---|---|
| Go unit tests, Pest, Larastan, Pint, ShellCheck, secret scan | CI | green |
| `integration-m1.sh` (agent security) | server | 40/40 |
| `integration-m2.sh` (provisioning) | server | 60/60 |
| `integration-panel.sh` | server | 13/13 |
| `integration-m3.sh` (deployment, rollback) | server | 72/72 |
| `integration-webhook.sh` | server | 29/29 |
| `integration-auth.sh` (panel sign-in and pages) | server | 49/49 |
| `integration-db.sh` | server | 46/46 |
| `integration-workers.sh` | server | 40/40 |
| `integration-backup.sh` | server | 50/50 |
| `integration-hosting.sh` H1–H25 (`run-integration-hosting.sh`) | server + workstation | 123/123 |
| `acceptance-v1.sh` | server | 24 pass, 2 blocked (domain, HTTPS: owner actions) |
