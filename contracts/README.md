# contracts/ — interfaces shared by the panel and the agent

**Status: empty. Written in Phase 3, before any privileged code exists.**

The contracts are the security surface of CloudOps. They are reviewed and approved before the
agent implements any of them.

| Contract | Purpose |
|---|---|
| Operation catalogue | Every agent operation: name, version, typed parameters and validation rules, who may call it, whether it mutates, what it audits. Explicitly finite (`docs/02-architecture.md` section 4) |
| Deny list | Every path, prefix, label and marker CloudOps must never write: CloudForge's resources, `/etc/nginx` except `conf.d/zz-cloudops.conf`, the host firewall, OS packages (`docs/05-cloudforge-integration.md` sections 6 and 11) |
| Prerequisites | The host prerequisites contract the agent checks read-only (`docs/05-cloudforge-integration.md` section 7.3) |
| Manifest | `/var/lib/cloudops/manifest.json`, secrets-free (`docs/05-cloudforge-integration.md` section 7.2) |
| Wire protocol | Request and response envelopes on the Unix socket, protocol version, error codes |

Format: JSON Schema, versioned, with examples that both the Go and PHP test suites validate.
