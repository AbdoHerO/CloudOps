# CloudOps fixture: Next.js static export

`output: 'export'` builds plain files into `out/` (no server): `/`, `/about`, `/blog/hello`,
`/blog/world` and a custom 404 page. Deployed by the CloudOps tests as a static website with the
public folder `out/` and no single-page fallback.
