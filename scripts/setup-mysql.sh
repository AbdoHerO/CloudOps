#!/usr/bin/env bash
# =============================================================================================
# CloudOps - MySQL accounts for the agent (Phase 9)
# =============================================================================================
#
# Run by the owner as root, like the other installers. It creates and changes MySQL ACCOUNTS
# only; it never edits a file under /etc/mysql, never restarts MySQL and never sets a password.
#
#   cloudops_admin@localhost   IDENTIFIED WITH auth_socket AS 'root' (owner decisions 2 and 6):
#                              only the root OS user (the agent) can log in, with no password.
#                              ALL on `co\_%`.* WITH GRANT OPTION, CREATE USER, and SELECT on the
#                              User and Host columns of mysql.user only (to refuse adopting an
#                              existing account). No SYSTEM_USER: it cannot change root,
#                              debian-sys-maint or the panel's account.
#   debian-sys-maint@localhost switched to auth_socket AS 'root' (owner decision 8): the password
#                              in /etc/mysql/debian.cnf stops being a credential.
#   cloudops_panel@localhost   gets SYSTEM_USER (nothing else), so cloudops_admin cannot change it.
#
# Usage: sudo bash setup-mysql.sh --dry-run | --apply | --verify
# =============================================================================================

set -Eeuo pipefail
shopt -s inherit_errexit 2>/dev/null || { echo "bash >= 4.4 is required" >&2; exit 1; }
umask 077
export LC_ALL=C
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

MODE=""
FAILS=0
ok()   { printf '  [ ok ] %s\n' "$*"; }
bad()  { printf '  [FAIL] %s\n' "$*"; FAILS=$((FAILS + 1)); }
plan() { printf '  [plan] %s\n' "$*"; }
die()  { printf '\n[ABORT] %s\n' "$*" >&2; exit 1; }
section() { printf '\n== %s ==\n' "$*"; }
trap 'printf "\n[FAIL] line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR

q() { mysql --protocol=socket --user=root --batch --skip-column-names "$@"; }
plugin_of() { q -e "SELECT plugin FROM mysql.user WHERE user='$1' AND host='localhost'"; }
has_priv() { [[ $(q -e "SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=\"'$1'@'localhost'\" AND PRIVILEGE_TYPE='$2'") == 1 ]]; }

case ${1:-} in
  --dry-run) MODE=dry-run ;;
  --apply) MODE=apply ;;
  --verify) MODE=verify ;;
  *) echo "usage: setup-mysql.sh --dry-run | --apply | --verify" >&2; exit 2 ;;
esac

section "Preflight (read-only)"
[[ $EUID -eq 0 ]] || die "run as root"
systemctl is-active --quiet mysql.service || die "mysql.service is not active"
[[ $(q -e "SELECT SUBSTRING_INDEX(VERSION(), '.', 2)") == 8.0 ]] || die "MySQL 8.0 expected"
[[ $(plugin_of root) == auth_socket ]] || die "root@localhost is not on auth_socket (bootstrap)"
[[ $(q -e "SELECT @@bind_address") == 127.0.0.1 ]] || die "MySQL must listen on 127.0.0.1 only"
ok "MySQL 8.0, root on auth_socket, loopback only"

if [[ $MODE == dry-run ]]; then
  section "Plan (nothing is changed)"
  if [[ -z $(plugin_of cloudops_admin) ]]; then plan "CREATE USER cloudops_admin@localhost IDENTIFIED WITH auth_socket AS 'root'"; else ok "cloudops_admin exists ($(plugin_of cloudops_admin))"; fi
  plan "GRANT ALL ON \`co\\_%\`.* WITH GRANT OPTION, CREATE USER ON *.*, SELECT (User, Host) ON mysql.user TO cloudops_admin"
  plan "ALTER USER debian-sys-maint@localhost IDENTIFIED WITH auth_socket AS 'root' (now: $(plugin_of debian-sys-maint))"
  plan "GRANT SYSTEM_USER ON *.* TO cloudops_panel@localhost"
  plan "not touched: /etc/mysql, the MySQL service, root@localhost, any database"
  exit 0
fi

if [[ $MODE == apply ]]; then
  section "Apply"
  q <<'SQL'
