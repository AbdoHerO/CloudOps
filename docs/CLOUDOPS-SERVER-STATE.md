# CloudOps server — state record

The running record of what has been done to the CloudOps server, phase by phase. Each entry says
what changed, how it was verified, and how to undo it. The state *before* anything was installed
is `CLOUDOPS-SERVER-BASELINE.md`.

| | |
|---|---|
| Server | `always-free-arm` — public 51.170.131.166, private 10.0.1.222, machine-id `806b55f5d924…` |
| OS | Ubuntu 24.04.5 LTS, `aarch64`, kernel 6.17.0-1020-oracle |
| Resources | 2 OCPU, 11 GiB RAM, 193 GB root filesystem (ext4) |
| SSH | Host key pinned (connections use `StrictHostKeyChecking=yes`) |

Status vocabulary: **DESIGNED** · **IMPLEMENTED** · **UNIT TESTED** · **INTEGRATION TESTED** ·
**VERIFIED ON VPS** · **PRODUCTION READY**.

---

## Phase 1 — Host bootstrap · VERIFIED ON VPS (2026-10-08)

### Identity check before any change

Hostname, private address, OS, architecture, memory (11 GiB, no swap), disk (190 GB free), Nginx
(1.24.0, active), listeners (22, 80, 111, loopback 53), firewall (22 and 80 accepted, 443 not),
no CloudOps paths or users, no PHP/MySQL/Node/Composer, apt sources `ubuntu.sources` only — all
as recorded in the baseline, plus `/opt/cloudforge/ansible` left by CloudForge's Nginx install.

### Run

| Step | Result |
|---|---|
| Local SHA-256 of `scripts/bootstrap-host.sh` | `a9c42e4766b65afbf9a316aad46d624ca6f4caae092c60b12fb16cc59d96a62f` (the reviewed hash) |
| Copied to `~/cloudops-bootstrap/` (mode 0700); remote SHA-256 | identical |
| `--dry-run` | 0 FAIL, 0 warn, **"no blocking problem found"**; plan identical to `BOOTSTRAP.md` §2 |
| `--apply` (2026-10-08 00:29 UTC, run detached so an SSH drop could not interrupt apt) | exit 0, 0 FAIL, 0 warn |
| `--verify` (standalone) | exit 0, **30 ok, 0 FAIL, 0 warn** |
| Reports on the server | `/var/log/cloudops-bootstrap/20261008T002913Z/` (root 0700) |

### What was installed

| Component | Version | Notes |
|---|---|---|
| PHP CLI / FPM | 8.3.6 (`8.3.6-0ubuntu0.24.04.11`) | CLI: 21 expected modules loaded; FPM: 19 |
| Distro `php8.3-fpm.service` | **disabled, not running** | CloudOps runs its own masters (D-05) |
| MySQL | 8.0.46 | `127.0.0.1:3306` and `127.0.0.1:33060` only; `root@localhost` on `auth_socket`; no anonymous accounts; no `test` database |
| Node.js / npm | 24.21.0 (NodeSource) / 11.19.0 | Build-time only |
| Composer | 2.10.3 at `/usr/local/bin/composer` | root:root 0755; never executed as root |
| git / OpenSSL / unzip | 2.43.0 / 3.0.13 / present | |
| Swap | `/swapfile` 4 GiB, root:root 0600, in `/etc/fstab`; `vm.swappiness = 10` | |

**26 packages installed, 1 upgraded as a dependency** (`libevent-core-2.1-7t64` → 9ubuntu2.2, a
security update), **none removed**.

MySQL accounts after the bootstrap (names and plugins only): `root@localhost` (auth_socket),
`debian-sys-maint@localhost` (password, created by the package; switched to `auth_socket` in
Phase 9), and the locked system accounts `mysql.infoschema`, `mysql.session`, `mysql.sys`.

### What did not change (checked by the before/after comparison)

| | |
|---|---|
| `/etc/nginx` | **unchanged** (every file and symlink hashed) |
| Host firewall | **unchanged** (stateless ruleset compared) |
| Port 443 | **nothing listening, no rule** |
| New listeners | only `127.0.0.1:3306`, `127.0.0.1:33060` |
| CloudOps paths and users | **none created** |
| Docker, Jenkins, PostgreSQL, Apache, MariaDB | **absent** |
| apt configuration | only the three NodeSource files were added |
| Units newly enabled | `mysql.service`, `phpsessionclean.timer` (both by their packages) |
| System users created | `mysql` (by its package) |

Two services use the upgraded library and were **deliberately not restarted**: `dbus.service` and
`unattended-upgrades.service`. They pick it up on their next restart or the next reboot; nothing
depends on it.

### Undo

Per-step rollback: `BOOTSTRAP.md` §9.

---

## Phase 2 — Host foundation · VERIFIED ON VPS (2026-10-08)

Read-only audit (`scripts/vps-audit.sh`, run over stdin, nothing written) after the bootstrap.
Raw report kept off the repository (it describes the real server).

