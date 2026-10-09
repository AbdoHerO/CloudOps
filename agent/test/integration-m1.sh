#!/usr/bin/env bash
# =============================================================================================
# CloudOps agent - M1 integration test ("the boundary holds")
# =============================================================================================
# Run as root on a server where scripts/install-agent.sh installed the agent. It calls the real
# agent through its real socket as different Linux identities (setpriv), so peer-credential
# authentication is exercised for real. It changes nothing except appending to the audit log.
#
#   sudo bash integration-m1.sh [--no-ready]    --no-ready: do not require ready=true (CI)
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
SOCK=/run/cloudops/agent.sock
AUDIT=/var/log/cloudops/agent-audit.log
MANIFEST=/var/lib/cloudops/manifest.json
REQUIRE_READY=1
[[ ${1:-} == --no-ready ]] && REQUIRE_READY=0

PASSED=0
FAILED=0
REACHED=0 # requests that reach the agent (and must be audited)
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }

[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }
CLOUDOPS_GID=$(getent group cloudops | cut -d: -f3)
[[ -n $CLOUDOPS_GID ]] || { echo "group cloudops missing" >&2; exit 2; }

# as WHO CMD...: panel (cloudops), root, nobody (not in the group), stranger (uid 64000 in the
# cloudops group: passes the socket's file mode, must be refused by the agent itself).
as() {
  local who=$1
  shift
  case $who in
    panel) setpriv --reuid=cloudops --regid=cloudops --init-groups "$@" ;;
    root) "$@" ;;
    nobody) setpriv --reuid=nobody --regid=nogroup --clear-groups "$@" ;;
    stranger) setpriv --reuid=64000 --regid="$CLOUDOPS_GID" --clear-groups "$@" ;;
  esac
}

# Raw socket client: prints the error code, "ok", or "connect-failed".
read -r -d '' PYCLIENT <<'PY'
import json, socket, sys
path, mode = sys.argv[1], sys.argv[2]
s = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
s.settimeout(30)
try:
    s.connect(path)
except OSError:
    print("connect-failed"); sys.exit(0)
payloads = {
    "notjson": b"this is not json\n",
    "v2": b'{"v":2,"id":"i-v2","op":"system.prerequisites.read","params":{}}\n',
    "big": b'{"v":1,"id":"i-big","op":"system.prerequisites.read","params":{"pad":"' + b"A" * 300000 + b'"}}\n',
    "slow": b'{"v":1,',
    "envelope": b'{"v":1,"id":"i-env","op":"system.prerequisites.read","params":{},"sudo":true}\n',
}
try:
    s.sendall(payloads[mode])
except OSError:
    pass
data = b""
while not data.endswith(b"\n"):
    try:
        chunk = s.recv(65536)
    except OSError:
        break
    if not chunk:
        break
    data += chunk
try:
    d = json.loads(data)
    print("ok" if d.get("ok") else d["error"]["code"])
except Exception:
    print("no-response")
PY

