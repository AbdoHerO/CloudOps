# CloudOps server state — panel.erraghikarima.com (direct mode)

Every change made to this server for CloudOps, with how to undo it. Branch `no-cloudflare-access`
(direct mode, `docs/PANEL-ACCESS.md` §7). The abdocloud.com server has its own record
(`CLOUDOPS-SERVER-STATE.md`); nothing here touches it.

| | |
|---|---|
| Server | Oracle Cloud, CloudForge project "Karima Erraghi", instance `always-free-arm`, af-casablanca-1 |
| Identity | 51.170.136.47, hostname `always-free-arm`, machine-id `94b9771e38c2…`, SSH host key ED25519 `SHA256:tHE2g/1ZD0kTI96mPZciKvYat+qeYHfspheNrWPwoTc` (as saved by CloudForge) |
| System | Ubuntu 24.04.5 LTS, aarch64, 2 OCPU, 11 GiB, 193 GB disk |
| Panel | https://panel.erraghikarima.com, direct mode (no Cloudflare Access), password-only sign-in (authenticator off at the owner's request), "Remember this device" 30 days, owner `erraghikarima@gmail.com` |
| Installed | 2026-11-16, agent 0.17.0 (built from `0da6543`, SHA-256 `f1662506…dd448b`), panel `cloudops-panel-1f1c402.tgz` (panel tree of `1f1c402` = `0da6543`, SHA-256 `a31d0598…f32f`) |

## Changes, in order (2026-11-16 UTC)