| Area | State |
|---|---|
| Listeners | `0.0.0.0/[::]:22` sshd · `0.0.0.0/[::]:80` nginx · `0.0.0.0/[::]:111` rpcbind (rejected by the firewall) · loopback 53 (resolved) · `127.0.0.1:3306`, `127.0.0.1:33060` mysqld |
| Firewall (CloudForge-owned) | `iptables-nft`; INPUT: established/related, ICMP, loopback, **22**, **80** (comment `CloudForge managed service`), reject everything else. **No 443.** No UFW, no fail2ban |
| Nginx (CloudForge-owned) | 1.24.0; `nginx.conf` includes `conf.d/*.conf` and `sites-enabled/*`; `conf.d/` empty; `sites-enabled/default` (Ubuntu's default site). No CloudForge-managed site yet |
| CloudForge footprint | `/opt/cloudforge/ansible` (ansible-core 2.21.5); one firewall rule; no `/var/lib/cloudforge`, no Docker, no Jenkins |
| Cron | Present (`/etc/crontab`, `cron.d/{e2scrub_all,php,sysstat}`); no user crontabs |
| Users | `opc`, `ubuntu` (sudo), plus `mysql` (package). No `docker` group |
| Security | AppArmor enabled; `unattended-upgrades` enabled; SSH `PasswordAuthentication no` |
| Audit conclusion | **"No obvious conflicts detected"** |

Repository side of Phase 2 (private GitHub repository, skeleton, CI) was completed earlier:
commit `6fe8eaa`, CI run 37706158971 green.

---

## Phase 4 — Agent (M1) · VERIFIED ON VPS (2026-10-08)

Installed with `scripts/install-agent.sh` (dry run reviewed, then `--apply`, which ends with
`--verify`). Agent binary 0.1.0, linux/arm64, static, SHA-256
`3612c574c87c741d8494ff32f9eed3f4edfc4fc343350e10678533737e079463`.

### What was created

| Resource | Details |
|---|---|
| Group and user `cloudops` | system account, `/usr/sbin/nologin`, home `/srv/cloudops/panel` (not created yet) |
| Directories | `/etc/cloudops{,/nginx,/nginx/sites,/php}` 0755 · `/var/lib/cloudops` 0755 · `/var/log/cloudops` 0750 · `/srv/cloudops` 0755 · `/srv/cloudops/apps` 0711 (all root) |
| `/etc/tmpfiles.d/cloudops.conf` | `/run/cloudops`, `/run/cloudops/php` (0755 root) |
| `/usr/local/sbin/cloudops-agent` | 0755 root |
| `/etc/cloudops/agent.json` | 0600 root, defaults, no secret |
| `/etc/systemd/system/cloudops-agent.service` | enabled, active; hardened (NoNewPrivileges, ProtectHome, PrivateTmp, ProtectKernel*, RestrictSUIDSGID, MemoryMax 2G, CPUQuota 150 %, TasksMax 512) |
| Socket `/run/cloudops/agent.sock` | root:cloudops 0660 — **no TCP listener** |
| `/var/log/cloudops/agent-audit.log` | root 0600 |
| `/var/lib/cloudops/manifest.json` | root 0644, no secret, no application |

Installer's own before/after proof: **`/etc/nginx` unchanged, firewall unchanged, no new network
listener.**

### M1 boundary test — `agent/test/integration-m1.sh`: **42 passed, 0 failed**

| Area | Result |
|---|---|
| Identity | `cloudops` served; root served; `nobody` **cannot connect** (socket mode); uid 64000 *inside* the `cloudops` group **refused by the agent** (peer credentials) |
| Allowlist | `shell.execute`, `exec.run`, `command.run`, `run.command`, `docker.container.stop`, `jenkins.job.build`, `firewall.port.open`, `nginx.conf.write`, `apt.package.install`, `systemd.unit.restart`, `sql.query`, `user.create`, and the planned `app.create`, `deploy.run` → `unknown_operation`; `exec`, `bash`, `sudo` → `bad_request` |
| Validation and limits | unknown parameter, non-JSON, protocol v2, extra envelope field, 300 KiB request, a client that never finishes → refused with the right code |
| Prerequisites | **`ready=true`** — every required check ok on this server |
| Audit | 27 requests → 27 JSON lines (the unauthenticated `nobody` never reached the agent), root 0600, the refused uid and the refused `shell.execute` both recorded |
| Exposure | socket root:cloudops 0660, no network listener, systemd hardening flags set, manifest secret-free |
| Ownership | `/etc/nginx` and the firewall unchanged across the whole test |

### Undo

```bash
sudo systemctl disable --now cloudops-agent.service
sudo rm /etc/systemd/system/cloudops-agent.service /usr/local/sbin/cloudops-agent /etc/tmpfiles.d/cloudops.conf
sudo systemctl daemon-reload
sudo rm -r /etc/cloudops /var/lib/cloudops /var/log/cloudops /run/cloudops /srv/cloudops   # only while no application exists
sudo userdel cloudops    # also removes the group
```

---

## Phase 5 — Panel ↔ agent · VERIFIED ON VPS (2026-10-08)

Installed with `scripts/install-panel.sh --apply` (release tarball SHA-256
`a0f01801b8a8c9054880ffb65340d69257b2c3f081b03c5339ddc3b8ffd98527`, Laravel 13.35.0).

| Resource | Details |
|---|---|
| MySQL database `cloudops_panel` | utf8mb4 |
| MySQL user `cloudops_panel@localhost` | **`auth_socket AS 'cloudops'`** — only the OS user `cloudops` can log in; no password exists. Privileges on `cloudops_panel.*` only |
| `/srv/cloudops/panel/` | 0750 cloudops: `releases/20261008T012038Z/`, `current` → it, `shared/.env` (0600, `DB_PASSWORD` empty, `APP_KEY` generated once), `shared/storage/`, `.cache/composer/` |
| Migrations | Laravel defaults + CloudOps tables; one `servers` row |

The first install attempt stopped part-way (the installer generated `APP_KEY` before
`composer install`); it was fixed and re-run. The partial release directory
`releases/20261008T012019Z/` remains and is pruned by later releases (3 are kept).

No web server site, no PHP-FPM pool, no network listener: the panel is reachable only by running
artisan as `cloudops`.

### Panel ↔ agent test — `agent/test/integration-panel.sh`: **12 passed, 0 failed**

`cloudops:agent:check` exits 0 as `cloudops` and reports the host ready; the panel audit records
`cli:cloudops system.prerequisites.read ok`; the panel's `AgentClient` is served as `cloudops`,
refused (`unauthorized`) as uid 64000 inside the `cloudops` group; `nobody` can neither read the
panel code nor connect to the socket; the agent's audit log holds both the panel-role success and
the refusal; no database password; `.env` 0600; no PHP network listener.

### Undo

```bash
sudo rm -r /srv/cloudops/panel
sudo mysql -e "DROP DATABASE cloudops_panel; DROP USER 'cloudops_panel'@'localhost';"
```

---

## Phase 6 — Application provisioning (M2) · VERIFIED ON VPS (2026-10-08)

Agent 0.2.0 (SHA-256 `23d9283c2395cc62a0c6482b351275041076fd003ddb3d4a55c016a5a1da80f4`) installed
with `install-agent.sh --apply`; panel release `20261008T013419Z` with `install-panel.sh --apply`.
New operations: `app.create`, `app.delete`, `app.list`, `app.read`, `nginx.hostnames.read`.

### Server changes made by Phase 6 itself

| Resource | State after the tests |
|---|---|
| `/etc/nginx/conf.d/zz-cloudops.conf` | **Installed** (the only CloudOps file in `/etc/nginx`): `include /etc/cloudops/nginx/sites/*.conf;` |
| `/etc/systemd/system/cloudops-php8.3-fpm.service`, `/etc/cloudops/php/8.3/php-fpm.conf` | Installed; the master is **stopped and disabled** while no pool exists |
| `/run/lock/nginx-config.lock` | Created (the shared F3 lock; empty) |
| Applications | **None**: the test applications `m2-test`, `m2-other` were created and deleted |

### M2 test — `agent/test/integration-m2.sh`: **60 passed, 0 failed**

| Area | Result |
|---|---|
| Through the panel | `cloudops:app:create` → agent `app.create`; deploy key shown; panel row recorded |
| Isolation | `co-m2-test` system user, `/usr/sbin/nologin`; app dir 0750, `tmp/` and `.ssh/` 0700, private key 0600; `www-data` in the app group only; `co-m2-test` cannot enter `m2-other`, cannot read its key; the panel user cannot read application files |
| PHP-FPM | pool socket `/run/cloudops/php/8.3/m2-test.sock` (www-data 0660); CloudOps master active; distro `php8.3-fpm` still inactive |
| Nginx | site in `/etc/cloudops/nginx/sites/`; bridge include; `nginx -t` ok |
| HTTP | placeholder served **by the application's own pool, "(fpm-fcgi) running as co-m2-test"**; `/up` 200; other `.php` 404; `/.env` 403; unknown hosts not served by CloudOps |
| Refusals | same hostname / same slug → `conflict`; a pre-existing `co-*` user → `denied_resource` (never adopted); PHP 7.4 → `invalid_params`; wrong confirmation → `invalid_params`; deleting `ubuntu` → `not_found` (and `ubuntu` untouched) |
| Invalid Nginx config | a broken file in the sites directory makes `app.create` fail with **no reload** (same Nginx worker PIDs) and a **complete rollback** (no user, directory, pool or site left) |
| Reload safety | 400 requests during a PHP-FPM reload (second app created): **400 × 200** |
| Delete | nothing left: user, group, directory, pool, socket, site, registry record, `www-data` membership, panel row; the master stops with its last pool |
| Ownership | `/etc/nginx` unchanged apart from the bridge include; firewall unchanged |

M1 (now 59 checks, including every still-planned operation, read from the catalogue) and the
panel test (12) were re-run with agent 0.2.0: all pass.

---

## Phase 7 — Laravel deployment and rollback (M3) · VERIFIED ON VPS (2026-10-08)

Agent 0.3.0 (SHA-256 `35872135a0470f5c0c98e7be8455388e1ec55bcfb668b5ff74401067259a2a15`) with
`install-agent.sh --apply`; panel release `20261008T022300Z` with `install-panel.sh --apply`
(tarball `git archive HEAD:panel` without `tests/`). New operations: `deploy.run`,
`deploy.revert`, `deploy.list`, `deploy.read`, `app.env.write`, `app.deploykey.read`,
`app.git.check`.

### Server changes

| Resource | State |
|---|---|
| Application **`test-laravel`** | Created with `cloudops:app:create test-laravel test-laravel.cloudops.internal --repo=git@github.com:AbdoHerO/CloudOps.git --branch=fixture/test-laravel`. Linux user `co-test-laravel`, `/srv/cloudops/apps/test-laravel/`, pool, HTTP site on port 80 for `test-laravel.cloudops.internal` (no DNS; reachable only with that `Host` header). **Kept** as the throwaway application for Phases 9–11 and the V1 acceptance test |
| GitHub deploy key | `cloudops test-laravel @ always-free-arm (M3 test, temporary)`, id 165738011, **read-only**, on `AbdoHerO/CloudOps` (the fixture branches). To be removed with `test-laravel` |
| `cloudops-php8.3-fpm.service` | Active (it hosts the `test-laravel` pool) |
| `/srv/cloudops/panel` | Now `cloudops:www-data 0710`; releases `0710`; only `public/` readable by `www-data` |
| `/etc/cloudops/panel/php-fpm.conf`, `cloudops-panel-fpm.service` | The panel's own PHP-FPM master; pool `cloudops-panel` as `cloudops`, socket `/run/cloudops/panel/php-fpm.sock` (`www-data` 0660), `open_basedir` = the panel tree, the agent socket, the MySQL socket |
| `cloudops-panel-worker.service` | `queue:work database --queue=deployments,default --tries=1 --timeout=1900`, as `cloudops`, `TimeoutStopSec=1950` |
| `/etc/cloudops/nginx/sites/_panel.conf` | `listen 127.0.0.1:8090` — **loopback only**; new listener `127.0.0.1:8090` (Nginx). Nothing on the public or private address |
| Panel database | Migration `2026_10_08_000200` (deployment queue, encrypted webhook secret, `webhook_deliveries`) |
| Panel `shared/.env` | `APP_URL=http://127.0.0.1:8090` (was the default `http://localhost:8000`) |
| `/etc/nginx` | Unchanged apart from the existing bridge include; firewall unchanged; 443 still closed |

### M3 test — `agent/test/integration-m3.sh`: **72 passed, 0 failed**

| Area | Result |
|---|---|
| First deployment (`fixture/test-laravel`) | every step `ok` (fetch, validate, link_shared, environment, composer, npm_ci, npm_build, storage_link, optimize, permissions, pre_switch_health, switch, post_switch_health, cleanup); migrations skipped (opt-in); page "fixture v1" served through Nginx; `/up` 200; Vite manifest built; no `node_modules`, no `.git`; `vendor/` owned by `co-test-laravel`; `shared/.env` 0600 with an `APP_KEY` |
| Permissions | `public/` 0750 (group readable, never others); release root 0710; `bootstrap/cache/config.php` 0600 |
| Second deployment (`-v2`) | live; **`APP_KEY` unchanged** |
| Broken before the switch (`-broken`) | `failed` at `pre_switch_health`; `current` unchanged; visitors keep v2; the release directory removed, its log kept |
| Broken after the switch (`-broken-live`) | `rolled_back`: post-switch check failed, `revert` ran, `current` back on v2, **same directory inode and untouched `vendor/` (not rebuilt)**, `/up` 200 again, the bad release kept for inspection |
| Manual revert | to v1 and back to v2; reverting to the live release is `conflict` |
| Lock | a concurrent deployment is `busy`; the first completes |
| Records | `deploy.list` (live release, statuses successful / failed / rolled_back), `deploy.read` (record and log); the `APP_KEY` value is in no deployment log and not in the agent audit log |
| `app.env.write` | 0600 file, configuration cache refreshed, a canary secret **masked** in the audit log, the application still serves |
| Symlinks | a symlink from `test-laravel` to another application's file is **not served** (`disable_symlinks if_not_owner`); the application's own `storage` link is served |
| Ownership | `/etc/nginx` and the firewall unchanged |

The very first manual deployment, before the permissions step existed, failed its post-switch
check (404: `public/` was 0700 under the agent's umask) and was **rolled back automatically** to
the placeholder: the pre-switch check (straight to PHP-FPM) cannot see Nginx permissions, the
post-switch check (through Nginx) did. The permissions step was then added.

### Webhooks and queued deployments — `agent/test/integration-webhook.sh`: **29 passed, 0 failed**

Through `http://127.0.0.1:8090/hooks/github/test-laravel`, signed with `openssl` as GitHub does:
the panel answers only on 127.0.0.1 (nothing on 10.0.1.222:8090); no signature, a wrong
signature, the signature of another body, an unknown application and a wrong GitLab token are
all 403 and queue nothing; GET is 405; ping 200; a push to another branch is ignored (202); a
signed push to the branch queues a deployment that **the worker runs through the agent**
(`trigger: webhook`), and the pushed branch goes live; the same delivery again is ignored (200)
and queues nothing; `cloudops:deploy --queue` deploys v2 again; the secret is stored encrypted, is
in no log, and payloads are not stored; beyond 30 deliveries a minute: 429.

### Regression

M1 52/52, M2 60/60 (three consecutive runs), panel ↔ agent 13/13 on the final 0.3.0 binary.
Fixed on the way: `app.create` could return before Nginx applied the reload, so a request in that
instant reached an old worker (M2 saw the default site once); `Reload` now waits for a new worker.

### Undo

```bash
sudo -u cloudops sh -c 'cd /srv/cloudops/panel/current && php8.3 artisan cloudops:app:delete test-laravel --confirm=test-laravel'
gh repo deploy-key delete 165738011 --repo AbdoHerO/CloudOps
sudo systemctl disable --now cloudops-panel-worker.service cloudops-panel-fpm.service
sudo rm -f /etc/systemd/system/cloudops-panel-worker.service /etc/systemd/system/cloudops-panel-fpm.service /etc/cloudops/nginx/sites/_panel.conf
sudo rm -rf /etc/cloudops/panel && sudo systemctl daemon-reload && sudo nginx -t && sudo systemctl reload nginx
# agent: reinstall 0.2.0 with install-agent.sh --apply --binary <0.2.0> --sha256 23d9283c…
```

---

## Phase 8 — Domains, SSL, port 443 · PARTIAL: panel sign-in VERIFIED ON VPS (2026-10-08); HTTPS BLOCKED

Panel release `20261008T024810Z` (`install-panel.sh --apply`), migration `2026_10_08_000300`
(two-factor columns). No change to Nginx, the firewall or port 443.

### Panel sign-in and UI — `agent/test/integration-auth.sh`: **31 passed, 0 failed**

Through `http://127.0.0.1:8090` with a cookie jar, as a browser: guests are sent to `/login`;
strict CSP (`default-src 'none'`, no script); session cookie `HttpOnly`, `SameSite=Strict`; a
POST without the CSRF token is 419; a wrong password and an unknown account get the same message;
the two-factor page needs the password step; a wrong code is refused; the current TOTP code signs
in; the pre-sign-in session is not signed in (no fixation); the dashboard shows the live agent;
the applications page and the `test-laravel` page (deploy key, retained releases, webhook
endpoints, no secret); **Deploy now from the UI** ran through the worker and the agent and
succeeded, its page shows the steps and the masked log; deleting with a wrong name is refused and
deletes nothing; sign-out ends the session; the same TOTP code cannot be used twice; sign-ins and
failures are audited; the TOTP secret is stored encrypted; the password and the secret are in no
log. The temporary account the test creates is removed by the test (0 accounts afterwards).

The owner account itself is **not created**: `cloudops:owner:create` asks for the owner's own
password and enrols the owner's authenticator on the terminal (owner action, below).

### Blocked — owner actions needed

| # | Action | Unblocks |
|---|---|---|
| 1 | Create the owner account on the server: `sudo -u cloudops sh -c 'cd /srv/cloudops/panel/current && php8.3 artisan cloudops:owner:create YOUR-EMAIL'` (choose the password; scan the otpauth URI; keep the recovery codes offline) | Signing in to the panel (today through `ssh -L 8090:127.0.0.1:8090 ubuntu@51.170.131.166`) |
| 2 | Choose the hostnames: the panel's (e.g. `panel.<zone>`) and the first application's; say whether each is proxied (orange cloud, Origin CA) or DNS-only (Let's Encrypt) | Phase 8 |
| 3 | Create the DNS records in Cloudflare for those hostnames (A → 51.170.131.166) | Phase 8 |
| 4 | Create a **dedicated CloudOps API token** limited to the zone(s): *Zone → SSL and Certificates → Edit* (Origin CA), nothing else; put it on the server as root in `/etc/cloudops/cloudflare-token` (0600). Never CloudForge's credentials | `cert.issue` (Origin CA) |
| 5 | In the CloudForge desktop app: **open port 443** ("Open required ports" / Firewall) for this server, and the provider security list if it is separate | HTTPS from the Internet |
| 6 | In Cloudflare Zero Trust: an **Access application** for the panel hostname (owner's identity only), with a **bypass policy for `/hooks/*`** (GitHub/GitLab cannot pass Access); give CloudOps the team domain and the application AUD tag | Public panel behind Access |
| 7 | For DNS-only hostnames only: approve adding `certbot` (Ubuntu package) to `bootstrap-host.sh` | Let's Encrypt fallback |

---

## Phase 9 — Database management · VERIFIED ON VPS (2026-10-08)

Agent 0.4.0 (SHA-256 `8377713111fa9361b4cccbdddeed1b5370a8cb37e96ba535c0c65cd089dd9abb`); panel
release `20261008T031219Z`. New operations `db.create`, `db.rotate`, `db.status`, `db.delete`.

### MySQL accounts — `scripts/setup-mysql.sh --dry-run`, then `--apply` (15/15 verified)

| Account | Change |
|---|---|
| `cloudops_admin@localhost` | **Created**, `IDENTIFIED WITH auth_socket AS 'root'` (no password: only the root OS user, i.e. the agent, can log in). `ALL` on `` `co\_%`.* `` with grant option, `CREATE USER`, `SELECT (User, Host)` on `mysql.user`. No `SYSTEM_USER`, no `SUPER` |
| `debian-sys-maint@localhost` | Switched from `caching_sha2_password` to **`auth_socket AS 'root'`**; Ubuntu's `debian.cnf` login still works (as root). `/etc/mysql` not edited |
| `cloudops_panel@localhost` | `SYSTEM_USER` granted (and nothing else), so `cloudops_admin` cannot change it |

Verified: `cloudops_admin` cannot read `cloudops_panel`, cannot read `mysql.user` beyond `User`
and `Host`, cannot change `root`, `cloudops_panel` or `debian-sys-maint` (probed with a harmless
`COMMENT`); another OS user cannot log in as it; **apart from application users (`co_*`), no
unlocked MySQL account can log in with a password**.

### Database test — `agent/test/integration-db.sh`: **46 passed, 0 failed**

`db.create test-laravel` → `co_test_laravel` (utf8mb4) and user `co_test_laravel@localhost`
(`caching_sha2_password`), privileges on `` `co\_test\_laravel`.* `` only (GRANT wildcards
escaped); a 32-character password written to `shared/.env` (still 0600, `APP_KEY` kept), never in
the response or the audit log; a second `db.create` is `conflict`. A deployment of
`fixture/test-laravel-db` with migrations; the page `/cloudops-db`, served by the application's
PHP-FPM pool under `open_basedir`, reports `mysql` / `co_test_laravel`; the password is masked in
the deployment log. Isolation: a `co_m9_other` user created outside CloudOps is **never adopted**
(`denied_resource`) and left untouched; the application's user sees only its own database,
cannot read another application's database or the panel's, cannot create users; `app.delete` is
refused while the application has a database. `db.rotate`: a new password, the old one rejected
(1045), the application still connected (configuration cache refreshed). `db.delete`: wrong
confirmation refused; database and user gone; `DB_PASSWORD` emptied; again → `not_found`.
`deploy.read` through a log swapped for a symlink to `/etc/shadow` returns an empty log.
`/etc/mysql` and `/etc/nginx` unchanged; MySQL still on 127.0.0.1 only.

`test-laravel` **keeps** `co_test_laravel` (Phases 10–11). The throwaway `m9-other` was created
and deleted. Regression on agent 0.4.0: M1 49/49, M2 60/60, panel 13/13, M3 72/72, webhooks 29/29,
sign-in 31/31.

### Found and fixed: root reads through application symlinks

Applications own their directories, so they can swap a file for a symlink or a FIFO. The agent
read `shared/.env`, deployment logs, `package.json` and the deploy key as root with a plain open.
Only `deploy.read` could actually leak (the deploy key goes through `ssh-keygen` as the
application user and a result schema; the others never leave the agent), but all four now use
`fsx.ReadNoFollow`: `openat(O_NOFOLLOW)` on every path component, `O_NONBLOCK`, regular files only.

### Roadmap items folded

Database **export and import** are not separate operations: they are `backup.run` /
`backup.restore` (Phase 11), whose restore drill is the "export restored into a scratch database"
check.

### Undo

```bash
sudo -u cloudops sh -c 'cd /srv/cloudops/panel/current && php8.3 artisan cloudops:db test-laravel delete --confirm=test-laravel'
sudo mysql -e "DROP USER 'cloudops_admin'@'localhost'; REVOKE SYSTEM_USER ON *.* FROM 'cloudops_panel'@'localhost';"
# debian-sys-maint back to its password (value from /etc/mysql/debian.cnf):
# sudo mysql -e "ALTER USER 'debian-sys-maint'@'localhost' IDENTIFIED WITH caching_sha2_password BY '<password>'"
```

---

## Phase 10 — Workers and cron · VERIFIED ON VPS (2026-10-08)

Agent 0.5.0 (SHA-256 `71c9a6aa961b633b54df01bae9852bbddb3f2bb897040a4b2a73cb840a12bfc5`); panel
release `20261008T032654Z`. New operations `worker.apply`, `worker.restart`, `worker.status`,
`scheduler.apply`.

### What the operations create (only while enabled)

| Resource | Details |
|---|---|
| `/etc/systemd/system/cloudops-<slug>-worker@.service` | root 0644; instances `@1..@4`: `php8.3 artisan queue:work` as `co-<slug>` from `current`, `NoNewPrivileges`, `ProtectSystem=strict` with only `/srv/cloudops/apps/<slug>` writable, `ProtectHome`, `PrivateTmp`, `MemoryMax=512M`, `CPUQuota=50%`, `TasksMax=64`, `Restart=always`, `KillSignal=SIGTERM`, `TimeoutStopSec=330` (job timeout 300 s) |
| `/etc/cron.d/cloudops-<slug>` | root 0644: `schedule:run` every minute as `co-<slug>` in `current`, output to `logs/scheduler.log` |

### Workers test — `agent/test/integration-workers.sh`: **40 passed, 0 failed**

`QUEUE_CONNECTION=database` through `app.env.write`; `fixture/test-laravel-db` deployed. Two
workers: both active, both processes owned by `co-test-laravel`, `NoNewPrivs: 1`,
`ProtectSystem=strict`, 512 MiB limit. A job dispatched by the application is processed within
30 s, by `co-test-laravel`, from the live release. **A 25-second job in progress during a
deployment is finished, not dropped, on the release it started on; the next job runs on the new
release**; both workers active again. `kill -9` of a worker: systemd starts a new process and jobs
are still processed. `worker.restart` restarts both. Scheduler on: the cron entry is root 0644 and
**cron ran `schedule:run` as `co-test-laravel` within 2.5 minutes** (rows in `fixture_ticks`).
`app.delete` is refused while workers or the scheduler exist. Off again: no cron entry, no worker
process, no template unit, no enablement symlink.

Regression on agent 0.5.0: M1 45/45, M2 60/60, panel 13/13, M3 72/72, webhooks 29/29, sign-in
31/31, databases 46/46.

`test-laravel` is left with **no worker and no scheduler** (as before the test), its database and
`QUEUE_CONNECTION=database`.

### Not built

Custom cron lines per application (roadmap Phase 10): a Laravel application schedules its own
commands in `routes/console.php`, which the scheduler entry runs; nothing else runs from cron.

### Undo

```bash
sudo -u cloudops sh -c 'cd /srv/cloudops/panel/current && php8.3 artisan cloudops:workers test-laravel --count=0 --scheduler=off'
```

---

## Phase 11 — Logs, monitoring, backups, restore · PARTIAL: everything local VERIFIED ON VPS (2026-10-08); OFF-SERVER BLOCKED (D-23)

Agent 0.6.0 (SHA-256 `8b8b0ca3cb2f2c205db96cfa68ac8b275842232798aff5a6d670483d701ad755`); panel
release `20261008T035717Z`. New operations `logs.read`, `backup.run`, `backup.list`,
`backup.restore`.

### Security fix: root no longer opens logs inside application directories

Nginx's and PHP-FPM's masters (root) opened `access_log`, `error_log` and `slowlog` in
`/srv/cloudops/apps/<slug>/logs/`, which the application owns: by swapping a log for a symlink, an
application could have made root append request data (headers it controls) to any file, for
example under `/etc/cron.d`. From 0.6.0 these logs are in root-owned
`/var/log/cloudops/nginx/<slug>-{access,error}.log` and `/var/log/cloudops/php/<slug>-slow.log`; at
start the agent re-rendered `test-laravel`'s site and pool (through `nginx -t` and `php-fpm --test`)
and removed the old root-owned files. Tested: a symlink planted at the old path is no longer
written by root after a reload.

### Server changes

| Resource | State |
|---|---|
| `/var/log/cloudops/nginx`, `/var/log/cloudops/php` | root 0750 (install-agent.sh and the agent) |
| `/etc/logrotate.d/cloudops` | root-written CloudOps logs, daily, 14 kept, 50 MiB cap, `copytruncate` (CloudForge's Nginx is never signalled) |
| `/etc/logrotate.d/cloudops-test-laravel` | the application's own logs (`php-error.log`, `scheduler.log`, `storage/logs/*.log`), weekly, rotated **as the application user** (`su`) |
| `/var/lib/cloudops/backups/` | root 0700; `test-laravel` keeps its 7 newest backups (LOCAL) |
| `cloudops-panel-scheduler.timer` | every minute, `schedule:run` as `cloudops`: health checks every five minutes, `cloudops:backup --all` at 03:30 |
| Panel database | migration `2026_10_08_000400` (`backup_runs`, `health_checks`) |

### Test — `agent/test/integration-backup.sh`: **44 passed, 0 failed**

Log locations and the symlink fix (above); both logrotate files accepted by `logrotate -d`; a
forced rotation leaves `php-error.log.1` owned by the application. `logs.read`: the Nginx access
log shows a probe request; a Laravel log line containing the database password comes back with
`***`; the workers' journal; line limits; an unknown source is refused; `php-error.log` swapped
for a symlink to `/etc/shadow` is not read. **Disk floor**: with `deploy_min_free_mb` raised above
the free space, `deploy.run` is `precondition_failed` and nothing changes (the configuration is
restored afterwards). **Backup**: database and files, `local`; root 0700 directory, 0600 files;
the backup's sha256 is the manifest's; the dump holds the rows, the archive holds `.env` and
storage; `backup.list`. **Restore drill**: rows deleted and replaced, a file deleted, the `.env`
changed — a wrong confirmation is refused; `backup.restore` brings back the rows, the file (owned
by the application), the `.env` and the same `APP_KEY`; `shared/` 0750 with the archive's modes
and Laravel's complete storage skeleton; no staging directory left; **the application serves the
restored data**. A backup with a damaged dump is refused and the database is not touched. The dump
restored into a scratch database gives the same `CHECKSUM TABLE` and the same migrations (the
Phase 9 export check). Seven backups are kept.

Panel (`integration-auth.sh`, now **40 passed, 0 failed**): the logs page; *Back up now* queued
and successful; the backup listed on the application page; the scheduler timer ran the health
checks by itself and `test-laravel` is healthy; the dashboard shows it.

Regression on 0.6.0: M1 41/41, M2 60/60, panel 13/13, M3 72/72, webhooks 29/29, databases 46/46,
workers 40/40.

Found and fixed during the drill: the archive excluded Laravel's cache, session and view
directories themselves (a restored application answered 500), and `tar` running as the
application user applied the agent's umask (a restored `shared/` was 0700). The archive now
excludes only their contents, extraction keeps the archive's modes, and a restore recreates the
storage skeleton.

### Blocked — owner decision D-23

Backups are **local**: they protect against a bad deployment, a deleted row or a broken
`.env`, **not against losing the server**. Shipping them off the server, encrypted before they
leave it, needs the owner's choice of destination (for example an S3-compatible bucket or a
second server over SSH) and of who holds the encryption key. The restore drill on a **fresh
server** also needs that destination and a second server (a CloudForge action). Until then
backups must not be called production-ready. Monitoring of the public hostnames and certificate
expiry waits on Phase 8.

### Undo

```bash
sudo systemctl disable --now cloudops-panel-scheduler.timer
sudo rm -rf /var/lib/cloudops/backups/test-laravel
sudo rm -f /etc/logrotate.d/cloudops /etc/logrotate.d/cloudops-test-laravel
```

---

## Phase 8 — HTTPS code · IMPLEMENTED, UNIT TESTED; the issuance itself BLOCKED (owner actions) (2026-10-08)

Agent 0.7.0 (SHA-256 `85b5031f484791097dbb994e988b903c35bcfd0d965d720fa48234bb4d4304ac`); panel
release `20261008T041720Z`. `cert.issue` is implemented; **no certificate was issued** (no token,
no DNS, port 443 closed). Nothing listens on 443; no site changed.

| Piece | Status |
|---|---|
| Origin CA issuance (`internal/certs`): key and CSR on the server, CloudOps' own token from `/etc/cloudops/cloudflare-token` (root 0600, refused otherwise), the certificate checked against the key and the hostname, Cloudflare's messages never passed on | UNIT TESTED against a fake Origin CA |
| HTTPS sites: one `listen 443 ssl http2` server per certificate, TLS 1.2/1.3, HSTS, HTTP only redirects; Cloudflare real-IP trusted only from Cloudflare's ranges, only for proxied hostnames | UNIT TESTED; **the server's `nginx -t` accepts a rendered HTTPS site** (throwaway configuration on high loopback ports) |
| Sites without a certificate | render byte for byte as before (checked against the live `test-laravel` site) |
| Health checks (agent post-switch, panel monitor) follow the redirect to the HTTPS server on 127.0.0.1 | UNIT TESTED |
| `cert.issue` refusals on the server: no token → `precondition_failed`; a token file others can read → refused; `lets_encrypt` → `precondition_failed` (certbot not approved); a hostname of another application → `invalid_params`; the site stays HTTP-only; nothing on 443 | VERIFIED ON VPS (in `integration-backup.sh`, now 50/50) |
| Panel: HTTPS card per hostname; Cloudflare Access JWT verification on every panel page once `CLOUDOPS_ACCESS_TEAM_DOMAIN` and `CLOUDOPS_ACCESS_AUD` are set; the loopback site (FastCGI parameter `CLOUDOPS_LOOPBACK`, set only by its Nginx server) and the webhooks are not behind Access | UNIT TESTED; the loopback marker is in `_panel.conf` |

Regression on 0.7.0: M1 40/40, M2 60/60, panel 13/13, M3 72/72, webhooks 29/29, sign-in 40/40,
databases 46/46, workers 40/40, logs/backups 50/50.

### Once the owner actions of Phase 8 are done

1. Token in `/etc/cloudops/cloudflare-token` (root, 0600). 2. DNS records, proxied. 3. Port 443
opened through CloudForge. 4. In the panel, *Issue an Origin CA certificate* for the hostname (or
`cloudops-agent call cert.issue '{"slug":…,"hostname":…,"method":"origin_ca"}'` as root). 5. For
the panel hostname: an Access application (with a bypass for `/hooks/*`), then
`CLOUDOPS_ACCESS_TEAM_DOMAIN`, `CLOUDOPS_ACCESS_AUD`, `APP_URL=https://…` and
`SESSION_SECURE_COOKIE=true` in the panel's `.env`, and a public panel server block (to be added
to `install-panel.sh` with the hostname; not written yet because the hostname is not known).

---

## Phase 12 — First real Laravel application · BLOCKED (owner's choice of application)

Nothing was done: the application, its repository and its hostname are the owner's choice, and it
needs Phase 8 (HTTPS) to be public.

---

## Phase 13 — Production hardening · PARTIAL (2026-10-08)

Agent 0.7.1 (SHA-256 `88bf2855d4b96ee67e8f301d8a7d537daccf752842556647aead49d18b8d3376`); panel
release `20261008T042834Z`. Checklist with evidence: `docs/HARDENING-CHECKLIST.md`.

| Change | State |
|---|---|
| `cloudops-php8.3-fpm.service` | `MemoryMax=6G`, `CPUQuota=180%`, `TasksMax=2048`, `LimitNOFILE=65536` (rewritten by the agent at start; the running cgroup took the new limit) |
| `cloudops-panel-fpm`, `-worker`, `-scheduler` | memory, CPU and task limits |
| `cloudops:scan` | hourly (panel scheduler) and on the dashboard; read-only |
| `scripts/uninstall.sh` | written; `--dry-run` run on the server: changed nothing; `--apply` not run (it needs a disposable server) |

### V1 acceptance — `agent/test/acceptance-v1.sh`: **24 PASS, 2 BLOCKED, 0 FAIL**

Recorded in `docs/V1-ACCEPTANCE.md`. Blocked: a public domain (12) and HTTPS (13). The throwaway
application `v1-accept` was created, used and removed: nothing left.

### State of the server after the run

- Applications: `test-laravel` only (database `co_test_laravel`, no worker, no scheduler,
  `QUEUE_CONNECTION=database`, live release from `fixture/test-laravel-db`).
- No owner account in the panel (owner action).
- Nothing listens on 443; no certificate; no Cloudflare token on the server.

---

## Hosting workflow — agent 0.8.0 · DONE without public HTTPS (2026-10-08)

Agent 0.8.0 (SHA-256 `69c7f9e389e736e7c4d666d03f5790bc4215f62271ae9bf1f405f69fafcea58e`);
panel release `20261008T124212Z`. Both installed with the usual scripts over the running
installation (reinstall verified: `install-agent.sh` and `install-panel.sh` both `verified`).
Workflow and model: `docs/HOSTING-WORKFLOW.md`.

| Change | State | Undo |
|---|---|---|
| New agent operations | `app.hostnames.set`, `app.update`, `app.env.read`, `system.capacity.read`; `app.env.write preserve_masked`; `app.delete delete_backups` (and it now also removes deployment records and root-written logs) | reinstall agent 0.7.1 |
| `app.create` | writes `shared/.env` with `APP_KEY` at creation (Laravel); refuses beyond `max_applications` (default 20) | — |
| `worker.apply` | refuses beyond `max_workers` (default 12) in all | — |
| Nginx reload | returns only when no old worker accepts connections | — |
| Panel `.env` | `CLOUDOPS_PUBLIC_IP=51.170.131.166` (`install-panel.sh --public-ip`) | remove the line |
| Panel database | migration `2026_10_08_000500_add_hosting_fields` (`applications.name`, `initial_workers`, `initial_scheduler`) | `artisan migrate:rollback --step=1` |
| Repository | branch `fixture/php-site` (plain PHP fixture) pushed | delete the branch |

### Tests run on the server

`integration-hosting.sh` (H1–H25, through `run-integration-hosting.sh`): **123/123**. Two
disposable applications, `h-laravel` and `h-php`, were created, deployed, used and removed;
the orphan check found nothing left (users, directories, pools, sockets, sites, database and
user, worker units, cron, logrotate, logs, records, backups, certificates, secrets). Their two
read-only deploy keys on the fixture repository (ids 165791048 and 165791051, and 165790733 and
165790734 from the first run) were added for the run and removed after it.

All earlier suites re-run on 0.8.0: M1 40/40, M2 60/60, panel 13/13, M3 72/72, webhooks 29/29,
auth 49/49 (now also the application tabs), databases 46/46, workers 40/40, backups 50/50;
V1 acceptance 24 pass, 2 blocked, 0 fail. `/etc/nginx`, the firewall and port 443 unchanged.

### State of the server after the run

- Applications: `test-laravel` only, exactly as before the hosting suite (fingerprinted).
- No owner account in the panel (owner action). Nothing listens on 443; no certificate; no
  Cloudflare token on the server.
- The `test-laravel` deploy key 165738011 is still on the fixture repository (owner decision:
  keep for the M3 suite, or remove).

---

## Phase 8 — Managed-domain certificates · agent 0.9.0 (2026-10-08)

The owner bought `abdocloud.com`, added it to Cloudflare (proxied records `@` → 51.170.131.166,
`www` → CNAME), and created CloudOps' own token `cloudops-origin-ca` (Zone · SSL and
Certificates · Edit on `abdocloud.com` only, client IP 51.170.131.166). The token was moved from
the owner's clipboard to the server over SSH stdin, never displayed, and the clipboard cleared.
Certificate management: `docs/CERTIFICATES.md`.

Agent 0.9.0 (SHA-256 `9c4dc4d08f552ea70db58bebf2b61252f0d27ef19320156fea724d4e20f71dbb`).

| Change | State | Undo |
|---|---|---|
| `/etc/cloudops/cloudflare-token` | CloudOps' token, root:root 0600, verified active from the server | delete the file; roll or delete the token at Cloudflare |
| `test-laravel` hostnames | `test-laravel.cloudops.internal` (primary), `abdocloud.com`, `www.abdocloud.com` (`app.hostnames.set`; panel records updated the same way) | `app.hostnames.set` back to the internal name |
| Managed domain | `abdocloud.com` (`/var/lib/cloudops/tls/zones.json`) | remove it from the file, re-run `tls.renew` |
| Certificate `zone-abdocloud.com` | `abdocloud.com` + `*.abdocloud.com`, Cloudflare Origin CA (ECDSA), 365 days, in `/etc/cloudops/certs/zone-abdocloud.com/` (key root 0600) | delete the directory; revoke at Cloudflare (SSL/TLS → Origin Server) |
| `test-laravel` site | HTTPS for `abdocloud.com` and `www.abdocloud.com` (HTTP redirects to HTTPS); the internal hostname stays HTTP | — |
| `/etc/cloudops/nginx/sites/_https-default.conf` | port 443 refuses unknown names; Nginx listens on 443 (the firewall still closes it) | delete the file, `nginx -t`, reload |
| `/etc/cloudops/nginx/cloudflare-realip.conf` | client address from `CF-Connecting-IP` on Cloudflare's ranges only | — |
| `cloudops-tls-renew.timer` / `.service` | daily at 04:15 (±45 min), `tls.renew` | `systemctl disable --now cloudops-tls-renew.timer`, remove the units |
| `/var/log/cloudops/tls.log` | root 0600, rotated with the other CloudOps logs | — |

Not changed: `/etc/nginx` (the bridge include was already in place), the host firewall and
the OCI security list (port 443 is still closed: owner action through CloudForge), DNS records.

### Tests run on the server

`integration-tls.sh` **62/62** (real Origin CA certificates: test hostnames `tls-shop`,
`tls-api` and `deep.tls-shop` under abdocloud.com, created and removed; the token was moved aside
for one check and put back). All suites re-run on 0.9.0: M1 40/40, M2 60/60, panel 13/13,
M3 72/72, webhooks 29/29, auth 49/49, databases 46/46, workers 40/40, backups 49/49 (its old
check that deleted the token is gone), hosting H1–H25 123/123 (deploy keys 165845112 and
165845115 added and removed). V1 acceptance: 24 pass, 2 blocked (12, 13: the public route waits
on port 443 at the firewall), 0 fail.

### State of the server after the run

- `https://abdocloud.com` and `https://www.abdocloud.com` are served on the server (checked with
  `curl --resolve … 127.0.0.1`). From the Internet they answer Cloudflare 52x until port 443 is
  opened through CloudForge; `http://` redirects to `https://`.
- Applications: `test-laravel` only. Certificates: `zone-abdocloud.com` (renewed once by the
  lifecycle test; the previous version kept).

### Port 443 opened through CloudForge (2026-10-08, 22:30 UTC)

The OCI security list already allowed 443; the server's own iptables rejected it (Oracle's image
default, CloudForge had opened only 80). CloudForge gained a **VPS firewall** section on its
Firewall page (CloudForge 0.4.2, `HostFirewallService`), and the owner opened 443 there:
`-A INPUT -p tcp --dport 443 -m comment --comment "CloudForge managed service" -j ACCEPT`,
saved to `/etc/iptables/rules.v4`. CloudOps itself did not touch the firewall.

Verified from the Internet: `https://abdocloud.com/up` and `https://www.abdocloud.com/up` 200
through Cloudflare (Full strict), `http://` redirects to `https://`, the origin presents the
Cloudflare Origin ECC certificate, an unknown name is refused at the handshake. V1 acceptance
(agent 0.9.0): **26 PASS, 0 BLOCKED, 0 FAIL**.

---

## Stage 1 — the panel online behind Cloudflare Access · agent 0.9.1 (2026-10-09)

Details, checks and undo: `docs/PANEL-ACCESS.md`. Agent 0.9.1 (SHA-256
`98d8e350477ab9b143d09fa5cd149712c20e0a964671029870a9e7ef85acd840`): a certificate loaded by any
CloudOps site (the panel's too) is renewed through `nginx -t` and a reload. Panel release
`20261009T002410Z`.

| Change | State | Undo |
|---|---|---|
| `/etc/cloudops/nginx/sites/_panel-public.conf` | `https://panel.abdocloud.com` with `zone-abdocloud.com`, HTTP → HTTPS, Cloudflare real IP, `CLOUDOPS_PUBLIC` (the panel requires Access) | delete, `nginx -t`, reload |
| Panel `.env` | `CLOUDOPS_PANEL_HOSTNAME=panel.abdocloud.com`, `APP_URL=https://panel.abdocloud.com`, `CLOUDOPS_OWNER_EMAILS` (3), `CLOUDOPS_ACCESS_TEAM_DOMAIN=spring-wind-cba6.cloudflareaccess.com`, `CLOUDOPS_ACCESS_AUD` | remove the lines, `artisan optimize` |
| Panel database | the owner account (created in the browser 00:26 UTC, 2FA on) | `DELETE FROM users` (then set up again) |
| Cloudflare (owner) | DNS `panel` A 51.170.131.166 proxied; Zero Trust team, One-time PIN, Access application + policy Owner | delete in Cloudflare |

Not changed: `/etc/nginx`, the firewall, applications, certificates.

---

## Test fixtures removed · agent 0.9.2 (2026-10-09)

Owner's authorisation of 2026-10-09 (remove test applications). Inventory first: the only
application was `test-laravel` (the development fixture); no other application, user, database,
pool, site or unit existed.

| Removed | How |
|---|---|
| `test-laravel` with its Linux user `co-test-laravel`, directory and releases, PHP-FPM pool, Nginx site, logrotate entry, database `co_test_laravel` and its user, deployment records, local backups, logs, panel record (and its deployments, health checks, backup runs) | `agent/test/fixture-test-laravel.sh remove`: worker/scheduler off, `db.delete`, `app.delete` with `delete_backups`, panel record; it checks nothing is left |
| Its read-only deploy key on the GitHub repository (id 165738011) | GitHub API (owner's gh login) |
| Development leftovers in `/home/ubuntu`: `cloudops-test` (old test binaries), `lt` (unit test staging), `paneldev`, `scaffold` (fixture build workspace and caches), 1.3 GB | `rm -rf` |

Kept: CloudOps itself (agent, panel, units), the managed domain `abdocloud.com` and its
certificate `zone-abdocloud.com`, `/home/ubuntu/cloudops-install` (the install bundle) and
`/home/ubuntu/cloudops-bootstrap` (the host bootstrap record).

`abdocloud.com` and `www.abdocloud.com` were bound to `test-laravel`. Agent 0.9.2 (SHA-256
`6b6c6720553d3cbd5f75a18cb4b50a5caae0aa3b061e978fa02e892293629002`) adds the parked page: a
managed domain's apex and www that no application serves show a neutral "coming soon" page over
HTTPS (`/etc/cloudops/nginx/sites/~parked.conf`, `/etc/cloudops/parked/index.html`). After the
removal both names answer 200 with that page through Cloudflare. Verified afterwards: no `co-`
user, `co_` database or user, pool, application site, worker unit, cron entry, deployment record
or backup remains; `nginx -t` passes; the panel answers. The CloudOps PHP-FPM master is stopped
while no application exists and starts with the next one.


---

## Hosting platform M5, M7, M8 · agent 0.10.1, panel release 20261009T023239Z (2026-10-09)

Owner's authorisation of 2026-10-09 (master plan). Identity checked before each change
(hostname `always-free-arm`, machine-id `806b55f5d924`).

| Change | Where |
|---|---|
| Agent 0.10.1 (SHA-256 `bb1bc3a0c535b5461de7a81a33e7c3e5f70843dc7d839e83b105c961379079c2`): the fourteen `filesystem.*` File Manager operations, run by `cloudops-agent files-helper` as the website's user | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified); `/etc/cloudops/agent.json` unchanged (defaults: `transfer_dir` `/srv/cloudops/panel/shared/transfer`, uploads 1 GiB, extraction 2 GiB) |
| Panel: new design system, hosting jobs (`hosting_jobs` table), Activity, File Manager, editor; assets built into the release by `scripts/package-panel.sh` | `/srv/cloudops/panel/releases/…` (install-panel.sh, verified) |
| Transfer folder for File Manager uploads and downloads | `/srv/cloudops/panel/shared/transfer`, `cloudops` 0700 |
| The panel's own PHP pool: `request_terminate_timeout` 600 s, `post_max_size`/`upload_max_filesize` 12M; its two sites: `client_max_body_size 12m`, `fastcgi_read_timeout 600s` (8 MiB upload chunks, long transfers) | `/etc/cloudops/panel/php-fpm.conf`, `/etc/cloudops/nginx/sites/_panel.conf`, `_panel-public.conf` (CloudOps-owned; `php-fpm --test` and `nginx -t` passed) |

Found on the server and fixed: the agent's systemd unit (`RestrictSUIDSGID=yes`) blocks
`openat2` with ENOSYS and the helper inherits that filter; agent 0.10.0 failed every file
operation. Agent 0.10.1 falls back to an equivalent component-by-component resolution; the
hardening is unchanged. A first pool file with `#` comments was refused by `php-fpm --test` and
the previous configuration stayed in place (installer gate working as designed).

Tests on the server: `files` 45/45, `m1` 40/40, `m2` 60/60, `panel` 13/13, `tls` 59/59 (the
disposable fixture was created and removed by run-server-suites.sh; nothing left).

Not changed: `/etc/nginx` outside the CloudOps bridge, the firewall, certificates, the managed
domain, CloudForge resources.

---

## Hosting platform M6, M11 · agent 0.12.0, panel release 20261009T033828Z (2026-10-09)

| Change | Where |
|---|---|
| Agent 0.11.0 → 0.11.1 → 0.12.0 (SHA-256 `bc81a22412db1bc6a2958afa283a13cfeda1cf7ee6d82fcb2f1bc27fa6ac641a`): upload websites (`source`), `publish` during deployment, `filesystem.detect`, static websites, safety backup before restore, `backup.delete` | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| The CloudOps site template serves `index.php index.html` (static websites); applied to each application site when it is next written | `/etc/cloudops/nginx/sites/<slug>.conf` (CloudOps-owned) |
| Panel: migration `applications.source`; import pages; backup deletion | panel releases (install-panel.sh, verified) |

Found and fixed on the server: an extraction that skipped nothing answered "internal error"
(`skipped: null` broke the result schema; the files were extracted) — fixed in 0.11.1, and the
ops tests now validate every `filesystem.*` result against its contract; a fresh Laravel
`.env` uses SQLite, whose PHP driver this server does not have — the import requires a MySQL
database when it creates tables.

Tests on the server: `import` 25/25, `files` 45/45, `m2` 60/60, `m3` 72/72, `db` 46/46,
`backup` 56/56; the suites' websites and the fixture were removed afterwards (nothing left).

## Hosting platform M9, M10, M4 · agent 0.13.0, panel release 20261009T082906Z (2026-10-09)

Installed with the owner's authorisation of 2026-10-09 (code at `72cc743`), after checking the
server identity (`always-free-arm`, machine-id `806b55f5d924`).

| Change | Where |
|---|---|
| Agent 0.12.0 → 0.13.0 (SHA-256 `d491ec7f1fff56a92b94212317990ab3f8f028ed4ef063f3ab427a390659d74a`): `dns.zone.connect`, `dns.zone.disconnect`, `dns.zone.status`, `dns.records.list`, `dns.record.set`, `dns.record.delete`, `tls.zone.remove` | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| Panel release `20261009T082906Z` (SHA-256 `50d6de5f0ff2923b83f43ba0e8ff75982aa4c26ed17e6407b7c66db70e667703`); release `20261009T031749Z` removed (the installer keeps the last ones) | `/srv/cloudops/panel` (install-panel.sh, verified) |
| Migrations: `activity_log` (M9); `hosting_accounts`, `hosting_account_user`, `users.is_admin`, `applications.hosting_account_id`, `activity_log.hosting_account_id` (M10); `domains` (M4) | panel database `cloudops_panel` |
| Data: hosting account **Main** created; the owner account is its owner and an administrator; `abdocloud.com` adopted as a verified managed domain of Main (`cloudops:domains:adopt`, run by the installer) | panel database |

Nothing else changed:

- `/etc/cloudops/dns` does not exist yet; it is created when the owner connects a domain's DNS.
- The firewall, `/etc/nginx` and the two panel sites are unchanged (installer checks).
- No new listener: only Nginx on 80/443, SSH, and the OS's rpcbind.

**Verified on the server after installing:**

| Suite | Result |
|---|---|
| m1 / m2 / panel / m3 | 40/40, 60/60, 13/13, 72/72 |
| webhook / db / workers / backup | 29/29, 46/46, 40/40, 56/56 |
| auth (now also the Domains & SSL, domain, audit log and Accounts pages) | 56/56 |
| tls / files / import | 59/59, 45/45, 25/25 |
| dns (new: live Cloudflare API, no real token; 25/25 once the owner connected the token, below) | 14/14 |
| acceptance | 48/48 checks, items 12–13 blocked (no DNS record yet); 26 PASS once the token was connected (below) |
| hosting | 123/123 |

The suites' fixture and deploy keys were removed afterwards: nothing left. The first auth run
failed 21 checks because the server still had the previous copy of the suite, whose temporary
account was not an administrator under M10. The suite was updated (`f668ea6`) and passed 56/56.

### Cloudflare DNS connected for abdocloud.com (2026-10-09, about 10:10 UTC)

The owner made a token for `abdocloud.com` only and connected it in the panel (Domains & SSL →
abdocloud.com → Cloudflare DNS). The agent verified that it reaches that zone and nothing else,
and keeps it in `/etc/cloudops/dns/abdocloud.com.token` (root:root 0600, folder 0700). The panel
user cannot read it.

**Live verification, from 10:16 UTC:**

| Check | Result |
|---|---|
| `integration-dns.sh`: a uniquely named temporary record `co-dns-check-<time>-<n>.abdocloud.com` (A 51.170.131.166, proxied) is created, listed by Cloudflare, set again unchanged, answered by `lovisa.ns.cloudflare.com`, deleted, then gone from the zone and from public DNS; the other records are identical; the token is unchanged | 25/25 |
| …and the token is in no log (`/var/log/cloudops`, the panel's, Nginx's), not in the journal of the agent and panel services, not in the panel database (sessions, cache, jobs, audit, activity) and not in the panel's shared files | included above |
| `acceptance-v1.sh`, items 12–13: `v1-accept-test.abdocloud.com` reached from the Internet through Cloudflare over HTTPS, its record created by CloudOps for the run and deleted afterwards | 26 PASS, 0 BLOCKED |
| The zone afterwards: `abdocloud.com` A, `panel.abdocloud.com` A, `www.abdocloud.com` CNAME, the same ids, contents and proxy settings as before the tests; no test record left | identical |
| `https://abdocloud.com/` 200, `https://www.abdocloud.com/` 200, `https://panel.abdocloud.com/` 302 (Cloudflare Access sign-in) | unchanged |

Every DNS write is in the agent audit log: two test records, each deleted within ten seconds. The
token value never left the server: the owner typed it into the panel. Nothing on the workstation
or in Git holds it, and the repository's secret scan is clean.

The first run of the DNS suite found one false failure. It asked `1.1.1.1` about the new record
too early, and `1.1.1.1` then answered from its cache that the name did not exist. The suite now
asks the zone's own Cloudflare nameserver (`lovisa.ns.cloudflare.com`), and passed 25/25.

**Undo:**

- Reinstall the previous panel release and agent 0.12.0. The new tables and columns are ignored
  by the older code.
- `/etc/cloudops/dns` can be removed once a token was connected.

## Off-server backups to Cloudflare R2 (D-23) · agent 0.14.2, panel release 20261009T121843Z (2026-10-09)

The owner chose Cloudflare R2 (bucket `cloudops-backups`, private, with an R2 API token for
Object Read & Write on that bucket only), with the credentials managed in the panel.

| Change | Where |
|---|---|
| Agent 0.13.0 → 0.14.0 → 0.14.2 (0.14.2 SHA-256 `ca44863d1bc5345c00ac7989388c3035bc92a6561d36fa86123be4d7746ba5aa`): `backup.remote.key`, `.test`, `.upload`, `.list`, `.verify`, `.fetch`, `.delete` (minio-go for S3, age for encryption) | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| Panel release `20261009T121843Z` (SHA-256 `938f1323c29922966845702042143d765a415ba098320c1002b3d8fb3d3022ec`): Settings → Backup storage, off-server copies after each backup, the Backups page's R2 actions | `/srv/cloudops/panel` (install-panel.sh, verified) |
| Migration `backup_storage` (the R2 settings, the credentials and the recovery key encrypted with `APP_KEY`) and the `remote_*` columns of `backup_runs` | panel database |

**Nothing else changed:**

- no file outside CloudOps' namespace;
- no firewall or Nginx change, no new listener;
- the agent opens outbound HTTPS to `<account>.r2.cloudflarestorage.com` only when the panel asks
  for an off-server operation;
- the agent writes encrypted temporary files under `/var/lib/cloudops/backups/.remote-tmp`
  (root 0700) and removes each one after its upload.

**Verified on the server:**

- **Before any credential was saved:**
  - the backup key operations;
  - an unknown R2 account refused by Cloudflare at TLS, reported as "check the Account ID", with
    the made-up credentials masked in the agent audit log;
  - an endpoint that is not R2's refused before anything is sent.

  `remote` 6/6.
- **The Settings page:** opened by the auth suite's administrator, with no credential on it
  (`auth` 57/57). `db` 46/46 and `backup` 56/56 are unchanged.

**Every suite again on agent 0.14.2** (`run-server-suites.sh`, the fixture and deploy keys
removed afterwards):

| Suite | Result |
|---|---|
| m1 / m2 / panel / m3 | 40/40, 60/60, 13/13, 72/72 |
| webhook / db / workers / backup | 29/29, 46/46, 40/40, 56/56 |
| remote (credential-free part) / auth | 6/6, 57/57 |
| tls / dns / files / import / hosting | 59/59, 25/25, 45/45, 25/25, 123/123 |
| acceptance | 53/53 checks, **26 PASS, 0 BLOCKED** (12:56 UTC) |

The first acceptance run on 0.14.2 reported items 12–13 BLOCKED ("the public route does not
answer"). The record was created and deleted correctly (12:46:10 and 12:46:15), but the suite
had asked public resolvers about the name before it existed. One of them remembered the name as
missing, so a later check failed.

The suite now asks the zone's own Cloudflare nameserver (from `dns.zone.status`) and reaches the
edge with `curl --resolve`. It evaluates each route only once. The re-run passed: the record was
created at 12:56:41 and deleted at 12:56:47. The zone keeps its three original records only.

**The owner's R2 settings (13:39 UTC):**

- The owner entered them in Settings → Backup storage: bucket `cloudops-backups`, folder
  `cloudops/always-free-arm/`, region `auto`.
- The panel's test passed, and the settings were saved. The recovery key was shown once and
  confirmed, and off-server copies were turned on.
- The values never left the panel: nothing on the workstation or in Git holds them.

**Live verification against the real bucket:** `remote` 27/27 (and `db` 46/46 before it).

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

State afterwards: storage *operational*, copies on, retention 14. The server has no website yet,
so nothing is copied until the first one exists.

**Undo:**

- Turn off-server copies off, or disconnect, in the panel; nothing in R2 is deleted.
- Or reinstall agent 0.13.0 and the previous panel release. The `backup_storage` table is ignored
  by the older code.

## A new recovery key · agent 0.14.3, panel release 20261009T144438Z (2026-10-09)

The owner asked for **Make a new recovery key**: password-confirmed, shown once, with the copies
made before it staying readable with their own key until the retention removes them.

| Change | Where |
|---|---|
| Agent 0.14.2 → 0.14.3 (SHA-256 `783998cc49a048dc7c47b412a775e34b7b65bb6bc29971352fffb7595f17471d`): `backup.remote.list` names each copy's key (`recipient`); `backup.remote.test` can also encrypt and decrypt with a new key | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| Panel release `20261009T144438Z` (commit `167ef17`, tarball SHA-256 `0139dd5052b55a1216fc468a22e3bc6c001fdff413157a0d57cbd8cfa8600f93`): the new-key workflow, kept previous keys, key per copy on the Backups page | `/srv/cloudops/panel` (install-panel.sh, verified) |
| Migration `create_backup_keys_table`: the `backup_keys` table (previous keys, encrypted with `APP_KEY`) and the `pending_*` and key-count columns of `backup_storage` | panel database (only added: nothing existing changed) |

**The owner's key was not touched.** Before and after the install and every suite, it is the
same:

- public half `…qsgxmpp9`, and the same private half (compared by a hash on the server, never
  printed);
- no previous key kept, no new key waiting;
- storage *operational*, copies on.

The agent was installed before the panel: the older panel ignores the new `recipient` field.

**Every suite on 0.14.3** (`run-server-suites.sh`, 14:45–14:57 UTC):

| Suite | Result |
|---|---|
| m1 / m2 / panel / m3 | 40/40, 60/60, 13/13, 72/72 |
| webhook / db / workers / backup | 29/29, 46/46, 40/40, 56/56 |
| remote (live, with the new-key drill) / auth | **32/32**, 57/57 |
| tls / dns / files / import | 59/59, 25/25, 45/45, 25/25 |
| acceptance / hosting | 53/53 checks (26 PASS, 0 BLOCKED), 123/123 |

**The new-key drill, live against `cloudops-backups` (14:48 UTC):**

- It runs inside a database transaction that is always rolled back.
- It uses a throwaway key made for the drill; the owner's key becomes the "previous" key only
  inside that transaction.

| Step | Result |
|---|---|
| A copy of the test website made with the owner's key | `20261009T144818Z`, listed complete, naming `…qsgxmpp9` |
| A new key made, proven through the bucket (a test object encrypted, read back, decrypted), put in use | pass; the previous key kept for 1 copy |
| A copy made with the new key | `20261009T144827Z`, encrypted to the new key |
| The copy made **before** brought back with the **previous** key and restored | database yes, files yes, safety backup `20261009T144835Z` first |
| The copy made **after** brought back with the **new** key and restored | database yes, files yes, safety backup `20261009T144837Z` first |
| Afterwards | the drill's copy deleted from R2; the rollback left the saved key unchanged, with no previous or pending key added |

**Found and fixed: test copies left in the bucket.**

- The suites after `remote` back up `test-laravel` through the panel. With copies on, the
  worker uploaded two of those backups to R2 (14:49 and 14:52 UTC).
- The fixture was removed, but those two copies stayed.
- `fixture-test-laravel.sh remove` now deletes the fixture's R2 copies, by exact id under
  `backups/test-laravel/`, and checks that none is left. It deleted those two; the folder holds 0
  objects.

**Undo:**

- Reinstall agent 0.14.2 and panel release `20261009T121843Z`. The new table and columns are
  ignored by the older code.
- A new key the owner puts in use stays usable with the older code only as the current key: the
  older panel does not read `backup_keys`.

## V1 completion · agent 0.15.0, panel release 20261009T170645Z (2026-10-09)

The owner asked to finish the V1 requirements and verify real hosting through
`https://test1.abdocloud.com`.

| Change | Where |
|---|---|
| Agent 0.14.3 → 0.15.0 (SHA-256 `a5231bc590e3bb9a4ae993c5a0eaa66630fefbf51f9105cf5864860183b4c27b`) | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| Panel release `20261009T164621Z` (commit `319765e`), then `20261009T170645Z` (commit `25c8415`, tarball SHA-256 `98b2c0cfdf28d2984a8697b91f060e8666e31acca754cd97117b50c2a82d51be`) | `/srv/cloudops/panel` (install-panel.sh, verified) |
| Migrations: `invitations` table; `applications.suspended_at` | panel database (only added) |
| The suspended page | `/etc/cloudops/suspended/index.html` (root 0644, written by app.suspend) |

What 0.15.0 adds to the agent:

- `source.tar.gz` (an upload website's files) in every backup;
- restores that keep the live database settings, check health, and put the safety backup back
  when that check fails;
- `app.suspend` and `app.resume`;
- `backup.kept.list` and `backup.kept.delete`;
- `app.create` refusing a name whose kept backups exist (unless `adopt_backups`).

The panel adds:

- invitations;
- Settings → Kept backups;
- suspension;
- DNS that follows a website's addresses;
- a final backup before a delete that keeps backups;
- the republish after an upload website's restore.

**The owner's key and storage were not touched:** before, after the install and after every run,
public half `…qsgxmpp9`, the same private half (compared by hash, never printed), storage
*operational*.

**Every suite on 0.15.0** (16:47–16:58 UTC):

| Suite | Result |
|---|---|
| m1 / m2 / panel / m3 | 40, 60, 13, 72 |
| webhook / db / workers / backup | 29, 46, 40, 56 |
| remote (live R2, with the new-key drill) / auth | 32, 57 |
| tls / dns / files / import | 59, 25, 45, 25 |
| acceptance / hosting (now with H26 suspend and H27 kept backups) | 52 checks (26 PASS), 134 |

All passed, 0 failed.

**Found and fixed: a DNS record left behind.**

- The acceptance suite's website got its DNS record automatically (new behaviour). The suite
  deletes the website with `cloudops:app:delete`, and that path did not delete records.
- So `v1-accept-test.abdocloud.com` was left at Cloudflare (a record CloudOps made). It was
  deleted by its exact id.
- The clean-up is now in every delete path (`25c8415`). The suite was re-run: 26 PASS, and the
  zone keeps its three original records.

**The integration-test website `test1`** ([INTEGRATION-TEST-WEBSITE.md](INTEGRATION-TEST-WEBSITE.md)):

- created through the panel at 17:10 UTC, from a ZIP;
- its record `test1.abdocloud.com` (A, proxied, CloudOps-managed) was made by CloudOps;
- `acceptance-static.sh`: 53/53 on the second run. The first run's checks through Cloudflare
  asked the nameserver before the new record reached it; the script now waits;
- 11/11 from the Internet;
- two backups of it are in R2;
- **it stays online.**

**State afterwards:**

- zone: `abdocloud.com`, `panel`, `www` (unchanged) and `test1` (CloudOps');
- one website, `test1`;
- the owner is the only user (the test people were removed);
- the R2 folder holds only `test1`'s copies.

**Undo:**

- Reinstall agent 0.14.3 and panel release `20261009T144438Z`. The new table and column are
  ignored by the older code; a suspended website must be resumed first.
- To remove `test1` (when the testing is finished): its Settings page → Delete, with "also delete
  its backups" ticked. That removes its record too.

## Static and Next.js websites · agent 0.16.1, panel release 20261009T230623Z (2026-10-09/10)

The owner asked for static front ends built from Git and a full Next.js runtime (D-28,
[NODE-RUNTIME.md](NODE-RUNTIME.md)), without Docker and without touching CloudForge's resources.

| Change | Where |
|---|---|
| Agent 0.15.0 → 0.16.0 (SHA-256 `308d5bfcc942a8e0c79a8d4b55172bb3cc6a85d99530af4bc8795700a4b6ac94`), then 0.16.1 (`3e64c2156f45e7b1e8ad62ea2303975116785adcd14a75f483b058a83c54d27c`, commit `176d2f5`) | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| Panel release `20261009T230623Z` (commit `7b86535`, tarball SHA-256 `7c5207c6f39ff76532cc02501a565f303cba7577da1f0469095681442fe22b14`) | `/srv/cloudops/panel` (install-panel.sh, verified) |
| No migration, no package: Node.js 24.21.0 and npm were already installed by `bootstrap-host.sh` | — |
| Created only while a Next.js website exists: `/etc/systemd/system/cloudops-<slug>-web-a.service` and `-b.service`, `<app>/slots/`, a port pair in 42000–43998 on 127.0.0.1 | removed with the website |

**Live tests.**

- **First run on 0.16.0** (`integration-node.sh`): 164 checks passed, 2 failed.
  - One was the test's own mistake (`deploy.read` takes `deployment_id`).
  - One was real: `next start` exits with status 143 on SIGTERM, which systemd counted as a
    failure. Every stop left the slot `failed`, and the deleted test website's two units stayed
    listed (`not-found failed`).
  - Fixed in 0.16.1: `SuccessExitStatus=143`, and `reset-failed` after a stop and after the
    removal. The two stale entries were cleared by hand (`systemctl reset-failed` on the two
    `cloudops-nx-next-web-*` names; nothing else).
- **Every suite on 0.16.1** (2026-10-10):

| Suite | Result |
|---|---|
| m1 / m2 / panel / m3 | 40, 60, 13, 72 |
| webhook / db / workers / backup | 29, 46, 40, 56 |
| remote (live R2) / auth | 32, 57 |
| tls / dns / files / import | 59, 25, 45, 25 |
| hosting | 134 |
| **node** (new: four static and Next.js websites, N1–N31) | **166** |
| acceptance | 52; re-run once (items 12–13 had picked `test1`, which has no `/up`: the suite now uses its own website's hostname), then 12 and 13 **PASS** live |

All passed, 0 failed.

**What `node` proved on this server** (Next.js 16.3.6 on Node.js 24.21.0, arm64):

- creation through the panel's command;
- `npm ci` (14 s) and `next build` (18 s);
- the process runs as `co-nx-next` on 127.0.0.1 only, with 512 MB / one CPU / 256 tasks and the
  sandbox;
- server rendering, API routes, the proxy (middleware), `next/image` to WebP;
- the isolation probe: no write outside its folder, no other website, `/root`, `/etc/shadow`,
  CloudOps state or the agent's socket;
- logs;
- restarts after an `.env` change, from the Restart operation and after a memory change, with
  **0 failed requests**;
- systemd restarting a process killed with `kill -9`;
- a v2 deployment with **0 failed requests out of 133** during it;
- a failed build, a release that exits at start and a release that fails behind Nginx: each left
  v2 serving (the last one rolled back after the switch);
- revert and forward;
- suspension;
- backup and restore;
- the File Manager;
- the panel's health check;
- Git pushes (signed webhooks) deploying the Vite app and the Next.js app;
- single-page reloads (React, Vue) and the Next.js export's routes;
- both public addresses through Cloudflare;
- no secret in any log;
- deletion leaving nothing behind (units, port, user, files, DNS records, backups);
- `test1` and CloudForge's resources unchanged.

**State afterwards:**

- one website, `test1` (untouched, 200 from the Internet);
- zone: `abdocloud.com`, `panel`, `www` and `test1`;
- no `cloudops-*-web-*` unit;
- the owner's backup key unchanged (public half `…qsgxmpp9`).

**Fixture branches** (private repository): `fixture/test-nextjs`, `-v2`, `-broken`, `-crash`,
`-broken-live`, `fixture/test-nextjs-export`, `fixture/test-vite-react`, `fixture/test-vue`.

**Undo:** reinstall agent 0.15.0 and panel release `20261009T170645Z`. Delete every static and
Next.js website first: the older agent does not know their types.

## The owner's portfolio at https://me.abdocloud.com (2026-10-10)

The owner asked to publish their portfolio, a Next.js static export in a ZIP (`me.zip`, 2.3 MB,
108 files, SHA-256 `997f766d78689922d28023e84426b5aac6c960e878cbc52d5395505e499c5194`).

- **Checked before publishing:** built files only (no source, no `.env` or other hidden file, no
  PHP), no base path. One unused file (`scene.worker…ts`, the source of a web worker the page
  loads from its compiled chunk) and one source map are public, as in any Next.js export.
- **Published through the panel's own import pages:** upload in chunks, review ("Static website
  (HTML, no PHP)", top folder), create, import job, first deployment. This was driven over HTTP on
  the loopback site by a temporary administrator, removed afterwards.
- **The website:** identifier `portfolio` (an identifier has 3 to 26 characters, so `me` was not
  possible), name "Portfolio", type `static`, source `upload`, no PHP pool, its own user
  `co-portfolio`.
- **DNS and HTTPS:** CloudOps made the record `me.abdocloud.com` (A, proxied); HTTPS with the
  domain's managed certificate.
- **Checks:** 40 publish checks.
  - Every file served byte for byte from the server.
  - Pages `/`, `/cv/`, the six `/work/…/` pages (with and without the trailing slash), the CV
    PDF, fonts, images and the 404 page; HTTP redirected to HTTPS.
  - From the owner's PC: 24 links and pages, 200 with a trusted certificate.
  - In headless Edge: desktop and phone emulation render the 3D scene, the layout fits 360 and
    390 px screens, and the email address is shown.
- **Cloudflare's Email Address Obfuscation** (a zone setting, not CloudOps') rewrites the
  `mailto:` link in the HTML. Its decoder restores it in the browser but logs a harmless error
  for each SVG link on the page. Turning it off for this hostname is the owner's choice
  (a Cloudflare configuration rule).
- **State afterwards:** two websites, `test1` and `portfolio`; zone records `abdocloud.com`,
  `panel`, `www`, `test1`, `me`.
- **Undo:** the website's Settings → Delete (with "also delete its backups" if wanted). That
  removes its record too.

## Node.js apps, and the owner's "Livret d'algorithmique" at https://wiam.abdocloud.com · agent 0.17.0, panel release 20261010T224559Z (2026-10-10/11)

The owner asked to deploy their Node.js + MySQL application (`AbdoHerO/AlgoExercicesWiameOuhna`)
at `wiam.abdocloud.com` with all its current exercises. They chose the full application with
logins over a read-only static copy. CloudOps had no type for a generic Node.js server, so one
was added first (D-29, [NODE-RUNTIME.md](NODE-RUNTIME.md) section 2b).

| Change | Where |
|---|---|
| Agent 0.16.1 → 0.17.0 (SHA-256 `dadfdd1bceb94473c24b767dcea9f7f0fb02940e6cbd30ee2faf17f1d5834e77`, commit `444211c`) | `/usr/local/sbin/cloudops-agent` (install-agent.sh, verified) |
| Panel release `20261010T224559Z` (commit `444211c`, tarball SHA-256 `c05004da77e4b7c8baa161204c2e8d340b03dec7e9a950e93c53739d8ce4bd00`) | `/srv/cloudops/panel` (install-panel.sh, verified) |
| The website `wiam` (type `node`, 512 MB, health `/api/health`), its user `co-wiam`, database `co_wiam`, units `cloudops-wiam-web-a/b`, record `wiam.abdocloud.com` (A, proxied, CloudOps-managed) | created through the panel's New website wizard |
| A read-only deploy key "CloudOps wiam.abdocloud.com (read-only)" on the owner's repository `AbdoHerO/AlgoExercicesWiameOuhna` | GitHub (needed by every deployment) |
| One commit in the owner's repository, `0be114e`: the server listens on `HOST` when it is given (CloudOps gives 127.0.0.1); without it, as before | `server.js` |

**What 0.17.0 adds:** the type `node` (the project's `npm start` under the Next.js supervision,
with `PORT` and `HOST=127.0.0.1`; `npm run build` only when the project has one); a check, at
every start of a Next.js or Node.js process, that it listens on the loopback address only (a
release listening anywhere else is refused before it takes traffic); 64 MB request bodies for
proxied Node.js websites. Panel: "Node.js app" in the wizard, with memory and database.

**Tests on 0.17.0:**

| Suite | Result |
|---|---|
| hosting | 134 |
| node (now with N32: a Node.js app, its restart, and a release listening on every interface refused) | 188 |

All passed, 0 failed. The first `node` run had 5 failures, all from the test side:
- `fixture/test-node-public` was generated listening on 127.0.0.1 (a wrong argument in the
  generator), so CloudOps rightly accepted it;
- two listener checks matched `ss`'s peer column.

A throwaway website (`zz-nodecheck`, deleted with its temporary deploy key) showed the
deployment details, the fixture and the checks were fixed, and the re-run passed.

**The deployment of `wiam`:**

- **Created** through the panel's wizard by a temporary panel administrator (removed): Node.js
  app, MySQL database, and the environment its code reads (`DB_HOST=127.0.0.1`, `DB_USER` and
  `DB_NAME` = `co_wiam`, `UPLOADS_DIR=<app>/shared/storage/uploads`, `DB_SYNC=on` for the first
  start only).
- **Images:** the repository's `data/uploads` (64 files) uploaded and extracted into Storage
  through the File Manager.
- **Deploy now:** `npm ci` (mysql2), no build script, `npm start`, health on its own port and
  through Nginx, loopback only.
- **Data:** at the first start, the application imported its own `data/database.json`:
  - 2 accounts (Administrateur, Wiame Ouhna) with their existing password hashes;
  - Wiame's 30 exercises (01–30) and the admin's 32, with all settings (accents and emoji
    intact);
  - every referenced image present.
- **`DB_SYNC=off`** was then set (the app restarted without downtime): the server keeps its own
  data from now on and never imports the repository's file again.
- **Checks:**
  - through Cloudflare: `/api/health` (MySQL), the login page, an exercise image served from
    Storage, HTTP → HTTPS;
  - with a temporary admin account inserted in the app's database (removed afterwards, with its
    images): sign-in over HTTPS, the accounts listed with 30 and 32 exercises;
  - the project's own `tests/api.test.js` against the live site: 47/47;
  - in headless Edge: the sign-in form, the dashboard and 30 exercise cards, and a 64-page
    booklet preview, with no console error.

**State afterwards:** three websites (`test1`, `portfolio`, `wiam`); zone records
`abdocloud.com`, `panel`, `www`, `test1`, `me`, `wiam`; the owner's backup key unchanged.

**Undo:**
- Delete `wiam` in its Settings (its database and backups with it if wanted; that removes its
  record too).
- Remove the deploy key in the repository's settings.
- Reinstall agent 0.16.1 and panel `20261009T230623Z` only after deleting every `node` website.

## MCP access, the video guide, and Coffee POS at https://coffee-pos.abdocloud.com · panel release 20261122T161347Z (2026-11-22)

At the owner's request (2026-11-22). The server's identity (hostname `always-free-arm`, machine-id
`806b55f5d924`) was checked before every write. Websites existing before this change that this
record does not describe (`agent-intg`, `public-html`, `reactbassla`, `resume`, `room-3d`) were
left untouched.

| Change | Where |
|---|---|
| Panel release `20261122T161347Z` (commit `3d686ee`, tarball SHA-256 `a0ac903c21225b8ef9f44ab3c5ab18dbe5f4cf50e3df18155fe8557b31f280b4`, installed with main's `install-panel.sh --apply --tarball --sha256`): MCP access (Settings → MCP access, `POST /mcp`, migration `mcp_tokens`) and the video guide (`/guide`). Cloudflare Access and the two-factor sign-in are unchanged: the installer verified Access required, a forged token refused and the managed certificate served | `/srv/cloudops/panel` |
| The video guide's files: `guide.mp4` (SHA-256 `d7b8a2b6f164d007a6c9ab7096cac2af72d6287b06298d0fd08d0c40c08b3cee`), `guide.vtt`, `chapters.json`, `poster.jpg` | `/srv/cloudops/panel/shared/storage/app/guide` (`cloudops`, 0750 / 0640) |
| A temporary full-access MCP token ("coffee-pos setup (temporary)", 2 hours) for the platform administrator, used from the server itself (`127.0.0.1:8090/mcp`) to create and deploy the website below, then revoked; its file was deleted | `mcp_tokens` |
| Website `coffee-pos`: Laravel, PHP 8.3, user `co-coffee-pos`, public folder `public`, health `/up`, repository `git@github.com:AbdoHerO/POS_Cofe_Shop.git` (private) branch `main`, migrations on every deployment, no queue worker or scheduler (the app has no jobs); address `coffee-pos.abdocloud.com` (proxied DNS record and HTTPS made by CloudOps); database `co_coffee_pos`; `.env` for production (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://coffee-pos.abdocloud.com`, `SESSION_SECURE_COOKIE=true`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=log`) | `/srv/cloudops/apps/coffee-pos` |
| A read-only deploy key "CloudOps coffee-pos (panel.abdocloud.com)" on that repository | GitHub |
| Deployment #110 (release `20261122T161710Z`, commit `7a53393`): every step ok, migrations included, both health checks passed | `releases/20261122T161710Z` |
| The app's seeders, run as `co-coffee-pos`: `RolesAndPermissionsSeeder`, `SettingsSeeder`, `CatalogSeeder`, `TablesSeeder` (4 roles, 19 permissions, 5 categories, 19 products, 12 tables). `UsersSeeder` was **not** run: its four demo accounts all have the password `password` | database `co_coffee_pos` |
| The 19 product photos of the seeded menu, from the owner's local project (where git ignores them) | `shared/storage/app/public/products` (`co-coffee-pos`, 0750 / 0640) |
| The administrator `admin@abdocloud.com` (role Admin, every permission). Its password went to the owner only and is recorded nowhere | table `users` |

**Not done:** the owner's local development database (XAMPP `bean_brew_cafe`, last changed
2026-04-28, test orders) was not copied; the server starts with the seeded menu and no orders.

**Checks:**
- through Cloudflare: `/up` 200, `/` → `/login`, HTTP → HTTPS, a product photo served;
- signed in as the administrator: the dashboard, POS, orders, kitchen board, products (19 photos),
  product creation and import, categories, modifier groups, customers, tables, users, roles,
  inventory, reports, settings and profile all answer 200; the app's `laravel.log` stays empty;
- `POST /mcp` without a token: 401 (also after the temporary token was revoked).

**Undo:**
- Delete `coffee-pos` in its Settings (with its database); remove the deploy key in the repository's
  settings.
- Delete `/srv/cloudops/panel/shared/storage/app/guide`.
- Reinstall the panel tarball of commit `444211c` (release `20261010T224559Z`) only after revoking
  every MCP token; the `mcp_tokens` table then stays, unused.

## Coffee POS receipt printing, and MCP at https://mcp.abdocloud.com outside Cloudflare Access · panel release 20261122T212612Z (2026-11-22, evening)

At the owner's request (2026-11-22): publish the owner's Coffee POS update, then let AI agents use
MCP with the token alone, without Cloudflare Access or a second factor (decision D-31). Server
identity checked before every write.

| Change | Where |
|---|---|
| A temporary full-access MCP token (2 hours) for the platform administrator, used from the server itself, then revoked (twice: once per task) | `mcp_tokens` |
| `coffee-pos` environment: `POS_PRINTER_AGENT_TOKEN` (a new 56-character secret, also written to the owner's git-ignored `windows-printer/config.json`; recorded nowhere else) and `POS_PRINTER_ENABLED=true` | `/srv/cloudops/apps/coffee-pos/shared/.env` |
| Deployment #111 (release `20261122T211309Z`, commit `f4ee3ac`, "Add hosted print jobs and Windows receipt agent"): every step ok; the migration created the table `print_jobs` | `coffee-pos` |
| DNS record `mcp.abdocloud.com`, A, proxied, made by CloudOps on the managed domain (`domains_record_set`); no other record changed | Cloudflare, zone `abdocloud.com` |
| Panel release `20261122T212612Z` (commit `7c3509e`, tarball SHA-256 `28a752c27b1a80a5de8f2f77fd28723eb7a01496a6a87bef29622b8845cdfc63`), installed with `install-panel.sh --apply --tarball --sha256 --mcp-hostname mcp.abdocloud.com`: `CLOUDOPS_MCP_HOSTNAME=mcp.abdocloud.com` and the site `_panel-mcp.conf` (only `/mcp`, only Cloudflare's addresses, certificate `zone-abdocloud.com`). The panel's own site, Cloudflare Access and the second factor are unchanged | `/srv/cloudops/panel`, `/etc/cloudops/nginx/sites/_panel-mcp.conf` |

**Checks:**
- Coffee POS through Cloudflare: `/up` and `/login` 200, a product photo served; the printer API
  refuses a missing or wrong `X-Printer-Token` (401) and answers 204 (no job waiting) with the real
  one; the Laravel log is empty.
- The installer's verification, all ok, including the MCP site (only `/mcp`, HTTP → HTTPS, a
  client that is not Cloudflare refused 403, the managed certificate).
- From the internet through Cloudflare: `POST https://mcp.abdocloud.com/mcp` without a token → the
  panel's 401 (no Access login), `/`, `/login` and `/mcp/../settings/mcp` → 404;
  `https://panel.abdocloud.com/login` still → the Cloudflare Access login.
- A full MCP session through Cloudflare with the token alone: `initialize`, 116 tools,
  `cloudops_whoami`, `websites_show coffee-pos`.

**Undo:**
- MCP back to the panel's address: `install-panel.sh --apply … --mcp-hostname none` (removes the
  setting and the site); delete the `mcp.abdocloud.com` record on the domain's page.
- Printing off: set `POS_PRINTER_ENABLED=false` on the website's Environment page; revert to release
  `20261122T161710Z` on its Deployments page (the `print_jobs` table stays).
