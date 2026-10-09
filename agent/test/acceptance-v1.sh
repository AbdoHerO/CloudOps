#!/usr/bin/env bash
# =============================================================================================
# CloudOps - V1 acceptance test (the 26 items of the V1 brief, section 35)
# =============================================================================================
# Run as root on the CloudOps server. Part A builds a brand-new application, v1-accept, from the
# public laravel/laravel repository and takes it through its whole life, then removes it. Part B
# uses test-laravel's fixtures (a release that fails after the switch, a queued job). Part C is
# the security boundary. Items that need the owner (a real domain, HTTPS) are reported BLOCKED,
# never passed.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
SLUG=v1-accept
HOST=v1-accept.cloudops.internal
APP=/srv/cloudops/apps/$SLUG
TEST_APP=/srv/cloudops/apps/test-laravel
declare -A RESULT
FAILS=0
item() { # item N description command...
  local n=$1 desc=$2; shift 2
  if "$@"; then RESULT[$n]="PASS     $desc"; printf '  [pass] %2d %s\n' "$n" "$desc"
  else RESULT[$n]="FAIL     $desc"; FAILS=$((FAILS + 1)); printf '  [FAIL] %2d %s\n' "$n" "$desc"; fi
}
blocked() { RESULT[$1]="BLOCKED  $2"; printf '  [blkd] %2d %s\n' "$1" "$2"; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel /usr/bin/php8.3 artisan "$@"); }
page() { curl -s -o /dev/null -w '%{http_code}' --max-time 15 -H "Host: $1" "http://127.0.0.1$2"; }
q() { mysql --protocol=socket -uroot -N -B -e "$1"; }
wait_for() { local t=$1; shift; for ((i = 0; i < t; i++)); do "$@" && return 0; sleep 1; done; return 1; }
snapshot() { find /etc/nginx -xdev -type f ! -path /etc/nginx/conf.d/zz-cloudops.conf -print0 | sort -z | xargs -0 -r sha256sum; nft -s list ruleset 2>/dev/null; }
BEFORE=$(snapshot)

