#!/usr/bin/env bash
# =============================================================================================
# CloudOps - agent installer (Phase 4, M1)
# =============================================================================================
#
# Installs the CloudOps agent on the CloudOps server: the unprivileged 'cloudops' user and group,
# the CloudOps base directories, /run/cloudops (tmpfiles.d), the agent binary, its configuration
# and its systemd unit. Run by the owner as root, like bootstrap-host.sh.
#
# It never touches /etc/nginx, the firewall, port 443, packages, MySQL or any application.
#
# Usage (as root, from a checkout or a copy of agent/packaging next to this script)
#   sudo bash install-agent.sh --dry-run --binary PATH --sha256 HEX
#   sudo bash install-agent.sh --apply   --binary PATH --sha256 HEX
#   sudo bash install-agent.sh --verify
#
# PACKAGING_DIR (default: ../agent/packaging relative to this script) holds the unit, the
# tmpfiles entry and the default configuration.
# =============================================================================================

set -Eeuo pipefail
shopt -s inherit_errexit 2>/dev/null || { echo "bash >= 4.4 is required" >&2; exit 1; }
umask 022
export LC_ALL=C
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

readonly AGENT_BIN="/usr/local/sbin/cloudops-agent"
readonly UNIT="/etc/systemd/system/cloudops-agent.service"
readonly RENEW_SERVICE="/etc/systemd/system/cloudops-tls-renew.service"
readonly RENEW_TIMER="/etc/systemd/system/cloudops-tls-renew.timer"
readonly TMPFILES="/etc/tmpfiles.d/cloudops.conf"
readonly LOGROTATE="/etc/logrotate.d/cloudops"
readonly CONFIG="/etc/cloudops/agent.json"
readonly SOCKET="/run/cloudops/agent.sock"
readonly USER_NAME="cloudops"
readonly USER_HOME="/srv/cloudops/panel"
# directory owner:group mode
readonly DIRS=(
  "/etc/cloudops root:root 0755"
  "/etc/cloudops/nginx root:root 0755"
  "/etc/cloudops/nginx/sites root:root 0755"
  "/etc/cloudops/php root:root 0755"
  "/var/lib/cloudops root:root 0755"
  "/var/log/cloudops root:root 0750"
  "/var/log/cloudops/nginx root:root 0750"
  "/var/log/cloudops/php root:root 0750"
  "/var/lib/cloudops/backups root:root 0700"
  "/srv/cloudops root:root 0755"
  "/srv/cloudops/apps root:root 0711"
)

MODE=""
BINARY=""
EXPECTED_SHA=""
FAILS=0
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PACKAGING_DIR="${PACKAGING_DIR:-$SCRIPT_DIR/../agent/packaging}"
SNAP=""

ok()   { printf '  [ ok ] %s\n' "$*"; }
bad()  { printf '  [FAIL] %s\n' "$*"; FAILS=$((FAILS + 1)); }
info() { printf '  [info] %s\n' "$*"; }
plan() { printf '  [plan] %s\n' "$*"; }
die()  { printf '\n[ABORT] %s\n' "$*" >&2; exit 1; }
section() { printf '\n== %s ==\n' "$*"; }

trap 'printf "\n[FAIL] line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR
cleanup() { if [[ -n $SNAP && -d $SNAP ]]; then rm -rf -- "$SNAP"; fi; }
trap cleanup EXIT

usage() { sed -n '/^# Usage/,/^# PACKAGING_DIR/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

parse_args() {
  while (($#)); do
    case $1 in
      --dry-run) MODE=dry-run ;;
      --apply) MODE=apply ;;
      --verify) MODE=verify ;;
      --binary) BINARY=${2:-}; shift ;;
      --sha256) EXPECTED_SHA=${2:-}; shift ;;
      -h | --help) usage; exit 0 ;;
      *) usage; exit 2 ;;
    esac
    shift
  done
  [[ -n $MODE ]] || { usage; exit 2; }
}

snapshot() {
  local dir=$1
  mkdir -p "$dir"
  if [[ -d /etc/nginx ]]; then
    find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum >"$dir/nginx"
  else
    echo "no /etc/nginx" >"$dir/nginx"
  fi
  nft -s list ruleset 2>/dev/null >"$dir/firewall" || iptables-save 2>/dev/null | sed -E '/^#/d; s/\[[0-9]+:[0-9]+\]//' >"$dir/firewall"
  ss -H -ltnu | awk '{print $1, $5}' | sort -u >"$dir/listeners"
}

