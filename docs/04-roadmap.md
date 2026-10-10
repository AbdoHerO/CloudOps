# 04 — Roadmap

**Approved by the owner on 2026-10-08** (`CLOUDOPS-V1-APPROVED-DECISIONS.md`). This order replaces
the earlier Phases 0–17. Where an earlier phase's content still applies, it is folded into the
phase that now delivers it; what the approved order does not schedule in V1 is listed under
"After V1".

V1 does not try to rebuild cPanel or hPanel. It proves the security boundary first, then grows in
small, tested phases. CloudForge stays the infrastructure layer throughout
(`05-cloudforge-integration.md`); nothing in this roadmap rebuilds what CloudForge already does.

## Rules

- Phases run in this order. **No skipping ahead** because a later feature looks easy.
- A phase starts only when the previous one meets its exit criteria and the owner says go.
- **Nothing is run on the VPS without the owner's explicit approval for that action.**

## Milestones

| Milestone | Phase | Proves |
|---|---|---|
| **M1 — The boundary holds** | 4 | A root agent can be reached safely from an unprivileged process: the read-only prerequisites call is allowed; unauthorized callers and every CloudForge-denied path are refused and audited. No privileged mutation exists |
| **M2 — Panel ↔ agent** | 5–6 | Authenticated panel ↔ agent communication, then one allowlisted privileged operation |
| **M3 — First deployment** | 7 | A throwaway Laravel application deployed from Git, with automatic rollback proven by breaking a release on purpose |
| **V1 production-ready** | 8–13 | HTTPS, databases, workers and cron, logs and backups with a proven restore, the first real application, hardening |

## Definition of done (every phase)

- Unit tests for all validation and business rules. Integration tests for every agent operation,
  run on a disposable server with the production OS and architecture (Ubuntu 24.04, arm64). The
  CloudOps server itself is disposable until Phase 12; from then on, destructive tests need a
  separate VM.
- Security reviewed for every new agent operation: parameters validated, ownership checked
  (including the CloudForge deny list), nothing that comes from user input runs as root, audit
  entry written.
- A canary secret is injected during tests and must not appear in any log, deployment output,
  audit entry, manifest or API response.
- Docs 01–05 updated in the same change. New or changed decisions recorded in
  `02-architecture.md`.
- The exit criteria below are demonstrated, not assumed.

---

## Phase 0 — Decisions and prerequisites · *done 2026-10-08*

- Architecture, D-19 and its sub-decisions, panel access, panel database, backups, the 443
  policy, the milestones and this phase order approved.
- CloudOps server provisioned by CloudForge and audited (`CLOUDOPS-SERVER-BASELINE.md`); native
  Nginx installed and port 80 opened by CloudForge.

**Exit:** met (`CLOUDOPS-V1-APPROVED-DECISIONS.md`).

## Phase 1 — Host bootstrap · *done 2026-10-08* (`CLOUDOPS-SERVER-STATE.md`)

- `scripts/bootstrap-host.sh` (D-19): PHP 8.3 CLI + FPM + extensions, MySQL 8.0 with `root` on
  `auth_socket` (no root password), Composer 2, Node.js 24 from NodeSource, 4 GiB swap. The distro
  `php8.3-fpm` service is stopped and disabled.
- The owner reviews it (`BOOTSTRAP.md`), runs `--dry-run`, approves, runs `--apply`.

**Exit:** `--verify` passes; the before/after comparison shows `/etc/nginx` and the firewall
unchanged, nothing on 443, no new non-loopback listener, and no CloudOps path or user created.

**Not in this phase:** `/srv/cloudops`, Linux users, PHP-FPM pools, databases, the agent, port 443.

## Phase 2 — Repository, skeleton, CI · *done 2026-10-08*

- Private GitHub repository with `panel/`, `agent/`, `contracts/`, `docs/`, `scripts/`; LF line
  endings enforced.
- CI: repository hygiene and ShellCheck on every change; Go and Laravel jobs ready for their code.

**Exit:** CI green on the private repository, with no application code.

## Phase 3 — Contracts · *done 2026-10-08* (`contracts/`; validated by `agent/internal/contracts` tests)

