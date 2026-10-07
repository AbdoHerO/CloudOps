# 05 — CloudForge integration

CloudForge is the owner's existing infrastructure tool. This document defines how CloudOps sits
on top of it without duplicating it or competing for the same server resources.

> Based on a read-only review of CloudForge v0.4.1 (`main`, last commit 2026-09-10): its docs and
> its source code. CloudForge was not modified. Decisions marked **Proposed** need the owner's
> approval; they are listed in `02-architecture.md` (D-16 to D-21).

## 1. The layering

```text
                 CloudForge  (Windows desktop app, runs on demand)
          infrastructure · server configuration · Docker/Jenkins apps
                          │  SSH (pinned host key)
                          ▼
              ┌──────────────────────────┐
              │            VPS           │   OS, firewall, Nginx package,
              │                          │   Docker, Jenkins, PHP/MySQL packages
              └────────────┬─────────────┘
                           │ runs on the server, always on
              ┌────────────▼─────────────┐
              │         CloudOps         │   native PHP/Laravel hosting
              │   panel + local agent    │   (apps, pools, vhosts, releases,
              └────────────┬─────────────┘    databases, certs, workers, cron)
                 ┌─────────┴─────────┐
                 ▼                   ▼
            Laravel apps          PHP apps

   Docker/Jenkins applications (including reverse-proxied containers) stay in CloudForge.
```

The two products never call each other at runtime. They share one server and stay out of each
other's way through **ownership rules that both already follow**: each manages only what carries
its own marker and treats everything else as read-only.

## 2. What CloudForge is

| Aspect | Fact |
|---|---|
| Product | Local-first **Electron desktop app** (single user, Windows), TypeScript monorepo, Clean Architecture |
| Local data | SQLite (Prisma) per user profile; secrets encrypted with the OS keychain (DPAPI); passkey-protected project workspaces |
| Provisioning | **Pulumi Automation API** with a local file backend: Oracle Cloud (VCN, subnet, security list, instance, volume) and AWS (VPC, security group, EC2, EBS). No DNS or load balancers. |
| Existing servers | Supported as saved **VPS targets** (host, user, SSH key, pinned host-key fingerprint). Pulumi cannot import them. |
| Reaching servers | **SSH only** (`ssh2`), root or passwordless sudo. **No agent, daemon, cron job or timer is installed on the VPS.** |
| Server configuration | Built-in **Ansible profiles**, run on the VPS itself from a venv in `/opt/cloudforge/ansible`: Docker, Dockhand, Portainer, Jenkins, Nginx, PostgreSQL (container) |
| Applications | Deployed by **Jenkins pipelines** (repository Jenkinsfile, usually Docker Compose), raw Compose files, or simple `docker run` templates. CloudForge never runs `git`, builds or installs code itself. |
| Background work | SSL renewal and Cloudflare sync run **only while the desktop app is open** with the project unlocked |
| API for other tools | **None.** No HTTP server, CLI or socket; everything is internal Electron IPC. Readable artifacts: files and labels it leaves on the server, and its portable backup format. |

## 3. What CloudForge manages today

