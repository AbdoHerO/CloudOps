#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Phase 9 integration test: application databases
# =============================================================================================
# Run as root on the CloudOps server after scripts/setup-mysql.sh --apply. Uses test-laravel (it
# keeps its database for Phases 10-11) and a throwaway application m9-other.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
SLUG=test-laravel
DB=co_test_laravel
HOST=test-laravel.cloudops.internal
APP=/srv/cloudops/apps/$SLUG
AUDIT=/var/log/cloudops/agent-audit.log
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
code() { jget 'd["error"]["code"]'; }
q() { mysql --protocol=socket -uroot -N -B -e "$1"; }
envval() { grep "^$2=" "/srv/cloudops/apps/$1/shared/.env" | tail -n1 | cut -d= -f2-; }
# as_db USER PASSWORD SQL: log in as an application's MySQL user (password in a 0600 file, never in argv)
as_db() {
  printf '[client]\nuser=%s\npassword=%s\nsocket=/run/mysqld/mysqld.sock\n' "$1" "$2" >"$WORK/my.cnf"
  chmod 0600 "$WORK/my.cnf"
  mysql --defaults-extra-file="$WORK/my.cnf" -N -B -e "$3" 2>&1
}
page() { curl -s --max-time 15 -H "Host: $HOST" "http://127.0.0.1$1"; }
mysql_etc_hash() { find /etc/mysql -type f -print0 | sort -z | xargs -0 sha256sum; }

ETC_BEFORE=$(mysql_etc_hash)
NGINX_BEFORE=$(find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum)

