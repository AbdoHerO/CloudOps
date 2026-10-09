# CloudOps — panel access (Stage 1)

How the panel is reached from a browser, who can get in, and how the owner account was created
without a terminal. State: **done and verified on 2026-10-09** (agent 0.9.1, panel release
`20261009T002410Z`, commit `c571764`).

## 1. How to open the panel

**https://panel.abdocloud.com**

1. Cloudflare Access login: an allowed email address, then **Send login code** and the code from
   the inbox (One-time PIN), or "Sign in with Cloudflare".
2. CloudOps sign-in: the owner's email and password.
3. The 6-digit code from the authenticator app (or one recovery code).

## 2. Layers between the Internet and the panel

```
Browser ──HTTPS──> Cloudflare edge ──Access policy "Owner"──> HTTPS (Full strict) ──> Nginx on 51.170.131.166
                    (abdocloud.com zone)   3 allowed emails                          _panel-public.conf
                                                                                         │ CLOUDOPS_PUBLIC=1
                                                                                         ▼
                                                     panel (Laravel): Access token checked again,
                                                     then password + TOTP; never root; the agent only
                                                     through /run/cloudops/agent.sock
```

| Layer | What it enforces | Where configured |
|---|---|---|
| DNS | `panel` A 51.170.131.166, proxied | Cloudflare zone abdocloud.com (created by the owner in CloudForge) |
| Cloudflare Access | application **CloudOps panel** on `panel.abdocloud.com`, session 24 h, policy **Owner**: Allow, Include Emails = the owner's three addresses; login methods One-time PIN and Cloudflare | Cloudflare Zero Trust, team `spring-wind-cba6.cloudflareaccess.com` (owner) |
| Origin TLS | the managed certificate `zone-abdocloud.com` (`abdocloud.com` + `*.abdocloud.com`), renewed by the agent; HTTP redirects to HTTPS | `_panel-public.conf`, written by `install-panel.sh --public-hostname` |
| Access check in the panel | every request through the public site must carry a valid Access application token (RS256, signed by the team's keys, audience = the application's AUD tag, issuer = the team, type `app`); refused (403) when missing, forged, for another application, or a login-redirect token; **every request refused while Access is not configured** (fails closed) | `VerifyCloudflareAccess`, `.env` `CLOUDOPS_ACCESS_TEAM_DOMAIN`, `CLOUDOPS_ACCESS_AUD` |
| Panel sign-in | password + TOTP (mandatory), rate limits, CSRF, strict CSP with no script, session cookie `Secure` (HTTPS), `HttpOnly`, `SameSite=Strict` | panel |
| Agent | Unix socket `root:cloudops 0660`, peer credentials, allowlisted operations; `www-data` is not in group `cloudops` | agent |

Requests sent straight to 51.170.131.166 (skipping Cloudflare) reach Nginx, but the panel refuses
them: verified with no token, a forged token, and a real token signed by the team (the login
redirect's `meta` token). Static files (`panel.css`, `favicon.ico`) are served by Nginx without
the check; they hold no data. Webhooks (`/hooks/*`) are behind Access too, so GitHub/GitLab pushes
cannot reach them until a bypass is added (section 5).

The loopback site `127.0.0.1:8090` stays for the server itself and the test suites; it is not
behind Access and never offers the account setup.

## 3. Owner account setup without a terminal

`/setup` exists only while **no account exists**, only for a request that came through Access
with a verified email listed in `CLOUDOPS_OWNER_EMAILS` (the owner's three addresses), and never on
the loopback site; everyone else gets 404. Steps: name and password (16+ characters) → QR code
(made on the server, no script, no third party) scanned by an authenticator app → a code confirms
it → the account is created with that verified email (under a lock, so only one can be created)
→ 8 recovery codes shown once. Audit event `panel.owner.setup`.

Done by the owner on 2026-10-09 00:26 UTC: one account, two-factor on, secret encrypted, password
bcrypt; `/setup` now answers 404.

`php artisan cloudops:owner:create` (terminal) still exists for a rebuild without Cloudflare.

## 4. Verification (2026-10-09)

| Check | Result |
|---|---|
| `https://panel.abdocloud.com` without login | 302 to `spring-wind-cba6.cloudflareaccess.com` (Access in front) |
| Access application | the AUD in the login redirect matches the application, the redirect token verifies against the team's keys |
| Login methods | One-time PIN (email code) and Cloudflare |
| Owner policy | Include Emails: the three owner addresses (screenshot of the policy) |
| DNS | `panel.abdocloud.com` → Cloudflare addresses (proxied); the owner's requests reached this server with valid Access tokens (200 on `/setup`, `/`, `/applications` in `panel-public-access.log`) |
| Direct to the origin, no token / forged / team-signed meta token | 403 / 403 / 403 |
| HTTP | 301 to HTTPS |
| Certificate served | `zone-abdocloud.com` (managed, renewed by the agent; renewals reload Nginx for the panel's site too) |
| Agent socket | `root:cloudops 0660`; `nobody` refused; the panel user allowed; `www-data` not in `cloudops` |
| Owner setup | one account, 2FA on; setup closed afterwards |
| Owner sees the panel | dashboard with server checks, capacity, conflict scan, `test-laravel` and its deployments (owner screenshot) |
| Tests | panel Pest (setup flow, fail-closed, Secure cookie, token types) and CI run 37864654924 (all jobs green on `c571764`); server suites M1 40/40, panel 13/13, auth 49/49, TLS 62/62; `install-panel.sh --verify` |

## 5. Remaining (not blocking Stage 1)

| Item | Who | Note |
|---|---|---|
| Each invited person (Accounts → Invite someone): their email added to the policy's included emails | owner (Cloudflare) | before they open the invitation; the panel accepts an invitation only from the address Access verified |
| Webhook bypass: a second Access application for `panel.abdocloud.com/hooks` with a **Bypass** policy (Everyone), so GitHub/GitLab push webhooks reach the panel (they are signed) | owner (Cloudflare) | only needed for automatic deploys on push; deploying from the panel works without it |
| Revoke the GitHub token that leaked locally on 2026-10-08 (never pushed) | owner (GitHub settings) | |
| Stage 2: off-server backups (D-23) | owner chooses the storage, then built | next task |
| Stage 3: the first real application replaces the `test-laravel` placeholder on `abdocloud.com` | owner chooses the app | after Stage 2 |

## 6. Undo

Remove `/etc/cloudops/nginx/sites/_panel-public.conf` (nginx -t, reload) and the
`CLOUDOPS_PANEL_HOSTNAME` / `CLOUDOPS_ACCESS_*` / `CLOUDOPS_OWNER_EMAILS` lines of
`/srv/cloudops/panel/shared/.env` (then `artisan optimize`); delete the Access application and
the `panel` DNS record in Cloudflare.
