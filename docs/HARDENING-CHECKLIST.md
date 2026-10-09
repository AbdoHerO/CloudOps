# CloudOps — hardening checklist (Phase 13)

State on 2026-10-08, agent 0.8.0, on the CloudOps server (`always-free-arm`, machine-id
806b55f5d924). Each item says how it is evidenced. **BLOCKED** items wait on the owner; they are
not counted as done.

| # | Item | Status | Evidence |
|---|---|---|---|
| 1 | Cloudflare Access policy reviewed | Done (2026-10-09) | Application **CloudOps panel** on `panel.abdocloud.com`, policy **Owner** (Allow, Include Emails: the owner's three addresses), One-time PIN; the panel re-checks the Access token on every request through the public site and refuses everything while Access is not configured; direct-to-origin requests refused with no, forged or team-signed non-application tokens (`PANEL-ACCESS.md`) |
| 2 | Webhook signature, replay and rate-limit tests | Done | `integration-webhook.sh` 29/29 on the server; `WebhookTest` (CI): bad, missing and foreign signatures, unknown application answered alike, replayed delivery refused, 30/min limit, no session or CSRF |
| 3 | `open_basedir` per pool | Done | Every application pool: its own directory (`integration-m2.sh`, `acceptance-v1.sh` item 3); the panel pool: the panel tree, the agent socket and the MySQL socket |
| 4 | Resource limits on every CloudOps unit | Done | `cloudops-agent` 2 GiB / 150 % / 512 tasks; `cloudops-php8.3-fpm` (all application pools) 6 GiB / 180 % / 2048 tasks — the running master's cgroup `memory.max` is 6442450944; `cloudops-panel-fpm` 1 GiB / 100 % / 256; `cloudops-panel-worker` and `-scheduler` 512 MiB / 100 % / 64; application workers 512 MiB / 50 % / 64 |
| 5 | Periodic conflict scan (hostnames, ports, the Nginx include) | Done | `cloudops:scan` hourly and on the dashboard: a hostname served by more than one configuration, an application hostname its site no longer serves, the CloudOps include, Nginx itself (`ConflictScanTest`); the agent re-checks the include on every Nginx operation and refuses a hostname another configuration serves (`integration-m2.sh`) |
| 6 | A documented and tested uninstall | **Dry run tested; full run BLOCKED** | `scripts/uninstall.sh --dry-run` on the server lists every resource and changes nothing (fingerprints of `/etc/cloudops`, `/etc/nginx`, units, `/srv/cloudops`, `/var/lib/cloudops`, MySQL accounts and units identical before and after); `--apply` refuses without `--confirm=uninstall-cloudops`. Running it for real would destroy the verified installation: it needs a disposable server (a CloudForge action) |
| 7 | Scheduled restore drills | **Partly** | Every restore verifies every checksum before changing anything, and checks the restored website's health (the safety backup is put back on failure). Drills restore into the live test application: `integration-backup.sh`, `acceptance-v1.sh` item 21, and the R2 drill of `integration-remote.sh` (a copy brought back from R2 and restored, also across a new recovery key). The static integration website restores from R2 too (`acceptance-static.sh`). Still open: a drill on a fresh second server, which needs a disposable server (a CloudForge action) |
| 8 | Capacity limits | Done | `max_applications` (20) and `max_workers` (12) enforced by the agent (`app.create`, `worker.apply`); `system.capacity.read` and the dashboard warn on memory, swap, disk, counts and the PHP-FPM cap (unit tests; hosting suite) |
| 9 | Repository secret scan | Done | `scripts/secret-scan.sh --history` in CI on every push: token shapes, private keys and forbidden files (`.env`, keys, `*.pem`), in every commit; prints locations only |
| 10 | Reinstall over a running installation | Done | `install-agent.sh --apply` and `install-panel.sh --apply` re-run on the live server for 0.8.0: both `verified`, `APP_KEY` of the panel kept, the panel migrated, every application kept serving, then all suites green |

| 11 | Certificate lifecycle | Done | Managed-domain certificates (domain + wildcard, deeper names their own), keys root 0600 made on the server, CloudOps' own token (root 0600, IP-limited), daily `cloudops-tls-renew.timer`, atomic switch kept only when `nginx -t` accepts it, failures leave the working certificate (`docs/CERTIFICATES.md`, `integration-tls.sh`) |

## Host verification (2026-10-08, read-only, on the server)

| Area | Observed | Verdict |
|---|---|---|
| Permissions | `/srv/cloudops` root 0755, `apps/` root 0711, each application `co-<slug>` 0750; `/etc/cloudops/agent.json` root 0600; `/var/lib/cloudops/backups` root 0700; `/var/log/cloudops` root 0750, audit log root 0600; panel `.env` cloudops 0600; no world-writable file and no setuid file under `/srv/cloudops`, `/etc/cloudops`, `/var/lib/cloudops` | ok |
| System users | `cloudops` and `co-<slug>` only, all `/usr/sbin/nologin`; `cloudops` in no other group; `www-data` not in `cloudops` | ok |
| systemd services | `cloudops-agent`, `cloudops-php8.3-fpm`, `cloudops-panel-fpm`, `cloudops-panel-worker` active, `cloudops-panel-scheduler.timer` waiting; each with memory, CPU and task limits (item 4); the distribution `php8.3-fpm` inactive | ok |
| PHP-FPM isolation | one pool per application as its user, own socket `www-data` 0660, `open_basedir`, `clear_env`; another application's PHP cannot read its files or the agent configuration (hosting suite) | ok |
| Nginx isolation | sites only in `/etc/cloudops/nginx/sites`, one bridge include; `nginx -t` before every reload; `disable_symlinks if_not_owner`; one hostname, one owner | ok |
| Agent socket | `/run/cloudops/agent.sock` root:cloudops 0660; no TCP listener of the agent | ok |
| MySQL | `bind_address` and `mysqlx_bind_address` 127.0.0.1 (ports 3306 and 33060 on loopback only); application users without global privileges | ok |
| Firewall | input allows 22 and 80 only (plus the cloud metadata rules); 443 closed; unchanged by every test run | ok (CloudForge-owned) |
| Listeners | 22, 80 public; 3306, 33060, 8090 loopback; **rpcbind on 111** (host image default; the firewall does not let it in) | note: CloudForge/host decision whether to disable rpcbind |
| Swap | 4 GiB `/swapfile`, `vm.swappiness` 10 | ok |
| SSH | password and keyboard-interactive authentication off, public keys only; **`PermitRootLogin without-password` and `X11Forwarding yes`** (host defaults) | note: CloudForge/host decision (`PermitRootLogin no`, `X11Forwarding no`); CloudOps does not manage sshd |
| Logs | root processes write only under `/var/log/cloudops`; logrotate as the application user for its own logs | ok |
| Secrets | none in the repository (CI scan), in the audit log, journal, deployment, Nginx, PHP or panel logs (H25) | ok |
| Backups | local and in Cloudflare R2 (encrypted with age), checksummed, restores verified live (D-23 done 2026-10-09) | ok |
| Unattended upgrades | enabled | ok (host-owned) |
| Docker, Jenkins, Apache | none installed | ok |
| CloudForge boundary | `/etc/nginx`, the firewall, Docker, Jenkins and port 443 fingerprinted before and after every suite: unchanged | ok |
| Uninstall | dry run verified (item 6); full run needs a disposable server | blocked |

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
| Panel: mandatory TOTP enrolled on the terminal only, rate-limited sign-in, strict CSP with no script, `SameSite=Strict`, CSRF, no session fixation | `integration-auth.sh` 49/49, `AuthTest` |
| The panel never sees an application secret: the `.env` is edited masked (`app.env.read`, `preserve_masked`); database passwords are never returned | `HostingPagesTest`, `integration-auth.sh` (the environment page holds neither APP_KEY nor the database password), H25 |
| One application cannot reach another: files, `.env`, database, workers | hosting suite isolation checks, H23 |
| `www-data` is never in the `cloudops` group (no path from Nginx to the agent socket) | `install-panel.sh --verify` |
