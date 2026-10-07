# 03 — Infrastructure audit

> **For the CloudOps server (`always-free-arm`), the audit is recorded in
> `CLOUDOPS-SERVER-BASELINE.md` (2026-10-07).** This template was written for a server shared with
> existing applications and has not been filled in (conflict C-9 in
> `CLOUDOPS-V1-APPROVED-DECISIONS.md`). The audit of the older shared server is
> `CLOUDOPS-VPS-AUDIT.md`.

> **Status: PENDING AUDIT.** Nothing below describes the real VPS yet. Every value marked
> `⏳ pending` is filled in from the output of `scripts/vps-audit.sh` or from CloudForge.
> Nothing is guessed.

This document records what is running on the existing VPS, so that CloudOps can be designed to
coexist with it. It is the input for the decisions marked **Pending audit** in
`02-architecture.md`.

It has two sources:

- **CloudForge** (section 0): what CloudForge already knows reliably (its target record, Nginx
  sites, certificates, Jenkins pipelines, Cloudflare records, firewall rules). The owner copies
  these from the CloudForge app; the script does not try to rediscover them in detail.
- **The audit script** (sections 1–16): what must be verified on the server itself, including
  everything CloudForge does not manage (PHP, MySQL, cron, users, non-CloudForge sites) and
  CloudForge's footprint as it actually exists on disk.

Recording rules:

- Never paste passwords, keys, tokens or `.env` values here. The script masks them; check again
  before pasting.
- Public IP addresses can be replaced with `x.x.x.x`.
- When the VPS changes significantly, re-run the script and update this document.

## How to run the audit

The script is read-only. It does not write files (not even temporary ones), restart services,
install packages or make network calls. Secrets are masked and anything it cannot inspect safely
is marked `[NOT INSPECTED]`. Read it before running it: `scripts/vps-audit.sh`.

It needs root to see everything (other users' processes, crontabs, certificates, firewall
rules, Docker). Without root it still runs, but reports less.

Use the same SSH user and key that CloudForge uses for this server (shown on its VPS target). On
Oracle Cloud images that user is usually `opc` (Oracle Linux) or `ubuntu`, both with passwordless
sudo, so Option 1 works. CloudForge itself does not need to be open.

**Option 1: nothing stored on the server (recommended).** Run this from your own machine, in the
repository folder. It needs SSH as root, or a user with passwordless sudo:

```bash
ssh root@YOUR_VPS 'bash -s' < scripts/vps-audit.sh > vps-audit-report.txt
# or, with passwordless sudo:
ssh YOUR_USER@YOUR_VPS 'sudo bash -s' < scripts/vps-audit.sh > vps-audit-report.txt
```

**Option 2: sudo asks for a password.** Copy the script, run it, then delete both files:

```bash
scp scripts/vps-audit.sh YOUR_USER@YOUR_VPS:/tmp/cloudops-audit.sh
ssh -t YOUR_USER@YOUR_VPS 'sudo bash /tmp/cloudops-audit.sh > ~/cloudops-audit.txt'
scp YOUR_USER@YOUR_VPS:~/cloudops-audit.txt vps-audit-report.txt
ssh YOUR_USER@YOUR_VPS 'rm /tmp/cloudops-audit.sh ~/cloudops-audit.txt'
```

Then:

1. Read `vps-audit-report.txt` before sharing it. Mask anything you consider sensitive.
2. Paste it into the conversation (or attach it). Do not commit it: it is listed in `.gitignore`.
3. The results are summarized into the sections below.

Expected footprint: the normal SSH and sudo entries in the system's authentication log, and, if
MySQL login logging is enabled, one login entry. It usually takes under two minutes.

## 0. From CloudForge (owner-provided)

*Source: the CloudForge app, for the project and VPS target that holds this server. Copy names,
domains, ports and states only; never credentials.*

