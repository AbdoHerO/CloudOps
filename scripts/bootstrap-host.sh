#!/usr/bin/env bash
# shellcheck disable=SC2016  # single-quoted dpkg-query and awk programs are not shell expansions
# =============================================================================================
# CloudOps - host runtime bootstrap (V1)
# =============================================================================================
#
# Infrastructure-layer tooling for the CloudOps server (decision D-19, approved 2026-10-08).
# It installs the host runtime CloudOps needs on a clean Ubuntu 24.04 ARM64 server, and nothing
# else. The owner runs it manually over SSH after reviewing it. The CloudOps agent never runs it
# and never installs packages.
#
# Installs
#   PHP 8.3 CLI + FPM + the extensions Laravel needs     Ubuntu's own repositories
#   MySQL 8.0, loopback only                             Ubuntu's own repositories
#   Node.js 24 LTS (build-time only)                     NodeSource, the ONLY repository added
#   Composer 2 at /usr/local/bin/composer                official installer, signature checked
#   A 4 GiB swap file, vm.swappiness = 10
#
# Never
#   installs Docker, Docker Compose, Jenkins, Dockhand, Portainer, PostgreSQL, Apache or MariaDB;
#   touches /etc/nginx, the host firewall or port 443; creates CloudOps users, directories,
#   PHP-FPM pools, Nginx sites, databases or the agent; generates, reads or prints a secret;
#   reboots; restarts a service it did not install.
#
# Usage: run as root, from a file (never piped through stdin)
#   sudo bash bootstrap-host.sh --dry-run    preflight and the exact plan; changes nothing
#   sudo bash bootstrap-host.sh --apply      performs the installation; safe to re-run
#   sudo bash bootstrap-host.sh --verify     read-only check of the end state
#
# Review notes, per-step rollback and the pre-flight checklist: docs/BOOTSTRAP.md
# =============================================================================================

set -Eeuo pipefail
shopt -s inherit_errexit 2>/dev/null || { echo "bash >= 4.4 is required" >&2; exit 1; }
umask 022
export LC_ALL=C
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

readonly BOOTSTRAP_VERSION="1.0.0"

# --- Target host ----------------------------------------------------------------------------
readonly EXPECTED_OS_ID="ubuntu"
readonly EXPECTED_OS_VERSION="24.04"
readonly EXPECTED_DPKG_ARCH="arm64"
readonly EXPECTED_UNAME_ARCH="aarch64"

# --- Runtime versions (approved decisions, sections 3-6) -------------------------------------
readonly PHP_VERSION="8.3"
readonly MYSQL_SERIES="8.0"
readonly NODE_MAJOR="24"            # LTS, supported until 2028-04-30 (owner decision 2026-10-08)
readonly COMPOSER_MAJOR="2"

# --- Swap (approved decisions, section 7) ---------------------------------------------------
readonly SWAP_FILE="/swapfile"
readonly SWAP_SIZE_GIB=4
readonly SWAPPINESS=10
readonly MIN_FREE_GIB=10            # free space required on / in addition to the swap file

# --- NodeSource: the only repository this script adds ---------------------------------------
readonly NODESOURCE_URI="https://deb.nodesource.com/node_${NODE_MAJOR}.x"
readonly NODESOURCE_KEY_URL="https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key"
# Primary key fingerprint of "NSolid <nsolid-gpg@nodesource.com>", checked on 2026-10-08 against
# the published key and against the signature of the node_24.x InRelease. Any other key is refused.
readonly NODESOURCE_KEY_FPR="6F71F525282841EEDAF851B42F59B5F99B1BE0B4"
readonly NODESOURCE_KEYRING="/etc/apt/keyrings/nodesource.gpg"
readonly NODESOURCE_SOURCES="/etc/apt/sources.list.d/nodesource.sources"
readonly NODESOURCE_PIN="/etc/apt/preferences.d/nodesource-cloudops"

# --- Composer -------------------------------------------------------------------------------
readonly COMPOSER_INSTALLER_URL="https://getcomposer.org/installer"
readonly COMPOSER_SIG_URL="https://composer.github.io/installer.sig"
readonly COMPOSER_BIN="/usr/local/bin/composer"

# --- Other paths ----------------------------------------------------------------------------
readonly SYSCTL_DROPIN="/etc/sysctl.d/99-cloudops-bootstrap.conf"
readonly LOG_ROOT="/var/log/cloudops-bootstrap"
readonly LOCK_FILE="/run/lock/cloudops-bootstrap.lock"
readonly DISTRO_FPM_UNIT="php${PHP_VERSION}-fpm.service"

# Paths and users the bootstrap must NOT create: they belong to later phases.
readonly CLOUDOPS_PATHS=(/srv/cloudops /etc/cloudops /var/lib/cloudops /var/log/cloudops
  /run/cloudops /etc/nginx/conf.d/zz-cloudops.conf)

# --- Packages -------------------------------------------------------------------------------
readonly BASE_PACKAGES=(ca-certificates curl gnupg openssl git unzip)
readonly PHP_PACKAGES=(
  "php${PHP_VERSION}-cli" "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-common"
  "php${PHP_VERSION}-opcache" "php${PHP_VERSION}-readline"
  "php${PHP_VERSION}-curl" "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml"
  "php${PHP_VERSION}-mysql" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-bcmath"
  "php${PHP_VERSION}-intl" "php${PHP_VERSION}-gd"
)
readonly MYSQL_PACKAGES=(mysql-server)
readonly NODE_PACKAGES=(nodejs)

# PHP modules that must be loaded afterwards, named as `php -m` prints them.
#   Laravel's documented server requirements, plus the MySQL PDO driver:
readonly PHP_MODULES_REQUIRED=(ctype curl dom fileinfo filter hash mbstring openssl pcre PDO
  pdo_mysql session tokenizer xml)
#   Commonly needed by Laravel applications and their packages:
readonly PHP_MODULES_COMMON=(bcmath intl zip gd "Zend OPcache")
#   CLI only: pcntl lets queue workers finish their job on SIGTERM; readline serves tinker.
readonly PHP_MODULES_CLI_ONLY=(pcntl readline)

# Never on this server (approved decisions, section 8), plus anything that would mean a second
# web server, a second database engine or NodeSource's other runtime.
readonly FORBIDDEN_PACKAGE_RE='^(docker|docker\.io|docker-ce.*|docker-compose.*|docker-buildx.*|containerd.*|podman|jenkins|postgresql.*|apache2.*|libapache2-mod-php.*|mariadb-.*|nsolid.*)$'
readonly FORBIDDEN_SOURCE_RE='ondrej|sury\.org|download\.docker\.com|pkg\.jenkins\.io|apt\.postgresql\.org|mariadb\.org|nginx\.org'

# --- State ----------------------------------------------------------------------------------
SCRIPT_PATH=""
MODE=""
TMP_DIR=""
RUN_DIR=""
CURRENT_STEP="startup"
CHECK_FAIL=0
CHECK_WARN=0
FILE_CHANGED=0

