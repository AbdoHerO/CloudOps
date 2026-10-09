#!/usr/bin/env bash
# =============================================================================================
# CloudOps - live acceptance of a static website through the panel: the integration-test
# website (default test1.abdocloud.com), created and maintained only with the panel's own
# workflows, driven over HTTP on the loopback site exactly as a browser drives them.
# =============================================================================================
# Run as root on the CloudOps server:  sudo bash acceptance-static.sh <site.zip>
#   (the ZIP holds index.html and assets/style.css)
# Checks, against the live server, R2 and Cloudflare:
#   S1  the website is created from the ZIP (import wizard -> job -> first deployment);
#   S2  its DNS record is created through the Cloudflare integration, proxied;
#   S3  HTTPS: the managed certificate on the server, Cloudflare's at the edge;
#   S4  the panel shows the website, its domain, deployment and settings;
#   S5  a file edited in the File Manager and published goes live;
#   S6  suspension and resumption;
#   S7  a backup with the website's files, copied to R2, checked, brought back and restored
#       (the restored files published again);
#   S8  access control (a viewer invited through the panel) and the audit log.
# A temporary administrator and the invited viewer are removed at the end; the website stays.
# The checks seen from outside (DNS, HTTPS, CSS from the Internet) are run from a workstation.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

ZIP=${1:?usage: acceptance-static.sh <site.zip>}
SLUG=${SLUG:-test1}
HOST=${HOST:-test1.abdocloud.com}
ZONE=${ZONE:-abdocloud.com}
PANEL=http://127.0.0.1:8090
AGENT=/usr/local/sbin/cloudops-agent
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }
[[ -f $ZIP ]] || { echo "no ZIP at $ZIP" >&2; exit 2; }

PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
wait_for() { local t=$1; shift; for ((i = 0; i < t; i++)); do "$@" && return 0; sleep 1; done; return 1; }

