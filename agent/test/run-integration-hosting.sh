#!/usr/bin/env bash
# =============================================================================================
# CloudOps - run the hosting workflow test (integration-hosting.sh) from a workstation.
# =============================================================================================
# The fixture branches live in a private repository, so each disposable application needs a
# read-only deploy key there for the length of the test. This script creates the applications on
# the server, adds their PUBLIC keys with the GitHub CLI (the owner's own gh login: no token ever
# reaches the server), runs the test, and always removes the keys again.
#
#   CLOUDOPS_SSH=ubuntu@<server> CLOUDOPS_SSH_KEY=<private key file> [GH=gh] \
#     agent/test/run-integration-hosting.sh
# =============================================================================================
set -uo pipefail

: "${CLOUDOPS_SSH:?set CLOUDOPS_SSH=user@server}"
: "${CLOUDOPS_SSH_KEY:?set CLOUDOPS_SSH_KEY to the SSH private key file}"
GH=${GH:-gh}
REPO=${FIXTURE_REPO:-AbdoHerO/CloudOps}
HERE=$(cd "$(dirname "$0")" && pwd)
SSH=(ssh -i "$CLOUDOPS_SSH_KEY" -o BatchMode=yes -o StrictHostKeyChecking=yes "$CLOUDOPS_SSH")
KEY_IDS=()

remove_keys() {
  for id in "${KEY_IDS[@]}"; do
    if "$GH" api -X DELETE "repos/$REPO/keys/$id" >/dev/null 2>&1; then
      echo "deploy key $id removed"
    else
      echo "WARNING: deploy key $id could not be removed: remove it in the repository settings" >&2
    fi
  done
}
trap remove_keys EXIT

scp -q -i "$CLOUDOPS_SSH_KEY" -o BatchMode=yes "$HERE/integration-hosting.sh" "$CLOUDOPS_SSH:/tmp/integration-hosting.sh" || exit 1

OUT=$("${SSH[@]}" 'sudo bash /tmp/integration-hosting.sh create')
CREATE_RC=$?
grep -v '^DEPLOY_KEY ' <<<"$OUT"
[[ $CREATE_RC -eq 0 ]] || { echo "create failed: run 'sudo bash /tmp/integration-hosting.sh cleanup' on the server" >&2; exit 1; }

while read -r _ slug key; do
  [[ $key == ssh-ed25519\ * ]] || { echo "unexpected deploy key for $slug" >&2; exit 1; }
  id=$("$GH" api "repos/$REPO/keys" -f title="cloudops $slug (hosting test, temporary)" -f key="$key" -F read_only=true --jq .id) || exit 1
  KEY_IDS+=("$id")
  echo "read-only deploy key $id added for $slug"
done < <(grep '^DEPLOY_KEY ' <<<"$OUT")

"${SSH[@]}" 'sudo bash /tmp/integration-hosting.sh run'
RUN_RC=$?
"${SSH[@]}" 'rm -f /tmp/integration-hosting.sh'

C=$(grep -o 'RESULT passed=[0-9]* failed=[0-9]*' <<<"$OUT")
echo
echo "create: $C"
exit $RUN_RC
