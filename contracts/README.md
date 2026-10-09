# contracts/ — interfaces shared by the panel and the agent

**Status (Phase 3): DESIGNED and machine-validated.** Every schema compiles, every example in
`examples/` is checked by the agent's test suite, and the catalogue is the agent's allowlist.
Operations become `implemented` one by one in later phases; the catalogue records which.
Phases 14 to 22 are the hosting-platform milestones M4 to M12 (phase = milestone + 10): the
`filesystem.*` operations of the File Manager are phase 15 (M5). The `dns.*` operations and `tls.zone.remove`
are phase 14 (M4): one Cloudflare token per managed domain, restricted to that domain
(`dns.zone.connect` takes it as a secret parameter, masked in the audit log, and it is never
returned), and only records CloudOps created are ever changed. The `backup.remote.*` operations are phase 21 (M11, D-23):
the off-server storage settings (Cloudflare R2) come from the panel with each call, the access key
id, the secret and the recovery key as secret parameters; backups are encrypted (age) before they
leave the server.

These files are the single source of truth. The Go agent embeds them (a test fails if its
embedded copy differs from this directory); the Laravel panel's tests validate every request it
builds against them. Nothing defines an operation, a parameter or an error code anywhere else.

| File | What it defines |
|---|---|
| [`catalogue.json`](catalogue.json) | The **complete, finite** operation list: name, phase, status, mutating or not, allowed roles, timeout, secret parameters, idempotency. Also the names that are **never** offered |
| [`schemas/envelope.schema.json`](schemas/envelope.schema.json) | Wire protocol: request, response, error, error codes |
| [`schemas/common.schema.json`](schemas/common.schema.json) | Value types (slug, hostname, Git URL, ref, release id, …) and the records: application, deployment, deployment step, backup |
| [`schemas/operations.schema.json`](schemas/operations.schema.json) | `<operation>.params` and `<operation>.result` for every operation |
| [`ownership.json`](ownership.json) | What CloudOps owns (paths, users, units, databases) and the **deny list** (everything CloudForge or the OS owns) |
| [`examples/`](examples/) | Valid and deliberately hostile requests and responses; file names say which must pass |

## 1. Operation naming

`<area>.<object>[.<verb>]`, lower-case dotted words, 2–4 segments (`system.prerequisites.read`,
`app.create`, `deploy.run`). Read-only operations end in `.read`, `.list`, `.status` or `.check`.
There is **no generic operation**: names such as `shell.*`, `exec`, `command.*`, `sudo`,
`docker.*`, `firewall.*`, `apt.*`, `nginx.conf.*` are listed under `never_offered` and a test
fails if one ever appears in the catalogue.

## 2. Wire protocol

- Transport: the Unix stream socket `/run/cloudops/agent.sock`, mode `0660`, owner
  `root:cloudops`. **Never TCP, never HTTP.**
- One request per connection: the client writes **one JSON object and a newline**; the agent
  answers with one JSON object and a newline, then closes.
- Limits: request at most **256 KiB**; the request must arrive within **10 s**; each operation has
  its own timeout (catalogue `timeout_seconds`). Exceeding a limit returns `request_too_large` or
  `timeout`.
- Request: `{"v":1, "id":"…", "op":"…", "params":{…}}`. Response:
  `{"v":1, "id":"…", "ok":true, "result":{…}}` or `{"v":1, "id":"…", "ok":false, "error":{…}}`.

## 3. Error model

| Code | Meaning |
|---|---|
| `bad_request` | Not JSON, or not a valid envelope |
| `request_too_large` | Over the size limit |
| `unsupported_version` | `v` is not 1 |
| `unknown_operation` | Not in the catalogue as `implemented` (includes every `never_offered` name) |
| `invalid_params` | Parameters fail the operation's schema, or an agent-side check (e.g. `confirm` ≠ `slug`) |
| `unauthorized` | The caller's identity is not an authorised CloudOps caller |
| `forbidden` | Authorised caller, but its role may not run this operation |
| `denied_resource` | The operation would touch something CloudOps does not own (CloudForge-owned hostname, path, unit, …) |
| `not_found` / `conflict` / `precondition_failed` / `busy` | State errors (`busy`: another mutation of the same application is running) |
| `timeout` | The operation exceeded its timeout |
| `operation_failed` | The operation ran and failed; `details` says which step |
| `internal` | Unexpected agent error; details are in the audit log, never in the response |

Messages never contain a secret, a stack trace or a raw command line.

## 4. Authentication and authorization

- **Authentication is the kernel's.** The agent reads the caller's uid, gid and pid with
  `SO_PEERCRED`. There is no token, password or header: nothing to steal or replay, and nothing
  secret on the panel's side.
- Two layers: the socket's file mode lets only `root` and the `cloudops` group connect; the agent
  then maps the peer **uid** to a role — `panel` (the configured panel user, `cloudops`) or `root`
  (uid 0). Any other uid is `unauthorized`, even if it is in the `cloudops` group.
- Each catalogue entry lists the roles that may call it; others get `forbidden`.

## 5. Ownership and the deny list

`ownership.json`. CloudOps writes a path only if it matches `owned` **and** nothing in `denied`
(the one exception is `/etc/nginx/conf.d/zz-cloudops.conf`). In the agent, every file write goes
through one function that enforces this; a test covers every deny-list entry. Users, units,
databases and Nginx site files must match the `owned.names` patterns. CloudForge's resources are
recognised by the markers in `denied.cloudforge_markers`; a hostname served by any
non-CloudOps Nginx file is `denied_resource` for CloudOps.

**A resource CloudOps does not own is never CloudOps drift**: it is read for conflict detection
at most, and never "corrected".

## 6. Models