echo "== Before =="
# Start from a test-laravel without a database (a previous run keeps one for Phases 10-11).
if [[ $(call db.status "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["exists"]') == True ]]; then
  call db.delete "{\"slug\":\"$SLUG\",\"confirm\":\"$SLUG\"}" >/dev/null
fi
check "test-laravel has no database yet" test "$(call db.status "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["exists"]')" = False

echo "== db.create =="
R=$(call db.create "{\"slug\":\"$SLUG\"}")
check "created $DB and its user" test "$(jget 'd["result"]["database"] + " " + d["result"]["user"] + " " + str(d["result"]["env_updated"])' <<<"$R")" = "$DB $DB True"
PW=$(envval "$SLUG" DB_PASSWORD)
check "a 32-character password is in shared/.env" grep -Eqx '[A-Za-z0-9]{32}' <<<"$PW"
check "shared/.env is still 0600, owned by the application" test "$(stat -c '%U %a' "$APP/shared/.env")" = "co-$SLUG 600"
check "DB_CONNECTION=mysql, DB_DATABASE=$DB, DB_SOCKET set" bash -c "[[ \$(grep -c -E '^(DB_CONNECTION=mysql|DB_DATABASE=$DB|DB_SOCKET=/run/mysqld/mysqld.sock)$' $APP/shared/.env) == 3 ]]"
check "the APP_KEY was kept" test "$(grep -c '^APP_KEY=base64:' "$APP/shared/.env")" = 1
check "the password is not in the response" bash -c "! grep -qF -- '$PW' <<<'$R'"
check "the password is not in the agent audit log" bash -c "! grep -qF -- '$PW' $AUDIT"
check "the database exists, utf8mb4" test "$(q "SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DB'")" = utf8mb4
check "the user uses caching_sha2_password" test "$(q "SELECT plugin FROM mysql.user WHERE user='$DB' AND host='localhost'")" = caching_sha2_password
GRANTS=$(mysql --protocol=socket -uroot -N -B --raw -e "SHOW GRANTS FOR '$DB'@'localhost'")
check "its only privileges are on $DB, with the wildcards escaped" test "$(grep -c -F 'GRANT ALL PRIVILEGES ON `co\_test\_laravel`.* TO' <<<"$GRANTS") $(wc -l <<<"$GRANTS")" = "1 2"
check "a second db.create is a conflict" test "$(call db.create "{\"slug\":\"$SLUG\"}" | code)" = conflict

echo "== The application uses it at request time (PHP-FPM, open_basedir) =="
D=$(call deploy.run "{\"slug\":\"$SLUG\",\"ref\":\"fixture/test-laravel-db\",\"migrate\":true}")
check "deployment with migrations successful" test "$(jget 'd["result"]["deployment"]["status"]' <<<"$D")" = successful
check "the migrate step ran" test "$(jget "[s['status'] for s in d['result']['deployment']['steps'] if s['name']=='migrate'][0]" <<<"$D")" = ok
DBPAGE=$(page /cloudops-db)
check "the page reports the mysql driver and $DB" test "$(jget 'd["driver"] + " " + d["database"]' <<<"$DBPAGE")" = "mysql $DB"
check "the fixture tables exist" test "$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME LIKE 'fixture\\_%'")" = 3
check "the password is masked in the deployment log" bash -c "! grep -rqF -- '$PW' $APP/logs/"
ST=$(call db.status "{\"slug\":\"$SLUG\"}")
ST_EXISTS=$(jget 'd["result"]["exists"]' <<<"$ST")
ST_TABLES=$(jget 'd["result"]["tables"]' <<<"$ST")
ST_SIZE=$(jget 'd["result"]["size_bytes"]' <<<"$ST")
check "db.status: exists, $ST_TABLES tables, $ST_SIZE bytes" bash -c "[[ $ST_EXISTS == True && ${ST_TABLES:-0} -ge 5 && ${ST_SIZE:-0} -gt 0 ]]"

echo "== Isolation =="
call app.create '{"slug":"m9-other","type":"laravel","php_version":"8.3","hostnames":["m9-other.cloudops.internal"],"repository":{"url":"https://github.com/laravel/laravel.git","branch":"13.x"}}' >/dev/null
q "CREATE USER 'co_m9_other'@'localhost' IDENTIFIED WITH caching_sha2_password BY 'NotCreatedByCloudOps0123456789AB'"
check "a co_ user CloudOps did not create is never adopted" test "$(call db.create '{"slug":"m9-other"}' | code)" = denied_resource
check "  ... and it was left untouched" test "$(q "SELECT COUNT(*) FROM mysql.user WHERE user='co_m9_other'")" = 1
q "DROP USER 'co_m9_other'@'localhost'"
check "m9-other gets its own database" test "$(call db.create '{"slug":"m9-other"}' | jget 'd["result"]["database"]')" = co_m9_other
check "$DB's user sees only its own database" test "$(as_db "$DB" "$PW" 'SHOW DATABASES' | grep -v -E '^(information_schema|performance_schema)$' | tr '\n' ' ')" = "$DB "
check "$DB's user cannot read co_m9_other" grep -Eq 'ERROR (1044|1142)' <<<"$(as_db "$DB" "$PW" 'SELECT COUNT(*) FROM co_m9_other.migrations')"
check "$DB's user cannot use the panel database" grep -q 'ERROR 1044' <<<"$(as_db "$DB" "$PW" 'USE cloudops_panel')"
check "$DB's user cannot read the panel's users" grep -q 'ERROR 1142' <<<"$(as_db "$DB" "$PW" 'SELECT COUNT(*) FROM cloudops_panel.users')"
check "$DB's user cannot create users" grep -q 'ERROR 1227' <<<"$(as_db "$DB" "$PW" "CREATE USER 'x'@'localhost'")"
check "another OS user cannot log in as cloudops_admin" bash -c "! setpriv --reuid=nobody --regid=nogroup --clear-groups mysql --protocol=socket -ucloudops_admin -e 'SELECT 1' >/dev/null 2>&1"
check "app.delete is refused while the application has a database" test "$(call app.delete '{"slug":"m9-other","confirm":"m9-other"}' | code)" = precondition_failed

echo "== db.rotate =="
R=$(call db.rotate "{\"slug\":\"$SLUG\"}")
NEW=$(envval "$SLUG" DB_PASSWORD)
check "db.rotate reports the .env updated" test "$(jget 'd["result"]["env_updated"]' <<<"$R")" = True
check "a different 32-character password was written" bash -c "[[ '$NEW' != '$PW' ]] && grep -Eqx '[A-Za-z0-9]{32}' <<<'$NEW'"
check "the old password no longer works" grep -q 'ERROR 1045' <<<"$(as_db "$DB" "$PW" 'SELECT 1')"
check "the new password works" test "$(as_db "$DB" "$NEW" 'SELECT 1')" = 1
check "the application still reaches its database (cache refreshed)" test "$(page /cloudops-db | jget 'd["database"]')" = "$DB"
check "neither password is in the audit log" bash -c "! grep -qF -e '$PW' -e '$NEW' $AUDIT"

echo "== db.delete =="
check "a wrong confirmation is refused" test "$(call db.delete '{"slug":"m9-other","confirm":"m9"}' | code)" = invalid_params
check "db.delete m9-other" test "$(call db.delete '{"slug":"m9-other","confirm":"m9-other"}' | jget 'd["result"]["deleted"]')" = True
check "its database and user are gone" test "$(q "SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='co_m9_other') + (SELECT COUNT(*) FROM mysql.user WHERE user='co_m9_other')")" = 0
check "its DB_PASSWORD is emptied in .env" test "$(envval m9-other DB_PASSWORD)" = ""
check "deleting it again is not_found" test "$(call db.delete '{"slug":"m9-other","confirm":"m9-other"}' | code)" = not_found
check "now app.delete m9-other works" test "$(call app.delete '{"slug":"m9-other","confirm":"m9-other"}' | jget 'd["result"]["deleted"]')" = True

echo "== Root never reads through an application's symlink =="
LOGID=$(jget 'd["result"]["deployment"]["id"]' <<<"$D")
mv "$APP/logs/deploy-$LOGID.log" "$WORK/saved.log"
ln -s /etc/shadow "$APP/logs/deploy-$LOGID.log"
chown -h "co-$SLUG:co-$SLUG" "$APP/logs/deploy-$LOGID.log"
OUT=$(call deploy.read "{\"slug\":\"$SLUG\",\"deployment_id\":\"$LOGID\"}")
lacks() { ! grep -qF -- "$2" <<<"$1"; }
check "deploy.read does not return /etc/shadow through a planted symlink" lacks "$OUT" 'root:'
check "  ... nor any line of it" lacks "$OUT" "$(head -n1 /etc/shadow | cut -d: -f1-2)"
check "  ... it returns an empty log instead" test "$(jget 'd["result"]["log"]' <<<"$OUT")" = "[]"
rm -f "$APP/logs/deploy-$LOGID.log"
mv "$WORK/saved.log" "$APP/logs/deploy-$LOGID.log"

echo "== Ownership =="
check "/etc/mysql unchanged" test "$(mysql_etc_hash)" = "$ETC_BEFORE"
check "/etc/nginx unchanged" test "$(find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum)" = "$NGINX_BEFORE"
check "MySQL still listens on 127.0.0.1 only" test "$(ss -H -ltn | awk '{print $4}' | grep -E ':3306$')" = 127.0.0.1:3306

echo
echo "Database integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
