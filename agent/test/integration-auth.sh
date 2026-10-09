#!/usr/bin/env bash
# =============================================================================================
# CloudOps - panel sign-in and UI test (Phase 8, the part that does not need a hostname)
# =============================================================================================
# Run as root on the CloudOps server. Signs in to http://127.0.0.1:8090 like a browser (cookie
# jar, CSRF token, password, TOTP), uses the UI against the real agent, then removes the
# temporary account it created. Needs the application test-laravel.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

PANEL=http://127.0.0.1:8090
SLUG=test-laravel
EMAIL="it-owner-$(date +%s)@cloudops.internal"
PASSWORD="it-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
SECRET=$(python3 -c 'import base64,os; print(base64.b32encode(os.urandom(20)).decode())')
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

WORK=$(mktemp -d)
JAR=$WORK/jar
artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel IT_EMAIL="$EMAIL" IT_PASS="$PASSWORD" IT_SECRET="$SECRET" /usr/bin/php8.3 artisan "$@"); }
sql() { mysql --protocol=socket -uroot -N -B cloudops_panel -e "$1"; }
totp() { python3 - "$SECRET" <<'EOF'
import base64, hashlib, hmac, struct, sys, time
key = base64.b32decode(sys.argv[1]); step = int(time.time()) // 30
h = hmac.new(key, struct.pack(">Q", step), hashlib.sha1).digest(); o = h[19] & 15
print("%06d" % ((struct.unpack(">I", h[o:o + 4])[0] & 0x7fffffff) % 1000000))
EOF
}
# get PATH -> status; body in $WORK/body, headers in $WORK/headers
get() { curl -s -b "$JAR" -c "$JAR" -D "$WORK/headers" -o "$WORK/body" -w '%{http_code}' --max-time 15 "$PANEL$1"; }
# post PATH field=value... -> status (CSRF token from the last page unless NO_TOKEN=1)
post() {
  local path=$1; shift
  local args=()
  [[ ${NO_TOKEN:-0} == 1 ]] || args+=(--data-urlencode "_token=$(token)")
  for f in "$@"; do args+=(--data-urlencode "$f"); done
  curl -s -b "$JAR" -c "$JAR" -D "$WORK/headers" -o "$WORK/body" -w '%{http_code}' --max-time 30 -X POST "${args[@]}" "$PANEL$path"
}
token() { sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$WORK/body" | head -n1; }
location() { tr -d '\r' <"$WORK/headers" | sed -n 's/^[Ll]ocation: //p'; }
header() { tr -d '\r' <"$WORK/headers" | grep -i "^$1:" | head -n1; }
cleanup() {
  sql "DELETE FROM sessions WHERE user_id IN (SELECT id FROM users WHERE email='$EMAIL'); DELETE FROM users WHERE email='$EMAIL';" 2>/dev/null
  rm -rf "$WORK"
}
trap cleanup EXIT

# The temporary account, exactly as cloudops:owner:create stores it (encrypted secret, hashes): the
# server's administrator and the owner of the first hosting account (M10).
artisan tinker --execute='$u = App\Models\User::query()->create(["name" => "integration test", "email" => getenv("IT_EMAIL"), "password" => Illuminate\Support\Facades\Hash::make(getenv("IT_PASS")), "two_factor_secret" => getenv("IT_SECRET"), "two_factor_recovery_codes" => [], "two_factor_confirmed_at" => now(), "is_admin" => true]); App\Models\HostingAccount::main()->users()->attach($u->id, ["role" => "owner"]);' >/dev/null

echo "== Guests =="
check "/ redirects to /login" bash -c "[[ \$(curl -s -o /dev/null -w '%{redirect_url}' $PANEL/) == $PANEL/login ]]"
check "GET /login -> 200" test "$(get /login)" = 200
check "strict Content-Security-Policy (no script at all)" grep -q "default-src 'none'" <<<"$(header Content-Security-Policy)"
check "the session cookie is HttpOnly and SameSite=Strict" bash -c "grep -i 'set-cookie: cloudops-session' '$WORK/headers' | grep -qi 'httponly' && grep -i 'set-cookie: cloudops-session' '$WORK/headers' | grep -qi 'samesite=strict'"
check "a POST without the CSRF token -> 419" test "$(NO_TOKEN=1 post /login "email=$EMAIL" "password=$PASSWORD")" = 419

echo "== Password step =="
get /login >/dev/null
post /login "email=$EMAIL" "password=wrong-password-for-the-test" >/dev/null
check "a wrong password is sent back to /login" test "$(location)" = "$PANEL/login"
get /login >/dev/null
check "  ... with the generic message" grep -q 'These credentials do not match.' "$WORK/body"
post /login "email=nobody-$RANDOM@cloudops.internal" "password=$PASSWORD" >/dev/null
get /login >/dev/null
check "an unknown account gets the same message" grep -q 'These credentials do not match.' "$WORK/body"
check "the two-factor page needs the password step first" bash -c "[[ \$(curl -s -b '$JAR' -o /dev/null -w '%{redirect_url}' $PANEL/login/two-factor) == $PANEL/login ]]"
cp "$JAR" "$WORK/jar.before-login"
check "the right password -> the two-factor step" test "$(post /login "email=$EMAIL" "password=$PASSWORD")" = 302
check "  ... redirected to /login/two-factor" test "$(location)" = "$PANEL/login/two-factor"
check "still not signed in" bash -c "[[ \$(curl -s -b '$JAR' -o /dev/null -w '%{redirect_url}' $PANEL/) == $PANEL/login ]]"

echo "== Second factor =="
get /login/two-factor >/dev/null
post /login/two-factor "code=000000" >/dev/null
get /login/two-factor >/dev/null
check "a wrong code is refused" grep -q 'That code is not valid.' "$WORK/body"
CODE=$(totp)
check "the current TOTP code signs in" test "$(post /login/two-factor "code=$CODE")" = 302
check "  ... to the dashboard" grep -Eqx "$PANEL/?" <<<"$(location)"
check "the dashboard shows the live agent" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/dash' -w '%{http_code}' $PANEL/) == 200 ]] && grep -Eq 'Agent [0-9]+\.[0-9]+\.[0-9]+' '$WORK/dash' && grep -q 'ready' '$WORK/dash'"
check "the session from before sign-in is not signed in (no fixation)" bash -c "[[ \$(curl -s -b '$WORK/jar.before-login' -o /dev/null -w '%{redirect_url}' $PANEL/) == $PANEL/login ]]"

echo "== The UI against the real agent =="
check "applications page lists $SLUG" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/apps' -w '%{http_code}' $PANEL/applications) == 200 ]] && grep -q '$SLUG' '$WORK/apps'"
check "$SLUG overview shows its deploy key and the actions" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/show' -w '%{http_code}' $PANEL/applications/$SLUG) == 200 ]] && grep -q 'ssh-ed25519' '$WORK/show' && grep -q 'Deploy now' '$WORK/show' && grep -q 'Connection details' '$WORK/show'"
# Older releases exist once a suite has deployed twice (m3 runs first in a full run).
if (($(find /srv/cloudops/apps/$SLUG/releases -mindepth 1 -maxdepth 1 -type d -name '2*' | wc -l) > 1)); then
  check "$SLUG deployments page lists the retained releases with rollback" bash -c "curl -s -b '$JAR' $PANEL/applications/$SLUG/deployments | grep -q 'Roll back to this release'"
else
  check "$SLUG deployments page answers (no older release to roll back to yet)" bash -c "[[ \$(curl -s -b '$JAR' -o /dev/null -w '%{http_code}' $PANEL/applications/$SLUG/deployments) == 200 ]]"
fi
check "$SLUG domains page gives the A record for this server" bash -c "curl -s -b '$JAR' $PANEL/applications/$SLUG/domains | grep -q '51.170.131.166'"
# A secret that is not set yet (no deployment, no database) is simply not checked: an empty
# value would match any page.
absent() { local v; v=$(sed -n "s/^$1=//p" "/srv/cloudops/apps/$SLUG/shared/.env" 2>/dev/null); [[ -z $v ]] || ! grep -qF -- "$v" "$WORK/env"; }
curl -s -b "$JAR" "$PANEL/applications/$SLUG/environment" >"$WORK/env"
masked=no
if { [[ ! -f /srv/cloudops/apps/$SLUG/shared/.env ]] || grep -q 'APP_KEY=\*\*\*' "$WORK/env"; } && absent APP_KEY && absent DB_PASSWORD; then masked=yes; fi
check "$SLUG environment page is masked (no APP_KEY or DB password value)" test "$masked" = yes
for tab in database workers logs backups settings; do
  check "$SLUG $tab page answers" bash -c "[[ \$(curl -s -b '$JAR' -o /dev/null -w '%{http_code}' $PANEL/applications/$SLUG/$tab) == 200 ]]"
done
check "the dashboard shows the server's capacity" bash -c "curl -s -b '$JAR' $PANEL/ | grep -q 'Server resources'"
check "the webhook secret is not on the page" bash -c "! grep -qF -- \"\$(cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel /usr/bin/php8.3 artisan cloudops:app:webhook $SLUG | sed -n 's/^Secret: //p')\" '$WORK/show'"
get "/applications/$SLUG" >/dev/null
check "Deploy now -> queued (302 to the deployment)" test "$(post "/applications/$SLUG/deployments")" = 302
DID=$(location | sed -n 's|.*/deployments/\([0-9]*\)$|\1|p')
for _ in $(seq 1 150); do
  st=$(sql "SELECT status FROM deployments WHERE id=${DID:-0}")
  [[ $st == successful || $st == failed || $st == rolled_back ]] && break
  sleep 2
done
check "the deployment from the UI succeeded" test "$(sql "SELECT status FROM deployments WHERE id=${DID:-0}")" = successful
check "its page shows the steps and the masked log" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/dep' -w '%{http_code}' $PANEL/deployments/$DID) == 200 ]] && grep -q 'Check the live website' '$WORK/dep' && grep -q 'are masked' '$WORK/dep'"
get "/applications/$SLUG" >/dev/null
post "/applications/$SLUG" "_method=DELETE" "confirm=wrong-name" >/dev/null
check "deleting with a wrong name is refused" test "$(location)" = "$PANEL/applications/$SLUG"
check "  ... and deletes nothing" test -d "/srv/cloudops/apps/$SLUG"

echo "== Logs, backups and health (Phase 11) =="
check "the logs page shows the Nginx access log, masked by the agent" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/logs' -w '%{http_code}' '$PANEL/applications/$SLUG/logs?source=nginx-access') == 200 ]] && grep -q 'are hidden' '$WORK/logs' && grep -q 'GET /' '$WORK/logs'"
get "/applications/$SLUG" >/dev/null
RUNS0=$(sql "SELECT COUNT(*) FROM backup_runs")
check "Back up now -> queued" test "$(post "/applications/$SLUG/backups")" = 302
for _ in $(seq 1 120); do
  st=$(sql "SELECT status FROM backup_runs ORDER BY id DESC LIMIT 1")
  [[ $st == successful || $st == failed ]] && break
  sleep 2
done
check "the queued backup succeeded" test "$(sql "SELECT status FROM backup_runs ORDER BY id DESC LIMIT 1")" = successful
check "  ... one run was recorded" test "$(sql "SELECT COUNT(*) FROM backup_runs")" = $((RUNS0 + 1))
BID=$(sql "SELECT backup_id FROM backup_runs ORDER BY id DESC LIMIT 1")
check "the backups page lists the new backup" bash -c "curl -s -b '$JAR' '$PANEL/applications/$SLUG/backups' | grep -q '$BID'"
check "the panel scheduler timer is active" systemctl is-active --quiet cloudops-panel-scheduler.timer
HC0=$(sql "SELECT COUNT(*) FROM health_checks")
for _ in $(seq 1 75); do
  [[ $(sql "SELECT COUNT(*) FROM health_checks") -gt $HC0 ]] && break
  sleep 5
done
check "the scheduler ran the health checks by itself (within 6 minutes)" test "$(sql "SELECT COUNT(*) FROM health_checks")" -gt "$HC0"
check "  ... and $SLUG is healthy" test "$(sql "SELECT h.healthy FROM health_checks h JOIN applications a ON a.id=h.application_id WHERE a.slug='$SLUG' ORDER BY h.id DESC LIMIT 1")" = 1
check "the dashboard shows the health" bash -c "curl -s -b '$JAR' '$PANEL/' | grep -q 'Healthy'"

echo "== Hosting platform pages (M4, M9, M10) =="
check "Domains & SSL lists abdocloud.com" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/domains' -w '%{http_code}' $PANEL/domains) == 200 ]] && grep -q 'abdocloud.com' '$WORK/domains'"
check "abdocloud.com: on Cloudflare and secured (live checks)" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/domain' -w '%{http_code}' $PANEL/domains/abdocloud.com) == 200 ]] && grep -q 'uses Cloudflare' '$WORK/domain' && grep -q 'renews by itself' '$WORK/domain'"
check "  ... the domain is recorded as on Cloudflare with HTTPS active" test "$(sql "SELECT CONCAT(nameserver_status, '/', ssl_status) FROM domains WHERE name='abdocloud.com'")" = cloudflare/active
check "  ... the page carries no credential" bash -c "! grep -qi 'bearer' '$WORK/domain'"
check "the audit log shows this sign-in in plain words" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/audit' -w '%{http_code}' $PANEL/activity/log) == 200 ]] && grep -q 'Signed in' '$WORK/audit'"
check "Settings → Backup storage answers, and shows no credential" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/storage' -w '%{http_code}' $PANEL/settings/backup-storage) == 200 ]] && grep -q 'Cloudflare R2' '$WORK/storage' && ! grep -Eq 'AGE-SECRET-KEY-1[0-9A-Z]{50}' '$WORK/storage'"
check "the Accounts page shows the first hosting account" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/accounts' -w '%{http_code}' $PANEL/accounts) == 200 ]] && grep -q 'Main' '$WORK/accounts'"
check "$SLUG belongs to the first hosting account" test "$(sql "SELECT h.name FROM applications a JOIN hosting_accounts h ON h.id=a.hosting_account_id WHERE a.slug='$SLUG'")" = Main

echo "== Sign-out and replay =="
get / >/dev/null
check "sign-out -> /login" test "$(post /logout)" = 302
check "the old session no longer works" bash -c "[[ \$(curl -s -b '$JAR' -o /dev/null -w '%{redirect_url}' $PANEL/) == $PANEL/login ]]"
get /login >/dev/null
post /login "email=$EMAIL" "password=$PASSWORD" >/dev/null
get /login/two-factor >/dev/null
post /login/two-factor "code=$CODE" >/dev/null
get /login/two-factor >/dev/null
check "the same TOTP code cannot be used twice" grep -q 'That code is not valid.' "$WORK/body"
check "sign-ins and failures are in the panel audit" test "$(sql "SELECT COUNT(DISTINCT outcome) FROM audit_events WHERE operation='panel.login' AND outcome IN ('ok','invalid_credentials','invalid_2fa')")" = 3

echo "== Secrets =="
check "the TOTP secret is stored encrypted" bash -c "! mysql --protocol=socket -uroot -N -B cloudops_panel -e \"SELECT two_factor_secret FROM users WHERE email='$EMAIL'\" | grep -qF '$SECRET'"
check "the password and the secret are in no log" bash -c "! grep -rqF -e '$PASSWORD' -e '$SECRET' /srv/cloudops/panel/shared/storage/logs/ /var/log/cloudops/"

echo
echo "Auth integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
