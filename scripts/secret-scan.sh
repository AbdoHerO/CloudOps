#!/usr/bin/env bash
# =============================================================================================
# CloudOps - repository secret scan
# =============================================================================================
# Fails when a credential-shaped string or a credential file is in the tracked files (default) or
# anywhere in the history (--history). It never prints a matched value: only the type, the file,
# the line or the commit. Run by CI on every push and by the maintainers' local gate.
#
# Usage: bash scripts/secret-scan.sh [--history]
# =============================================================================================
set -uo pipefail
export LC_ALL=C

cd "$(git rev-parse --show-toplevel)" || exit 2

# type|extended regular expression
PATTERNS=(
  'GitHub token|(ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}'
  'private key|-----BEGIN ([A-Z]+ )?PRIVATE KEY-----'
  'AWS access key|(AKIA|ASIA)[0-9A-Z]{16}'
  'Slack token|xox[abprs]-[A-Za-z0-9-]{10,}'
  'Stripe live key|sk_live_[A-Za-z0-9]{20,}'
  'Google API key|AIza[0-9A-Za-z_-]{35}'
  'CloudOps MCP token|cop_mcp_[A-Za-z0-9_-]{43}'
  'Cloudflare token assignment|(CLOUDFLARE|CF)_[A-Z_]*(TOKEN|KEY)[[:space:]]*[=:][[:space:]]*["'"'"']?[A-Za-z0-9_-]{30,}'
)
# Files that must never be tracked, whatever their content.
FORBIDDEN_FILES='(^|/)(\.env(\.[a-z]+)?|id_rsa|id_ed25519|id_ecdsa|[^/]*\.pem|[^/]*\.key|token_[^/]*\.md|[^/]*\.token|cloudflare-token)$'
ALLOWED_FILES='(^|/)\.env\.example$'

fail=0
report() { printf '::error::%s\n' "$*"; fail=1; }

while IFS= read -r f; do
  [[ $f =~ $ALLOWED_FILES ]] && continue
  report "credential file is tracked: $f"
done < <(git ls-files | grep -E "$FORBIDDEN_FILES")

for entry in "${PATTERNS[@]}"; do
  type=${entry%%|*}
  re=${entry#*|}
  # file:line only; the matching text is never printed
  while IFS= read -r hit; do
    report "$type in $hit"
  done < <(git grep -nIE -- "$re" | cut -d: -f1,2)
done

if [[ ${1:-} == --history ]]; then
  for entry in "${PATTERNS[@]}"; do
    type=${entry%%|*}
    re=${entry#*|}
    while IFS= read -r hit; do
      report "$type added in commit $hit"
    done < <(git log --all -p --format='COMMIT %h' | awk -v re="$re" '
      /^COMMIT / { c = $2 } /^\+\+\+ b\// { f = substr($0, 7) }
      /^\+/ && !/^\+\+\+/ { if ($0 ~ re) print c " (" f ")" }' | sort -u)
  done
  while IFS= read -r hit; do
    [[ $hit =~ $ALLOWED_FILES ]] && continue
    report "credential file added in history: $hit"
  done < <(git log --all --diff-filter=A --name-only --format= | sort -u | grep -E "$FORBIDDEN_FILES")
fi

if ((fail)); then
  echo "secret scan: FAILED (values are never printed; see the locations above)"
  exit 1
fi
echo "secret scan: clean ($(git ls-files | wc -l) tracked files${1:+, full history})"
