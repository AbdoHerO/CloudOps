# CloudOps hosting platform

How the panel turns hosting operations into things a non-technical owner can do from the
browser. This document covers the parts added by the hosting-platform milestones (M4 to M12 in
[04-roadmap.md](04-roadmap.md)); the original architecture stays as described in
[01-architecture.md](01-architecture.md) and [03-agent-contracts.md](03-agent-contracts.md).

## Design system (M8)

Every page uses one design system:

- **Build.** Tailwind CSS v4 through Vite. The source lives in `panel/resources/css/app.css`
  and `panel/resources/js/app.js`. The Inter font is self-hosted from `@fontsource-variable/inter`.
- **Icons.** Lucide icons are copied into `panel/resources/icons` by `scripts/sync-icons.mjs`
  (ISC licence). The views render them with `<x-icon name="…">`.
- **Theme.** Light and dark themes come from CSS tokens. Component classes include `.card`,
  `.badge`, `.alert`, `.table`, `.tabs`, `.stat`, `.steps`, `dialog.modal`, `.choice`, `.wizard-nav`
  and `.segmented`.
- **Content-Security-Policy.** The policy stays strict: `script-src 'self'; style-src 'self'`.
  - No view contains an inline style, script or event handler. Behaviour is declared with
    `data-*` attributes (`data-confirm`, `data-loading`, `data-copy`, `data-wizard`, …), and
    `app.js` implements it.
  - `tests/Feature/DesignSystemTest.php` scans every view for inline code and checks that every
    icon it names exists.
  - Meters and progress bars are `<progress>` elements, so they need no inline width.
- **Without JavaScript.** Every page works without the script. Confirmations become plain form
  posts, and the website wizard shows all of its steps on one page.
- **Visual check.**
  - `tests/Feature/UiSnapshotTest.php` renders every page with sample data. It is skipped unless
    `CLOUDOPS_UI_SNAPSHOTS` names a directory.
  - `panel/scripts/ui-snapshots.mjs` then screenshots each page in light mode, dark mode and at
    phone size, using an installed Chrome or Edge. It fails on a script error or on horizontal
    overflow.
- **Release.** The release tarball carries the compiled assets: `scripts/package-panel.sh`
  builds them with `npm ci && npm run build`. The server needs no Node.js for the panel.
  `install-panel.sh` refuses a tarball that has no `public/build/manifest.json`.

## Hosting jobs (M7)

Some operations take longer than a web request should wait, so they run in the queue as
**hosting jobs**. Examples are asking Cloudflare for a certificate, checking every certificate,
and, with M5 and M6, extracting an archive or importing a website.

| Field | Meaning |
|---|---|
| `type` | `domain.secure`, `certificates.renew`, `certificate.issue`; the file and import jobs are added with M5 and M6 |
| `status` | `queued` → `running` → `successful`, `failed` or `cancelled` |
| `stage`, `progress` | What is happening now, in plain words, and a percentage when one is meaningful; the job page shows them live |
| `resource` | What the job acts on, for display: a domain, an address or a path |
| `params`, `result` | Safe metadata only: validated input and outcome counts, **never a secret or file contents** |
| `error`, `error_detail` | A plain-language reason, and the technical detail behind "Technical details" (the agent has already masked secrets) |
| `requested_by` | Who asked, for example `user:1`; the agent calls the job makes are audited under that person, not under the queue worker |

**Rules.**

- One job of a type runs at a time for the same resource. Asking again while the first is
  queued or running returns the existing job.
- A queued job can be cancelled. A running job is never interrupted: the agent finishes the
  operation, so nothing is left half done.
- A job that dies with its worker is marked failed by `RunHostingJob::failed()`.
- Jobs run on the panel worker (`cloudops-panel-worker`, queues `deployments,default`), after any
  deployment that is already waiting.

**In the panel.**

- **Activity** (`/activity`) lists hosting jobs, deployments and backups newest first.
- A job page (`/jobs/{id}`) follows a running job. It polls `/jobs/{id}/status` every 1.5 s and
  reloads when the job finishes.
- The top bar shows how many operations are running. It polls only while something runs, so an
  idle page never keeps a session alive.

Deployments and backups keep their own records and pipelines (`deployments`, `backup_runs`).
They were already queued with per-step results, and Activity shows them next to the hosting jobs.

## Websites from a ZIP (M6)

A website's code comes from a **Git repository** (`source: git`) or from **uploaded files**
(`source: upload`, no repository). An upload website deploys from its *Website files*
(`/srv/cloudops/apps/<slug>/source`), which the File Manager manages.

