# CloudOps fixture: React single-page app built with Vite

`npm run build` writes `dist/`. Client-side routes (`/about`, `/users/<id>`) need the CloudOps
single-page fallback to work on reload. `VITE_APP_LABEL` (from the website's environment) is
built into the page.