# =============================================================================================
# Output
# =============================================================================================
section() { printf '\n== %s ==\n' "$*"; }
step()    { CURRENT_STEP=$*; printf '\n-- %s\n' "$*"; }
ok()      { printf '  [ ok ] %s\n' "$*"; }
bad()     { printf '  [FAIL] %s\n' "$*"; CHECK_FAIL=$((CHECK_FAIL + 1)); }
warn()    { printf '  [warn] %s\n' "$*"; CHECK_WARN=$((CHECK_WARN + 1)); }
info()    { printf '  [info] %s\n' "$*"; }
plan()    { printf '  [plan] %s\n' "$*"; }
indent()  { if [[ -n $1 ]]; then printf '           %s\n' "${1//$'\n'/$'\n'           }"; fi; }
die()     { printf '\n[ABORT] %s\n' "$*" >&2; exit 1; }

count_lines() { if [[ -z $1 ]]; then echo 0; else wc -l <<<"$1" | tr -d ' '; fi; }

on_error() {
  local rc=$? line=$1
  trap - ERR
  printf '\n[FAIL] Step "%s" failed (exit %s) at line %s: %s\n' \
    "$CURRENT_STEP" "$rc" "$line" "$BASH_COMMAND" >&2
  printf '       Nothing after this step was attempted; the host is in the state reached so far.\n' >&2
  if [[ $MODE == apply ]]; then
    printf '       Every step is idempotent: fix the cause, then run --apply again.\n' >&2
    printf '       Per-step rollback: docs/BOOTSTRAP.md, section "Rollback".\n' >&2
    if [[ -n $RUN_DIR ]]; then printf '       Log and snapshots: %s\n' "$RUN_DIR" >&2; fi
  fi
  exit "$rc"
}

cleanup() {
  if [[ -n $TMP_DIR && -d $TMP_DIR ]]; then rm -rf -- "$TMP_DIR"; fi
}

trap 'on_error $LINENO' ERR
trap cleanup EXIT

usage() {
  sed -n '/^# Usage:/,/^# Review notes/p' "${SCRIPT_PATH:-${BASH_SOURCE[0]}}" | sed 's/^# \{0,1\}//'
}

# =============================================================================================
# Helpers
# =============================================================================================
pkg_installed() {
  [[ $(dpkg-query -W -f='${db:Status-Abbrev}' "$1" 2>/dev/null || true) == ii* ]]
}

pkg_version() {
  dpkg-query -W -f='${Version}' "$1" 2>/dev/null || true
}

missing_packages() {
  local pkg
  for pkg in "$@"; do
    if ! pkg_installed "$pkg"; then printf '%s\n' "$pkg"; fi
  done
}

installed_packages() {
  dpkg-query -W -f='${db:Status-Abbrev}\t${Package}\n' | awk -F'\t' '$1 ~ /^ii/ {print $2}'
}

apt_get() {
  DEBIAN_FRONTEND=noninteractive NEEDRESTART_SUSPEND=1 NEEDRESTART_MODE=l \
    APT_LISTCHANGES_FRONTEND=none \
    apt-get -q -y -o DPkg::Lock::Timeout=600 \
      -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "$@" </dev/null
}

# Simulation only: takes no lock and, with the caches disabled, writes nothing.
apt_simulate() {
  apt-get -s -q -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache= \
    --no-install-recommends "$@" </dev/null
}

apt_candidate() {
  apt-cache policy "$1" 2>/dev/null | awk '$1 == "Candidate:" {print $2}'
}

fetch() {
  curl -fsSL --proto '=https' --tlsv1.2 --max-time 60 "$@"
}

is_loopback() {
  [[ $1 == 127.* || $1 == "[::1]:"* ]]
}

swap_active() {
  swapon --show=NAME --noheadings 2>/dev/null | grep -Fxq -- "$1"
}

nodesource_configured() {
  [[ -f $NODESOURCE_SOURCES && -f $NODESOURCE_KEYRING && -f $NODESOURCE_PIN ]]
}

# Runs a command as `nobody` with a private, throw-away HOME. Used for everything that executes
# downloaded PHP or JavaScript, so none of it ever runs as root.
as_nobody() {
  local home
  home=$(mktemp -d "${TMP_DIR}/nobody.XXXXXX")
  chown nobody:nogroup "$home"
  runuser -u nobody -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$home" \
    COMPOSER_HOME="$home/.composer" COMPOSER_CACHE_DIR="$home/.cache/composer" \
    npm_config_cache="$home/.npm" "$@" </dev/null
}

# Writes CONTENT to PATH atomically, root-owned, with MODE. Sets FILE_CHANGED=1 when the file
# was created or replaced, 0 when it already had exactly this content. A replaced file is kept
# in the run directory.
write_managed_file() {
  local path=$1 mode=$2 content=$3 tmp
  if [[ -f $path && $(cat -- "$path") == "$content" ]]; then
    FILE_CHANGED=0
    return 0
  fi
  if [[ -f $path && -n $RUN_DIR ]]; then cp -p -- "$path" "$RUN_DIR/${path##*/}.previous"; fi
  install -d -m 0755 -o root -g root "$(dirname -- "$path")"
  tmp=$(mktemp "${path}.tmp.XXXXXX")
  printf '%s\n' "$content" >"$tmp"
  chown root:root "$tmp"
  chmod "$mode" "$tmp"
  mv -f -- "$tmp" "$path"
  FILE_CHANGED=1
}

nodesource_sources_content() {
  cat <<EOF
# Managed by scripts/bootstrap-host.sh (CloudOps repository): infrastructure layer, D-19.
# Node.js ${NODE_MAJOR} LTS for build steps only. ${NODESOURCE_PIN} lets only the
# nodejs package come from this repository.
Types: deb
URIs: ${NODESOURCE_URI}
Suites: nodistro
Components: main
Architectures: ${EXPECTED_DPKG_ARCH}
Signed-By: ${NODESOURCE_KEYRING}
EOF
}

nodesource_pin_content() {
  cat <<'EOF'
Explanation: Managed by scripts/bootstrap-host.sh (CloudOps repository).
Explanation: Only nodejs may be installed from NodeSource, and it wins over Ubuntu's Node 18.
Package: nodejs
Pin: origin deb.nodesource.com
Pin-Priority: 600

Explanation: Nothing else from NodeSource may ever be installed.
Package: *
Pin: origin deb.nodesource.com
Pin-Priority: -1
EOF
}

sysctl_content() {
  cat <<EOF
# Managed by scripts/bootstrap-host.sh (CloudOps repository): infrastructure layer, D-19.
# Prefer RAM; use swap only under pressure (Composer and npm builds).
vm.swappiness = ${SWAPPINESS}
EOF
}

# Downloads the NodeSource key into TMP_DIR, refuses it unless it is exactly one key with the
# expected fingerprint, and leaves a binary keyring at $TMP_DIR/nodesource.gpg.
fetch_nodesource_keyring() {
  local armored="$TMP_DIR/nodesource.asc" gnupg="$TMP_DIR/gnupg" listing fpr keys
  if ! fetch -o "$armored" "$NODESOURCE_KEY_URL"; then
    bad "could not download the NodeSource key from ${NODESOURCE_KEY_URL}"
    return 1
  fi
  install -d -m 0700 "$gnupg"
  listing=$(gpg --homedir "$gnupg" --batch --quiet --show-keys --with-colons "$armored" 2>/dev/null || true)
  keys=$(awk -F: '$1 == "pub"' <<<"$listing" | wc -l | tr -d ' ')
  fpr=$(awk -F: '$1 == "fpr" && !seen {print $10; seen = 1}' <<<"$listing")
  if [[ $keys != 1 || $fpr != "$NODESOURCE_KEY_FPR" ]]; then
    bad "NodeSource key refused: ${keys} key(s), fingerprint ${fpr:-unreadable}; expected ${NODESOURCE_KEY_FPR}"
    return 1
  fi
  ok "NodeSource signing key verified: ${NODESOURCE_KEY_FPR}"
  gpg --homedir "$gnupg" --batch --yes --dearmor --output "$TMP_DIR/nodesource.gpg" "$armored"
}

