#!/usr/bin/env bash
# =============================================================================================
# CloudOps - website import suite (M6), on the CloudOps server, as root.
# =============================================================================================
# Creates upload websites (source "upload": no repository), puts their files in place through
# the File Manager operations, and deploys them from those files: a plain PHP website, a static
# website and a real Laravel application (laravel/laravel, downloaded as a ZIP from GitHub).
# Checks publishing, a new version after an edit, rollback, and that nothing from the ZIP that
# should stay out (.env, symlinks) reaches a release. Removes everything it created.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
TRANSFER=/srv/cloudops/panel/shared/transfer
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }
PASS=0
FAIL=0
pass() { echo "  [pass] $1"; PASS=$((PASS + 1)); }
fail() { echo "  [FAIL] $1"; FAIL=$((FAIL + 1)); }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1800s "$1" "$2" 2>/dev/null; }
as_panel() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$@"; }
field() { python3 -c 'import json,sys; d=json.load(sys.stdin); r=d.get("result") or {}; e=d.get("error") or {}; print(eval(sys.argv[1]))' "$1"; }
ok() { [[ $(field 'd.get("ok")' <<<"$1") == True ]]; }
tid() { head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n'; }
page() { curl -s --max-time 20 -H "Host: $1" "http://127.0.0.1$2"; }
APPS=(imp-php imp-static imp-laravel)

cleanup() {
  for s in "${APPS[@]}"; do
    if [[ $(call app.read "{\"slug\":\"$s\"}" | field 'd.get("ok")') == True ]]; then
      if [[ $(call db.status "{\"slug\":\"$s\"}" | field 'r.get("exists")') == True ]]; then call db.delete "{\"slug\":\"$s\",\"confirm\":\"$s\"}" >/dev/null; fi
      call app.delete "{\"slug\":\"$s\",\"confirm\":\"$s\",\"delete_backups\":true}" >/dev/null
    fi
  done
  rm -rf "$WORK"
}
WORK=$(mktemp -d)
trap cleanup EXIT

# upload SLUG ZIPFILE: the archive goes to source/ through the transfer folder, is extracted
# (top folder stripped) and removed, as the panel's import job does.
import_zip() {
  local id r
  id=$(tid)
  as_panel install -m 0600 /dev/null "$TRANSFER/$id" && as_panel tee "$TRANSFER/$id" <"$2" >/dev/null
  r=$(call filesystem.upload "{\"slug\":\"$1\",\"area\":\"source\",\"path\":\".cloudops-import.zip\",\"transfer\":\"$id\",\"parents\":true}")
  rm -f "$TRANSFER/$id"
  ok "$r" || return 1
  r=$(call filesystem.extract "{\"slug\":\"$1\",\"area\":\"source\",\"path\":\".cloudops-import.zip\",\"to\":\"\",\"strip_root\":true}")
  call filesystem.delete "{\"slug\":\"$1\",\"area\":\"source\",\"paths\":[\".cloudops-import.zip\"]}" >/dev/null
  ok "$r"
}
create() { # create SLUG TYPE DOCROOT
  call app.create "{\"slug\":\"$1\",\"type\":\"$2\",\"php_version\":\"8.3\",\"hostnames\":[\"$1.cloudops.internal\"],\"document_root\":\"$3\",\"source\":\"upload\"}"
}

python3 - "$WORK" <<'PY'
import sys, zipfile
w = sys.argv[1]
with zipfile.ZipFile(f"{w}/php.zip", "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("my-site/index.php", "<?php echo 'php v1 '.PHP_VERSION;")
    z.writestr("my-site/.env", "SECRET=from-the-zip")
    info = zipfile.ZipInfo("my-site/passwd"); info.external_attr = (0o120777 << 16); z.writestr(info, "/etc/passwd")
with zipfile.ZipFile(f"{w}/static.zip", "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("public/index.html", "<h1>static v1</h1>")
    z.writestr("public/app.css", "body{}")
PY

echo "== P1 a plain PHP website from a ZIP"
r=$(create imp-php php .)
check "app.create with source upload and no repository" "ok \"\$r\" && [[ \$(field 'r[\"application\"][\"source\"]' <<<\"\$r\") == upload && \$(field 'r[\"application\"][\"repository\"]' <<<\"\$r\") == None ]]"
r=$(call app.git.check '{"slug":"imp-php"}')
check "a Git check of an upload website is refused" "[[ \$(field 'e.get(\"code\")' <<<\"\$r\") == precondition_failed ]]"
r=$(call deploy.run '{"slug":"imp-php"}')
check "deploying before any upload fails at fetch, nothing switched" "[[ \$(field 'r[\"deployment\"][\"status\"]' <<<\"\$r\") == failed && \$(readlink /srv/cloudops/apps/imp-php/current) == releases/00000000T000000Z ]]"
check "the ZIP goes in place (top folder stripped)" "import_zip imp-php $WORK/php.zip && [[ -f /srv/cloudops/apps/imp-php/source/index.php ]]"
r=$(call filesystem.detect '{"slug":"imp-php","area":"source"}')
check "detect: a PHP website served from its top folder" "ok \"\$r\" && [[ \$(field 'r[\"type\"]' <<<\"\$r\") == php && \$(field 'r[\"document_root\"]' <<<\"\$r\") == . ]]"
r=$(call deploy.run '{"slug":"imp-php"}')
check "deploying from the uploaded files succeeds" "[[ \$(field 'r[\"deployment\"][\"status\"]' <<<\"\$r\") == successful ]]"
check "  ... the fetch step published source/" "[[ \$(field '[s[\"detail\"] for s in r[\"deployment\"][\"steps\"] if s[\"name\"]==\"fetch\"][0]' <<<\"\$r\") == *'copied from source/'* ]]"
check "  ... and the website answers" "[[ \$(page imp-php.cloudops.internal /) == 'php v1 8.3'* ]]"
REL1=$(readlink /srv/cloudops/apps/imp-php/current)
check "the ZIP's .env and symlink never reached the release" "[[ ! -e /srv/cloudops/apps/imp-php/$REL1/passwd && \$(grep -c from-the-zip /srv/cloudops/apps/imp-php/$REL1/.env 2>/dev/null || echo 0) == 0 ]]"
check "release files belong to the website user" "[[ -z \$(find /srv/cloudops/apps/imp-php/$REL1 ! -user co-imp-php -print -quit) ]]"

echo "== P2 edit, publish again, roll back"
printf "<?php echo 'php v2';" >"$WORK/v2.php"
id=$(tid); as_panel install -m 0600 /dev/null "$TRANSFER/$id" && as_panel tee "$TRANSFER/$id" <"$WORK/v2.php" >/dev/null
r=$(call filesystem.upload "{\"slug\":\"imp-php\",\"area\":\"source\",\"path\":\"index.php\",\"transfer\":\"$id\",\"overwrite\":true}")
rm -f "$TRANSFER/$id"
r=$(call deploy.run '{"slug":"imp-php"}')
check "a new version after an edit" "[[ \$(field 'r[\"deployment\"][\"status\"]' <<<\"\$r\") == successful && \$(page imp-php.cloudops.internal /) == 'php v2' ]]"
r=$(call deploy.revert '{"slug":"imp-php"}')
check "rollback to the previous version" "[[ \$(field 'r[\"deployment\"][\"status\"]' <<<\"\$r\") == successful && \$(page imp-php.cloudops.internal /) == 'php v1 8.3'* ]]"

echo "== P3 a static website"
r=$(create imp-static php public)
check "an upload website with public/ as document root" "ok \"\$r\""
check "its ZIP goes in place (a lone public/ is not stripped)" "import_zip imp-static $WORK/static.zip && [[ -f /srv/cloudops/apps/imp-static/source/public/index.html ]]"
r=$(call filesystem.detect '{"slug":"imp-static","area":"source"}')
check "detect: a static website" "[[ \$(field 'r[\"type\"]' <<<\"\$r\") == static && \$(field 'r[\"document_root\"]' <<<\"\$r\") == public ]]"
r=$(call deploy.run '{"slug":"imp-static"}')
check "deploying a static website (no PHP entry point)" "[[ \$(field 'r[\"deployment\"][\"status\"]' <<<\"\$r\") == successful ]]"
check "  ... and it is served" "[[ \$(page imp-static.cloudops.internal /) == '<h1>static v1</h1>' ]]"

echo "== P4 a real Laravel application from GitHub's ZIP"
if curl -sfL --max-time 120 -o "$WORK/laravel.zip" https://github.com/laravel/laravel/archive/refs/heads/12.x.zip; then
  r=$(create imp-laravel laravel public)
  check "a Laravel upload website" "ok \"\$r\""
  check "laravel-12.x/ extracted (top folder stripped)" "import_zip imp-laravel $WORK/laravel.zip && [[ -f /srv/cloudops/apps/imp-laravel/source/artisan ]]"
  r=$(call filesystem.detect '{"slug":"imp-laravel","area":"source"}')
  check "detect: Laravel, public/" "[[ \$(field 'r[\"type\"]' <<<\"\$r\") == laravel && \$(field 'r[\"document_root\"]' <<<\"\$r\") == public ]]"
  # As the panel's import does by default for Laravel: a MySQL database first (this server has
  # no SQLite driver, the default of a fresh Laravel .env).
  r=$(call db.create '{"slug":"imp-laravel"}')
  check "its database is created and written into its settings" "ok \"\$r\""
  r=$(call deploy.run '{"slug":"imp-laravel","migrate":true}')
  check "the first deployment installs, migrates and goes live" "[[ \$(field 'r[\"deployment\"][\"status\"]' <<<\"\$r\") == successful ]]"
  check "  ... composer ran as the website user" "[[ \$(stat -c %U /srv/cloudops/apps/imp-laravel/current/vendor) == co-imp-laravel ]]"
  check "  ... APP_KEY was generated once" "grep -q '^APP_KEY=base64:' /srv/cloudops/apps/imp-laravel/shared/.env"
  check "  ... /up answers 200" "[[ \$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 -H 'Host: imp-laravel.cloudops.internal' http://127.0.0.1/up) == 200 ]]"
else
  fail "the laravel/laravel ZIP could not be downloaded from GitHub"
fi

echo
echo "import: $PASS pass / $FAIL fail"
((FAIL == 0))
