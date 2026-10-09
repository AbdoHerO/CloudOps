#!/usr/bin/env bash
# =============================================================================================
# CloudOps - the disposable test-laravel fixture used by the server test suites.
# =============================================================================================
# The suites M3, webhook, db, workers, backup, auth and acceptance exercise one application,
# test-laravel, deployed from the fixture/test-laravel* branches of the CloudOps repository.
# It is created for a test run and removed after it: the production server keeps no fixture.
# run-server-suites.sh (workstation) creates it, adds its read-only deploy key to the
# repository, runs the suites and removes both.
#
#   fixture-test-laravel.sh create    prints "DEPLOY_KEY test-laravel <public key>"
#   fixture-test-laravel.sh remove    workers, scheduler, database, application, backups (also
#                                     its off-server copies in R2),
#                                     panel record: nothing left (checked)
# Run as root on the CloudOps server.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

SLUG=test-laravel
HOST=test-laravel.cloudops.internal
REPO=git@github.com:AbdoHerO/CloudOps.git
AGENT=/usr/local/sbin/cloudops-agent
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 900s "$@" 2>/dev/null; }
ok_of() { python3 -c 'import json,sys; print(json.load(sys.stdin).get("ok"))'; }
artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel /usr/bin/php8.3 artisan "$@"); }
exists() { [[ $(call app.read "{\"slug\":\"$SLUG\"}" | ok_of) == True ]]; }

create() {
  if exists; then echo "$SLUG already exists" >&2; exit 2; fi
  local out
  out=$(artisan cloudops:app:create "$SLUG" "$HOST" "--repo=$REPO" --branch=fixture/test-laravel 2>&1) || { echo "$out" >&2; exit 1; }
  printf 'DEPLOY_KEY %s %s\n' "$SLUG" "$(grep -m1 '^ssh-ed25519 ' <<<"$out")"
}

remove() {
  if ! exists; then
    echo "$SLUG does not exist"
  else
    call worker.apply "{\"slug\":\"$SLUG\",\"count\":0}" >/dev/null
    call scheduler.apply "{\"slug\":\"$SLUG\",\"enabled\":false}" >/dev/null
    if [[ $(call db.status "{\"slug\":\"$SLUG\"}" | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"]["exists"])') == True ]]; then
      call db.delete "{\"slug\":\"$SLUG\",\"confirm\":\"$SLUG\"}" >/dev/null
    fi
    [[ $(call app.delete "{\"slug\":\"$SLUG\",\"confirm\":\"$SLUG\",\"delete_backups\":true}" | ok_of) == True ]] || { echo "app.delete failed" >&2; exit 1; }
  fi
  mysql --protocol=socket -uroot cloudops_panel -e "DELETE FROM applications WHERE slug='$SLUG'"
  # Its off-server copies (R2), made when the suites back it up through the panel with copies on:
  # each one deleted by exact id, under backups/<slug>/ only.
  local r2
  r2=$(artisan tinker --execute='$s = App\Models\BackupStorage::current(); if (! $s->isConfigured()) { echo "r2 none"; return; } $a = app(App\Agent\Agent::class); foreach ($a->remoteList($s->params(), "'"$SLUG"'")["objects"] as $o) { $a->remoteDelete($s->params(), "'"$SLUG"'", $o["id"]); } echo "r2 left ".count($a->remoteList($s->params(), "'"$SLUG"'")["objects"]);' 2>&1 | tail -n 1)
  # Nothing of the fixture may remain.
  local left=()
  [[ $r2 == "r2 none" || $r2 == "r2 left 0" ]] || left+=("off-server copies (${r2:0:80})")
  getent passwd "co-$SLUG" >/dev/null && left+=("linux user")
  [[ -e /srv/cloudops/apps/$SLUG ]] && left+=("directory")
  [[ -e /etc/cloudops/php/8.3/pool.d/$SLUG.conf ]] && left+=("pool")
  [[ -e /etc/cloudops/nginx/sites/$SLUG.conf ]] && left+=("site")
  [[ -e /etc/cron.d/cloudops-$SLUG || -e /etc/logrotate.d/cloudops-$SLUG ]] && left+=("cron/logrotate")
  [[ -e /etc/systemd/system/cloudops-$SLUG-worker@.service ]] && left+=("worker unit")
  [[ -e /var/lib/cloudops/apps/$SLUG.json || -e /var/lib/cloudops/deployments/$SLUG || -e /var/lib/cloudops/backups/$SLUG ]] && left+=("state")
  [[ $(mysql -N -B -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='co_test_laravel'") == 0 ]] || left+=("database")
  [[ $(mysql -N -B -e "SELECT COUNT(*) FROM mysql.user WHERE User='co_test_laravel'") == 0 ]] || left+=("database user")
  [[ $(mysql -N -B cloudops_panel -e "SELECT COUNT(*) FROM applications WHERE slug='$SLUG'") == 0 ]] || left+=("panel record")
  if ((${#left[@]})); then echo "LEFT OVER: ${left[*]}" >&2; exit 1; fi
  echo "$SLUG removed: nothing left"
}

case ${1:-} in
  create) create ;;
  remove) remove ;;
  *) echo "usage: fixture-test-laravel.sh create|remove" >&2; exit 2 ;;
esac
