# panel/ — CloudOps panel (Laravel)

**Status: Phase 5 (panel ↔ agent) — VERIFIED ON VPS, 2026-10-08.** The panel is installed on the
CloudOps server for the unprivileged user `cloudops`, talks to the agent through its Unix socket,
and is **not reachable over the network** (no web site before Phase 6, no public hostname before
Phase 8).

Laravel 13 on PHP 8.3. MySQL 8.0 on the same server, database `cloudops_panel`.

## What exists

| Part | |
|---|---|
| `app/Agent/AgentClient.php` | The protocol client: one JSON line per connection, parameters always a JSON object, full writes, a 16 MiB response cap, the response id checked, socket warnings turned into typed exceptions (`AgentUnavailable`, `AgentTimeout`, `AgentProtocolError`, `AgentError` with the agent's error code). Exception messages never contain parameters |
| `app/Agent/Agent.php` | Typed operations (`prerequisites()`); every call is recorded in `audit_events` |
| `php artisan cloudops:agent:check` | `system.prerequisites.read` as a table; exit 0 ready, 1 not ready, 2 refused/unreachable |
| `php artisan cloudops:owner:create EMAIL` | The single V1 owner account (password prompted, ≥ 16 characters, hashed). No public sign-up |
| Data model | `servers` (from the first migration), `applications` (`php_version`, nullable `node_version`), `hostnames`, `deployments`, `audit_events` |

The panel never executes a command: no `exec`, `shell_exec`, `system`, `passthru`, `proc_open`,
`popen`, `pcntl_exec` or backtick operator anywhere in `app/` (enforced by `tests/Unit/ArchTest.php`).

## On the server

`scripts/install-panel.sh --apply --tarball panel.tgz --sha256 HEX` (root):

```text
/srv/cloudops/panel/            0750 cloudops
├── releases/<id>/              the code
├── current -> releases/<id>
└── shared/.env (0600), shared/storage/
```

- MySQL user `cloudops_panel@localhost` is **`IDENTIFIED WITH auth_socket AS 'cloudops'`**: the panel
  connects through the socket as its OS user and **no database password exists**.
- `APP_KEY` is generated once, only while empty; never on later releases.
- Composer and artisan run as `cloudops`, never as root.

Phase 5 test on the server: `sudo bash agent/test/integration-panel.sh` (12 checks).

## Tests and CI

`vendor/bin/pint --test`, `vendor/bin/phpstan analyse` (Larastan, level 6), `vendor/bin/pest`.
Unit tests use a fake agent on a real Unix socket (forked child) and validate every request the
panel builds against `contracts/` with opis/json-schema. Feature tests run against MySQL 8.0 in CI.
