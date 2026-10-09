# Multiple independent domains (M4)

CloudOps hosts websites under any number of **independent domains**. `myshop.com`, `client.ma`
and `abdocloud.com` are each a first-class **managed domain**, not subdomains of one another.
Each managed domain belongs to a hosting account (see [HOSTING-PLATFORM.md](HOSTING-PLATFORM.md),
M10) and has:

- its own Cloudflare setup;
- its own certificate;
- optionally, its own Cloudflare DNS token;
- its own addresses, each showing one website.

```
Managed domain (myshop.com) ── hosting account
   ├── Cloudflare: nameservers, zone status
   ├── HTTPS: one Origin CA certificate for myshop.com and *.myshop.com (agent, root-only)
   ├── DNS: the records its addresses need (created by CloudOps when connected)
   └── Addresses: myshop.com, www., shop., api., admin. ... → one website each
```

Domain registration stays outside CloudOps: the owner buys the domain at a registrar.

## The guided flow (Domains & SSL → Add a domain)

1. **Add.** The owner enters `myshop.com`, choosing the hosting account if they have several. The
   panel refuses:
   - a name that is not a domain;
   - a domain already managed;
   - a domain under a managed domain, or one with a managed domain under it;
   - a domain whose addresses already serve websites of another account.
2. **On Cloudflare.** The domain's page checks its nameservers. If they are not Cloudflare's, it
   says what to do: add the domain to Cloudflare, then set Cloudflare's two nameservers at the
   registrar. With a DNS token connected, it shows the exact nameservers Cloudflare assigned.
3. **HTTPS.** "Secure with HTTPS" runs the `domain.secure` job (`tls.zone.add`). The certificate
   covers the domain and its first-level wildcard; the apex is always included. Cloudflare must
   be on SSL/TLS "Full (strict)".
4. **Addresses and DNS.** "Add address" gives a website `www.myshop.com`, `shop.myshop.com` or
   the apex. For each address the page shows the record **expected** (`A <server IP>`, proxied),
   the record **found**, and the **status**: Correct, Correct (proxied), Missing or Points
   elsewhere. Then:
   - with Cloudflare DNS connected, CloudOps creates the record ("Create record", and
     automatically for a new address);
   - without, the owner creates the records shown, in Cloudflare.
5. **Ready.** The domain is **Ready** when it is on Cloudflare, secured, and every address points
   at the server.

"Check again" re-runs every check. The checks:

- nameservers through public DNS;
- certificate and HTTPS per address from `tls.status`;
- token and zone from `dns.zone.status`;
- records from `dns.records.list`, or public DNS without a token.

## States

| State | Meaning | Next step shown |
|---|---|---|
| `pending` | On Cloudflare, not secured yet | Secure with HTTPS |
| `verifying` | The certificate is being issued | Follow the job |
| `active` | On Cloudflare, secured, every address correct | — |
| `cloudflare_error` | Nameservers are not Cloudflare's (or none answer) | Change nameservers at the registrar |
| `ssl_error` | The certificate is missing or expired | Secure again |
| `dns_error` | An address is missing or points elsewhere | Create the record |
| `suspended` | Suspended by the administrator: no address can be added under it | — |

The state is stored with the facts it comes from (`nameserver_status`, `ssl_status`,
`dns_status`, `dns_connected`, `cloudflare_status`, `nameservers`, `message`, `checked_at`).

## Cloudflare credentials

| Credential | Scope | Where | Who made it |
|---|---|---|---|
| Origin CA token (existing) | SSL and Certificates: Edit | `/etc/cloudops/cloudflare-token` (root, 0600) | The owner |
| DNS token, **one per domain** (M4, optional) | Zone > DNS > Edit, **this zone only** | `/etc/cloudops/dns/<domain>.token` (root, 0600, folder 0700) | The owner |

- CloudOps never creates a token, and never uses CloudForge's credentials.
- **Narrow by construction.** `dns.zone.connect` lists the zones the token reaches. A token that
  reaches more than its domain is refused ("make one restricted to this domain only"). No
  credential on the server is broader than one zone.
- **The token is never put anywhere it could leak:**
  - it travels once, over HTTPS, from the form to the agent;
  - it is a `secret_param`, masked in the agent's audit log;
  - it is never returned by any operation, and never part of an error;
  - Cloudflare's own messages are not passed on;
  - the panel does not store it, does not put it back in the form after an error (`dontFlash`),
    does not log it (operation names only), and keeps it out of job metadata and the audit log;
  - `ManagedDomainTest` checks the database and the session for it.
- **Who.** Only the owner of the domain's account (or an administrator) connects or disconnects
  the token.

## DNS changes

- **Shown:** A, AAAA, CNAME, TXT, MX, CAA, NS and SRV records.
- **Created:** only website address records (A, AAAA, CNAME), each marked with the comment
  `cloudops`.