# Downloads the Composer installer into DIR and checks it against the published SHA-384. The
# installer is never executed here.
fetch_composer_installer() {
  local dir=$1 expected actual
  expected=$(fetch "$COMPOSER_SIG_URL" | tr -d '[:space:]' || true)
  if ! fetch -o "$dir/composer-setup.php" "$COMPOSER_INSTALLER_URL"; then
    bad "could not download the Composer installer"
    return 1
  fi
  actual=$(sha384sum "$dir/composer-setup.php" | awk '{print $1}')
  if [[ -z $expected || $expected != "$actual" ]]; then
    bad "Composer installer signature mismatch; refusing to use it"
    return 1
  fi
  ok "Composer installer matches its published SHA-384 (${actual:0:16}...)"
}

composer_version() {
  as_nobody "$COMPOSER_BIN" --version --no-ansi --no-interaction 2>/dev/null \
    | sed -n 's/^Composer version \([0-9][0-9.]*\).*/\1/p' || true
}

# =============================================================================================
# Preflight: read-only. Every check runs; the caller decides whether a failure is fatal.
# =============================================================================================
preflight() {
  section "Preflight (read-only)"
  local id version_id need avail fstype pkgs forbidden other_php

  # shellcheck source=/dev/null
  id=$(. /etc/os-release && echo "${ID:-}")
  # shellcheck source=/dev/null
  version_id=$(. /etc/os-release && echo "${VERSION_ID:-}")
  if [[ $id == "$EXPECTED_OS_ID" && $version_id == "$EXPECTED_OS_VERSION" ]]; then
    ok "OS: Ubuntu ${version_id}"
  else
    bad "OS is '${id} ${version_id}'; this script supports only ${EXPECTED_OS_ID} ${EXPECTED_OS_VERSION}"
  fi

  if [[ $(dpkg --print-architecture) == "$EXPECTED_DPKG_ARCH" && $(uname -m) == "$EXPECTED_UNAME_ARCH" ]]; then
    ok "architecture: ${EXPECTED_DPKG_ARCH} (${EXPECTED_UNAME_ARCH})"
  else
    bad "architecture is $(dpkg --print-architecture)/$(uname -m); expected ${EXPECTED_DPKG_ARCH}/${EXPECTED_UNAME_ARCH}"
  fi

  if [[ -d /run/systemd/system ]]; then ok "init: systemd"; else bad "systemd is not PID 1"; fi
  if systemd-detect-virt --quiet --container 2>/dev/null; then
    bad "running inside a container; this script targets the VM itself"
  else
    ok "not inside a container"
  fi

  local tool missing_tools=()
  for tool in curl gpg sha256sum sha384sum runuser flock fallocate mkswap swapon findmnt ss \
    systemctl dpkg-query apt-get apt-cache install; do
    command -v "$tool" >/dev/null 2>&1 || missing_tools+=("$tool")
  done
  if ((${#missing_tools[@]} == 0)); then ok "required tools present"; else bad "missing tools: ${missing_tools[*]}"; fi

  need=$MIN_FREE_GIB
  if ! swap_active "$SWAP_FILE" && [[ ! -e $SWAP_FILE ]]; then need=$((need + SWAP_SIZE_GIB)); fi
  avail=$(df -BG --output=avail / | tail -n 1 | tr -dc '0-9')
  if ((avail >= need)); then ok "disk: ${avail} GiB free on / (need ${need})"; else bad "disk: ${avail} GiB free on /, need ${need}"; fi

  fstype=$(findmnt -no FSTYPE /)
  case $fstype in
    ext4 | xfs) ok "root filesystem: ${fstype} (swap file supported)" ;;
    *) bad "root filesystem is ${fstype}; the swap-file step supports ext4 and xfs only" ;;
  esac

  if [[ -z $(dpkg --audit 2>&1) ]]; then ok "dpkg: no half-installed packages"; else bad "dpkg --audit reports problems; fix them first"; fi

  pkgs=$(installed_packages)
  forbidden=$(grep -E "$FORBIDDEN_PACKAGE_RE" <<<"$pkgs" || true)
  if [[ -z $forbidden ]]; then
    ok "none of Docker, Compose, containerd, Jenkins, PostgreSQL, Apache, MariaDB installed"
  else
    bad "forbidden packages are installed: $(tr '\n' ' ' <<<"$forbidden")"
  fi
  if command -v docker >/dev/null 2>&1 || getent group docker >/dev/null 2>&1; then
    bad "a docker binary or a docker group exists; this server must have no Docker"
  fi
  other_php=$(grep -E '^php[0-9]+\.[0-9]+-' <<<"$pkgs" | grep -vE "^php${PHP_VERSION//./\\.}-" || true)
  if [[ -z $other_php ]]; then ok "no PHP version other than ${PHP_VERSION}"; else bad "other PHP versions installed: $(tr '\n' ' ' <<<"$other_php")"; fi

  check_apt_sources

  if ! pkg_installed "mysql-server-${MYSQL_SERIES}" && [[ -n $(ss -H -ltn '( sport = :3306 or sport = :33060 )') ]]; then
    bad "something already listens on 3306/33060 and it is not this MySQL"
  fi
  if [[ -n $(ss -H -ltnu '( sport = :443 )') ]]; then
    warn "something listens on 443; this script does not touch it"
  else
    ok "nothing listens on 443"
  fi

  if pkg_installed nginx && systemctl is-active --quiet nginx; then
    ok "native Nginx present and active (CloudForge-owned; not touched)"
  else
    warn "native Nginx is not installed or not active; CloudOps will need it (CloudForge provides it)"
  fi

  if [[ -f /var/run/reboot-required ]]; then warn "a reboot is pending; this script never reboots"; fi

  check_endpoint "NodeSource ${NODE_MAJOR}.x repository" "${NODESOURCE_URI}/dists/nodistro/Release"
  check_endpoint "Composer installer" "$COMPOSER_INSTALLER_URL"
  check_endpoint "Composer installer signature" "$COMPOSER_SIG_URL"
}

check_apt_sources() {
  local f name unknown=0 forbidden
  forbidden=$(grep -RIlE "$FORBIDDEN_SOURCE_RE" /etc/apt/sources.list /etc/apt/sources.list.d 2>/dev/null || true)
  if [[ -n $forbidden ]]; then bad "forbidden repository configured in: $(tr '\n' ' ' <<<"$forbidden")"; fi
  for f in /etc/apt/sources.list.d/*; do
    [[ -e $f ]] || continue
    name=${f##*/}
    case $name in
      ubuntu.sources) ;;
      "${NODESOURCE_SOURCES##*/}") info "NodeSource repository already configured (earlier run)" ;;
      *) bad "unexpected apt source file: ${f}"; unknown=1 ;;
    esac
  done
  if grep -vE '^[[:space:]]*(#|$)' /etc/apt/sources.list 2>/dev/null | grep -vqE 'ubuntu\.com'; then
    bad "/etc/apt/sources.list has non-Ubuntu entries"
    unknown=1
  fi
  if [[ -z $forbidden && $unknown -eq 0 ]]; then ok "apt sources: Ubuntu's own (plus NodeSource if already added)"; fi
}

