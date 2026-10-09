# Static front ends from Git, and the Next.js runtime

Two website types join Laravel and plain PHP:

- **Static:** files served by Nginx only, optionally built from Git first. Covers HTML/CSS/JS,
  React, Vue, Vite and Next.js static exports.
- **Next.js:** a Node.js process per website. Covers server rendering, API routes, middleware
  and image optimisation.

No Docker, nothing in CloudForge-owned files, and no new privileged path: the agent keeps its
allowlisted operations, and every program a website runs runs as that website's Linux user.

## 1. Static websites (`type: static`)

| | |
|---|---|
| Source | Git (deployed on push like any website) or a ZIP |
| Build | When `package.json` has a `build` script: `npm ci` (a `package-lock.json` is required) then `npm run build`, as the website user, with a clean environment. A ZIP of built files needs no build |
| Public folder | `.`, `public`, `dist`, `out` or `build` (fixed list). After the build, the step `check_output` requires `<folder>/index.html` |
| Nginx | serves `current/<folder>` and nothing else; a `.php` URL answers 404 and nothing reaches PHP |
| Routing | `/about` serves `about.html` or `about/index.html` (a Next.js export with or without `trailingSlash`), else the site's `404.html`, else 404 |
| SPA fallback (optional) | a path without a file extension that matches no file serves `index.html` (React, Vue Router, history mode). A missing *file*, such as `/assets/x.js`, still answers 404, so broken asset links are not hidden |
| Health check | after the switch, through Nginx, like PHP websites |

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
  `127.0.0.1:<port>`. The process runs as `co-<slug>`, never root.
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
| Privileges | `NoNewPrivileges`, an empty `CapabilityBoundingSet`, `RestrictSUIDSGID`, `LockPersonality`, `RestrictNamespaces` |
| Kernel | `ProtectKernelTunables`, `ProtectKernelModules`, `ProtectControlGroups` |
| Network | `RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6` (outbound calls to APIs work) |

### Isolation

- The website directory is `co-<slug>` 0750: another website's user cannot read it, and Nginx
  never reads it (it only proxies).
- **The port is on 127.0.0.1 only.** Another local process could reach it, as it can reach the
  public site, but without Nginx in front. This is documented, not hidden.

### Deployment: release-based, with zero-downtime switching

| Step | What happens |
|---|---|
| `fetch` | Git clone of the branch, as the website user |
| `validate` | `package.json` with a `next` dependency and a `build` script, and a `package-lock.json` |
| `link_shared` | `.env` → `shared/.env` (created empty, 0600, if missing). Next.js reads it at build and at start |
| `npm_ci` / `npm_build` | `npm ci`, then `npm run build` (`next build`), `NEXT_TELEMETRY_DISABLED=1` |
| `permissions` | the release stays private to the website user |
| `pre_switch_health` | the inactive slot is pointed at the new release and started; its health path must answer on its own port (status 200–399, up to 60 s) |
| `switch` | Nginx proxies to the new slot (`nginx -t` gates the reload); `current` → the release |
| `post_switch_health` | the health path through Nginx |
| `stop_previous` | the previous slot is stopped and disabled; the new one enabled |
| `cleanup` | old releases, as for every website |

**Failures:**

- **Before the switch:** the new slot is stopped and the release removed. The live slot never
  stopped serving.
- **After the switch:** Nginx goes back to the previous slot, which is still running. `current`
  goes back, and the new slot is stopped (`rolled_back`).
- **A manual rollback** (`deploy.revert`) runs the same swap with an older release.

**Restart** (the panel's button, after an `.env` change, after a restore): the other slot starts
the same release, is health-checked, then takes the traffic. There is no downtime. `NEXT_PUBLIC_*`
variables are compiled into the build, so changing them needs a deployment.

### Everything else

| | |
|---|---|
| Nginx | a CloudOps site file proxies to the active slot (`X-Forwarded-For`/`-Proto`/`-Host`, 60 s read timeout). Before the first deployment, a placeholder page |
| Logs | the journal of both slot units (logs source `runtime`), masked like every log |
| Monitoring | the health path through Nginx, and the process state (`app.runtime.status`: active slot, state, memory, restarts) |
| Suspension | both slots stopped; the 503 page; resume starts the active slot, waits for health, then routes to it |
| File Manager | the live release and `shared/` as for other Git websites (a Next.js website deploys from Git) |
| Backups | the database (if any) and `shared/` (`.env`, storage); the code comes back from Git. A restore restarts the runtime (no downtime) |
| Deletion | both units stopped, disabled and removed with the website |
| Capacity | each Next.js website holds its memory limit permanently (twice during a switch) |
| Authorization and audit | the panel's existing rules: operate (deploy, restart, settings), delete (suspend, delete); every action in the audit log |

## 3. Agent operations

- **Types:** `app.create` gains the types `static` and `nextjs`, the public folders `dist`, `out`
  and `build`, `spa_fallback` and `memory_mb`.
- **Changes:** `app.update` can change the public folder, the SPA fallback and the memory limit.
- **New:** `app.runtime.status` and `app.runtime.restart`.
- **Logs:** `logs.read` gains the source `runtime`.