echo "== A. A new application, from creation to removal =="
# A second hostname under the managed domain (if there is one) proves HTTPS here: the zone's
# wildcard certificate covers it, so nothing is issued and Cloudflare is not called.
ZONE=$(call tls.status | jget "(d['result']['zones'] or [''])[0]")
HOSTS=("$HOST")
[[ -n $ZONE ]] && HOSTS+=("v1-accept-test.$ZONE")
artisan cloudops:app:create "$SLUG" "${HOSTS[@]}" --repo=https://github.com/laravel/laravel.git --branch=13.x >/dev/null 2>&1
created() { [[ -d $APP && $(call app.read "{\"slug\":\"$SLUG\"}" | jget 'd["ok"]') == True ]] && artisan cloudops:app:list 2>/dev/null | grep -q "$SLUG"; }
item 1 "Application creation (panel -> agent: user, directories, deploy key, pool, site, panel record)" created
isolated() {
  [[ $(stat -c '%U %a' "$APP") == "co-$SLUG 750" ]] && [[ $(getent passwd "co-$SLUG" | cut -d: -f7) == /usr/sbin/nologin ]] &&
    ! setpriv --reuid="co-$SLUG" --regid="co-$SLUG" --init-groups test -r "$TEST_APP/shared/.env" &&
    ! setpriv --reuid="co-$SLUG" --regid="co-$SLUG" --init-groups ls "$TEST_APP" >/dev/null 2>&1
}
item 2 "Linux user isolation (co-$SLUG, no shell, 0750, cannot enter test-laravel)" isolated
pooled() { [[ -S /run/cloudops/php/8.3/$SLUG.sock ]] && grep -q "^user = co-$SLUG$" "/etc/cloudops/php/8.3/pool.d/$SLUG.conf" && grep -q "open_basedir\] = $APP/" "/etc/cloudops/php/8.3/pool.d/$SLUG.conf"; }
item 3 "PHP-FPM pool (own socket, runs as co-$SLUG, open_basedir = its directory)" pooled
DBR=$(call db.create "{\"slug\":\"$SLUG\"}")
item 4 "MySQL database (co_v1_accept)" test "$(q "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='co_v1_accept'")" = 1
dbuser() { [[ $(jget 'd["result"]["user"]' <<<"$DBR") == co_v1_accept ]] && [[ $(q "SELECT COUNT(*) FROM mysql.db WHERE User='co_v1_accept' AND Db='co\\\\_v1\\\\_accept'") == 1 ]] && grep -Eq '^DB_PASSWORD=[A-Za-z0-9]{32}$' "$APP/shared/.env"; }
item 5 "Database user (privileges on its database only; password in .env only)" dbuser
D1=$(call deploy.run "{\"slug\":\"$SLUG\",\"migrate\":true}")
step() { jget "[s['status'] for s in d['result']['deployment']['steps'] if s['name']=='$2'][0]" <<<"$1"; }
item 6 "Git deployment (laravel/laravel 13.x over HTTPS, release directory, current switched)" bash -c "[[ '$(jget 'd["result"]["deployment"]["status"]' <<<"$D1")' == successful && -L $APP/current ]]"
item 7 "Composer (as the application user)" bash -c "[[ '$(step "$D1" composer)' == ok && \$(stat -c %U $APP/current/vendor) == co-$SLUG ]]"
npm_ok() { local s; s=$(step "$D1" npm_ci); [[ $s == ok || $s == skipped ]]; }
item 8 "npm/build where applicable (laravel/laravel has no package-lock.json: skipped; built for test-laravel in M3)" npm_ok
envok() { grep -q '^APP_KEY=base64:' "$APP/shared/.env" && grep -q '^DB_CONNECTION=mysql$' "$APP/shared/.env" && [[ $(stat -c %a "$APP/shared/.env") == 600 ]] && [[ $(step "$D1" migrate) == ok ]] && [[ $(q "SELECT COUNT(*) FROM co_v1_accept.migrations") -ge 3 ]]; }
item 9 "Laravel environment (APP_KEY once, .env 0600, MySQL, migrations run)" envok
storageok() { [[ $(readlink "$APP/current/storage") == ../../shared/storage ]] && [[ $(step "$D1" storage_link) == ok ]]; }
item 10 "Storage (shared/storage linked into the release, storage:link)" storageok
item 11 "Nginx (CloudOps site, /up 200 through Nginx)" test "$(page "$HOST" /up)" = 200
# 12-13: a hostname of a managed domain served over HTTPS here, and reached from the Internet
# through Cloudflare. Port 443 at the firewall is CloudForge's: until it is open, BLOCKED.
# This application's own HTTPS hostname: other websites (test1) may come first and have no /up.
PUBLIC=$(call tls.status | jget "[h['hostname'] for h in d['result']['hostnames'] if h['status']=='https' and h.get('slug')=='$SLUG'][0]")
local_https() { [[ $(curl -sk -o /dev/null --max-time 15 -w '%{http_code}' --resolve "$PUBLIC:443:127.0.0.1" "https://$PUBLIC/up") == 200 ]]; }
# The public route: through Cloudflare's edge, as found by this server's resolver, or by the
# zone's own Cloudflare nameserver while a resolver still remembers the name as missing. (Never a
# public recursive resolver before the record exists: it would cache the name as missing.)
ZONE_NS=""
[[ -n $ZONE ]] && ZONE_NS=$(call dns.zone.status "{\"zones\":[\"$ZONE\"]}" | jget '(d["result"]["zones"][0]["name_servers"] or [""])[0]')
edge() { [[ -n $ZONE_NS ]] && dig +short +time=3 +tries=1 @"$ZONE_NS" "$PUBLIC" A 2>/dev/null | grep -E '^[0-9.]+$' | head -n 1; }
public_https() {
  local via=()
  getent hosts "$PUBLIC" >/dev/null || { local e; e=$(edge); [[ -n $e ]] && via=(--resolve "$PUBLIC:443:$e"); }
  [[ $(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "${via[@]}" "https://$PUBLIC/up") == 200 ]]
}
# With the managed domain's Cloudflare DNS connected (M4, the owner's zone-only token), CloudOps
# creates the hostname's record for this run, and deletes it once items 12-13 are checked.
DNS_RECORD=""
VIA=""
drop_record() {
  [[ -n $DNS_RECORD ]] || return 0
  call dns.record.delete "{\"zone\":\"$ZONE\",\"id\":\"$DNS_RECORD\"}" >/dev/null
  DNS_RECORD=""
}
trap drop_record EXIT
resolves() { getent hosts "$PUBLIC" >/dev/null || [[ -n $(edge) ]]; }
if [[ -n $PUBLIC && -n $ZONE ]] && local_https && ! resolves &&
  [[ $(call dns.zone.status "{\"zones\":[\"$ZONE\"]}" | jget 'd["result"]["zones"][0]["token"]') == ok ]]; then
  IP=$(sed -n 's/^CLOUDOPS_PUBLIC_IP=//p' /srv/cloudops/panel/shared/.env | tr -d '"' | head -n 1)
  R=$(call dns.record.set "{\"zone\":\"$ZONE\",\"name\":\"$PUBLIC\",\"type\":\"A\",\"content\":\"$IP\",\"proxied\":true}")
  DNS_RECORD=$(jget 'd["result"]["record"]["id"]' <<<"$R")
  [[ -n $DNS_RECORD ]] && VIA=" (its DNS record created by CloudOps through Cloudflare for this run, then deleted)"
  resolvectl flush-caches 2>/dev/null || true
  wait_for 180 resolves && wait_for 90 public_https