**Import flow** (*Upload a ZIP* in the website wizard, on the Websites page, or at
`/applications/import`):

1. **Upload.** The ZIP is uploaded in chunks to the panel's transfer folder.
2. **Inspection** (`App\Files\ZipInspector`). The panel reads only the archive's directory and two
   small files (`composer.json`, `.env.example`); nothing is extracted. It recognises:
   - **Laravel**: `artisan`, `composer.json` requiring `laravel/framework`, `public/index.php`;
   - **PHP**: `public/index.php` or `index.php`;
   - **static**: `public/index.html` or `index.html`.

   It also finds the public folder, the PHP constraint, whether MySQL is used, and a `.env` or
   `auth.json` inside the archive (never used). A single top folder (`project-main/`) is treated
   as a wrapper and stripped. A lone `public/` folder is kept, since it is the document root.
   An unsafe member (an absolute path or `..`) refuses the archive.
3. **Review** ("Laravel application detected"). Name, address, how to run it, public folder,
   database, tables (`migrate`), workers, scheduler, extra settings. Creating the tables needs a
   database: this server has no SQLite driver, the default of a fresh Laravel `.env`.
4. **Create and publish.** The website is created with `source: upload`, then the
   `application.import` hosting job runs:
   - the archive goes into `source/`;
   - the agent checks and extracts it there as the website's user (`filesystem.extract`, top folder
     stripped), recognises it again (`filesystem.detect`), and removes the archive;
   - the first deployment is queued, and the job page links to it.

**Deployment of an upload website.** The agent's fetch step publishes `source/` into the new
release through the files helper, as the website user. It uses the internal operation `publish`,
which is never offered in the catalogue: symlinks, special and protected files are left out.
Everything after it is the unchanged pipeline: shared `.env` and storage, Composer, npm,
migrations, the health check before the switch, the atomic switch, and rollback. A ZIP of HTML
files is offered as a **static website** (since agent 0.16.0): Nginx serves its files and nothing
reaches PHP (it has no PHP pool). Choosing PHP for it still works, as before 0.16.0.

**After the first deployment:**

- Website files shows **Publish changes**.
- The settings have no repository fields, and Git pushes are ignored.
- Giving the website a repository (`app.update`) makes it a Git website.

**Tests.** `tests/Feature/ImportTest.php` (panel), and `agent/test/integration-import.sh` (suite
`import`, 25 checks on the server): PHP, static and `laravel/laravel` websites from ZIPs, with
publish, Composer as the website user, migrations, `/up` 200, an edit, a republish and a rollback.

## Website types

