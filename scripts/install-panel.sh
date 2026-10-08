#!/usr/bin/env bash
# =============================================================================================
# CloudOps - panel installer (Phase 5)
# =============================================================================================
#
# Installs the CloudOps panel (Laravel) for the unprivileged 'cloudops' user:
#   /srv/cloudops/panel/releases/<id>/   code, owned by cloudops
#   /srv/cloudops/panel/current          -> the live release
#   /srv/cloudops/panel/shared/          .env (0600) and storage/, kept across releases
#   MySQL database cloudops_panel and user cloudops_panel@localhost IDENTIFIED WITH auth_socket
#   AS 'cloudops' — the panel connects through the socket as its OS user; no password exists.
# Composer and artisan always run as cloudops, never as root. No web server site is created
# (that is Phase 6); the panel is not reachable over the network.
#
# Usage (root): sudo bash install-panel.sh --apply --tarball PATH --sha256 HEX
#               sudo bash install-panel.sh --verify
# =============================================================================================

set -Eeuo pipefail
shopt -s inherit_errexit 2>/dev/null || { echo "bash >= 4.4 is required" >&2; exit 1; }
umask 022
export LC_ALL=C
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

readonly ROOT="/srv/cloudops/panel"
readonly PANEL_USER="cloudops"
readonly DB_NAME="cloudops_panel"
readonly DB_USER="cloudops_panel"
readonly PHP="/usr/bin/php8.3"
readonly KEEP_RELEASES=3

MODE=""
TARBALL=""
EXPECTED_SHA=""
FAILS=0
ok()   { printf '  [ ok ] %s\n' "$*"; }
bad()  { printf '  [FAIL] %s\n' "$*"; FAILS=$((FAILS + 1)); }
die()  { printf '\n[ABORT] %s\n' "$*" >&2; exit 1; }
section() { printf '\n== %s ==\n' "$*"; }
trap 'printf "\n[FAIL] line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR

# Run a command as the panel user with a clean, panel-owned environment.
as_panel() {
  setpriv --reuid="$PANEL_USER" --regid="$PANEL_USER" --init-groups \
    env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$ROOT" COMPOSER_HOME="$ROOT/.cache/composer" \
    COMPOSER_CACHE_DIR="$ROOT/.cache/composer/cache" "$@"
}

mysql_root() { mysql --protocol=socket --user=root --batch --skip-column-names "$@"; }

parse_args() {
  while (($#)); do
    case $1 in
      --apply) MODE=apply ;;
      --verify) MODE=verify ;;
      --tarball) TARBALL=${2:-}; shift ;;
      --sha256) EXPECTED_SHA=${2:-}; shift ;;
      *) echo "usage: install-panel.sh --apply --tarball PATH --sha256 HEX | --verify" >&2; exit 2 ;;
    esac
    shift
  done
  [[ -n $MODE ]] || { echo "usage: install-panel.sh --apply --tarball PATH --sha256 HEX | --verify" >&2; exit 2; }
}

preflight() {
  section "Preflight"
  [[ $EUID -eq 0 ]] || die "run as root"
  getent passwd "$PANEL_USER" >/dev/null || die "user $PANEL_USER missing: run install-agent.sh first"
  systemctl is-active --quiet cloudops-agent.service || die "cloudops-agent.service is not active"
  systemctl is-active --quiet mysql.service || die "mysql.service is not active"
  [[ -x $PHP && -x /usr/local/bin/composer ]] || die "PHP 8.3 and Composer are required (bootstrap-host.sh)"
  ok "agent, MySQL, PHP and Composer present"
  if [[ $MODE == apply ]]; then
    [[ -f $TARBALL ]] || die "--tarball PATH is required"
    [[ $(sha256sum "$TARBALL" | cut -d' ' -f1) == "$EXPECTED_SHA" ]] || die "tarball sha256 does not match"
    ok "tarball sha256 matches"
  fi
}

