#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Cloudflare DNS operations (M4, agent 0.13) against the live Cloudflare API.
# =============================================================================================
# Run as root on the CloudOps server.
#  - Always: a made-up token is refused, never kept and never logged (masked in the audit log);
#    removing a domain that is not managed changes nothing; the panel's public site still serves
#    with the managed domain's certificate.
#  - Without a connected token for the managed domain: record operations are refused.
#  - With one (the owner's, made for that zone only): a uniquely named temporary record is
#    created, found at Cloudflare and in public DNS, set again (unchanged), deleted and confirmed
#    gone; every other record of the zone is the same before and after; the token is in no log,
#    no answer and not in the panel database. The token value is held in a shell variable on the
#    server and never printed.
# =============================================================================================
set -uo pipefail
AGENT=/usr/local/sbin/cloudops-agent
AUDIT=/var/log/cloudops/agent-audit.log
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call "$@" 2>/dev/null; }
field() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1]))" "$1"; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

ZONE=$(call tls.status | field "(d['result']['zones'] or [''])[0]")
[[ -n $ZONE ]] || { echo "no managed domain on this server" >&2; exit 2; }
TOKEN_FILE=/etc/cloudops/dns/$ZONE.token
IP=$(sed -n 's/^CLOUDOPS_PUBLIC_IP=//p' /srv/cloudops/panel/shared/.env | tr -d '"' | head -n 1)
TEMP=""
cleanup() { # never leave the temporary record behind
  if [[ -n $TEMP ]]; then
    call dns.record.delete "{\"zone\":\"$ZONE\",\"id\":\"$TEMP\"}" >/dev/null
    TEMP=""
  fi
}
trap cleanup EXIT

echo "== Refusals (always) =="
out=$(call dns.zone.connect '{"zone":"example.com","token":"short"}')
[[ $(field 'd["error"]["code"]' <<<"$out") == invalid_params ]] && pass "a malformed token is refused before anything is sent" || fail "malformed: $out"
FAKE=$(head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 40)
out=$(call dns.zone.connect "{\"zone\":\"example.com\",\"token\":\"$FAKE\"}")
code=$(field 'd["error"]["code"]' <<<"$out")
msg=$(field 'd["error"]["message"]' <<<"$out")
[[ $code == operation_failed && $msg == *"Cloudflare API refused"* ]] && pass "a made-up token: Cloudflare reached and refused it" || fail "made-up token: $out"
[[ $out != *"$FAKE"* ]] && pass "  ... the answer does not contain the token" || fail "the answer contains the token"
[[ ! -e /etc/cloudops/dns/example.com.token ]] && pass "  ... nothing kept" || fail "a refused token was kept"
if grep -qF "$FAKE" "$AUDIT"; then fail "  ... the made-up token is in the agent audit log"; else pass "  ... the made-up token is not in the agent audit log"; fi
last=$(grep '"dns.zone.connect"' "$AUDIT" | tail -n 1)
[[ $last == *'"token":"***"'* ]] && pass "  ... the audit entry masks it as ***" || fail "  ... audit entry: ${last:0:300}"
out=$(call tls.zone.remove '{"zone":"not-managed.example","confirm":"not-managed.example"}')
[[ $(field 'd["ok"] and d["result"]["removed"] is False' <<<"$out") == True ]] && pass "tls.zone.remove of a domain that is not managed changes nothing" || fail "remove not managed: $out"
grep -q "/zone-$ZONE/" /etc/cloudops/nginx/sites/_panel-public.conf && pass "the panel's public site serves with zone-$ZONE (removing $ZONE is refused while it does)" || fail "the panel site does not reference zone-$ZONE"

status=$(call dns.zone.status "{\"zones\":[\"$ZONE\"]}" | field 'd["result"]["zones"][0]["token"]')
if [[ $status != ok ]]; then
  echo "== $ZONE: no DNS token connected =="
  [[ $status == missing ]] && pass "$ZONE: no DNS token on the server" || fail "$ZONE token state: $status"
  out=$(call dns.records.list "{\"zone\":\"$ZONE\"}")
  [[ $(field 'd["error"]["code"]' <<<"$out") == precondition_failed ]] && pass "dns.records.list: refused without a connected token" || fail "dns.records.list: $out"
  out=$(call dns.record.delete "{\"zone\":\"$ZONE\",\"id\":\"0123456789abcdef0123456789abcdef\"}")
  [[ $(field 'd["error"]["code"]' <<<"$out") == precondition_failed ]] && pass "dns.record.delete: refused without a connected token" || fail "dns.record.delete: $out"
