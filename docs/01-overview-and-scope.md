# 01 — Overview and scope

## What CloudOps is

CloudOps is a self-hosted hosting control panel for one VPS. It hosts many PHP and Laravel
applications side by side, in the style of shared hosting (cPanel, Hostinger hPanel). Domains,
databases, SSL, deployments and environment variables are all managed from one web interface.

CloudOps is the **hosting layer**. It runs on servers prepared by **CloudForge**, the owner's
existing infrastructure tool, and does not duplicate what CloudForge already does (see
"Relationship with CloudForge" below and `05-cloudforge-integration.md`).

## The problem it solves

Today, every new application needs its own Dockerfile, docker-compose file, Jenkinsfile, Jenkins
pipeline, Nginx configuration, SSL setup, database and environment file. The same work is
repeated for each project, and each project's setup drifts from the others.

**Primary V1 objective:**

> Replace the repetitive per-project Jenkins/Docker/manual deployment process with one reusable
> hosting control plane.

When it works, adding an application means filling in a form (type, domain, PHP version, Git
repository, branch) and pushing code. CloudOps creates and maintains everything else.

## Target users

| User | Version | Notes |
|---|---|---|
| The VPS owner (single operator, full access) | V1 | The only user in V1. |
| Team members with access to specific applications | Later | Needs roles and per-application permissions. |
| External customers, resellers, billing | Out of scope | CloudOps is not a commercial hosting product. |

## Main use cases

1. Create a Laravel application from a Git repository, with domain, database and SSL, in one flow.
2. Push to the configured branch and have the application redeploy automatically.
3. Create a plain PHP application the same way.
4. Create and manage MySQL/MariaDB databases and users for an application.
5. Edit an application's environment variables without SSH.
6. Read deployment logs and application, Nginx and PHP error logs without SSH.
7. See which release is live and recover automatically from a failed deployment.

## Application types

| Type | Version | What CloudOps manages |
|---|---|---|
| **PHP application** | V1 | Linux user, directories, PHP-FPM pool, Nginx site, SSL, optional database, Git deployment. |
| **Laravel application** | V1 | Everything in "PHP application", plus the Laravel deployment steps, scheduler and queue workers. |
| Static site | Later | Nginx site serving files, with an optional build step. |
| WordPress | Later | PHP application with WordPress-specific setup. |
| Node.js / Python | Later | A managed process plus a reverse proxy. |
| ~~Reverse proxy to a container or port~~ | Not in CloudOps (proposed, D-02) | Already done by CloudForge (Nginx manager and Jenkins domain automation). CloudOps shows these routes read-only and never claims their hostnames. |
| ~~Managed Docker application~~ | Not in CloudOps (proposed, D-02) | Docker and container applications belong to CloudForge. Docker is never required for PHP/Laravel. |

## V1 goals

- One reusable deployment model for PHP and Laravel, with no per-project Dockerfile, Jenkinsfile
  or hand-written Nginx config.
- Safe coexistence with everything already running on the VPS.
- A security model in place from the first phase: unprivileged panel, privileged local agent with
  an allowlisted interface, 2FA, restricted panel access, encrypted secrets, audit log.
- Zero-downtime, release-based deployments with health checks and automatic revert on failure.
- A clean boundary with CloudForge: CloudOps never manages what CloudForge owns, and works
  whether or not the CloudForge desktop app is running.

## V1 non-goals

- Reproducing the full cPanel/hPanel feature set.
- Email hosting (mailboxes, webmail, spam filtering). Applications send mail through an external
  SMTP provider.
- Running its own DNS server, or registering and transferring domains.
- Customers, resellers, hosting plans, quotas or billing.
- Website builders, one-click installers beyond the supported application types, or AI assistants.
- Multiple VPSs (the design leaves room for them; see `04-roadmap.md`).
- Migrating existing applications automatically. Existing applications are imported only when
  the owner explicitly chooses to.
- Anything CloudForge owns: provisioning servers, cloud networks and firewalls, host firewall
  rules, installing OS packages, Docker, Jenkins, container applications and their routes,
  Cloudflare zone settings.

## Relationship with CloudForge

CloudForge is the owner's existing desktop application for infrastructure. It provisions servers
(Pulumi, Oracle Cloud and AWS), configures them over SSH (Ansible profiles for Docker, Jenkins,
Nginx, PostgreSQL), manages host and cloud firewalls, Cloudflare, Nginx reverse-proxy sites,
certificates, and container applications deployed through Jenkins pipelines.

It does not manage PHP, PHP-FPM, MySQL/MariaDB, native Git deployments, releases, Linux users per
application, cron, queue workers or application backups, and it only runs while its desktop app
is open. That is exactly the gap CloudOps fills.

