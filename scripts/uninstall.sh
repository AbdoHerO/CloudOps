#!/usr/bin/env bash
# =============================================================================================
# CloudOps - uninstall (Phase 13)
# =============================================================================================
#
# Removes what CloudOps created on this server, and nothing else. Run by the owner as root.
#
#   1. every application, through the agent's own operations (workers and scheduler off, its
#      database dropped, then app.delete: Linux user, files, PHP-FPM pool, Nginx site, logrotate
#      entry, certificates);
#   2. the panel: its units, its loopback site, /etc/cloudops/panel, /srv/cloudops/panel;
#   3. the CloudOps PHP-FPM masters, the bridge include /etc/nginx/conf.d/zz-cloudops.conf
#      (nginx -t before the reload), the agent, /etc/cloudops, tmpfiles and logrotate entries;
#   4. MySQL: cloudops_admin (and, with --purge, the panel database and cloudops_panel);
#   5. the cloudops user and group.
#
# Kept unless --purge: /var/lib/cloudops (backups, deployment records), /var/log/cloudops, the
# panel database. Never touched: /etc/nginx apart from zz-cloudops.conf, the firewall, port 443,
# packages (bootstrap-host.sh has its own undo in docs/BOOTSTRAP.md), debian-sys-maint's
# authentication, anything CloudForge owns.
#
# Usage: sudo bash uninstall.sh --dry-run [--purge]
#        sudo bash uninstall.sh --apply --confirm=uninstall-cloudops [--purge]
# =============================================================================================

set -Eeuo pipefail
shopt -s inherit_errexit 2>/dev/null || { echo "bash >= 4.4 is required" >&2; exit 1; }
umask 022
export LC_ALL=C
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

readonly AGENT=/usr/local/sbin/cloudops-agent
readonly REGISTRY=/var/lib/cloudops/apps
readonly BRIDGE=/etc/nginx/conf.d/zz-cloudops.conf
readonly NGINX_LOCK=/run/lock/nginx-config.lock

MODE=""
CONFIRM=""
PURGE=0
plan() { printf '  [plan] %s\n' "$*"; }
ok()   { printf '  [ ok ] %s\n' "$*"; }
warn() { printf '  [warn] %s\n' "$*"; }
die()  { printf '\n[ABORT] %s\n' "$*" >&2; exit 1; }
section() { printf '\n== %s ==\n' "$*"; }

for arg in "$@"; do
  case $arg in
    --dry-run) MODE=dry-run ;;
    --apply) MODE=apply ;;
    --purge) PURGE=1 ;;
    --confirm=*) CONFIRM=${arg#--confirm=} ;;
    *) die "unknown argument $arg" ;;
  esac
done
[[ -n $MODE ]] || die "usage: uninstall.sh --dry-run | --apply --confirm=uninstall-cloudops [--purge]"
[[ $EUID -eq 0 ]] || die "run as root"
if [[ $MODE == apply && $CONFIRM != uninstall-cloudops ]]; then
  die "--apply needs --confirm=uninstall-cloudops"
fi

