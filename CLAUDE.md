# CloudOps — rules for working in this repository

CloudOps is a self-hosted hosting control panel that manages multiple PHP/Laravel, static and
Next.js applications on one VPS. It is the **hosting layer** on top of **CloudForge**, the owner's
existing infrastructure tool, and must coexist safely with everything already running on the VPS.

## Source of truth

- `CLAUDE.md` and `docs/01`–`docs/05` are authoritative. Read `docs/01-overview-and-scope.md`,
  `docs/02-architecture.md` and `docs/05-cloudforge-integration.md` before changing anything, plus
  the docs for the area you touch.
- `docs/CLOUDOPS-V1-APPROVED-DECISIONS.md` records the owner's approval of 2026-10-08. **Where it
  conflicts with docs 01–05, it wins.** Conflicts are listed in its section C and are resolved
  only by the owner, never silently by editing a document. The approved phase order is
  `docs/04-roadmap.md`.
- Other files in `docs/` (for example `Investigation_GPT.md`) are background research.
  Where they disagree with docs 01–05, docs 01–05 win.
- Keep the docs synchronized with the implementation in the same change. If code and docs
  disagree, stop and resolve it. Do not quietly pick one.

## Hard rules

1. **Existing infrastructure is never modified or migrated automatically.** CloudOps manages
   only applications explicitly created in or imported into CloudOps.
2. CloudOps touches only resources it owns, identified by name prefix (see `docs/02-architecture.md`,
   "Ownership"). Anything without the prefix is read-only to CloudOps.
3. **Security is foundational, not a later phase.** Every feature ships with its security
   controls in place.
4. **Never expose secrets.** No secrets in code, docs, logs, error messages, API responses or
   commits. Secrets are masked in all output.
5. **Never execute user input as root.** The panel runs unprivileged. Privileged work goes
   through the local agent, which only accepts allowlisted, typed operations with validated
   parameters. There is no generic "run command" operation.
6. User-defined commands (deploy hooks, cron jobs) run only as that application's own Linux
   user, never as root.
7. Optimize V1 for one VPS, but keep the panel–agent interface transport-agnostic so that
   multiple VPSs can be supported later.
8. **Never modify what CloudForge owns** (`docs/05-cloudforge-integration.md`, sections 6 and 11):
   firewall rules, OS packages, `nginx.conf` and anything under `/etc/nginx` except
   `conf.d/zz-cloudops.conf`, `cloudforge-*` sites, Docker, Jenkins, `/opt/cloudforge`,
   `/var/lib/cloudforge`, Cloudflare zone settings and DNS records CloudOps did not mark. Do not
   rebuild a capability CloudForge already provides.
   *Approved exception (D-19, 2026-10-08):* `scripts/bootstrap-host.sh` installs the V1 hosting
   stack (PHP, MySQL, Composer, Node). It is infrastructure-layer tooling that the owner reviews and
   runs by hand; it is not part of the CloudOps runtime, and the agent still never installs
   packages.
9. CloudOps never depends on CloudForge at runtime. Never change the CloudForge repository from
   this project; CloudForge changes are proposed separately (`docs/04-roadmap.md`, CloudForge
   track).

## How to work

- Work phase by phase, following `docs/04-roadmap.md` (Phases 0–13, approved 2026-10-08; first
  milestone M1, "the boundary holds"). Do not start a phase before the previous one meets its exit
  criteria.
- Nothing is run on the VPS without the owner's explicit approval for that action.
- A feature is complete only when it is tested. Test agent operations on a disposable VM that
  matches the production OS, never first on the production VPS.
- Do not make architectural changes silently. Record each important decision in the
  "Decisions" section of `docs/02-architecture.md` with its rationale.
- Ask before anything that would touch the production VPS, existing services, or ports 80/443.
- Shell scripts must keep LF line endings (`.gitattributes` enforces this).

## Current status

**2026-10-09:** V1 acceptance 26/26; HTTPS live; the panel at https://panel.abdocloud.com behind
Cloudflare Access (`docs/PANEL-ACCESS.md`). The owner authorised the hosting-platform master plan
(`docs/CLOUDOPS-HOSTING-PLATFORM-MASTER-PLAN.md`, milestones M4–M12 in `docs/04-roadmap.md`) to be
worked autonomously on the CloudOps server, including the removal of test applications; the
production server keeps no test fixture (suites run through `agent/test/run-server-suites.sh`).

Master plan, end of 2026-10-09:

- **Done and installed:** M4–M12, off-server backups, the new-recovery-key workflow, browser
  invitations, website suspension, kept backups of deleted websites, website files in backups,
  checked restores, and DNS that follows addresses. Agent 0.15.0 and panel release
  `20261009T170645Z` run on the server, and every server suite passes
  (`docs/CLOUDOPS-SERVER-STATE.md`, last section).
- **Integration-test website:** https://test1.abdocloud.com (static, kept online):
  `agent/test/acceptance-static.sh` 53/53 and 11/11 from the Internet
  (`docs/INTEGRATION-TEST-WEBSITE.md`).
- **Cloudflare DNS:** connected for `abdocloud.com`, with the owner's zone-only token. Verified
  live: `dns` 25/25, acceptance 26/26.
- **Off-server backups (D-23):** to Cloudflare R2 (`docs/BACKUPS-OFF-SERVER.md`), connected by
  the owner and verified live (`remote` 27/27).
  - The credentials are entered in Settings → Backup storage, encrypted at rest, and sent to the
    agent per call as secret parameters.
  - Backups are encrypted with age before upload; the recovery key is the owner's.
  - The owner can make a new recovery key. Previous keys are kept (`backup_keys`, encrypted)
    until no copy names them, and each copy names its key (`recipient`).
  - Never print, log or commit those credentials or the recovery key.
- **Open:** Phase 12 (the owner's first real application), and the Phase 13 items that need a
  spare server. Not built: organizations, emailed invitations, owners managing members, a
  Node.js runtime, per-domain Origin CA tokens, DNS editing beyond A records, quotas.
- **Security model:** `docs/SECURITY-MODEL.md`. **Domains:** `docs/MULTI-DOMAIN.md`.
  **Hosting features:** `docs/HOSTING-PLATFORM.md`, `docs/FILE-MANAGER.md`.
- Every route about one website or domain goes through `AuthorizeWebsite`; a new route must be
  added to its ability map (closed otherwise). Every new agent operation needs a catalogue entry,
  schemas, an embedded-copy refresh and a sample in `panel/tests/Unit/ContractTest.php`.

Earlier status (2026-10-08):

Phases 0–7, 9 and 10 done, Phases 8, 11 and 13 partly, Phase 12 blocked (2026-10-08); V1
acceptance 24 of 26 (`docs/V1-ACCEPTANCE.md`), hardening in `docs/HARDENING-CHECKLIST.md`: decisions approved, host bootstrap,
repository and CI, contracts, the agent (M1), panel ↔ agent, application provisioning (M2),
Laravel deployment with automatic rollback and signed webhooks (M3), panel sign-in with mandatory
2FA and the web UI, application databases, queue workers and the scheduler, logs, health
checks and local backups with a tested restore, all verified on the server. Off-server backups
wait on decision D-23. HTTPS waits on the owner
actions listed in `docs/CLOUDOPS-SERVER-STATE.md` (Phase 8). Everything done to the server is
recorded in `docs/CLOUDOPS-SERVER-STATE.md`; keep it current with every server change. Phases are
worked in the order of `docs/04-roadmap.md`, under the owner's standing authorisation of
2026-10-08 for CloudOps-owned resources on the dedicated CloudOps server.
