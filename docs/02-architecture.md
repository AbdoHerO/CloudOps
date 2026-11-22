# 02 — Architecture

This document describes the V1 architecture: one VPS, managed by a CloudOps panel and a local
CloudOps agent, on top of infrastructure that CloudForge provisions and configures, coexisting
with existing applications. Decisions and their status are listed at the end. Anything marked
**Pending audit** is confirmed only after `03-infrastructure-audit.md` has been filled in. The
boundary with CloudForge is defined in `05-cloudforge-integration.md`.

## 1. Overview

```text
  CloudForge (desktop, on demand)      Owner (browser)            Git provider (GitHub/GitLab)
  provisions & configures the server        │ HTTPS, 2FA, restricted     │ signed webhook
             │ SSH                          ▼                            ▼
             │                ┌──────────────────────────────────────────────────────┐
             │                │ CloudOps panel        (unprivileged Linux user)      │
             │                │ web UI · API · job runner · panel database           │
             │                └──────────────────────────┬───────────────────────────┘
             │                                           │ Unix socket, typed operations only
             │                ┌──────────────────────────▼───────────────────────────┐
             │                │ CloudOps agent        (root, systemd service)        │
             │                │ allowlisted operations · validation · audit log      │
             │                └──────────────────────────┬───────────────────────────┘
             │                                           │ only CloudOps-owned resources
             ▼                ┌──────────────────────────▼───────────────────────────┐
  ────────────────────────────▶ VPS                                                  │
                              │ owned by CloudForge: firewall, packages, Nginx       │
                              │   installation, Docker, Jenkins, container apps      │
                              │ owned by CloudOps: PHP-FPM pools, its Nginx sites,   │
                              │   app users and directories, co_* databases,         │
                              │   certificates, workers, cron                        │
                              └──────────────────────────────────────────────────────┘
```

Docker is not part of the CloudOps runtime. Docker and container applications, including their
reverse-proxy routes, stay with CloudForge (decision D-02).

## 2. Components

| Component | Runs as | Responsibility |
|---|---|---|
| **Panel** | Linux user `cloudops` | Web UI, authentication (with 2FA), application and domain records, encrypted secrets, deployment history and logs, webhook endpoint, job queue. Has no root access and cannot touch the system directly. |
| **Agent** | root (systemd unit `cloudops-agent.service`) | Executes a fixed catalogue of operations on behalf of the panel: users, directories, PHP-FPM pools, Nginx sites, certificates, databases, deployments, workers, cron. Validates every parameter, refuses anything outside CloudOps ownership, and writes an audit log. |
| **Host services** | their own users | Nginx, PHP, MySQL/MariaDB, systemd, cron. Installed and upgraded by the infrastructure layer (CloudForge or a documented manual setup, D-19), shared with existing applications. |
| **CloudForge** (external) | owner's Windows machine | Infrastructure layer. Not called by CloudOps at runtime; see `05-cloudforge-integration.md`. |

Stack (decision D-13, accepted 2026-10-08): the panel in Laravel, the agent as a
single static Go binary. A separate binary means the agent does not depend on the PHP runtime it
manages, and it stays small enough to review.

## 3. Security boundary

```text
CloudOps web application          ← reachable only through the restricted entry point
        ↓
unprivileged application          ← user `cloudops`, no sudo, no shell access to the system
        ↓  /run/cloudops/agent.sock (root:cloudops, mode 0660)
strict local privileged agent     ← validates, authorizes, audits
        ↓
allowlisted server operations     ← fixed catalogue, typed parameters, CloudOps-owned resources only
```

Rules:

1. The panel never runs shell commands as root and has no sudo rights.
2. The agent has **no generic command operation**. Each operation is a named function with typed
   parameters (for example `nginx.site.write{app, domains, tls}`), not a string passed to a shell.
3. The agent builds commands as argument arrays, never by concatenating strings for a shell.
4. Commands that come from users (deploy hooks, custom cron jobs) are executed by the agent **as
   the application's Linux user**, inside the application's directory, never as root.
5. The agent re-validates everything it receives, even though the panel validated it already. A
   compromised panel must not be able to escape the operation catalogue.
6. Every operation is written to the agent audit log (`/var/log/cloudops/agent-audit.log`, root
   only): time, panel user, operation, parameters with secrets masked, result and duration.

### Parameter validation (agent side)