| Type | Served by | From |
|---|---|---|
| Laravel | PHP-FPM (its own pool), with Composer, front-end build, migrations, queue workers, scheduler | Git or ZIP |
| Plain PHP | PHP-FPM (its own pool); Composer when present | Git or ZIP |
| Static site | Nginx only: HTML, or React, Vue, Vite and Next.js static exports built with `npm ci` + `npm run build`; public folder `.`, `public`, `dist`, `out` or `build`; optional single-page fallback | Git or ZIP |
| Next.js | its own Node.js process (`next start`) as the website user, behind Nginx: server rendering, API routes, middleware, image optimisation; restarts, rollbacks and memory changes without downtime | Git |
| Node.js app | its own Node.js process (the project's `npm start`), listening on 127.0.0.1 behind Nginx, with the same supervision as Next.js; optional MySQL database | Git |

The wizard's first step chooses the type; each type shows only its own options. How static and
Next.js websites and Node.js apps are built, served, supervised and isolated: [NODE-RUNTIME.md](NODE-RUNTIME.md).

## Managed domains (M4)

Independent domains (`myshop.com`, `client.ma`...), each owned by a hosting account, each with
its own Cloudflare setup, certificate, optional zone-only DNS token, and addresses attached to
websites. The details are in [MULTI-DOMAIN.md](MULTI-DOMAIN.md).

## Hosting accounts and isolation (M10)

Websites belong to a **hosting account**; people are **members** of accounts with a role. Being
a member of one account gives nothing in another: customer A's people never reach customer B's
websites, and a user managing `myshop.com` gets no access to `client.ma` unless an account
says so.

| Role | What it allows (`ApplicationPolicy`) |
|---|---|
| Owner | Everything in the account, deletions included (website, database, backup) |
| Developer | Deploy, files, environment, settings, domains, database, workers, logs, backups; no deletion |
| Viewer | Overview, deployments, domains, workers, backups (no files, settings, environment or logs) |
| Administrator (`users.is_admin`) | Every account, plus the server itself: secured domains, renewing every certificate, server health, hosting accounts |

**How it is enforced**

- **One boundary for every website route.** The `AuthorizeWebsite` middleware runs after
  sign-in and route binding on every route about a website, deployment or job. Outside the
  user's accounts the answer is **404**, as if the website did not exist. Inside them the role
  must allow the route's ability, otherwise **403**. A website route missing from its ability
  map is refused, so a new route stays closed until it is listed (a test checks every route).
- **Lists are scoped.** The dashboard, Websites, Activity (jobs, deployments, backups, the
  running counter), the audit log and the HTTPS page show only the user's accounts. A member
  sees their own sign-ins and their accounts' history, deleted websites included.
- **Hostnames.** A member (not an administrator) can only use addresses under a verified
  managed domain of the website's account (M4). A hostname used by another website is refused
  before the agent is asked. The
  other website is named only when the user may see it. Agent `conflict` refusals reach a
  member as "already in use", so nobody learns what else the server hosts.
- **Creating websites.** Only in an account where the user is an owner or a developer. The
  form offers the choice when there are several; any other account is refused.
- **Server-level jobs** (securing a domain, renewing every certificate) are visible to their
  requester and to administrators.
- **Uploads** stay bound to the user and website that started them (unchanged since M5/M6).
- On the server, each website keeps its own Linux user, directory, PHP-FPM pool, database user,
  logs and deployment state (the agent's model since Phase 2). The panel's accounts add the
  people boundary on top.

**Managing accounts.** Administrators use **Accounts** in the sidebar:

- create an account;
- add an existing person with a role, or change their role;
- remove a member;
- move a website to another account;
- delete an empty account.

Every action goes to the audit log under "Accounts". There is no public sign-up.

**Inviting people (M10).** On **Accounts → Invite someone**, an administrator gives:

- an email;
- the account;
- a role (owner, developer or viewer);
- how long the invitation lasts (1, 3 or 7 days);
- optionally, platform administrator.

The panel then shows the invitation link **once**, on a page the browser does not keep. The
administrator sends it themselves; the panel sends no email. The person opens it, chooses a
name and a password (16 characters or more), links an authenticator app, and gets recovery
codes, as the owner did at setup.

- **The token:** 32 random bytes. The database keeps only its SHA-256.
- **Single use:** the account is created and the invitation marked used in one transaction, so
  one person at most gets through.
- **Expiry and revocation:** it stops working when it expires, when it is revoked (**Invitations**
  list), or when a newer invitation for the same address replaces it.
- **Never in a log:** the link puts the code after `#`. Browsers never send that part, so it
  never reaches Nginx, Cloudflare or a log. A small script copies it into the form, which sends
  it in a POST body.
- **Bound to the address:** on the public panel, only someone Cloudflare Access signed in as the
  invited address can accept it. A stranger holding the link is refused, and the attempt is in
  the audit events.
- **Cloudflare Access first:** the administrator adds the address to the Access policy
  (Cloudflare Zero Trust → Access → Applications → CloudOps panel), as the invitation page says.

People can still be created on the server, by
`php artisan cloudops:user:create <email> --account=<name> --role=developer` (`--admin` for
another administrator).

**Upgrade.** The migration puts every existing website into an account named **Main** and makes
every existing user its owner and an administrator. Nothing changes for a single-owner server.

**Prepared, not built yet:**

- an organization above hosting accounts (a group of accounts with shared billing and people);
- invitations sent by email (the link is shown to the administrator instead);
- account owners managing their own members (administrators do it).

**Tests.** `tests/Feature/IsolationTest.php` covers:

- every website route as a member of another account (404, and the agent is never called);
- every route as a viewer (403 on every change) and as a developer (403 on every deletion);
- lists, jobs, deployments and server jobs;
- hostname conflicts, without naming the other website;
- creating in someone else's account;
- the HTTPS page;
- account management and moving a website;
- the audit log's visibility;
- the upgrade migration.

## Suspending a website

**Settings → Suspend this website** (owners and administrators) takes a website offline without
deleting anything:

- every address answers **503** with a neutral "temporarily unavailable" page, over HTTPS (its
  certificates are kept);
- nothing reaches PHP;
- its queue workers and scheduler stop.

Files, database, backups, certificates and settings stay. While it is suspended:

- deployments wait (the panel and the agent refuse them);
- workers and the scheduler cannot be started;
- monitoring skips it.

The state is in the agent's record, so certificate renewals and address changes keep the site
suspended. **Resume** puts back the site, the workers and the scheduler as they were.
Operations: `app.suspend` (confirmation: the identifier) and `app.resume`.

## DNS that follows a website's addresses

When a website gets an address under a managed domain whose Cloudflare DNS is connected,
CloudOps creates its record: A to this server, proxied by Cloudflare. That happens when the
website is created, imported from a ZIP, or given the address on its Domains page or on the
domain's page.

When the address is taken away, or the website deleted, CloudOps deletes that record:

- only a record CloudOps made (the agent never changes another);
- never the domain's own name or `www`, which the parked "coming soon" page may serve.

Moving an address between two websites leaves DNS as it is. A failure is reported, never fatal.

## Audit log (M9)

**Activity → Audit log** (`/activity/log`) answers *who did what, on which website, and when*,
in plain words: "Uploaded public/img/logo.png (47 KB)", "Set the setting MAIL_HOST",
"Deployment #4 is online", "Signed in".

- **What is recorded.** Websites (create, import, settings, delete), deployments (start, finish,
  rollback), files (upload, edit, download, folder, rename, move, new file), settings (one
  setting, or the names of the settings a file edit changed), databases, domains, workers,
  backups (start, finished, restore, delete), sign-ins (signed in, signed out, failed, setup) and
  every hosting job's result.
- **Never a value.** An entry holds names only: a file path, a setting's key, a domain. Never a
  setting's value, a password, an authenticator code or file contents. A refused action (bad
  input caught before the agent) is not recorded.
- **Who.** The signed-in user, "GitHub push" for a webhook, "Command line" or "Schedule".
  Queued work (jobs, backups, deployments) is recorded under the person who asked for it.
- **Where from.** The client IP for actions in the browser; none for queued work.
- **Kept a year**, then removed by the daily `model:prune`. Deleting a website keeps its entries,
  by name.
- Filters: website, kind, free text. Each website's overview shows its six latest entries.
- Logging never breaks the action it records: a write failure is reported, not raised.

The agent's technical record (`/var/log/cloudops/agent-audit.log`, every operation with its
caller and outcome) is unchanged and separate; the panel's `audit_events` table also stays.

