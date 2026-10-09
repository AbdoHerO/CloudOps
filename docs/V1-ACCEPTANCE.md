# CloudOps V1 — acceptance test

`agent/test/acceptance-v1.sh`, run as root on the CloudOps server (`always-free-arm`, Ubuntu 24.04
aarch64) on **2026-10-08 at 04:35 UTC**, agent 0.7.1, panel release `20261008T042834Z`; re-run on
**2026-10-08 at 13:05 UTC** with agent 0.8.0, panel release `20261008T124212Z`: same result;
re-run on **2026-10-08 at 22:45 UTC** with agent 0.9.0 after port 443 was opened through
CloudForge (v0.4.2, Firewall → VPS firewall): **26 PASS**. Re-run on **2026-10-09 at 10:17 UTC**
with agent 0.13.0 and panel release `20261009T082906Z` (master plan M4–M12): **26 PASS** again.
Items 12–13 now use a fresh hostname, `v1-accept-test.abdocloud.com`. CloudOps itself created its
DNS record through the owner's zone-only Cloudflare token (M4), then deleted it after the check.
Re-run on **2026-10-09 at 12:56 UTC** with agent 0.14.2 and panel release `20261009T121843Z`
(off-server backups): **26 PASS**, 53 checks, 0 blocked. The record was created at 12:56:41 and
deleted at 12:56:47. Items 12–13 now find the new name through the zone's own Cloudflare
nameserver, never a public resolver, which could cache it as missing, and check each route once.
The hosting workflow beyond these 26 items (domains, masked environment, capacity, delete
cascade, isolation, leaks) is tested by `integration-hosting.sh`, H1–H25 (`docs/HOSTING-WORKFLOW.md`).

Part A creates a brand-new application, `v1-accept`, through the panel from the public
`laravel/laravel` repository (13.x, over HTTPS), takes it through its whole life and removes it
(nothing left: user, directory, site, cron entry, MySQL user). Part B uses a `test-laravel`
fixture that fails after the switch. Part C checks the security boundary. An item that needs the
owner is **BLOCKED**, never passed.

Re-run on **2026-10-09 at 17:08 UTC** with agent 0.15.0 and panel release `20261009T170645Z`:
**26 PASS** (52 checks).

- The address's DNS record is now made automatically when the website is created, and deleted
  with it; the zone kept its three records only.
- A live static website, https://test1.abdocloud.com, passed its own acceptance through the
  panel: 53/53 on the server and 11/11 from the Internet
  ([INTEGRATION-TEST-WEBSITE.md](INTEGRATION-TEST-WEBSITE.md)).

**Result (latest run): 26 PASS, 0 BLOCKED, 0 FAIL.** Every V1 acceptance item passes. Not part of
these 26 items: off-server backups are done and verified live (D-23, `docs/BACKUPS-OFF-SERVER.md`),
and the panel is public at `panel.abdocloud.com` behind Cloudflare Access (`docs/PANEL-ACCESS.md`).
Still open: the first real application (Phase 12).

| # | Item | Result | What was shown |
|---|---|---|---|
| 1 | Application creation | PASS | `cloudops:app:create` → agent: Linux user, directories, deploy key, pool, site; panel record |
| 2 | Linux user isolation | PASS | `co-v1-accept`, no login shell, directory 0750; it cannot enter `test-laravel` or read its `.env` |
| 3 | PHP-FPM pool | PASS | Own socket, pool user `co-v1-accept`, `open_basedir` = its directory |
| 4 | MySQL database | PASS | `co_v1_accept` |
| 5 | Database user | PASS | Privileges on its database only; the password only in its `.env` |
| 6 | Git deployment | PASS | Release directory, `current` switched |
| 7 | Composer | PASS | As the application user (`vendor/` owned by it) |
| 8 | npm/build where applicable | PASS | Skipped for `laravel/laravel` (no `package-lock.json`); `npm ci` and the Vite build run for `test-laravel` (M3) |
| 9 | Laravel environment | PASS | `APP_KEY` generated once, `.env` 0600, MySQL, migrations run |
| 10 | Storage | PASS | `shared/storage` linked into the release; `storage:link` |
| 11 | Nginx | PASS | CloudOps site; `/up` 200 through Nginx |
| 12 | Domain | PASS (2026-10-09 10:17 UTC) | `v1-accept-test.abdocloud.com` reaches its application from the Internet through Cloudflare (`/up` 200). Its DNS record was created by CloudOps (`dns.record.set`, A to this server, proxied) and deleted after the check (`dns.record.delete`); none is left. Earlier pass (2026-10-08): `abdocloud.com` itself |
| 13 | HTTPS where available | PASS (2026-10-09 10:17 UTC) | End to end: Cloudflare's edge certificate to the visitor, Full (strict) to the origin, the managed Origin CA certificate (`abdocloud.com` + `*.abdocloud.com`, renewed automatically) on the server |
| 14 | Queue worker | PASS | systemd unit as `co-v1-accept`, restarted after the deployment (a job processed without loss across a deployment: `integration-workers.sh`) |
| 15 | Scheduler | PASS | cron ran `schedule:run` as `co-v1-accept` within two minutes |
| 16 | Successful release | PASS | A second deployment live; workers restarted |
| 17 | Failed release | PASS | Never live: `current` unchanged, the site still healthy |
| 18 | Automatic rollback | PASS | Fails after the switch → `rolled_back` to the previous release, not rebuilt |
| 19 | Logs | PASS | `logs.read` of the application's Nginx access log, secrets masked |
| 20 | Backup | PASS | Database and `shared/`, checksummed — **on this server only** (D-23) |
| 21 | Restore | PASS | Deleted rows back, application healthy |
| 22 | Agent authorization | PASS | `nobody` and a stranger in group `cloudops` refused; the panel user served |
| 23 | Agent deny rules | PASS | No shell operation; nothing outside CloudOps; fixed log sources; reserved names |
| 24 | CloudForge ownership protection | PASS | `/etc/nginx` and the firewall unchanged by the whole run; nothing on 443 |
| 25 | Panel authentication | PASS | `integration-auth.sh`: password and TOTP, CSRF, lockouts, no fixation, Deploy now, backups from the UI |
| 26 | Panel ↔ agent communication | PASS | `cloudops:agent:check` as the panel user: ready |

The individual suites, on the same build: M1 40/40, M2 60/60, panel ↔ agent 13/13, M3 72/72,
webhooks 29/29, sign-in and UI 40/40, databases 46/46, workers 40/40, logs and backups 50/50.