| Item | Where in CloudForge | Value |
|---|---|---|
| Project and VPS target name; created by Pulumi or added manually | Ansible → targets; Infrastructure → managed stacks | ⏳ pending |
| Cloud provider, region, shape (CPU/RAM), OS image, architecture | Infrastructure plan / stack outputs | ⏳ pending |
| Last readiness check (OS, package manager, SELinux, Docker) | Ansible → Check readiness | ⏳ pending |
| Ansible profiles installed (Docker, Jenkins, Nginx, PostgreSQL, …) | Ansible → Refresh states | ⏳ pending |
| Runtime mode (`legacy`/`hybrid`/`managed`) and reverse-proxy mode | VPS Runtime | ⏳ pending |
| Nginx: native or container; managed sites (domain → upstream port, SSL) | Nginx | ⏳ pending |
| Certificates (domain, authority, expiry) and Let's Encrypt renewal registrations | SSL & Domains; Settings | ⏳ pending |
| Jenkins pipelines (application, domain, `HOST_PORT`, repository, deployment mode) | Jenkins Pipelines | ⏳ pending |
| Cloudflare zones; records marked `Managed by CloudForge`; SSL mode per zone | Cloudflare | ⏳ pending |
| Provider firewall rules (open ports and sources) | Firewall | ⏳ pending |
| Containers and Compose projects (names, published ports) | Containers / VPS Runtime | ⏳ pending |

## 1. Host and resources

*Source: report sections 1–2.*

| Item | Value |
|---|---|
| OS and version | ⏳ pending |
| Kernel / virtualization | ⏳ pending |
| CPU cores | ⏳ pending |
| RAM / swap | ⏳ pending |
| Disk size / free space | ⏳ pending |

## 2. Ports 80/443 and the edge

*Source: report sections 3, 5, 11, 17. Decides D-14.*

| Item | Value |
|---|---|
| Process listening on 80 | ⏳ pending |
| Process listening on 443 (TCP and UDP) | ⏳ pending |
| Edge scenario (A/B/C/D in `02-architecture.md` section 7) | ⏳ pending |
| Cloudflare Tunnel in use | ⏳ pending |
| Other listening ports that matter | ⏳ pending |

## 3. Web servers and existing sites

*Source: report sections 5–6.*

| Item | Value |
|---|---|
| Host Nginx (version, active) | ⏳ pending |
| Host Apache / Caddy / other | ⏳ pending |
| Existing control panels or deploy tools | ⏳ pending |
| Number of enabled site files, of which CloudForge-managed (`cloudforge-*.conf`) | ⏳ pending |
| `/etc/nginx/conf.d/*.conf` included by `nginx.conf` (required by D-17) | ⏳ pending |

Existing sites (one row per site):

| Domain(s) | Served by | Owner (CloudForge / other) | Root or upstream | Notes |
|---|---|---|---|---|
| ⏳ pending | | | | |

## 4. Domains

*Source: report section 20, cross-checked with section 0.*

| Domain | Found in | Owner (CloudForge / other) | Currently serving | Candidate for CloudOps |
|---|---|---|---|---|
| ⏳ pending | | | | |

## 5. Certificates

*Source: report section 7.*