| Area | What it does | Footprint on the VPS |
|---|---|---|
| Cloud resources | Create, update, replace, destroy VMs and networks via Pulumi; start/stop/terminate instances; edit OCI security lists | — |
| Host firewall | Opens ports (additive only) on ufw, firewalld, nftables or iptables; persists rules | nft table `inet cloudforge`, comment `CloudForge managed service`, `/etc/nftables.conf` rewritten on nftables hosts |
| Docker | Installs Docker CE, manages containers (start/stop/remove/logs), Compose projects, networks (Runtime apply) | `/opt/cloudforge/compose/<project>/`, `/opt/cloudforge/apps/…`, labels `io.cloudforge.*` and `com.cloudforge.*` |
| Jenkins | Installs Jenkins natively; creates one folder per VPS and one job per app over the Jenkins HTTP API; pushes GitHub and env-file credentials | Jenkins service + drop-in `jenkins.service.d/cloudforge.conf`, folders `cloudforge-<target>-<id>` |
| Nginx | Installs native Nginx; creates reverse-proxy sites (`proxy_pass` to `127.0.0.1:<port>` or a container); edits `nginx.conf`; validates, reloads, backs up and restores | `/etc/nginx/conf.d/cloudforge-<domain>.conf` (header `# cloudforge-site:`), `/var/lib/cloudforge/nginx/backups/*.tar.gz` |
| SSL | Let's Encrypt via a throwaway Certbot container (HTTP-01 webroot), or Cloudflare Origin CA (key generated on the VPS); attaches certificates only to CloudForge Nginx sites | `/opt/cloudforge/certs/live/<domain>/`, `/opt/cloudforge/www` (UI defaults) |
| Cloudflare | Zones, DNS (records it creates carry the comment `Managed by CloudForge`), zone SSL/TLS settings (sets Full (strict) + Always Use HTTPS after Origin CA), cache purge (whole zone), page and redirect rules, analytics | — |
| PostgreSQL | One `postgres:17-alpine` container per profile run, on a shared Docker network | `/opt/cloudforge/apps/postgres/<name>/` |
| Runtime model | `VpsRuntimePlan` per server: applications, services, routes, certificates, owned DNS records; drift and connectivity checks; modes `legacy` (read-only, default), `hybrid`, `managed` | Only Docker network changes are ever applied |
| Access | Saved targets with pinned host keys, SSH terminal, SSH key generation | — |

## 4. What CloudForge does not manage

- **PHP and PHP-FPM**: nothing installs or configures them. Nginx sites have no `fastcgi_pass`.
- **MySQL/MariaDB**: no profile, no databases, no users. (The WordPress template starts no
  database.)
- **Native application deployment**: no `git` checkout, Composer, npm build, releases or
  rollback on the server. That work happens inside Jenkins jobs and containers.
- **Laravel specifics**: scheduler, queue workers, Horizon and Reverb are managed by each
  application's own containers (Supervisor inside the container), not by CloudForge.
- **Linux users per application**: CloudForge creates no users; it only adds users to the `docker`
  group.
- **Cron and systemd timers**: none written on the VPS.
- **Application or database backups**: only its own local data and Nginx config tarballs are
  backed up.
- **File manager, application logs** (beyond Nginx access/error logs and container logs), **web
  access, webhooks, multiple users**.
- **Let's Encrypt DNS-01 and wildcard Let's Encrypt certificates**, Cloudflare Tunnels.
- **Always-on operation**: scheduled work stops when the desktop app is closed.

## 5. Responsibilities