- The agent **operation catalogue**: typed, versioned, explicitly finite (`02-architecture.md`
  section 4).
- The **deny list**: every CloudForge path, label and marker (`05-cloudforge-integration.md`
  sections 6 and 11).
- JSON Schemas: manifest, prerequisites, wire protocol (request and response envelopes, protocol
  version, error codes).
- Panel data model: a server identity from the first migration; application records with
  `php_version` and a nullable `node_version`.
- Conventions fixed here: PHP-FPM sockets `/run/cloudops/php/<ver>/<slug>.sock`; supported OS
  Ubuntu 24.04 only (D-20).

**Exit:** catalogue, deny list and schemas reviewed and approved by the owner; a test per
deny-list entry. **No privileged operation is implemented.**

## Phase 4 — Agent (M1) · *done 2026-10-08* (M1 verified on the server: 42/42)

- Go module; static binary for `linux/arm64`; `cloudops-agent.service` with `MemoryMax`,
  `CPUQuota` and `TasksMax`.
- Unix socket with **peer-credential authorization**; root-only, rotated audit log.
- Read-only `system.prerequisites` (the host prerequisites contract, including "Ubuntu 24.04"),
  `manifest.write` (secrets-free), deny-list enforcement.
- Installer: checks the prerequisites and stops if any is missing (it never installs packages),
  shows exactly what it will create, supports a dry run, is safe to run twice.

**Exit (= M1):** the agent runs as root under systemd; an unprivileged local client can call only
the read-only prerequisites operation; the manifest contains no secrets (test); an unauthorized
caller is refused; every CloudForge-denied path or operation is refused; each refusal is audited;
unknown operations and invalid parameters are rejected (tests). **No privileged mutation exists.**

## Phase 5 — Panel ↔ agent · *done 2026-10-08* (12/12 on the server)

- The unprivileged `cloudops` Linux user: no sudo, no shell, in no root-equivalent group.
- Socket `root:cloudops 0660`; protocol versioning; the PHP client library.
- Laravel panel skeleton (Pint, PHPStan/Larastan, Pest); a single owner account created from the
  command line (no public sign-up). Reachable only locally: no public hostname before Phase 8.

**Exit:** the panel user calls the agent; any other user is refused; both outcomes are audited.

## Phase 6 — Application provisioning (M2) · *done 2026-10-08* (60/60 on the server)

- The first privileged operations, each allowlisted and tested: Linux user and group `co-<slug>`;
  the `/srv/cloudops/apps/<slug>/` layout and permissions; a CloudOps-owned PHP-FPM master per
  version (`cloudops-php8.3-fpm.service`, D-05) with per-application pools on
  `/run/cloudops/php/<ver>/<slug>.sock`.
- Nginx: sites in `/etc/cloudops/nginx/sites/` (D-17); the single `zz-cloudops.conf` include,
  installed **once, after the owner's review**; atomic writes; `nginx -t` before every reload;
  automatic restore on failure; include check on every operation; hostname conflict detection
  across every `server_name` on the host, CloudForge's included.

**Exit (= M2):** a static page served over **HTTP** from a CloudOps site and pool; creating and
deleting an application leaves nothing behind; deleting a user or directory CloudOps does not own
is refused; an invalid Nginx configuration is never reloaded (test); reloading the CloudOps
PHP-FPM master during a request loop drops no request.

## Phase 7 — Laravel deployment and rollback (M3) · *done 2026-10-08* (M3 72/72, webhooks 29/29 on the server)

As built: the throwaway application `test-laravel` (fixture branches `fixture/test-laravel*` of
this repository) deploys without a database; databases arrive in Phase 9. Deploy hooks are not
built. The panel is served on `127.0.0.1:8090` only, until Phase 8.


- Release model: `releases/`, `shared/` (`.env`, `storage/`), atomic `current` switch, retention, a
  per-application deployment lock, step logs with secrets masked (`02-architecture.md` section 10).
- Deploy key per application and repository access check; manual "Deploy now"; signed webhooks
  for GitHub and GitLab.
