# CloudOps — certificate management

How CloudOps serves application hostnames over HTTPS, and keeps the certificates valid without
anyone coming back to renew them. Agent 0.9.0. Code: `agent/internal/certs` (issuing, storing),
`agent/internal/ops/tls.go` (managed domains, coverage, renewal), `agent/internal/nginx`
(HTTPS sites). Tests: unit tests in those packages, `agent/test/integration-tls.sh` on the server.

## 1. The model in one paragraph

The owner registers a **managed domain** once (`abdocloud.com`). CloudOps asks Cloudflare's
Origin CA for **one certificate covering the domain and every first-level subdomain**
(`abdocloud.com` + `*.abdocloud.com`) — the wildcard does not cover the apex, so both names are in
it. From then on, **every application hostname under the domain is HTTPS as soon as it is
assigned**: `shop.abdocloud.com`, `api.abdocloud.com`, `client1.abdocloud.com` use the domain's
certificate; nothing is issued for them. A hostname **deeper** than the wildcard
(`a.b.abdocloud.com`) is detected and gets **a certificate of its own**, automatically. A hostname
**outside every managed domain** stays on HTTP — CloudOps never writes an HTTPS server with a
certificate that does not cover its name. Certificates are **renewed automatically** before they
end, and a renewal that fails or that Nginx refuses never replaces the working certificate.

## 2. Credentials and keys