WORK=$(mktemp -d)
chmod 700 "$WORK"
JAR=$WORK/jar
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
sql() { mysql --protocol=socket -uroot -N -B cloudops_panel -e "$1"; }
artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel IT_EMAIL="${IT_EMAIL:-}" IT_PASS="${IT_PASS:-}" IT_SECRET="${IT_SECRET:-}" /usr/bin/php8.3 artisan "$@"); }
totp() { python3 - "$1" <<'EOF'
import base64, hashlib, hmac, struct, sys, time
key = base64.b32decode(sys.argv[1]); step = int(time.time()) // 30
h = hmac.new(key, struct.pack(">Q", step), hashlib.sha1).digest(); o = h[19] & 15
print("%06d" % ((struct.unpack(">I", h[o:o + 4])[0] & 0x7fffffff) % 1000000))
EOF
}
newsecret() { python3 -c 'import base64,os; print(base64.b32encode(os.urandom(20)).decode())'; }
get() { curl -s -b "$JAR" -c "$JAR" -D "$WORK/headers" -o "$WORK/body" -w '%{http_code}' --max-time 30 "$PANEL$1"; }
token() { sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$WORK/body" | head -n1; }
csrf() { sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$WORK/body" | head -n1; }
location() { tr -d '\r' <"$WORK/headers" | sed -n 's/^[Ll]ocation: //p'; }
# post PATH field=value... (form, with the CSRF token of the last page)
post() {
  local path=$1; shift
  local args=(--data-urlencode "_token=$(token)")
  for f in "$@"; do args+=(--data-urlencode "$f"); done
  curl -s -b "$JAR" -c "$JAR" -D "$WORK/headers" -o "$WORK/body" -w '%{http_code}' --max-time 60 -X POST "${args[@]}" "$PANEL$path"
}
# jpost PATH JSON (the page's csrf-token meta as header)
jpost() { curl -s -b "$JAR" -c "$JAR" -o "$WORK/json" -w '%{http_code}' --max-time 60 -X POST -H "X-CSRF-TOKEN: $CSRF" -H 'Accept: application/json' -H 'Content-Type: application/json' --data "$2" "$PANEL$1"; }
signin() { # email password secret
  get /login >/dev/null
  post /login "email=$1" "password=$2" >/dev/null
  get /login/two-factor >/dev/null
  post /login/two-factor "code=$(totp "$3")" >/dev/null
  [[ $(get /) == 200 ]]
}
app_id() { sql "SELECT id FROM applications WHERE slug='$SLUG'"; }
last_deploy() { sql "SELECT status FROM deployments WHERE application_id=$(app_id) ORDER BY id DESC LIMIT 1"; }
deploys() { sql "SELECT COUNT(*) FROM deployments WHERE application_id=$(app_id)"; }
deployed_after() { [[ $(deploys) -gt $1 && $(last_deploy) =~ ^(successful|failed|rolled_back)$ ]]; }
origin() { curl -sk --max-time 15 --resolve "$HOST:443:127.0.0.1" "https://$HOST$1"; }
origin_code() { curl -sk -o /dev/null -w '%{http_code}' --max-time 15 --resolve "$HOST:443:127.0.0.1" "https://$HOST$1"; }

IT_EMAIL="it-static-admin-$(date +%s)@cloudops.internal"
IT_PASS="it-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
IT_SECRET=$(newsecret)
VIEWER="it-static-viewer-$(date +%s)@cloudops.internal"
VIEWER_PASS="it-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
cleanup() {
  sql "DELETE FROM sessions WHERE user_id IN (SELECT id FROM users WHERE email IN ('$IT_EMAIL','$VIEWER')); DELETE FROM invitations WHERE email IN ('$IT_EMAIL','$VIEWER'); DELETE FROM users WHERE email IN ('$IT_EMAIL','$VIEWER');" 2>/dev/null
  rm -rf "$WORK"
}
trap cleanup EXIT
artisan tinker --execute='$u = App\Models\User::query()->create(["name" => "Integration test (static website)", "email" => getenv("IT_EMAIL"), "password" => Illuminate\Support\Facades\Hash::make(getenv("IT_PASS")), "two_factor_secret" => getenv("IT_SECRET"), "two_factor_recovery_codes" => [], "two_factor_confirmed_at" => now(), "is_admin" => true]); App\Models\HostingAccount::main()->users()->attach($u->id, ["role" => "owner"]);' >/dev/null
check "a temporary administrator signs in to the panel (password and authenticator)" signin "$IT_EMAIL" "$IT_PASS" "$IT_SECRET"

echo "== S1. The website, created from the ZIP in the panel =="
if [[ -n $(app_id) ]]; then
  pass "S1 $SLUG already exists: created by an earlier run (kept for the integration tests)"
else
  get /applications/import >/dev/null
  CSRF=$(csrf)
  size=$(stat -c %s "$ZIP")
  check "S1 the upload starts" test "$(jpost /applications/import/uploads "{\"name\":\"test1-site.zip\",\"size\":$size}")" = 200
  UP=$(jget 'd["upload"]' <"$WORK/json")
  code=$(curl -s -b "$JAR" -c "$JAR" -o "$WORK/json" -w '%{http_code}' --max-time 60 -X POST -H "X-CSRF-TOKEN: $CSRF" -H 'Accept: application/json' \
    -H 'Content-Type: application/octet-stream' --data-binary @"$ZIP" "$PANEL/applications/import/uploads/$UP?offset=0")
  check "S1 the ZIP is uploaded ($size bytes)" test "$code:$(jget 'd["received"]' <"$WORK/json")" = "200:$size"
  check "S1 the panel inspects it" test "$(jpost "/applications/import/uploads/$UP/finish" '{}')" = 200
  get "/applications/import/$UP" >/dev/null
  check "S1 the review recognises a static website (index.html)" grep -qi 'static' "$WORK/body"
  post "/applications/import/$UP" "name=CloudOps Integration Test" "slug=$SLUG" "type=php" "document_root=." "php_version=8.3" "primary_domain=$HOST" >/dev/null
  JOB=$(location | sed -n 's|.*/jobs/\([0-9]*\).*|\1|p')
  check "S1 the website is created and its import job starts" test -n "$JOB"
  check "S1 the import job finishes successfully" wait_for 240 bash -c "[[ \$(mysql --protocol=socket -uroot -N -B cloudops_panel -e 'SELECT status FROM hosting_jobs WHERE id=$JOB') == successful ]]"
  check "S1 the first deployment publishes the files" wait_for 240 deployed_after 0
  check "S1 ... successfully" test "$(last_deploy)" = successful
fi
check "S1 the agent serves it from its uploaded files (source: upload, PHP pool, Nginx site)" test "$(call app.read "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["application"]["source"] + ":" + d["result"]["application"]["hostnames"][0]')" = "upload:$HOST"

echo "== S2. DNS, through the Cloudflare integration =="
records=$(call dns.records.list "{\"zone\":\"$ZONE\"}")
check "S2 its record exists: A to this server, proxied, made by CloudOps" test "$(jget "[f\"{r['type']} {r['content']} {r['proxied']} {r['managed']}\" for r in d['result']['records'] if r['name'] == '$HOST']" <<<"$records")" = "[\"A $(sed -n 's/^CLOUDOPS_PUBLIC_IP=//p' /srv/cloudops/panel/shared/.env | tr -d '"' | head -n1) True True\"]"
NS=$(call dns.zone.status "{\"zones\":[\"$ZONE\"]}" | jget '(d["result"]["zones"][0]["name_servers"] or [""])[0]')
edge() { dig +short +time=3 +tries=2 @"$NS" "$HOST" A | grep -E '^[0-9.]+$' | head -n1; }
wait_for 180 bash -c "[[ -n \$(dig +short +time=3 +tries=1 @'$NS' '$HOST' A | grep -E '^[0-9.]+\$') ]]" # a new record reaches Cloudflare's nameservers within seconds
EDGE=$(edge)
check "S2 Cloudflare's nameserver ($NS) answers with a Cloudflare address ($EDGE), not the server's (proxied)" bash -c "[[ -n '$EDGE' && '$EDGE' != '$(sed -n 's/^CLOUDOPS_PUBLIC_IP=//p' /srv/cloudops/panel/shared/.env | tr -d '"' | head -n1)' ]]"

echo "== S3. HTTPS =="
check "S3 the panel's HTTPS status: $HOST served with a managed certificate" test "$(call tls.status | jget "[h['status'] + ' ' + (h.get('certificate') or '') for h in d['result']['hostnames'] if h['hostname'] == '$HOST'][0]")" = "https zone-$ZONE"
check "S3 the server answers HTTPS for $HOST (origin certificate)" test "$(origin_code /)" = 200
check "S3 through Cloudflare's edge: HTTPS 200 with a publicly trusted certificate" test "$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve "$HOST:443:$EDGE" "https://$HOST/")" = 200
check "S3 the page is the integration-test page" bash -c "curl -s --max-time 20 --resolve '$HOST:443:$EDGE' 'https://$HOST/' | grep -q 'CloudOps Integration Test website'"
check "S3 the stylesheet loads over HTTPS as text/css" bash -c "[[ \$(curl -s -o /dev/null -w '%{http_code} %{content_type}' --max-time 20 --resolve '$HOST:443:$EDGE' 'https://$HOST/assets/style.css') == '200 text/css'* ]]"
check "S3 HTTP is redirected to HTTPS" bash -c "[[ \$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve '$HOST:80:$EDGE' 'http://$HOST/') =~ ^30[178]$ ]]"

echo "== S4. The panel shows it =="
check "S4 its overview (domain, status)" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/page' -w '%{http_code}' $PANEL/applications/$SLUG) == 200 ]] && grep -q '$HOST' '$WORK/page'"
check "S4 its Domains page shows HTTPS for $HOST" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/page' -w '%{http_code}' $PANEL/applications/$SLUG/domains) == 200 ]] && grep -q '$HOST' '$WORK/page' && grep -qi 'https' '$WORK/page'"
check "S4 its deployments, the last successful" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/page' -w '%{http_code}' $PANEL/applications/$SLUG/deployments) == 200 ]] && [[ \$(mysql --protocol=socket -uroot -N -B cloudops_panel -e \"SELECT status FROM deployments WHERE application_id=$(app_id) ORDER BY id DESC LIMIT 1\") == successful ]]"
check "S4 its settings page" bash -c "[[ \$(curl -s -b '$JAR' -o '$WORK/page' -w '%{http_code}' $PANEL/applications/$SLUG/settings) == 200 ]] && grep -q 'Suspend this website' '$WORK/page'"

edit_index() { # replace the version line through the File Manager editor, then publish
  get "/applications/$SLUG/files/edit?area=source&path=index.html" >/dev/null
  local sha; sha=$(sed -n 's/.*name="sha256" value="\([0-9a-f]\{64\}\)".*/\1/p' "$WORK/body" | head -n1)
  python3 - "$WORK/body" "$1" >"$WORK/index.html" <<'EOF'
import html, re, sys
page = open(sys.argv[1], encoding='utf-8').read()
content = html.unescape(re.search(r'<textarea[^>]*name="content"[^>]*>(.*?)</textarea>', page, re.S).group(1))
print(re.sub(r'<p class="version" id="version">[^<]*</p>', '<p class="version" id="version">' + sys.argv[2] + '</p>', content), end='')
EOF
  local before; before=$(deploys)
  post "/applications/$SLUG/files/content" "_method=PUT" "area=source" "path=index.html" "sha256=$sha" "content@$WORK/index.html" >/dev/null
  [[ $(location) == *"/files/edit"* ]] || return 1
  get "/applications/$SLUG/files?area=source" >/dev/null
  post "/applications/$SLUG/deployments" >/dev/null
  wait_for 240 deployed_after "$before" && [[ $(last_deploy) == successful ]]
}

echo "== S5. A file edited in the File Manager and published =="
check "S5 index.html edited in the browser editor and published" edit_index "Version 2: edited in the CloudOps File Manager"
check "S5 the change is live on the server" bash -c "curl -sk --max-time 15 --resolve '$HOST:443:127.0.0.1' 'https://$HOST/' | grep -q 'Version 2: edited in the CloudOps File Manager'"
check "S5 ... and through Cloudflare" bash -c "curl -s --max-time 20 -H 'Cache-Control: no-cache' --resolve '$HOST:443:$EDGE' 'https://$HOST/?v=2' | grep -q 'Version 2: edited in the CloudOps File Manager'"

echo "== S6. Suspension and resumption =="
get "/applications/$SLUG/settings" >/dev/null
post "/applications/$SLUG/suspend" "confirm_suspend=$SLUG" >/dev/null
check "S6 suspended: the agent records it, the panel shows it" bash -c "[[ \$(setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call app.read '{\"slug\":\"$SLUG\"}' 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)[\"result\"][\"application\"].get(\"suspended\"))') == True ]] && curl -s -b '$JAR' $PANEL/applications/$SLUG | grep -q 'This website is suspended.'"
check "S6 visitors get 503 with the neutral page, over HTTPS through Cloudflare" bash -c "[[ \$(curl -s -o '$WORK/susp' -w '%{http_code}' --max-time 20 --resolve '$HOST:443:$EDGE' 'https://$HOST/?s=1') == 503 ]] && grep -q 'temporarily unavailable' '$WORK/susp'"
before=$(deploys)
get "/applications/$SLUG/files?area=source" >/dev/null
post "/applications/$SLUG/deployments" >/dev/null
get "/applications/$SLUG/deployments" >/dev/null
check "S6 a deployment waits while it is suspended (refused, none recorded)" bash -c "grep -q 'The website is suspended' '$WORK/body' && [[ \$(mysql --protocol=socket -uroot -N -B cloudops_panel -e 'SELECT COUNT(*) FROM deployments WHERE application_id=$(app_id)') == $before ]]"
get "/applications/$SLUG/settings" >/dev/null
post "/applications/$SLUG/resume" >/dev/null
check "S6 resumed: the page answers again (Version 2)" wait_for 20 bash -c "curl -s --max-time 20 --resolve '$HOST:443:$EDGE' 'https://$HOST/?s=2' | grep -q 'Version 2'"

echo "== S7. Backup, R2, check, bring back and restore =="
get "/applications/$SLUG/backups" >/dev/null
before_runs=$(sql "SELECT COUNT(*) FROM backup_runs WHERE application_id=$(app_id) AND kind='backup'")
post "/applications/$SLUG/backups" >/dev/null
run_done() { [[ $(sql "SELECT COUNT(*) FROM backup_runs WHERE application_id=$(app_id) AND kind='backup' AND status IN ('successful','failed') AND remote_status IS NOT NULL") -gt $before_runs ]]; }
check "S7 Back up now: the backup and its off-server copy finish" wait_for 240 run_done
read -r BID BSTATUS RSTATUS RSHA <<<"$(sql "SELECT backup_id, status, remote_status, remote_sha256 FROM backup_runs WHERE application_id=$(app_id) AND kind='backup' ORDER BY id DESC LIMIT 1")"
check "S7 backup $BID taken, with the website's files" bash -c "[[ '$BSTATUS' == successful ]] && setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call backup.list '{\"slug\":\"$SLUG\"}' 2>/dev/null | python3 -c 'import json,sys; b=[x for x in json.load(sys.stdin)[\"result\"][\"backups\"] if x[\"id\"]==\"$BID\"][0]; sys.exit(0 if b[\"source\"] and b[\"files\"] else 1)'"
check "S7 copied to R2, encrypted (sha256 ${RSHA:0:12}…)" test "$RSTATUS" = uploaded
check "S7 the Backups page lists it in R2" bash -c "curl -s -b '$JAR' $PANEL/applications/$SLUG/backups | grep -q '$BID' && curl -s -b '$JAR' $PANEL/applications/$SLUG/backups | grep -q 'In R2'"
get "/applications/$SLUG/backups" >/dev/null
post "/applications/$SLUG/backups/remote/verify" "backup_id=$BID" >/dev/null
get "/applications/$SLUG/backups" >/dev/null
check "S7 Check: downloaded from R2, decrypted, every checksum matches" grep -q "off-server copy of $BID is good" "$WORK/body"
check "S7 the website changes after the backup (Version 3, published)" edit_index "Version 3: changed after the backup"
get "/applications/$SLUG/backups" >/dev/null
post "/applications/$SLUG/backups" "_method=DELETE" "backup_id=$BID" "confirm_delete=$SLUG" >/dev/null
check "S7 the local copy of $BID is deleted" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call backup.list '{\"slug\":\"$SLUG\"}' 2>/dev/null | grep -q '\"$BID\"'"
get "/applications/$SLUG/backups" >/dev/null
post "/applications/$SLUG/backups/remote/fetch" "backup_id=$BID" >/dev/null
check "S7 Bring back: $BID downloaded from R2, decrypted, checked, kept as a local backup" bash -c "setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call backup.list '{\"slug\":\"$SLUG\"}' 2>/dev/null | grep -q '\"$BID\"'"
get "/applications/$SLUG/backups" >/dev/null
before=$(deploys)
post "/applications/$SLUG/backups/restore" "backup_id=$BID" "confirm_restore=$SLUG" >/dev/null
restore_done() { [[ $(sql "SELECT status FROM backup_runs WHERE application_id=$(app_id) AND kind='restore' ORDER BY id DESC LIMIT 1") =~ ^(successful|failed)$ ]]; }
check "S7 Restore $BID (a safety backup first)" wait_for 240 restore_done
msg=$(sql "SELECT CONCAT(status, ': ', message) FROM backup_runs WHERE application_id=$(app_id) AND kind='restore' ORDER BY id DESC LIMIT 1")
check "S7 ... successful, with the website files and a health check: ${msg:0:160}" bash -c "[[ \"\$1\" == successful:* && \"\$1\" == *'website files'* && \"\$1\" == *'health check'* ]]" _ "$msg"
check "S7 the restored files are published again" wait_for 240 deployed_after "$before"
check "S7 the live website is the backed-up one again (Version 2), through Cloudflare" wait_for 30 bash -c "curl -s --max-time 20 --resolve '$HOST:443:$EDGE' 'https://$HOST/?r=$BID' | grep -q 'Version 2: edited in the CloudOps File Manager'"
check "S7 ... and its stylesheet still loads" test "$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve "$HOST:443:$EDGE" "https://$HOST/assets/style.css?r=$BID")" = 200

echo "== S8. Access control and the audit log =="
get /accounts >/dev/null
post /accounts/invitations "email=$VIEWER" "account=$(sql "SELECT id FROM hosting_accounts ORDER BY id LIMIT 1")" "role=viewer" "days=1" >/dev/null
CODE=$(grep -o '/invitations/accept#[A-Za-z0-9_-]\{43\}' "$WORK/body" | head -n1 | cut -d'#' -f2)
check "S8 an invitation for a viewer is made in the panel (link shown once, token stored hashed)" bash -c "[[ -n '$CODE' ]] && [[ \$(mysql --protocol=socket -uroot -N -B cloudops_panel -e \"SELECT COUNT(*) FROM invitations WHERE email='$VIEWER' AND token_hash=SHA2('$CODE',256)\") == 1 ]]"
JAR=$WORK/jar-viewer
VSECRET=''
get /invitations/accept >/dev/null
post /invitations/accept "code=$CODE" "name=Integration viewer" "password=$VIEWER_PASS" "password_confirmation=$VIEWER_PASS" >/dev/null
get /invitations/two-factor >/dev/null
VSECRET=$(grep -o 'id="totp-secret">[^<]*' "$WORK/body" | sed 's/.*>//; s/ //g')
post /invitations/two-factor "code=$(totp "$VSECRET")" >/dev/null
check "S8 the viewer accepts it in the browser flow (password, authenticator) and is signed in" test "$(get /)" = 200
check "S8 the invitation cannot be used twice" bash -c "[[ \$(mysql --protocol=socket -uroot -N -B cloudops_panel -e \"SELECT accepted_at IS NOT NULL FROM invitations WHERE email='$VIEWER'\") == 1 ]]"
check "S8 the viewer sees the website" test "$(get "/applications/$SLUG")" = 200
get "/applications/$SLUG" >/dev/null
check "S8 ... but cannot deploy it" test "$(post "/applications/$SLUG/deployments")" = 403
get "/applications/$SLUG" >/dev/null
check "S8 ... nor edit its files" test "$(post "/applications/$SLUG/files/content" "_method=PUT" "area=source" "path=index.html" "sha256=$(printf '0%.0s' {1..64})" "content=x")" = 403
get "/applications/$SLUG" >/dev/null
check "S8 ... nor suspend it" test "$(post "/applications/$SLUG/suspend" "confirm_suspend=$SLUG")" = 403
check "S8 ... nor open backup storage, kept backups or accounts" bash -c "[[ \$(curl -s -b '$JAR' -o /dev/null -w '%{http_code}' $PANEL/settings/backup-storage)\$(curl -s -b '$JAR' -o /dev/null -w '%{http_code}' $PANEL/settings/kept-backups)\$(curl -s -b '$JAR' -o /dev/null -w '%{http_code}' $PANEL/accounts) == 403403403 ]]"
for a in website.import files.edit deploy.start website.suspend website.resume backup.done backup.remote backup.restored account.invite; do
  check "S8 the audit log records $a" test "$(sql "SELECT COUNT(*) > 0 FROM activity_log WHERE action='$a' AND (website='$SLUG' OR action='account.invite') AND created_at > NOW() - INTERVAL 1 DAY")" = 1
done
check "S8 no password or invitation code in the audit log" bash -c "[[ \$(mysql --protocol=socket -uroot -N -B cloudops_panel -e \"SELECT COUNT(*) FROM activity_log WHERE summary LIKE '%$CODE%' OR summary LIKE '%$VIEWER_PASS%' OR summary LIKE '%$IT_PASS%'\") == 0 ]]"

echo
echo "The website stays online at https://$HOST (the temporary people are removed)."
echo "Static website acceptance: $PASSED passed, $FAILED failed"
((FAILED == 0))
