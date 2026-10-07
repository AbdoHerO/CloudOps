# panel/ — CloudOps panel (Laravel)

**Status: empty. The panel is scaffolded in Phase 5, after M1 is proven.**

The panel is the web application: UI, API, job runner, application and domain records, encrypted
secrets, deployment history. It runs as the unprivileged Linux user `cloudops`, has no sudo and no
shell access to the system, and reaches the server only through the agent's socket.
See `docs/02-architecture.md` sections 2–3.

## Approved constraints

| | |
|---|---|
| Runtime | PHP 8.3 (Ubuntu's packages), served by a CloudOps-owned PHP-FPM pool |
| Database | MySQL 8.0 on the same server, **its own database and credentials**, separate from every application database. Never MySQL `root` |
| Access | Internet → Cloudflare → **Cloudflare Access** → panel. The panel's own authentication (mandatory TOTP 2FA, rate-limited login) still applies behind Access |
| Data model | Carries a server identity from the first migration. Application records carry `php_version` and a nullable `node_version` |
| Not before | Phase 5 (panel ↔ agent). No public hostname before Phase 8, and none before access control is in place |

## What CI expects once code lands

The `panel` job in `.github/workflows/ci.yml` runs as soon as `panel/composer.json` exists, against
PHP 8.3 and a MySQL 8.0 service. The scaffold must provide:

- `vendor/bin/pint` — formatting (`pint --test`)
- `vendor/bin/phpstan` with Larastan and a `phpstan.neon` — static analysis
- `vendor/bin/pest` — tests
- `.env.example` — copied to `.env` in CI