apply() {
  section "Database (auth_socket, no password)"
  mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
    CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED WITH auth_socket AS '$PANEL_USER';
    GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';"
  ok "database $DB_NAME and user $DB_USER@localhost (auth_socket as $PANEL_USER)"

  section "Layout"
  install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$ROOT" "$ROOT/releases" "$ROOT/shared" "$ROOT/.cache" "$ROOT/.cache/composer"
  local d
  for d in app/public app/private framework/cache/data framework/sessions framework/views framework/testing logs; do
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$ROOT/shared/storage/$d"
  done
  ok "$ROOT (0750 $PANEL_USER)"

  section "Release"
  local id release
  id=$(date -u +%Y%m%dT%H%M%SZ)
  release="$ROOT/releases/$id"
  install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$release"
  install -m 0640 -o root -g "$PANEL_USER" "$TARBALL" "$ROOT/.cache/panel-release.tgz"
  as_panel tar -xzf "$ROOT/.cache/panel-release.tgz" -C "$release" --no-same-owner --no-same-permissions
  rm -f "$ROOT/.cache/panel-release.tgz"
  rm -rf "$release/storage"
  as_panel ln -s "$ROOT/shared/storage" "$release/storage"
  as_panel ln -s "$ROOT/shared/.env" "$release/.env"
  ok "code extracted to $release"

  if [[ ! -f $ROOT/shared/.env ]]; then
    as_panel cp "$release/.env.example" "$ROOT/shared/.env"
    ok "shared/.env created from .env.example"
  else
    ok "shared/.env kept"
  fi
  chmod 0600 "$ROOT/shared/.env"

  (cd "$release" && as_panel /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist 2>&1 | tail -n 3)
  ok "composer install (as $PANEL_USER)"
  # APP_KEY is generated exactly once: only while it is empty, never on later releases.
  if ! grep -qE '^APP_KEY=base64:' "$ROOT/shared/.env"; then
    (cd "$release" && as_panel "$PHP" artisan key:generate --force --no-interaction >/dev/null)
    ok "APP_KEY generated (once)"
  else
    ok "APP_KEY kept"
  fi
  (cd "$release" && as_panel "$PHP" artisan migrate --force --no-interaction 2>&1 | tail -n 5)
  ok "migrations (as $PANEL_USER)"
  (cd "$release" && as_panel "$PHP" artisan optimize --no-interaction >/dev/null)
  ok "optimize (as $PANEL_USER)"

  as_panel ln -sfn "releases/$id" "$ROOT/current.tmp"
  mv -T "$ROOT/current.tmp" "$ROOT/current"
  ok "current -> releases/$id"

  local old
  while IFS= read -r old; do
    [[ -n $old ]] && rm -rf -- "$ROOT/releases/$old" && ok "removed old release $old"
  done < <(find "$ROOT/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | head -n -"$KEEP_RELEASES")
}

verify() {
  section "Verify"
  local st out
  st=$(stat -c '%U:%G %a' "$ROOT/shared/.env" 2>/dev/null || echo missing)
  if [[ $st == "$PANEL_USER:$PANEL_USER 600" ]]; then ok "shared/.env $st"; else bad "shared/.env is $st"; fi
  if grep -qE '^DB_PASSWORD=$' "$ROOT/shared/.env"; then ok "no database password in .env (auth_socket)"; else bad "DB_PASSWORD is set"; fi
  if [[ $(mysql_root -e "SELECT plugin FROM mysql.user WHERE user='$DB_USER' AND host='localhost'") == auth_socket ]]; then
    ok "$DB_USER@localhost uses auth_socket"
  else
    bad "$DB_USER is not on auth_socket"
  fi
  if out=$(cd "$ROOT/current" && as_panel "$PHP" artisan cloudops:agent:check 2>&1); then
    ok "the panel (as $PANEL_USER) reached the agent: $(printf '%s\n' "$out" | tail -n 1)"
  else
    bad "cloudops:agent:check failed: $(printf '%s\n' "$out" | tail -n 3)"
  fi
  if ss -H -ltnp | grep -q 'php'; then bad "a PHP process listens on the network"; else ok "the panel is not reachable over the network (no site yet)"; fi
  ((FAILS == 0)) || die "$FAILS check(s) failed"
  ok "panel installation verified"
}

parse_args "$@"
preflight
case $MODE in
  apply) apply; verify ;;
  verify) verify ;;
esac
