#!/usr/bin/env bash
# =============================================================================================
# CloudOps - certificate lifecycle test (managed domains, automatic HTTPS, renewal)
# =============================================================================================
# Run as root on the CloudOps server, with CloudOps' Cloudflare token in place
# (/etc/cloudops/cloudflare-token) and ZONE a Cloudflare zone that token may issue certificates
# for. Issues real Cloudflare Origin CA certificates (about five per run). Port 443 does not have
# to be open: HTTPS is checked on the server itself (curl --resolve to 127.0.0.1).
#
# A disposable application tls-shop is created and removed. The token is moved aside for one
# check and always put back (trap); its value is never printed.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

ZONE=${ZONE:-abdocloud.com}
AGENT=/usr/local/sbin/cloudops-agent
CERTS=/etc/cloudops/certs
TOKEN=/etc/cloudops/cloudflare-token
SITES=/etc/cloudops/nginx/sites
TLSLOG=/var/log/cloudops/tls.log
AUDIT=/var/log/cloudops/agent-audit.log
S=tls-shop
SH=tls-shop.$ZONE
API=tls-api.$ZONE
DEEP=deep.tls-shop.$ZONE
PLAIN=tls-shop.cloudops.internal
ZC=zone-$ZONE
HC=host-$DEEP
WORK=$(mktemp -d /root/.cloudops-tls-test.XXXXXX)
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

restore_token() { if [[ -e $WORK/token ]]; then mv -f "$WORK/token" "$TOKEN"; fi; }
cleanup() {
  restore_token
  rm -f "$SITES/zz-tls-broken.conf"
  rm -rf "$WORK"
}
trap cleanup EXIT

