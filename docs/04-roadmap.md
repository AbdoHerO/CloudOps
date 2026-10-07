# 04 — Roadmap

> **Superseded for phase order and milestones (owner approval, 2026-10-08).** The approved order
> is Phases 0–13 in `CLOUDOPS-V1-ROADMAP.md`, and the first milestone is M1, "the boundary
> holds". Whether this document is rewritten to that order is open (conflict C-1 in
> `CLOUDOPS-V1-APPROVED-DECISIONS.md`); until then, its definition of done and exit criteria
> remain a useful reference.

V1 does not try to rebuild cPanel or hPanel. It delivers one thing first, then grows in small,
tested phases. CloudForge stays the infrastructure layer throughout (`05-cloudforge-integration.md`);
nothing in this roadmap rebuilds what CloudForge already does.

**First milestone:**

> Deploy a PHP/Laravel application from Git with domain + database + SSL, and redeploy it
> automatically.

| Milestone | Phases | Result |
|---|---|---|
| Phase 0 | 0 | Audit done, CloudForge boundary and open decisions settled. No code. |
| **Milestone 1: First application live** | 1–8 | The first milestone above. |
| **Milestone 2: V1 complete** | 9–14 | Server overview with CloudForge coexistence, file manager, cron and queues, logs, backups (including off-server), monitoring. New PHP/Laravel applications no longer need a Jenkinsfile, Dockerfile or hand-written Nginx config. |
| After V1 | 15–17 | DNS records for CloudOps hostnames, rollback and staging UI, multiple servers. |
| CloudForge track | F1–F5 | Optional changes in the CloudForge repository, each approved separately. |

## Definition of done (every phase)

- Unit tests for all validation and business rules. Integration tests for every agent operation,
  run on a disposable VM with the same OS family and architecture as the production VPS, never
  first on production.
- Security reviewed for every new agent operation: parameters validated, ownership checked
  (including the CloudForge deny list), nothing runs as root that comes from user input, audit
  log entry written.
- A canary secret is injected during tests and must not appear in any log, deployment output,
  audit entry, manifest or API response.
- Docs 01–05 updated in the same change. New or changed decisions recorded in
  `02-architecture.md`.
- The exit criteria below are demonstrated, not assumed.

## Phase 0: Audit and decisions (current)

- Confirm which server(s) CloudOps will run on and how each is registered in CloudForge.
- Run `scripts/vps-audit.sh` on the VPS and fill in `03-infrastructure-audit.md`, together with the
  CloudForge information listed there.
- Settle the decisions marked Proposed, Open or Pending audit in `02-architecture.md`, including
  the CloudForge boundary (D-02, D-16 to D-21), the panel stack, the panel database and the panel
  access method.
- Prepare a disposable test VM matching the production OS family and architecture (it can be
  provisioned with CloudForge).

**Exit:** audit recorded; decisions approved by the owner; explicit go-ahead to start Phase 1.

---

## Milestone 1: First application live

### Phase 1: Foundation, authentication, security

- Repository structure, panel skeleton, automated tests and linting.
- Single owner account created from the command line during installation (no public sign-up).
- Mandatory TOTP 2FA, rate-limited login, secure session settings.
- Panel access restriction (Cloudflare Access, IP allowlist or localhost-only with an SSH tunnel).
- Encrypted secret storage and panel audit log.

**Exit:** login is impossible without 2FA; secrets are encrypted at rest; the panel is unreachable
from outside the chosen access method.

### Phase 2: VPS agent

