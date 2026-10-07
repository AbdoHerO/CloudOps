# CloudOps

A self-hosted hosting control panel for one VPS: deploy and manage many PHP and Laravel
applications from one place (domains, databases, SSL, Git deployments, environment variables),
like shared hosting, alongside the applications already running on the server.

CloudOps is the hosting layer. The infrastructure layer (servers, firewalls, packages, Nginx
installation, Docker, Jenkins, Cloudflare zones) is CloudForge, the owner's existing tool.

> **Status: Phase 0, specification and infrastructure audit.** There is no application code yet.

## Why

Every new application currently needs its own Dockerfile, Jenkinsfile, compose file, Nginx
configuration, SSL setup and database. CloudOps replaces that per-project work with one reusable
hosting control plane.

## Documentation

The documents below are the source of truth for the project.

| Document | Contents |
|---|---|
| [CLAUDE.md](CLAUDE.md) | Rules for anyone (human or AI) working in this repository |
| [docs/01-overview-and-scope.md](docs/01-overview-and-scope.md) | What CloudOps is, users, use cases, V1 goals and non-goals, application types, capability areas |
| [docs/02-architecture.md](docs/02-architecture.md) | Panel, agent and security boundary, ownership rules, runtime model, deployment specification, decisions |
| [docs/03-infrastructure-audit.md](docs/03-infrastructure-audit.md) | What runs on the existing VPS (filled in from the audit) and how to run the audit |
| [docs/04-roadmap.md](docs/04-roadmap.md) | Phases, milestones and exit criteria |
| [docs/05-cloudforge-integration.md](docs/05-cloudforge-integration.md) | What CloudForge does, the ownership boundary, interfaces, lifecycle, failure scenarios |
| [docs/CLOUDOPS-HANDOFF.md](docs/CLOUDOPS-HANDOFF.md) | Handoff to the `infrastructure_as_code` session: everything learned so far, repository options A–E, open questions, decision table. The repository/module architecture is not decided. |

`docs/Investigation_GPT.md` is earlier background research. Where it disagrees with the documents
above, they take precedence.

## Repository layout

```text
CLAUDE.md
README.md
docs/
  01-overview-and-scope.md
  02-architecture.md
  03-infrastructure-audit.md
  04-roadmap.md
  05-cloudforge-integration.md
scripts/
  vps-audit.sh        read-only audit of the existing VPS
```

## Running the VPS audit

```bash
ssh root@YOUR_VPS 'bash -s' < scripts/vps-audit.sh > vps-audit-report.txt
```

The script is read-only and masks secrets. See
[docs/03-infrastructure-audit.md](docs/03-infrastructure-audit.md) for other ways to run it and
what it collects.
