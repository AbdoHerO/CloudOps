#!/usr/bin/env bash
# =============================================================================================
# CloudOps - run the server test suites from a workstation, with a disposable fixture.
# =============================================================================================
# Copies agent/test to the server, creates the test-laravel fixture, adds its PUBLIC deploy key
# to the private fixture repository with the owner's gh login (read-only, never a token on the
# server), runs the suites, and always removes the fixture and the key: the production server
# keeps no test application.
#
#   CLOUDOPS_SSH=ubuntu@<server> CLOUDOPS_SSH_KEY=<private key file> [GH=gh] \
#     agent/test/run-server-suites.sh [suite ...]
#
# Suites (default: all, in this order): m1 m2 panel m3 webhook db workers backup remote auth tls dns
# files import acceptance hosting node. "remote" needs the R2 settings saved in the panel (else BLOCKED). "hosting" runs run-integration-hosting.sh (its own two applications);
# "node" runs run-integration-node.sh (four static and Next.js websites of its own).
# Each suite's full output is kept on this workstation in /tmp/cloudops-suite-<suite>.out.
# =============================================================================================
set -uo pipefail

: "${CLOUDOPS_SSH:?set CLOUDOPS_SSH=user@server}"
: "${CLOUDOPS_SSH_KEY:?set CLOUDOPS_SSH_KEY to the SSH private key file}"
GH=${GH:-gh}
REPO=${FIXTURE_REPO:-AbdoHerO/CloudOps}
HERE=$(cd "$(dirname "$0")" && pwd)
SSH=(ssh -i "$CLOUDOPS_SSH_KEY" -o BatchMode=yes -o StrictHostKeyChecking=yes "$CLOUDOPS_SSH")
SUITES=("$@")
((${#SUITES[@]})) || SUITES=(m1 m2 panel m3 webhook db workers backup remote auth tls dns files import acceptance hosting node)
KEY_ID=""
FAILED=()

cleanup() {
  "${SSH[@]}" 'sudo bash ~/cloudops-tests/fixture-test-laravel.sh remove' || echo "WARNING: the fixture could not be removed: run fixture-test-laravel.sh remove on the server" >&2
  if [[ -n $KEY_ID ]]; then
    "$GH" api -X DELETE "repos/$REPO/keys/$KEY_ID" >/dev/null 2>&1 && echo "deploy key $KEY_ID removed" ||
      echo "WARNING: deploy key $KEY_ID could not be removed: remove it in the repository settings" >&2
  fi
  "${SSH[@]}" 'rm -rf ~/cloudops-tests' >/dev/null 2>&1
}

"${SSH[@]}" 'rm -rf ~/cloudops-tests && mkdir -p ~/cloudops-tests' || exit 1
tar -C "$HERE" -czf - . | "${SSH[@]}" 'tar -xzf - -C ~/cloudops-tests' || exit 1
tar -C "$HERE/../.." -czf - contracts | "${SSH[@]}" 'tar -xzf - -C ~/cloudops-tests' || exit 1
trap cleanup EXIT

needs_fixture=0
for s in "${SUITES[@]}"; do
  case $s in m3 | webhook | db | workers | backup | remote | auth | files | acceptance | hosting) needs_fixture=1 ;; esac
done
if ((needs_fixture)); then
  OUT=$("${SSH[@]}" 'sudo bash ~/cloudops-tests/fixture-test-laravel.sh create') || { echo "$OUT"; exit 1; }
  key=$(sed -n 's/^DEPLOY_KEY test-laravel //p' <<<"$OUT")
  [[ $key == ssh-ed25519\ * ]] || { echo "no deploy key from the fixture" >&2; exit 1; }
  KEY_ID=$("$GH" api "repos/$REPO/keys" -f title="cloudops test-laravel (test run, temporary)" -f key="$key" -F read_only=true --jq .id) || exit 1
  echo "fixture test-laravel created; read-only deploy key $KEY_ID added"
fi

for s in "${SUITES[@]}"; do
  if [[ $s == hosting || $s == node ]]; then
    CLOUDOPS_SSH=$CLOUDOPS_SSH CLOUDOPS_SSH_KEY=$CLOUDOPS_SSH_KEY GH=$GH bash "$HERE/run-integration-$s.sh" >"/tmp/cloudops-suite-$s.out" 2>&1
    rc=$?
    out=$(cat "/tmp/cloudops-suite-$s.out")
  elif [[ $s == acceptance ]]; then
    out=$("${SSH[@]}" 'cd ~/cloudops-tests && sudo bash acceptance-v1.sh 2>&1')
    rc=$?
  else
    out=$("${SSH[@]}" "cd ~/cloudops-tests && sudo bash integration-$s.sh 2>&1")
    rc=$?
  fi
  printf '%s\n' "$out" >"/tmp/cloudops-suite-$s.out"
  printf '%-10s rc=%s %s pass / %s fail\n' "$s" "$rc" "$(grep -cE '^\s*\[pass\]|  PASS  ' <<<"$out")" "$(grep -cE '^\s*\[FAIL\]|  FAIL  ' <<<"$out")"
  grep -E '^\s*\[FAIL\]|  FAIL  |BLOCKED' <<<"$out" | head -8
  ((rc == 0)) || FAILED+=("$s")
done

if ((${#FAILED[@]})); then echo "FAILED: ${FAILED[*]}"; exit 1; fi
echo "all suites passed"