- Composer and npm **as the application user**, with a per-application `COMPOSER_HOME`;
  `storage:link`; `optimize`; opt-in migrations only; pre-switch and post-switch health checks;
  automatic revert. `APP_KEY` generated once, at creation; never `key:generate`,
  `migrate:fresh`, `migrate:reset` or `db:wipe` during a deployment.

**Exit (= M3):** a throwaway Laravel application deploys from Git; a release that fails its
health check never goes live; a release that fails after the switch is reverted automatically
(broken on purpose to prove it); webhooks with a bad or missing signature are rejected; a second
deployment cannot run while one is in progress; `APP_KEY` stays the same across deployments.

## Phase 8 — Domains, SSL, port 443 · *done 2026-10-09* (HTTPS live for `abdocloud.com` with managed, auto-renewed certificates; port 443 opened through CloudForge; the panel at https://panel.abdocloud.com behind Cloudflare Access with the owner account created in the browser: `PANEL-ACCESS.md`. Optional: a webhook bypass in Access)

- Port 443 opened **once, through CloudForge**, never manually over SSH. If CloudForge would need
  a code change to do it (F6), stop and ask first.
- CloudOps' own narrow Cloudflare token (D-21), stored only in the agent configuration.
  **Cloudflare Origin CA** certificates for proxied hostnames (key and CSR generated on the
  server); **native `certbot`** for DNS-only hostnames; renewal on a CloudOps systemd timer; force
  HTTPS; real-IP snippet for proxied hostnames.
- A certificate exists **before** a proxied hostname goes live (zones are Full (strict), so an
  origin without one returns 526).
- The panel hostname: **Cloudflare Access** in front (D-26), and in the panel itself mandatory
  TOTP 2FA and rate-limited login, all in place before the hostname is reachable.

**Exit:** a CloudOps hostname served over HTTPS with a valid origin certificate; the panel
reachable only through Cloudflare Access and its own 2FA login; CloudForge's sites keep working
throughout.

## Phase 9 — Database management · *done 2026-10-08* (accounts 15/15, databases 46/46 on the server)

As built: operations `db.create`, `db.rotate`, `db.status`, `db.delete`; export and import are
`backup.run` / `backup.restore` (Phase 11), whose restore drill covers the scratch-database check.


- Create `cloudops_admin` with **`auth_socket` mapped to the OS root user** (no password),
  privileges limited to `co\_%` databases (D-11). Never created by the bootstrap.
- Switch the package-created **`debian-sys-maint`** account to `auth_socket`.
- Operations: create database and user, rotate a password, import, export, drop (exact-name
  confirmation). Credentials written to `shared/.env`, never logged.

**Exit:** the admin account cannot read or change databases outside `co\_%` (test); application
users reach only their own database; apart from the application users, no MySQL account can log
in with a password; an export restored into a scratch database matches.

## Phase 10 — Workers and cron · *done 2026-10-08* (40/40 on the server)

As built: no custom cron lines; the Laravel scheduler runs the application's own schedule.


- Queue workers as systemd units per application, running as the application user with resource
  limits; graceful restart after the `current` switch; worker count and queue names.
- Scheduler entry per application in `/etc/cron.d/cloudops-<slug>`; custom cron jobs, always as
  the application user.

**Exit:** a queued job is processed; a worker picks up new code after a deployment without
dropping a job; jobs run as the application user; workers survive crashes.

## Phase 11 — Logs, monitoring, backups, restore · *done* (everything local verified, 44/44 and 40/40; D-23 decided 2026-10-09: Cloudflare R2, credentials managed in the panel, backups encrypted with age, [BACKUPS-OFF-SERVER.md](BACKUPS-OFF-SERVER.md); verified live against the owner's bucket on 2026-10-09: `remote` 27/27, a real backup copied, brought back and restored; a new recovery key (password, shown once, the previous key kept until no copy needs it) verified live with the new-key drill, `remote` 32/32)


- Per-application Nginx and PHP-FPM logs with rotation; deployment logs, masked; agent audit-log
  rotation; a log viewer that cannot read outside its application.
- Monitoring: application health through the public hostname, worker status, certificate expiry,
  and a disk-space floor below which a deployment is refused.
