# agent/ — CloudOps agent (Go)

**Status: empty. Code starts in Phase 4, after the Phase 3 contracts are approved.**

The agent is the only privileged CloudOps component. It runs as root under systemd
(`cloudops-agent.service`), listens on a Unix socket, and executes a fixed, versioned catalogue of
typed operations on behalf of the panel. See `docs/02-architecture.md` sections 3–5 and the
approved decisions in `docs/CLOUDOPS-V1-APPROVED-DECISIONS.md`.

## Rules that bind every line of code here

- **No generic command operation.** No "run this string", no shell, no `sh -c`. Commands are built
  as argument arrays.
- **The agent never installs OS packages** (D-19). It checks the host prerequisites contract
  read-only and reports what is missing.
- **Every caller is identified by its socket peer credentials** (`SO_PEERCRED`) and authorized per
  operation.
- **Every operation and every refusal is audited**, with secrets masked.
- **The CloudForge deny list is enforced in code** (`docs/05-cloudforge-integration.md` sections 6
  and 11), and every entry has a test.
- Builds as a single static binary: `GOOS=linux GOARCH=arm64 CGO_ENABLED=0`.
- **V1 supports Ubuntu 24.04 only** (D-20). The prerequisites check reports any other OS as
  unsupported.

## First milestone (M1 — "the boundary holds")

The agent compiled for linux/arm64 and running under systemd; a Unix socket with peer-credential
authorization; an unprivileged local client may call **only** the read-only prerequisites
operation; a secrets-free manifest is written; unauthorized callers and every CloudForge-denied
path are refused, and each refusal is audited. **M1 contains no privileged mutation.**

## CI

The `agent` job in `.github/workflows/ci.yml` runs as soon as `agent/go.mod` exists: `gofmt`,
`go vet`, `golangci-lint`, `go test -race`, and a linux/arm64 static build.
