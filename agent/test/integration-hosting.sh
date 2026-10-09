#!/usr/bin/env bash
# =============================================================================================
# CloudOps - hosting workflow test (H1-H25): two disposable applications, from creation to a
# clean removal, through the agent the panel uses.
# =============================================================================================
# Run as root on the CloudOps server, in three steps (run-integration-hosting.sh does all three
# from a workstation with the GitHub CLI):
#
#   integration-hosting.sh create    creates h-laravel (Laravel) and h-php (plain PHP), checks
#                                    H1-H4 and the .env, prints each application's PUBLIC deploy
#                                    key as "DEPLOY_KEY <slug> <key>"
#   (add both keys to the fixture repository as read-only deploy keys)
#   integration-hosting.sh run       H5-H25, ending with the removal of both applications
#   (remove the two deploy keys)
#
#   integration-hosting.sh cleanup   removes leftovers of an interrupted run
#
# The applications deploy branches of the CloudOps repository: fixture/test-laravel-db (database,
# queue, scheduler), fixture/test-laravel-broken (fails before the switch),
# fixture/test-laravel-broken-live (fails after it) and fixture/php-site. Secret values are held
# in shell variables to look for leaks; they are never printed.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
APPS=/srv/cloudops/apps
STATE=/var/lib/cloudops
AUDIT=/var/log/cloudops/agent-audit.log
REPO=git@github.com:AbdoHerO/CloudOps.git
L=h-laravel
LH=h-laravel.cloudops.internal
LALIAS=www.h-laravel.cloudops.internal
LDB=co_h_laravel
P=h-php
PH=h-php.cloudops.internal
KEEP=test-laravel # an application that exists before and must be untouched after
WORK=/root/.cloudops-hosting-test
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
ok_of() { jget 'd["ok"]' <<<"$1"; }
code_of() { jget 'd["error"]["code"]' <<<"$1"; }
json() { python3 -c 'import json,sys; print(json.dumps(json.loads(sys.argv[1])))' "$1"; }
http() { curl -s --max-time 15 -H "Host: $1" "http://127.0.0.1$2"; }
http_code() { curl -s -o /dev/null --max-time 15 -w '%{http_code}' -H "Host: $1" "http://127.0.0.1$2"; }
stat_is() { [[ $(stat -c '%U:%G %a' "$1" 2>/dev/null) == "$2" ]]; }
absent_user() { ! getent passwd "$1" >/dev/null && ! getent group "$1" >/dev/null; }
q() { mysql --protocol=socket -uroot -N -B -e "$1"; }
wait_for() { local t=$1; shift; for ((i = 0; i < t; i++)); do "$@" && return 0; sleep 1; done; return 1; }
current() { basename "$(readlink "$APPS/$1/current")"; }
envhash() { grep "^$2=" "$APPS/$1/shared/.env" | sha256sum | cut -c1-16; }
step_status() { jget "[s['status'] for s in d['result']['deployment']['steps'] if s['name']=='$2'][0]" <<<"$1"; }
deploy() { call deploy.run "{\"slug\":\"$1\",\"ref\":\"$2\",\"migrate\":${3:-false}}"; }
status_of() { jget 'd["result"]["deployment"]["status"]' <<<"$1"; }
release_of() { jget 'd["result"]["deployment"]["release"]' <<<"$1"; }
nginx_hash() { find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum | sha256sum | cut -c1-16; }
fw_hash() { nft -s list ruleset 2>/dev/null | sha256sum | cut -c1-16; }
keep_print() {
  # Everything that identifies the untouched application: its site, pool, .env, release, database.
  {
    sha256sum "/etc/cloudops/nginx/sites/$KEEP.conf" "/etc/cloudops/php/8.3/pool.d/$KEEP.conf" "$APPS/$KEEP/shared/.env" 2>/dev/null
    readlink "$APPS/$KEEP/current"
    stat -c '%U:%G %a' "$APPS/$KEEP" "$APPS/$KEEP/shared/.env"
    q "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='co_test_laravel'"
    getent passwd "co-$KEEP"
  } | sha256sum | cut -c1-16
}
boundary() {
  # CloudForge-owned state: /etc/nginx (with the bridge), the host firewall, Docker and Jenkins.
  echo "nginx=$(nginx_hash) fw=$(fw_hash) docker=$(command -v docker || echo none) jenkins=$(systemctl list-unit-files 'jenkins*' --no-legend 2>/dev/null | wc -l) tls=$(ss -Hltn 'sport = :443' | wc -l)"
}