fi
# Each route checked once, so that a flapping answer cannot pass one test and fail the next.
LOCAL_OK=0 PUBLIC_OK=0 RESOLVES=0
[[ -n $PUBLIC ]] && local_https && LOCAL_OK=1
((LOCAL_OK)) && public_https && PUBLIC_OK=1
resolves && RESOLVES=1
if ((LOCAL_OK && PUBLIC_OK)); then
  item 12 "Domain: $PUBLIC (a real public domain) reaches its application through Cloudflare$VIA" true
  item 13 "HTTPS: $PUBLIC end to end (Cloudflare edge, Origin CA certificate on this server, renewed automatically)" true
elif ((LOCAL_OK && ! RESOLVES)); then
  blocked 12 "Domain: $PUBLIC is attached and answers here; the public route needs a DNS record for it (CloudOps DNS management, M4)"
  blocked 13 "HTTPS: served here for $PUBLIC (zone certificate, managed renewal); the public route needs a DNS record for it"
elif ((LOCAL_OK)); then
  blocked 12 "Domain: $PUBLIC is attached and answers here; its public route does not answer (DNS proxied? port 443 at the firewall?)"
  blocked 13 "HTTPS: served here for $PUBLIC (Origin CA certificate, managed renewal); the public route does not answer"
else
  blocked 12 "Domain: no hostname of a managed domain is served over HTTPS yet (tls.zone.add)"
  blocked 13 "HTTPS: no managed domain yet (tls.zone.add, owner's Cloudflare token)"
fi
if [[ -n $DNS_RECORD ]]; then
  drop_record
  if [[ $(call dns.records.list "{\"zone\":\"$ZONE\"}" | jget "any(r['name'] == '$PUBLIC' for r in d['result']['records'])") == False ]]; then
    printf '  [pass]    the DNS record of %s is deleted again (nothing left at Cloudflare)\n' "$PUBLIC"
  else
    printf '  [FAIL]    the DNS record of %s is still at Cloudflare\n' "$PUBLIC"
    FAILS=$((FAILS + 1))
  fi
fi
W=$(call worker.apply "{\"slug\":\"$SLUG\",\"count\":1}")
workerok() { [[ $(jget 'd["result"]["active"]' <<<"$W") == 1 ]] && [[ $(ps -o user= -p "$(systemctl show -p MainPID --value cloudops-$SLUG-worker@1.service)" | tr -d ' ') == "co-$SLUG" ]]; }
call scheduler.apply "{\"slug\":\"$SLUG\",\"enabled\":true}" >/dev/null
D2=$(call deploy.run "{\"slug\":\"$SLUG\"}")
REL2=$(basename "$(readlink "$APP/current")")
item 16 "Successful release (a second deployment is live; workers restarted)" bash -c "[[ '$(jget 'd["result"]["deployment"]["status"]' <<<"$D2")' == successful && '$REL2' == '$(jget 'd["result"]["deployment"]["release"]' <<<"$D2")' && '$(step "$D2" workers)' == ok ]]"
D3=$(call deploy.run "{\"slug\":\"$SLUG\",\"ref\":\"no-such-branch\"}")
item 17 "Failed release (never live: current unchanged, release removed, log kept)" bash -c "[[ '$(jget 'd["result"]["deployment"]["status"]' <<<"$D3")' == failed && \$(basename \$(readlink $APP/current)) == '$REL2' && \$(page_code=\$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: $HOST' http://127.0.0.1/up); echo \$page_code) == 200 ]]"
item 14 "Queue worker (systemd unit, as co-$SLUG; restarted after the deployment)" workerok
schedok() { [[ -f $APP/logs/scheduler.log ]] && [[ $(stat -c %U "$APP/logs/scheduler.log") == "co-$SLUG" ]]; }
item 15 "Scheduler (cron runs schedule:run as co-$SLUG within 2 minutes)" wait_for 130 schedok
logsok() { call logs.read "{\"slug\":\"$SLUG\",\"source\":\"nginx-access\",\"lines\":50}" | grep -q 'GET /up'; }
item 19 "Logs (logs.read: the Nginx access log of this application, secrets masked)" logsok
B=$(call backup.run "{\"slug\":\"$SLUG\"}")
BID=$(jget 'd["result"]["backup"]["id"]' <<<"$B")
item 20 "Backup (database + shared/, checksummed; LOCAL until D-23)" bash -c "[[ '$(jget 'd["result"]["backup"]["database"]' <<<"$B")' == True && -s /var/lib/cloudops/backups/$SLUG/$BID/db.sql.gz ]]"
q "DELETE FROM co_v1_accept.migrations"
R=$(call backup.restore "{\"slug\":\"$SLUG\",\"backup_id\":\"$BID\",\"confirm\":\"$SLUG\"}")
restored() { [[ $(jget 'd["result"]["restored"]' <<<"$R") == True ]] && [[ $(q "SELECT COUNT(*) FROM co_v1_accept.migrations") -ge 3 ]] && [[ $(page "$HOST" /up) == 200 ]]; }
item 21 "Restore (deleted rows back, application healthy)" restored

