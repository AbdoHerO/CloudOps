# Host bootstrap — review package

| | |
|---|---|
| **Script** | [`scripts/bootstrap-host.sh`](../scripts/bootstrap-host.sh), version 1.0.0 |
| **Decision** | D-19, phased hybrid (approved 2026-10-08): the owner reviews and runs it manually; the CloudOps agent never installs packages; CloudForge is not modified |
| **Revision** | 2026-10-08, second approval: **Node.js 24** (was 22); MySQL `root` on `auth_socket` and stopping the distro `php8.3-fpm` **approved** |
| **Target** | `always-free-arm` (51.170.131.166), Ubuntu 24.04 ARM64, 2 OCPU, 12 GB, 191 GB free |
| **Status** | **EXECUTED and VERIFIED ON VPS, 2026-10-08**: dry run clean, `--apply` exit 0, `--verify` 30 ok / 0 FAIL. Record: `CLOUDOPS-SERVER-STATE.md`, Phase 1 |

This document answers the ten questions the approval asks before any change to the VPS (§1–§10),
then gives the run procedure and the rollback for each step.

## 0. What the bootstrap never changes

| Never changed | How the script guarantees it |
|---|---|
| **`/etc/nginx`** (CloudForge-owned) | No step writes there, and no Nginx package is installed or upgraded: the plan guard aborts **before any install** if apt would touch an `nginx*` package. Every file and symlink under `/etc/nginx` is hashed before and after; any difference fails the run |
| **Firewall rules** | The only firewall commands in the script are read-only listings: `nft -s list ruleset` (or `iptables-save` where nft is absent). No `ufw`, no `firewall-cmd`, no rule added or removed. The ruleset is compared before and after; any difference fails the run |
| **Port 443** | Nothing is configured to listen on it and no rule opens it. Checked in preflight, in verification, and in the before/after comparison |
| **CloudOps application paths** | `/srv/cloudops`, `/etc/cloudops`, `/var/lib/cloudops`, `/var/log/cloudops`, `/run/cloudops`, `/etc/nginx/conf.d/zz-cloudops.conf` and the `cloudops`/`co-*` users are never created. Their absence is recorded before and after; any appearance fails the run |
| **Application data** | None exists on this server, and the script creates none: no database, no database user, no application directory. MySQL is installed empty (its system schemas only). The only thing the script deletes is its own temporary directory; files it manages are replaced atomically and any previous version is kept in the run directory; the plan guard aborts if apt would remove a package |

---

## 1. The script

Three modes, all of which require root and refuse to run from stdin (apt and dpkg can read stdin):

| Mode | Changes the server? | What it does |
|---|---|---|
| `--dry-run` | **No** | Preflight, current state, the exact plan: `apt-get -s` simulation, NodeSource key fingerprint and arm64 index check, Composer installer signature check. Writes only to a private temporary directory removed on exit |
| `--apply` | **Yes** | Preflight (aborts on any failure before changing anything), snapshot, the steps below, verification, snapshot, before/after comparison |
| `--verify` | No | Read-only verification of the end state. Re-runnable at any time |

The script prints its own SHA-256 in its header. **The hash printed on the server must equal the
hash of the reviewed commit** (`sha256sum scripts/bootstrap-host.sh`).

`--apply` steps, in order. Each is idempotent: a re-run skips what is already done.

| # | Step | Writes |
|---|---|---|
| 0 | Preflight (read-only) | — |
| 1 | Snapshot "before" | run directory |
| 2 | Swap file, fstab entry, swappiness | `/swapfile`, `/etc/fstab`, sysctl drop-in |
| 3 | NodeSource repository (key verified first) | three apt files |
| 4 | `apt-get update` | apt lists |
| 5 | Version gates: PHP 8.3.x, MySQL 8.0.x, nodejs 24.x from NodeSource | — (aborts before install if any fails) |
| 6 | Simulate the install, refuse forbidden changes, then install | packages |
| 7 | Stop and disable the distro `php8.3-fpm.service` | systemd state |
| 8 | Composer, installer run as `nobody` | `/usr/local/bin/composer` |
| 9 | Verification | — |
| 10 | Snapshot "after" and comparison | run directory |

