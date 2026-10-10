# Static front ends, the Next.js runtime and Node.js apps

Three website types join Laravel and plain PHP:

- **Static:** files served by Nginx only, optionally built from Git first. Covers HTML/CSS/JS,
  React, Vue, Vite and Next.js static exports.
- **Next.js:** a Node.js process per website. Covers server rendering, API routes, middleware
  ("proxy" since Next.js 16) and image optimisation.
- **Node.js app:** any Node.js server (Express, Fastify, plain `http`…), started with the
  project's own `npm start`, with the same process supervision as Next.js (section 2b).

No Docker, nothing in CloudForge-owned files, and no new privileged path: the agent keeps its
allowlisted operations, and every program a website runs runs as that website's Linux user.
None of these types has a PHP-FPM pool: nothing of them is ever run by PHP.

## 1. Static websites (`type: static`)

| | |
|---|---|
| Source | Git (deployed on push like any website) or a ZIP of built files (the import recognises `index.html` and creates a static website) |
| Build | When `package.json` has a `build` script: `npm ci` (a `package-lock.json` is required) then `npm run build`, as the website user. Development dependencies are installed (Vite, plugins). `node_modules` is removed afterwards: it is never published |
| Environment | `shared/.env` (the Environment page) is linked into the release for the build, so `VITE_*` and `NEXT_PUBLIC_*` values are built in. It is never served (Nginx refuses dot files), and whatever the build uses ends up in public files: the page says never to put a secret there |
| Public folder | `.`, `public`, `dist`, `out` or `build` (fixed list). After the build, the step `check_output` requires `<folder>/index.html` |
| Nginx | serves `current/<folder>` and nothing else; a `.php` URL answers 404 and nothing reaches PHP |
| Routing | `/about` serves `about.html`, else `about/index.html` (a Next.js export with or without `trailingSlash`; Next.js 16 also writes an `about/` folder of route data beside `about.html`). A folder without `index.html` answers 404, never a listing or 403. Missing pages use the site's `404.html` |
| SPA fallback (optional) | a path without a file extension that matches no file serves `index.html` (React Router, Vue Router in history mode), so a reload or a shared link to `/users/42` works. A missing *file*, such as `/assets/x.js`, still answers 404, so broken asset links are not hidden |
| Changes | the public folder and the fallback change from Settings at once, without a deployment |
| Health check | after the switch, through Nginx |
| Database | none: a static website runs no code on the server (`db.create` refuses) |

Laravel and PHP websites are unchanged: they keep their own `try_files` rules.

## 2. The Next.js runtime (`type: nextjs`)

### Processes and supervision

Each Next.js website has **two systemd units**, the blue-green slots A and B:

```
/etc/systemd/system/cloudops-<slug>-web-a.service   next start, slot A, port P
/etc/systemd/system/cloudops-<slug>-web-b.service   next start, slot B, port P+1
<app>/slots/a -> ../releases/<release>                what slot A runs
```

- The agent allocates the port pair per website from 42000–43998, checking that nothing listens
  there, and records it.
- `ExecStart` runs `/usr/bin/node <slot>/node_modules/next/dist/bin/next start` on
  `127.0.0.1:<port>`. The process runs as `co-<slug>`, never root, with
  `NODE_ENV=production` and `NEXT_TELEMETRY_DISABLED=1`.
- `Restart=always` (2 s apart, at most 5 starts in 120 s). `KillSignal=SIGTERM` lets Next.js
  finish requests; `TimeoutStopSec=20`.
- The **active** slot is enabled (`WantedBy=multi-user.target`), so it starts after a reboot. The
  other slot is stopped and disabled.

### Resource limits and hardening, per unit