### Application (`common.schema.json#/$defs/application`)

Recorded by the agent in `/var/lib/cloudops/apps/<slug>.json` (no secrets). The panel keeps its
own copy plus encrypted secrets.

| Field | |
|---|---|
| `slug` | `^[a-z][a-z0-9-]{1,24}[a-z0-9]$` |
| `type` | `laravel` or `php` |
| `php_version` | V1: `8.3`. Version-aware everywhere |
| `node_version` | `null` (global Node.js 24) or `"24"` |
| `hostnames` | 1–10; the first is the primary |
| `document_root` | `public` (Laravel) or `.` |
| `health_path` | default `/up` (Laravel), `/` (PHP) |
| `repository` | `{url, branch}`; `https://` without credentials or `git@host:path` |
| `linux_user` | `co-<slug>` |
| `current_release`, `database`, `workers`, `scheduler` | runtime state |

### Domain

A hostname belongs to exactly one application and one product. `app.create` refuses a hostname
that any non-CloudOps Nginx file serves (`denied_resource`) or that another CloudOps application
has (`conflict`). V1 sites are HTTP; TLS arrives with `cert.issue` (Phase 8).

### PHP runtime

| | |
|---|---|
| Master | `cloudops-php<ver>-fpm.service`, `/usr/sbin/php-fpm<ver> --fpm-config /etc/cloudops/php/<ver>/php-fpm.conf`; started with the first pool of that version, stopped with the last |
| Pool | `/etc/cloudops/php/<ver>/pool.d/<slug>.conf`, runs as `co-<slug>` |
| Socket | **`/run/cloudops/php/<ver>/<slug>.sock`**, owner `www-data`, mode 0660 |
| Limits | `pm = ondemand`, `max_children = 5`, `process_idle_timeout = 10s`, `max_requests = 500`, `request_terminate_timeout = 60s`, `memory_limit = 256M` |
| Isolation | `open_basedir` = the application directory; uploads, sessions and temp files in its `tmp/` |
| Reload | graceful (`SIGUSR2`); deployments never reload PHP-FPM (`$realpath_root`, D-09) |

### Database

`co_<slug>` and user `co_<slug>@localhost` with a generated password that the agent writes to
`shared/.env` and never returns. The agent connects as `cloudops_admin` through `auth_socket`
(no password anywhere), limited to `co\_%` databases. MySQL `root` is never used for
application work.

### Release, deployment and rollback

```text
/srv/cloudops/apps/<slug>/
├── releases/<release-id>/     one directory per deployment (release id = deployment id)
├── current -> releases/<id>   switched atomically (symlink + rename)
├── shared/.env, shared/storage/
├── logs/  tmp/  .cache/  .ssh/
```

Deployment statuses: `pending`, `running`, `successful` (live), `failed` (**never went live**;
`current` untouched), `rolled_back` (went live, failed the post-switch check, `current` returned
to the previous release). Rollback **re-points `current`; it never rebuilds** the old release.
Records: `/var/lib/cloudops/deployments/<slug>/<id>.json`; logs:
`/srv/cloudops/apps/<slug>/logs/deploy-<id>.log` (masked).

Every build command (git, Composer, npm, artisan) runs **as the application user**, in the
release directory, with a clean environment, never as root.

### Workers and scheduler

Workers: systemd template `cloudops-<slug>-worker@.service`, instances `@1…@4`, running
`php<ver> artisan queue:work` from `current` as `co-<slug>`, restarted gracefully after each
switch. Scheduler: `/etc/cron.d/cloudops-<slug>` running `schedule:run` every minute as
`co-<slug>`. Application users can control none of them.

### Audit

One JSON line per request in `/var/log/cloudops/agent-audit.log` (root, 0600, rotated by the
agent): `time`, `request_id`, `caller {uid, user, pid}`, `op`, `params` (secret parameters
replaced by `"***"`), `outcome`, `error_code`, `duration_ms`. Refusals — unauthorised callers,
unknown operations, invalid parameters, denied resources — are audited like successes.

### Panel data model (Phase 5; deployments and webhooks Phase 7)

| Table | Key columns |
|---|---|
| `servers` | `id`, `name`, `agent_socket`, `cloudforge_target` (nullable). **Present from the first migration**, even with one server, so multi-server is additive |
| `applications` | `id`, `server_id`, `slug`, `type`, `php_version`, `node_version` (**nullable**), `document_root`, `health_path`, `repository_url`, `repository_branch`, `webhook_secret` (**encrypted** with the panel's `APP_KEY`), `migrate_on_deploy`, `status`, `current_release` |
| `hostnames` | `id`, `application_id`, `hostname` (unique), `is_primary` |
| `deployments` | `id`, `application_id`, `agent_deployment_id` (null while `pending`), `status` (`pending`, `running`, then the agent's `successful` / `failed` / `rolled_back`), `trigger` (`manual`, `webhook`, `revert`), `ref`, `commit`, `release`, `migrate`, `build_assets`, `requested_by`, `error_step`, `error_message`, `steps` (JSON copy of the agent's steps), `started_at`, `finished_at` |
| `webhook_deliveries` | `application_id`, `provider`, `delivery_id` (unique per provider: replays are refused), `event`, `outcome`, `deployment_id`. Payloads are never stored |
| `audit_events` | panel-side audit of who asked for what |

The agent's records are authoritative for server state; the panel mirrors them and adds what the
agent never stores (users, encrypted secrets, history).

## 7. Idempotency

Read operations are free of side effects. Mutations state their behaviour in the catalogue:
creating something that exists is `conflict`, deleting something absent is `not_found`,
"apply" operations converge to the requested state. A mutation that fails part-way undoes what
that call created. Mutations of one application are serialised; a concurrent one is `busy`.
