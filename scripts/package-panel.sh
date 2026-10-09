#!/usr/bin/env bash
# Builds the panel release tarball that install-panel.sh installs: the panel code of one commit
# (git archive, without tests/) plus its compiled front-end assets (public/build, built with
# `npm ci` from the committed lockfile). The server then needs no Node.js for the panel itself.
#
# Usage (workstation or CI): scripts/package-panel.sh [REF] [OUT]
#   REF  commit to package (default HEAD); uncommitted changes are never included
#   OUT  tarball path (default ./cloudops-panel-<short sha>.tgz)
# Prints the tarball path and its SHA-256 (the --sha256 install-panel.sh expects).
set -euo pipefail

ref=${1:-HEAD}
root=$(git rev-parse --show-toplevel)
sha=$(git -C "$root" rev-parse --short "$ref")
out=${2:-$PWD/cloudops-panel-$sha.tgz}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

git -C "$root" archive "$ref:panel" | tar -x -C "$work"
rm -rf "$work/tests"
(
  cd "$work"
  npm ci --no-audit --no-fund --loglevel=error
  npm run build > /dev/null
)
rm -rf "$work/node_modules"
if [[ ! -f $work/public/build/manifest.json ]]; then
  echo "package-panel: the front-end build produced no public/build/manifest.json" >&2
  exit 1
fi
tar -czf "$out" -C "$work" .
echo "$out"
sha256sum "$out" | cut -d' ' -f1