## Backups (M11)

- **What a backup holds:**
  - the database;
  - `shared/` (`.env`, `storage/`);
  - for a website published from uploaded files (ZIP or File Manager), those files (`source/`,
    the part `source.tar.gz`). That is their only copy: a Git website's code comes back from its
    repository instead.
- **Restore with a way back.** `backup.restore`:
  1. verifies every part;
  2. takes a **safety backup** of the current state (label `safety`, shown as "Before a restore");
  3. replaces the database, `shared/` and, for an upload website, `source/`;
  4. keeps the live database settings of `.env`. The database user's password is not part of a
     backup, so an older backup must not bring back a password that no longer works;
  5. checks the restored website through Nginx, as after a deployment.

  If the restore fails half way, or the health check fails, the safety backup is put back at once
  and the error says so. For an upload website, the panel then publishes the restored files.
  Retention (the 7 newest) never removes the backup being restored while the restore runs.
- **Deleting a website with its backups kept** takes a **final backup** first, copied to R2 too
  when off-server copies are on. If that backup fails, nothing is deleted.
- **Kept backups (Settings → Kept backups, administrators):** the backups of websites that no
  longer exist, on the server (`backup.kept.list`, `backup.kept.delete`) and in R2.
  - Each one can be checked (R2) and deleted, one or all, with the former website's identifier
    typed.
  - A new website **cannot take such a name silently**: its owner would see, and could restore,
    the old website's data. Only an administrator can reuse them, by ticking "Reuse the kept
    backups" (`adopt_backups`).
  - Anyone else is told only that the name is in use.
- **Delete.** `backup.delete` removes one backup. The slug is the confirmation, typed in the
  panel's dialog.
- Unchanged: checksums on every part, `tar` running as the website user, and the atomic swap of
  `shared/`.
- **Off-server copies (D-23):** every backup can be encrypted on the server (age) and copied to
  the owner's private Cloudflare R2 bucket. The credentials are managed in Settings → Backup
  storage, encrypted at rest. The website's Backups page shows the copies and can check one or
  bring one back. See [BACKUPS-OFF-SERVER.md](BACKUPS-OFF-SERVER.md).