- Agent binary and `cloudops-agent.service`, Unix socket restricted to the panel user (checked
  with the peer's credentials).
- Operation framework: typed operations, validation, ownership checks, the CloudForge deny list,
  audit log, long-running jobs with streamed and masked output.
- `system.info`, `system.prerequisites` (host prerequisites contract), `manifest.write`.
- Debian/Ubuntu and RHEL-family support, including SELinux detection (D-20).
- Installer: checks prerequisites and stops if any is missing (it never installs packages; see
  D-19), shows exactly what it will create, supports a dry run, is safe to run twice, and changes
  nothing outside CloudOps-owned paths except the steps the owner approves.

**Exit:** the panel shows system information and the prerequisite status through the agent;
unknown operations and invalid parameters are rejected (tests); operations on non-CloudOps and
CloudForge-owned resources are refused (tests); every operation has an audit entry; the manifest
contains no secrets (test).

### Phase 3: Application management

- Application records (create, list, view, delete).
- `app.create` / `app.delete`: Linux user `co-<slug>`, directory layout, permissions, SELinux
  labels where enforcing.

**Exit:** creating and deleting an application on the test VM leaves nothing behind; deleting a
user or directory not owned by CloudOps is refused.

### Phase 4: PHP and runtime management

- Detect the PHP versions installed by the infrastructure layer (Debian packages or Remi SCL).
- CloudOps PHP-FPM masters per version (D-05), per-application pools and settings, version switch.

**Exit:** two applications on different PHP versions run side by side; reloading a CloudOps master
during a request loop drops no requests and does not affect any other PHP-FPM service.

### Phase 5: Domains, Nginx and SSL

- `zz-cloudops.conf` include file, sites in `/etc/cloudops/nginx/sites/` (D-17), templates for PHP
  and Laravel, atomic writes, `nginx -t` before every reload, automatic restore on failure, include
  check on every operation.
- Attach hostnames, verify they reach the server, refuse hostnames served by any other Nginx
  configuration (CloudForge's included).
- CloudOps' own Cloudflare token (D-21): zone listing, record inspection, Origin CA certificates
  for proxied hostnames; Let's Encrypt HTTP-01 for DNS-only hostnames; renewal timer; force HTTPS;
  real-IP snippet for proxied hostnames.
- If D-14 requires an edge change, the owner carries it out in CloudForge first.

**Exit:** a placeholder site is served over HTTPS on a real domain; an invalid configuration is
never reloaded (test); CloudForge's sites keep working throughout, and a CloudForge Nginx save on
the test VM leaves CloudOps sites intact (test).

### Phase 6: MySQL/MariaDB management

- Uses the MySQL/MariaDB server provided by the infrastructure layer (D-11, D-19) and the
  `cloudops_admin` account with the documented limited privileges.
- Create databases and users, change passwords, import and export, drop with typed confirmation.
- Browser database client behind panel authentication.

**Exit:** the CloudOps admin account cannot read or change databases outside `co\_%` (test);
application users can access only their own database.

### Phase 7: Git deployment

- Deploy keys and repository access check.
- Release engine: fetch, shared links, atomic switch, cleanup, per-application lock, step logs,
  deployment history.
- Manual "Deploy now", and signed webhooks for GitHub and GitLab.
- Plain PHP applications deploy end to end.

**Exit:** a push deploys a plain PHP application; webhooks with a bad or missing signature are
rejected; a second deployment cannot run while one is in progress.

### Phase 8: Laravel deployment

- Creation-time operations, including generating `APP_KEY` once.
- Deployment steps from `02-architecture.md` section 10: Composer, npm, `storage:link`, opt-in
  migrations, `optimize`, deploy hooks, pre- and post-switch health checks, automatic revert.
- The minimum a Laravel application needs to be deployed correctly: the scheduler entry and one
  default queue worker, restarted on every deployment. Full management comes in Phase 11.

**Exit (= Milestone 1):** a real Laravel application is created from Git with domain, database and
SSL; a push redeploys it automatically with the CloudForge desktop app closed; a release that
fails its health check never goes live; a release that fails after the switch is reverted
automatically; `APP_KEY` stays the same across deployments.

---

## Milestone 2: V1 complete

### Phase 9: Server overview and CloudForge coexistence

Replaces the earlier "Reverse proxy" phase (D-02): proxy routes to containers stay in CloudForge.

- Read-only view of every hostname on the server and who owns it: CloudOps applications,
  CloudForge sites (`cloudforge-*.conf`), other existing sites.
- Periodic conflict scan (the same hostname in two places, missing `zz-cloudops.conf`, `nginx.conf`
  no longer including `conf.d`).
- "Requests for CloudForge" checklist: missing prerequisites, closed ports, PHP versions to
  install, DNS records to create.

**Exit:** a hostname added to a CloudForge site after it was attached in CloudOps is reported; a
removed include file is detected within one health-check interval.

### Phase 10: File manager

- Browse, upload, download, edit, rename, move, delete, zip, unzip. Runs as the application user,
  confined to the application directory.

**Exit:** path traversal and symlink-escape attempts are refused (tests); large uploads respect
the configured limits.

### Phase 11: Cron and queue workers

- Custom cron jobs per application (run as the application user).
- Worker count, queue names, Horizon, and other long-running Laravel processes such as Reverb
  (with its WebSocket route on the application's own site).

**Exit:** jobs run as the application user; workers survive crashes and restart on deployment.

### Phase 12: Logs

- Viewer for the Laravel log, Nginx access and error logs, PHP-FPM logs, worker logs and
  deployment logs, with search, tail and masking.

**Exit:** no log view can read outside its application; secrets are masked.

### Phase 13: Backups

- Per-application backups of files, database and environment: on demand and scheduled, with
  retention, download and one-click restore.
- Off-server copies (Cloudflare R2 or another S3-compatible store), plus a backup of the CloudOps
  panel state. Required in V1 because a CloudForge replace or destroy leaves an empty server.

**Exit:** a backup restored on a fresh test VM (as after a CloudForge replacement) produces a
working application.

If a production application goes live on CloudOps before Phase 13, this phase moves ahead of
Phases 10–12.

### Phase 14: Monitoring

- Server CPU, memory, disk and load; application health through the public hostname; worker
  status; certificate expiry; disk-space warnings; prerequisite and include checks.

**Exit (= V1 complete):** every application created in CloudOps can be deployed, observed, backed
up and restored without SSH and without the CloudForge desktop app.

---

## After V1

### Phase 15: DNS records for CloudOps hostnames

Create and update A/AAAA/CNAME records for CloudOps hostnames, marked `Managed by CloudOps`, never
touching records without that marker. Zone settings, cache, rules and purges stay in CloudForge.

### Phase 16: Rollback and staging

Rollback to any retained release from the UI. Staging copies of an application (own subdomain and
database) with promotion to production.

### Phase 17: Multiple servers

Agent over mutually-authenticated TLS, enrollment tokens (installed through CloudForge, F5),
applications placed per server.

### Not yet scheduled

- Importing existing applications into CloudOps (always an explicit owner action), for example a
  Laravel application currently deployed by Jenkins in Docker.
- Team members and per-application permissions.
- More application types: static sites, WordPress, Node.js, Python.
- Alert notifications.

---

## CloudForge track (optional, separate approvals)

Changes in the CloudForge repository that make the integration tighter. None of them is required
for CloudOps V1; each is proposed, reviewed and approved on its own. Details in
`05-cloudforge-integration.md` section 7.4.

| # | Change in CloudForge | Useful from |
|---|---|---|
| F1 | Ansible profiles for the hosting stack: PHP versions and extensions, MySQL/MariaDB with `cloudops_admin`, Composer, Node/npm, CloudOps agent installation | Phase 2 (if D-19 chooses CloudForge) |
| F2 | VPS Runtime reads the CloudOps manifest: CloudOps hostnames shown and protected, ports in connectivity checks, warning before replacing or destroying a server running CloudOps | Phase 9 |
| F3 | Shared Nginx lock (`flock /run/lock/nginx-config.lock`) | Phase 5 |
| F4 | Read-only `cloudops status --json` used over SSH | Phase 9 |
| F5 | Agent enrollment through a profile variable | Phase 17 |
