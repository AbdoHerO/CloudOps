# fixture/php-site

A plain PHP site used by the CloudOps hosting tests (`agent/test/integration-hosting.sh` on `main`).
`index.php` answers `php-site v1` and the user PHP runs as; `probe.php` tries to read another
application's files and must report `denied` for each.
