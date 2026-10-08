#!/usr/bin/env bash
# =============================================================================================
# CloudOps - M3 integration test: Laravel deployment and automatic rollback (Phase 7)
# =============================================================================================
# Run as root on the CloudOps server. Requires the application test-laravel (created with
# `cloudops:app:create test-laravel test-laravel.cloudops.internal --repo=git@github.com:AbdoHerO/CloudOps.git
# --branch=fixture/test-laravel`) whose deploy key is a read-only deploy key of that repository,
# and the fixture branches fixture/test-laravel, -v2, -broken, -broken-live.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
SLUG=test-laravel
HOST=test-laravel.cloudops.internal
APP=/srv/cloudops/apps/$SLUG
AUDIT=/var/log/cloudops/agent-audit.log
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
# jget EXPR: evaluate a Python expression over the response `d`.
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
deploy() { call deploy.run "{\"slug\":\"$SLUG\",\"ref\":\"$1\"}"; }
current() { basename "$(readlink "$APP/current")"; }
page() { curl -s --max-time 10 -H "Host: $HOST" http://127.0.0.1/cloudops-fixture | tr -d '\n'; }
code() { curl -s -o /dev/null --max-time 10 -w '%{http_code}' -H "Host: $HOST" "http://127.0.0.1$1"; }
key_hash() { grep '^APP_KEY=' "$APP/shared/.env" | sha256sum | cut -c1-16; }
status_of() { jget 'd["result"]["deployment"]["status"]' <<<"$1"; }
release_of() { jget 'd["result"]["deployment"]["release"]' <<<"$1"; }
step_status() { jget "[s['status'] for s in d['result']['deployment']['steps'] if s['name']=='$2'][0]" <<<"$1"; }
nginx_hash() { find /etc/nginx -xdev -type f ! -path /etc/nginx/conf.d/zz-cloudops.conf -print0 | sort -z | xargs -0 -r sha256sum; }

NGINX_BEFORE=$(nginx_hash)
FW_BEFORE=$(nft -s list ruleset 2>/dev/null)
AUDIT_BEFORE=$(wc -l <"$AUDIT")

echo "== Prerequisites =="
check "test-laravel exists" test "$(call app.read "{\"slug\":\"$SLUG\"}" | jget 'd["ok"]')" = True
GIT=$(call app.git.check "{\"slug\":\"$SLUG\"}")
check "the repository is reachable with the application's deploy key" test "$(jget 'd["result"]["reachable"]' <<<"$GIT")" = True
COMMIT=$(jget 'd["result"]["commit"]' <<<"$GIT")
check "the branch resolves to a commit" grep -Eqx '[0-9a-f]{40}' <<<"$COMMIT"

echo "== 1. First deployment (fixture v1) =="
R1=$(deploy fixture/test-laravel)
A=$(release_of "$R1")
check "deployment successful" test "$(status_of "$R1")" = successful
for s in fetch validate link_shared environment composer npm_ci npm_build storage_link optimize permissions pre_switch_health switch post_switch_health cleanup; do
  check "step $s ok" test "$(step_status "$R1" "$s")" = ok
done
check "migrations skipped unless requested" test "$(step_status "$R1" migrate)" = skipped
check "current -> the new release" test "$(current)" = "$A"
check "the page is served (fixture v1)" test "$(page)" = "fixture v1"
check "/up answers 200 through Nginx" test "$(code /up)" = 200
check "Vite assets were built" test -f "$APP/current/public/build/manifest.json"
check "node_modules and .git are not shipped" bash -c "[[ ! -e $APP/current/node_modules && ! -e $APP/current/.git ]]"
check "vendor/ was installed by the application user" test "$(stat -c %U "$APP/current/vendor")" = "co-$SLUG"
check "shared/.env is 0600 and owned by the application" test "$(stat -c '%U %a' "$APP/shared/.env")" = "co-$SLUG 600"
check "an APP_KEY was generated" grep -q '^APP_KEY=base64:' "$APP/shared/.env"
check "public/ is readable by the web server (group), never by others" test "$(stat -c %a "$APP/current/public")" = 750
check "the release root is traversable only (0710)" test "$(stat -c %a "$APP/releases/$A")" = 710
check "the configuration cache (holds secrets) is private to the application" test "$(stat -c %a "$APP/current/bootstrap/cache/config.php")" = 600
KEY1=$(key_hash)

echo "== 2. Second deployment (fixture v2) =="
R2=$(deploy fixture/test-laravel-v2)
A2=$(release_of "$R2")
check "deployment successful" test "$(status_of "$R2")" = successful
check "current -> the second release" test "$(current)" = "$A2"
check "the page changed (fixture v2)" test "$(page)" = "fixture v2"
check "APP_KEY unchanged across deployments" test "$(key_hash)" = "$KEY1"
A2_INODE=$(stat -c %i "$APP/releases/$A2")
A2_VENDOR=$(stat -c %Y "$APP/releases/$A2/vendor")

echo "== 3. A release broken before the switch never goes live =="
R3=$(deploy fixture/test-laravel-broken)
B=$(jget 'd["result"]["deployment"]["id"]' <<<"$R3")
check "status failed" test "$(status_of "$R3")" = failed
check "it failed at the pre-switch health check" test "$(jget 'd["result"]["deployment"]["error"]["step"]' <<<"$R3")" = pre_switch_health
check "current still -> the second release" test "$(current)" = "$A2"
check "visitors still get fixture v2" test "$(page)" = "fixture v2"
check "the failed release directory was removed" test ! -e "$APP/releases/$B"
check "its log was kept" test -s "$APP/logs/deploy-$B.log"

echo "== 4. A release that fails after the switch is rolled back automatically =="
R4=$(deploy fixture/test-laravel-broken-live)
C=$(release_of "$R4")
check "status rolled_back" test "$(status_of "$R4")" = rolled_back
check "the post-switch health check failed" test "$(step_status "$R4" post_switch_health)" = failed
check "the revert step ran" test "$(step_status "$R4" revert)" = ok
check "current is back on the second release" test "$(current)" = "$A2"
check "the previous release was not rebuilt (same directory)" test "$(stat -c %i "$APP/releases/$A2")" = "$A2_INODE"
check "the previous release was not rebuilt (vendor untouched)" test "$(stat -c %Y "$APP/releases/$A2/vendor")" = "$A2_VENDOR"
check "visitors get fixture v2 again" test "$(page)" = "fixture v2"
check "/up healthy again" test "$(code /up)" = 200
check "the rolled-back release is kept for inspection" test -d "$APP/releases/$C"

echo "== 5. Manual revert =="
check "revert to the first release" test "$(call deploy.revert "{\"slug\":\"$SLUG\",\"release\":\"$A\"}" | jget 'd["result"]["deployment"]["status"]')" = successful
check "the first release is live" test "$(page)" = "fixture v1"
check "reverting to the live release is a conflict" test "$(call deploy.revert "{\"slug\":\"$SLUG\",\"release\":\"$A\"}" | jget 'd["error"]["code"]')" = conflict
check "revert back to the second release" test "$(call deploy.revert "{\"slug\":\"$SLUG\",\"release\":\"$A2\"}" | jget 'd["result"]["deployment"]["status"]')" = successful
check "the second release is live" test "$(page)" = "fixture v2"

echo "== 6. One deployment at a time =="
BG=$(mktemp)
(deploy fixture/test-laravel-v2 >"$BG") &
BG_PID=$!
sleep 3
check "a concurrent deployment is refused (busy)" test "$(deploy fixture/test-laravel-v2 | jget 'd["error"]["code"]')" = busy
wait "$BG_PID"
check "the first one completed" test "$(status_of "$(cat "$BG")")" = successful
rm -f "$BG"

echo "== 7. Records and logs =="
LIST=$(call deploy.list "{\"slug\":\"$SLUG\",\"limit\":50}")
check "deploy.list reports the live release" test "$(jget 'd["result"]["current_release"]' <<<"$LIST")" = "$(current)"
STATUSES=$(jget '" ".join(sorted(set(x["status"] for x in d["result"]["deployments"])))' <<<"$LIST")
check "the history holds successful, failed and rolled_back deployments" test "$STATUSES" = "failed rolled_back successful"
READ=$(call deploy.read "{\"slug\":\"$SLUG\",\"deployment_id\":\"$B\"}")
READ_LOG=$(jget '"\n".join(d["result"]["log"])' <<<"$READ")
check "deploy.read returns the failed deployment's record" test "$(jget 'd["result"]["deployment"]["status"]' <<<"$READ")" = failed
check "deploy.read returns the failed deployment's log" grep -q 'pre_switch_health' <<<"$READ_LOG"
KEYVAL=$(grep '^APP_KEY=' "$APP/shared/.env" | cut -d= -f2-)
check "the APP_KEY value appears in no deployment log" bash -c "! grep -rqF -- '$KEYVAL' $APP/logs/"
check "the APP_KEY value appears nowhere in the agent audit log" bash -c "! grep -qF -- '$KEYVAL' $AUDIT"

echo "== 8. Environment (a secret parameter) =="
CANARY="cloudops-canary-$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"
PARAMS=$(python3 -c 'import json,sys; print(json.dumps({"slug": sys.argv[1], "content": open(sys.argv[2]).read() + "CANARY_SECRET=" + sys.argv[3] + "\n"}))' "$SLUG" "$APP/shared/.env" "$CANARY")
ENVW=$(call app.env.write "$PARAMS")
check "app.env.write succeeds and refreshes the configuration cache" test "$(jget 'd["result"]["refreshed"]' <<<"$ENVW")" = True
check "the new .env is in place (0600)" bash -c "grep -q '^CANARY_SECRET=' $APP/shared/.env && [[ \$(stat -c %a $APP/shared/.env) == 600 ]]"
sleep 0.3
check "the canary secret is masked in the audit log" bash -c "! grep -qF -- '$CANARY' $AUDIT && tail -n 50 $AUDIT | grep -q '\"content\":\"\*\*\*\"'"
check "the application still serves after the refresh" test "$(page)" = "fixture v2"

echo "== 9. Symlinks cannot reach another application =="
call app.create '{"slug":"m3-other","type":"laravel","php_version":"8.3","hostnames":["m3-other.cloudops.internal"],"repository":{"url":"https://github.com/laravel/laravel.git","branch":"13.x"}}' >/dev/null
ln -s /srv/cloudops/apps/m3-other/releases/00000000T000000Z/public/index.php "$APP/current/public/leak.txt"
chown -h "co-$SLUG:co-$SLUG" "$APP/current/public/leak.txt"
check "Nginx refuses a symlink to another application's file" bash -c "[[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: $HOST' http://127.0.0.1/leak.txt) != 200 ]] && ! curl -s -H 'Host: $HOST' http://127.0.0.1/leak.txt | grep -q '<?php'"
rm -f "$APP/current/public/leak.txt"
printf 'hello from storage\n' >"$APP/shared/storage/app/public/hello.txt"
chown "co-$SLUG:co-$SLUG" "$APP/shared/storage/app/public/hello.txt"
check "the application's own storage symlink is served" test "$(curl -s -H "Host: $HOST" http://127.0.0.1/storage/hello.txt)" = "hello from storage"
rm -f "$APP/shared/storage/app/public/hello.txt"
call app.delete '{"slug":"m3-other","confirm":"m3-other"}' >/dev/null
check "m3-other removed again" test ! -e /srv/cloudops/apps/m3-other

echo "== 10. Ownership =="
check "/etc/nginx unchanged apart from the bridge include" test "$(nginx_hash)" = "$NGINX_BEFORE"
check "firewall unchanged" test "$(nft -s list ruleset 2>/dev/null)" = "$FW_BEFORE"
check "the audit log grew with every call" test "$(wc -l <"$AUDIT")" -gt "$AUDIT_BEFORE"

echo
echo "M3 integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
