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
migrations, the health check before the switch, the atomic switch, and rollback. A static website
deploys as a PHP website: no FastCGI check before the switch, and Nginx serves `index.html`.

**After the first deployment:**

- Website files shows **Publish changes**.
- The settings have no repository fields, and Git pushes are ignored.
- Giving the website a repository (`app.update`) makes it a Git website.

**Tests.** `tests/Feature/ImportTest.php` (panel), and `agent/test/integration-import.sh` (suite
`import`, 25 checks on the server): PHP, static and `laravel/laravel` websites from ZIPs, with
publish, Composer as the website user, migrations, `/up` 200, an edit, a republish and a rollback.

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

**Managing accounts.** Administrators use **Accounts** in the sidebar: create an account, add an
existing person with a role or change it, remove a member, move a website to another account,
delete an empty account. Every action goes to the audit log under "Accounts". People are
created on the server, with a password and an authenticator, by
`php artisan cloudops:user:create <email> --account=<name> --role=developer` (`--admin` for
another administrator). There is still no public sign-up.

**Upgrade.** The migration puts every existing website into an account named **Main** and makes
every existing user its owner and an administrator. Nothing changes for a single-owner server.

**Prepared, not built yet:** an organization above hosting accounts (a group of accounts with
shared billing and people) and inviting people by e-mail from the panel.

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

- **Restore with a way back.** `backup.restore`:
  1. verifies every part;
  2. takes a **safety backup** of the current state (label `safety`, shown as "Before a restore");
  3. replaces the database and `shared/`.

  If the restore fails half way, the safety backup is put back at once and the error says so.
  Retention (the 7 newest) never removes the backup being restored while the restore runs.
- **Delete.** `backup.delete` removes one backup. The slug is the confirmation, typed in the
  panel's dialog.
- Unchanged: checksums on every part, `tar` running as the website user, and the atomic swap of
  `shared/`.
- **Off-server copies (D-23):** every backup can be encrypted on the server (age) and copied to
  the owner's private Cloudflare R2 bucket. The credentials are managed in Settings → Backup
  storage, encrypted at rest. The website's Backups page shows the copies and can check one or
  bring one back. See [BACKUPS-OFF-SERVER.md](BACKUPS-OFF-SERVER.md).