check_endpoint() {
  local label=$1 url=$2
  if curl -fsS --proto '=https' --max-time 20 -o /dev/null "$url"; then ok "reachable: ${label}"; else bad "unreachable: ${label} (${url})"; fi
}

current_state() {
  section "Current state"
  local v
  v=$(pkg_version "php${PHP_VERSION}-fpm"); info "PHP ${PHP_VERSION} FPM : ${v:-not installed}"
  v=$(pkg_version "mysql-server-${MYSQL_SERIES}"); info "MySQL ${MYSQL_SERIES}   : ${v:-not installed}"
  v=$(pkg_version nodejs); info "Node.js     : ${v:-not installed}"
  if [[ -x $COMPOSER_BIN ]]; then info "Composer    : ${COMPOSER_BIN} present"; else info "Composer    : not installed"; fi
  v=$(swapon --show=NAME,SIZE --noheadings 2>/dev/null | tr '\n' ' ' || true); info "Swap        : ${v:-none}"
  info "Swappiness  : $(sysctl -n vm.swappiness)"
}

# =============================================================================================
# Dry run: preflight + the exact plan. Writes nothing outside a private temporary directory
# that is removed on exit.
# =============================================================================================
run_dry_run() {
  preflight
  local preflight_failures=$CHECK_FAIL
  current_state
  section "Plan (a dry run executes none of this)"

  # Swap
  if swap_active "$SWAP_FILE"; then
    info "swap: ${SWAP_FILE} already active; no change"
  elif [[ -n $(swapon --show=NAME --noheadings 2>/dev/null) ]]; then
    warn "swap: another swap device is active; ${SWAP_FILE} would not be added"
  elif [[ -e $SWAP_FILE ]]; then
    bad "swap: ${SWAP_FILE} exists but is not active swap; --apply would stop"
  else
    plan "swap: create ${SWAP_FILE} (${SWAP_SIZE_GIB} GiB, root:root 0600), enable it, add one line to /etc/fstab"
  fi
  plan "sysctl: vm.swappiness $(sysctl -n vm.swappiness) -> ${SWAPPINESS}, persisted in ${SYSCTL_DROPIN}"

  # NodeSource
  local release latest
  if fetch_nodesource_keyring; then
    if nodesource_configured && cmp -s "$TMP_DIR/nodesource.gpg" "$NODESOURCE_KEYRING"; then
      info "NodeSource repository already configured with this key"
    else
      plan "apt repository: add ${NODESOURCE_URI} nodistro main (arm64 only), signed by the key above"
      plan "  files: ${NODESOURCE_KEYRING}, ${NODESOURCE_SOURCES}, ${NODESOURCE_PIN}"
      plan "  pin: only 'nodejs' may come from NodeSource; everything else from it is refused"
    fi
  fi
  release=$(fetch "${NODESOURCE_URI}/dists/nodistro/Release" || true)
  if grep -Eq '^Architectures:.*\barm64\b' <<<"$release"; then
    ok "NodeSource publishes ${NODE_MAJOR}.x for arm64"
  else
    bad "NodeSource ${NODE_MAJOR}.x does not list arm64"
  fi
  latest=$(fetch "${NODESOURCE_URI}/dists/nodistro/main/binary-${EXPECTED_DPKG_ARCH}/Packages" \
    | awk '/^Package: / {p = ($2 == "nodejs")} p && /^Version: / {print $2}' | sort -V | tail -n 1 || true)
  if [[ $latest == "${NODE_MAJOR}".* ]]; then
    ok "nodejs ${latest} is the newest ${NODE_MAJOR}.x for arm64 (npm is bundled)"
  else
    bad "no nodejs ${NODE_MAJOR}.x for arm64 found in the NodeSource index"
  fi

  # Ubuntu packages, simulated against the current package lists
  local -a missing
  mapfile -t missing < <(missing_packages "${BASE_PACKAGES[@]}" "${PHP_PACKAGES[@]}" "${MYSQL_PACKAGES[@]}")
  if nodesource_configured && ! pkg_installed nodejs; then missing+=(nodejs); fi
  if ((${#missing[@]} == 0)); then
    info "packages: everything already installed"
  else
    local sim lists_age
    lists_age=$(find /var/lib/apt/lists -maxdepth 1 -name '*InRelease' -printf '%TY-%Tm-%Td %TH:%TM\n' 2>/dev/null | sort | tail -n 1 || true)
    plan "packages: apt-get install --no-install-recommends ${missing[*]}"
    info "simulated against package lists from ${lists_age:-unknown} UTC; --apply refreshes them first, so patch versions may be newer"
    sim=$(apt_simulate install "${missing[@]}")
    print_plan "$sim"
    guard_plan "$sim"
    gate "php${PHP_VERSION}-fpm" "${PHP_VERSION}."
    gate "mysql-server-${MYSQL_SERIES}" "${MYSQL_SERIES}."
  fi

  # Services
  plan "service mysql.service: enabled and started by the mysql-server package"
  plan "service ${DISTRO_FPM_UNIT}: started by its package, then STOPPED and DISABLED (not masked)."
  plan "  CloudOps runs its own PHP-FPM masters (D-05); the distro master is not the CloudOps runtime"
  plan "no other service is enabled, disabled, started, stopped or restarted (needrestart: list only)"

  # MySQL
  plan "MySQL: Ubuntu defaults kept (127.0.0.1:3306, X Protocol on 127.0.0.1:33060); verified, not edited"
  plan "MySQL: root keeps Ubuntu's default auth_socket login, so no root password exists"
  info "the mysql-server package itself creates 'debian-sys-maint'@'localhost' with a random"
  info "password in /etc/mysql/debian.cnf (root:root 0600); this script never reads or prints it"

  # Composer
  if [[ -x $COMPOSER_BIN ]]; then
    info "Composer: ${COMPOSER_BIN} already present ($(composer_version))"
  else
    local work
    work=$(mktemp -d "${TMP_DIR}/composer.XXXXXX")
    if fetch_composer_installer "$work"; then
      plan "Composer: run the verified installer as 'nobody' in a temporary directory (--${COMPOSER_MAJOR}),"
      plan "  then install the binary as ${COMPOSER_BIN} (root:root 0755). It is never run as root."
    fi
  fi

  section "Not changed by --apply"
  info "host firewall: no rule added or removed; port 443 stays closed"
  info "/etc/nginx: not touched (CloudForge-owned)"
  info "not created: ${CLOUDOPS_PATHS[*]}"
  info "not created: Linux users 'cloudops' or 'co-*', PHP-FPM pools, Nginx sites, databases, the agent"
  info "secrets generated by this script: none"

  section "Dry-run result"
  if ((CHECK_FAIL > 0)); then
    die "${CHECK_FAIL} problem(s) found (${preflight_failures} in preflight). --apply would stop. Nothing was changed."
  fi
  ok "no blocking problem found; ${CHECK_WARN} warning(s). Nothing was changed."
}

print_plan() {
  local sim=$1 line new=0 upgraded=0
  local re_upgrade='^Inst ([^ ]+) \[([^]]+)\] \(([^ ]+)'
  local re_new='^Inst ([^ ]+) \(([^ ]+)'
  while IFS= read -r line; do
    if [[ $line =~ $re_upgrade ]]; then
      printf '           upgrade  %-34s %s -> %s\n' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}" "${BASH_REMATCH[3]}"
      upgraded=$((upgraded + 1))
    elif [[ $line =~ $re_new ]]; then
      printf '           install  %-34s %s\n' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}"
      new=$((new + 1))
    fi
  done <<<"$sim"
  info "${new} package(s) to install, ${upgraded} installed package(s) upgraded as dependencies"
}

# Refuses a plan that removes anything, touches Nginx, or brings in a forbidden package.
guard_plan() {
  local sim=$1 line name
  while IFS= read -r line; do
    case $line in
      Remv\ *) bad "apt would REMOVE a package: ${line}" ;;
      Inst\ *)
        name=${line#Inst }
        name=${name%% *}
        if [[ $name =~ $FORBIDDEN_PACKAGE_RE ]]; then
          bad "forbidden package in the plan: ${name}"
        elif [[ $name == nginx* ]]; then
          bad "the plan would change the CloudForge-owned Nginx package ${name}"
        elif [[ $name == php* && $name != php-common && $name != "php${PHP_VERSION}-"* ]]; then
          bad "unexpected PHP package in the plan: ${name}"
        elif [[ $name == nodejs && $line != *nodesource* ]]; then
          bad "nodejs would not come from NodeSource: ${line}"
        fi
        ;;
    esac
  done <<<"$sim"
}

