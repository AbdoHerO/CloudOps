# CloudOps V1 — Approved decisions

| | |
|---|---|
| **Approved by** | The owner, **2026-10-08**, after reviewing `CLOUDOPS-V1-ROADMAP.md` |
| **Precedence** | Where this record conflicts with `docs/01`–`05`, **this record wins**. The conflicts found so far are listed in §C and still need the owner's decision; none was resolved by rewriting those documents |
| **Scope of the approval** | Architecture and decisions. Implementation authorised: **Phase 0 and Phase 2 preparation only** (repository, documentation, CI, the bootstrap script). **No change to the VPS** without a separate, explicit approval |

---

## A. Approved

| § | Topic | Approved | ID |
|---|---|---|---|
| 1 | **Architecture** | CloudOps is a **separate repository and application** from CloudForge. Panel in **Laravel**, agent in **Go**. They talk over a **local Unix socket**. The agent runs as **root**, the panel **unprivileged**. The agent exposes only an **explicit, finite, versioned, allowlisted** operation catalogue, **never installs OS packages**, and **never** offers arbitrary shell or root command execution | D-22, D-13, D-03 |
| 1 | **Ownership** | **CloudForge** (infrastructure control plane): VPS lifecycle, Oracle infrastructure, cloud and network resources, host firewall, infrastructure-level Nginx, infrastructure Ansible, Docker, Jenkins, its credentials and managed resources. **CloudOps** (hosting control plane): PHP applications, per-application Linux users, application directories, PHP-FPM pools, application Nginx sites, hostnames, certificates, databases and users, deployments, releases/current/rollback, Composer and npm execution, workers, cron, application logs, backups. **No overlapping ownership** | D-16 |
| 2 | **Host runtime installation** | **Phased hybrid.** V1: a versioned bootstrap script in this repository (`scripts/bootstrap-host.sh`) installs the host runtime; the owner reviews it and runs it manually over SSH. The agent does not install packages. **CloudForge is not modified for V1.** V1.x: once proven, it may be promoted to a CloudForge Ansible profile (F1) | D-19 |
| 3 | **PHP** | PHP **8.3 from Ubuntu's official repositories**, CLI + FPM + the Laravel extensions. **V1 supports 8.3 only, but is designed for several versions from the start**: application records carry `php_version`; PHP-FPM pool and socket paths are **version-aware**. **No third-party repositories or PPAs in V1.** CloudOps owns the application PHP-FPM configuration and pools; the distro `php8.3-fpm` master is **not** the CloudOps application runtime (D-05 applies), and the implementation says so explicitly | D-05 |
| 4 | **Database** | **MySQL 8.0.x** from Ubuntu's repositories (8.0.46 verified). Local use only, never exposed publicly. Application databases are CloudOps-owned. **MySQL `root` is never used for application operations**; CloudOps eventually uses a restricted administrative account scoped to its namespace. Credentials stored securely; passwords never in logs. **MariaDB is not required** | D-11 |
| 5 | **Node** | **Node.js 22 LTS, global**, preferably from NodeSource, **after verifying arm64 support**. Build-time only. Application model carries a **nullable `node_version`**. **Never Node 18** | — |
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

## B. Not decided by this approval

| ID | Item | State |
|---|---|---|
| D-15 | Base directory `/srv/cloudops/` | `/srv` verified empty (baseline); not explicitly approved |
| D-20 | OS families the agent supports | See C-5 |
| D-02, D-08, D-09, D-12 | Reverse-proxy scope, systemd workers, no FPM reload on deploy, server-level secrets only in agent config | Unchanged from `02-architecture.md` |
| F1–F6 | CloudForge changes | **None approved.** F6 (Origin CA install path does not open 80/443) needs approval before any CloudForge code change (§A-10) |

---

## C. Conflicts found while importing — owner decision needed

Found on 2026-10-08 while bringing the approved decisions into this repository. **None blocks the
current step** (repository, CI, bootstrap script). Each blocks the phase named in its last column.
No architecture text in `docs/01`–`05` was rewritten to resolve them.