call() { "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
field() { python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"; }
run() { if [[ $MODE == apply ]]; then "$@"; fi; }

APPS=()
if [[ -d $REGISTRY ]]; then
  while IFS= read -r f; do APPS+=("$(basename "$f" .json)"); done < <(find "$REGISTRY" -maxdepth 1 -name '*.json' | sort)
fi

section "Applications (${#APPS[@]})"
for slug in "${APPS[@]}"; do
  rec=$(python3 -c 'import json,sys; a=json.load(open(sys.argv[1])); print(a["workers"]["count"], int(bool(a.get("scheduler"))), int(a.get("database") is not None))' "$REGISTRY/$slug.json")
  read -r workers scheduler database <<<"$rec"
  plan "$slug: workers $workers -> 0, scheduler off, database $([[ $database == 1 ]] && echo "co_${slug//-/_} dropped" || echo none), then app.delete"
  if [[ $MODE == apply ]]; then
    [[ $workers == 0 ]] || call worker.apply "{\"slug\":\"$slug\",\"count\":0}" >/dev/null
    [[ $scheduler == 0 ]] || call scheduler.apply "{\"slug\":\"$slug\",\"enabled\":false}" >/dev/null
    [[ $database == 0 ]] || call db.delete "{\"slug\":\"$slug\",\"confirm\":\"$slug\"}" >/dev/null
    out=$(call app.delete "{\"slug\":\"$slug\",\"confirm\":\"$slug\"}")
    if [[ $(field 'd.get("ok")' <<<"$out") == True ]]; then ok "$slug removed"; else die "$slug: app.delete failed: $(field 'd.get("error")' <<<"$out")"; fi
  fi
done

section "Panel"
for u in cloudops-panel-scheduler.timer cloudops-panel-scheduler.service cloudops-panel-worker.service cloudops-panel-fpm.service; do
  plan "stop, disable and remove $u"
  run systemctl disable --now "$u" 2>/dev/null || true
  run rm -f "/etc/systemd/system/$u"
done
plan "remove /etc/cloudops/nginx/sites/_panel.conf (nginx -t, reload)"
plan "remove /etc/cloudops/panel and /srv/cloudops/panel"
if ((PURGE)); then plan "DROP DATABASE cloudops_panel; DROP USER cloudops_panel@localhost (--purge)"; else plan "keep the panel database cloudops_panel (no --purge)"; fi

section "Agent, PHP-FPM masters, Nginx include"
mapfile -t MASTERS < <(find /etc/systemd/system -maxdepth 1 -name 'cloudops-php*-fpm.service' -printf '%f\n' 2>/dev/null | sort)
for u in "${MASTERS[@]}"; do plan "stop, disable and remove $u"; done
plan "remove $BRIDGE, /etc/cloudops/nginx (nginx -t before the reload; restored if it fails)"
plan "stop, disable and remove cloudops-tls-renew.timer, cloudops-agent.service, $AGENT, /etc/cloudops (certificates and the Cloudflare token included), /etc/tmpfiles.d/cloudops.conf, /etc/logrotate.d/cloudops*, /run/cloudops"
plan "DROP USER cloudops_admin@localhost"
plan "remove the cloudops user and group"
if ((PURGE)); then plan "remove /var/lib/cloudops and /var/log/cloudops (--purge: backups included)"; else plan "keep /var/lib/cloudops (backups, records) and /var/log/cloudops (no --purge)"; fi
plan "not touched: /etc/nginx apart from zz-cloudops.conf, the firewall, port 443, packages, debian-sys-maint, CloudForge"

if [[ $MODE == dry-run ]]; then
  printf '\nDry run: nothing was changed.\n'
  exit 0
fi

section "Apply"
reload_nginx_without() { # remove files, nginx -t, reload; on a failed test put each one back
  local backup
  backup=$(mktemp -d)
  (
    flock -w 60 9 || die "the Nginx configuration lock is held"
    local f
    for f in "$@"; do
      if [[ -e $f ]]; then
        mkdir -p "$backup$(dirname "$f")" && cp -a "$f" "$backup$f" && rm -f "$f"
      fi
    done
    if ! nginx -t >/dev/null 2>&1; then
      for f in "$@"; do if [[ -e $backup$f ]]; then cp -a "$backup$f" "$f"; fi; done
      die "nginx -t failed without $*: restored, nothing reloaded"
    fi
    systemctl reload nginx
  ) 9>"$NGINX_LOCK"
  rm -rf "$backup"
}
reload_nginx_without /etc/cloudops/nginx/sites/_panel.conf
ok "panel site removed"
rm -rf /etc/cloudops/panel /srv/cloudops/panel
if ((PURGE)); then mysql --protocol=socket -uroot -e "DROP DATABASE IF EXISTS cloudops_panel; DROP USER IF EXISTS 'cloudops_panel'@'localhost';"; fi
ok "panel removed"

for u in "${MASTERS[@]}"; do systemctl disable --now "$u" 2>/dev/null || true; rm -f "/etc/systemd/system/$u"; done
reload_nginx_without "$BRIDGE"
ok "bridge include removed; Nginx reloaded"
systemctl disable --now cloudops-tls-renew.timer cloudops-tls-renew.service 2>/dev/null || true
systemctl disable --now cloudops-agent.service 2>/dev/null || true
rm -f /etc/systemd/system/cloudops-tls-renew.timer /etc/systemd/system/cloudops-tls-renew.service
rm -f /etc/systemd/system/cloudops-agent.service "$AGENT" /etc/tmpfiles.d/cloudops.conf /etc/logrotate.d/cloudops /etc/logrotate.d/cloudops-*
rm -rf /etc/cloudops /run/cloudops
systemctl daemon-reload
ok "agent and PHP-FPM masters removed"
mysql --protocol=socket -uroot -e "DROP USER IF EXISTS 'cloudops_admin'@'localhost';"
ok "cloudops_admin dropped"
if getent passwd cloudops >/dev/null; then userdel cloudops; fi
if getent group cloudops >/dev/null; then groupdel cloudops; fi
ok "user and group cloudops removed"
if ((PURGE)); then rm -rf /var/lib/cloudops /var/log/cloudops; ok "/var/lib/cloudops and /var/log/cloudops removed"; fi
rmdir /srv/cloudops/apps /srv/cloudops 2>/dev/null || warn "/srv/cloudops is not empty; left in place"
printf '\nCloudOps is uninstalled.\n'
