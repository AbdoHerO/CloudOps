# CloudOps

A self-hosted hosting control panel for one VPS: deploy and manage many Laravel, PHP, static
(React, Vue, Vite, Next.js exports) and Next.js applications from one place (domains, databases, SSL, Git deployments, environment variables),
like shared hosting, alongside the applications already running on the server.

CloudOps is the hosting layer. The infrastructure layer (servers, firewalls, packages, Nginx
installation, Docker, Jenkins, Cloudflare zones) is CloudForge, the owner's existing tool.

> **Status (2026-10-10):**
> - Phases 0–11 are done; Phase 13 is partly done (two items need a spare server).
> - Phase 12, the first real application, waits on the owner's choice.
> - Everything is verified on the CloudOps server (agent 0.17.0).
> - **Node.js apps** (any Node.js server, `npm start`) since agent 0.17.0: suite `node` 188/188;
>   the owner's booklet application runs at https://wiam.abdocloud.com.
> - **Static websites built from Git (React, Vue, Vite, Next.js exports) and Next.js websites
>   with their own Node.js process** ([docs/NODE-RUNTIME.md](docs/NODE-RUNTIME.md)): server suite
>   `node` 166/166.
> **V1 acceptance: 26 of 26 items pass ([docs/V1-ACCEPTANCE.md](docs/V1-ACCEPTANCE.md)); `https://abdocloud.com` is served by CloudOps.**
> **The panel is online at https://panel.abdocloud.com behind Cloudflare Access, owner account created in the browser ([docs/PANEL-ACCESS.md](docs/PANEL-ACCESS.md)).**
> **Hosting workflow (create → domains → deploy → rollback → suspend → delete): H1–H27 ([docs/HOSTING-WORKFLOW.md](docs/HOSTING-WORKFLOW.md)); certificates: [docs/CERTIFICATES.md](docs/CERTIFICATES.md).**
> **Hosting platform (master plan M4–M12, 2026-10-09).** Installed on the server (agent 0.15.0), every server suite passing:
> - independent managed domains with zone-only Cloudflare DNS ([docs/MULTI-DOMAIN.md](docs/MULTI-DOMAIN.md));
> - a browser File Manager ([docs/FILE-MANAGER.md](docs/FILE-MANAGER.md));
> - websites from a ZIP, hosting jobs, the redesigned panel, a plain-language audit log, hosting
>   accounts with roles and browser invitations, suspension, and safe restores
>   ([docs/HOSTING-PLATFORM.md](docs/HOSTING-PLATFORM.md));
> - a live static integration-test website, https://test1.abdocloud.com
>   ([docs/INTEGRATION-TEST-WEBSITE.md](docs/INTEGRATION-TEST-WEBSITE.md));
> - the security model in [docs/SECURITY-MODEL.md](docs/SECURITY-MODEL.md).
> The agent (Go) and the panel (Laravel, sign-in with mandatory 2FA) provision applications,
> deploy Laravel applications from Git with automatic rollback and signed webhooks, and manage
> their MySQL databases, queue workers and scheduler, with logs, health checks and local backups
> with a tested restore, copied encrypted to the owner's Cloudflare R2 bucket
> ([docs/BACKUPS-OFF-SERVER.md](docs/BACKUPS-OFF-SERVER.md)). Next: the first real application
> (Phase 12). Progress: [docs/04-roadmap.md](docs/04-roadmap.md);
> server changes: [docs/CLOUDOPS-SERVER-STATE.md](docs/CLOUDOPS-SERVER-STATE.md).

## Why

Every new application currently needs its own Dockerfile, Jenkinsfile, compose file, Nginx
configuration, SSL setup and database. CloudOps replaces that per-project work with one reusable
hosting control plane.

## Documentation

The documents below are the source of truth for the project.

