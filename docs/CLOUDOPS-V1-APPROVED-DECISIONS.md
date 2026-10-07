# CloudOps V1 — Approved decisions

| | |
|---|---|
| **Approved by** | The owner, **2026-10-08**, in two steps: the architecture and V1 decisions after reviewing `CLOUDOPS-V1-ROADMAP.md` (§A), then the follow-up decisions on the conflicts and facts found while importing them (§A2) |
| **Precedence** | Where this record conflicts with `docs/01`–`05`, **this record wins**. After the second approval, conflicts C-1 to C-6 are resolved and the documents were updated to match (§C) |
| **Scope of the approval** | Architecture and decisions. Implementation authorised: **Phase 0 and Phase 2 preparation only** (repository, documentation, CI, the bootstrap script). **No change to the VPS** without a separate, explicit approval; the bootstrap is not executed until its `--dry-run` is approved |

---

## A. Approved — architecture and V1 decisions

| § | Topic | Approved | ID |
|---|---|---|---|
| 1 | **Architecture** | CloudOps is a **separate repository and application** from CloudForge. Panel in **Laravel**, agent in **Go**. They talk over a **local Unix socket**. The agent runs as **root**, the panel **unprivileged**. The agent exposes only an **explicit, finite, versioned, allowlisted** operation catalogue, **never installs OS packages**, and **never** offers arbitrary shell or root command execution | D-22, D-13, D-03 |
| 1 | **Ownership** | **CloudForge** (infrastructure control plane): VPS lifecycle, Oracle infrastructure, cloud and network resources, host firewall, infrastructure-level Nginx, infrastructure Ansible, Docker, Jenkins, its credentials and managed resources. **CloudOps** (hosting control plane): PHP applications, per-application Linux users, application directories, PHP-FPM pools, application Nginx sites, hostnames, certificates, databases and users, deployments, releases/current/rollback, Composer and npm execution, workers, cron, application logs, backups. **No overlapping ownership** | D-16 |
| 2 | **Host runtime installation** | **Phased hybrid.** V1: a versioned bootstrap script in this repository (`scripts/bootstrap-host.sh`) installs the host runtime; the owner reviews it and runs it manually over SSH. The agent does not install packages. **CloudForge is not modified for V1.** V1.x: once proven, it may be promoted to a CloudForge Ansible profile (F1) | D-19 |
| 3 | **PHP** | PHP **8.3 from Ubuntu's official repositories**, CLI + FPM + the Laravel extensions. **V1 supports 8.3 only, but is designed for several versions from the start**: application records carry `php_version`; PHP-FPM pool and socket paths are **version-aware**. **No third-party repositories or PPAs in V1.** CloudOps owns the application PHP-FPM configuration and pools; the distro `php8.3-fpm` master is **not** the CloudOps application runtime (D-05 applies), and the implementation says so explicitly | D-05 |
| 4 | **Database** | **MySQL 8.0.x** from Ubuntu's repositories (8.0.46 verified). Local use only, never exposed publicly. Application databases are CloudOps-owned. **MySQL `root` is never used for application operations**; CloudOps eventually uses a restricted administrative account scoped to its namespace. Credentials stored securely; passwords never in logs. **MariaDB is not required** | D-11 |
| 5 | **Node** | ~~Node.js 22~~ **Node.js 24 LTS** (amended by §A2-1), global, from NodeSource, **after verifying arm64 support**. Build-time only. Application model carries a **nullable `node_version`**. **Never Node 18** | — |
| 6 | **Composer** | Global, `/usr/local/bin/composer`, from the **official installer**. **Always executed as the application's Linux user, never root**, with a per-application `COMPOSER_HOME` inside the application's controlled area | — |
| 7 | **Swap** | Created before any Composer/npm build. Conservative size for 12 GB. Exact configuration documented in the bootstrap script | — |
| 8 | **Never installed** | Docker, Docker Compose, Jenkins, Dockhand, Portainer, PostgreSQL. **The absence of Docker is a security property and must be preserved** | — |
| 9 | **Nginx** | Native Nginx is already installed by CloudForge and port 80 is open through CloudForge. **Do not reinstall Nginx or replace CloudForge's base configuration.** CloudForge owns `/etc/nginx`. CloudOps sites live in `/etc/cloudops/nginx/sites/`, loaded by a **single** include `/etc/nginx/conf.d/zz-cloudops.conf`, installed only at its phase and after explicit review | D-17, D-14 |
| 10 | **Port 443** | **Closed until the first real TLS hostname exists.** At Phase 8 it is opened **through CloudForge**, never manually over SSH; the rule stays CloudForge-owned. If CloudForge's "Open required ports" cannot create it correctly and a CloudForge code change is needed (the Origin CA gap, F6), **stop and ask** — do not patch CloudForge silently | — |
| 11 | **Certificates** | CloudOps owns certificates for CloudOps hostnames. Default: **Cloudflare Origin CA** for proxied hostnames; fallback: **native Let's Encrypt / certbot** for DNS-only hostnames. Certificate exists **before** a proxied hostname goes live (zones are Full (strict)). Private keys generated and stored on the server, never logged. A **narrow Cloudflare token dedicated to CloudOps**; CloudForge's broad Cloudflare credentials are never deployed into CloudOps. **SSL is Phase 8; not implemented yet** | D-10, D-21 |
| 12 | **Panel access** | **Cloudflare Access** in front of the panel: Internet → Cloudflare → Cloudflare Access → panel. The panel's own authentication and authorization still apply behind it. **No public panel yet** | D-26 |
| 13 | **Panel database** | **MySQL on the same VPS**, logically and by credentials separate from every application database. Laravel never uses MySQL `root` | D-27 |
| 14 | **Backups** | **Off-server.** The only copy never lives on the VPS. Destination and encryption key decided later; for now, **design the backup interface only** — no upload, no production backup credentials. **A tested restore is mandatory before the first real production application** | D-23 |
| 15 | **Milestones** | **M1 — "The boundary holds"**: agent compiled for linux/arm64, running as root under systemd, Unix socket with peer-credential authorization, an unprivileged local client may call **only** the read-only prerequisites operation, secrets-free manifest, unauthorized users refused, every CloudForge-denied path or operation refused, refusals audited, **no privileged mutation**. M1 excludes provisioning, databases, Nginx sites, deployment, certificates, 443, shell, apt, Docker, Jenkins. **M2**: panel ↔ agent authenticated communication + one allowlisted privileged operation. **M3**: a throwaway Laravel application with proven deployment and automatic rollback | — |
| 16 | **Phase order** | 0 decisions · 1 host bootstrap · 2 repository, skeleton, CI · 3 contracts, catalogue, deny list, schemas, data model · 4 agent (M1 only) · 5 panel ↔ agent · 6 application provisioning · 7 Laravel deployment + rollback · 8 domains, SSL, 443 · 9 database management · 10 workers, cron · 11 logs, monitoring, backups, restore · 12 first real Laravel application · 13 production hardening. **No skipping ahead** | — |
| 18 | **Safety rule** | Before any change to the VPS: stop and present the final bootstrap script, its packages, repositories, services, ports, files, firewall changes, secrets, failure handling and a dry-run procedure (`BOOTSTRAP.md`). Execution needs explicit approval | — |
| 19 | **Independence** | CloudOps keeps working when CloudForge is closed, offline or unavailable. CloudForge is needed only for infrastructure-level operations | D-18 |
| 20 | **No silent decisions** | Any conflict with existing documents or code, or any decision that turns out impossible, is reported with the alternatives and a recommendation, and waits for approval | — |