| # | Conflict | Approved (this record) | Existing document | Recommendation | Must be resolved before |
|---|---|---|---|---|---|
| **C-1** | **Phase order and first milestone** | Phases 0–13; M1 = "the boundary holds" (§A-15, §A-16) | `04-roadmap.md`: Phases 0–17, Milestone 1 = "first application live", Phase 1 = panel foundation. `CLAUDE.md` said to follow it | Rewrite `04-roadmap.md` to the approved order, keeping its definition of done and exit criteria, which are still good. **Done so far:** a banner on `04-roadmap.md` and the pointer in `CLAUDE.md` | Phase 3 |
| **C-2** | **PHP-FPM socket path is not version-aware** | Pool and socket paths must be version-aware (§A-3) | `02-architecture.md` §5 and §6: `/run/cloudops/php/<slug>.sock` | `/run/cloudops/php/<version>/<slug>.sock`, fixed in the Phase 3 contracts. It also removes a race when an application changes PHP version (both pools can exist during the switch) | Phase 3 |
| **C-3** | **Who creates `cloudops_admin`, and how it authenticates** | "CloudOps must eventually use a restricted administrative account" (§A-4) | `05-cloudforge-integration.md` §7.3 lists it as a host **prerequisite** and §9 has the hosting-stack step create it; `04-roadmap.md` F1 puts it in a CloudForge profile | **Created by CloudOps (Phase 9), not by the bootstrap**, with `auth_socket` mapped to the OS `root` user: the root agent connects without any password, so no MySQL admin secret exists anywhere. The bootstrap does **not** create it | Phase 4 (the M1 prerequisites check must know whether to expect it) |
| **C-4** | **MySQL `root` authentication** | Never used for applications (§A-4); nothing said about its own login | `CLOUDOPS-V1-ROADMAP.md` Phase 1 said "MySQL bound to localhost **with a generated root password**" | **Keep Ubuntu's default `auth_socket`** for `root@localhost`: only the OS root user can log in as MySQL root, and no root password exists to store, rotate or leak. The bootstrap implements this. *This deviates from the roadmap's wording, which I wrote — it is the one design change in the bootstrap* | Bootstrap approval |
| **C-5** | **OS families** | Target is Ubuntu 24.04 ARM64; silent on others | `02-architecture.md` §6 and D-20, `04-roadmap.md` Phase 2: the agent supports Debian/Ubuntu **and** RHEL-family with SELinux labelling | **V1 agent supports Ubuntu 24.04 only**; RHEL-family and SELinux later, behind the same interfaces. The CloudOps server is Ubuntu and the old Oracle Linux server is not a CloudOps target | Phase 3 |
| **C-6** | **The distro PHP-FPM service** | Not the CloudOps runtime (§A-3) | `05-cloudforge-integration.md` §6: "distro `php-fpm` services, if any, are left alone" — by CloudOps | Not a contradiction: the rule binds the CloudOps agent; the bootstrap is the infrastructure layer. The bootstrap **stops and disables** (does not mask) `php8.3-fpm.service`, since nothing on this server uses it. A future F1 profile must do the same | Bootstrap approval |
| **C-7** | **`CLAUDE.md` hard rule 8 lists OS packages as CloudForge-owned** | D-19: the owner-run bootstrap installs the V1 hosting stack (§A-2) | `CLAUDE.md`, `01-overview-and-scope.md` non-goals | Recorded as an approved exception in `CLAUDE.md`. The CloudOps product still never installs packages | — (recorded) |
| **C-8** | **Panel database** | MySQL on the same VPS (§A-13) | `02-architecture.md` D-13 leaned to SQLite "to keep the panel independent of the MySQL server it manages" | Decided by the owner; the trade-off it names is real (a MySQL outage takes the panel down with the applications) and is worth remembering for monitoring | — (decided) |
| **C-9** | **`03-infrastructure-audit.md` is an unfilled template** | — | `CLAUDE.md`: implementation starts only after the audit is recorded there | The CloudOps server's audit is `CLOUDOPS-SERVER-BASELINE.md`; `03` was written for a shared server. A pointer was added to `03` | — (recorded) |

## D. Facts discovered while preparing the bootstrap

| # | Fact | Consequence |
|---|---|---|
| D.1 | **Node.js 22 has been in maintenance since 2025-10-21 and reaches end-of-life on 2027-04-30** — under seven months from now. Node.js 24 is Active LTS until 2026-10-20, then supported until **2028-04-30**. Node.js 26 becomes LTS on 2026-10-28 (end-of-life 2029-04-30). Source: the Node.js release schedule (`nodejs/Release`, `schedule.json`), checked 2026-10-08. NodeSource publishes 22.x and 24.x for arm64 | The roadmap recommended 22 without saying this; the bootstrap implements the approved 22. Changing the line is one constant (`NODE_MAJOR`). **Recommendation: 24**, so the first forced Node upgrade is not due shortly after launch |
| D.2 | The `mysql-server-8.0` package creates **`debian-sys-maint'@'localhost`** with `GRANT ALL ON *.* WITH GRANT OPTION` and a 16-character password generated with Perl's non-cryptographic `rand()`, stored in `/etc/mysql/debian.cnf` (root:root 0600). Verified in the package's `postinst` | Not a secret the bootstrap generates, reads or prints. But on a server where each application's Linux user can reach MySQL on localhost, a full-privilege password account is a target. **Recommendation (Phase 9):** switch it to `auth_socket` mapped to `root` — maintenance scripts run as root and keep working |
| D.3 | `apt-get -s` on the server (non-root, nothing written): **25 new packages from Ubuntu + `nodejs` from NodeSource = 26 new; 1 upgraded dependency** (`libevent-core-2.1-7t64`, a security update); nothing removed; no Nginx package touched | Listed in `BOOTSTRAP.md` §2 |
| D.4 | `certbot 2.9.0` is in Ubuntu's repositories | The Let's Encrypt fallback (§A-11) needs no Docker and no extra repository. Not installed now: SSL is Phase 8 |