remove_app() {
  # The panel's delete cascade: workers, scheduler, database, application (and its backups).
  local s=$1
  call worker.apply "{\"slug\":\"$s\",\"count\":0}" >/dev/null
  call scheduler.apply "{\"slug\":\"$s\",\"enabled\":false}" >/dev/null
  if [[ $(call db.status "{\"slug\":\"$s\"}" | jget 'd["result"]["exists"]') == True ]]; then
    call db.delete "{\"slug\":\"$s\",\"confirm\":\"$s\"}" >/dev/null
  fi
  call app.delete "{\"slug\":\"$s\",\"confirm\":\"$s\",\"delete_backups\":true}"
}

remove_app_keep() {
  # The panel's delete cascade with the backups kept (the panel takes a final backup first).
  local s=$1
  call worker.apply "{\"slug\":\"$s\",\"count\":0}" >/dev/null
  call scheduler.apply "{\"slug\":\"$s\",\"enabled\":false}" >/dev/null
  call app.delete "{\"slug\":\"$s\",\"confirm\":\"$s\"}"
}

no_orphans() {
  local s=$1 host=$2 db=co_${1//-/_}
  check "$s: no Linux user or group" absent_user "co-$s"
  check "$s: no application directory" test ! -e "$APPS/$s"
  check "$s: no PHP-FPM pool or socket" bash -c "[[ ! -e /etc/cloudops/php/8.3/pool.d/$s.conf && ! -e /run/cloudops/php/8.3/$s.sock ]]"
  check "$s: no Nginx site" test ! -e "/etc/cloudops/nginx/sites/$s.conf"
  check "$s: no database" test "$(q "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$db'")" = 0
  check "$s: no database user" test "$(q "SELECT COUNT(*) FROM mysql.user WHERE User='$db'")" = 0
  check "$s: no worker unit (template or instance)" bash -c "[[ ! -e /etc/systemd/system/cloudops-$s-worker@.service ]] && [[ -z \$(systemctl list-units --all --no-legend 'cloudops-$s-worker@*' 2>/dev/null) ]]"
  check "$s: no cron entry" test ! -e "/etc/cron.d/cloudops-$s"
  check "$s: no logrotate entry" test ! -e "/etc/logrotate.d/cloudops-$s"
  check "$s: no root-written logs" bash -c "! compgen -G '/var/log/cloudops/nginx/$s-*' >/dev/null && ! compgen -G '/var/log/cloudops/php/$s-*' >/dev/null"
  check "$s: no deployment records, backups or registry record" bash -c "[[ ! -e $STATE/deployments/$s && ! -e $STATE/backups/$s && ! -e $STATE/apps/$s.json ]]"
  check "$s: no certificate" bash -c "! compgen -G '/etc/cloudops/certs/$host*' >/dev/null"
  check "$s: the agent no longer knows it" test "$(code_of "$(call app.read "{\"slug\":\"$s\"}")")" = not_found
  check "$s: its hostname is no longer served by CloudOps" bash -c "! curl -s --max-time 5 -H 'Host: $host' http://127.0.0.1/ | grep -Eq 'php-site|fixture|has not been deployed'"
}

summary() {
  echo
  echo "RESULT passed=$PASSED failed=$FAILED"
  [[ $FAILED -eq 0 ]]
}

# ---------------------------------------------------------------------------------------------
phase_create() {
  for s in $L $P; do
    if [[ $(ok_of "$(call app.read "{\"slug\":\"$s\"}")") == True ]]; then
      echo "$s exists from an earlier run: run 'integration-hosting.sh cleanup' first" >&2
      exit 2
    fi
  done
  install -d -m 0700 "$WORK"
  boundary >"$WORK/boundary"
  keep_print >"$WORK/keep"
  wc -l <"$AUDIT" >"$WORK/audit-lines"
  date -u '+%Y-%m-%d %H:%M:%S UTC' >"$WORK/started"

  echo "== H1-H4. Create the applications =="
  R=$(call app.create "$(json "{\"slug\":\"$L\",\"type\":\"laravel\",\"php_version\":\"8.3\",\"hostnames\":[\"$LH\"],\"repository\":{\"url\":\"$REPO\",\"branch\":\"fixture/test-laravel-db\"}}")")
  check "H1 create application ($L, Laravel)" test "$(ok_of "$R")" = True
  R=$(call app.create "$(json "{\"slug\":\"$P\",\"type\":\"php\",\"php_version\":\"8.3\",\"hostnames\":[\"$PH\"],\"repository\":{\"url\":\"$REPO\",\"branch\":\"fixture/php-site\"}}")")
  check "H1 create application ($P, plain PHP)" test "$(ok_of "$R")" = True
  for s in $L $P; do
    check "H2 $s: Linux user co-$s, no login shell" test "$(getent passwd "co-$s" | cut -d: -f7)" = /usr/sbin/nologin
    check "H2 $s: application directory co-$s 0750" stat_is "$APPS/$s" "co-$s:co-$s 750"
    check "H3 $s: PHP-FPM pool runs as co-$s, confined to its directory" bash -c "grep -qx 'user = co-$s' /etc/cloudops/php/8.3/pool.d/$s.conf && grep -q 'open_basedir\] = $APPS/$s/' /etc/cloudops/php/8.3/pool.d/$s.conf"
    check "H3 $s: its own socket (www-data 0660)" stat_is "/run/cloudops/php/8.3/$s.sock" "www-data:www-data 660"
    check "H4 $s: Nginx site in /etc/cloudops/nginx/sites" test -f "/etc/cloudops/nginx/sites/$s.conf"
  done
  check "H4 nginx -t passes" nginx -t -q
  check "H4 $LH is served (placeholder until the first deployment)" bash -c "curl -s --max-time 10 -H 'Host: $LH' http://127.0.0.1/ | grep -q 'has not been deployed'"
  check "H7 $L: shared/.env written at creation, 0600, owned by the application" stat_is "$APPS/$L/shared/.env" "co-$L:co-$L 600"
  check "H7 $L: APP_KEY generated once at creation" grep -Eq '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' "$APPS/$L/shared/.env"
  envhash $L APP_KEY >"$WORK/app-key"
  check "H7 $P: no Laravel .env for a plain PHP application" test ! -e "$APPS/$P/shared/.env"

  for s in $L $P; do
    printf 'DEPLOY_KEY %s %s\n' "$s" "$(call app.deploykey.read "{\"slug\":\"$s\"}" | jget 'd["result"]["public_key"]')"
  done
  summary
}

# ---------------------------------------------------------------------------------------------
phase_run() {
  [[ -d $WORK ]] || { echo "run 'integration-hosting.sh create' first" >&2; exit 2; }
  local since; since=$(cat "$WORK/started")
  for s in $L $P; do
    check "$s: the repository is reachable with its own deploy key" test "$(call app.git.check "{\"slug\":\"$s\"}" | jget 'd["result"]["reachable"]')" = True
  done

  echo "== H5-H7. Database and environment =="
  R=$(call db.create "{\"slug\":\"$L\"}")
  check "H5 create database $LDB" test "$(q "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$LDB'")" = 1
  own_db_only() {
    [[ $(q "SELECT COUNT(*) FROM mysql.db WHERE User='$LDB' AND Db='co\\\\_h\\\\_laravel'") == 1 ]] &&
      [[ $(q "SELECT CONCAT(Select_priv,Insert_priv,Drop_priv,Super_priv,File_priv,Grant_priv) FROM mysql.user WHERE User='$LDB'") == NNNNNN ]]
  }
  check "H6 database user $LDB with privileges on its database only" own_db_only
  check "H6 the password is in the .env only (32 characters)" grep -Eq '^DB_PASSWORD=[A-Za-z0-9]{32}$' "$APPS/$L/shared/.env"
  check "H7 .env points Laravel at MySQL" bash -c "grep -qx 'DB_CONNECTION=mysql' $APPS/$L/shared/.env && grep -qx 'DB_DATABASE=$LDB' $APPS/$L/shared/.env"
  local KEYHASH DBHASH; KEYHASH=$(cat "$WORK/app-key"); DBHASH=$(envhash $L DB_PASSWORD)
  check "H7 APP_KEY unchanged by db.create" test "$(envhash $L APP_KEY)" = "$KEYHASH"
  local MASKED; MASKED=$(call app.env.read "{\"slug\":\"$L\"}" | jget 'd["result"]["content"]')
  masked_ok() { grep -qxF 'APP_KEY=***' <<<"$MASKED" && grep -qxF 'DB_PASSWORD=***' <<<"$MASKED"; }
  check "H7 app.env.read masks APP_KEY and DB_PASSWORD" masked_ok
  local EDITED; EDITED=$(sed 's/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=database/' <<<"$MASKED")
  R=$(call app.env.write "$(python3 -c 'import json,sys; print(json.dumps({"slug": sys.argv[1], "content": sys.stdin.read(), "preserve_masked": True}))' "$L" <<<"$EDITED")")
  check "H7 masked edit saved (QUEUE_CONNECTION=database)" bash -c "[[ \$1 == True ]] && grep -qx 'QUEUE_CONNECTION=database' $APPS/$L/shared/.env" _ "$(ok_of "$R")"
  check "H7 the masked edit kept APP_KEY and DB_PASSWORD" bash -c "[[ \$1 == $KEYHASH && \$2 == $DBHASH ]]" _ "$(envhash $L APP_KEY)" "$(envhash $L DB_PASSWORD)"
  local APPKEY DBPASS
  APPKEY=$(grep '^APP_KEY=' "$APPS/$L/shared/.env" | cut -d= -f2-)
  DBPASS=$(grep '^DB_PASSWORD=' "$APPS/$L/shared/.env" | cut -d= -f2-)

  echo "== H8-H14. Deploy, health, domains =="
  R=$(deploy $L fixture/test-laravel-db true)
  local A; A=$(release_of "$R")
  check "H8 deploy the repository (fixture/test-laravel-db)" test "$(status_of "$R")" = successful
  check "H8 current -> the new release" test "$(current $L)" = "$A"
  check "H9 Composer succeeded, as the application user" bash -c "[[ \$1 == ok && \$(stat -c %U $APPS/$L/current/vendor) == co-$L ]]" _ "$(step_status "$R" composer)"
  check "H10 npm build succeeded" bash -c "[[ \$1 == ok && -f $APPS/$L/current/public/build/manifest.json ]]" _ "$(step_status "$R" npm_build)"
  check "H11 migrations succeeded" bash -c "[[ \$1 == ok && \$(mysql --protocol=socket -uroot -N -B -e \"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$LDB' AND TABLE_NAME='fixture_items'\") == 1 ]]" _ "$(step_status "$R" migrate)"
  check "H12 health checks passed (before and after the switch)" bash -c "[[ \$1 == ok && \$2 == ok ]]" _ "$(step_status "$R" pre_switch_health)" "$(step_status "$R" post_switch_health)"
  check "H12 /up answers 200 through Nginx" test "$(http_code $LH /up)" = 200
  check "H7 the deployment did not regenerate APP_KEY" test "$(envhash $L APP_KEY)" = "$KEYHASH"
  R=$(deploy $P fixture/php-site)
  check "H8 deploy the plain PHP application" test "$(status_of "$R")" = successful
  check "H13 $LH routes to $L" test "$(http $LH /cloudops-fixture)" = "fixture db"
  check "H13 $PH routes to $P, run as co-$P" test "$(http $PH / | tr '\n' ' ')" = "php-site v1 user=co-$P "
  check "H13 $LH is not answered by $P" bash -c "! curl -s --max-time 10 -H 'Host: $LH' http://127.0.0.1/ | grep -q php-site"
  R=$(call app.hostnames.set "{\"slug\":\"$L\",\"hostnames\":[\"$LH\",\"$LALIAS\"]}")
  check "H13 add the domain $LALIAS" test "$(ok_of "$R")" = True
  check "H13 nginx -t passes with the new domain" nginx -t -q
  check "H13 $LALIAS routes to $L" test "$(http $LALIAS /cloudops-fixture)" = "fixture db"
  check "H13 a domain of another application is refused" test "$(code_of "$(call app.hostnames.set "{\"slug\":\"$L\",\"hostnames\":[\"$LH\",\"$PH\"]}")")" = conflict
  check "H13 a domain of $KEEP is refused" test "$(code_of "$(call app.hostnames.set "{\"slug\":\"$L\",\"hostnames\":[\"$LH\",\"$KEEP.cloudops.internal\"]}")")" = conflict
  local CF; CF=$(call nginx.hostnames.read | jget '[h["hostname"] for h in d["result"]["hostnames"] if h["owner"] != "cloudops"][0]')
  if [[ -n $CF ]]; then
    check "H13 a domain served by CloudForge's Nginx ($CF) is refused" test "$(code_of "$(call app.hostnames.set "{\"slug\":\"$L\",\"hostnames\":[\"$LH\",\"$CF\"]}")")" = conflict
  else
    pass "H13 (no non-CloudOps server_name on this host to collide with)"
  fi
  check "H13 refused changes left $LALIAS in place" test "$(http $LALIAS /cloudops-fixture)" = "fixture db"
  R=$(call app.hostnames.set "{\"slug\":\"$L\",\"hostnames\":[\"$LH\"]}")
  check "H13 remove the domain $LALIAS" bash -c "[[ \$1 == True ]] && ! curl -s --max-time 10 -H 'Host: $LALIAS' http://127.0.0.1/cloudops-fixture | grep -q 'fixture db'" _ "$(ok_of "$R")"
  local DBJ; DBJ=$(http $LH /cloudops-db)
  check "H14 the application responds from its own MySQL database" test "$(jget 'd["driver"] + ":" + d["database"]' <<<"$DBJ")" = "mysql:$LDB"

  echo "== H15-H17. Worker, scheduler, logs =="
  R=$(call worker.apply "{\"slug\":\"$L\",\"count\":1,\"queues\":[\"default\"]}")
  check "H15 a worker starts" test "$(jget 'str(d["result"]["active"])' <<<"$R")" = 1
  check "H15 it runs as co-$L" test "$(ps -o user= -p "$(systemctl show --property=MainPID --value "cloudops-$L-worker@1.service")" | tr -d ' ')" = "co-$L"
  local TOKEN; TOKEN="h15-$(date +%s)"
  http $LH "/cloudops-queue/$TOKEN" >/dev/null
  job_done() { [[ $(q "SELECT COUNT(*) FROM $LDB.fixture_jobs WHERE token='$TOKEN'") == 1 ]]; }
  check "H15 the worker processes a queued job" wait_for 30 job_done
  R=$(call scheduler.apply "{\"slug\":\"$L\",\"enabled\":true}")
  check "H16 scheduler on (/etc/cron.d/cloudops-$L, root 0644, as co-$L)" bash -c "[[ \$(stat -c '%U %a' /etc/cron.d/cloudops-$L) == 'root 644' ]] && grep -q ' co-$L ' /etc/cron.d/cloudops-$L"
  ticked() { [[ $(q "SELECT COUNT(*) FROM $LDB.fixture_ticks WHERE user='co-$L'") -ge 1 ]]; }
  check "H16 the scheduler runs, as co-$L" wait_for 75 ticked
  check "H16 no scheduler run as root" test "$(q "SELECT COUNT(*) FROM $LDB.fixture_ticks WHERE uid=0")" = 0
  for src in laravel nginx-access worker; do
    check "H17 logs: $src" test "$(call logs.read "{\"slug\":\"$L\",\"source\":\"$src\",\"lines\":50}" | jget 'd["ok"]')" = True
  done
  check "H17 the access log shows the requests" bash -c "setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call logs.read '{\"slug\":\"$L\",\"source\":\"nginx-access\",\"lines\":200}' 2>/dev/null | grep -q cloudops-fixture"
  R=$(call backup.run "{\"slug\":\"$L\"}")
  check "backup available (database and files)" test "$(jget 'str(d["result"]["backup"]["database"]) + str(d["result"]["backup"]["files"])' <<<"$R")" = TrueTrue
  check "backups are reported as local only (no off-server destination yet)" test "$(call backup.list "{\"slug\":\"$L\"}" | jget 'd["result"]["destination"]["kind"] + ":" + str(d["result"]["destination"]["off_server"])')" = local:False
  check "capacity is reported" test "$(call system.capacity.read | jget 'd["result"]["applications"]["count"] >= 3')" = True

  echo "== H18-H21. Releases and rollback =="
  R=$(deploy $L fixture/test-laravel-db)
  local B; B=$(release_of "$R")
  check "H18 second deployment succeeds" bash -c "[[ \$1 == successful && \$(basename \$(readlink $APPS/$L/current)) == $B && $B != $A ]]" _ "$(status_of "$R")"
  check "H18 the worker was restarted on the new release" wait_for 20 bash -c "systemctl is-active --quiet cloudops-$L-worker@1.service && [[ \$(readlink /proc/\$(systemctl show --property=MainPID --value cloudops-$L-worker@1.service)/cwd) == *$B* ]]"
  R=$(deploy $L fixture/test-laravel-broken)
  check "H19 a bad deployment fails before the switch" bash -c "[[ \$1 == failed && \$2 == pre_switch_health ]]" _ "$(status_of "$R")" "$(jget 'd["result"]["deployment"]["error"]["step"]' <<<"$R")"
  check "H19 it never went live" bash -c "[[ \$(basename \$(readlink $APPS/$L/current)) == $B ]] && [[ \$(curl -s --max-time 10 -H 'Host: $LH' http://127.0.0.1/cloudops-fixture) == 'fixture db' ]]"
  R=$(deploy $L fixture/test-laravel-broken-live)
  check "H20 a release failing after the switch is rolled back" bash -c "[[ \$1 == rolled_back && \$2 == ok ]]" _ "$(status_of "$R")" "$(step_status "$R" revert)"
  check "H20 current is back on the previous release, which answers" bash -c "[[ \$(basename \$(readlink $APPS/$L/current)) == $B ]] && [[ \$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 -H 'Host: $LH' http://127.0.0.1/up) == 200 ]]"
  R=$(call deploy.revert "{\"slug\":\"$L\",\"release\":\"$A\"}")
  check "H21 manual rollback to the first release" bash -c "[[ \$1 == successful && \$(basename \$(readlink $APPS/$L/current)) == $A ]]" _ "$(status_of "$R")"
  check "H21 the rolled-back release answers (database intact)" test "$(http $LH /cloudops-db | jget 'd["database"]')" = "$LDB"
  check "H21 migrations were not reversed" test "$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$LDB' AND TABLE_NAME='fixture_items'")" = 1

  echo "== Isolation between the applications =="
  check "co-$P cannot read $L's .env" bash -c "! setpriv --reuid=co-$P --regid=co-$P --init-groups test -r $APPS/$L/shared/.env"
  check "co-$P cannot list $L's directory" bash -c "! setpriv --reuid=co-$P --regid=co-$P --init-groups ls $APPS/$L >/dev/null 2>&1"
  check "PHP of $P cannot read $L's files or the agent configuration" test "$(http $PH /probe.php | tr '\n' ' ')" = "env=denied code=denied agent=denied "
  cannot_stop() {
    ! setpriv --reuid="co-$P" --regid="co-$P" --init-groups systemctl --no-ask-password stop "cloudops-$L-worker@1.service" >/dev/null 2>&1 &&
      systemctl is-active --quiet "cloudops-$L-worker@1.service"
  }
  check "co-$P cannot stop $L's worker" cannot_stop
  check "$LDB cannot open another application's database" bash -c "! MYSQL_PWD=\"\$1\" mysql --protocol=socket -u$LDB -N -B -e 'SELECT 1' co_test_laravel >/dev/null 2>&1" _ "$DBPASS"
  check "$LDB can open its own database" bash -c "MYSQL_PWD=\"\$1\" mysql --protocol=socket -u$LDB -N -B -e 'SELECT 1' $LDB >/dev/null 2>&1" _ "$DBPASS"

  echo "== H25. No secret leaked =="
  check "H25 the secrets were captured for the leak checks" test -n "$APPKEY" -a -n "$DBPASS"
  check "H25 APP_KEY and DB password are not in the agent audit log" bash -c "! tail -n +\$(( \$(cat $WORK/audit-lines) + 1 )) $AUDIT | grep -qF -e \"\$1\" -e \"\$2\"" _ "$APPKEY" "$DBPASS"
  check "H25 ... nor in the agent's journal" bash -c "! journalctl -u cloudops-agent --since '$since' --no-pager -o cat 2>/dev/null | grep -qF -e \"\$1\" -e \"\$2\"" _ "$APPKEY" "$DBPASS"
  check "H25 ... nor in the deployment logs and records" bash -c "! grep -rqsF -e \"\$1\" -e \"\$2\" $APPS/$L/logs $STATE/deployments/$L" _ "$APPKEY" "$DBPASS"
  check "H25 ... nor in the Nginx and PHP-FPM logs" bash -c "! grep -rqsF -e \"\$1\" -e \"\$2\" /var/log/cloudops/nginx /var/log/cloudops/php" _ "$APPKEY" "$DBPASS"
  check "H25 ... nor in the panel's logs" bash -c "! grep -rqsF -e \"\$1\" -e \"\$2\" /srv/cloudops/panel/shared/storage/logs" _ "$APPKEY" "$DBPASS"
  check "H25 ... nor in what the agent returns for the .env" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call app.env.read '{\"slug\":\"$L\"}' 2>/dev/null | grep -qF -e \"\$1\" -e \"\$2\"" _ "$APPKEY" "$DBPASS"
  check "H25 the .env is unreadable by the panel user" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups test -r $APPS/$L/shared/.env"

  echo "== H26. Suspend and resume =="
  R=$(call app.suspend "{\"slug\":\"$P\",\"confirm\":\"$P\"}")
  check "H26 suspend $P" test "$(jget 'str(d["result"]["changed"])' <<<"$R")" = True
  check "H26 its address answers 503 with the neutral page" bash -c "[[ \$(curl -s -o $WORK/suspended -w '%{http_code}' --max-time 10 -H 'Host: $PH' http://127.0.0.1/) == 503 ]] && grep -q 'temporarily unavailable' $WORK/suspended"
  check "H26 nothing reaches PHP while it is suspended" test "$(http_code "$PH" /probe.php)" = 503
  check "H26 a deployment waits for resume" test "$(call deploy.run "{\"slug\":\"$P\"}" | jget 'd["error"]["code"]')" = precondition_failed
  check "H26 nginx -t passes while it is suspended" nginx -t -q
  R=$(call app.resume "{\"slug\":\"$P\"}")
  check "H26 resume $P" test "$(jget 'str(d["result"]["changed"])' <<<"$R")" = True
  check "H26 it answers as before" test "$(http $PH / | head -1)" = "php-site v1"

  echo "== H22. Removing $L removes everything it owned =="
  R=$(remove_app $L)
  check "H22 the cascade (workers, scheduler, database, application, backups) succeeds" test "$(ok_of "$R")" = True
  no_orphans $L $LH
  check "H22 no secret of $L remains on disk" bash -c "! grep -rqsF -e \"\$1\" -e \"\$2\" /srv/cloudops /etc/cloudops $STATE" _ "$APPKEY" "$DBPASS"
  APPKEY='' DBPASS=''

  echo "== H23. The other applications are untouched =="
  check "H23 $P still answers" test "$(http $PH / | head -1)" = "php-site v1"
  check "H23 $P keeps its user, pool and site" bash -c "getent passwd co-$P >/dev/null && [[ -f /etc/cloudops/php/8.3/pool.d/$P.conf && -f /etc/cloudops/nginx/sites/$P.conf ]]"
  check "H23 $KEEP is exactly as before (site, pool, .env, release, database, user)" test "$(keep_print)" = "$(cat "$WORK/keep")"
  check "H23 $KEEP still answers" test "$(http_code "$KEEP.cloudops.internal" /up)" = 200
  echo "== H27. Backups kept after a website is deleted =="
  call backup.run "{\"slug\":\"$P\"}" >/dev/null
  R=$(remove_app_keep $P)
  check "H27 remove $P, keeping its backups" test "$(ok_of "$R")" = True
  check "H27 its backups are listed as kept" test "$(call backup.kept.list | jget "[w['slug'] for w in d['result']['websites']].count('$P')")" = 1
  check "H27 a new website with the same name is refused while they are kept" test "$(call app.create "{\"slug\":\"$P\",\"type\":\"php\",\"php_version\":\"8.3\",\"hostnames\":[\"$PH\"],\"source\":\"upload\"}" | jget 'd["error"]["code"]')" = conflict
  check "H27 an existing website's backups cannot be deleted as kept ones" test "$(call backup.kept.delete "{\"slug\":\"$KEEP\",\"confirm\":\"$KEEP\"}" | jget 'd["error"]["code"]')" = precondition_failed
  check "H27 the kept backups are deleted with the name confirmed" test "$(call backup.kept.delete "{\"slug\":\"$P\",\"confirm\":\"$P\"}" | jget 'len(d["result"]["deleted"]) >= 1')" = True
  no_orphans $P $PH
  check "H23 $KEEP still exactly as before after both removals" test "$(keep_print)" = "$(cat "$WORK/keep")"

  echo "== H24. CloudForge-owned resources are untouched =="
  check "H24 /etc/nginx, the firewall, Docker, Jenkins and port 443 unchanged" test "$(boundary)" = "$(cat "$WORK/boundary")"
  check "H24 nginx -t passes" nginx -t -q
  check "H24 only Nginx listens on 443 (CloudOps HTTPS sites; the firewall decides who reaches it)" bash -c "! ss -Hltnp 'sport = :443' | grep -v '\"nginx\"' | grep -q ."

  rm -rf "$WORK"
  summary
}

phase_cleanup() {
  for s in $L $P; do
    if [[ $(ok_of "$(call app.read "{\"slug\":\"$s\"}")") == True ]]; then
      echo "removing $s: $(remove_app "$s" | jget 'd["ok"]')"
    fi
  done
  rm -rf "$WORK"
}

case ${1:-} in
  create) phase_create ;;
  run) phase_run ;;
  cleanup) phase_cleanup ;;
  *) echo "usage: integration-hosting.sh create|run|cleanup" >&2; exit 2 ;;
esac