| Document | Contents |
|---|---|
| [CLAUDE.md](CLAUDE.md) | Rules for anyone (human or AI) working in this repository |
| [docs/CLOUDOPS-V1-APPROVED-DECISIONS.md](docs/CLOUDOPS-V1-APPROVED-DECISIONS.md) | **The owner's approval of 2026-10-08**: every V1 decision, and the open conflicts with docs 01–05. Wins where they disagree |
| [docs/CLOUDOPS-V1-ROADMAP.md](docs/CLOUDOPS-V1-ROADMAP.md) | The V1 roadmap as proposed and reviewed. The working phase plan is `docs/04-roadmap.md` |
| [docs/01-overview-and-scope.md](docs/01-overview-and-scope.md) | What CloudOps is, users, use cases, V1 goals and non-goals, application types, capability areas |
| [docs/02-architecture.md](docs/02-architecture.md) | Panel, agent and security boundary, ownership rules, runtime model, deployment specification, decisions |
| [docs/03-infrastructure-audit.md](docs/03-infrastructure-audit.md) | Audit template written for a shared server, and how to run the audit |
| [docs/PANEL-ACCESS.md](docs/PANEL-ACCESS.md) | **Opening the panel**: the URL, Cloudflare Access, the checks the panel adds, the browser owner setup, verification, what remains |
| [docs/CERTIFICATES.md](docs/CERTIFICATES.md) | **HTTPS**: managed domains, wildcard and per-hostname certificates, automatic HTTPS for new hostnames, automatic renewal, rollback on a refused certificate, logs and monitoring |
| [docs/HOSTING-WORKFLOW.md](docs/HOSTING-WORKFLOW.md) | **How hosting works**: what happens when an application is created for a domain and deployed; domains, DNS, PHP-FPM, Nginx, MySQL, environment, deployment, rollback, workers, scheduler, logs, backups, capacity, deletion, security, HTTPS later, production checklist |
| [docs/V1-ACCEPTANCE.md](docs/V1-ACCEPTANCE.md) | The V1 acceptance test (26 items) and its results on the server |
| [docs/HOSTING-PLATFORM.md](docs/HOSTING-PLATFORM.md) | **The hosting platform (M4–M12)**: design system, hosting jobs, websites from a ZIP, audit log, hosting accounts, managed domains, backups |
| [docs/FILE-MANAGER.md](docs/FILE-MANAGER.md) | The File Manager: areas, operations, the sandbox, limits, tests |
| [docs/MULTI-DOMAIN.md](docs/MULTI-DOMAIN.md) | Independent managed domains: onboarding, states, Cloudflare DNS with one zone-only token per domain, addresses, isolation |
| [docs/BACKUPS-OFF-SERVER.md](docs/BACKUPS-OFF-SERVER.md) | **Off-server backups** to Cloudflare R2: panel-managed credentials (encrypted), backups encrypted on the server, the recovery key, restoring, losing the server, usage |
| [docs/INTEGRATION-TEST-WEBSITE.md](docs/INTEGRATION-TEST-WEBSITE.md) | **The live integration-test website** https://test1.abdocloud.com: how it was created and verified through the panel, with the evidence |
| [docs/SECURITY-MODEL.md](docs/SECURITY-MODEL.md) | **The security model**: root boundary, application, people and domain isolation, filesystem sandbox, archives, Cloudflare credentials, secrets |
| [docs/HARDENING-CHECKLIST.md](docs/HARDENING-CHECKLIST.md) | Phase 13 checklist and the security properties, each with its evidence |
| [docs/04-roadmap.md](docs/04-roadmap.md) | **The approved phase plan**: Phases 0–13, milestones M1–M3, exit criteria, what comes after V1, the CloudForge track |
| [docs/05-cloudforge-integration.md](docs/05-cloudforge-integration.md) | What CloudForge does, the ownership boundary, interfaces, lifecycle, failure scenarios |
| [docs/BOOTSTRAP.md](docs/BOOTSTRAP.md) | Review package for the host bootstrap: packages, repository, services, ports, files, secrets, rollback, commands |
| [docs/CLOUDOPS-SERVER-STATE.md](docs/CLOUDOPS-SERVER-STATE.md) | **What has been done to the server**, phase by phase, with verification and undo |
| [docs/CLOUDOPS-SERVER-BASELINE.md](docs/CLOUDOPS-SERVER-BASELINE.md) | The CloudOps server as provisioned (2026-10-07, before Nginx was installed): the "before" snapshot |
| [docs/CLOUDOPS-ARCHITECTURE-DECISION.md](docs/CLOUDOPS-ARCHITECTURE-DECISION.md) | Why CloudOps is a separate repository, and the Laravel + Go decision |
| [docs/CLOUDOPS-V1-STARTUP-PLAN.md](docs/CLOUDOPS-V1-STARTUP-PLAN.md) | What had to exist now, before installation, and later |
| [docs/CLOUDOPS-HANDOFF.md](docs/CLOUDOPS-HANDOFF.md) | Handoff from the specification session: everything learned, options A–E, risks, decision table |
| [docs/CLOUDOPS-VPS-AUDIT.md](docs/CLOUDOPS-VPS-AUDIT.md) | Historical: read-only audit of the older shared server, which led to a dedicated CloudOps server |

`docs/Investigation_GPT.md` is earlier background research. Where it disagrees with the documents
above, they take precedence.

## Repository layout

```text
CLAUDE.md
README.md
.github/workflows/ci.yml   hygiene, ShellCheck; Go and PHP jobs once their code exists
agent/                     Go agent (Phase 4)
panel/                     Laravel panel (Phase 5)
contracts/                 operation catalogue, deny list, schemas (Phase 3)
docs/                      specification, approved decisions, roadmap, review packages
scripts/
  bootstrap-host.sh        host runtime bootstrap (D-19): reviewed and run by the owner
  vps-audit.sh             read-only server audit
```

## Host bootstrap

`scripts/bootstrap-host.sh` installs PHP 8.3, MySQL 8.0, Composer 2 and Node.js on the clean
Ubuntu 24.04 ARM64 CloudOps server, plus swap, and nothing else. It is reviewed and run by the
owner, never by the agent. Read [docs/BOOTSTRAP.md](docs/BOOTSTRAP.md) first; always start with
`--dry-run`.

## Running the VPS audit

```bash
ssh root@YOUR_VPS 'bash -s' < scripts/vps-audit.sh > vps-audit-report.txt
```

The script is read-only and masks secrets. See
[docs/03-infrastructure-audit.md](docs/03-infrastructure-audit.md) for other ways to run it and
what it collects.