| Item | Value |
|---|---|
| Issuers (Let's Encrypt, Cloudflare Origin, other) | ⏳ pending |
| Renewal method (certbot HTTP, certbot DNS-Cloudflare, acme.sh, other) | ⏳ pending |
| Certificates expiring within 30 days | ⏳ pending |

## 6. PHP

*Source: report section 8.*

| Item | Value |
|---|---|
| Installed PHP versions | ⏳ pending |
| PHP-FPM services active | ⏳ pending |
| Existing pools and their users | ⏳ pending |
| Package source (ondrej/sury, Remi, or distribution) | ⏳ pending |
| Extensions missing for Laravel (per version) | ⏳ pending |
| PHP versions required by existing apps | ⏳ pending |

## 7. Build tools

*Source: report section 9.*

| Item | Value |
|---|---|
| Composer | ⏳ pending |
| Node.js / npm (and nvm, if used) | ⏳ pending |
| Git | ⏳ pending |
| PM2 | ⏳ pending |

## 8. Databases

*Source: report section 10. Decides D-11.*

| Item | Value |
|---|---|
| Engine and version | ⏳ pending |
| Runs on host or in Docker | ⏳ pending |
| Listens on (localhost / all interfaces) | ⏳ pending |
| Number of databases, total size | ⏳ pending |
| Other database engines (PostgreSQL, Redis) | ⏳ pending |

## 9. Docker

*Source: report section 11. Networks, volumes and Runtime ownership come from CloudForge
(section 0).*

| Item | Value |
|---|---|
| Docker Engine / Compose versions | ⏳ pending |
| Running containers | ⏳ pending |
| Compose projects and their directories | ⏳ pending |
| Containers publishing ports on all interfaces | ⏳ pending |
| Proxy containers and the domains they route | ⏳ pending |

## 10. Existing applications

*Source: report sections 12 and 18.*

| Application | Type | Location | PHP / Laravel version | Deployed by | Domain(s) |
|---|---|---|---|---|---|
| ⏳ pending | | | | | |

## 11. Scheduled jobs and background processes

*Source: report sections 13–14.*

| Item | Value |
|---|---|
| System and user cron jobs related to applications | ⏳ pending |
| Supervisor programs | ⏳ pending |
| Custom systemd services | ⏳ pending |
| Running queue workers / PM2 processes | ⏳ pending |

## 12. Users, access and security

*Source: report sections 15–16.*

| Item | Value |
|---|---|
| Users related to web applications | ⏳ pending |
| Members of `docker` and `sudo` groups | ⏳ pending |
| SSH settings (root login, password authentication) | ⏳ pending |
| Firewall (UFW / firewalld / nftables) and open ports | ⏳ pending |
| Docker ports bypassing the firewall | ⏳ pending |
| SELinux mode and relevant booleans (`httpd_can_network_connect`, …) | ⏳ pending |
| fail2ban, automatic updates | ⏳ pending |

## 13. Cloudflare

*Source: report section 17. Account settings are not visible from the server.*

| Item | Value |
|---|---|
| Real-IP configuration in Nginx | ⏳ pending |
| Origin certificates in use | ⏳ pending |
| SSL mode per zone | ⏳ pending (from CloudForge, section 0) |
| Origin restricted to Cloudflare IPs | ⏳ pending (owner) |

## 14. CloudForge footprint on the server

*Source: report section 19. Confirms on disk what section 0 says.*

| Item | Value |
|---|---|
| `/opt/cloudforge` contents (Ansible runtime, Compose projects, apps, certificates, webroot) | ⏳ pending |
| `/var/lib/cloudforge/nginx` (number of backups, last reload result) | ⏳ pending |
| CloudForge-managed Nginx sites and their domains | ⏳ pending |
| Docker resources labelled by CloudForge | ⏳ pending |
| CloudForge systemd drop-ins (Jenkins, Docker) | ⏳ pending |
| CloudForge firewall markers (nft table, iptables comments) | ⏳ pending |
| Jenkins folders created by CloudForge | ⏳ pending |
| Any previous CloudOps installation | ⏳ pending |

## 15. Conflicts and risks

*Source: report section 21.*

| # | Finding | Impact on CloudOps | Action |
|---|---|---|---|
| ⏳ pending | | | |

## 16. Decisions resolved by this audit

| Decision | Outcome | Date |
|---|---|---|
| Which server(s) CloudOps runs on | ⏳ pending | |
| D-11 MySQL/MariaDB server to use | ⏳ pending | |
| D-14 Edge ownership of ports 80/443 (host Nginx expected) | ⏳ pending | |
| D-15 Base directory | ⏳ pending | |
| D-19 Who installs the hosting stack (CloudForge profiles or manual) | ⏳ pending (owner) | |
| D-20 OS family and SELinux handling | ⏳ pending | |
| PHP versions CloudOps must support from day one | ⏳ pending | |
| Node.js version for builds | ⏳ pending | |
