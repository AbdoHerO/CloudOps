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