| Parameter | Rule |
|---|---|
| Application slug | `^[a-z][a-z0-9-]{1,24}[a-z0-9]$`, unique |
| Domain | Valid hostname (IDN converted to punycode), not already served by any non-CloudOps Nginx config (including CloudForge's `cloudforge-*.conf` sites), attached to at most one application |
| PHP version | Must be one of the versions installed on the host |
| Paths (file manager, shared paths) | Resolved to a real path and required to stay inside the application's directory; symlinks leading outside are refused |
| Git URL | `https://` or SSH form only; no credentials embedded in the URL |
| Cron schedule | Parsed and validated; the command runs as the application user |

### Panel access

- The panel is never exposed without protection. **Chosen (D-26, 2026-10-08): Cloudflare Access**
  in front of the panel domain (Internet → Cloudflare → Cloudflare Access → panel). The panel's own
  authentication and authorization still apply behind it. The panel gets no public hostname before
  Phase 8.
- Panel login always requires 2FA (TOTP). Sessions expire. Login attempts are rate-limited.
- The webhook endpoint is the only public route. It is served on a separate path that bypasses the
  panel's access restriction, accepts `POST` only, verifies the provider signature
  (`X-Hub-Signature-256` for GitHub, `X-Gitlab-Token` for GitLab) with a per-application secret,
  and is rate-limited.
- As built (Phase 7): the panel is served by Nginx on **`127.0.0.1:8090` only**
  (`/etc/cloudops/nginx/sites/_panel.conf`, written by `scripts/install-panel.sh`), by its own
  PHP-FPM master `cloudops-panel-fpm.service` whose pool runs as `cloudops`. Deployments run in
  `cloudops-panel-worker.service` (`queue:work`, as `cloudops`). The webhook route is
  `POST /hooks/{github|gitlab}/{slug}`, outside the web middleware group (no session, cookie or
  CSRF token). `www-data` is never a member of the `cloudops` group, which opens the agent socket;
  the panel tree is `cloudops:www-data 0710` and only `public/` is readable by `www-data`.

## 4. Agent operation catalogue (V1)

Adding an operation means updating this table in the same change.

| Area | Operations |
|---|---|
| System | `system.info` (read-only facts: OS, PHP versions, services, ports); `system.prerequisites` (read-only check of the host prerequisites contract, `05-cloudforge-integration.md` section 7.3); `manifest.write` (rewrites `/var/lib/cloudops/manifest.json` after every change); `system.capacity.read` (applications, workers, databases, PHP-FPM, memory, swap, disk against the limits, with warnings) |
| Applications | `app.create`, `app.delete` (CloudOps-owned apps only, requires typed confirmation; optionally its local backups), `app.php.set` (version and per-app PHP settings), `app.hostnames.set` (domains, the first primary; conflicts refused), `app.update` (repository, branch, health path; a static website's public folder and single-page fallback; a Next.js website's memory limit), `app.runtime.status` and `app.runtime.restart` (Next.js websites, D-28) |
| Environment | `app.env.read` (secret values masked as `***`); `app.env.write` (writes `shared/.env`, mode 0600; `preserve_masked` keeps every `KEY=***`; for Laravel, then re-runs `php artisan optimize` in `current` and restarts the workers so the new values take effect without a full deployment) |
| Nginx | `nginx.site.write`, `nginx.site.remove`, `nginx.test`, `nginx.reload`, `nginx.include.check`, `nginx.include.restore` (CloudOps' own include file only, owner confirmation), `nginx.hostnames.scan` (read-only list of every `server_name` for conflict detection) |
| PHP-FPM | `fpm.pool.write`, `fpm.pool.remove`, `fpm.reload` (CloudOps FPM masters only) |
| Certificates | `cert.issue`, `cert.renew`, `cert.remove` (CloudOps-issued only) |
| Cloudflare | `cloudflare.zones.list`, `cloudflare.record.inspect` (read-only), `cloudflare.origincert.create` (Origin CA certificate for a CloudOps hostname; never changes zone settings) |
| Databases | `db.create`, `db.user.create`, `db.user.password`, `db.import`, `db.export`, `db.drop` (CloudOps-owned only, typed confirmation) |
| Git | `git.deploykey.create`, `git.access.check` |
| Deployments | `deploy.run`, `deploy.cancel`, `deploy.revert` |
| Workers and cron | `worker.write`, `worker.restart`, `cron.write` |
| Logs | `logs.read` (application, Nginx and PHP-FPM logs of one application) |
| Files (after V1) | `files.list`, `files.read`, `files.write`, `files.move`, `files.delete`, `files.archive`, `files.extract` |

Long operations (`app.create`, `deploy.run`, `db.import`, `cert.issue`) run as jobs. The agent
streams their output to the panel, with secrets masked.

The transport is a Unix socket in V1. The operation catalogue does not depend on the transport, so
the same operations can later be offered over mutually-authenticated TLS for multiple VPSs.

## 5. Ownership and coexistence

CloudOps recognizes its own resources by prefix and path. The agent refuses to modify or delete
anything that does not match.

| Resource | CloudOps-owned name / location |
|---|---|
| Base directory | `/srv/cloudops/` (**Pending audit**: confirm the path is unused) |
| Application directory | `/srv/cloudops/apps/<slug>/` |
| Linux user and group | `co-<slug>` |
| Nginx sites | `/etc/cloudops/nginx/sites/<slug>.conf`, **outside `/etc/nginx`** (D-17), loaded by one entry file `/etc/nginx/conf.d/zz-cloudops.conf` |
| PHP-FPM | Separate CloudOps master per PHP version: `cloudops-php<ver>-fpm.service`, config under `/etc/cloudops/php/<ver>/`, sockets `/run/cloudops/php/<ver>/<slug>.sock` |
| Databases and DB users | `co_<slug>` (hyphens become underscores) |
| systemd units | `cloudops-*.service`, `cloudops-*.timer` |
| Cron | `/etc/cron.d/cloudops-<slug>` |
| Certificates and ACME state | `/etc/cloudops/certs/<hostname>/`, `/etc/cloudops/acme/` |
| Agent config and secrets | `/etc/cloudops/agent.json` (root, 0600; the agent refuses a group- or world-readable file). JSON rather than the YAML first specified: strict decoding with no extra parser (2026-10-08) |
| Manifest | `/var/lib/cloudops/manifest.json` (0644, no secrets) |
| Agent service | `/usr/local/sbin/cloudops-agent`, `/etc/systemd/system/cloudops-agent.service`, `/etc/tmpfiles.d/cloudops.conf` (installed by `scripts/install-agent.sh`, not by the agent) |
| Agent socket | `/run/cloudops/agent.sock` (root:cloudops, 0660) |
| Logs | `/var/log/cloudops/` and `/srv/cloudops/apps/<slug>/logs/` |
| Cloudflare DNS records (after V1) | Records whose comment is `Managed by CloudOps` |

Resources owned by CloudForge (`cloudforge-*` Nginx sites, `/opt/cloudforge`,
`/var/lib/cloudforge`, `io.cloudforge.*`/`com.cloudforge.*` Docker resources, Jenkins, firewall
rules, Cloudflare zone settings, `Managed by CloudForge` DNS records) are on the agent's deny
list: it can read them for conflict detection and never write them. The full table is in
`05-cloudforge-integration.md` section 6.

Coexistence rules:

- CloudOps adds new files. It never edits, renames or deletes files it did not create. The one
  exception is installing `zz-cloudops.conf` into `/etc/nginx/conf.d/`, which happens once, during
  installation, with the owner's approval.
- CloudOps site files live outside `/etc/nginx`, because CloudForge's Nginx rollback and backup
  restore replace the whole `/etc/nginx` tree. Every agent operation and every health check
  verifies that `zz-cloudops.conf` is still present and still included.
- Site files are written atomically (temporary file, then rename) and validated before they are
  left in place.
- Before every Nginx reload the agent runs `nginx -t`. If the test fails, the agent restores the
  previous version of the CloudOps file and does not reload.
- Nginx reloads are graceful. CloudOps never stops or restarts services it does not own.
- CloudOps' PHP-FPM masters are separate from the existing PHP-FPM services, so adding or
  reloading a CloudOps pool never interrupts an existing application (decision D-05).
- A domain already served by existing (non-CloudOps) configuration cannot be attached to a
  CloudOps application until the owner removes it from the old configuration. CloudOps never
  generates a second, competing server block.
- CloudOps never touches existing databases, certificates, cron entries, containers, firewall
  rules or packages.
- Importing an existing application is always an explicit owner action (later phase), never an
  automatic migration.

## 6. Application runtime model

### Directory layout

```text
/srv/cloudops/apps/<slug>/            owner co-<slug>:co-<slug>, mode 0750
├── releases/
│   ├── 20261007110000/               one directory per deployment (self-contained)
│   └── 20261007120000/
├── current -> releases/20261007120000   switched atomically
├── shared/
│   ├── .env                          mode 0600
│   └── storage/                      Laravel storage, survives deployments
├── logs/                             Nginx access/error logs, PHP-FPM slow log
├── tmp/                              PHP upload and session directory
├── .cache/                           Composer and npm caches
└── .ssh/                             deploy key (mode 0700, private key 0600)
```

The Nginx user (`www-data`) is added to each application's group so it can read static files. No application user can read
another application's directory.

### Operating system (D-20)

**V1 supports Ubuntu 24.04 LTS only** (owner decision, 2026-10-08). The CloudOps server runs
Ubuntu 24.04 on ARM64 with AppArmor and no SELinux. The agent's prerequisites check reports any
other distribution or release as unsupported.

| | Ubuntu 24.04 (V1) |
|---|---|
| PHP | Ubuntu's own packages, binaries `php8.3` and `/usr/sbin/php-fpm8.3`. V1 ships PHP 8.3 only; further versions later, behind the same version-aware paths. No PPA in V1 |
| Nginx user | `www-data` |
| Firewall (owned by CloudForge) | nftables through `iptables-nft` |
| Mandatory access control | AppArmor, stock profiles; CloudOps adds none in V1 |

Debian and RHEL-family servers (Oracle Linux, Rocky, Alma, with SELinux labelling of CloudOps
paths) come after V1, behind the same interfaces. CloudForge supports those families, but no
CloudOps server runs them.

### PHP-FPM

- One pool per application, running as `co-<slug>`, listening on
  `/run/cloudops/php/<ver>/<slug>.sock` (owned by the Nginx user, mode 0660). The PHP version is
  part of the path (approved 2026-10-08), so two pools of the same application on different
  versions can exist side by side while it switches.
- Pools belong to a CloudOps-owned PHP-FPM master for that PHP version
  (`cloudops-php8.3-fpm.service` and so on). It uses the PHP packages installed on the host but has
  its own configuration, so its reloads never affect existing PHP-FPM services.
  `process_control_timeout` is set so that reloads finish in-flight requests.
- Defaults: `pm = ondemand`, `pm.max_children = 5`, `pm.process_idle_timeout = 10s`,
  `pm.max_requests = 500`. Per-application overrides are allowed.
- Per-application PHP settings (`memory_limit`, `upload_max_filesize`, `post_max_size`,
  `max_execution_time`) are set as `php_admin_value` in the pool. The Nginx `client_max_body_size`
  follows `upload_max_filesize`.
- `open_basedir` is limited to the application directory and its `tmp/`.
- PHP extensions are installed per PHP version for the whole server. They cannot be chosen per
  application.
- Changing an application's PHP version moves its pool to the other CloudOps master: the new pool
  starts on its own socket, the Nginx site is switched to it, then the old pool is removed. Both
  masters are reloaded gracefully. (V1 installs PHP 8.3 only, so this applies from the second
  version on.)

### Nginx site (PHP and Laravel)

- An HTTP server block that redirects to HTTPS when "force HTTPS" is on.
- An HTTPS server block with `root /srv/cloudops/apps/<slug>/current/public` (or the configured
  document root for plain PHP), based on Laravel's recommended configuration:
  `try_files $uri $uri/ /index.php?$query_string`, only `index.php` passed to PHP-FPM, dotfiles
  except `.well-known` denied.
- `fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name`. Using `$realpath_root`
  means each release has distinct file paths, so OPcache never serves code from a previous release
  and deployments do not need a PHP-FPM reload (decision D-09).
- For domains proxied by Cloudflare, a CloudOps-owned snippet restores the visitor IP
  (`set_real_ip_from` with Cloudflare's ranges, `real_ip_header CF-Connecting-IP`).
- Per-application access and error logs in `logs/`.
- Plain PHP applications (`type: php`) may execute any **existing** `.php` file under their
  document root (`try_files $uri =404`, no path info). Only Laravel applications are restricted to
  `index.php`: restricting plain PHP applications to one file would break them (2026-10-08).
- Until its first deployment, a new application's `current` points to a placeholder release
  (`releases/00000000T000000Z`) that answers `/up` and states which PHP and Linux user serve it.

### Container applications (not CloudOps)

Reverse-proxy routes to containers or local ports are created and owned by CloudForge (its Nginx
manager and Jenkins domain automation write `/etc/nginx/conf.d/cloudforge-<domain>.conf`). CloudOps
lists those routes read-only, so the owner sees every hostname on the server in one place, and
refuses to attach any of their hostnames (decision D-02).

## 7. Ports 80/443 (edge ownership) — resolved 2026-10-08: scenario A (D-14)

Only one process can own ports 80 and 443. CloudOps sites talk to PHP-FPM over Unix sockets, so
they need **native Nginx on the host**. That is also CloudForge's default model (Ansible Nginx
profile, Runtime reverse-proxy mode `native-nginx`). Which scenario applies is decided from the
audit (decision D-14):

| Scenario found by the audit | Plan |
|---|---|
| **A.** Host Nginx (installed by CloudForge or by hand) owns 80/443 | CloudOps adds `zz-cloudops.conf`; its sites live in `/etc/cloudops/nginx/sites/`. No cut-over needed. **Expected case.** |
| **B.** An Nginx container (CloudForge "containerised Nginx") or another proxy container owns 80/443 | CloudOps cannot attach to it directly. Options: move to host Nginx through CloudForge (its Ansible Nginx profile), with existing routes recreated as CloudForge sites; or keep the container as the edge and have it forward CloudOps hostnames to host Nginx on a loopback port. Owner decides; CloudForge carries out the change. |
| **C.** Apache, Caddy or another server owns 80/443 | Same choice as B. |
| **D.** Cloudflare Tunnel serves some domains | Those domains bypass 80/443 and stay as they are until the owner moves them. |

Any cut-over is a manual, owner-approved procedure with written steps and a tested way back. The
agent never takes over the ports by itself.

## 8. Domains, SSL and Cloudflare

- An application has one primary domain and optional aliases. Aliases either serve the same site
  or redirect to the primary domain.
- Before issuing a certificate, CloudOps verifies the domain reaches this server: it serves a
  one-time token from the application's site and fetches it through the public domain. This works
  whether or not the domain is proxied by Cloudflare.
- Certificates (decision D-10, revised after reviewing CloudForge):
  - **Proxied hostnames (orange cloud):** Cloudflare Origin CA certificate, the same method
    CloudForge uses. The private key is generated on the server and never leaves it; only the CSR
    is sent to Cloudflare. Validity is up to 15 years, so renewal is rare.
  - **DNS-only hostnames:** Let's Encrypt, HTTP-01 challenge served from the application's own
    CloudOps site. DNS-01 is not needed in V1.
  - Certificates live in `/etc/cloudops/certs/<hostname>/` and ACME state in
    `/etc/cloudops/acme/`, separate from CloudForge's `/opt/cloudforge/certs` and from
    `/etc/letsencrypt`. CloudOps never renews or deletes certificates it did not issue.
  - Renewal runs on the server from a CloudOps systemd timer, so it does not depend on any desktop
    app being open. A failed renewal is shown in the panel well before expiry.
  - A hostname is marked live only once its certificate is installed, because CloudForge sets
    zones to Full (strict), where an origin without a valid certificate returns error 526.
- Cloudflare in V1: CloudOps has **its own** API token, separate from CloudForge's, limited to the
  zones of CloudOps hostnames: Zone Read, DNS Read, SSL and Certificates Edit. It is stored only in
  the agent configuration. It is used to list zones for the domain picker, to inspect a hostname's
  record and proxy state, and to create Origin CA certificates. **CloudOps never changes zone
  settings** (SSL mode, HSTS, cache, rules, purge); those belong to CloudForge. In V1 the owner
  creates DNS records. After V1, CloudOps may manage records for its own hostnames, marked
  `Managed by CloudOps`, never touching records without that marker.

## 9. Databases

- One MySQL 8.0 server on the host, listening on localhost (decision D-11, accepted 2026-10-08). CloudForge does not manage MySQL today, and MySQL inside an application's own Compose
  stack (for example HanoutPlus) is private to that application and never used by CloudOps. The
  server is installed and upgraded by the infrastructure layer (D-19: `scripts/bootstrap-host.sh`);
  CloudOps only uses it.
- The agent connects with a dedicated account, `cloudops_admin`. Its privileges are limited to
  creating users and to databases named `co\_%`, with grant rights only on those databases. It
  cannot read or change any other database. **It is created by CloudOps in Phase 9, never by the
  bootstrap, and authenticates with `auth_socket` mapped to the OS `root` user**: only the root
  agent can use it, and it has no password to store or leak (approved 2026-10-08).
- MySQL `root` stays on Ubuntu's default `auth_socket` and is never used for application
  operations. The `debian-sys-maint` account that the `mysql-server` package creates with a
  password is switched to `auth_socket` in Phase 9 (approved 2026-10-08).
- Each application gets its own database `co_<slug>` and user `co_<slug>`, with privileges on that
  database only, connecting from `localhost`. Passwords are generated by the agent.
- Import and export run with the application's own database user.
- A browser database client (phpMyAdmin or Adminer) is served only behind panel authentication
  (after V1: not part of the approved V1 phases).
- MySQL keeps listening on localhost only. If the audit shows it listening publicly, that is
  reported to the owner. CloudOps does not change it.

## 10. Deployments

### Release model (all application types with code)

- Each deployment builds a complete, self-contained release in `releases/<timestamp>/`, including
  `vendor/` and built frontend assets.
- Persistent data lives in `shared/` and is linked into each release.
- `current` is switched atomically (create a temporary symlink, then rename it over `current`).
- The last 5 releases are kept (configurable). The live release and the one before it are never
  deleted.
- Only one deployment runs per application at a time (per-application lock).
- Every step's output is recorded in the deployment log, with secrets masked.
- All build steps run as the application's Linux user, with the application's PHP version
  (`php8.3 composer …` and so on).

### Laravel: creation-time operations (once, in `app.create`)

1. Validate slug, domains, PHP version and repository URL.
2. Create the Linux user `co-<slug>` and the directory layout with its permissions.
3. Generate the deploy key, show the public key, and check repository access (`git ls-remote` as
   the application user).
4. Create the database and database user, if requested.
5. Create the initial `shared/.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, database
   settings, and an **`APP_KEY` generated once** by the agent (32 random bytes, `base64:` prefix,
   which is what `key:generate` produces).
6. Create `shared/storage/` (`app/public`, `framework/cache`, `framework/sessions`,
   `framework/views`, `logs`).
7. Write the PHP-FPM pool and reload the CloudOps PHP-FPM master for that version.
8. Write the Nginx site, run `nginx -t`, reload.
9. Issue the certificate, switch the site to HTTPS, run `nginx -t`, reload.
10. Prepare the scheduler cron entry and the queue worker units. They are enabled after the first
    successful deployment.
11. Generate the webhook secret.
12. Start the first deployment.

### Laravel: deployment-time operations (every `deploy.run`)

| # | Step | Notes |
|---|---|---|
| 1 | Take the deployment lock | |
| 2 | Fetch the release | Shallow clone of the configured branch into `releases/<id>/` with the deploy key (`protocol.allow=never` except https and ssh, pinned host keys). The commit SHA is recorded, then `.git/` is removed. |
| 3 | Link shared files | `.env` → `shared/.env`; `storage/` → `shared/storage/`. As built: `shared/.env` is created here on the first deployment, with an `APP_KEY` generated once, and kept by every later deployment |
| 4 | `php8.3 /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist` | Per-application `COMPOSER_HOME` |
| 5 | `npm ci` | Only when `package-lock.json` exists |
| 6 | `npm run build` | Only when a `build` script exists and building is enabled for the application |
| 7 | `php artisan storage:link` | Creates `public/storage` inside the release |
| 8 | `php artisan migrate --force` | **Only when migrations are explicitly enabled** for the application (off by default) |
| 9 | Optional deploy hooks | **Not built in V1** (no hook runner exists in the agent). If added: owner-defined commands, run as the application user in the release directory |
| 10 | `php artisan optimize` | Caches config, events, routes and views for this release |
| 10a | Permissions | Builds run under the agent's umask 0077, so the release starts private. `chmod` **as the application user**: the release root becomes 0710 and the document root `u=rwX,g=rX,o=`, so Nginx (in the application group) reads `public/` and nothing else; the configuration cache stays 0600 |
| 11 | Pre-switch health check | Request the health path against the **new** release through the application's PHP-FPM pool (direct FastCGI request with the new release's document root), so it is not yet public. Failure aborts the deployment; `current` is untouched. |
| 12 | Switch `current` | Atomic symlink swap |
| 13 | Restart queue workers | `systemctl restart` of the application's worker units. Workers get `SIGTERM`, finish their current job (requires the `pcntl` extension) and are started again from the new `current`. `TimeoutStopSec` is set above the worker's job timeout. Horizon: `php artisan horizon:terminate`, then systemd restarts it. |
| 14 | Post-switch health check | `GET <health path>` through Nginx on `127.0.0.1` with the application's `Host` header. Expect HTTP 200, with retries. |
| 15 | On failure: automatic revert | Point `current` back to the previous release (or the placeholder release before the first success), restart workers again, mark the deployment `rolled_back`, keep the release for inspection and the log. A release that fails **before** the switch is `failed` and its directory is removed. |
| 16 | First deployment only | Enable the scheduler entry and the worker units |
| 17 | Clean up old releases | Keep the configured number |
| 18 | Release the lock, record the result | Status, duration, commit, who started it |

**Never during deployments:** `php artisan key:generate` (changing `APP_KEY` logs every user out
and makes encrypted data unreadable), `migrate:fresh`, `migrate:reset`, `db:wipe`.

Why this order differs from a simple "health check, then switch" list:

- The health check happens twice. Before the switch, it catches a broken release before any
  visitor sees it. After the switch, it confirms the real path (Nginx, domain, PHP-FPM) works.
- Workers restart after the switch, because they load code from `current`. Restarting them
  earlier would start them on the old release.
- No PHP-FPM reload is needed (see section 6, Nginx site).

### Health checks

- Laravel default path: `/up` (Laravel 11 and later; the route can be renamed in
  `bootstrap/app.php`). For older Laravel applications, the owner sets a path.
- Plain PHP default: `/`, any 2xx or 3xx status counts as healthy.
- Timeout 10 seconds per attempt, 3 attempts. Both values are configurable.

### Rollback strategy

- **Automatic:** a failed post-switch health check returns `current` to the previous release.
- **Manual:** `deploy.revert` points `current` to any retained release (exposed in the UI in
  a later version, after V1). Releases are self-contained, so the switch is instant.
- **Databases are never rolled back.** Migrations run before the switch while the previous release
  is still serving, so they must be backward-compatible with it (add columns and tables first,
  remove old ones in a later deployment). The panel warns about this when migrations are enabled.

### Plain PHP applications

Same release model, without the Laravel steps: fetch, link the configured shared paths (for
example `uploads/` and `.env`), `composer install` when `composer.json` exists, optional npm build,
optional deploy hooks, pre-switch health check, switch, post-switch health check, revert on
failure, clean up. The document root is configurable (`/` or `public/`).

## 11. Workers, scheduler and cron

- **Queue workers** (decision D-08): systemd template units `cloudops-<slug>-worker@<n>.service`,
  running `php<ver> artisan queue:work` (or Horizon) as `co-<slug>` from `current`, with
  `Restart=always`, memory and CPU limits, and logs in the journal. Phase 10 provides one default
  worker per application, then the number of workers and queue names. Horizon comes after V1.
- **Scheduler**: `/etc/cron.d/cloudops-<slug>` runs `php<ver> artisan schedule:run` every minute as
  `co-<slug>` in `current`.
- **Custom cron jobs** (Phase 10): stored in the same file, executed as `co-<slug>` with the
  application directory as the working directory. Never as root.

## 12. Secrets

| Secret | Where it lives | Who can read it |
|---|---|---|
| Application `.env` values | Panel database (encrypted) and `shared/.env` (mode 0600) | Panel, application user |
| Application database passwords | Panel database (encrypted) and `.env` | Panel, application user |
| MySQL admin (`cloudops_admin`) | **None**: `auth_socket`, usable only by the root agent | — |
| Panel database (`cloudops_panel`) | **None**: `auth_socket AS 'cloudops'`, usable only by the panel's OS user (2026-10-08) | — |
| Cloudflare API token | `/etc/cloudops/agent.json` | Agent (root) only |
| Deploy keys (private) | `/srv/cloudops/apps/<slug>/.ssh/` | Application user only. Never leaves the server; the panel only sees the public key. |
| Webhook secrets | Panel database (encrypted) | Panel |
| Panel encryption key | `/etc/cloudops/panel.key` | Panel user only |

Server-level secrets (the Cloudflare token) are never sent to the panel (decision D-12). The MySQL
admin account has no secret at all.
Secrets are masked in the UI by default, and never written to logs, deployment output, audit
entries, error messages or API responses.

## 13. Decisions

| ID | Decision | Status | Rationale |
|---|---|---|---|
| D-01 | PHP and Laravel run natively on Nginx + PHP-FPM. Docker is not required for them. | Accepted | The proven model for this workload (CloudPanel, Laravel Forge). Less memory per site, simpler files, cron, logs and workers. |
| D-02 | ~~V1 includes a Reverse proxy application type.~~ **Revised:** reverse-proxy routes to containers or local ports stay in CloudForge; CloudOps lists them read-only and never claims their hostnames. | Proposed change (was Accepted) | CloudForge already does this (Nginx manager, Jenkins domain automation) and tracks those routes in its Runtime model. Two products writing proxy sites for the same containers would compete. |
| D-03 | Unprivileged panel; root agent with an allowlisted, typed operation catalogue over a Unix socket. | Accepted | A compromised panel must not mean root on the server. |
| D-04 | One Linux user and one PHP-FPM pool per application. | Accepted | One compromised application cannot read or change the others. |
| D-05 | CloudOps runs its own PHP-FPM master per PHP version. | **Accepted 2026-10-08** | Pool changes and reloads never interrupt existing applications on the same PHP version, and CloudOps controls `process_control_timeout` without editing existing PHP-FPM configuration. Costs one extra master process per PHP version. |
| D-06 | Release-based deployments: `releases/`, `shared/`, atomic `current` switch, pre- and post-switch health checks, automatic revert. | Accepted | Zero-downtime deployments and instant rollback. Hard to add later. |
| D-07 | CloudOps recognizes its resources by prefix and path, and never touches anything else. | Accepted | Enforces safe coexistence in code rather than by convention. |
| D-08 | Queue workers run as systemd units, not under Supervisor. | Proposed | systemd is always present, restarts processes, enforces resource limits and keeps logs. Nothing extra to install. |
| D-09 | Deployments do not reload PHP-FPM; Nginx passes `$realpath_root`. | Proposed | Each release has distinct paths, so OPcache cannot serve old code, and no reload can interrupt requests. |
| D-10 | **Revised:** Cloudflare Origin CA for proxied hostnames, Let's Encrypt HTTP-01 for DNS-only hostnames; certificates and ACME state owned by CloudOps; renewal on the server. | **Accepted 2026-10-08** (Origin CA default; native `certbot` for the Let's Encrypt fallback) | Same method CloudForge already uses for proxied hostnames; no DNS write permission needed; renewal does not depend on a desktop app; never touches CloudForge's certificates. |
| D-11 | One MySQL/MariaDB server on the host, installed by the infrastructure layer; CloudOps' admin account is limited to `co\_%` databases. | **Accepted 2026-10-08**: MySQL 8.0 from Ubuntu's repositories; MariaDB not used in V1. `cloudops_admin` is created by CloudOps in Phase 9 with `auth_socket` | Existing databases, including those inside application containers, are out of CloudOps' reach by design. |
| D-12 | Server-level secrets (MySQL admin, Cloudflare token) live only in the agent configuration. | Proposed. Since 2026-10-08 the MySQL admin has no password (`auth_socket`), so the Cloudflare token is the only such secret | The panel never holds credentials that reach beyond one application. |
| D-13 | Panel in Laravel; agent as a Go binary. Panel database to be chosen in Phase 0 (SQLite keeps the panel independent of the MySQL server it manages). | **Accepted 2026-10-08**; panel database: MySQL on the same server, separate database and credentials (D-27) | The owner works in Laravel. A Go agent is one small binary that does not depend on the PHP it manages. |
| D-14 | Which process owns ports 80/443, and the plan if it is not host Nginx (section 7). CloudOps requires native host Nginx. | **Resolved 2026-10-08**: scenario A, native Nginx installed by CloudForge owns port 80 (`CLOUDOPS-V1-ROADMAP.md`, current state) | Depends on what runs on the VPS today. Any change to the edge is done through CloudForge. |
| D-15 | Base directory `/srv/cloudops/`. | Pending audit | Must not collide with existing paths. |
| D-16 | Layering: CloudForge is the infrastructure layer, CloudOps the hosting layer. Each server resource and each hostname has exactly one owner (`05-cloudforge-integration.md` section 6). | **Accepted 2026-10-08** | Avoids two products managing the same resources; builds on CloudForge's existing rule that it never touches what it did not create. |
| D-17 | CloudOps Nginx sites live in `/etc/cloudops/nginx/sites/`, outside `/etc/nginx`, loaded by one include file. | **Accepted 2026-10-08** | CloudForge's Nginx rollback and backup restore replace the whole `/etc/nginx` tree; files outside it cannot be deleted by those restores. |
| D-18 | CloudOps never depends on CloudForge at runtime; integration is through ownership markers, a host prerequisites contract and a read-only manifest on the server. | **Accepted 2026-10-08** | CloudForge has no API and runs only when its desktop app is open; webhooks and renewals must work without it. |
| D-19 | Who installs the hosting stack (PHP versions and extensions, MySQL/MariaDB, Composer, Node/npm, the CloudOps agent): **recommended:** new CloudForge Ansible profiles (a CloudForge change, approved separately); **alternative:** a documented manual setup. The CloudOps agent never installs packages. | **Accepted 2026-10-08, phased hybrid**: V1 uses `scripts/bootstrap-host.sh`, reviewed and run manually by the owner; V1.x may promote it to a CloudForge Ansible profile (F1). The agent never installs packages | Package installation is infrastructure; keeping it in one tool avoids two package managers of record. |
| D-20 | The agent supports Debian/Ubuntu and RHEL-family servers, including SELinux labelling of CloudOps paths. | **Accepted 2026-10-08 as amended: V1 supports Ubuntu 24.04 only**; Debian and RHEL-family after V1 | CloudForge supports both families, and the HanoutPlus server runs Oracle Linux 9 on ARM. |
| D-21 | Separate Cloudflare API token for CloudOps (Zone Read, DNS Read, SSL and Certificates Edit; DNS Edit only after V1). CloudOps never changes zone settings. | **Accepted 2026-10-08** (narrow token, dedicated to CloudOps) | Least privilege, independent revocation, no overlap with CloudForge's zone management. |

| D-28 | Two more website types: **static** (files served by Nginx only, optionally built with `npm ci` + `npm run build`, public folder `.`/`public`/`dist`/`out`/`build`, optional single-page fallback) and **Next.js** (`next start` as the website user on 127.0.0.1, two systemd units per website as blue-green slots, memory/CPU/task limits and a hardened sandbox, Nginx proxying from a CloudOps site file). No Docker; no PHP-FPM pool for either type; the agent keeps its allowlisted operations (`app.runtime.status`, `app.runtime.restart` added) ([NODE-RUNTIME.md](NODE-RUNTIME.md)). | **Accepted 2026-10-09** (the owner asked for both phases, "Do not use Docker", with CloudForge ownership and the restricted agent preserved) | systemd already supervises the queue workers (D-08): it restarts crashed processes, starts them at boot, enforces limits and keeps logs, with nothing new to install. Two slots let a release start and pass its health check before it takes traffic, and keep the previous process for an instant rollback. |

| D-29 | A third Node.js type, **Node.js app** (`node`): the project's own `npm start` under the D-28 supervision, with `PORT` and `HOST=127.0.0.1`; a process listening on anything but the loopback address is refused before it takes traffic (both Node.js types) ([NODE-RUNTIME.md](NODE-RUNTIME.md), section 2b). | **Accepted 2026-10-10** (the owner chose to deploy their Node.js + MySQL application with logins at wiam.abdocloud.com rather than a read-only static copy) | Reuses the D-28 machinery, so a generic Node.js server gets the same restarts, limits, zero-downtime deployments and rollbacks; the loopback check keeps Nginx the only way in even when an app's own code would listen everywhere. |

| D-30 | A **video guide** in the panel (`/guide`, linked at the bottom of the sidebar): a narrated video with subtitles and chapters, served by the panel from `storage/app/guide` (shared storage on a server), **not** from the repository; the content security policy gains `media-src 'self'` and nothing else. | **Accepted 2026-11-16** (the owner asked for a guide video, in French, linked at the bottom of the sidebar of both panels) | A video weighs tens of megabytes: keeping it out of git and out of the release tarball keeps both small, and shared storage keeps it across releases. Serving it from the panel's own origin, to signed-in people only, needs no third-party player or host. |

| D-31 | A **dedicated MCP hostname** (`install-panel.sh --mcp-hostname`): `https://<host>/mcp`, an Nginx site that serves only that path, **not behind Cloudflare Access**, admitting only Cloudflare's addresses and passing PHP a fixed request (`/mcp`, `index.php`). The MCP Bearer token (256-bit, stored hashed, revocable, rate-limited) is then the only authentication of agents; the panel's own site keeps Access and the second factor. | **Accepted 2026-11-22** (the owner: "in the case of the MCP, ignore Cloudflare Access and two-factor authentication; the bearer token must be enough"; chosen over an Access bypass the owner would have to configure in Zero Trust) | Agents cannot sign in to Access, and an Access bypass or service token needs a Zero Trust change CloudOps cannot make. A separate hostname changes nothing for people: the panel stays behind Access, and the new site exposes one endpoint that already authenticates every request. |

A decision changes status only with the owner's approval, recorded here with the date.

The approval of 2026-10-08, decisions D-22 to D-27, and the conflicts between that approval and
this document are recorded in `CLOUDOPS-V1-APPROVED-DECISIONS.md`.