## A2. Approved — follow-up decisions (2026-10-08)

| # | Decision | Resolves | Where it is applied |
|---|---|---|---|
| 1 | **Node.js 24** instead of 22 | Fact D.1 | `scripts/bootstrap-host.sh` (`NODE_MAJOR="24"`), `BOOTSTRAP.md`, `04-roadmap.md`, `05` §9 |
| 2 | MySQL `root` uses **`auth_socket`**; no MySQL root password is generated or stored | C-4 | The bootstrap (Ubuntu default kept, verified), `02` §9, `BOOTSTRAP.md` §8 |
| 3 | The bootstrap **stops and disables** the distro `php8.3-fpm` service; CloudOps manages its own PHP-FPM runtime and pools | C-6 | The bootstrap, `BOOTSTRAP.md` §4, F1 in `04` and `05` |
| 4 | **`04-roadmap.md` rewritten** to the approved phase order | C-1 | `04-roadmap.md`, `CLAUDE.md` |
| 5 | PHP-FPM sockets: **`/run/cloudops/php/<ver>/<slug>.sock`** | C-2 | `02` §5 and §6, `04` Phases 3 and 6 |
| 6 | **`cloudops_admin` is created only in Phase 9, with `auth_socket`**; never by the bootstrap | C-3 | `02` §9 and §12, `05` §6, §7.3 and §9, `04` Phase 9 |
| 7 | The V1 agent supports **Ubuntu 24.04 only** | C-5 | `02` §6 and D-20, `05` §7.3, `04` Phase 3 and "After V1" |
| 8 | **`debian-sys-maint` is switched to `auth_socket` in Phase 9** | Fact D.2 | `02` §9, `04` Phase 9, `BOOTSTRAP.md` §8 |

## B. Not decided by these approvals