CREATE USER IF NOT EXISTS 'cloudops_admin'@'localhost' IDENTIFIED WITH auth_socket AS 'root';
ALTER USER 'cloudops_admin'@'localhost' IDENTIFIED WITH auth_socket AS 'root';
GRANT ALL PRIVILEGES ON `co\_%`.* TO 'cloudops_admin'@'localhost' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'cloudops_admin'@'localhost';
GRANT SELECT (`User`, `Host`) ON `mysql`.`user` TO 'cloudops_admin'@'localhost';
ALTER USER 'debian-sys-maint'@'localhost' IDENTIFIED WITH auth_socket AS 'root';
GRANT SYSTEM_USER ON *.* TO 'cloudops_panel'@'localhost';
SQL
  ok "cloudops_admin, debian-sys-maint and cloudops_panel updated"
fi

section "Verify"
if [[ $(plugin_of cloudops_admin) == auth_socket ]]; then ok "cloudops_admin uses auth_socket"; else bad "cloudops_admin is not on auth_socket"; fi
if [[ $(q -e "SELECT authentication_string FROM mysql.user WHERE user='cloudops_admin'") == root ]]; then ok "cloudops_admin maps to the OS user root only"; else bad "cloudops_admin maps to another OS user"; fi
if [[ $(plugin_of debian-sys-maint) == auth_socket ]]; then ok "debian-sys-maint uses auth_socket"; else bad "debian-sys-maint is on $(plugin_of debian-sys-maint)"; fi
if has_priv cloudops_admin SYSTEM_USER || has_priv cloudops_admin SUPER; then bad "cloudops_admin has SYSTEM_USER or SUPER"; else ok "cloudops_admin has neither SYSTEM_USER nor SUPER"; fi
if has_priv cloudops_panel SYSTEM_USER; then ok "cloudops_panel is protected (SYSTEM_USER)"; else bad "cloudops_panel has no SYSTEM_USER"; fi
if out=$(mysql --protocol=socket --user=cloudops_admin --batch --skip-column-names -e "SELECT CURRENT_USER()" 2>&1) && [[ $out == cloudops_admin@localhost ]]; then
  ok "root can log in as cloudops_admin without a password"
else
  bad "cloudops_admin login as root failed: $out"
fi
if setpriv --reuid=nobody --regid=nogroup --clear-groups mysql --protocol=socket --user=cloudops_admin -e "SELECT 1" >/dev/null 2>&1; then
  bad "another OS user can log in as cloudops_admin"
else
  ok "other OS users cannot log in as cloudops_admin"
fi
if mysql --protocol=socket --user=cloudops_admin -e "SELECT COUNT(*) FROM cloudops_panel.users" >/dev/null 2>&1; then
  bad "cloudops_admin can read the panel database"
else
  ok "cloudops_admin cannot read databases outside co_% (cloudops_panel refused)"
fi
if mysql --protocol=socket --user=cloudops_admin -e "SELECT authentication_string FROM mysql.user LIMIT 1" >/dev/null 2>&1; then
  bad "cloudops_admin can read password hashes"
else
  ok "cloudops_admin cannot read mysql.user beyond User and Host"
fi
# The probe is a harmless comment change, so even an unexpected success locks nobody out.
for account in root cloudops_panel debian-sys-maint; do
  if mysql --protocol=socket --user=cloudops_admin -e "ALTER USER '$account'@'localhost' COMMENT 'cloudops probe'" >/dev/null 2>&1; then
    bad "cloudops_admin could change $account@localhost"
  else
    ok "cloudops_admin cannot change $account@localhost"
  fi
done
if out=$(mysql --defaults-file=/etc/mysql/debian.cnf -e "SELECT CURRENT_USER()" --batch --skip-column-names 2>&1) && [[ $out == debian-sys-maint@localhost ]]; then
  ok "Ubuntu's maintenance login (debian.cnf, as root) still works"
else
  bad "debian.cnf login failed: $out"
fi
n=$(q -e "SELECT COUNT(*) FROM mysql.user WHERE plugin <> 'auth_socket' AND account_locked = 'N' AND user NOT LIKE 'co\\_%'")
if [[ $n == 0 ]]; then ok "apart from application users (co_*), no MySQL account can log in with a password"; else bad "$n other account(s) use a password plugin"; fi

((FAILS == 0)) || die "$FAILS check(s) failed"
ok "MySQL accounts verified"