| | |
|---|---|
| Memory | `MemoryMax` = the website's limit: 256, 512 (default), 1024 or 2048 MB, set in the panel. `MemoryHigh` = 90 % of it |
| CPU, tasks, files | `CPUQuota=100%`, `TasksMax=256`, `LimitNOFILE=8192` |
| Filesystem | `ProtectSystem=strict` with `ReadWritePaths=<app dir>` (Next.js writes its cache in the release); `ProtectHome`, `PrivateTmp`, `UMask=0027` |
| CloudOps's own paths | `InaccessiblePaths=/etc/cloudops /var/lib/cloudops /var/log/cloudops /run/cloudops /srv/cloudops/panel`: the agent's settings, state, logs, socket and the panel do not exist for the process (PHP websites get the same effect from `open_basedir`) |
| Privileges | `NoNewPrivileges`, an empty `CapabilityBoundingSet`, `RestrictSUIDSGID`, `LockPersonality`, `RestrictNamespaces` |
| Kernel | `ProtectKernelTunables`, `ProtectKernelModules`, `ProtectControlGroups` |
| Network | `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6` (outbound calls to APIs work; MySQL through its socket) |

### Isolation

- The website directory is `co-<slug>` 0750: another website's user cannot read it. Nginx never
  reads a Next.js release (it only proxies), so the release is private to the website user.
- The process can write only its own folder and its private `/tmp`; it cannot read other
  websites, `/root`, `/etc/shadow`, or reach the agent's socket (checked live by the test
  application's `/api/probe`, N8 below).
- **The port is on 127.0.0.1 only.** Another local process could reach it, as it can reach the
  public site, but without Nginx in front. This is documented, not hidden.
- As for PHP websites, the website user can read its own deploy key (read-only access to its own
  repository) and its own `.env`.

### Deployment: release-based, with zero-downtime switching

| Step | What happens |
|---|---|
| `fetch` | Git clone of the branch, as the website user |
| `validate` | `package.json` with a `next` dependency and a `build` script, and a `package-lock.json` |
| `link_shared` | `.env` → `shared/.env` (created empty, 0600, if missing). Next.js reads it at build and at start |
| `npm_ci` / `npm_build` | `npm ci`, then `npm run build` (`next build`), `NEXT_TELEMETRY_DISABLED=1` |
| `permissions` | the release stays private to the website user |
| `pre_switch_health` | the inactive slot is pointed at the new release and started; its health path must answer on its own port (status 200–399, up to 90 s). A process that exits is reported as soon as systemd gives up on it, not after the whole wait |
| `switch` | Nginx proxies to the new slot (`nginx -t` gates the reload); `current` → the release |
| `post_switch_health` | the health path through Nginx |
| `stop_previous` | the previous slot is stopped and disabled; the new one enabled |
| `cleanup` | old releases, as for every website |

**Failures:**

- **Before the switch:** the new slot is stopped and disabled, and the release removed. The live
  slot never stopped serving.
- **After the switch:** Nginx goes back to the previous slot, which is still running. `current`
  goes back, and the new slot is stopped (`rolled_back`).
- **A manual rollback** (`deploy.revert`) runs the same swap with an older release.

