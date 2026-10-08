#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Phase 7 panel test: queued deployments and signed webhooks (M3, panel side)
# =============================================================================================
# Run as root on the CloudOps server after integration-m3.sh. Drives the panel as GitHub would:
# signed pushes to http://127.0.0.1:8090/hooks/github/test-laravel, deployments run by
# cloudops-panel-worker.service through the agent.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

SLUG=test-laravel
HOST=test-laravel.cloudops.internal
PANEL=http://127.0.0.1:8090
HOOK=$PANEL/hooks/github/$SLUG
AGENT=/usr/local/sbin/cloudops-agent
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel /usr/bin/php8.3 artisan "$@"); }
sql() { mysql --protocol=socket -uroot -N -B cloudops_panel -e "$1"; }
page() { curl -s --max-time 10 -H "Host: $HOST" http://127.0.0.1/cloudops-fixture | tr -d '\n'; }
sign() { printf 'sha256=%s' "$(printf '%s' "$1" | openssl dgst -sha256 -hmac "$SECRET" -r | cut -d' ' -f1)"; }
# post BODY DELIVERY [EVENT] [SIGNATURE] -> HTTP status; the response body goes to $RESP
RESP=$(mktemp)
post() {
  curl -s -o "$RESP" -w '%{http_code}' --max-time 15 -X POST "$HOOK" -H 'Content-Type: application/json' \
    -H "X-GitHub-Event: ${3:-push}" -H "X-GitHub-Delivery: $2" -H "X-Hub-Signature-256: ${4:-$(sign "$1")}" --data-binary "$1"
}
wait_done() { # wait_done ID -> final status
  local st=""
  for _ in $(seq 1 240); do
    st=$(sql "SELECT status FROM deployments WHERE id=$1")
    [[ $st == successful || $st == failed || $st == rolled_back ]] && break
    sleep 2
  done
  printf '%s' "$st"
}
deployments() { sql "SELECT COUNT(*) FROM deployments"; }

BRANCH=$(sql "SELECT repository_branch FROM applications WHERE slug='$SLUG'")
SECRET=$(artisan cloudops:app:webhook "$SLUG" | sed -n 's/^Secret: //p')
PUSH="{\"ref\":\"refs/heads/$BRANCH\",\"after\":\"$(printf '%040d' 1)\",\"repository\":{\"full_name\":\"AbdoHerO/CloudOps\"}}"
OTHER="{\"ref\":\"refs/heads/main\",\"after\":\"$(printf '%040d' 2)\"}"
PRIVATE_IP=$(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | head -n1)

echo "== The panel is served on the loopback interface only =="
check "the application has a webhook secret (64 hex characters)" grep -Eqx '[0-9a-f]{64}' <<<"$SECRET"
check "GET $PANEL/up -> 200" test "$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$PANEL/up")" = 200
check "nothing answers on $PRIVATE_IP:8090" bash -c "! curl -s -o /dev/null --max-time 5 http://$PRIVATE_IP:8090/up"
check "the worker is active" systemctl is-active --quiet cloudops-panel-worker.service

echo "== Unsigned, wrongly signed and unknown =="
N0=$(deployments)
check "no signature -> 403" test "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$HOOK" -H 'X-GitHub-Event: push' --data-binary "$PUSH")" = 403
check "wrong signature -> 403" test "$(post "$PUSH" bad-1 push "sha256=$(printf '%064d' 0)")" = 403
check "signature of another body -> 403" test "$(post "$PUSH" bad-2 push "$(sign "$OTHER")")" = 403
check "unknown application -> 403" test "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$PANEL/hooks/github/nosuchapp" -H "X-Hub-Signature-256: $(sign "$PUSH")" --data-binary "$PUSH")" = 403
check "GitLab with a wrong token -> 403" test "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$PANEL/hooks/gitlab/$SLUG" -H 'X-Gitlab-Event: Push Hook' -H 'X-Gitlab-Token: nope' --data-binary "$PUSH")" = 403
check "GET on the webhook -> 405" test "$(curl -s -o /dev/null -w '%{http_code}' "$HOOK")" = 405
check "no deployment was queued" test "$(deployments)" = "$N0"

echo "== Signed pushes =="
check "ping -> 200" test "$(post '{"zen":"x"}' "ping-$RANDOM$RANDOM" ping)" = 200
check "push to another branch -> 202, ignored" test "$(post "$OTHER" "other-$RANDOM$RANDOM")" = 202
check "still no deployment" test "$(deployments)" = "$N0"
DELIVERY="m3-$(date +%s)-$RANDOM"
check "push to $BRANCH -> 202" test "$(post "$PUSH" "$DELIVERY")" = 202
ID=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["deployment"])' "$RESP")
check "a deployment was queued" test "$(sql "SELECT \`trigger\` FROM deployments WHERE id=$ID")" = webhook
check "the same delivery again -> 200, ignored" test "$(post "$PUSH" "$DELIVERY")" = 200
check "the replay queued nothing" test "$(deployments)" = $((N0 + 1))
ST=$(wait_done "$ID")
check "the worker ran it: successful" test "$ST" = successful
check "the agent recorded it as a webhook deployment" test "$(setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call deploy.list "{\"slug\":\"$SLUG\",\"limit\":1}" | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"]["deployments"][0]["trigger"])')" = webhook
check "the pushed branch is live (fixture v1)" test "$(page)" = "fixture v1"
check "the panel mirrors the live release" test "$(sql "SELECT current_release FROM applications WHERE slug='$SLUG'")" = "$(basename "$(readlink /srv/cloudops/apps/$SLUG/current)")"

echo "== Deploy now (queued from the console) =="
OUT=$(artisan cloudops:deploy "$SLUG" --ref=fixture/test-laravel-v2 --queue)
QID=$(sed -n 's/^Deployment #\([0-9]*\) queued\.$/\1/p' <<<"$OUT")
check "queued" test -n "$QID"
check "successful" test "$(wait_done "$QID")" = successful
check "fixture v2 is live again" test "$(page)" = "fixture v2"

echo "== Secrets =="
check "the secret is stored encrypted" bash -c "! mysql --protocol=socket -uroot -N -B cloudops_panel -e \"SELECT webhook_secret FROM applications WHERE slug='$SLUG'\" | grep -qF -- '$SECRET'"
check "the secret is in no panel log" bash -c "! grep -rqF -- '$SECRET' /srv/cloudops/panel/shared/storage/logs/ /var/log/cloudops/"
check "payloads are not stored" test "$(sql "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='cloudops_panel' AND table_name='webhook_deliveries' AND column_name LIKE '%payload%'")" = 0

echo "== Rate limit =="
CODES=$(for _ in $(seq 1 35); do curl -s -o /dev/null -w '%{http_code}\n' -X POST "$PANEL/hooks/github/nosuchapp" --data-binary x; done | sort | uniq -c)
check "deliveries beyond 30 a minute are refused (429)" grep -q ' 429$' <<<"$CODES"

rm -f "$RESP"
echo
echo "Webhook integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