| ID | Item | State |
|---|---|---|
| D-15 | Base directory `/srv/cloudops/` | `/srv` verified empty (baseline); not explicitly approved |
| D-02, D-08, D-09, D-12 | Reverse-proxy scope, systemd workers, no FPM reload on deploy, server-level secrets only in agent config | Unchanged from `02-architecture.md` |
| F1–F6 | CloudForge changes | **None approved.** F6 (Origin CA install path does not open 80/443) needs approval before any CloudForge code change (§A-10) |
| — | Items the approved phases do not schedule in V1 | Listed under "After V1" in `04-roadmap.md`, among them the browser database client and the file manager, which `01-overview-and-scope.md` had described as V1 capabilities |

---

## C. Conflicts found while importing

Found on 2026-10-08 while bringing the approved decisions into this repository.

| # | Conflict | Was | Resolution |
|---|---|---|---|
| **C-1** | Phase order and first milestone | `04-roadmap.md`: Phases 0–17, Milestone 1 = "first application live", Phase 1 = panel foundation | **Resolved (§A2-4).** `04-roadmap.md` rewritten to Phases 0–13 with M1–M3; its definition of done and exit criteria were kept and folded into the new phases |
| **C-2** | PHP-FPM socket path not version-aware | `/run/cloudops/php/<slug>.sock` | **Resolved (§A2-5).** `/run/cloudops/php/<ver>/<slug>.sock`; both pools of an application can exist while it changes version |
| **C-3** | Who creates `cloudops_admin` | `05` §7.3 listed it as a host prerequisite; §9 had the hosting-stack step create it; old F1 put it in a CloudForge profile | **Resolved (§A2-6).** Created by CloudOps in Phase 9 with `auth_socket`; it is no longer a host prerequisite and has no password |
| **C-4** | MySQL `root` authentication | The roadmap said "a generated root password" | **Resolved (§A2-2).** `auth_socket`; no root password exists |
| **C-5** | OS families | `02` §6, D-20 and old Phase 2: Debian/Ubuntu **and** RHEL-family with SELinux | **Resolved (§A2-7).** Ubuntu 24.04 only in V1; the rest after V1 |
| **C-6** | The distro PHP-FPM service | `05` §6: distro `php-fpm` services "are left alone" (a rule for the CloudOps agent) | **Resolved (§A2-3).** The bootstrap, as infrastructure layer, stops and disables it; the agent still never touches it |
| C-7 | `CLAUDE.md` hard rule 8 lists OS packages as CloudForge-owned | — | Recorded as the approved D-19 exception in `CLAUDE.md` |
| C-8 | Panel database | `02` D-13 leaned to SQLite | Decided by the owner (§A-13). The trade-off it names (a MySQL outage takes the panel down with the applications) is worth remembering for monitoring |
| C-9 | `03-infrastructure-audit.md` is an unfilled template | — | The CloudOps server's audit is `CLOUDOPS-SERVER-BASELINE.md`; a pointer was added to `03` |

## D. Facts discovered while preparing the bootstrap

| # | Fact | Consequence |
|---|---|---|
| D.1 | Node.js 22 has been in maintenance since 2025-10-21 and reaches end-of-life on **2027-04-30**. Node.js 24 is Active LTS until 2026-10-20, then supported until **2028-04-30**. Node.js 26 becomes LTS on 2026-10-28 (end-of-life 2029-04-30). Source: the Node.js release schedule (`nodejs/Release`, `schedule.json`), checked 2026-10-08 | **Decided: Node.js 24 (§A2-1).** NodeSource's `node_24.x` repository is signed by the same pinned key (good signature verified on its `InRelease`), lists arm64, and offers `nodejs` 24.21.0 for arm64; every dependency of that package is already installed on the server |
| D.2 | The `mysql-server-8.0` package creates **`'debian-sys-maint'@'localhost'`** with `GRANT ALL ON *.* WITH GRANT OPTION` and a 16-character password generated with Perl's non-cryptographic `rand()`, stored in `/etc/mysql/debian.cnf` (root:root 0600). Verified in the package's `postinst` | **Decided: switched to `auth_socket` in Phase 9 (§A2-8).** The bootstrap does not create, read or print this password |
| D.3 | `apt-get -s` on the server (non-root, nothing written), run twice on 2026-10-08 with identical results: **25 new packages from Ubuntu + `nodejs` from NodeSource = 26 new; 1 upgraded dependency** (`libevent-core-2.1-7t64`, a security update); nothing removed; no Nginx package touched | Listed in `BOOTSTRAP.md` §2 |
| D.4 | `certbot 2.9.0` is in Ubuntu's repositories | The Let's Encrypt fallback (§A-11) needs no Docker and no extra repository. Not installed now: SSL is Phase 8 |
