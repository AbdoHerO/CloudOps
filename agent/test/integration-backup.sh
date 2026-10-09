#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Phase 11 integration test: logs, the disk floor, backups and the restore drill
# =============================================================================================
# Run as root on the CloudOps server after integration-db.sh (test-laravel, deployed from
# fixture/test-laravel-db, has its database). Backups are LOCAL: shipping them off the server
# waits for the owner's decision D-23.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
SLUG=test-laravel
DB=co_test_laravel
HOST=test-laravel.cloudops.internal
APP=/srv/cloudops/apps/$SLUG
BK=/var/lib/cloudops/backups/$SLUG
CONFIG=/etc/cloudops/agent.json
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
lacks() { ! grep -qF -- "$2" <<<"$1"; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

WORK=$(mktemp -d)
cp -p "$CONFIG" "$WORK/agent.json.orig"
cleanup() {
  if ! cmp -s "$CONFIG" "$WORK/agent.json.orig"; then
    cp -p "$WORK/agent.json.orig" "$CONFIG" && systemctl restart cloudops-agent.service
  fi
  rm -f /tmp/cloudops-symlink-target
  rm -rf "$WORK"
}
trap cleanup EXIT
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
code() { jget 'd["error"]["code"]'; }
q() { mysql --protocol=socket -uroot -N -B "$DB" -e "$1"; }
as_app() { setpriv --reuid="co-$SLUG" --regid="co-$SLUG" --init-groups "$@"; }
page() { curl -s --max-time 15 -H "Host: $HOST" "http://127.0.0.1$1"; }
wait_agent() { for _ in $(seq 1 30); do call system.prerequisites.read >/dev/null && return 0; sleep 1; done; return 1; }
logs() { call logs.read "{\"slug\":\"$SLUG\",\"source\":\"$1\",\"lines\":${2:-100}}"; }

echo "== Logs that root opens are outside the application directory =="
check "the site logs to /var/log/cloudops/nginx" grep -q "access_log /var/log/cloudops/nginx/$SLUG-access.log;" "/etc/cloudops/nginx/sites/$SLUG.conf"
check "the pool's slow log is in /var/log/cloudops/php" grep -qx "slowlog = /var/log/cloudops/php/$SLUG-slow.log" "/etc/cloudops/php/8.3/pool.d/$SLUG.conf"
check "/var/log/cloudops/nginx and /php are root 0750" test "$(stat -c '%U:%G %a' /var/log/cloudops/nginx /var/log/cloudops/php | sort -u)" = "root:root 750"
check "the old root-owned logs left the application directory" bash -c "[[ ! -e $APP/logs/nginx-access.log && ! -e $APP/logs/nginx-error.log && ! -e $APP/logs/php-slow.log ]]"
printf 'root-owned target\n' >/tmp/cloudops-symlink-target
chmod 0600 /tmp/cloudops-symlink-target
as_app ln -sf /tmp/cloudops-symlink-target "$APP/logs/nginx-access.log"
systemctl reload nginx
sleep 1
page "/symlink-probe-$RANDOM" >/dev/null
check "a log swapped for a symlink is not written by root any more" test "$(cat /tmp/cloudops-symlink-target)" = "root-owned target"
rm -f "$APP/logs/nginx-access.log"

echo "== Rotation =="
check "/etc/logrotate.d/cloudops-$SLUG is root 0644" test "$(stat -c '%U %a' /etc/logrotate.d/cloudops-$SLUG)" = "root 644"
check "  ... and rotates as the application user" grep -q "su co-$SLUG co-$SLUG" "/etc/logrotate.d/cloudops-$SLUG"
lr_ok() { ! logrotate -d "$1" 2>&1 | grep -qiE 'insecure permissions|^error'; }
check "logrotate accepts /etc/logrotate.d/cloudops-$SLUG" lr_ok "/etc/logrotate.d/cloudops-$SLUG"
check "logrotate accepts /etc/logrotate.d/cloudops" lr_ok /etc/logrotate.d/cloudops
as_app sh -c "printf 'php error line\n' >> $APP/logs/php-error.log"
logrotate -f "/etc/logrotate.d/cloudops-$SLUG" 2>/dev/null
check "a forced rotation keeps the application user as owner" test "$(stat -c %U "$APP/logs/php-error.log.1" 2>/dev/null)" = "co-$SLUG"

echo "== logs.read =="
MARK="probe-$(date +%s)-$RANDOM"
page "/$MARK" >/dev/null
sleep 1
check "nginx-access shows the request" grep -q "$MARK" <<<"$(logs nginx-access 50)"
PW=$(grep '^DB_PASSWORD=' "$APP/shared/.env" | cut -d= -f2-)
as_app sh -c "printf '[2026-10-08] production.ERROR: connection with password %s failed\n' '$PW' >> $APP/shared/storage/logs/laravel.log"
OUT=$(logs laravel 20)
check "laravel shows the line" grep -q 'connection with password' <<<"$OUT"
check "  ... with the database password masked" lacks "$OUT" "$PW"
check "  ... as ***" grep -qF 'password *** failed' <<<"$OUT"
check "worker: the workers' journal" grep -q "cloudops-$SLUG-worker" <<<"$(logs worker 200)"
for _ in $(seq 1 10); do page "/$MARK-more" >/dev/null; done
sleep 1
check "lines are limited (5)" test "$(logs nginx-access 5 | jget 'str(len(d["result"]["lines"])) + " " + str(d["result"]["truncated"])')" = "5 True"
check "an unknown source is refused" test "$(call logs.read "{\"slug\":\"$SLUG\",\"source\":\"../../etc/shadow\"}" | code)" = invalid_params
mv "$APP/logs/php-error.log" "$WORK/php-error.log"
as_app ln -s /etc/shadow "$APP/logs/php-error.log"
OUT=$(logs php-error 50)
check "a log swapped for a symlink to /etc/shadow is not read" lacks "$OUT" 'root:'
rm -f "$APP/logs/php-error.log"
mv "$WORK/php-error.log" "$APP/logs/php-error.log"

echo "== cert.issue refuses what it cannot serve (the certificate lifecycle: integration-tls.sh) =="
SITE_BEFORE=$(sha256sum "/etc/cloudops/nginx/sites/$SLUG.conf")
check "a hostname outside every managed domain: precondition_failed" test "$(call cert.issue "{\"slug\":\"$SLUG\",\"hostname\":\"$HOST\",\"method\":\"origin_ca\"}" | code)" = precondition_failed
check "lets_encrypt: precondition_failed (certbot is not installed)" test "$(call cert.issue "{\"slug\":\"$SLUG\",\"hostname\":\"$HOST\",\"method\":\"lets_encrypt\"}" | code)" = precondition_failed
check "a hostname of another application is refused" test "$(call cert.issue "{\"slug\":\"$SLUG\",\"hostname\":\"other.example.com\",\"method\":\"origin_ca\"}" | code)" = invalid_params
check "the site is unchanged" test "$(sha256sum "/etc/cloudops/nginx/sites/$SLUG.conf")" = "$SITE_BEFORE"
check "only Nginx listens on 443" bash -c "! ss -Hltnp 'sport = :443' | grep -v '\"nginx\"' | grep -q ."

echo "== The disk-space floor =="
python3 - "$CONFIG" <<'EOF'
import json, sys
p = sys.argv[1]
c = json.load(open(p))
c["deploy_min_free_mb"] = 1 << 29
json.dump(c, open(p, "w"), indent=2)
EOF
systemctl restart cloudops-agent.service
wait_agent
BEFORE=$(readlink "$APP/current")
check "a deployment is refused below the floor" test "$(call deploy.run "{\"slug\":\"$SLUG\",\"ref\":\"fixture/test-laravel-db\"}" | code)" = precondition_failed
check "  ... and nothing changed" test "$(readlink "$APP/current")" = "$BEFORE"
cp -p "$WORK/agent.json.orig" "$CONFIG"
systemctl restart cloudops-agent.service
wait_agent

echo "== Backup =="
q "DELETE FROM fixture_items; INSERT INTO fixture_items (label, created_at, updated_at) VALUES ('before-backup', NOW(), NOW()), ('kept-1', NOW(), NOW());"
as_app sh -c "printf 'marker\n' > $APP/shared/storage/app/backup-marker.txt"
KEY=$(grep '^APP_KEY=' "$APP/shared/.env")
R=$(call backup.run "{\"slug\":\"$SLUG\"}")
ID=$(jget 'd["result"]["backup"]["id"]' <<<"$R")
check "backup.run: database and files, local" test "$(jget 'str(d["result"]["backup"]["database"]) + str(d["result"]["backup"]["files"]) + d["result"]["backup"]["location"]' <<<"$R")" = TrueTruelocal
check "the backup directory is root 0700" test "$(stat -c '%U %a' "$BK/$ID")" = "root 700"
check "its files are root 0600" test "$(stat -c '%U %a' "$BK/$ID"/* | sort -u)" = "root 600"
check "the backup's sha256 is the manifest's" test "$(sha256sum "$BK/$ID/manifest.json" | cut -d' ' -f1)" = "$(jget 'd["result"]["backup"]["sha256"]' <<<"$R")"
check "the dump holds the data" bash -c "zcat $BK/$ID/db.sql.gz | grep -q before-backup"
check "the archive holds .env and storage" bash -c "tar -tzf $BK/$ID/shared.tar.gz | grep -qx './.env' && tar -tzf $BK/$ID/shared.tar.gz | grep -q 'storage/app/backup-marker.txt'"
check "backup.list shows it" grep -q "$ID" <<<"$(call backup.list "{\"slug\":\"$SLUG\"}")"

echo "== Restore drill =="
q "DELETE FROM fixture_items; INSERT INTO fixture_items (label, created_at, updated_at) VALUES ('after-backup', NOW(), NOW());"
rm -f "$APP/shared/storage/app/backup-marker.txt"
ENV2=$(cat "$APP/shared/.env"; echo "AFTER_BACKUP=1")
P=$(python3 -c 'import json,sys; print(json.dumps({"slug": sys.argv[1], "content": sys.stdin.read()}))' "$SLUG" <<<"$ENV2")
call app.env.write "$P" >/dev/null
check "a wrong confirmation is refused" test "$(call backup.restore "{\"slug\":\"$SLUG\",\"backup_id\":\"$ID\",\"confirm\":\"test\"}" | code)" = invalid_params
RR=$(call backup.restore "{\"slug\":\"$SLUG\",\"backup_id\":\"$ID\",\"confirm\":\"$SLUG\"}")
check "backup.restore: database and files" test "$(jget 'str(d["result"]["restored"]) + str(d["result"]["database"]) + str(d["result"]["files"])' <<<"$RR")" = TrueTrueTrue
check "the data is the backup's" test "$(q "SELECT GROUP_CONCAT(label ORDER BY label) FROM fixture_items")" = "before-backup,kept-1"
check "the file is back" test "$(cat "$APP/shared/storage/app/backup-marker.txt" 2>/dev/null)" = marker
check "  ... owned by the application" test "$(stat -c %U "$APP/shared/storage/app/backup-marker.txt")" = "co-$SLUG"
check "the .env is the backup's" bash -c "! grep -q '^AFTER_BACKUP=' $APP/shared/.env"
check "APP_KEY unchanged" test "$(grep '^APP_KEY=' "$APP/shared/.env")" = "$KEY"
check "shared/ is 0750, owned by the application" test "$(stat -c '%U %a' "$APP/shared")" = "co-$SLUG 750"
check "the archive's modes are restored (storage/app/public 0750)" test "$(stat -c %a "$APP/shared/storage/app/public")" = 750
check "Laravel's storage skeleton is complete" bash -c "for d in framework/cache/data framework/sessions framework/views logs app/public; do [[ -d $APP/shared/storage/\$d ]] || exit 1; done"
check "no staging directory left" bash -c "! ls -d $APP/shared.restore-* $APP/shared.pre-restore-* 2>/dev/null | grep -q ."
check "the application serves the restored data" test "$(page /cloudops-db | jget 'd["items"]')" = 2

echo "== A damaged backup is refused =="
R2=$(call backup.run "{\"slug\":\"$SLUG\"}")
ID2=$(jget 'd["result"]["backup"]["id"]' <<<"$R2")
printf 'x' >>"$BK/$ID2/db.sql.gz"
q "INSERT INTO fixture_items (label, created_at, updated_at) VALUES ('after-damage', NOW(), NOW());"
check "restoring it fails" test "$(call backup.restore "{\"slug\":\"$SLUG\",\"backup_id\":\"$ID2\",\"confirm\":\"$SLUG\"}" | code)" = operation_failed
check "  ... and the database was not touched" test "$(q "SELECT COUNT(*) FROM fixture_items WHERE label='after-damage'")" = 1

echo "== The dump restores into a scratch database =="
mysql --protocol=socket -uroot -e "CREATE DATABASE co_m11_scratch"
zcat "$BK/$ID/db.sql.gz" | mysql --protocol=socket -uroot co_m11_scratch
q "DELETE FROM fixture_items WHERE label='after-damage'"
check "fixture_items matches (CHECKSUM TABLE)" test "$(mysql --protocol=socket -uroot -N -B -e 'CHECKSUM TABLE co_m11_scratch.fixture_items' | cut -f2)" = "$(mysql --protocol=socket -uroot -N -B -e "CHECKSUM TABLE $DB.fixture_items" | cut -f2)"
check "migrations match" test "$(mysql --protocol=socket -uroot -N -B -e 'SELECT COUNT(*) FROM co_m11_scratch.migrations')" = "$(q 'SELECT COUNT(*) FROM migrations')"
mysql --protocol=socket -uroot -e "DROP DATABASE co_m11_scratch"

echo "== Retention =="
for _ in 1 2 3 4 5 6 7; do call backup.run "{\"slug\":\"$SLUG\"}" >/dev/null; done
check "seven backups are kept" test "$(call backup.list "{\"slug\":\"$SLUG\"}" | jget 'len(d["result"]["backups"])')" = 7

echo "== Safety backup before a restore; delete (M11) =="
OLDEST=$(call backup.list "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["backups"][-1]["id"]')
RS=$(call backup.restore "{\"slug\":\"$SLUG\",\"backup_id\":\"$OLDEST\",\"confirm\":\"$SLUG\"}")
SAFETY=$(jget 'd["result"].get("safety_backup","")' <<<"$RS")
check "restoring the oldest backup takes a safety backup first" bash -c "[[ -n '$SAFETY' ]]"
LIST=$(call backup.list "{\"slug\":\"$SLUG\"}")
check "  ... listed with the label safety" test "$(jget "[b.get('label','') for b in d['result']['backups'] if b['id']=='$SAFETY'][0]" <<<"$LIST")" = safety
check "  ... and retention did not remove the backup being restored" test "$(jget "len([b for b in d['result']['backups'] if b['id']=='$OLDEST'])" <<<"$LIST")" = 1
check "a backup is deleted with the slug as confirmation" test "$(call backup.delete "{\"slug\":\"$SLUG\",\"backup_id\":\"$SAFETY\",\"confirm\":\"$SLUG\"}" | jget 'd["result"]["deleted"]')" = True
check "  ... it is gone from the list and the disk" bash -c "[[ ! -d $BK/$SAFETY ]] && [[ \$(setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call backup.list '{\"slug\":\"$SLUG\"}' | grep -c $SAFETY) == 0 ]]"
check "deleting it again: not_found" test "$(call backup.delete "{\"slug\":\"$SLUG\",\"backup_id\":\"$SAFETY\",\"confirm\":\"$SLUG\"}" | code)" = not_found
check "a wrong confirmation is refused" test "$(call backup.delete "{\"slug\":\"$SLUG\",\"backup_id\":\"$OLDEST\",\"confirm\":\"x\"}" | code)" = invalid_params

echo
echo "Backup integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