- **Changed or deleted:** only records carrying that mark. A record someone else made under the
  same name is never touched:
  - same name and type: "not made by CloudOps: change it in Cloudflare";
  - a CNAME clash: "another record already uses this name".
- Record contents are validated: no private or loopback addresses, and names inside the domain.
- CloudOps never changes a zone it holds no token for.

## Addresses (hostnames)

- An address shows exactly one website; a hostname used by another website is refused.
- **Domain isolation.** An address under a managed domain can only go to a website of the
  account that manages the domain. This holds everywhere a hostname is added: creating a website,
  importing one, the website's Domains tab, and the domain page. The refusal does not say which
  account.
- **Moving an address** to another website of the same account: it is removed from the first,
  then added to the second. If the second step fails, it goes back to the first.
- A website keeps at most 10 addresses; its primary address cannot be removed.
- **Deep addresses** (`a.b.myshop.com`) are not covered by `*.myshop.com`. The agent issues
  them a certificate of their own, and an address is shown as HTTPS only when a certificate
  actually serves it. Cloudflare's free Universal SSL covers only one level at the edge: a deep
  address needs Cloudflare Advanced Certificate Manager or a Total TLS setting.

## Stopping and suspending

- **Stop managing** (owner): refused while a website still has an address under the domain.
  Otherwise:
  - the domain leaves the agent's managed domains (`tls.zone.remove`), and its certificate goes
    once nothing uses it;
  - its DNS token is forgotten;
  - its records at Cloudflare stay as they are.
- **Suspend / resume** (administrator): existing addresses keep working; nothing can be added
  under the domain, and it cannot be secured again until resumed.

## Firewall and Nginx boundaries

M4 changes no firewall and no CloudForge Nginx configuration:

- **Traffic.** Websites are reached through Cloudflare's proxy on the ports the server already
  serves, 80 and 443. The host firewall (iptables/nftables, the cloud security list) is
  CloudForge's; CloudOps neither reads nor writes it (`firewall.*` is in the catalogue's
  `never_offered` list).
- **Nginx.** The agent writes only its own site files and `/etc/nginx/conf.d/zz-cloudops.conf`
  (ownership contract). A hostname another Nginx site serves is refused (`conflict`).
- **Outbound.** The new outbound traffic is HTTPS from the agent to `api.cloudflare.com` (DNS
  API), as the Origin CA requests already do.

## Agent operations (phase 14)

| Operation | Notes |
|---|---|
| `dns.zone.connect` | `{zone, token}`. Verifies the token (this zone only, can read records), then keeps it. Token masked in the audit log |
| `dns.zone.disconnect` | `{zone}`. Forgets the token; records stay |
| `dns.zone.status` | `{zones?}`. Per domain: token ok/missing/invalid/refused/unreachable, zone id, Cloudflare status, nameservers |
| `dns.records.list` | `{zone}`. Records, each marked `managed` when CloudOps made it |
| `dns.record.set` | `{zone, name, type, content, proxied}`. Created, updated or unchanged; only CloudOps records |
| `dns.record.delete` | `{zone, id}`. Only CloudOps records |
| `tls.zone.remove` | `{zone, confirm}`. Refused while a website serves a hostname under the domain |

The panel works with agents older than 0.13: the domain page says DNS management needs agent
0.13 or later, and shows the records to create by hand.

## Tests

- **Agent.** `internal/cfdns` runs against a fake Cloudflare API:
  - only one-zone tokens are accepted;
  - errors never carry the token or Cloudflare's message;
  - only CloudOps records are changed or deleted;
  - record validation;
  - the token file must be root's, 0600, and not a symlink.

  `internal/ops/dns_linux_test.go` covers the operations end to end and checks every result
  against its contract and for the token. `tls_linux_test.go` covers `tls.zone.remove`.
- **Panel.** `tests/Feature/ManagedDomainTest.php` covers:
  - adding a domain, with every overlap refused;
  - a ready domain, a domain not on Cloudflare, an address pointing elsewhere, and an agent
    without DNS operations;
  - the token's path: to the agent and nowhere else, owners only;
  - adding, moving (with the way back) and removing addresses;
  - domain isolation on every hostname path;
  - stopping and suspending, listing and adopting.

  `tests/Feature/IsolationTest.php` runs every domain route against members of another account
  (404), viewers (403 on changes) and developers (403 on tokens and deletion).

## What the owner does once per domain

1. Add the domain to Cloudflare and set its nameservers at the registrar.
2. In CloudOps, **Domains & SSL → Add a domain**, then **Secure with HTTPS**.
3. Optionally, create a Cloudflare API token from the **Edit zone DNS** template, restricted to
   that one zone, and paste it on the domain's page. CloudOps then creates the records itself.
