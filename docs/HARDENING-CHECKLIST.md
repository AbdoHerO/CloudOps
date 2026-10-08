# CloudOps — hardening checklist (Phase 13)

State on 2026-10-08, agent 0.7.1, on the CloudOps server (`always-free-arm`). Each item says how
it is evidenced. **BLOCKED** items wait on the owner; they are not counted as done.

| # | Item | Status | Evidence |
|---|---|---|---|
| 1 | Cloudflare Access policy reviewed | **BLOCKED** (Phase 8: no panel hostname yet) | The panel verifies the Access JWT itself once configured (`VerifyCloudflareAccess`, unit-tested: wrong key, audience, issuer, expiry, unknown key id, `alg` other than RS256 all refused) |
| 2 | Webhook signature, replay and rate-limit tests | Done | `integration-webhook.sh` 29/29 on the server; `WebhookTest` (CI): bad, missing and foreign signatures, unknown application answered alike, replayed delivery refused, 30/min limit, no session or CSRF |
| 3 | `open_basedir` per pool | Done | Every application pool: its own directory (`integration-m2.sh`, `acceptance-v1.sh` item 3); the panel pool: the panel tree, the agent socket and the MySQL socket |
| 4 | Resource limits on every CloudOps unit | Done | `cloudops-agent` 2 GiB / 150 % / 512 tasks; `cloudops-php8.3-fpm` (all application pools) 6 GiB / 180 % / 2048 tasks — the running master's cgroup `memory.max` is 6442450944; `cloudops-panel-fpm` 1 GiB / 100 % / 256; `cloudops-panel-worker` and `-scheduler` 512 MiB / 100 % / 64; application workers 512 MiB / 50 % / 64 |
| 5 | Periodic conflict scan (hostnames, ports, the Nginx include) | Done | `cloudops:scan` hourly and on the dashboard: a hostname served by more than one configuration, an application hostname its site no longer serves, the CloudOps include, Nginx itself (`ConflictScanTest`); the agent re-checks the include on every Nginx operation and refuses a hostname another configuration serves (`integration-m2.sh`) |
| 6 | A documented and tested uninstall | **Dry run tested; full run BLOCKED** | `scripts/uninstall.sh --dry-run` on the server lists every resource and changes nothing (fingerprints of `/etc/cloudops`, `/etc/nginx`, units, `/srv/cloudops`, `/var/lib/cloudops`, MySQL accounts and units identical before and after); `--apply` refuses without `--confirm=uninstall-cloudops`. Running it for real would destroy the verified installation: it needs a disposable server (a CloudForge action) |
| 7 | Scheduled restore drills | **Partly** | Every restore verifies every checksum before changing anything; the drill (`integration-backup.sh`, `acceptance-v1.sh` item 21) restores data, files and `.env` into the live application and a dump into a scratch database (matching `CHECKSUM TABLE`). A scheduled drill on a fresh server needs off-server backups (D-23) and a second server |

## Security properties (all phases)

| Property | Evidence |
|---|---|
| The agent is reachable only through `/run/cloudops/agent.sock` (`root:cloudops 0660`), never TCP | `install-agent.sh --verify`; `integration-m1.sh` |
| Only the panel user and root are served (`SO_PEERCRED`); `nobody` and a stranger in group `cloudops` are refused and audited | `integration-m1.sh`, `integration-panel.sh`, acceptance item 22 |
| No generic command operation; only allowlisted operations with schema-validated parameters and results | `integration-m1.sh` (every planned operation unknown), acceptance item 23 |
| Commands: absolute allowlisted paths only, never a shell, build steps as the application user | `internal/system` tests (shells can never be allowlisted) |
| Nothing outside CloudOps' ownership is changed; `/etc/nginx` only through `zz-cloudops.conf`; the firewall never | Every integration test compares `/etc/nginx` and `nft list ruleset` before and after; acceptance item 24 |
| Root never reads or writes through an application's symlink | `fsx.ReadNoFollow` (`openat(O_NOFOLLOW)`, no FIFOs) for application-owned files; writes check the resolved parent; Nginx and PHP-FPM masters log only to root-owned directories (`integration-backup.sh`) |
| Secrets never logged: `.env` values masked in deployment logs and log views; secret parameters masked in the audit log; generated passwords never returned | `integration-m3.sh`, `integration-db.sh`, `integration-backup.sh` |
| MySQL: no password anywhere except application users'; `cloudops_admin` limited to `co\_%` and unable to change other accounts | `setup-mysql.sh --verify` (15/15), `integration-db.sh` |
| Panel: mandatory TOTP enrolled on the terminal only, rate-limited sign-in, strict CSP with no script, `SameSite=Strict`, CSRF, no session fixation | `integration-auth.sh` 40/40, `AuthTest` |
| `www-data` is never in the `cloudops` group (no path from Nginx to the agent socket) | `install-panel.sh --verify` |