preflight() {
  section "Preflight (read-only)"
  local id version arch
  [[ $EUID -eq 0 ]] || die "run as root"
  # shellcheck source=/dev/null
  id=$(. /etc/os-release && echo "${ID:-}")
  # shellcheck source=/dev/null
  version=$(. /etc/os-release && echo "${VERSION_ID:-}")
  arch=$(uname -m)
  if [[ $id == ubuntu && $version == 24.04 ]]; then ok "Ubuntu 24.04"; else bad "OS is $id $version; Ubuntu 24.04 only"; fi
  if [[ $arch == aarch64 || $arch == "${CLOUDOPS_ALLOW_ARCH:-aarch64}" ]]; then ok "architecture $arch"; else bad "architecture $arch"; fi
  for f in cloudops-agent.service cloudops-tls-renew.service cloudops-tls-renew.timer tmpfiles.conf agent.json logrotate.conf; do
    if [[ -f $PACKAGING_DIR/$f ]]; then ok "packaging: $f"; else bad "packaging file missing: $PACKAGING_DIR/$f"; fi
  done
  if [[ $MODE != verify ]]; then
    [[ -n $BINARY && -f $BINARY ]] || die "--binary PATH is required"
    [[ $EXPECTED_SHA =~ ^[0-9a-f]{64}$ ]] || die "--sha256 HEX is required"
    local got
    got=$(sha256sum "$BINARY" | awk '{print $1}')
    if [[ $got == "$EXPECTED_SHA" ]]; then ok "binary sha256 matches ($got)"; else bad "binary sha256 $got != expected $EXPECTED_SHA"; fi
    if [[ $(head -c 4 "$BINARY" | od -An -tx1 | tr -d ' \n') == 7f454c46 ]]; then ok "binary is an ELF executable"; else bad "binary is not ELF"; fi
  fi
  if getent passwd "$USER_NAME" >/dev/null && [[ $(getent passwd "$USER_NAME" | cut -d: -f7) != /usr/sbin/nologin ]]; then
    bad "user $USER_NAME exists with a login shell; refusing to adopt it"
  fi
  ((FAILS == 0)) || die "preflight failed ($FAILS problem(s)); nothing was changed"
}

install_file() { # src dst mode
  local src=$1 dst=$2 mode=$3
  if [[ -f $dst ]] && cmp -s "$src" "$dst"; then ok "$dst unchanged"; return 1; fi
  install -m "$mode" -o root -g root "$src" "$dst.cloudops-new"
  mv -f "$dst.cloudops-new" "$dst"
  ok "installed $dst ($mode)"
}

apply() {
  section "Apply"
  SNAP=$(mktemp -d /tmp/cloudops-install.XXXXXX)
  snapshot "$SNAP/before"
  local changed=0

  if getent group "$USER_NAME" >/dev/null; then ok "group $USER_NAME exists"; else groupadd --system "$USER_NAME"; ok "created group $USER_NAME"; fi
  if getent passwd "$USER_NAME" >/dev/null; then
    ok "user $USER_NAME exists"
  else
    useradd --system --gid "$USER_NAME" --home-dir "$USER_HOME" --no-create-home --shell /usr/sbin/nologin \
      --comment "CloudOps panel (unprivileged)" "$USER_NAME"
    ok "created user $USER_NAME (system, no login shell, home $USER_HOME)"
  fi

  local entry path owner mode
  for entry in "${DIRS[@]}"; do
    read -r path owner mode <<<"$entry"
    install -d -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$path"
    ok "directory $path ($owner $mode)"
  done

  install_file "$PACKAGING_DIR/tmpfiles.conf" "$TMPFILES" 0644 || true
  install_file "$PACKAGING_DIR/logrotate.conf" "$LOGROTATE" 0644 || true
  systemd-tmpfiles --create "$TMPFILES"
  ok "/run/cloudops prepared"

  if install_file "$BINARY" "$AGENT_BIN" 0755; then changed=1; fi
  if [[ -f $CONFIG ]]; then
    ok "$CONFIG kept (existing configuration is never overwritten)"
  else
    install -m 0600 -o root -g root "$PACKAGING_DIR/agent.json" "$CONFIG"
    ok "installed default $CONFIG (0600)"
  fi
  "$AGENT_BIN" check-config --config "$CONFIG" >/dev/null || die "configuration invalid"

  if install_file "$PACKAGING_DIR/cloudops-agent.service" "$UNIT" 0644; then changed=1; systemctl daemon-reload; fi
  systemctl enable cloudops-agent.service >/dev/null 2>&1
  if ((changed)) || ! systemctl is-active --quiet cloudops-agent.service; then
    systemctl restart cloudops-agent.service
    ok "cloudops-agent.service (re)started"
  else
    ok "cloudops-agent.service already running this binary"
  fi
  local waited=0
  while [[ ! -S $SOCKET ]] && ((waited < 50)); do sleep 0.1; waited=$((waited + 1)); done

  # Daily certificate renewal (tls.renew through the socket); nothing to renew is a no-op.
  local timers=0
  if install_file "$PACKAGING_DIR/cloudops-tls-renew.service" "$RENEW_SERVICE" 0644; then timers=1; fi
  if install_file "$PACKAGING_DIR/cloudops-tls-renew.timer" "$RENEW_TIMER" 0644; then timers=1; fi
  if ((timers)); then systemctl daemon-reload; fi
  systemctl enable --now cloudops-tls-renew.timer >/dev/null 2>&1
  ok "cloudops-tls-renew.timer enabled"

  snapshot "$SNAP/after"
  if cmp -s "$SNAP/before/nginx" "$SNAP/after/nginx"; then ok "/etc/nginx unchanged"; else bad "/etc/nginx CHANGED"; fi
  if cmp -s "$SNAP/before/firewall" "$SNAP/after/firewall"; then ok "firewall unchanged"; else bad "firewall CHANGED"; fi
  if cmp -s "$SNAP/before/listeners" "$SNAP/after/listeners"; then ok "no new network listener"; else bad "network listeners changed"; fi
}