| | CloudForge | CloudOps |
|---|---|---|
| Purpose | Infrastructure and server layer; container applications | Native PHP/Laravel hosting layer |
| Runs | On demand, on the owner's Windows machine | Always on, on the VPS |
| Owns | Cloud resources, VPS lifecycle, SSH access, host and provider firewalls, OS packages, the Nginx installation and `nginx.conf`, Docker, Jenkins, container applications and their routes and certificates, Cloudflare zone settings, the DNS records it marks | PHP/Laravel applications: Linux users, directories, PHP-FPM pools, their Nginx sites (in CloudOps' own directory), their certificates, databases and DB users on the MySQL server, Git deployments and releases, environment, workers, cron, logs, backups |
| Hosting stack (D-19, accepted 2026-10-08) | Only if the bootstrap is later promoted to an Ansible profile (F1, a separate approval) | — In V1 the **owner** installs PHP, MySQL, Composer and Node with `scripts/bootstrap-host.sh` |

## 6. Shared resources and ownership boundaries

Every shared resource has exactly one owner. The other product may only do what the third column
allows.

| Resource | Owner | The other product may |
|---|---|---|
| VPS, cloud network, provider firewall | CloudForge | CloudOps: read nothing, change nothing. It lists required ports in its manifest. |
| Host firewall | CloudForge | CloudOps: never changes rules; it reports when 80/443 are not reachable. |
| Nginx package, service, `nginx.conf`, `/etc/nginx/**` | CloudForge | CloudOps: owns one include file, `/etc/nginx/conf.d/zz-cloudops.conf`, installed once with owner approval; its sites live **outside** `/etc/nginx` in `/etc/cloudops/nginx/sites/` (D-17). Runs `nginx -t` and graceful reloads after validated changes. |
| Nginx sites `cloudforge-*.conf` | CloudForge | CloudOps: read only, for conflict detection |
| Nginx sites in `/etc/cloudops/nginx/` | CloudOps | CloudForge: shows them as unmanaged (it already never edits sites it did not create) |
| A hostname (`app.example.com`) | Whichever product serves it, never both | Before attaching a hostname, CloudOps checks every Nginx `server_name` and refuses a hostname already served elsewhere |
| Certificates for CloudForge hostnames (`/opt/cloudforge/certs`, `/etc/letsencrypt`) | CloudForge | CloudOps: never reads keys, renews or deletes them |
| Certificates for CloudOps hostnames (`/etc/cloudops/certs`) | CloudOps | — |
| Cloudflare zone settings (SSL mode, HSTS, cache, rules, purge) | CloudForge | CloudOps: read-only checks (for example "zone is Full (strict)") |
| Cloudflare DNS records | Whoever marked them: `Managed by CloudForge` → CloudForge; `Managed by CloudOps` → CloudOps (after V1); unmarked → the owner | Neither product changes a record carrying the other's marker or no marker |
| Docker engine, containers, Compose projects, networks | CloudForge | CloudOps: never runs Docker commands |
| Jenkins | CloudForge | CloudOps: none |
| PostgreSQL containers | CloudForge | CloudOps: none in V1 |
| MySQL server (package, service, config) | The owner, through `scripts/bootstrap-host.sh` (D-19); CloudForge only if F1 is approved | CloudOps: uses only its `cloudops_admin` account (created by CloudOps in Phase 9, `auth_socket`), limited to `co\_%` databases |
| Databases and users `co_*` | CloudOps | — |
| PHP packages and extensions | The owner, through `scripts/bootstrap-host.sh` (D-19); CloudForge only if F1 is approved | CloudOps: uses the installed binaries; never installs packages |
| PHP-FPM masters `cloudops-php*-fpm` and their pools | CloudOps | Distro `php-fpm` services, if any, are left alone |
| Linux users `co-*`, `cloudops` | CloudOps | Admin and SSH users belong to the owner and CloudForge |
| systemd units `cloudops-*`, cron files `/etc/cron.d/cloudops-*` | CloudOps | Docker/Jenkins units and drop-ins belong to CloudForge |
| Paths `/opt/cloudforge`, `/var/lib/cloudforge` | CloudForge | CloudOps: read-only (audit, conflict checks) |
| Paths `/srv/cloudops`, `/etc/cloudops`, `/var/lib/cloudops`, `/var/log/cloudops`, `/run/cloudops` | CloudOps | CloudForge: read-only (manifest) |

### Why CloudOps keeps its Nginx sites outside `/etc/nginx`

CloudForge protects every Nginx change with a backup of the whole `/etc/nginx` tree. When its
validation fails, or when the owner restores a backup, it empties `/etc/nginx` and extracts the
archive. Any CloudOps file inside `/etc/nginx` that was written after that archive was taken would
be deleted silently. Keeping CloudOps sites in `/etc/cloudops/nginx/sites/` puts them out of reach
of those restores. Only the one-line include file is inside `/etc/nginx`, and CloudOps checks on
every operation that it is still present (see failure scenarios).

## 7. Interface between the two products

### 7.1 Today: a contract through the server, no runtime calls

CloudForge has no API and is usually not running, so CloudOps must never depend on it at runtime
(D-18). A deployment at 3 a.m. from a webhook must work with the desktop app closed. The
integration is therefore a set of conventions on the server itself:

1. **Ownership markers.** Both products already follow the rule "a resource I did not create is
   not mine". CloudOps uses its own prefixes and paths (`02-architecture.md` section 5) and
   respects CloudForge's: `cloudforge-*.conf` + `# cloudforge-site:` headers, `io.cloudforge.*` and
   `com.cloudforge.*` Docker labels, `/opt/cloudforge`, `/var/lib/cloudforge`, the
   `Managed by CloudForge` DNS comment, the `inet cloudforge` nft table.
2. **Host prerequisites contract** (7.3): what CloudOps expects the infrastructure layer to have
   prepared. The agent checks it read-only and refuses to work around a missing piece.
3. **CloudOps manifest** (7.2): a small, secret-free file describing what CloudOps runs, so that
   CloudForge (or a person) can see it over SSH.

### 7.2 CloudOps manifest

`/var/lib/cloudops/manifest.json`, mode 0644, rewritten by the agent after every change. It never
contains secrets.

```json
{
  "format": 1,
  "product": "CloudOps",
  "version": "x.y.z",
  "updatedAt": "2026-10-07T12:00:00Z",
  "nginx": {
    "includeFile": "/etc/nginx/conf.d/zz-cloudops.conf",
    "sitesDir": "/etc/cloudops/nginx/sites"
  },
  "requiredPorts": [{ "port": 80, "protocol": "tcp" }, { "port": 443, "protocol": "tcp" }],
  "phpVersions": ["8.3"],
  "applications": [
    { "slug": "shop", "type": "laravel", "hostnames": ["shop.example.com"], "phpVersion": "8.3", "status": "running" }
  ],
  "panel": { "hostname": "panel.example.com", "listen": "127.0.0.1:<port>" }
}
```

### 7.3 Host prerequisites contract

| Requirement | Why | Checked by |
|---|---|---|
| Native Nginx on the host, owning 80/443, with `nginx.conf` including `/etc/nginx/conf.d/*.conf` | CloudOps sites talk to PHP-FPM over Unix sockets, which a containerised Nginx cannot reach | `system.prerequisites` |
| Ports 80 and 443 reachable (host and provider firewall) | Public traffic and HTTP-01 | Reachability check from the panel |
| PHP CLI + FPM binaries for each version CloudOps will use, with the Laravel extensions | Runtime | `system.prerequisites` |
| MySQL 8.0 server listening on localhost only | Application databases. `cloudops_admin` is **not** a host prerequisite: CloudOps creates it in Phase 9 | `system.prerequisites` |
| Composer, Node.js/npm, Git, OpenSSL | Builds, deployments, certificates | `system.prerequisites` |
| Ubuntu 24.04 LTS | V1 supports no other operating system (D-20) | `system.prerequisites` |

Who prepares these is decision D-19, accepted 2026-10-08: in V1, `scripts/bootstrap-host.sh`,
reviewed and run manually by the owner; later possibly a CloudForge Ansible profile (F1). The
CloudOps agent itself never installs packages.

### 7.4 Future interfaces (each needs a CloudForge change, approved separately)

| # | Interface | Benefit |
|---|---|---|
| F1 | A CloudForge Ansible profile built from the proven `scripts/bootstrap-host.sh` (D-19, V1.x), keeping MySQL `root` on `auth_socket` and the distro `php8.3-fpm` disabled; possibly later a `cloudops-host` profile (agent binary, `cloudops` user, base directories, include file) | One tool installs the whole server; CloudOps stays purely application-level |
| F2 | CloudForge VPS Runtime reads the CloudOps manifest | CloudOps hostnames shown as externally owned routes, their ports included in connectivity checks, CloudForge refuses to create a site for a CloudOps hostname, and a warning before a Pulumi replace or destroy of a server that runs CloudOps |
| F3 | Shared Nginx lock: both take `flock /run/lock/nginx-config.lock` around write → test → reload | Removes the remaining race between the two products' Nginx changes |
| F4 | Read-only `cloudops status --json` run over SSH | CloudForge, or a script, can query CloudOps without a network API |
| F5 | Agent enrollment through a CloudForge profile variable | Multi-server CloudOps (section 13) |
| F6 | The Origin CA certificate install path opens 80/443 through the same shared firewall builder as the Let's Encrypt path | On a Docker-free server, the only CloudForge certificate path that works would also open the port. Needed only if "Open required ports" cannot create the 443 rule in Phase 8 |

## 8. Authentication

- **Between the two products: none in V1**, because there is no communication channel. No
  credentials are shared.
- **External services use separate credentials per product.** CloudOps gets its own Cloudflare
  API token, restricted to the zones of CloudOps hostnames: Zone Read, DNS Read and SSL and
  Certificates Edit (plus DNS Edit only after V1). CloudOps uses its own per-application Git
  deploy keys, not CloudForge's GitHub token in Jenkins. Either token can be revoked without
  affecting the other product.
- **CloudForge's SSH user has root.** The boundary is enforced by both products' ownership rules,
  not by file permissions: technically CloudForge could change anything CloudOps owns. The owner
  should not edit CloudOps files through CloudForge's SSH terminal or raw Nginx editor.
- **Future read access (F4):** CloudForge's SSH user joins a `cloudops-observers` group. The agent
  checks the caller's credentials on its socket and allows that group read-only operations only.
- **Future multi-server (F5):** each agent gets its own client certificate (mutual TLS), issued in
  exchange for a one-time enrollment token.

## 9. Resource lifecycle

1. **Provision** (CloudForge): server, network, provider firewall with 22/80/443, VPS target with
   pinned host key.
2. **Base configuration** (CloudForge): native Nginx profile; Docker only if container
   applications will also run there; host firewall 80/443.
3. **Hosting stack** (D-19, the owner with `scripts/bootstrap-host.sh`): PHP 8.3 and extensions,
   MySQL 8.0, Composer, Node.js 24, Git, swap. (`cloudops_admin` is created later by CloudOps,
   Phase 9.)
4. **CloudOps installation** (owner-approved): prerequisite check, `cloudops` user and
   directories, agent and panel, the `zz-cloudops.conf` include, first manifest.
5. **Applications** (CloudOps): create, deploy, operate.
6. **Infrastructure changes** (CloudForge): package upgrades, Nginx global changes, firewall
   changes, resize. CloudOps re-checks its prerequisites and include file on its next operation and
   on every health check.
7. **Decommission**: CloudOps backups copied off the server → CloudOps uninstall removes only
   CloudOps resources → CloudForge destroys the server.

> **Rule:** before applying any CloudForge preview that **replaces or destroys** a server running
> CloudOps, take a fresh off-server CloudOps backup. Pulumi replaces an Oracle instance when its
> metadata (for example the SSH key) changes, and the new server starts empty.

## 10. What CloudOps can request from CloudForge

CloudOps cannot call CloudForge, so these are requests the panel shows to the owner as a
checklist. The owner performs them in CloudForge.

| CloudOps needs | Where in CloudForge |
|---|---|
| A new or larger server | Infrastructure (Pulumi plan, preview, apply) |
| Ports 80/443 open | VPS Runtime → Connectivity (host firewall); Firewall (provider rules) |
| Native Nginx installed | Ansible → Nginx profile |
| A PHP version, extension, MySQL server, Composer or Node | Not CloudForge in V1: the owner, with `scripts/bootstrap-host.sh` (D-19). A CloudForge profile only if F1 is approved |
| Zone SSL mode Full (strict), Always Use HTTPS | Cloudflare → SSL/TLS |
| A DNS record for a CloudOps hostname (V1) | Cloudflare → DNS editor |
| A hostname released from a CloudForge site before CloudOps takes it | Nginx → remove the site |
| PostgreSQL for an application (later) | Ansible → PostgreSQL profile |
| Shell access for debugging | SSH Terminal |

## 11. What CloudOps must never modify directly

- `nginx.conf` and every file under `/etc/nginx` other than `conf.d/zz-cloudops.conf`; any
  `cloudforge-*.conf` site.
- `/opt/cloudforge/**`, `/var/lib/cloudforge/**`, CloudForge certificate directories and
  `/etc/letsencrypt`.
- Docker: containers, images, Compose projects, networks, volumes, the daemon configuration.
- Jenkins: service, jobs, credentials.
- Host firewall rules, nftables/iptables configuration, provider security lists.
- Cloudflare zone settings, page and redirect rules, cache; DNS records without the
  `Managed by CloudOps` comment.
- SSH configuration, `authorized_keys`, sudoers, admin users.
- OS packages and repositories (unless D-19 decides otherwise for a documented install step).
- systemd units and drop-ins not prefixed `cloudops-`, including distro `php-fpm`, `nginx`,
  `mysqld`/`mariadb` services (CloudOps may only reload Nginx after a successful `nginx -t`).
- MySQL databases and users not prefixed `co_`; PostgreSQL containers.

## 12. Failure scenarios

| Scenario | Effect on CloudOps | Detection | Response |
|---|---|---|---|
| CloudForge is closed | None | — | — (CloudForge's own Let's Encrypt renewals pause; not a CloudOps concern) |
| CloudForge Nginx rollback or backup restore | CloudOps sites are safe (outside `/etc/nginx`). If the archive predates the CloudOps installation, `zz-cloudops.conf` disappears and every CloudOps site stops being served. | Agent checks the include on every operation; monitoring checks each hostname | Panel alert; the owner confirms and the agent restores its own include file, then validates and reloads |
| CloudForge `nginx.conf` edit drops `include conf.d/*.conf` | Same as above | Same | Owner restores the include line in CloudForge |
| Both products change Nginx at the same moment | One side's `nginx -t` can fail and that side rolls back its own change | Failed operation in either product | Retry. CloudOps writes atomically and validates before leaving a file in place. F3 removes the race. |
| A hostname is configured in both products | Nginx serves only one of them ("conflicting server name") | CloudOps refuses at attach time; periodic scan reports conflicts created later | Owner removes the hostname from one product |
| CloudForge sets a zone to Full (strict) while a CloudOps hostname has no valid origin certificate | Cloudflare returns error 526 for that hostname | Monitoring through the public hostname | CloudOps issues the certificate before a hostname is marked live |
| Ports 80/443 closed in a provider security list | All sites unreachable | Monitoring | Request in CloudForge (Firewall) |
| Package upgrade (CloudForge profile or OS updates) restarts PHP, Nginx or MySQL | Short interruption | Health checks | CloudOps units restart through systemd; prerequisites re-checked |
| Server replaced or destroyed by Pulumi | All CloudOps applications, databases and panel state are lost | — | Restore from off-server backups onto the new server; follow the rule in section 9 |
| Public IP changes (replacement) | CloudOps hostnames point to the old address | Monitoring | Owner updates DNS (CloudForge only updates records it marked); after V1, CloudOps updates its own marked records |
| CloudForge Runtime switched to `managed` | None: it only changes Docker networks it labelled | — | — |
| SELinux denial after a policy or label change (RHEL-family; after V1 only, V1 is Ubuntu) | Requests or deployments fail | Agent and audit logs | Agent re-applies labels on CloudOps paths only |

## 13. Future multi-server architecture

```text
   CloudForge (desktop)                           CloudOps panel (one server or a small dedicated VPS)
   provisions servers ───────────────┐                      │ mutual TLS
   installs hosting stack + agent    │        ┌─────────────┼─────────────┐
   with a one-time enrollment token  ▼        ▼             ▼             ▼
                                  VPS 1     VPS 2         VPS 3   ...  each runs a CloudOps agent
```

- CloudForge provisions each server and runs the hosting-stack profiles, passing an enrollment
  token generated by the CloudOps panel (stored as a CloudForge credential).
- The agent enrolls once, receives its client certificate, and from then on talks only to the
  panel. The operation catalogue is unchanged; only the transport moves from a Unix socket to
  mutual TLS.
- The CloudOps server record keeps the CloudForge reference (target name, host, host-key
  fingerprint), so the two views can be matched.
- Applications are placed on a server by CloudOps. Hostname ownership, certificates and DNS rules
  stay exactly as in section 6, per server.
- Each server's manifest lets CloudForge show what CloudOps runs there (F2).

## 14. Notes on CloudForge (observed, not changed)

These came up during the review. They do not block CloudOps, but the owner may want to address
them in CloudForge:

- Let's Encrypt renewals run only while the desktop app is open with the project unlocked;
  certificates can expire if the app is not opened for weeks.
- An Nginx validation failure or backup restore replaces the whole `/etc/nginx` tree.
- Container start/stop/remove actions apply to any container, not only CloudForge-owned ones.
- On nftables hosts, opening a port saves the entire live ruleset (including Docker's chains) to
  `/etc/nftables.conf`.
- The Jenkins API URL defaults to plain HTTP on port 8080, so its API token crosses the network
  unencrypted unless an HTTPS URL is configured.
- Two Docker label schemes are in use (`io.cloudforge.*` and `com.cloudforge.*`); the Runtime model
  recognises only the first, so PostgreSQL resources appear unmanaged.
- CloudForge's own internal review (`docs/automation-studio/07-DOCS-DISCREPANCIES.md`) reports
  private keys and a webhook URL committed to the separate `ansible-playbook-deploy` repository.
  Those should be rotated.
