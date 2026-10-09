#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Cloudflare DNS operations (M4, agent 0.13) against the live Cloudflare API, with no
# real token: a made-up token is refused, never kept and never logged (masked in the audit log);
# record operations need a connected token; removing a domain that is not managed changes
# nothing, and the panel's public site still serves with the managed domain's certificate.
# Run as root on the CloudOps server. It changes nothing: no token is ever accepted.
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

out=$(call dns.zone.status '{}')
[[ $(field 'd["ok"] and d["result"]["zones"] == []' <<<"$out") == True ]] && pass "dns.zone.status: no domain connected yet" || fail "dns.zone.status {}: $out"
out=$(call dns.zone.status '{"zones":["abdocloud.com"]}')
[[ $(field 'd["result"]["zones"][0]["token"]' <<<"$out") == missing ]] && pass "abdocloud.com: no DNS token on the server" || fail "status abdocloud.com: $out"

out=$(call dns.zone.connect '{"zone":"abdocloud.com","token":"short"}')
[[ $(field 'd["error"]["code"]' <<<"$out") == invalid_params ]] && pass "a malformed token is refused before anything is sent" || fail "malformed: $out"

FAKE=$(head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 40)
out=$(call dns.zone.connect "{\"zone\":\"abdocloud.com\",\"token\":\"$FAKE\"}")
code=$(field 'd["error"]["code"]' <<<"$out")
msg=$(field 'd["error"]["message"]' <<<"$out")
[[ $code == operation_failed && $msg == *"Cloudflare API refused"* ]] && pass "a made-up token: Cloudflare reached and refused it ($msg)" || fail "made-up token: $out"
[[ $out != *"$FAKE"* ]] && pass "  ... the answer does not contain the token" || fail "the answer contains the token"
[[ ! -e /etc/cloudops/dns/abdocloud.com.token ]] && pass "  ... nothing kept in /etc/cloudops/dns" || fail "a refused token was kept"
if grep -qF "$FAKE" "$AUDIT"; then fail "  ... the token is in the agent audit log"; else pass "  ... the token is not in the agent audit log"; fi
last=$(grep '"dns.zone.connect"' "$AUDIT" | tail -n 1)
[[ $last == *'"token":"***"'* ]] && pass "  ... the audit entry masks it as ***" || fail "  ... audit entry: ${last:0:300}"

out=$(call dns.records.list '{"zone":"abdocloud.com"}')
[[ $(field 'd["error"]["code"]' <<<"$out") == precondition_failed ]] && pass "records: refused without a connected token" || fail "records: $out"
out=$(call dns.record.set '{"zone":"abdocloud.com","name":"x.abdocloud.com","type":"A","content":"51.170.131.166","proxied":true}')
[[ $(field 'd["error"]["code"]' <<<"$out") == precondition_failed ]] && pass "record.set: refused without a connected token" || fail "record.set: $out"
out=$(call dns.record.delete '{"zone":"abdocloud.com","id":"0123456789abcdef0123456789abcdef"}')
[[ $(field 'd["error"]["code"]' <<<"$out") == precondition_failed ]] && pass "record.delete: refused without a connected token" || fail "record.delete: $out"

out=$(call tls.zone.remove '{"zone":"not-managed.example","confirm":"not-managed.example"}')
[[ $(field 'd["ok"] and d["result"]["removed"] is False' <<<"$out") == True ]] && pass "tls.zone.remove of a domain that is not managed changes nothing" || fail "remove not managed: $out"
grep -q '/zone-abdocloud.com/' /etc/cloudops/nginx/sites/_panel-public.conf && pass "the panel's public site serves with zone-abdocloud.com (removing abdocloud.com is refused while it does)" || fail "the panel site does not reference zone-abdocloud.com"
[[ $(stat -c '%U:%G %a' /etc/cloudops 2>/dev/null) == root:root* ]] && pass "/etc/cloudops is root's" || fail "/etc/cloudops: $(stat -c '%U:%G %a' /etc/cloudops)"

echo
echo "DNS live checks: $PASSED passed, $FAILED failed"
((FAILED == 0))