| Layer | Product | Owns |
|---|---|---|
| Infrastructure | CloudForge | Servers, networks, firewalls, OS packages, the Nginx installation, Docker, Jenkins, container applications, Cloudflare zone settings |
| Hosting | CloudOps | Native PHP/Laravel applications and everything they need on the server: users, PHP-FPM pools, their Nginx sites, certificates, databases, deployments, workers, cron, logs, backups |

Rules:

- Each server resource, and each hostname, has exactly one owner. CloudOps never modifies what
  CloudForge owns, and CloudForge already never modifies what it did not create.
- CloudOps never depends on CloudForge at runtime. CloudForge has no API and is often closed;
  CloudOps works on its own once the server is prepared.
- When CloudOps needs something from the infrastructure layer (a port opened, a PHP version
  installed, a larger server), it tells the owner, who does it in CloudForge.

The full boundary, interfaces, lifecycle and failure scenarios are in
`05-cloudforge-integration.md`.

## Capability areas

Each area lists what V1 covers. The phase that delivers it is in `04-roadmap.md`.

### Domain management
Attach one or more domains to an application (primary domain, aliases, redirect to the primary
domain). Verify that a domain reaches this server before issuing a certificate. A hostname
already served by CloudForge or by any other existing Nginx configuration cannot be attached. V1
does not register domains or host DNS.

### Cloudflare integration
The domains are in Cloudflare, which CloudForge already manages. CloudOps uses **its own**
narrowly scoped token (separate from CloudForge's) to list zones for the domain picker, check how
a hostname is proxied, and issue Cloudflare Origin CA certificates. In V1 the owner creates DNS
records (in Cloudflare or CloudForge). Zone settings (SSL mode, HSTS, cache, rules, cache purge)
stay with CloudForge. Later, CloudOps may create and update DNS records for its own hostnames,
marked `Managed by CloudOps`, and never touches records it did not mark.

### MySQL
Create a database and a dedicated user per application, change passwords, import and export
`.sql` files (V1 uses MySQL 8.0; MariaDB is not used). A database client in the browser
(phpMyAdmin or Adminer, behind panel authentication) comes after V1. CloudOps never reads,
modifies or drops databases it did not create.

### SSL
Automatic certificates for every domain attached to an application, with a force-HTTPS option:
Cloudflare Origin CA for proxied hostnames, Let's Encrypt for DNS-only hostnames, renewed on the
server itself (not dependent on a desktop app). Certificates CloudOps did not issue, including
CloudForge's, are never renewed, replaced or deleted.

### Git deployment
Deploy from GitHub, GitLab or any Git server over SSH, using a per-application read-only deploy
key generated on the server. Push-to-deploy through a signed webhook. Manual "Deploy now".
Release-based, zero-downtime deployments with health checks (see `02-architecture.md`).

### Environment variables
Edit an application's `.env` from the panel. Values are encrypted at rest, masked in the UI by
default, and never written to logs. Changing them triggers a configuration refresh, not a full
deploy.

### Deployment logs
Every deployment keeps its full step-by-step log, with timing, exit status, the commit deployed
and who started it. Secrets are masked in the log output.

### File management
*After V1 (approved roadmap, 2026-10-08).* A browser file manager confined to the application's
directory: browse, upload, download, edit
text files, rename, move, delete, zip and unzip. All file operations run as the application's
Linux user and cannot escape its directory (no path traversal, no following symlinks outside).

### Cron
The Laravel scheduler entry is created automatically for Laravel applications. Custom cron jobs
run as the application's user, inside its directory.

### Queue workers
Laravel queue workers run as systemd services under the application's user, restart
automatically, and are restarted on every deployment. The number of workers and the queue names
are configurable.

### Backups
Scheduled and on-demand backups of an application's files, database and environment, with
retention and one-click restore, plus off-server copies (for example Cloudflare R2 or another
S3-compatible store). Off-server copies are part of V1 because CloudForge can replace or destroy
the server, and a replaced server starts empty.

### Monitoring
Server CPU, memory, disk and load; per-application status (health endpoint, PHP-FPM, workers);
certificate expiry. Alerting comes later.

### Security
Unprivileged panel; privileged local agent with an allowlisted, typed interface; one Linux user
and one PHP-FPM pool per application; 2FA; the panel reachable only through a restricted entry
point; encrypted secrets; signed webhooks; an audit log of every privileged operation.
Details in `02-architecture.md`.

### Existing-server compatibility
CloudOps is installed on a VPS that already runs applications, many of them managed by
CloudForge. It adds its own configuration files in its own directories, never edits or deletes
files it did not create, never restarts services it does not own except to reload configuration
after a validated change, and does not take over ports 80/443 without a planned, owner-approved
cut-over (see `02-architecture.md`). Existing applications, including CloudForge's Docker and
Jenkins applications, keep running unchanged unless the owner chooses to move one to CloudOps.