## 2. Exact packages it installs

From the read-only `apt-get -s install --no-install-recommends` run on the server (non-root,
nothing written), done twice on 2026-10-08 with identical results. `nodejs` cannot be simulated
before its repository exists, so it comes from NodeSource's arm64 index; all its dependencies
(`libc6`, `libgcc-s1`, `libstdc++6`, `python3`, `ca-certificates`) are already installed, so it adds
no other package. `--apply` refreshes the package lists first, so **patch versions may be newer**;
the version gates guarantee the series.

**Requested** (`--no-install-recommends`, so nothing is pulled in by Recommends):

| Group | Packages |
|---|---|
| Base | `ca-certificates` `curl` `gnupg` `openssl` `git` *(already installed)*, `unzip` |
| PHP 8.3 | `php8.3-cli` `php8.3-fpm` `php8.3-common` `php8.3-opcache` `php8.3-readline` `php8.3-curl` `php8.3-mbstring` `php8.3-xml` `php8.3-mysql` `php8.3-zip` `php8.3-bcmath` `php8.3-intl` `php8.3-gd` |
| MySQL | `mysql-server` |
| Node.js | `nodejs` (NodeSource; bundles npm) |

**Resulting plan: 26 new packages, 1 upgraded, 0 removed.**

| Source | Package | Version |
|---|---|---|
| Ubuntu | `unzip` | 6.0-28ubuntu4.1 |
| Ubuntu | `php-common` | 2:93ubuntu2 |
| Ubuntu | `php8.3-common` `php8.3-cli` `php8.3-fpm` `php8.3-opcache` `php8.3-readline` `php8.3-curl` `php8.3-mbstring` `php8.3-xml` `php8.3-mysql` `php8.3-zip` `php8.3-bcmath` `php8.3-intl` `php8.3-gd` | 8.3.6-0ubuntu0.24.04.11 |
| Ubuntu | `mysql-server` `mysql-server-8.0` `mysql-server-core-8.0` `mysql-client-8.0` `mysql-client-core-8.0` | 8.0.46-0ubuntu0.24.04.4 |
| Ubuntu | `mysql-common` | 5.8+1.1.0build1 |
| Ubuntu | `libevent-pthreads-2.1-7t64` | 2.1.12-stable-9ubuntu2.2 |
| Ubuntu | `libmecab2` | 0.996-14ubuntu4 |
| Ubuntu | `libprotobuf-lite32t64` | 3.21.12-8.2ubuntu0.3 |
| Ubuntu | `libzip4t64` | 1.7.3-1.1ubuntu2 |
| NodeSource | `nodejs` | 24.21.0-1nodesource1 (newest 24.x for arm64; bundles npm) |
| **Upgraded** | `libevent-core-2.1-7t64` | 2.1.12-stable-9ubuntu2.1 → **9ubuntu2.2** (security update; required by `libevent-pthreads` at the same version) |

Skipped Recommends: `libhtml-template-perl`, `mecab-ipadic-utf8` (Japanese full-text parser).

Why these PHP extensions: Laravel's documented requirements (ctype, curl, DOM, fileinfo, filter,
hash, mbstring, OpenSSL, PCRE, PDO, session, tokenizer, XML) plus the MySQL driver. `bcmath`,
`intl`, `zip` and `gd` are not strictly required by the framework but are needed by most
Laravel applications and their packages. `opcache` is for production performance; `pcntl` (built
into the CLI) lets queue workers finish their job on `SIGTERM`. The verification step checks every
one of them is loaded, separately for the CLI and for FPM.

**The plan guard aborts the install, before anything is installed, if the simulation shows** any
package removal, any Nginx package change, a PHP package other than `php-common`/`php8.3-*`, a
`nodejs` not from NodeSource, or any of: Docker, docker.io, Docker Compose, containerd, Podman,
Jenkins, PostgreSQL, Apache, MariaDB, NodeSource's `nsolid`.

## 3. Exact repositories it adds

**One.** Nothing else; no PPA, no third-party PHP or MySQL source.

