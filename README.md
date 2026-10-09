# CloudOps fixture: Next.js test application (broken-live)

A dynamic Next.js application for the CloudOps Node.js runtime tests (`agent/test/integration-node.sh`):
server-side rendering, API routes, a proxy (Next.js middleware), `next/image` optimisation and
environment variables. Not a product: it exists only to be deployed by the tests.

- `/` renders on every request (time, process id, `CLOUDOPS_TEST_MESSAGE`, `NEXT_PUBLIC_BUILD_LABEL`)
- `/items/<id>` a dynamic server-rendered route
- `/api/health` JSON health answer (the health path of the test website)
- `/api/echo` echoes GET query and POST JSON
- `/api/env` whether the test variables are set (a secret only as a SHA-256)
- `/api/probe?other=<slug>` tries to leave its sandbox and reports what was refused
- `/old-page` redirected by the proxy; every page gets `x-cloudops-proxy: broken-live`