| Item | Where | Who can read it |
|---|---|---|
| CloudOps' Cloudflare token (`cloudops-origin-ca`: *Zone · SSL and Certificates · Edit* on the managed zone, client IP limited to the server) | `/etc/cloudops/cloudflare-token` | root (0600). Never in a log, a response, git, CI or an error message; the agent reports only `ok` / `missing` / `invalid` |
| Private keys | `/etc/cloudops/certs/<name>/v<UTC>/key.pem` | root (0600, in root 0750 directories). Made on the server (ECDSA P-256); never sent anywhere — Cloudflare receives only a CSR |
| Certificates | `.../cert.pem` (0644) and `meta.json` (names, dates, serial, Cloudflare's certificate id) | root |

CloudForge's Cloudflare credential (`cloudflare_ops`) is **never** used or stored on the CloudOps
server. The CloudOps token cannot change DNS, zone settings or anything but certificates.

## 3. Certificate names and coverage

| Certificate | Names in it | Used for |
|---|---|---|
| `zone-abdocloud.com` | `abdocloud.com`, `*.abdocloud.com` | the apex and every `<label>.abdocloud.com` |
| `host-a.b.abdocloud.com` | `a.b.abdocloud.com` | that one deeper hostname |

Coverage rule (`certs.Covers`): a hostname is covered by an exact name, or by a wildcard exactly one
label above it. `*.abdocloud.com` covers `shop.abdocloud.com`, not `abdocloud.com` (hence the apex
in the same certificate) and not `a.shop.abdocloud.com`. When two certificates cover a hostname,
the zone certificate is used.

Note on Cloudflare's edge: Cloudflare's free Universal SSL covers the apex and first-level
subdomains only. A deeper hostname (`a.b.abdocloud.com`) proxied through Cloudflare also needs an
edge certificate on Cloudflare's side (Advanced Certificate Manager); the origin side is handled
by CloudOps either way.

## 4. Storage and atomic switching

```
/etc/cloudops/certs/zone-abdocloud.com/            root 0750
    live -> v20261008T193000Z                      the version Nginx loads
    v20261008T193000Z/{key.pem,cert.pem,meta.json}
    v20260901T041500Z/...                          the previous version (kept for a rollback)
```

Nginx always loads `<name>/live/cert.pem` and `live/key.pem`. A new version is written beside the
live one and `live` is switched with one atomic `rename`, so Nginx never sees a certificate from
one version and a key from another. The live version and the one before it are kept; older ones
are pruned.

## 5. Automatic HTTPS when a hostname is assigned

`app.create` and `app.hostnames.set` (the panel's *New application* and *Domains* page), and
`cert.issue` (*Enable now* on a pending hostname):

1. For each hostname under a managed domain without a live covering certificate: issue the zone
   certificate (if the domain's is missing) or the hostname's own certificate (if the wildcard
   does not cover it). A covered hostname issues nothing.
2. Map each hostname to its certificate (recorded in the application's `tls`).
3. On the first HTTPS site: the Cloudflare real-IP snippet and the HTTPS default site (below).
4. Render the site — one HTTPS server per certificate, HTTP redirecting to HTTPS for those
   hostnames, plain HTTP for the others — write it, `nginx -t`, graceful reload. A failed test
   keeps the previous site.

If an issuance fails (Cloudflare unreachable, token missing), that hostname stays on HTTP,
the failure is logged, and the daily run tries again; the application change itself succeeds.

## 6. Renewal

- **When**: `cloudops-tls-renew.timer`, every day at 04:15 (±45 min), `Persistent=true` (a run
  missed while the server was off happens at boot). It runs `cloudops-agent call tls.renew` as root
  through the agent's socket — audited like any call.
- **What is due**: a certificate within `tls_renew_before_days` (default **30**) of its end, a
  missing certificate a managed domain or hostname needs, or one whose names no longer match.
  Lifetime asked of Cloudflare: `tls_validity_days` (default **365**; Origin CA accepts 7, 30, 90,
  365, 730, 1095, 5475). Both are in `/etc/cloudops/agent.json`.
- **How a certificate in use is renewed**:
  1. new key and CSR, Cloudflare signs; the result must match the key, name every required name
     and be valid now — otherwise it is discarded;
  2. under the shared Nginx lock: write the new version, switch `live`, run `nginx -t`;
  3. test passes → graceful reload (the new certificate is served); test fails → `live` is switched
     back to the previous version, the new one is deleted, nothing is reloaded.
- **Idempotent**: a run with nothing due issues nothing and changes nothing (verified by running it
  repeatedly). Runs can be started at any time: *HTTPS → Check and renew now* in the panel,
  `systemctl start cloudops-tls-renew.service`, or `cloudops-agent call tls.renew` as root.
- **Clean-up**: a hostname certificate no application needs any more (its hostname removed, its
  application deleted) is removed. The zone certificate stays while the domain is managed.

## 7. Monitoring and logs

| Where | What |
|---|---|
| Panel → **HTTPS** | managed domains, each certificate (names, end date, days left, valid / renewal due / expired, in use), every application hostname (HTTPS / pending / HTTP only), the last run with each result |
| Panel → application → **Domains** | per hostname: HTTPS and which certificate, *HTTPS pending* with *Enable now*, or HTTP only |
| Dashboard → Capacity warnings | a certificate in its renewal window or expired, a last run with failures, hostnames under a managed domain still on HTTP |
| `/var/log/cloudops/tls.log` (root 0600, rotated) | one JSON line per certificate or site result: time, trigger, certificate, action, end date, detail |
| `/var/lib/cloudops/tls/last-run.json` | the last run (what the panel shows) |
| `systemctl status cloudops-tls-renew.service`, `systemctl --failed` | a run with a failure exits 1 and the unit is marked failed |
| `/var/log/cloudops/agent-audit.log` | every `tls.*` call, caller and outcome |

None of these contain a private key or the token (checked by `integration-tls.sh` T14).

## 8. Port 443 and the HTTPS default site

CloudOps makes **Nginx** listen on 443 for its HTTPS sites; it never changes the firewall. Port 443
is opened **by CloudForge** (host firewall and the cloud security list) — preferably to
Cloudflare's IP ranges only. With the first HTTPS site the agent also writes
`/etc/cloudops/nginx/sites/_https-default.conf`: on port 443 a TLS handshake for a name CloudOps
does not serve is refused (`ssl_reject_handshake`), and a request whose Host is not a CloudOps
hostname is closed without an answer (444). It is not written if another configuration already
has a default server on 443. Everything goes through the existing bridge
(`/etc/nginx/conf.d/zz-cloudops.conf`); `/etc/nginx` itself is never changed.

## 9. Operations (agent)

| Operation | Who | What |
|---|---|---|
| `tls.zone.add {zone}` | panel, root | issue the domain's certificate first (the domain is not added if Cloudflare refuses), then bring every site up to date |
| `tls.renew {force?, renew_before_days?}` | panel, root, the timer | renew what is due (`force`: everything), issue what is missing, update sites, prune; `operation_failed` with the results in `details` if anything failed |
| `tls.status` | panel, root | read-only; nothing is sent to Cloudflare |
| `cert.issue {slug, hostname, method}` | panel, root | HTTPS for one hostname now (it must be under a managed domain) |

## 10. Owner checklist (Cloudflare side)

1. The domain is a Cloudflare zone; hostnames proxied (orange cloud).
2. SSL/TLS mode **Full (strict)** (Origin CA certificates are trusted by Cloudflare's edge only).
3. The CloudOps token on the server (done for abdocloud.com, 2026-10-08).
4. Port 443 opened through CloudForge (pending: owner action).
5. DNS records for the hostnames (CloudOps shows them on each application's Domains page; it does
   not create DNS records).

## 11. Tests

- Unit (`go test`): coverage and zone rules, names, the store (install, switch, restore, prune,
  a certificate for another key refused), renewal window, rendering (one server per certificate),
  the HTTPS default site, a failed issuance and an `nginx -t` rejection leaving the live certificate.
- `agent/test/integration-tls.sh` on the server (real Cloudflare certificates): managed domain,
  zone certificate (names, issuer, key 0600 and matching), apex and www, a new application on a
  wildcard subdomain (HTTPS at once, no new certificate), an added subdomain, a deeper hostname
  (own certificate), an unmanaged hostname (HTTP), unknown names refused on 443, idempotent runs,
  renewal inside the window with a reload, a failed renewal without the token and one refused by
  `nginx -t` (the working certificate stays), the timer, no secret in any output, removal,
  CloudForge boundary.