| | |
|---|---|
| Repository | `https://deb.nodesource.com/node_24.x` `nodistro` `main`, **arm64 only** |
| Signing key | `/etc/apt/keyrings/nodesource.gpg`, accepted only if it is exactly one key with fingerprint **`6F71 F525 2828 41EE DAF8 51B4 2F59 B5F9 9B1B E0B4`** ("NSolid &lt;nsolid-gpg@nodesource.com&gt;") |
| Source file | `/etc/apt/sources.list.d/nodesource.sources` (deb822, `Signed-By` the key above) |
| Pin | `/etc/apt/preferences.d/nodesource-cloudops`: `nodejs` from NodeSource at priority 600; **every other NodeSource package at −1 (never installable)** |

NodeSource's `curl … | bash` setup script is **not** used: the script writes these three files
itself, so nothing downloaded is executed as root.

Verified on 2026-10-08: the `node_24.x` `InRelease` carries a good signature from that same key;
its `Release` lists `arm64`; its arm64 index contains `nodejs` up to 24.21.0. The dry run
re-checks the key, the architecture and the newest version on the server.

Why 24: Node.js 22 reaches end-of-life on 2027-04-30; Node.js 24 is supported until 2028-04-30
(Node.js release schedule). Owner decision, 2026-10-08.

## 4. Services