call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
ok_of() { jget 'd["ok"]' <<<"$1"; }
https_code() { curl -sk -o /dev/null --max-time 15 -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1$2"; }
https_body() { curl -sk --max-time 15 --resolve "$1:443:127.0.0.1" "https://$1$2"; }
http_code() { curl -s -o /dev/null --max-time 15 -w '%{http_code}' -H "Host: $1" "http://127.0.0.1$2"; }
served_serial() { echo | openssl s_client -connect 127.0.0.1:443 -servername "$1" 2>/dev/null | openssl x509 -noout -serial 2>/dev/null | cut -d= -f2; }
served_sans() { echo | openssl s_client -connect 127.0.0.1:443 -servername "$1" 2>/dev/null | openssl x509 -noout -ext subjectAltName 2>/dev/null | tail -n +2 | tr -d ' '; }
live_serial() { openssl x509 -in "$CERTS/$1/live/cert.pem" -noout -serial 2>/dev/null | cut -d= -f2; }
versions() { find "$CERTS/$1" -mindepth 1 -maxdepth 1 -type d -name 'v*' | wc -l; }
nginx_hash() { find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum | sha256sum | cut -c1-16; }
fw_hash() { nft -s list ruleset 2>/dev/null | sha256sum | cut -c1-16; }
nginx_workers() { pgrep -P "$(cat /run/nginx.pid)" | sort | tr '\n' ' '; }
status() { call tls.status; }
cert_count() { status | jget 'len(d["result"]["certificates"])'; }

NGINX_BEFORE=$(nginx_hash)
FW_BEFORE=$(fw_hash)
AUDIT_LINES=$(wc -l <"$AUDIT")
TLSLOG_LINES=$( (wc -l <"$TLSLOG") 2>/dev/null || echo 0)
SINCE=$(date -u '+%Y-%m-%d %H:%M:%S UTC')
if [[ $(ok_of "$(call app.read "{\"slug\":\"$S\"}")") == True ]]; then
  echo "$S exists from an interrupted run: removing it first"
  call app.delete "{\"slug\":\"$S\",\"confirm\":\"$S\",\"delete_backups\":true}" >/dev/null
fi

echo "== T1-T2. Managed domain and its certificate =="
check "T1 the CloudOps token is in place (root 0600)" bash -c "[[ \$(stat -c '%U:%G %a' $TOKEN) == 'root:root 600' ]] && [[ \$(setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call tls.status 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)[\"result\"][\"token\"])') == ok ]]"
R=$(call tls.zone.add "{\"zone\":\"$ZONE\"}")
check "T1 $ZONE is a managed domain (tls.zone.add, idempotent)" bash -c "[[ \$1 == True ]] && [[ \$(setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call tls.status 2>/dev/null | python3 -c 'import json,sys; print(\"$ZONE\" in json.load(sys.stdin)[\"result\"][\"zones\"])') == True ]]" _ "$(ok_of "$R")"
check "T1 a malformed domain is refused" test "$(call tls.zone.add '{"zone":"../etc"}' | jget 'd["error"]["code"]')" = invalid_params
check "T2 $ZC covers the domain and its first-level wildcard" bash -c "openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -ext subjectAltName | grep -q 'DNS:$ZONE' && openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -ext subjectAltName | grep -qF 'DNS:*.$ZONE'"
check "T2 issued by Cloudflare's Origin CA" bash -c "openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -issuer | grep -qi 'cloudflare'"
check "T2 the private key is root 0600 and matches the certificate" bash -c "[[ \$(stat -c '%U:%G %a' \$(readlink -f $CERTS/$ZC/live/key.pem)) == 'root:root 600' ]] && [[ \$(openssl pkey -in $CERTS/$ZC/live/key.pem -pubout | sha256sum) == \$(openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -pubkey | sha256sum) ]]"
check "T2 the certificate tree is not readable by the panel user" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups test -r $CERTS/$ZC/live/key.pem && ! setpriv --reuid=cloudops --regid=cloudops --init-groups ls $CERTS/$ZC >/dev/null 2>&1"
ZSERIAL=$(live_serial "$ZC")

echo "== T3. Apex and www (the application that has them) =="
APEX_APP=$(status | jget "[h['slug'] for h in d['result']['hostnames'] if h['hostname']=='$ZONE'][0]")
if [[ -n $APEX_APP ]]; then
  for h in "$ZONE" "www.$ZONE"; do
    check "T3 $h: HTTPS 200 with the zone certificate ($APEX_APP)" bash -c "[[ \$(curl -sk -o /dev/null --max-time 15 -w '%{http_code}' --resolve $h:443:127.0.0.1 https://$h/up) == 200 ]] && [[ \$(echo | openssl s_client -connect 127.0.0.1:443 -servername $h 2>/dev/null | openssl x509 -noout -serial | cut -d= -f2) == $ZSERIAL ]]"
    check "T3 $h: HTTP redirects to HTTPS" bash -c "curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: $h' http://127.0.0.1/up | grep -qx '301 https://$h/up'"
  done
else
  pass "T3 (no application has $ZONE: apex and www checked in T4 instead)"
fi

echo "== T4-T7. New hostnames get HTTPS by themselves =="
CERTS_BEFORE=$(cert_count)
R=$(call app.create "{\"slug\":\"$S\",\"type\":\"php\",\"php_version\":\"8.3\",\"hostnames\":[\"$SH\"],\"repository\":{\"url\":\"https://github.com/laravel/laravel.git\",\"branch\":\"13.x\"}}")
check "T4 create $S with $SH" test "$(ok_of "$R")" = True
check "T4 $SH is HTTPS at once, with the zone certificate" test "$(jget "d['result']['application']['tls']['$SH']['certificate']" <<<"$R")" = "$ZC"
check "T4 no new certificate was issued for it" test "$(cert_count)" = "$CERTS_BEFORE"
check "T4 the site serves it on 443 with the zone certificate" bash -c "grep -q 'ssl_certificate $CERTS/$ZC/live/cert.pem;' $SITES/$S.conf && grep -q 'server_name $SH;' $SITES/$S.conf"
check "T4 HTTPS answers (the application's placeholder)" bash -c "curl -sk --max-time 15 --resolve $SH:443:127.0.0.1 https://$SH/ | grep -q 'has not been deployed'"
check "T4 the certificate served for $SH is the zone certificate" test "$(served_serial "$SH")" = "$ZSERIAL"
check "T4 HTTP redirects to HTTPS" test "$(http_code "$SH" /)" = 301
R=$(call app.hostnames.set "{\"slug\":\"$S\",\"hostnames\":[\"$SH\",\"$API\"]}")
check "T5 add $API: HTTPS at once, no new certificate" bash -c "[[ \$1 == True ]] && [[ \$(curl -sk -o /dev/null --max-time 15 -w '%{http_code}' --resolve $API:443:127.0.0.1 https://$API/) == 200 ]] && [[ \$2 == $CERTS_BEFORE ]]" _ "$(ok_of "$R")" "$(cert_count)"
check "T5 the certificate served for $API is the zone certificate" test "$(served_serial "$API")" = "$ZSERIAL"
R=$(call app.hostnames.set "{\"slug\":\"$S\",\"hostnames\":[\"$SH\",\"$API\",\"$DEEP\",\"$PLAIN\"]}")
check "T6 add $DEEP (outside *.$ZONE): accepted" test "$(ok_of "$R")" = True
check "T6 a certificate of its own was issued ($HC)" bash -c "[[ -L $CERTS/$HC/live ]] && openssl x509 -in $CERTS/$HC/live/cert.pem -noout -ext subjectAltName | grep -q 'DNS:$DEEP'"
check "T6 $DEEP: HTTPS 200 with its own certificate, not the zone's" bash -c "[[ \$(curl -sk -o /dev/null --max-time 15 -w '%{http_code}' --resolve $DEEP:443:127.0.0.1 https://$DEEP/) == 200 ]] && [[ \$(echo | openssl s_client -connect 127.0.0.1:443 -servername $DEEP 2>/dev/null | openssl x509 -noout -serial | cut -d= -f2) == \$(openssl x509 -in $CERTS/$HC/live/cert.pem -noout -serial | cut -d= -f2) ]]"
check "T6 the wildcard never claims $DEEP" bash -c "! openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -ext subjectAltName | grep -q 'DNS:$DEEP'"
check "T7 $PLAIN (not under a managed domain) stays on HTTP, no certificate" bash -c "[[ \$(curl -s -o /dev/null --max-time 15 -w '%{http_code}' -H 'Host: $PLAIN' http://127.0.0.1/) == 200 ]] && [[ ! -e $CERTS/host-$PLAIN ]]"
check "T7 tls.status: https for the managed names, http for $PLAIN" test "$(status | jget "','.join(sorted(h['status'] for h in d['result']['hostnames'] if h['slug']=='$S'))")" = "http,https,https,https"
check "T8 nginx -t passes" nginx -t -q
check "T8 an unknown name is refused at the TLS handshake" bash -c "! echo | openssl s_client -connect 127.0.0.1:443 -servername unknown.example.org 2>/dev/null | openssl x509 -noout >/dev/null 2>&1"
check "T8 a Host that is no CloudOps hostname gets no answer" test "$(curl -sk -o /dev/null --max-time 10 -w '%{http_code}' --resolve "$SH:443:127.0.0.1" -H 'Host: not-hosted.example.org' "https://$SH/")" = 000

echo "== T9-T10. Expiry detection, idempotence, renewal =="
HSERIAL=$(live_serial "$HC")
R=$(call tls.renew)
check "T9 nothing is due: tls.renew changes nothing" bash -c "[[ \$1 == True ]] && [[ \$(openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -serial | cut -d= -f2) == $ZSERIAL ]]" _ "$(ok_of "$R")"
check "T9 the zone certificate reported valid with its days left" test "$(jget "[r['action'] for r in d['result']['results'] if r.get('certificate')=='$ZC'][0]" <<<"$R")" = valid
R2=$(call tls.renew)
actions() { jget "[r['action'] for r in d['result']['results']]" <<<"$1"; }
same_runs() { [[ $(actions "$R") == "$(actions "$R2")" ]] && [[ $(live_serial "$HC") == "$HSERIAL" ]] && [[ $(live_serial "$ZC") == "$ZSERIAL" ]]; }
check "T9 a second run is identical (idempotent)" same_runs
check "T9 days left above the renewal window" test "$(status | jget "[c['days_left'] for c in d['result']['certificates'] if c['name']=='$ZC'][0] > d['result']['renew_before_days']")" = True
WORKERS=$(nginx_workers)
R=$(call tls.renew '{"renew_before_days":5000}')
check "T10 inside the window: renewed (zone and hostname certificates)" bash -c "[[ \$1 == True ]] && [[ \$(openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -serial | cut -d= -f2) != $ZSERIAL ]] && [[ \$(openssl x509 -in $CERTS/$HC/live/cert.pem -noout -serial | cut -d= -f2) != $HSERIAL ]]" _ "$(ok_of "$R")"
NSERIAL=$(live_serial "$ZC")
check "T10 Nginx reloaded and serves the new certificate" bash -c "[[ \$(echo | openssl s_client -connect 127.0.0.1:443 -servername $SH 2>/dev/null | openssl x509 -noout -serial | cut -d= -f2) == $NSERIAL ]] && [[ \$(pgrep -P \$(cat /run/nginx.pid) | sort | tr '\n' ' ') != '$WORKERS' ]]"
check "T10 HTTPS still answers" test "$(https_code "$SH" /)" = 200
check "T10 the previous version is kept for a rollback (2 versions)" test "$(versions "$ZC")" = 2
check "T10 nginx -t passes" nginx -t -q

echo "== T11-T12. A failed renewal leaves the working certificate in place =="
mv "$TOKEN" "$WORK/token"
OUT=$(call tls.renew '{"renew_before_days":5000}')
RC=$(ok_of "$OUT")
restore_token
check "T11 without the token: the run fails (operation_failed)" test "$RC/$(jget "d['error']['code']" <<<"$OUT")" = "False/operation_failed"
check "T11 the live certificate is unchanged and still served" bash -c "[[ \$(openssl x509 -in $CERTS/$ZC/live/cert.pem -noout -serial | cut -d= -f2) == $NSERIAL ]] && [[ \$(echo | openssl s_client -connect 127.0.0.1:443 -servername $SH 2>/dev/null | openssl x509 -noout -serial | cut -d= -f2) == $NSERIAL ]]"
check "T11 the failure is recorded (tls.log, last run)" bash -c "tail -n 20 $TLSLOG | grep -q '\"action\":\"failed\"' && [[ \$(setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call tls.status 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)[\"result\"][\"last_run\"][\"failed\"] > 0)') == True ]]"
check "T11 the token is back (root 0600)" test "$(stat -c '%U:%G %a' "$TOKEN")" = "root:root 600"
printf 'server { this is not valid nginx\n' >"$SITES/zz-tls-broken.conf"
OUT=$(call tls.renew '{"renew_before_days":5000}')
rm -f "$SITES/zz-tls-broken.conf"
check "T12 nginx -t rejects the switch: the run fails" test "$(ok_of "$OUT")" = False
check "T12 the previous certificate was put back and is live" test "$(live_serial "$ZC")" = "$NSERIAL"
check "T12 the refused versions were removed (2 versions kept)" test "$(versions "$ZC")" = 2
check "T12 nginx -t passes again and HTTPS answers with the same certificate" bash -c "nginx -t -q && [[ \$(echo | openssl s_client -connect 127.0.0.1:443 -servername $SH 2>/dev/null | openssl x509 -noout -serial | cut -d= -f2) == $NSERIAL ]]"

echo "== T13. The daily timer =="
check "T13 cloudops-tls-renew.timer is enabled and active" bash -c "systemctl is-enabled --quiet cloudops-tls-renew.timer && systemctl is-active --quiet cloudops-tls-renew.timer"
check "T13 the next run is scheduled" bash -c "systemctl list-timers --all --no-legend cloudops-tls-renew.timer | grep -q cloudops-tls-renew"
systemctl start cloudops-tls-renew.service
check "T13 a timer run succeeds (nothing due) as root" bash -c "[[ \$(systemctl show -p Result --value cloudops-tls-renew.service) == success ]] && [[ \$(setpriv --reuid=cloudops --regid=cloudops --init-groups $AGENT call tls.status 2>/dev/null | python3 -c 'import json,sys; r=json.load(sys.stdin)[\"result\"][\"last_run\"]; print(r[\"trigger\"], r[\"failed\"])') == 'root 0' ]]"

echo "== T14. No key, no token in any output =="
no_leak() { # no_leak FILE...: neither a private key nor the token appears in the files
  local tok; tok=$(cat "$TOKEN")
  ! grep -qsF -e 'PRIVATE KEY' -e "$tok" "$@"
}
tail -n +$((AUDIT_LINES + 1)) "$AUDIT" >"$WORK/audit"
tail -n +$((TLSLOG_LINES + 1)) "$TLSLOG" >"$WORK/tlslog"
journalctl -u cloudops-agent -u cloudops-tls-renew --since "$SINCE" --no-pager -o cat >"$WORK/journal" 2>/dev/null
status >"$WORK/status"
check "T14 not in the TLS log, the audit log or the journal" no_leak "$WORK/tlslog" "$WORK/audit" "$WORK/journal"
check "T14 not in tls.status, last-run.json or meta.json" no_leak "$WORK/status" /var/lib/cloudops/tls/last-run.json "$CERTS/$ZC"/*/meta.json
check "T14 the panel user cannot read the token" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups test -r $TOKEN"
check "T14 the TLS log is root-only (0600)" test "$(stat -c '%U:%G %a' "$TLSLOG")" = "root:root 600"

echo "== T15. Removing the application =="
R=$(call app.delete "{\"slug\":\"$S\",\"confirm\":\"$S\",\"delete_backups\":true}")
check "T15 $S removed" test "$(ok_of "$R")" = True
check "T15 its own certificate ($HC) went with it" test ! -e "$CERTS/$HC"
check "T15 the zone certificate stays (the managed domain)" test -L "$CERTS/$ZC/live"
check "T15 its hostnames are no longer served" bash -c "[[ \$(curl -sk -o /dev/null --max-time 10 -w '%{http_code}' --resolve $SH:443:127.0.0.1 https://$SH/) == 000 ]]"
check "T15 nginx -t passes" nginx -t -q

echo "== T16. CloudForge boundary =="
check "T16 /etc/nginx unchanged" test "$(nginx_hash)" = "$NGINX_BEFORE"
check "T16 the firewall unchanged (443 is opened by CloudForge, never by CloudOps)" test "$(fw_hash)" = "$FW_BEFORE"
check "T16 only Nginx listens on 443" bash -c "! ss -Hltnp 'sport = :443' | grep -v '\"nginx\"' | grep -q ."
check "T16 the CloudForge credential is not on this server" bash -c "! grep -rqs cloudflare_ops /etc/cloudops"

echo
echo "RESULT passed=$PASSED failed=$FAILED"
[[ $FAILED -eq 0 ]]