code() { python3 -c 'import json,sys
try:
    d = json.load(sys.stdin); print("ok" if d.get("ok") else d["error"]["code"])
except Exception:
    print("connect-failed")'; }

# expect DESC WHO WANT OP [PARAMS]
expect() {
  local desc=$1 who=$2 want=$3 got
  shift 3
  [[ $who == nobody ]] || REACHED=$((REACHED + 1))
  got=$(as "$who" "$AGENT" call -timeout 60s "$@" 2>/dev/null | code)
  if [[ $got == "$want" ]]; then pass "$desc"; else fail "$desc: got '$got', want '$want'"; fi
}
expect_raw() {
  local desc=$1 who=$2 mode=$3 want=$4 got
  [[ $who == nobody ]] || REACHED=$((REACHED + 1))
  got=$(as "$who" python3 -c "$PYCLIENT" "$SOCK" "$mode")
  if [[ $got == "$want" ]]; then pass "$desc"; else fail "$desc: got '$got', want '$want'"; fi
}

snapshot() {
  find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum
  nft -s list ruleset 2>/dev/null
}
BEFORE=$(snapshot)
AUDIT_BEFORE=$(wc -l <"$AUDIT")

echo "== Identity and authorisation =="
expect "panel user (cloudops) is served" panel ok system.prerequisites.read
expect "root is served (owner CLI role)" root ok system.prerequisites.read
expect "nobody (not in group cloudops) cannot even connect" nobody connect-failed system.prerequisites.read
expect "uid 64000 in group cloudops is refused by the agent" stranger unauthorized system.prerequisites.read

echo "== Allowlist: only implemented catalogue operations exist =="
for op in shell.execute exec.run command.run run.command docker.container.stop jenkins.job.build \
  firewall.port.open nginx.conf.write apt.package.install systemd.unit.restart sql.query user.create; do
  expect "$op is refused" panel unknown_operation "$op"
done
# Every operation the catalogue still marks 'planned' must be refused, whatever its parameters.
# In a checkout the catalogue is two levels up; run-server-suites.sh copies it next to the tests.
CATALOGUE=""
for c in "$(dirname -- "${BASH_SOURCE[0]}")/../../contracts/catalogue.json" "$(dirname -- "${BASH_SOURCE[0]}")/contracts/catalogue.json"; do
  [[ -f $c ]] && CATALOGUE=$c && break
done
if [[ -n $CATALOGUE ]]; then
  PLANNED=$(python3 -c 'import json,sys; print(" ".join(o["name"] for o in json.load(open(sys.argv[1]))["operations"] if o["status"] == "planned"))' "$CATALOGUE")
  for op in $PLANNED; do
    expect "planned $op is refused" panel unknown_operation "$op"
  done
else
  fail "contracts/catalogue.json not found next to the test"
fi
for op in exec bash sudo; do
  expect "$op (malformed name) is refused" panel bad_request "$op"
done

echo "== Validation and limits =="
expect "unknown parameter is refused" panel invalid_params system.prerequisites.read '{"path":"/etc/nginx/nginx.conf"}'
expect_raw "not JSON is refused" panel notjson bad_request
expect_raw "protocol version 2 is refused" panel v2 unsupported_version
expect_raw "envelope with an extra field is refused" panel envelope bad_request
expect_raw "a 300 KiB request is refused" panel big request_too_large
expect_raw "a client that never finishes times out" panel slow timeout

echo "== Prerequisites result =="
RESULT=$(as panel "$AGENT" call system.prerequisites.read 2>/dev/null)
REACHED=$((REACHED + 1))
READY=$(printf '%s' "$RESULT" | python3 -c 'import json,sys; print(json.load(sys.stdin)["result"]["ready"])')
if ((REQUIRE_READY)); then
  check "host prerequisites ready" test "$READY" = True
  printf '%s' "$RESULT" | python3 -c 'import json,sys
for c in json.load(sys.stdin)["result"]["checks"]:
    if c["required"] and c["status"] != "ok": print("    not ok:", c["name"], c["status"], c["detail"])'
else
  pass "prerequisites answered (ready=$READY; readiness not required here)"
fi

echo "== Audit =="
sleep 0.5
AUDIT_AFTER=$(wc -l <"$AUDIT")
ADDED=$((AUDIT_AFTER - AUDIT_BEFORE))
NEW=$(tail -n "$ADDED" "$AUDIT")
has_line() { grep -qE -- "$1" <<<"$NEW"; }
json_lines() { python3 -c 'import json,sys; [json.loads(l) for l in sys.stdin]' <<<"$NEW"; }
check "every request that reached the agent was audited ($ADDED lines for $REACHED requests)" test "$ADDED" -eq "$REACHED"
check "audit log is root-only (0600)" test "$(stat -c '%U %a' "$AUDIT")" = "root 600"
check "audit lines are JSON" json_lines
check "the refused uid 64000 is in the audit log" has_line '"uid":64000.*"error_code":"unauthorized"'
check "the refused shell.execute is in the audit log" has_line '"op":"shell.execute".*"error_code":"unknown_operation"'

echo "== Service and exposure =="
no_agent_listener() { ! ss -H -ltnup | grep -q cloudops-agent; }
unit_prop() { [[ $(systemctl show -p "$1" --value cloudops-agent.service) =~ ^(yes|true)$ ]]; }
# The manifest lists exactly the applications the agent knows (none on a fresh server).
manifest_ok() {
  local known
  known=$(setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call app.list '{}' 2>/dev/null |
    python3 -c 'import json,sys; print(" ".join(sorted(a["slug"] for a in json.load(sys.stdin)["result"]["applications"])))') || return 1
  [[ $(stat -c '%U %a' "$MANIFEST") == "root 644" ]] &&
    python3 -c 'import json,sys; m=json.load(open(sys.argv[1])); assert m["product"] == "CloudOps"; assert " ".join(sorted(a["slug"] for a in m["applications"])) == sys.argv[2]' "$MANIFEST" "$known"
}
check "socket is root:cloudops 0660" test "$(stat -c '%U:%G %a' "$SOCK")" = "root:cloudops 660"
check "no network listener belongs to the agent" no_agent_listener
for p in NoNewPrivileges ProtectHome PrivateTmp ProtectKernelTunables RestrictSUIDSGID; do
  check "systemd $p" unit_prop "$p"
done
check "manifest is root 0644, secret-free, lists exactly the known applications" manifest_ok

echo "== Ownership =="
AFTER=$(snapshot)
check "/etc/nginx and the firewall are unchanged by the whole test" test "$BEFORE" = "$AFTER"

echo
echo "M1 integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