verify() {
  section "Verify"
  local st
  if [[ -x $AGENT_BIN ]]; then ok "$AGENT_BIN $("$AGENT_BIN" version)"; else bad "$AGENT_BIN missing"; fi
  if systemctl is-active --quiet cloudops-agent.service; then ok "cloudops-agent.service active"; else bad "cloudops-agent.service not active"; fi
  if systemctl is-enabled --quiet cloudops-agent.service; then ok "cloudops-agent.service enabled"; else bad "cloudops-agent.service not enabled"; fi
  if [[ $(systemctl show -p NoNewPrivileges --value cloudops-agent.service) == yes ]]; then ok "NoNewPrivileges=yes"; else bad "NoNewPrivileges not set"; fi
  if systemctl is-enabled --quiet cloudops-tls-renew.timer && systemctl is-active --quiet cloudops-tls-renew.timer; then
    ok "cloudops-tls-renew.timer enabled and active"
  else
    bad "cloudops-tls-renew.timer not enabled and active"
  fi
  if [[ -S $SOCKET ]]; then
    st=$(stat -c '%U:%G %a' "$SOCKET")
    if [[ $st == "root:$USER_NAME 660" ]]; then ok "socket $SOCKET $st"; else bad "socket $SOCKET is $st, expected root:$USER_NAME 660"; fi
  else
    bad "socket $SOCKET missing"
  fi
  st=$(stat -c '%U:%G %a' "$CONFIG" 2>/dev/null || echo missing)
  if [[ $st == "root:root 600" ]]; then ok "$CONFIG $st"; else bad "$CONFIG is $st"; fi
  if ss -H -ltnup 2>/dev/null | grep -q cloudops-agent; then bad "the agent listens on a network port"; else ok "the agent has no network listener (Unix socket only)"; fi
  if setpriv --reuid="$USER_NAME" --regid="$USER_NAME" --init-groups "$AGENT_BIN" call system.prerequisites.read >/dev/null 2>&1; then
    ok "the panel user can call system.prerequisites.read"
  else
    bad "the panel user cannot call system.prerequisites.read"
  fi
  if setpriv --reuid=nobody --regid=nogroup --clear-groups "$AGENT_BIN" call system.prerequisites.read >/dev/null 2>&1; then
    bad "user nobody reached the agent"
  else
    ok "user nobody cannot reach the agent"
  fi
  st=$(stat -c '%U:%G %a' /var/lib/cloudops/manifest.json 2>/dev/null || echo missing)
  if [[ $st == "root:root 644" ]]; then ok "manifest $st"; else bad "manifest is $st"; fi
  ((FAILS == 0)) || die "$FAILS check(s) failed"
  ok "agent installation verified"
}

main() {
  parse_args "$@"
  preflight
  case $MODE in
    dry-run)
      section "Plan (nothing is changed)"
      plan "group and user $USER_NAME (system, /usr/sbin/nologin, home $USER_HOME, no home created)"
      local entry
      for entry in "${DIRS[@]}"; do plan "directory $entry"; done
      plan "$TMPFILES -> /run/cloudops, /run/cloudops/php (0755 root)"
      plan "$LOGROTATE (root-written CloudOps logs; applications' own logs: /etc/logrotate.d/cloudops-<slug>, by the agent)"
      plan "$AGENT_BIN <- $BINARY (0755 root)"
      plan "$CONFIG (0600 root) only if absent"
      plan "$UNIT, enable and start cloudops-agent.service"
      plan "$RENEW_SERVICE and $RENEW_TIMER (daily tls.renew), enable the timer"
      info "not touched: /etc/nginx, firewall, port 443, packages, MySQL, applications"
      ;;
    apply) apply; verify ;;
    verify) verify ;;
  esac
}

main "$@"