gate() {
  local pkg=$1 prefix=$2 must_contain=${3:-} cand
  cand=$(apt_candidate "$pkg")
  if [[ $cand == "$prefix"* && (-z $must_contain || $cand == *"$must_contain"*) ]]; then
    ok "version gate: ${pkg} ${cand}"
  else
    bad "version gate: ${pkg} candidate is '${cand:-none}', expected ${prefix}x${must_contain:+ from ${must_contain}}"
  fi
}

# =============================================================================================
# Apply
# =============================================================================================
run_apply() {
  preflight
  ((CHECK_FAIL == 0)) || die "Preflight failed (${CHECK_FAIL} problem(s)). Nothing was changed."

  exec 9>"$LOCK_FILE"
  flock -n 9 || die "Another bootstrap run holds ${LOCK_FILE}."

  install -d -m 0700 -o root -g root "$LOG_ROOT"
  RUN_DIR="${LOG_ROOT}/$(date -u +%Y%m%dT%H%M%SZ)"
  install -d -m 0700 -o root -g root "$RUN_DIR"
  exec > >(tee -a "$RUN_DIR/bootstrap.log") 2>&1
  section "Apply"
  info "log and snapshots: ${RUN_DIR}"

  step "Snapshot before"
  snapshot "$RUN_DIR/before"
  ok "saved"

  apply_swap
  apply_nodesource_repo

  step "Refresh package lists"
  apt_get update
  ok "package lists refreshed"

  step "Version gates"
  gate "php${PHP_VERSION}-fpm" "${PHP_VERSION}."
  gate "mysql-server-${MYSQL_SERIES}" "${MYSQL_SERIES}."
  gate nodejs "${NODE_MAJOR}." nodesource
  ((CHECK_FAIL == 0)) || die "A version gate failed. No package was installed."

  apply_packages
  apply_distro_fpm
  apply_composer

  CHECK_FAIL=0
  CHECK_WARN=0
  run_checks

  step "Snapshot after"
  snapshot "$RUN_DIR/after"
  ok "saved"
  compare_snapshots

  section "Result"
  report_restarts
  if ((CHECK_FAIL > 0)); then
    die "Bootstrap finished with ${CHECK_FAIL} failed check(s); see above. Reports: ${RUN_DIR}"
  fi
  ok "bootstrap complete; ${CHECK_WARN} warning(s). Reports: ${RUN_DIR}"
  info "next: nothing. The agent, the panel and port 443 each wait for their own approved phase."
}

apply_swap() {
  step "Swap (${SWAP_SIZE_GIB} GiB at ${SWAP_FILE})"
  if swap_active "$SWAP_FILE"; then
    ok "${SWAP_FILE} already active"
  elif [[ -n $(swapon --show=NAME --noheadings 2>/dev/null) ]]; then
    warn "another swap device is active; not adding ${SWAP_FILE}: $(swapon --show=NAME --noheadings | tr '\n' ' ')"
  elif [[ -e $SWAP_FILE ]]; then
    die "${SWAP_FILE} exists but is not active swap. Inspect it; this script does not overwrite it."
  else
    (umask 077 && { fallocate -l "${SWAP_SIZE_GIB}G" "$SWAP_FILE" ||
      dd if=/dev/zero of="$SWAP_FILE" bs=1M count=$((SWAP_SIZE_GIB * 1024)) status=none; })
    chown root:root "$SWAP_FILE"
    chmod 0600 "$SWAP_FILE"
    mkswap "$SWAP_FILE" >/dev/null
    swapon "$SWAP_FILE"
    ok "created and enabled ${SWAP_FILE}"
  fi

  if swap_active "$SWAP_FILE"; then
    if grep -Eq "^[[:space:]]*${SWAP_FILE}[[:space:]]" /etc/fstab; then
      ok "/etc/fstab already mounts ${SWAP_FILE}"
    else
      cp -p /etc/fstab "$RUN_DIR/fstab.previous"
      printf '# CloudOps bootstrap (scripts/bootstrap-host.sh): swap file\n%s none swap sw 0 0\n' \
        "$SWAP_FILE" >>/etc/fstab
      ok "added ${SWAP_FILE} to /etc/fstab (previous copy in the run directory)"
    fi
  fi

  write_managed_file "$SYSCTL_DROPIN" 0644 "$(sysctl_content)"
  sysctl -q -p "$SYSCTL_DROPIN"
  if ((FILE_CHANGED)); then ok "vm.swappiness = ${SWAPPINESS} (${SYSCTL_DROPIN})"; else ok "${SYSCTL_DROPIN} unchanged"; fi
}

apply_nodesource_repo() {
  step "NodeSource repository (Node.js ${NODE_MAJOR}.x, arm64)"
  fetch_nodesource_keyring || die "NodeSource key verification failed. Nothing was added."
  if [[ -f $NODESOURCE_KEYRING ]] && cmp -s "$TMP_DIR/nodesource.gpg" "$NODESOURCE_KEYRING"; then
    ok "${NODESOURCE_KEYRING} unchanged"
  else
    if [[ -f $NODESOURCE_KEYRING ]]; then cp -p "$NODESOURCE_KEYRING" "$RUN_DIR/nodesource.gpg.previous"; fi
    install -d -m 0755 -o root -g root "$(dirname -- "$NODESOURCE_KEYRING")"
    install -m 0644 -o root -g root "$TMP_DIR/nodesource.gpg" "$NODESOURCE_KEYRING"
    ok "installed ${NODESOURCE_KEYRING}"
  fi
  write_managed_file "$NODESOURCE_SOURCES" 0644 "$(nodesource_sources_content)"
  if ((FILE_CHANGED)); then ok "wrote ${NODESOURCE_SOURCES}"; else ok "${NODESOURCE_SOURCES} unchanged"; fi
  write_managed_file "$NODESOURCE_PIN" 0644 "$(nodesource_pin_content)"
  if ((FILE_CHANGED)); then ok "wrote ${NODESOURCE_PIN}"; else ok "${NODESOURCE_PIN} unchanged"; fi
}