- **Off-server** backups of each application's database and `shared/`, encrypted before they leave
  the server, plus the panel's own state. Destination and key custody (D-23) are decided before
  this phase. **A restore drill on a fresh server.**

**Exit:** a backup taken, shipped off the server and **restored** into a working application;
secrets are masked in every log view.

## Hosting workflow (across Phases 6–11) · *done without public HTTPS* (agent 0.8.0, H1–H25 123/123: `HOSTING-WORKFLOW.md`)

- Create an application with its domains, database, environment, workers and scheduler; domains
  added, removed and re-ordered with DNS instructions and status; masked `.env` editing;
  deployments, rollback, logs and backups on their own pages; capacity limits and warnings;
  a delete cascade that leaves nothing behind. Verified end to end with two disposable
  applications on the server.

## Phase 12 — First real Laravel application · *waiting on the owner* (the owner chooses the application; Phase 8 is done, and the static integration website https://test1.abdocloud.com proves the hosting path live: [INTEGRATION-TEST-WEBSITE.md](INTEGRATION-TEST-WEBSITE.md))

- The application chosen by the owner: repository, database and environment; deploy; hostname and
  certificate; workers and cron; a backup immediately after.

**Exit:** a production application runs on CloudOps and redeploys from a push with the CloudForge
desktop app closed. **From here on the server is no longer disposable.**

## Phase 13 — Production hardening · *partial* (`HARDENING-CHECKLIST.md`: 9 of 11 items done; the full uninstall and a restore drill on a fresh server need a disposable second server; V1 acceptance 26/26: `V1-ACCEPTANCE.md`)

- Cloudflare Access policy reviewed; webhook signature, replay and rate-limit tests;
  `open_basedir` per pool; resource limits on every CloudOps unit; periodic conflict scan
  (hostnames, ports, the Nginx include); a documented and tested uninstall; scheduled restore
  drills.

**Exit:** a hardening checklist with every item evidenced.

---

## Hosting platform — M4 to M12 (owner's authorisation of 2026-10-09)

The owner's master plan (`docs/CLOUDOPS-HOSTING-PLATFORM-MASTER-PLAN.md`) turns CloudOps into a
browser-only hosting panel for non-technical users. The owner authorised working through it
autonomously on 2026-10-09, including the removal of test applications from the server. These
milestones extend the V1 architecture; they do not replace it (panel → Unix socket → agent with
allowlisted, schema-validated operations; per-application isolation; CloudForge owns the host).

### Baseline and gap analysis (2026-10-09)

| Area | Existing | Missing / to extend |
|---|---|---|
| Domains | One managed domain (`abdocloud.com`) in the agent (`tls.zone.add`), zone + wildcard Origin CA certificate, automatic HTTPS, renewal, parked page for apex/www without a website | A Managed Domain resource in the panel (states, verification, nameservers), several independent domains each with its own narrow Cloudflare token, DNS visibility and safe DNS management, hostname ↔ application bindings from the domain side |
| Files | Nothing in the browser | The File Manager (M5): agent `filesystem.*` operations running as the application user, sandboxed, uploads/downloads, archives, editor, protected files |
| Applications | Create (Git source), deploy with rollback, environment (masked), database, workers, scheduler, logs, backups, delete cascade | ZIP/upload source, type and document-root detection, guided wizard, deploy from uploaded files |
| Jobs | Queued deployments and backup runs | A general job model with progress for uploads, extraction, imports, certificates, DNS |
| UX | Server-rendered pages, minimal stylesheet, no script | A design system and a redesigned panel; script allowed from the panel's own origin only (`script-src 'self'`), still no inline script |
| Audit | Agent audit log, panel audit events | A browsable activity log with human-readable events |
| Tenancy | One owner | Resources prepared for hosting accounts (no full multi-user yet) |
| Backups | Run, list, restore (checksums) | Delete, safety backup before restore, file/environment metadata |
| Test fixture | `test-laravel` permanently on the server | **Done 2026-10-09:** removed; suites create a disposable fixture (`run-server-suites.sh`) |

### Milestones