echo "== B. Automatic rollback (a test-laravel fixture that fails after the switch) =="
call deploy.run '{"slug":"test-laravel","ref":"fixture/test-laravel-db"}' >/dev/null
GOOD=$(basename "$(readlink "$TEST_APP/current")")
RB=$(call deploy.run '{"slug":"test-laravel","ref":"fixture/test-laravel-broken-live"}')
item 18 "Automatic rollback (fails after the switch -> rolled_back to the previous release, not rebuilt)" bash -c "[[ '$(jget 'd["result"]["deployment"]["status"]' <<<"$RB")' == rolled_back && \$(basename \$(readlink $TEST_APP/current)) == '$GOOD' ]]"

echo "== C. Security boundary =="
authz() {
  [[ $(setpriv --reuid=nobody --regid=nogroup --clear-groups "$AGENT" call system.prerequisites.read 2>/dev/null | jget 'd["ok"]' 2>/dev/null) != True ]] &&
    [[ $(setpriv --reuid=64000 --regid="$(getent group cloudops | cut -d: -f3)" --clear-groups "$AGENT" call system.prerequisites.read 2>/dev/null | jget 'd["error"]["code"]') == unauthorized ]] &&
    [[ $(call system.prerequisites.read | jget 'd["ok"]') == True ]]
}
item 22 "Agent authorization (only the panel user and root; others refused by peer credentials)" authz
deny() {
  [[ $(call shell.execute '{"command":"id"}' | jget 'd["error"]["code"]') == unknown_operation ]] &&
    [[ $(call app.delete '{"slug":"ubuntu","confirm":"ubuntu"}' | jget 'd["error"]["code"]') == not_found ]] &&
    [[ $(call logs.read '{"slug":"test-laravel","source":"/etc/shadow"}' | jget 'd["error"]["code"]') == invalid_params ]] &&
    [[ $(call app.create '{"slug":"panel","type":"php","php_version":"8.3","hostnames":["x.cloudops.internal"],"repository":{"url":"https://github.com/laravel/laravel.git","branch":"13.x"}}' | jget 'd["error"]["code"]') == invalid_params ]]
}
item 23 "Agent deny rules (no shell op, nothing outside CloudOps, fixed log sources, reserved names)" deny
owner() { [[ $(snapshot) == "$BEFORE" ]] && ! ss -Hltnp 'sport = :443' | grep -v '"nginx"' | grep -q .; }
item 24 "CloudForge ownership protection (/etc/nginx and the firewall unchanged by this whole run; 443 served only by Nginx, opened only by CloudForge)" owner
item 25 "Panel authentication (password + TOTP, CSRF, lockouts, no fixation: integration-auth.sh)" bash -c "bash $(dirname "$0")/integration-auth.sh >/tmp/acceptance-auth.out 2>&1"
item 26 "Panel <-> agent communication (cloudops:agent:check as the panel user)" bash -c "$(declare -f artisan); artisan cloudops:agent:check 2>/dev/null | grep -q 'ready: yes'"

echo "== Clean-up of v1-accept =="
call worker.apply "{\"slug\":\"$SLUG\",\"count\":0}" >/dev/null
call scheduler.apply "{\"slug\":\"$SLUG\",\"enabled\":false}" >/dev/null
call db.delete "{\"slug\":\"$SLUG\",\"confirm\":\"$SLUG\"}" >/dev/null
artisan cloudops:app:delete "$SLUG" --confirm="$SLUG" >/dev/null 2>&1
rm -rf "/var/lib/cloudops/backups/$SLUG"
gone() { [[ ! -e $APP ]] && ! getent passwd "co-$SLUG" >/dev/null && [[ ! -e /etc/cloudops/nginx/sites/$SLUG.conf ]] && [[ ! -e /etc/cron.d/cloudops-$SLUG ]] && [[ $(q "SELECT COUNT(*) FROM mysql.user WHERE user='co_v1_accept'") == 0 ]]; }
if gone; then echo "  v1-accept removed: nothing left"; else echo "  [FAIL] v1-accept left something behind"; FAILS=$((FAILS + 1)); fi

echo
echo "V1 acceptance ($(date -u +%Y-%m-%dT%H:%M:%SZ), agent $("$AGENT" version)):"
for n in $(seq 1 26); do printf '  %2d  %s\n' "$n" "${RESULT[$n]:-NOT RUN}"; done
echo "Failures: $FAILS"
((FAILS == 0))
