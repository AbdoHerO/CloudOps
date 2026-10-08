#!/usr/bin/env bash
# =============================================================================================
# CloudOps - M2 integration test: panel -> agent -> first privileged operations (Phase 6)
# =============================================================================================
# Run as root on the CloudOps server after install-agent.sh and install-panel.sh. It creates and
# deletes throwaway applications (m2-test, m2-other) through the real panel and agent and leaves
# nothing behind. The only change outside CloudOps-owned paths is a test user it creates and
# removes itself (co-m2-squat), to prove the agent refuses to adopt it.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

PANEL=/srv/cloudops/panel/current
PHP=/usr/bin/php8.3
AGENT=/usr/local/sbin/cloudops-agent
APPS=/srv/cloudops/apps
SLUG=m2-test HOST=m2-test.cloudops.internal
SLUG2=m2-other HOST2=m2-other.cloudops.internal
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

artisan() { (cd "$PANEL" && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel "$PHP" artisan "$@"); }
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 180s "$@" 2>/dev/null; }
code() { python3 -c 'import json,sys
try:
    d = json.load(sys.stdin); print("ok" if d.get("ok") else d["error"]["code"])
except Exception:
    print("no-response")'; }
expect() { local desc=$1 want=$2 got; shift 2; got=$(call "$@" | code); if [[ $got == "$want" ]]; then pass "$desc"; else fail "$desc: got '$got', want '$want'"; fi; }
as_user() { local u=$1; shift; setpriv --reuid="$u" --regid="$u" --init-groups "$@"; }
http() { curl -s --max-time 10 -H "Host: $1" "http://127.0.0.1$2"; }
http_code() { curl -s -o /dev/null --max-time 10 -w '%{http_code}' -H "Host: $1" "http://127.0.0.1$2"; }
stat_is() { [[ $(stat -c '%U:%G %a' "$1" 2>/dev/null) == "$2" ]]; }
absent_user() { ! getent passwd "$1" >/dev/null && ! getent group "$1" >/dev/null; }
nginx_workers() { pgrep -u www-data -x nginx | sort | tr '\n' ' '; }
nginx_hash() { find /etc/nginx -xdev -type f ! -path /etc/nginx/conf.d/zz-cloudops.conf -print0 | sort -z | xargs -0 -r sha256sum; }
panel_rows() { mysql --protocol=socket -uroot -N -B -e "SELECT COUNT(*) FROM cloudops_panel.applications WHERE slug='$1'"; }

# Leftovers of an interrupted earlier run.
for s in "$SLUG" "$SLUG2"; do call app.delete "{\"slug\":\"$s\",\"confirm\":\"$s\"}" >/dev/null; done
rm -f /etc/cloudops/nginx/sites/zz-broken.conf
userdel co-m2-squat 2>/dev/null

NGINX_BEFORE=$(nginx_hash)
FW_BEFORE=$(nft -s list ruleset 2>/dev/null)

echo "== app.create through the panel =="
OUT=$(artisan cloudops:app:create "$SLUG" "$HOST" --repo=https://github.com/laravel/laravel.git --branch=13.x 2>&1)
check "cloudops:app:create succeeds" grep -q "Application $SLUG created" <<<"$OUT"
check "a deploy key is shown" grep -qE '^ssh-ed25519 ' <<<"$OUT"
check "the panel recorded the application" test "$(panel_rows "$SLUG")" = 1
check "Linux user co-$SLUG has no login shell" test "$(getent passwd "co-$SLUG" | cut -d: -f7)" = /usr/sbin/nologin
check "co-$SLUG is a system account" test "$(id -u "co-$SLUG")" -lt 1000
check "www-data may read the group's files" bash -c "id -nG www-data | tr ' ' '\n' | grep -qx co-$SLUG"
check "application directory co-$SLUG 0750" stat_is "$APPS/$SLUG" "co-$SLUG:co-$SLUG 750"
check "tmp/ and .ssh/ are 0700" bash -c "[[ \$(stat -c %a $APPS/$SLUG/tmp) == 700 && \$(stat -c %a $APPS/$SLUG/.ssh) == 700 ]]"
check "the private deploy key is 0600 and owned by the application" stat_is "$APPS/$SLUG/.ssh/id_ed25519" "co-$SLUG:co-$SLUG 600"
check "GitHub's host keys are pinned" grep -q '^github.com ssh-ed25519 ' "$APPS/$SLUG/.ssh/known_hosts"
check "pool socket is version-aware and www-data 0660" stat_is "/run/cloudops/php/8.3/$SLUG.sock" "www-data:www-data 660"
check "CloudOps PHP 8.3 master is active" systemctl is-active --quiet cloudops-php8.3-fpm.service
check "the distro php8.3-fpm stays inactive" bash -c '! systemctl is-active --quiet php8.3-fpm.service'
check "site file lives outside /etc/nginx" test -f "/etc/cloudops/nginx/sites/$SLUG.conf"
check "the bridge include is the single CloudOps file in /etc/nginx" grep -qx 'include /etc/cloudops/nginx/sites/\*.conf;' /etc/nginx/conf.d/zz-cloudops.conf
check "nginx -t passes" nginx -t -q

echo "== HTTP served by the application's own pool, as its own user =="
PAGE=$(http "$HOST" /)
check "the placeholder is served" grep -q "application $SLUG has not been deployed yet" <<<"$PAGE"
check "PHP runs through FPM as co-$SLUG" grep -q "(fpm-fcgi) running as co-$SLUG" <<<"$PAGE"
check "/up answers 200" test "$(http_code "$HOST" /up)" = 200
check "only index.php reaches PHP (other .php is 404)" test "$(http_code "$HOST" /info.php)" = 404
check "dotfiles are denied" test "$(http_code "$HOST" /.env)" = 403
check "an unknown host is not served by CloudOps" bash -c "! curl -s --max-time 5 -H 'Host: nobody.cloudops.internal' http://127.0.0.1/ | grep -q CloudOps"

echo "== Refusals =="
expect "the same hostname again is a conflict" conflict app.create "{\"slug\":\"m2-dup\",\"type\":\"laravel\",\"php_version\":\"8.3\",\"hostnames\":[\"$HOST\"],\"repository\":{\"url\":\"https://github.com/laravel/laravel.git\",\"branch\":\"13.x\"}}"
expect "the same slug again is a conflict" conflict app.create "{\"slug\":\"$SLUG\",\"type\":\"laravel\",\"php_version\":\"8.3\",\"hostnames\":[\"x.cloudops.internal\"],\"repository\":{\"url\":\"https://github.com/laravel/laravel.git\",\"branch\":\"13.x\"}}"
useradd --system --no-create-home --shell /usr/sbin/nologin co-m2-squat
expect "a co-* user CloudOps did not create is never adopted" denied_resource app.create '{"slug":"m2-squat","type":"laravel","php_version":"8.3","hostnames":["squat.cloudops.internal"],"repository":{"url":"https://github.com/laravel/laravel.git","branch":"13.x"}}'
userdel co-m2-squat
expect "a PHP version that is not installed" invalid_params app.create '{"slug":"m2-php","type":"laravel","php_version":"7.4","hostnames":["php.cloudops.internal"],"repository":{"url":"https://github.com/laravel/laravel.git","branch":"13.x"}}'
expect "deleting with a wrong confirmation" invalid_params app.delete "{\"slug\":\"$SLUG\",\"confirm\":\"other\"}"
expect "deleting something CloudOps did not create" not_found app.delete '{"slug":"ubuntu","confirm":"ubuntu"}'
check "the user ubuntu still exists" getent passwd ubuntu

echo "== An invalid Nginx configuration is never reloaded =="
WORKERS=$(nginx_workers)
printf 'server { this is not valid nginx\n' >/etc/cloudops/nginx/sites/zz-broken.conf
expect "app.create fails when nginx -t fails" operation_failed app.create '{"slug":"m2-broken","type":"laravel","php_version":"8.3","hostnames":["broken.cloudops.internal"],"repository":{"url":"https://github.com/laravel/laravel.git","branch":"13.x"}}'
check "nginx was not reloaded (same worker processes)" test "$(nginx_workers)" = "$WORKERS"
check "the failed application was rolled back (user)" absent_user co-m2-broken
check "the failed application was rolled back (directory, pool, site)" bash -c "[[ ! -e $APPS/m2-broken && ! -e /etc/cloudops/php/8.3/pool.d/m2-broken.conf && ! -e /etc/cloudops/nginx/sites/m2-broken.conf ]]"
rm -f /etc/cloudops/nginx/sites/zz-broken.conf
check "nginx -t passes again" nginx -t -q

echo "== A PHP-FPM reload drops no request =="
LOOP=$(mktemp)
(for _ in $(seq 1 400); do http_code "$HOST" /up; echo; done >"$LOOP") &
LOOP_PID=$!
sleep 0.3
OUT=$(artisan cloudops:app:create "$SLUG2" "$HOST2" --repo=https://github.com/laravel/laravel.git --branch=13.x 2>&1)
wait "$LOOP_PID"
check "second application created during the loop (pool added, master reloaded)" grep -q "Application $SLUG2 created" <<<"$OUT"
check "400 requests answered" test "$(grep -c . "$LOOP")" -eq 400
check "every request returned 200" test "$(grep -vc '^200$' "$LOOP")" -eq 0
rm -f "$LOOP"

echo "== Isolation between applications =="
check "co-$SLUG cannot enter $SLUG2's directory" bash -c "! setpriv --reuid=co-$SLUG --regid=co-$SLUG --init-groups test -x $APPS/$SLUG2"
check "co-$SLUG2 cannot read $SLUG's deploy key" bash -c "! setpriv --reuid=co-$SLUG2 --regid=co-$SLUG2 --init-groups cat $APPS/$SLUG/.ssh/id_ed25519 >/dev/null 2>&1"
check "the panel user cannot read an application's files" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups test -r $APPS/$SLUG/.ssh/known_hosts"
check "both sites are served, each by its own pool" bash -c "curl -s -H 'Host: $HOST2' http://127.0.0.1/ | grep -q 'running as co-$SLUG2'"

echo "== Read operations =="
check "app.list lists both" bash -c "setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call app.list | python3 -c 'import json,sys; s=[a[\"slug\"] for a in json.load(sys.stdin)[\"result\"][\"applications\"]]; assert \"$SLUG\" in s and \"$SLUG2\" in s'"
check "nginx.hostnames.read attributes $HOST to CloudOps" bash -c "setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call nginx.hostnames.read | python3 -c 'import json,sys; h=[e for e in json.load(sys.stdin)[\"result\"][\"hostnames\"] if e[\"hostname\"]==\"$HOST\"]; assert h and h[0][\"owner\"]==\"cloudops\" and h[0][\"slug\"]==\"$SLUG\"'"
check "the manifest lists both, without secrets" bash -c "python3 -c 'import json; m=json.load(open(\"/var/lib/cloudops/manifest.json\")); s=[a[\"slug\"] for a in m[\"applications\"]]; assert \"$SLUG\" in s and \"$SLUG2\" in s' && ! grep -qiE 'BEGIN|PRIVATE|password' /var/lib/cloudops/manifest.json"

echo "== Delete leaves nothing behind =="
for s in "$SLUG2" "$SLUG"; do
  OUT=$(artisan cloudops:app:delete "$s" --confirm="$s" 2>&1)
  check "cloudops:app:delete $s succeeds" grep -q "Application $s deleted" <<<"$OUT"
  check "$s: no Linux user or group" absent_user "co-$s"
  check "$s: no directory, pool, socket, site or registry record" bash -c "[[ ! -e $APPS/$s && ! -e /etc/cloudops/php/8.3/pool.d/$s.conf && ! -e /run/cloudops/php/8.3/$s.sock && ! -e /etc/cloudops/nginx/sites/$s.conf && ! -e /var/lib/cloudops/apps/$s.json ]]"
  check "$s: www-data is no longer in its group" bash -c "! id -nG www-data | tr ' ' '\n' | grep -qx co-$s"
  check "$s: the panel row is gone" test "$(panel_rows "$s")" = 0
  check "$s: its hostname is no longer served by CloudOps" bash -c "! curl -s --max-time 5 -H 'Host: $s.cloudops.internal' http://127.0.0.1/ | grep -q 'application $s'"
done
if compgen -G '/etc/cloudops/php/8.3/pool.d/*.conf' >/dev/null; then
  check "other applications' pools remain: the CloudOps PHP master keeps running" systemctl is-active --quiet cloudops-php8.3-fpm.service
else
  check "with no pool left, the CloudOps PHP master is stopped" bash -c '! systemctl is-active --quiet cloudops-php8.3-fpm.service'
fi
check "nginx -t passes" nginx -t -q

echo "== Ownership =="
check "/etc/nginx unchanged apart from the bridge include" test "$(nginx_hash)" = "$NGINX_BEFORE"
check "firewall unchanged" test "$(nft -s list ruleset 2>/dev/null)" = "$FW_BEFORE"

echo
echo "M2 integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
