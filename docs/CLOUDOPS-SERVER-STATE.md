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
