# CloudOps — rules for working in this repository

CloudOps is a self-hosted hosting control panel that manages multiple PHP/Laravel
applications on one VPS. It is the **hosting layer** on top of **CloudForge**, the owner's
existing infrastructure tool, and must coexist safely with everything already running on the VPS.

## Source of truth

- `CLAUDE.md` and `docs/01`–`docs/05` are authoritative. Read `docs/01-overview-and-scope.md`,
  `docs/02-architecture.md` and `docs/05-cloudforge-integration.md` before changing anything, plus
  the docs for the area you touch.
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
9. CloudOps never depends on CloudForge at runtime. Never change the CloudForge repository from
   this project; CloudForge changes are proposed separately (`docs/04-roadmap.md`, CloudForge
   track).

## How to work

- Work phase by phase, following `docs/04-roadmap.md`. Do not start a phase before the previous
  one meets its exit criteria.
- A feature is complete only when it is tested. Test agent operations on a disposable VM that
  matches the production OS, never first on the production VPS.
- Do not make architectural changes silently. Record each important decision in the
  "Decisions" section of `docs/02-architecture.md` with its rationale.
- Ask before anything that would touch the production VPS, existing services, or ports 80/443.
- Shell scripts must keep LF line endings (`.gitattributes` enforces this).

## Current status

Phase 0: specification and infrastructure audit. **No application code yet.** Implementation
starts only after the audit results are recorded in `docs/03-infrastructure-audit.md` and the
owner explicitly approves starting.