| Milestone | Goal | Status |
|---|---|---|
| M4 Multi-Domain | Independent managed domains: add, verify, DNS view and safe edits, hostnames ↔ applications, per-domain certificates, parked pages | **done** (2026-10-09, agent 0.13.0 + panel `20261009T082906Z` on the server): managed domains owned by hosting accounts with proven control, guided onboarding, one zone-only Cloudflare DNS token per domain, records changed only when CloudOps made them, addresses ↔ websites, domain isolation; server suites `auth` 56/56 and `dns` 25/25 against Cloudflare with the owner's token for `abdocloud.com` (a temporary record created, found, deleted; nothing else touched) ([MULTI-DOMAIN.md](MULTI-DOMAIN.md)) |
| M5 File Manager | Browser file management confined to one application, as its Linux user | **done** (2026-10-09): 14 `filesystem.*` operations run by a helper as the website user, `openat2`/walk confinement, transfer folder, chunked uploads, editor, jobs; server suite `files` 45/45 ([FILE-MANAGER.md](FILE-MANAGER.md)) |
| M6 Application Import | Create a website from a ZIP or Git with a guided wizard; detection; deploy from uploaded files | **done** (2026-10-09): `source: upload`, ZIP inspection and review, `application.import` job, deployment from Website files, static websites; server suite `import` 25/25 |
| M7 Hosting Jobs | Long operations as jobs with progress | **done** (2026-10-09): `hosting_jobs`, live job page, Activity (jobs, deployments, backups), plain-language failures ([HOSTING-PLATFORM.md](HOSTING-PLATFORM.md)) |
| M8 Hosting UX | Redesigned panel (design system), simplified dashboard, human error messages | **done** for the redesign (2026-10-09): Tailwind design system on every page, sidebar, dashboard, website wizard, light/dark, CSP-strict, UI snapshot checks; new screens follow it |
| M9 Audit | Activity log in the panel | **done** (2026-10-09): plain-language audit log (who, what, which website, from where; names never values), filters, website overview card, one-year retention ([HOSTING-PLATFORM.md](HOSTING-PLATFORM.md)) |
| M10 Isolation | Hosting-account ownership of domains and applications; cross-app/domain tests | **done** for websites (2026-10-09): hosting accounts, owner/developer/viewer roles, platform administrators, one fail-closed boundary on every website route (404 outside the account), scoped lists, hostname conflicts that name nothing outside the account, Accounts page, `cloudops:user:create`; managed domains join accounts in M4 ([HOSTING-PLATFORM.md](HOSTING-PLATFORM.md)) |
| M11 Backup Integration | Delete backups, safety backup before restore | **done** (2026-10-09): safety backup before every restore with automatic recovery, retention guard, `backup.delete`; backup suite 56/56; off-server copies (D-23) done, see Phase 11. Later (2026-10-09, agent 0.15.0): upload websites' files in every backup; restores keep the live database settings, check health and roll back; a final backup before a website is deleted; kept backups of deleted websites managed in Settings and never adopted silently |
| M12 Full Hosting Acceptance | The non-technical user test of the master plan, section 52, end to end | **done** (2026-10-09): `HostingAcceptanceTest` walks all 21 steps through the panel against a contract-checked simulated server (CI); on the server after installing M4–M12: every suite passes (hosting 123/123, import 25/25, files 45/45, backup 56/56, tls 59/59, auth 56/56, dns 25/25, acceptance **26 PASS, 0 BLOCKED** with items 12–13 live: CloudOps created and deleted the test address's DNS record at Cloudflare); [SECURITY-MODEL.md](SECURITY-MODEL.md) |

Each milestone ships with its contracts, tests (unit, contract, security, server end-to-end),
documentation and an entry in `CLOUDOPS-SERVER-STATE.md` for any server change.

### Static and Next.js websites (D-28) · *done* (2026-10-10, agent 0.16.1 + panel `20261009T230623Z`)

The owner asked for both phases, without Docker ([NODE-RUNTIME.md](NODE-RUNTIME.md)):

| Phase | Delivered |
|---|---|
| 1. Static front ends from Git | Type `static`: Nginx only, no PHP pool; public folder `.`/`public`/`dist`/`out`/`build`; `npm ci` + `npm run build` with the website's `.env` at build time; optional single-page fallback (missing files still 404); Next.js export routing; folder and fallback changed at once from Settings; ZIP imports of HTML files become static websites |
| 2. Next.js runtime | Type `nextjs`: `next start` as the website user on 127.0.0.1 in two systemd slots (restart on crash, start at boot, SIGTERM shutdown), memory/CPU/task limits and a hardened sandbox; deployments with `npm ci` + `next build`, health on the new slot's own port, switch, health through Nginx, automatic rollback to the still-running previous slot; restarts, `.env`, memory changes and restores without downtime; logs, monitoring, suspension, File Manager, backup and restore, deletion |
| Panel | New website wizard (Static site, Next.js), Settings (publishing, memory, restart), overview process state, per-type logs and environment notes, health monitoring of the process |

**Node.js apps (D-29, 2026-10-10, agent 0.17.0):** any Node.js server started with `npm start`, under
the same supervision, with a loopback-only check at every start; suite `node` 188/188; the
owner's "Livret d'algorithmique" runs at https://wiam.abdocloud.com.

**Verified live:** server suite `node` 166/166 (four disposable websites, through the panel's
own commands, signed Git pushes, Cloudflare); every other suite unchanged (hosting 134, import
25, acceptance 52 with items 12–13 live, …); panel `NodeWebsitesTest`; agent unit and Linux
tests. Details: `CLOUDOPS-SERVER-STATE.md`.

---

## After V1

Not scheduled in the approved V1 phases (M4–M12 above take over the file manager, DNS records
and importing applications).

| Item | Notes |
|---|---|
| Multiple PHP versions | Version-aware from Phase 3; adding a version is additive |
| Debian and RHEL-family servers, SELinux labelling | D-20: V1 is Ubuntu 24.04 only |
| Server overview | Read-only view of every hostname on the server and who owns it; a "requests for CloudForge" checklist |
| ~~File manager~~ | Done in M5 ([FILE-MANAGER.md](FILE-MANAGER.md)) |
| Browser database client | phpMyAdmin or Adminer behind panel authentication |
| Horizon, Reverb and other long-running Laravel processes | |
| Rollback to any retained release from the UI; staging copies | Automatic rollback is in Phase 7 |
| ~~DNS records for CloudOps hostnames~~ | Done in M4, automatic since 2026-10-09: a website's addresses under a connected domain get their record ([HOSTING-PLATFORM.md](HOSTING-PLATFORM.md)) |
| Server metrics (CPU, memory, load) and alert notifications | |
| Multiple servers | Agent over mutual TLS, enrolment tokens (F5) |
| ~~A Node.js runtime for Next.js~~, ~~static front ends built from Git~~ | Done (D-28, 2026-10-09): [NODE-RUNTIME.md](NODE-RUNTIME.md) |
| Other application types (Nuxt or Remix servers, Python), organizations above accounts, invitations sent by email, account owners managing their own members | Team members and importing are done (M10 invitations, M6 imports) |

## CloudForge track (optional, separate approvals)

Changes in the CloudForge repository. None is required for V1: opening 443 in Phase 8 is an
ordinary CloudForge operation, not a change to CloudForge. Each item is proposed, reviewed and
approved on its own; details in `05-cloudforge-integration.md` section 7.4.

| # | Change in CloudForge | Useful from |
|---|---|---|
| F1 | Promote `scripts/bootstrap-host.sh` to an Ansible profile. It must keep MySQL `root` on `auth_socket` and the distro `php8.3-fpm` disabled | After Phase 1 is proven |
| F2 | VPS Runtime reads the CloudOps manifest; warning before replacing or destroying a server that runs CloudOps | Phase 11 |
| F3 | Shared Nginx lock (`flock /run/lock/nginx-config.lock`) | Phase 6 |
| F4 | Read-only `cloudops status --json` over SSH | After V1 |
| F5 | Agent enrolment through a profile variable | After V1 (multiple servers) |
| F6 | The Origin CA install path opens 80/443 as the Let's Encrypt path does | Phase 8, **only if** "Open required ports" cannot create the rule |
