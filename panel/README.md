# panel/ — CloudOps panel (Laravel)

**Status: Phases 7–11 (deployments, webhooks, sign-in with 2FA, UI, databases, workers, logs, local backups, health) — VERIFIED ON VPS, 2026-10-08.** The panel is installed
on the CloudOps server for the unprivileged user `cloudops`, talks to the agent through its Unix
socket, and is served by Nginx on **`127.0.0.1:8090` only**: reachable from the server itself or
an SSH tunnel (`ssh -L 8090:127.0.0.1:8090 …`), never from the network. Phase 8 gives it a
hostname behind Cloudflare Access.

Laravel 13 on PHP 8.3. MySQL 8.0 on the same server, database `cloudops_panel`.

## What exists

| Part | |
|---|---|
| `app/Agent/AgentClient.php` | The protocol client: one JSON line per connection, parameters always a JSON object, full writes, a 16 MiB response cap, the response id checked, socket warnings turned into typed exceptions (`AgentUnavailable`, `AgentTimeout`, `AgentProtocolError`, `AgentError` with the agent's error code). Exception messages never contain parameters |
| `app/Agent/Agent.php` | Typed operations (prerequisites, hostnames, applications, deploy, revert, deployments, environment, deploy key, repository check); every call is recorded in `audit_events` |
| `app/Deployments/Deployer.php`, `app/Jobs/RunDeployment.php` | Deployments are recorded `pending`, run by the queue worker (queue `deployments`, never retried, a delivered-twice job never deploys twice) and the agent's record is copied back |
| `POST /hooks/{github,gitlab}/{slug}` | The only public route (Phase 8). GitHub `X-Hub-Signature-256` (HMAC-SHA256 of the raw body) or GitLab `X-Gitlab-Token`, compared in constant time with the application's secret (stored **encrypted**). An unknown application and a bad signature get the same 403; nothing is stored before the signature is verified; payloads are never stored; a replayed delivery id is refused; only pushes to the application's branch deploy; branch deletions are ignored; 1 MiB limit; 30 deliveries a minute; no session, cookie or CSRF token. Migrations run on a webhook deployment only if the owner turned on `migrate_on_deploy` |
| `php artisan cloudops:deploy SLUG [--ref=] [--migrate] [--no-assets] [--queue]` | Deploy now; prints the steps; exit 1 when the release did not go live |
| `php artisan cloudops:deploy:list SLUG`, `cloudops:deploy:revert SLUG [RELEASE]` | The agent's history and retained releases; revert without a rebuild |
| Sign-in | Password, then a TOTP code or a recovery code, both mandatory; enrolment only on the server's terminal (`cloudops:owner:create`, `cloudops:owner:reset-2fa`); per-account and per-address limits; strict CSP (no script), `SameSite=Strict`, 60-minute sessions |
| UI | Dashboard, applications (create, show, delete), Deploy now, deployments with the masked log, revert, database (create, new password, drop) |
| `php artisan cloudops:db SLUG [ACTION]` | The application's MySQL database: `status` (default), `create`, `rotate`, `delete --confirm=SLUG`; passwords go to its `.env` only |
| `php artisan cloudops:workers SLUG [--count=N] [--queues=a,b] [--restart] [--scheduler=on/off]` | Queue workers and the scheduler of an application |
| Logs, backups, health | Logs page per application (read and masked by the agent); *Back up now* and *Restore* (typed name) as queued tasks with their outcome; `cloudops:monitor` every five minutes (health path through Nginx and workers) and `cloudops:backup --all` every night, run by `cloudops-panel-scheduler.timer` |
| `php artisan cloudops:app:webhook SLUG [--rotate]` | The webhook endpoints and secret (shown on the owner's terminal only) |
| `php artisan cloudops:agent:check` | `system.prerequisites.read` as a table; exit 0 ready, 1 not ready, 2 refused/unreachable |
| `php artisan cloudops:owner:create EMAIL` | The single V1 owner account (password prompted, ≥ 16 characters, hashed). No public sign-up |
| Data model | `servers` (from the first migration), `applications` (`php_version`, nullable `node_version`), `hostnames`, `deployments`, `audit_events` |

The panel never executes a command: no `exec`, `shell_exec`, `system`, `passthru`, `proc_open`,
`popen`, `pcntl_exec` or backtick operator anywhere in `app/` (enforced by `tests/Unit/ArchTest.php`).

## On the server

`scripts/install-panel.sh --apply --tarball panel.tgz --sha256 HEX` (root):

```text
/srv/cloudops/panel/            0710 cloudops:www-data (Nginx may traverse, not list)
├── releases/<id>/              0710; public/ readable by www-data, everything else private
├── current -> releases/<id>
└── shared/.env (0600), shared/storage/, shared/tmp/
/etc/cloudops/panel/php-fpm.conf, cloudops-panel-fpm.service   the panel's own PHP-FPM master; pool as cloudops
cloudops-panel-worker.service                                  queue worker (deployments), as cloudops
/etc/cloudops/nginx/sites/_panel.conf                          listen 127.0.0.1:8090 only
```

- MySQL user `cloudops_panel@localhost` is **`IDENTIFIED WITH auth_socket AS 'cloudops'`**: the panel
  connects through the socket as its OS user and **no database password exists**.
- `APP_KEY` is generated once, only while empty; never on later releases.
- Composer and artisan run as `cloudops`, never as root, with umask 027: the configuration cache
  (it holds `APP_KEY`) is never world-readable.
- `www-data` is never added to the `cloudops` group: that group opens the agent socket.

Tests on the server: `integration-panel.sh` (panel ↔ agent, 13 checks) and
`integration-webhook.sh` (signed webhooks and queued deployments through 127.0.0.1:8090, 29 checks).

## Tests and CI

`vendor/bin/pint --test`, `vendor/bin/phpstan analyse` (Larastan, level 6), `vendor/bin/pest`.
Unit tests use a fake agent on a real Unix socket (forked child) and validate every request the
panel builds against `contracts/` with opis/json-schema. Feature tests run against MySQL 8.0 in CI.