apply_packages() {
  step "Packages"
  local -a missing
  local sim
  mapfile -t missing < <(missing_packages "${BASE_PACKAGES[@]}" "${PHP_PACKAGES[@]}" \
    "${MYSQL_PACKAGES[@]}" "${NODE_PACKAGES[@]}")
  if ((${#missing[@]} == 0)); then
    ok "all packages already installed"
    return 0
  fi
  info "to install: ${missing[*]}"
  sim=$(apt_simulate install "${missing[@]}")
  print_plan "$sim"
  local failures_before=$CHECK_FAIL
  guard_plan "$sim"
  ((CHECK_FAIL == failures_before)) || die "The installation plan contains a forbidden change. Nothing was installed."
  apt_get install --no-install-recommends "${missing[@]}"
  ok "installed"
}

apply_distro_fpm() {
  step "Distro PHP-FPM service (${DISTRO_FPM_UNIT})"
  local enabled active
  enabled=$(systemctl is-enabled "$DISTRO_FPM_UNIT" 2>/dev/null || true)
  active=$(systemctl is-active "$DISTRO_FPM_UNIT" 2>/dev/null || true)
  if [[ -z $enabled ]]; then
    info "not installed"
  elif [[ $enabled == disabled && $active != active ]]; then
    ok "already stopped and disabled"
  else
    systemctl disable --now "$DISTRO_FPM_UNIT"
    ok "stopped and disabled. CloudOps runs its own PHP-FPM masters (D-05); this one is unused."
    info "not masked, so package upgrades keep working; --verify reports it if it ever runs again"
  fi
}

apply_composer() {
  step "Composer ${COMPOSER_MAJOR}"
  local version src out
  if [[ -x $COMPOSER_BIN ]]; then
    version=$(composer_version)
    if [[ $version == "${COMPOSER_MAJOR}".* ]]; then
      ok "already installed: ${version}"
      return 0
    fi
    die "${COMPOSER_BIN} exists but reports '${version:-no version}'; not replacing it."
  fi
  # The installer is downloaded and checked in a root-owned directory; 'nobody' may only read it
  # and write its output to a separate directory. Root then copies the output only if it is a
  # regular file, so nothing 'nobody' controls can redirect what root reads or writes.
  src=$(mktemp -d "${TMP_DIR}/composer-src.XXXXXX")
  chmod 0755 "$src"
  fetch_composer_installer "$src" || die "Composer installer verification failed. Nothing was installed."
  out=$(mktemp -d "${TMP_DIR}/composer-out.XXXXXX")
  chown nobody:nogroup "$out"
  as_nobody php "$src/composer-setup.php" --no-ansi "--${COMPOSER_MAJOR}" \
    --install-dir="$out" --filename=composer
  [[ -f $out/composer && ! -L $out/composer ]] || die "The Composer installer did not produce a regular file."
  install -m 0755 -o root -g root "$out/composer" "$COMPOSER_BIN"
  version=$(composer_version)
  ok "installed ${COMPOSER_BIN} (Composer ${version}); it was never executed as root"
}

report_restarts() {
  local services
  if command -v needrestart >/dev/null 2>&1; then
    services=$(needrestart -b -r l 2>/dev/null | sed -n 's/^NEEDRESTART-SVC: //p' || true)
    if [[ -n $services ]]; then
      info "services using upgraded libraries (NOT restarted by this script):"
      indent "$services"
    fi
  fi
  if [[ -f /var/run/reboot-required ]]; then info "a reboot is pending; this script does not reboot"; fi
}

# =============================================================================================
# Snapshots (apply only)
# =============================================================================================
snapshot() {
  local dir=$1 p
  install -d -m 0700 "$dir"
  dpkg-query -W -f='${db:Status-Abbrev}\t${Package}\t${Version}\n' \
    | awk -F'\t' '$1 ~ /^ii/ {print $2 "\t" $3}' | sort >"$dir/packages.tsv"
  ss -H -ltnu | awk '{print $1, $5}' | sort -u >"$dir/listeners.txt"
  ss -H -ltnup >"$dir/listeners-detail.txt" || true
  systemctl list-unit-files --type=service,timer,socket --state=enabled --no-legend --no-pager \
    | awk '{print $1}' | sort >"$dir/units-enabled.txt"
  systemctl list-units --type=service --state=running --no-legend --no-pager --plain \
    | awk '{print $1}' | sort >"$dir/services-running.txt"
  apt_config_hashes >"$dir/apt-config.sha256"
  tree_hashes /etc/nginx >"$dir/nginx.sha256"
  firewall_rules >"$dir/firewall.rules"
  getent passwd | cut -d: -f1,3,7 | sort >"$dir/users.txt"
  getent group | cut -d: -f1,3 | sort >"$dir/groups.txt"
  { swapon --show=NAME,SIZE --noheadings || true; } >"$dir/swap.txt"
  cp -p /etc/fstab "$dir/fstab"
  for p in "${CLOUDOPS_PATHS[@]}"; do
    if [[ -e $p ]]; then echo "present $p"; else echo "absent $p"; fi
  done >"$dir/cloudops-paths.txt"
}

apt_config_hashes() {
  local f
  for f in /etc/apt/sources.list /etc/apt/sources.list.d/* /etc/apt/preferences.d/* \
    /etc/apt/keyrings/* /etc/apt/trusted.gpg.d/*; do
    if [[ -f $f ]]; then sha256sum "$f"; fi
  done | sort -k2
}

tree_hashes() {
  local root=$1
  if [[ ! -d $root ]]; then
    echo "absent $root"
    return 0
  fi
  find "$root" -xdev -type l -printf 'link %p -> %l\n' | sort
  find "$root" -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum
}

# Stateless listing (no packet counters), so two snapshots compare equal when no rule changed.
firewall_rules() {
  if command -v nft >/dev/null 2>&1; then
    nft -s list ruleset
  elif command -v iptables-save >/dev/null 2>&1; then
    iptables-save | sed -E '/^#/d; s/\[[0-9]+:[0-9]+\]//'
  else
    echo "no firewall tool found"
  fi
}

compare_snapshots() {
  section "What this run changed"
  local b="$RUN_DIR/before" a="$RUN_DIR/after" added removed upgraded line proto addr p u

  added=$(comm -13 <(cut -f1 "$b/packages.tsv") <(cut -f1 "$a/packages.tsv"))
  removed=$(comm -23 <(cut -f1 "$b/packages.tsv") <(cut -f1 "$a/packages.tsv"))
  upgraded=$(join -t $'\t' "$b/packages.tsv" "$a/packages.tsv" | awk -F'\t' '$2 != $3 {print $1 "  " $2 " -> " $3}')
  info "packages installed: $(count_lines "$added")"
  indent "$added"
  if [[ -n $upgraded ]]; then
    info "installed packages upgraded as dependencies: $(count_lines "$upgraded")"
    indent "$upgraded"
  fi
  if [[ -n $removed ]]; then bad "packages removed: $(tr '\n' ' ' <<<"$removed")"; else ok "no package removed"; fi

  while read -r proto addr; do
    [[ -n ${addr:-} ]] || continue
    if is_loopback "$addr"; then info "new listener on loopback: ${proto} ${addr}"; else bad "new listener NOT on loopback: ${proto} ${addr}"; fi
  done <<<"$(comm -13 "$b/listeners.txt" "$a/listeners.txt")"
  line=$(comm -23 "$b/listeners.txt" "$a/listeners.txt")
  if [[ -n $line ]]; then warn "listeners that disappeared: $(tr '\n' ' ' <<<"$line")"; fi
  if grep -q ':443$' "$a/listeners.txt"; then bad "something listens on 443"; else ok "nothing listens on 443"; fi

  if cmp -s "$b/nginx.sha256" "$a/nginx.sha256"; then
    ok "/etc/nginx unchanged (CloudForge-owned)"
  else
    bad "/etc/nginx CHANGED:"
    indent "$(diff "$b/nginx.sha256" "$a/nginx.sha256" || true)"
  fi
  if cmp -s "$b/firewall.rules" "$a/firewall.rules"; then
    ok "host firewall unchanged"
  else
    bad "host firewall rules CHANGED:"
    indent "$(diff "$b/firewall.rules" "$a/firewall.rules" || true)"
  fi

  while IFS= read -r p; do
    [[ -n $p ]] || continue
    case $p in
      "$NODESOURCE_KEYRING" | "$NODESOURCE_SOURCES" | "$NODESOURCE_PIN") info "apt configuration added: ${p}" ;;
      *) bad "unexpected apt configuration change: ${p}" ;;
    esac
  done <<<"$(diff "$b/apt-config.sha256" "$a/apt-config.sha256" | sed -n 's/^[<>] [0-9a-f]*  //p' | sort -u || true)"

  while IFS= read -r u; do
    [[ -n $u ]] || continue
    case $u in
      mysql.service | phpsessionclean.timer) info "unit enabled by its package: ${u}" ;;
      *) warn "unexpected unit enabled: ${u}" ;;
    esac
  done <<<"$(comm -13 "$b/units-enabled.txt" "$a/units-enabled.txt")"
  line=$(comm -23 "$b/units-enabled.txt" "$a/units-enabled.txt")
  if [[ -n $line ]]; then bad "units no longer enabled: $(tr '\n' ' ' <<<"$line")"; fi

  line=$(comm -13 "$b/users.txt" "$a/users.txt")
  if [[ -n $line ]]; then info "system users created by packages: $(cut -d: -f1 <<<"$line" | tr '\n' ' ')"; fi
  if grep -Eq '^(cloudops|co-[^:]*):' "$a/users.txt"; then bad "a CloudOps Linux user exists; the bootstrap must not create it"; fi

  if cmp -s "$b/cloudops-paths.txt" "$a/cloudops-paths.txt"; then
    ok "no CloudOps-owned path created"
  else
    bad "CloudOps-owned paths changed: $(diff "$b/cloudops-paths.txt" "$a/cloudops-paths.txt" | sed -n 's/^> //p' | tr '\n' ' ' || true)"
  fi
}

# =============================================================================================
# Verification: read-only (apart from throw-away directories for running Composer as nobody)
# =============================================================================================
run_verify() {
  run_checks
  section "Result"
  if ((CHECK_FAIL > 0)); then die "${CHECK_FAIL} check(s) failed."; fi
  ok "all checks passed; ${CHECK_WARN} warning(s)"
}

run_checks() {
  section "Verification"
  verify_php
  verify_mysql
  verify_node
  verify_composer
  verify_tools
  verify_swap
  verify_exclusions
}

check_modules() {
  local sapi=$1 loaded=$2 m
  shift 2
  local -a missing=()
  for m in "$@"; do
    grep -Fxq -- "$m" <<<"$loaded" || missing+=("$m")
  done
  if ((${#missing[@]} == 0)); then ok "${sapi}: all $# expected modules loaded"; else bad "${sapi}: missing modules: ${missing[*]}"; fi
}

verify_php() {
  step "PHP ${PHP_VERSION}"
  local fpm="php-fpm${PHP_VERSION}" v enabled active
  if ! command -v php >/dev/null 2>&1; then
    bad "php CLI not found"
    return 0
  fi
  v=$(php -r 'echo PHP_VERSION;' 2>/dev/null || true)
  if [[ $v == "${PHP_VERSION}".* ]]; then ok "PHP CLI ${v}"; else bad "PHP CLI is '${v}', expected ${PHP_VERSION}.x"; fi
  check_modules "PHP CLI" "$(php -m 2>/dev/null || true)" \
    "${PHP_MODULES_REQUIRED[@]}" "${PHP_MODULES_COMMON[@]}" "${PHP_MODULES_CLI_ONLY[@]}"
  if command -v "$fpm" >/dev/null 2>&1; then
    ok "PHP-FPM binary: $(command -v "$fpm")"
    check_modules "PHP-FPM" "$("$fpm" -m 2>/dev/null || true)" "${PHP_MODULES_REQUIRED[@]}" "${PHP_MODULES_COMMON[@]}"
  else
    bad "PHP-FPM binary ${fpm} not found"
  fi
  enabled=$(systemctl is-enabled "$DISTRO_FPM_UNIT" 2>/dev/null || true)
  active=$(systemctl is-active "$DISTRO_FPM_UNIT" 2>/dev/null || true)
  if [[ $enabled == disabled && $active != active ]]; then
    ok "distro ${DISTRO_FPM_UNIT} is disabled and not running"
  else
    bad "distro ${DISTRO_FPM_UNIT} is '${enabled:-?}'/'${active:-?}'; expected disabled and not running"
  fi
}

mysql_query() {
  mysql --protocol=socket --user=root --batch --skip-column-names --execute="$1" </dev/null
}

verify_mysql() {
  step "MySQL ${MYSQL_SERIES}"
  local v addrs addr result
  if ! command -v mysqld >/dev/null 2>&1; then
    bad "MySQL server not installed"
    return 0
  fi
  v=$(mysqld --version 2>/dev/null | sed -n 's/.*Ver \([0-9][0-9.]*\).*/\1/p' || true)
  if [[ $v == "${MYSQL_SERIES}".* ]]; then ok "MySQL ${v}"; else bad "MySQL is '${v}', expected ${MYSQL_SERIES}.x"; fi
  if systemctl is-enabled --quiet mysql.service && systemctl is-active --quiet mysql.service; then
    ok "mysql.service enabled and running"
  else
    bad "mysql.service is not enabled and running"
    return 0
  fi

  addrs=$(ss -H -ltn '( sport = :3306 or sport = :33060 )' | awk '{print $4}' | sort -u)
  if [[ -z $addrs ]]; then bad "MySQL is not listening on 3306"; fi
  while IFS= read -r addr; do
    [[ -n $addr ]] || continue
    if is_loopback "$addr"; then ok "MySQL listens on ${addr} (loopback)"; else bad "MySQL listens on ${addr}: NOT loopback"; fi
  done <<<"$addrs"

  result=$(mysql_query "SELECT plugin FROM mysql.user WHERE user = 'root' AND host = 'localhost'" 2>/dev/null || true)
  if [[ $result == auth_socket ]]; then
    ok "root@localhost uses auth_socket: only the OS root user can log in as MySQL root; no root password exists"
  else
    bad "root@localhost authentication is '${result:-unreadable}', expected auth_socket"
  fi
  result=$(mysql_query "SELECT COUNT(*) FROM mysql.user WHERE user = ''" 2>/dev/null || true)
  if [[ $result == 0 ]]; then ok "no anonymous MySQL accounts"; else bad "anonymous MySQL accounts: ${result:-unreadable}"; fi
  result=$(mysql_query "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'test'" 2>/dev/null || true)
  if [[ $result == 0 ]]; then ok "no 'test' database"; else bad "a 'test' database exists"; fi
  result=$(mysql_query "SELECT CONCAT(user, '@', host, ' (', plugin, ')') FROM mysql.user ORDER BY user" 2>/dev/null || true)
  info "MySQL accounts (names only):"
  indent "$result"
  if [[ -f /etc/mysql/debian.cnf ]]; then
    if [[ $(stat -c '%U:%G %a' /etc/mysql/debian.cnf) == "root:root 600" ]]; then
      ok "/etc/mysql/debian.cnf (package maintenance credential) is root:root 0600; not read"
    else
      bad "/etc/mysql/debian.cnf is $(stat -c '%U:%G %a' /etc/mysql/debian.cnf), expected root:root 600"
    fi
  fi
}

verify_node() {
  step "Node.js ${NODE_MAJOR}"
  local v pv
  if ! command -v node >/dev/null 2>&1; then
    bad "node not found"
    return 0
  fi
  v=$(as_nobody node --version 2>/dev/null || true)
  if [[ $v == "v${NODE_MAJOR}".* ]]; then ok "node ${v}"; else bad "node is '${v}', expected v${NODE_MAJOR}.x"; fi
  pv=$(pkg_version nodejs)
  if [[ $pv == *nodesource* ]]; then ok "nodejs package ${pv} (from NodeSource)"; else bad "nodejs package '${pv}' is not NodeSource's"; fi
  v=$(as_nobody npm --version 2>/dev/null || true)
  if [[ -n $v ]]; then ok "npm ${v}"; else bad "npm not working"; fi
}

verify_composer() {
  step "Composer ${COMPOSER_MAJOR}"
  local v
  if [[ ! -x $COMPOSER_BIN ]]; then
    bad "${COMPOSER_BIN} not found"
    return 0
  fi
  if [[ $(stat -c '%U:%G %a' "$COMPOSER_BIN") == "root:root 755" ]]; then ok "${COMPOSER_BIN} is root:root 0755"; else bad "${COMPOSER_BIN} has unexpected owner or mode"; fi
  v=$(composer_version)
  if [[ $v == "${COMPOSER_MAJOR}".* ]]; then ok "Composer ${v} (checked as 'nobody', never root)"; else bad "Composer reports '${v}', expected ${COMPOSER_MAJOR}.x"; fi
}

verify_tools() {
  step "Build and certificate tools"
  if command -v git >/dev/null 2>&1; then ok "$(git --version)"; else bad "git not found"; fi
  if command -v openssl >/dev/null 2>&1; then ok "$(openssl version)"; else bad "openssl not found"; fi
  if command -v unzip >/dev/null 2>&1; then ok "unzip present"; else bad "unzip not found"; fi
}

verify_swap() {
  step "Swap"
  local size swappiness
  if swap_active "$SWAP_FILE"; then
    size=$(swapon --show=NAME,SIZE --noheadings --bytes | awk -v f="$SWAP_FILE" '$1 == f {print $2}')
    if ((size >= SWAP_SIZE_GIB * 1024 * 1024 * 1024 - 4096)); then ok "${SWAP_FILE} active ($((size / 1024 / 1024)) MiB)"; else bad "${SWAP_FILE} is smaller than ${SWAP_SIZE_GIB} GiB"; fi
    if [[ $(stat -c '%U:%G %a' "$SWAP_FILE") == "root:root 600" ]]; then ok "${SWAP_FILE} is root:root 0600"; else bad "${SWAP_FILE} has unexpected owner or mode"; fi
    if grep -Eq "^[[:space:]]*${SWAP_FILE}[[:space:]]" /etc/fstab; then ok "${SWAP_FILE} persists in /etc/fstab"; else bad "${SWAP_FILE} missing from /etc/fstab"; fi
  elif [[ -n $(swapon --show=NAME --noheadings 2>/dev/null) ]]; then
    warn "swap is active, but not ${SWAP_FILE}: $(swapon --show=NAME --noheadings | tr '\n' ' ')"
  else
    bad "no swap active"
  fi
  swappiness=$(sysctl -n vm.swappiness)
  if [[ $swappiness == "$SWAPPINESS" ]]; then ok "vm.swappiness = ${swappiness}"; else bad "vm.swappiness = ${swappiness}, expected ${SWAPPINESS}"; fi
}

verify_exclusions() {
  step "What must not be on this server"
  local pkgs forbidden p
  pkgs=$(installed_packages)
  forbidden=$(grep -E "$FORBIDDEN_PACKAGE_RE" <<<"$pkgs" || true)
  if [[ -z $forbidden ]]; then
    ok "none of Docker, Compose, containerd, Jenkins, PostgreSQL, Apache, MariaDB installed"
  else
    bad "forbidden packages installed: $(tr '\n' ' ' <<<"$forbidden")"
  fi
  if command -v docker >/dev/null 2>&1 || getent group docker >/dev/null 2>&1; then bad "docker binary or group present"; else ok "no docker binary, no docker group"; fi
  if [[ -n $(ss -H -ltnu '( sport = :443 )') ]]; then bad "something listens on 443"; else ok "nothing listens on 443"; fi
  check_apt_sources
  for p in "${CLOUDOPS_PATHS[@]}"; do
    if [[ -e $p ]]; then info "${p} exists (created by a later CloudOps phase, not by this script)"; fi
  done
}

# =============================================================================================
# Main
# =============================================================================================
header() {
  section "CloudOps host bootstrap ${BOOTSTRAP_VERSION}: ${MODE}"
  info "script sha256 : $(sha256sum "$SCRIPT_PATH" | awk '{print $1}')"
  info "host          : $(hostname)"
  info "time (UTC)    : $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  case $MODE in
    dry-run) info "dry run: nothing on this server is changed" ;;
    verify) info "verify: read-only" ;;
    apply) info "apply: this run CHANGES the server" ;;
  esac
}

main() {
  SCRIPT_PATH=$(readlink -f -- "${BASH_SOURCE[0]:-}" 2>/dev/null || true)
  if (($# != 1)); then
    usage
    exit 2
  fi
  case $1 in
    --dry-run) MODE=dry-run ;;
    --apply) MODE=apply ;;
    --verify) MODE=verify ;;
    -h | --help)
      usage
      exit 0
      ;;
    *)
      usage
      exit 2
      ;;
  esac
  [[ -n $SCRIPT_PATH && -f $SCRIPT_PATH ]] || die "Run from a file, not through stdin: apt and dpkg may read stdin."
  [[ $EUID -eq 0 ]] || die "Run as root: sudo bash ${SCRIPT_PATH} --${MODE}"
  cd /
  TMP_DIR=$(mktemp -d /tmp/cloudops-bootstrap.XXXXXX)
  chmod 0711 "$TMP_DIR" # lets 'nobody' reach its own subdirectories; nothing secret is stored here
  header
  case $MODE in
    dry-run) run_dry_run ;;
    apply) run_apply ;;
    verify) run_verify ;;
  esac
}

main "$@"