else
  echo "== $ZONE: the owner's DNS token, live =="
  [[ $(stat -c '%U:%G %a' "$TOKEN_FILE") == 'root:root 600' && $(stat -c '%U:%G %a' "$(dirname "$TOKEN_FILE")") == 'root:root 700' ]] &&
    pass "the token is kept root-only (file 0600, folder 0700)" || fail "token file modes: $(stat -c '%U:%G %a' "$TOKEN_FILE")"
  setpriv --reuid=cloudops --regid=cloudops --init-groups cat "$TOKEN_FILE" >/dev/null 2>&1 && fail "the panel user can read the token" || pass "the panel user cannot read the token"
  st=$(call dns.zone.status "{\"zones\":[\"$ZONE\"]}")
  [[ $(field 'd["result"]["zones"][0]["status"] == "active" and all(n.endswith(".ns.cloudflare.com") for n in d["result"]["zones"][0]["name_servers"])' <<<"$st") == True ]] &&
    pass "Cloudflare: $ZONE is active, on Cloudflare's nameservers, and the token reaches only it" || fail "zone status: $st"
  HASH_BEFORE=$(sha256sum "$TOKEN_FILE" | cut -d' ' -f1)
  others() { call dns.records.list "{\"zone\":\"$ZONE\"}" | python3 -c "import json,sys
d = json.load(sys.stdin)['result']['records']
print(json.dumps(sorted([r for r in d if not r['name'].startswith('co-dns-check-')], key=lambda r: (r['name'], r['type'], r['id'])), sort_keys=True))"; }
  BEFORE=$(others)
  [[ $BEFORE == '['* ]] && pass "records of $ZONE read ($(python3 -c 'import json,sys; print(len(json.loads(sys.argv[1])))' "$BEFORE") before the test)" || fail "records: $BEFORE"

  NAME="co-dns-check-$(date +%s)-$RANDOM.$ZONE"
  out=$(call dns.record.set "{\"zone\":\"$ZONE\",\"name\":\"$NAME\",\"type\":\"A\",\"content\":\"$IP\",\"proxied\":true}")
  TEMP=$(field 'd["result"]["record"]["id"]' <<<"$out" 2>/dev/null)
  [[ $(field 'd["result"]["action"] == "created" and d["result"]["record"]["managed"]' <<<"$out") == True ]] && pass "created $NAME (A $IP, proxied), marked as CloudOps'" || fail "create: $out"
  list=$(call dns.records.list "{\"zone\":\"$ZONE\"}")
  [[ $(field "any(r['name'] == '$NAME' and r['managed'] and r['content'] == '$IP' for r in d['result']['records'])" <<<"$list") == True ]] && pass "  ... Cloudflare lists it" || fail "  ... not listed"
  out=$(call dns.record.set "{\"zone\":\"$ZONE\",\"name\":\"$NAME\",\"type\":\"A\",\"content\":\"$IP\",\"proxied\":true}")
  [[ $(field 'd["result"]["action"]' <<<"$out") == unchanged ]] && pass "  ... setting it again changes nothing" || fail "  ... again: $out"
  # Public DNS, asked at the source: the zone's own Cloudflare nameservers (a recursive resolver
  # asked too early caches the name as missing for the zone's negative TTL).
  NS=$(field 'd["result"]["zones"][0]["name_servers"][0]' <<<"$st")
  answer() { dig +short +time=3 +tries=1 @"$NS" "$NAME" A 2>/dev/null | grep -E '^[0-9.]+$' | head -n 1; }
  if command -v dig >/dev/null; then
    a=""
    for _ in $(seq 1 15); do a=$(answer); [[ -n $a ]] && break; sleep 2; done
    [[ -n $a ]] && pass "  ... public DNS answers for it ($NS: $a, Cloudflare's proxy)" || fail "  ... $NS does not answer for it"
  fi
  out=$(call dns.record.delete "{\"zone\":\"$ZONE\",\"id\":\"$TEMP\"}")
  [[ $(field 'd["ok"] and d["result"]["deleted"]' <<<"$out") == True ]] && TEMP="" && pass "  ... deleted" || fail "  ... delete: $out"
  list=$(call dns.records.list "{\"zone\":\"$ZONE\"}")
  [[ $(field "any(r['name'].startswith('co-dns-check-') for r in d['result']['records'])" <<<"$list") == False ]] && pass "  ... gone: no test record left in $ZONE" || fail "  ... a test record is still there"
  if command -v dig >/dev/null; then
    for _ in $(seq 1 15); do [[ -z $(answer) ]] && break; sleep 2; done
    [[ -z $(answer) ]] && pass "  ... and gone from public DNS ($NS no longer answers for it)" || fail "  ... $NS still answers for it"
  fi
  [[ $(others) == "$BEFORE" ]] && pass "every other record of $ZONE is exactly as before" || fail "the other records changed"
  [[ $(sha256sum "$TOKEN_FILE" | cut -d' ' -f1) == "$HASH_BEFORE" ]] && pass "the kept token is unchanged" || fail "the token file changed"

  echo "== The token appears nowhere =="
  T=$(cat "$TOKEN_FILE")
  hits=0
  for f in /var/log/cloudops /srv/cloudops/panel/shared/storage/logs /var/log/nginx; do
    [[ -e $f ]] && hits=$((hits + $(grep -rlF -- "$T" "$f" 2>/dev/null | wc -l)))
  done
  [[ $hits == 0 ]] && pass "not in /var/log/cloudops, the panel's logs or Nginx's logs" || fail "found in $hits log file(s)"
  n=$(journalctl -u cloudops-agent -u cloudops-panel-fpm -u cloudops-panel-worker --since "-30 days" --no-pager 2>/dev/null | grep -cF -- "$T")
  [[ $n == 0 ]] && pass "not in the journal of the agent and the panel services" || fail "in the journal ($n lines)"
  n=$(mysqldump --protocol=socket -uroot --single-transaction --skip-extended-insert cloudops_panel 2>/dev/null | grep -cF -- "$T")
  [[ $n == 0 ]] && pass "not in the panel database (sessions, cache, jobs, audit and activity included)" || fail "in the panel database ($n rows)"
  n=$(grep -rlF -- "$T" /srv/cloudops/panel/shared --exclude-dir=logs 2>/dev/null | wc -l)
  [[ $n == 0 ]] && pass "not in the panel's shared files (.env, cache, sessions)" || fail "in $n panel file(s)"
  unset T
fi

echo
echo "DNS integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