| # | Change | How | Undo |
|---|---|---|---|
| 1 | Host firewall: TCP 80 and 443 accepted (iptables, comment "CloudForge managed service"); SSH unchanged. Oracle's security list already allowed 22/80/443 | CloudForge `host_firewall_open` | CloudForge `host_firewall_close` 80, 443 |
| 2 | `bootstrap-host.sh --apply`: 43 packages (PHP 8.3 + extensions, MySQL 8.0 on 127.0.0.1 with root on auth_socket, Node.js 24.22.3 from NodeSource pinned to `nodejs` only, Composer 2.11.2 in /usr/local/bin), distro php8.3-fpm disabled, 4 GiB `/swapfile`, `vm.swappiness=10`. 0 warnings; reports in `/var/log/cloudops-bootstrap/20261116T145756Z` | the reviewed script | `docs/BOOTSTRAP.md` §9 |
| 3 | Nginx 1.24.0-2ubuntu7.19 (Ubuntu's package, `apt-get install --no-install-recommends nginx`): native Nginx owns :80/:443, as CloudOps requires (baseline A2). Installed with apt instead of CloudForge's Ansible Nginx profile: same native Nginx, without adding Ansible to the server | apt | `apt-get purge nginx nginx-common` (after removing CloudOps) |
| 4 | `setup-mysql.sh --apply`: `cloudops_admin@localhost` (auth_socket as root), `debian-sys-maint` moved to auth_socket, `GRANT SYSTEM_USER` to `cloudops_panel`. The first run stopped at the last grant (the panel's account did not exist yet); re-run after the panel install, verified | the script | `scripts/uninstall.sh` |
| 5 | `install-agent.sh --apply`: `/usr/local/sbin/cloudops-agent` 0.17.0, `cloudops-agent.service`, `cloudops-tls-renew.timer` (daily), socket `/run/cloudops/agent.sock root:cloudops 0660`, no network listener | the script | `scripts/uninstall.sh` |
| 6 | Origin CA token (`Zone · SSL and Certificates · Edit`, erraghikarima.com only, client IP 51.170.136.47) in `/etc/cloudops/cloudflare-token` root 0600 (sent over SSH stdin, never on a command line) | `install /dev/stdin` | delete the file; revoke the token in Cloudflare |
| 7 | Certificate `zone-erraghikarima.com` (`erraghikarima.com`, `*.erraghikarima.com`), Origin CA, until 2027-11-16, renewed by the agent; `/etc/cloudops/nginx/cloudflare-realip.conf` written | `cloudops-agent call tls.zone.add` | `tls.zone.remove`, or `scripts/uninstall.sh` |
| 8 | `install-panel.sh --apply --public-ip 51.170.136.47 --public-hostname panel.erraghikarima.com --owner-emails erraghikarima@gmail.com --access-mode direct --remember-days 30`: release under `/srv/cloudops/panel`, database `cloudops_panel` (auth_socket), FPM/worker/scheduler units, `_panel.conf` (127.0.0.1:8090) and `_panel-public.conf` (HTTPS, only Cloudflare's addresses: a direct connection to the IP gets 403). `--verify` passed | the script | `scripts/uninstall.sh` |
| 9 | Cloudflare DNS: `panel.erraghikarima.com A 51.170.136.47`, proxied, comment "CloudOps panel (direct mode), 2026-11-16" (record id `d5715ca1374809ff6a0b7f79b52b13a5`). The apex (Hostinger, 2.57.91.91) and `www` were not touched | Cloudflare API with the DNS token, from the server | delete that record |
| 10 | DNS token (`Zone · DNS · Edit`, erraghikarima.com only, client IP 51.170.136.47) connected to the managed domain erraghikarima.com: `/etc/cloudops/dns/erraghikarima.com.token` root 0600, domain `dns_connected`, verified. Done with the panel's own calls (`Agent::connectDns` + the Domain update of `ManagedDomainController::connect`) from a one-off script run as `cloudops`, deleted afterwards | panel code | Domains page → Disconnect; revoke the token in Cloudflare |
| 11 | Owner setup code issued (`cloudops:setup-code`, valid 24 h, works once); the owner creates the account at `/setup` | artisan | — |
| 12 | At the owner's request, sign-in with the password only (no authenticator): panel release with `CLOUDOPS_TWO_FACTOR=off` (`install-panel.sh --apply ... --two-factor off`), before the owner account existed | the script | `install-panel.sh --apply --two-factor required`, then enrol the authenticator with `cloudops:owner:reset-2fa` |
| 13 | The owner's portfolio (Next.js 16, French `/fr` and English `/en`): private GitHub repository `AbdoHerO/portfolio_karima_erraghi` created from the local project (the owner's 4 uncommitted changes committed first, `bdaaf0f`), branch `master` | `gh repo create --private` | delete the repository |
| 14 | Website `portfolio` (type `nextjs`, user `co-portfolio`, addresses `erraghikarima.com` primary and `www.erraghikarima.com`, `.env` `NEXT_PUBLIC_SITE_URL=https://erraghikarima.com`, no database), created with the panel's own `Provisioner::create` acting as the owner's account (one-off script run as `cloudops`, removed); its deploy key added to the repository **read-only** (GitHub key id 170079527, `SHA256:KxNvBFOgaqO+Bq7gIhYnUr0NqQNXDUFtPwmpu0Q3tNI`) | panel code, `gh repo deploy-key add` | delete the website in the panel; remove the deploy key on GitHub |
| 15 | Deployment #1 (release `20261116T153603Z`, `cloudops:deploy portfolio`): fetch, npm ci, next build, both health checks passed; unit `cloudops-portfolio-web-a.service` | artisan | — |
| 16 | Cloudflare DNS: `erraghikarima.com` A changed from Hostinger's parked page `2.57.91.91` to `51.170.136.47` (proxied; record id `0adbbaf595e366145fee89d57ad433b9`). `www` (CNAME → apex, proxied) unchanged. Hostinger served only a "Parked Domain" page; the zone has no MX/TXT records | Cloudflare API with the DNS token, from the server, only if the record was still 2.57.91.91 | set the A record back to `2.57.91.91` |
| 17 | Portfolio deployment #2 (release `20261116T171211Z`, commit `955eda2` of the portfolio: PSM removed, PMP "in progress", seven projects): every step ok, the previous slot stopped after the switch | `cloudops:deploy portfolio` (artisan) | roll back to `20261116T153603Z` on the website's Deployments page |
| 18 | Panel release `1748429` (MCP access: Settings → MCP access, the `/mcp` endpoint, migration `mcp_tokens`); live check through Cloudflare with a temporary read-only token (initialize, 33 tools, whoami, a change refused 403, 401 once revoked), then the token revoked | `install-panel.sh --apply --tarball cloudops-panel-branch-1748429.tgz --sha256 48f7942f…02de8819` | reinstall the previous release's tarball |
| 19 | Panel release `e371388` (the video guide, `/guide`, linked at the bottom of the sidebar), then the guide's files in `/srv/cloudops/panel/shared/storage/app/guide` (`cloudops:cloudops`, folder 0750, files 0640): `guide.mp4` (sha256 `d7b8a2b6…c08b3cee`), `guide.vtt`, `chapters.json`, `poster.jpg`. `install-panel.sh` verified everything; `/guide` and `/guide/video` answer 302 → `/login` signed out; the CSP has `media-src 'self'`. `storage/app` itself (root 0755, as the installer made it) was briefly given to `cloudops` and put back. The upload folder `~/guide-up` was removed | `install-panel.sh --apply --tarball cloudops-panel-branch-e371388.tgz --sha256 0f59862b…2be3b9b8`; `install -d` / `install -m 0640` as root | reinstall `1748429`; delete the `guide` folder |

Portfolio checks through Cloudflare (2026-11-16): both addresses `/` → 307 `/fr` (French) or `/en` (English
browser), `/fr`, `/en`, `/sitemap.xml`, `/fr/opengraph-image` 200 in 0.4–0.7 s, HTTP → HTTPS, canonical
and sitemap URLs on `https://erraghikarima.com`.

The install files stay in `/home/ubuntu/cloudops-install` (0700: the scripts of `0da6543`, the agent
binary and the panel tarball, no secret), for `--verify` runs and reinstalls.

## Checks (2026-11-16)

| Check | Result |
|---|---|
| `install-panel.sh --verify` | all ok: Cloudflare-only rule, HTTP → HTTPS, request from outside Cloudflare 403, forged Access token / `CF-Connecting-IP` 403, managed certificate served, direct mode |
| Through Cloudflare | `/login` 200 "Sign in · CloudOps", `/` 302 → `/login`, HTTP 301 → HTTPS; with the setup code issued, `/login` → `/setup` |
| Direct to 51.170.136.47 | 403 |
| Cloudflare SSL/TLS mode | Full or Full (strict): HTTPS reaches the panel without a redirect loop. Not changed (the zone also serves the Hostinger site) |
| `setup-mysql.sh --verify`, `install-agent.sh` checks | verified |

## Owner actions

- Create the account at https://panel.erraghikarima.com/setup with the setup code (then sign in
  with "Remember this device" on your own computer).
- Delete `E:\CloudOps\api_token_cloudflare_cloudOps.md` (the tokens are on the server; git ignores
  the file through `.git/info/exclude`).
- Off-server backups (Cloudflare R2) are not configured on this server yet.