**Restart** (the panel's button, after an `.env` change, after a memory change, after a restore):
the other slot starts the same release, is health-checked, then takes the traffic. There is no
downtime. `NEXT_PUBLIC_*` variables are compiled into the build, so changing them needs a
deployment (the Environment page says so).

### Everything else

| | |
|---|---|
| Nginx | a CloudOps site file proxies to the active slot (`X-Real-IP`, `X-Forwarded-For`/`-Proto`/`-Host`, 60 s read timeout, 16 MB bodies). Before the first deployment, a placeholder page |
| Logs | the journal of both slot units (logs source `runtime`, "Node.js" in the panel), masked like every log; Nginx logs as for every website |
| Monitoring | the panel's health check (every 5 minutes) asks the health path through Nginx **and** the process state; a stopped process is reported by name |
| Suspension | both slots stopped and disabled; the 503 page; resume starts the active slot, waits for its health, then routes to it (if it cannot start, the website stays suspended) |
| File Manager | the live release and `shared/storage` as for other Git websites. The page notes that a running Next.js website uses what it built: source changes need a deployment |
| Backups | the database (if any) and `shared/` (`.env`, storage); the code comes back from Git. A restore restarts the runtime (no downtime) |
| Database | optional, as for PHP: `DB_*` settings written to `.env`, MySQL reached through `DB_SOCKET` |
| Deletion | both units stopped, disabled and removed with the website; the port pair is free again |
| Capacity | each Next.js website holds its memory limit permanently (twice during a switch); the capacity report warns when the limits add up to more than half the server's memory. Releases keep their `node_modules` (needed by `next start`): several hundred MB per retained release |
| Authorization and audit | the panel's existing rules: operate (deploy, restart, settings), delete (suspend, delete); every action in the activity log and the agent audit log |

## 2b. Node.js apps (`type: node`, agent 0.17.0)

Everything in section 2 applies (two slots, supervision, limits, sandbox, deployments with
health checks, zero-downtime switching and rollback, restarts, logs, monitoring, suspension,
backups, deletion), with these differences:

| | |
|---|---|
| Start | `npm start`: the unit runs `/usr/bin/node /usr/lib/node_modules/npm/bin/npm-cli.js start` in the slot's release, so the project's own `start` script decides what runs |
| The app's contract | listen on the port in `PORT`, on `127.0.0.1` (given in `HOST` and `HOSTNAME`); answer the health path (set at creation, for example `/api/health`) with 200–399 |
| Validate | `package.json` with a `start` script, and a `package-lock.json` |
| Build | `npm ci`, then `npm run build` only when the project has a `build` script (skipped otherwise) |
| Environment | `shared/.env` is linked into the release as `.env`; the app reads it itself (`node --env-file=.env`, dotenv, or its own loader). Database settings from the Database page are written there (`DB_HOST`, `DB_PORT`, `DB_SOCKET`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`); an app that uses other names gets them added in Environment |
| Files kept across deployments | `shared/storage` (the File Manager's Storage area): point the app's upload folder there with an absolute path |
| Requests | Nginx proxies bodies up to 64 MB to a Node.js process (Next.js too) |

**Loopback only, checked at every start (Next.js and Node.js apps).** When a slot answers its
health path, the agent reads the kernel's socket tables (`/proc/net/tcp`, `tcp6`) for that
port. A process listening on any other address than the loopback one (`0.0.0.0`, `::`, a
public address) is refused before it takes any traffic: the deployment fails at
`pre_switch_health`, the slot is stopped, and the message says to listen on 127.0.0.1. Nginx
stays the only way in.

## 3. The panel

- **New website:** the "Built with" step offers Laravel, Plain PHP, **Static site**,
  **Next.js** and **Node.js app** (memory limit and database for the last two). A static site asks for the folder to publish (repository root, `dist/`, `build/`,
  `out/`, `public/`) and the single-page app option; a Next.js website for its memory limit. PHP
  options (version, workers, migrations) show only for PHP websites; a static site has no database.
- **Settings:** Publishing (folder and fallback, applied at once) for a static site; Memory and
  Restart for a Next.js website; the Runtime card shows the process state.
- **Overview:** the process state, memory in use and restarts after crashes (Next.js), or the
  published folder (static). Next.js has a Restart button beside Deploy.
- **Logs:** Node.js, Nginx access and Nginx errors for Next.js; Nginx only for a static site.
- **Console:** `cloudops:app:create --type=static|nextjs|node --docroot= --spa --memory= --health=`,
  `cloudops:app:delete --delete-backups`.

## 4. Agent operations

- **Types:** `app.create` gains the types `static`, `nextjs` and `node`, the public folders `dist`, `out`
  and `build`, `spa_fallback` and `memory_mb`.
- **Changes:** `app.update` can change the public folder, the SPA fallback and the memory limit.
- **New:** `app.runtime.status` and `app.runtime.restart`.
- **Logs:** `logs.read` gains the source `runtime`.

## 5. Tests

- **Agent (Go):** unit and Linux tests of the unit file, ports, health waits, the static and
  Next.js deployment paths (first deploy, second deploy, failures before and after the switch,
  revert), the operations (status, restart, memory, suspend and resume, per-type options) and the
  Nginx sites.
- **Panel (Pest):** `NodeWebsitesTest` walks the wizard, settings, overview, logs, environment,
  restart, suspension, monitoring and a static ZIP import against the contract-checked simulated
  server; `ContractTest` covers the new parameters and operations.
- **Server (`agent/test/integration-node.sh`, run with `run-integration-node.sh`, suite `node`
  of `run-server-suites.sh`):** four disposable websites deployed from the fixture branches
  `fixture/test-nextjs` (v1), `-v2`, `-broken` (build fails), `-crash` (the process exits at
  start), `-broken-live` (healthy on its own port, failing behind Nginx), `fixture/test-vite-react`,
  `fixture/test-vue` and `fixture/test-nextjs-export`.

**Live results (2026-10-10, agent 0.16.1, Next.js 16.3.6 on Node.js 24.21.0, arm64): 166 of 166.**

| | |
|---|---|
| N1–N3 | created through the panel's command; `npm ci` 14 s, `next build` 18 s; slot A live and enabled, B stopped and disabled; the process runs as `co-nx-next` on 127.0.0.1 only, 512 MB / one CPU / 256 tasks, sandboxed |
| N4–N7 | server rendering on every request, a dynamic route, the application's 404; API routes (GET, POST JSON); the proxy's header and redirect; `next/image` serving WebP, cached in the website's folder |
| N8 | the isolation probe: writes to `/etc` and `/usr/local` refused (read-only), `/etc/shadow`, `/root`, another website, its `.env`, CloudOps state and the agent's socket refused; its own folder and private `/tmp` allowed, invisible outside |
| N9 | the Node.js log and Nginx logs; the runtime source refused for a static website |
| N10–N14 | an `.env` change, the Restart operation and a memory change (512 → 1024 MB, applied to the running process): **0 failed requests** in each; `kill -9` → systemd restarts it within seconds |
| N15–N19 | v2 deployed with **0 of 133 requests failed**; a failed build, a release that exits at start, and a release that fails behind Nginx (rolled back after the switch): v2 kept serving each time; revert to v1 and forward to v2 |
| N20–N23 | suspension (both slots stopped, 503, deployments wait) and resume; backup, a changed `.env`, restore (the website uses the restored values at once); the File Manager; the panel's health check |
| N24–N27 | a signed Git push deploys the Vite app; `/about`, `/users/42`, deep routes and query strings reload to the app; a missing asset 404; nothing outside `dist/` or hidden served; the fallback switched off and on at once; Vue in `build/`; the Next.js export's `/about`, `/blog/hello`, its 404 page, and a folder without `index.html` answering 404; a signed Git push deploys the Next.js website |
| N28 | both public addresses through Cloudflare (DNS records made by CloudOps): server rendering, the API, a single-page reload, a missing asset 404 |
| N29–N31 | the test secret in no log; deletion leaves no unit, port, user, folder, site, DNS record or backup; `test1` and CloudForge's resources unchanged |

The first live run (agent 0.16.0) found one defect, fixed in 0.16.1: `next start` exits with
status 143 on SIGTERM, which systemd counted as a failure (`SuccessExitStatus=143` now, and
`reset-failed` after a stop and a removal).

## 6. Limits and manual actions

- **The port is reachable from the server itself:** any local process can reach 127.0.0.1:port,
  bypassing Nginx (not the Internet: the firewall and Nginx stay in front).
- **`NEXT_PUBLIC_*` and static build variables** are built into the files: changing one needs a
  new deployment, and they must never hold a secret.
- **Next.js websites and Node.js apps deploy from Git only** (no ZIP upload of such a project).
- **A Node.js app must listen on 127.0.0.1** (the `HOST` it is given); one that listens on every
  interface is refused at its first start (section 2b).
- **Reboot persistence** is checked by the units' enabled state (`WantedBy=multi-user.target`),
  not by rebooting the production server; an owner-chosen reboot would confirm it end to end.
- **Real GitHub pushes** reach the panel only once the owner adds the Cloudflare Access bypass
  for `/hooks` ([PANEL-ACCESS.md](PANEL-ACCESS.md), section 5); until then, deploy from the panel.
  The suites send the same signed requests on the server.
- **Disk:** each retained Next.js release keeps its `node_modules` (several hundred MB).
- **Memory:** each Next.js website reserves its limit permanently (twice for a few seconds while
  its slots swap).
