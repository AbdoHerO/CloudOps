#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Phase 5 integration test: panel <-> agent
# =============================================================================================
# Run as root on the server after install-agent.sh and install-panel.sh. The panel's own code
# (AgentClient, the artisan command) calls the real agent as different Linux identities.
# It changes nothing except appending audit records.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

PANEL=/srv/cloudops/panel/current
PHP=/usr/bin/php8.3
AUDIT=/var/log/cloudops/agent-audit.log
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }

[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }
GID=$(getent group cloudops | cut -d: -f3)

# The panel's AgentClient, used directly: prints "served", the agent's error code, or the
# client-side failure class.
CLIENT_PHP='require "/srv/cloudops/panel/current/vendor/autoload.php";
try { (new App\Agent\AgentClient("/run/cloudops/agent.sock", 2.0, 30))->call("system.prerequisites.read"); echo "served"; }
catch (App\Agent\Exceptions\AgentError $e) { echo $e->errorCode; }
catch (App\Agent\Exceptions\AgentException $e) { echo get_class($e); }'

panel_user() { setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel "$@"; }
stranger() { setpriv --reuid=64000 --regid="$GID" --clear-groups env -i PATH=/usr/bin:/bin "$@"; }
nobody_user() { setpriv --reuid=nobody --regid=nogroup --clear-groups env -i PATH=/usr/bin:/bin "$@"; }
last_panel_event() { mysql --protocol=socket -uroot -N -B -e "SELECT CONCAT(actor,' ',operation,' ',outcome) FROM cloudops_panel.audit_events ORDER BY id DESC LIMIT 1"; }

AUDIT_BEFORE=$(wc -l <"$AUDIT")

echo "== The panel user reaches the agent through the panel =="
OUT=$(cd "$PANEL" && panel_user "$PHP" artisan cloudops:agent:check 2>&1)
RC=$?
check "artisan cloudops:agent:check exits 0 as cloudops" test "$RC" -eq 0
check "it reports the host ready" grep -q 'ready: yes' <<<"$OUT"
check "the panel audit records it (cli:cloudops, ok)" test "$(last_panel_event)" = "cli:cloudops system.prerequisites.read ok"
check "the panel's AgentClient is served as cloudops" test "$(cd /tmp && panel_user "$PHP" -r "$CLIENT_PHP" 2>/dev/null)" = "served"

echo "== Any other user is refused =="
# A stranger in group cloudops can open the socket but is not the panel user. It cannot read the
# panel's code either (Phase 7: the panel tree is cloudops:www-data 0710), so it uses the agent CLI.
check "uid 64000 in group cloudops cannot read the panel code" bash -c "! setpriv --reuid=64000 --regid=$GID --clear-groups test -r $PANEL/vendor/autoload.php"
check "uid 64000 in group cloudops: the agent refuses (unauthorized)" test "$(cd /tmp && stranger /usr/local/sbin/cloudops-agent call system.prerequisites.read 2>/dev/null | python3 -c 'import json,sys; print(json.load(sys.stdin)["error"]["code"])' 2>/dev/null)" = "unauthorized"
check "nobody cannot even read the panel code" bash -c '! setpriv --reuid=nobody --regid=nogroup --clear-groups test -r /srv/cloudops/panel/current/artisan'
NOBODY=$(cd /tmp && nobody_user "$PHP" -r 'try { (new SplFileInfo("/run/cloudops/agent.sock")); $s = @stream_socket_client("unix:///run/cloudops/agent.sock", $e, $m, 2); echo $s === false ? "refused" : "connected"; } catch (Throwable) { echo "refused"; }' 2>/dev/null)
check "nobody cannot connect to the agent socket" test "$NOBODY" = "refused"

echo "== Both outcomes are in the agent's audit log =="
sleep 0.5
NEW=$(tail -n "$(($(wc -l <"$AUDIT") - AUDIT_BEFORE))" "$AUDIT")
check "a panel-role success from user cloudops" grep -qE '"user":"cloudops","role":"panel"\},"op":"system.prerequisites.read".*"outcome":"ok"' <<<"$NEW"
check "the refusal of uid 64000" grep -qE '"uid":64000.*"error_code":"unauthorized"' <<<"$NEW"

echo "== No secret, no exposure =="
check "the panel has no database password (auth_socket)" grep -qE '^DB_PASSWORD=$' /srv/cloudops/panel/shared/.env
check "shared/.env is cloudops 0600" test "$(stat -c '%U %a' /srv/cloudops/panel/shared/.env)" = "cloudops 600"
check "no PHP process listens on the network" bash -c '! ss -H -ltnp | grep -q php'

echo
echo "Panel integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
