# The integration-test website: https://test1.abdocloud.com

A real static website (an `index.html` and a separate stylesheet, `assets/style.css`). It was
created and is maintained only with the CloudOps panel's own workflows. It verifies the hosting
path live: website from a ZIP, managed domain and Cloudflare DNS, HTTPS, File Manager edits,
suspension, and backups to Cloudflare R2 with a restore.

It **stays online** until the integration testing is finished. Nothing deletes it automatically.

| | |
|---|---|
| Website | `test1`, "CloudOps Integration Test", hosting account Main |
| Kind | static (HTML and CSS), published from its uploaded files (`source: upload`), served by Nginx (the PHP pool exists but serves no PHP) |
| Address | `test1.abdocloud.com`: A record to the server, **proxied** by Cloudflare, made by CloudOps |
| HTTPS | edge: Cloudflare's certificate (`CN=abdocloud.com`, wildcard, issued by Let's Encrypt). Origin: the managed Origin CA certificate `zone-abdocloud.com`, renewed by the agent |
| Backups | nightly at 03:30 and on demand, with its files; copied to R2 encrypted |

## How it was verified (2026-10-09, agent 0.15.0, panel release 20261009T170645Z)

### On the server: `agent/test/acceptance-static.sh`

The script drives the panel over HTTP on the loopback site, exactly as a browser does:

- pages, forms, CSRF tokens;
- the chunked upload;
- the editor;
- the panel's jobs and deployments.

It acts as a temporary administrator, then as a viewer it invites through the panel. Both are
removed at the end.

**First run (17:10–17:12 UTC):** the website was created.

| Step | Result |
|---|---|
| S1 the ZIP (2129 bytes) uploaded in the import wizard, inspected and recognised as a static website | pass |
| S1 the website created; the `application.import` job and the first deployment finished successfully | pass |
| S2 its DNS record made automatically through the Cloudflare integration: A to the server, proxied, managed by CloudOps | pass |
| S2 the checks seen through Cloudflare | failed: the script asked Cloudflare's nameserver at once, before the new record reached it. The script now waits; nothing in the panel changed |

**Second run (17:12–17:14 UTC): 53 passed, 0 failed.**

| Step | Evidence |
|---|---|
| S2 DNS | `lovisa.ns.cloudflare.com` answers with Cloudflare addresses (104.21.76.17, 172.67.185.17), not the server's |
| S3 HTTPS | the panel shows `test1.abdocloud.com` on HTTPS with `zone-abdocloud.com`; the origin answers HTTPS 200; through Cloudflare: 200 with a trusted certificate, the integration page, the stylesheet as `text/css`, HTTP redirected to HTTPS |
| S4 the panel | overview, Domains (HTTPS), deployments (last successful) and Settings pages |
| S5 File Manager | `index.html` edited in the browser editor ("Version 2: edited in the CloudOps File Manager"), **Publish changes**, the change live on the server and through Cloudflare |
| S6 suspension | suspended in Settings: through Cloudflare, visitors get **503** with the neutral "temporarily unavailable" page; a deployment is refused and none recorded. Resumed: Version 2 answers again |
| S7 backup | **Back up now**: backup `20261009T171251Z` with the website's files, copied to R2 encrypted (sha256 `f3c23487fb4a…`), listed *In R2* |
| S7 check | **Check**: downloaded from R2, decrypted, every checksum matches |
| S7 restore | the site changed afterwards (Version 3, published). The local copy was deleted, then **brought back** from R2 (decrypted, checked). **Restored**: safety backup `20261009T171302Z` first, then the database settings, storage and **website files**, then the health check `/ -> 200 through Nginx`. The restored files were published again, and Version 2 is live through Cloudflare with its stylesheet |
| S8 access | a viewer invited through Accounts → Invite someone: the link shown once, the token stored hashed. They accepted in the browser flow (password, authenticator), and the link cannot be used twice. The viewer sees the website, but cannot deploy it, edit its files, suspend it, or open backup storage, kept backups or accounts (403) |
| S8 audit | the audit log records the import, file edit, deployments, suspend, resume, backup, R2 copy, restore and invitation; no password or invitation code in it |

### From the Internet: a workstation (11 passed, 0 failed)

| Check | Result |
|---|---|
| 1.1.1.1 and 8.8.8.8 resolve `test1.abdocloud.com` | 104.21.76.17, 172.67.185.17: Cloudflare's edge, not the server |
| `https://test1.abdocloud.com/` | 200, certificate verified by the client, the integration page (Version 2) |
| `/assets/style.css` | 200 `text/css` |
| `http://test1.abdocloud.com/` | 301 to `https://test1.abdocloud.com/` |
| The certificate | `CN=abdocloud.com`, issuer `Let's Encrypt YE2`, valid until 2027-01-06, TLS 1.3, covers `test1.abdocloud.com`, trusted chain |

## Running it again

From a workstation with the server's SSH key, on the server:

```
sudo bash acceptance-static.sh test1-site.zip
```

The script creates the website only if it does not exist; every other check runs each time. Each
run leaves:

- a new backup, copied to R2 (retention: the newest 14 copies of the website);
- the page at "Version 2".

## Not covered by this website (by design)

- **No database:** a static website has none. Databases are covered by the Laravel suites
  (`db`, `backup`, `acceptance`).
- **No Node.js runtime:** CloudOps runs PHP and static websites. A Next.js server, Node.js,
  Python, Ruby, Go or Docker website is not supported. Prebuilt front ends and Next.js static
  exports are published as static files like this one.