| Service | Action |
|---|---|
| `mysql.service` | **Enabled and started** — by the `mysql-server-8.0` package itself |
| `php8.3-fpm.service` | Enabled and started by its package, then **stopped and disabled by the script** (approved 2026-10-08). CloudOps runs its own PHP-FPM masters (D-05); the distro master is not the CloudOps runtime and nothing on this server uses it. **Not masked**: masking can make the package's maintainer script fail during unattended upgrades. `--verify` (and later the agent's prerequisites check) report it if it is ever running again. Whether a future `php8.3-fpm` security upgrade would re-start a disabled unit was **not verified** in its maintainer script |
| `phpsessionclean.timer` | Enabled by `php-common` (removes expired sessions from PHP's default session directory). Harmless; left as is |
| AppArmor | `mysql-server-8.0` loads its `usr.sbin.mysqld` profile in enforce mode |
| **Everything else** | Not enabled, disabled, started, stopped or restarted. During apt, `needrestart` is set to list-only (`NEEDRESTART_MODE=l`, `NEEDRESTART_SUSPEND=1`); the end of the run lists services using upgraded libraries **without restarting them**. Nginx and sshd are never touched. **No reboot** |

## 5. Ports

| Port | Before | After |
|---|---|---|
| 22/tcp (sshd) | 0.0.0.0, [::] | unchanged |
| 80/tcp (nginx, CloudForge) | 0.0.0.0, [::] | unchanged |
| 111 tcp/udp (rpcbind) | 0.0.0.0, [::] | unchanged (rejected by the host firewall; optional hardening) |
| 53 (systemd-resolved) | loopback | unchanged |
| **3306/tcp (MySQL)** | — | **127.0.0.1 only** (Ubuntu default) |
| **33060/tcp (MySQL X Protocol)** | — | **127.0.0.1 only** (Ubuntu default) |
| **443** | closed | **closed** — nothing listens, no rule added |

MySQL's configuration is **not edited**: Ubuntu's defaults already bind both MySQL ports to
127.0.0.1. The verification step checks the real listening addresses and fails on anything that
is not loopback; the before/after comparison fails on any new non-loopback listener.

## 6. Files and directories it creates

**Written by the script:**

| Path | Owner / mode | Content |
|---|---|---|
| `/swapfile` | root:root 0600 | 4 GiB swap |
| `/etc/fstab` | (existing) | **two lines appended**: a comment and `/swapfile none swap sw 0 0`. The previous file is copied into the run directory |
| `/etc/sysctl.d/99-cloudops-bootstrap.conf` | root:root 0644 | `vm.swappiness = 10` |
| `/etc/apt/keyrings/nodesource.gpg` | root:root 0644 | NodeSource key (binary keyring) |
| `/etc/apt/sources.list.d/nodesource.sources` | root:root 0644 | the repository (§3) |
| `/etc/apt/preferences.d/nodesource-cloudops` | root:root 0644 | the pin (§3) |
| `/usr/local/bin/composer` | root:root 0755 | Composer 2 |
| `/var/log/cloudops-bootstrap/<UTC timestamp>/` | root:root 0700 | `bootstrap.log`, `before/` and `after/` snapshots (packages, listeners, enabled units, apt configuration hashes, `/etc/nginx` hashes, firewall ruleset, users, groups, swap, fstab), copies of any file it replaced |
| `/run/lock/cloudops-bootstrap.lock` | root | concurrency lock (tmpfs, gone at reboot) |
| `/tmp/cloudops-bootstrap.XXXXXX/` | root 0711 | temporary; **removed on exit**, also on failure |

**Created by the packages** (not by the script): `/etc/php/8.3/`, `/var/lib/php/sessions`,
`/etc/mysql/` (including `debian.cnf`), `/var/lib/mysql/`, `/var/log/mysql/`, `/run/mysqld/`,
`/usr/bin/node`, `/usr/lib/node_modules/npm`, the system user and group `mysql`.

**Not created** (each belongs to a later, separately approved phase): `/srv/cloudops`,
`/etc/cloudops`, `/var/lib/cloudops`, `/var/log/cloudops`, `/run/cloudops`,
`/etc/nginx/conf.d/zz-cloudops.conf`, the `cloudops` and `co-*` Linux users, any PHP-FPM pool,
Nginx site, database or database user, the agent, the panel. The before/after comparison fails if
any of them appears.

## 7. Firewall changes

**None.** No rule is added or removed, nothing is opened, and **port 443 stays closed** (approved
decisions §10: it is opened through CloudForge at Phase 8). The stateless nftables ruleset
(`nft -s list ruleset`) is captured before and after, and the run **fails** if they differ.

## 8. Secrets it generates

**The script generates, reads and prints no secret.**

| | |
|---|---|
| MySQL `root` | Keeps Ubuntu's default **`auth_socket`** login: only the OS root user can log in as MySQL root, and **no root password exists** — none is generated or stored. **Approved 2026-10-08** (conflict C-4) |
| `debian-sys-maint` | **Created by the `mysql-server-8.0` package itself**, not by the script: a full-privilege account (`GRANT ALL ON *.* WITH GRANT OPTION`) whose 16-character password is generated with Perl's non-cryptographic `rand()` and written to `/etc/mysql/debian.cnf` (root:root 0600). The script checks that file's owner and mode and never reads it. **Approved: switched to `auth_socket` in Phase 9** — not by this script |
| `cloudops_admin` | **Not created by this script.** Created by CloudOps in Phase 9, with `auth_socket` (approved 2026-10-08) |
| Output | No `set -x`. apt, dpkg and installer output carry no secrets. Verification lists MySQL account **names** only |

## 9. Failure handling and rollback

**How it fails:**

| Situation | Behaviour |
|---|---|
| Any preflight check fails | Stops before the first change: "Nothing was changed" |
| NodeSource key fingerprint differs | Stops; nothing added |
| A version gate fails (e.g. apt would pick Ubuntu's Node 18) | Stops **before installing any package** |
| The simulated plan contains a forbidden change | Stops **before installing any package** |
| Composer installer SHA-384 differs from the published signature | Stops; the installer is never run |
| A command fails mid-step | `set -Eeuo pipefail` + an `ERR` trap: prints the step, line and command, stops; the host stays in the state reached; the run directory holds the log and the "before" snapshot |
| Interrupted dpkg | Next preflight fails on `dpkg --audit`; run `sudo dpkg --configure -a`, then `--apply` again |
| Verification fails after install | Exit status 1, with each failed check listed |
| Two runs at once | The second stops on the lock |

**Re-running** `--apply` after fixing a cause resumes safely: every step checks first.

**Rollback, per step** (commands for the owner; nothing does this automatically):

| Step | Undo |
|---|---|
| Swap | `sudo swapoff /swapfile && sudo rm /swapfile`; remove the two `/etc/fstab` lines (or restore `fstab.previous` from the run directory); `sudo rm /etc/sysctl.d/99-cloudops-bootstrap.conf && sudo sysctl -w vm.swappiness=60` |
| NodeSource repository | `sudo rm /etc/apt/sources.list.d/nodesource.sources /etc/apt/preferences.d/nodesource-cloudops /etc/apt/keyrings/nodesource.gpg && sudo apt-get update` |
| Packages | `sudo apt-get purge 'php8.3-*' php-common 'mysql-server*' 'mysql-client*' mysql-common nodejs unzip && sudo apt-get autoremove --purge`. **Only while no database holds data**: purging MySQL deletes `/var/lib/mysql`. The `libevent-core` security update is not reverted |
| Distro PHP-FPM | `sudo systemctl enable --now php8.3-fpm` (only if ever wanted) |
| Composer | `sudo rm /usr/local/bin/composer` |
| Reports | `sudo rm -r /var/log/cloudops-bootstrap` |

**Whole-server rollback:** until Phase 12 the server holds nothing of value, so the cleanest full
rollback is to replace it from CloudForge (its stack provisioned in 38 s) and have CloudForge
reinstall Nginx and reopen port 80. From Phase 12 on, that is no longer acceptable.

## 10. Dry-run and verification procedure

1. **Review** this document and the script at the reviewed commit; note its SHA-256.
2. **Copy** the script into a private directory on the server; confirm the hash there.
3. **Dry run** (changes nothing). It must end with `no blocking problem found`, and its package list
   must match §2 apart from newer patch versions.
4. **Approve** the apply explicitly.
5. **Apply.** It ends with the verification and the "What this run changed" comparison.
6. **Verify** again on its own (`--verify`), now and whenever wanted.
7. Optionally copy the run directory back for the record. **Never commit it** (`.gitignore`:
   `cloudops-bootstrap-*/`): it describes the real server.

The exact commands are in §11.

---

## 11. Commands

From PowerShell on the owner's machine, in `E:\CloudOps`:

```powershell
$Key  = "C:\Users\abder\AppData\Roaming\@cloudforge\desktop\runtime-keys\3c5e0943-e278-4f02-9979-99102df5a86d\ouhnanabil6-7e4bdca6-da64-4c26-9789-b691de33a3b4"
$VPS  = "ubuntu@51.170.131.166"

# 1. Hash of the reviewed script
(Get-FileHash .\scripts\bootstrap-host.sh -Algorithm SHA256).Hash.ToLower()

# 2. Copy it to a private directory and compare the hash
ssh -i $Key $VPS 'install -d -m 700 ~/cloudops-bootstrap'
scp -i $Key .\scripts\bootstrap-host.sh "${VPS}:cloudops-bootstrap/bootstrap-host.sh"
ssh -i $Key $VPS 'sha256sum ~/cloudops-bootstrap/bootstrap-host.sh'

# 3. Dry run: changes nothing
ssh -t -i $Key $VPS 'sudo bash ~/cloudops-bootstrap/bootstrap-host.sh --dry-run'

# 4-5. ONLY after explicit approval of the dry-run output
ssh -t -i $Key $VPS 'sudo bash ~/cloudops-bootstrap/bootstrap-host.sh --apply'

# 6. Verify (read-only; re-runnable)
ssh -t -i $Key $VPS 'sudo bash ~/cloudops-bootstrap/bootstrap-host.sh --verify'
```

Afterwards the copied script can be removed: `ssh -i $Key $VPS 'rm -r ~/cloudops-bootstrap'`.

## 12. After the bootstrap

- `unattended-upgrades` (already active) now also patches PHP and MySQL. A MySQL security update
  restarts `mysql.service`: a short database interruption, acceptable until applications exist and
  worth a deliberate decision before Phase 12.
- Nothing else is installed or started. The agent (Phase 4), the panel (Phase 5), the Nginx include
  (Phase 6) and port 443 (Phase 8) each wait for their own approval.
- If D-19 is later promoted to a CloudForge Ansible profile (F1), it must reproduce this script
  exactly, **including** disabling the distro `php8.3-fpm.service` and keeping MySQL `root` on
  `auth_socket`.
