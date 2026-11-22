#!/usr/bin/env bash
# =============================================================================================
# CloudOps - panel installer (Phases 5 and 7)
# =============================================================================================
#
# Installs the CloudOps panel (Laravel) for the unprivileged 'cloudops' user:
#   /srv/cloudops/panel/releases/<id>/   code, owned by cloudops
#   /srv/cloudops/panel/current          -> the live release
#   /srv/cloudops/panel/shared/          .env (0600) and storage/, kept across releases
#   MySQL database cloudops_panel and user cloudops_panel@localhost IDENTIFIED WITH auth_socket
#   AS 'cloudops' — the panel connects through the socket as its OS user; no password exists.
#   cloudops-panel-fpm.service           the panel's own PHP-FPM master; its pool runs as cloudops
#   cloudops-panel-worker.service        the queue worker that runs deployments, as cloudops
#   cloudops-panel-scheduler.timer       every minute: artisan schedule:run as cloudops (health
#                                        checks every five minutes, local backups every night)
#   /etc/cloudops/nginx/sites/_panel-public.conf
#                                        with --public-hostname: the panel on HTTPS at that name,
#                                        behind Cloudflare Access (checked by the panel itself:
#                                        every request is refused until Access is configured)
#   /etc/cloudops/nginx/sites/_panel-mcp.conf
#                                        with --mcp-hostname: MCP for AI agents at
#                                        https://<that name>/mcp and nothing else, NOT behind
#                                        Cloudflare Access (the MCP token is the authentication),
#                                        only Cloudflare's addresses admitted
#   /etc/cloudops/nginx/sites/_panel.conf
#                                        the panel on 127.0.0.1:8090 ONLY: reachable from the
#                                        server itself or an SSH tunnel, never from the network,
#                                        until Phase 8 puts it behind Cloudflare Access.
# Composer and artisan always run as cloudops, never as root. Nginx (www-data) can read the
# panel's public/ directory and nothing else; it is never added to the cloudops group, which
# would give it the agent socket.
#
# Usage (root): sudo bash install-panel.sh --apply --tarball PATH --sha256 HEX
#               (the tarball and its SHA-256 come from scripts/package-panel.sh)
#               sudo bash install-panel.sh --verify
# =============================================================================================

set -Eeuo pipefail
shopt -s inherit_errexit 2>/dev/null || { echo "bash >= 4.4 is required" >&2; exit 1; }
umask 022
export LC_ALL=C
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

readonly ROOT="/srv/cloudops/panel"
readonly PANEL_USER="cloudops"
readonly WEB_GROUP="www-data"
readonly DB_NAME="cloudops_panel"
readonly DB_USER="cloudops_panel"
readonly PHP="/usr/bin/php8.3"
readonly FPM_BIN="/usr/sbin/php-fpm8.3"
readonly KEEP_RELEASES=3
readonly LISTEN="127.0.0.1:8090"
readonly FPM_CONF="/etc/cloudops/panel/php-fpm.conf"
readonly FPM_SOCK="/run/cloudops/panel/php-fpm.sock"
readonly FPM_UNIT="cloudops-panel-fpm.service"
readonly WORKER_UNIT="cloudops-panel-worker.service"
readonly SCHEDULER="cloudops-panel-scheduler"
readonly SITE="/etc/cloudops/nginx/sites/_panel.conf"
readonly PUBLIC_SITE="/etc/cloudops/nginx/sites/_panel-public.conf"
readonly MCP_SITE="/etc/cloudops/nginx/sites/_panel-mcp.conf"
readonly CERT_ROOT="/etc/cloudops/certs"
readonly REALIP_CONF="/etc/cloudops/nginx/cloudflare-realip.conf"
readonly AGENT_BIN="/usr/local/sbin/cloudops-agent"
readonly BRIDGE="/etc/nginx/conf.d/zz-cloudops.conf"
readonly NGINX_LOCK="/run/lock/nginx-config.lock"

MODE=""
TARBALL=""
EXPECTED_SHA=""
PUBLIC_IP=""
PUBLIC_HOSTNAME=""
MCP_HOSTNAME=""
OWNER_EMAILS=""
ACCESS_TEAM=""
ACCESS_AUD=""
FAILS=0
ok()   { printf '  [ ok ] %s\n' "$*"; }
bad()  { printf '  [FAIL] %s\n' "$*"; FAILS=$((FAILS + 1)); }
die()  { printf '\n[ABORT] %s\n' "$*" >&2; exit 1; }
section() { printf '\n== %s ==\n' "$*"; }
trap 'printf "\n[FAIL] line %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR

# Run a command as the panel user with a clean, panel-owned environment. umask 027: nothing the
# panel writes (the configuration cache holds APP_KEY) is ever readable by other users.
as_panel() {
  (umask 027 && setpriv --reuid="$PANEL_USER" --regid="$PANEL_USER" --init-groups \
    env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="$ROOT" COMPOSER_HOME="$ROOT/.cache/composer" \
    COMPOSER_CACHE_DIR="$ROOT/.cache/composer/cache" "$@")
}

mysql_root() { mysql --protocol=socket --user=root --batch --skip-column-names "$@"; }

usage() {
  echo "usage: install-panel.sh --apply --tarball PATH --sha256 HEX [--public-ip IPV4]" >&2
  echo "         [--public-hostname HOST] [--owner-emails A,B] [--access-team TEAM.cloudflareaccess.com] [--access-aud TAG]" >&2
  echo "         [--mcp-hostname HOST|none]" >&2
  echo "       install-panel.sh --verify" >&2
  exit 2
}

# set_env KEY VALUE: replace KEY's line in the panel's .env, or append it.
set_env() {
  local key=$1 value=$2 env="$ROOT/shared/.env"
  if grep -q "^$key=" "$env"; then
    sed -i "s|^$key=.*\$|$key=$value|" "$env"
  else
    printf '%s=%s\n' "$key" "$value" >>"$env"
  fi
}

# env_value KEY: the value of KEY in the panel's .env ("" when unset).
env_value() { sed -n "s/^$1=//p" "$ROOT/shared/.env" 2>/dev/null | tail -n 1; }

parse_args() {
  while (($#)); do
    case $1 in
      --apply) MODE=apply ;;
      --verify) MODE=verify ;;
      --tarball) TARBALL=${2:-}; shift ;;
      --sha256) EXPECTED_SHA=${2:-}; shift ;;
      --public-ip) PUBLIC_IP=${2:-}; shift ;;
      --public-hostname) PUBLIC_HOSTNAME=${2:-}; shift ;;
      --mcp-hostname) MCP_HOSTNAME=${2:-}; shift ;;
      --owner-emails) OWNER_EMAILS=$(printf '%s' "${2:-}" | tr '[:upper:]' '[:lower:]' | tr -d ' '); shift ;;
      --access-team) ACCESS_TEAM=${2:-}; shift ;;
      --access-aud) ACCESS_AUD=${2:-}; shift ;;
      *) usage ;;
    esac
    shift
  done
  [[ -n $MODE ]] || { usage; }
  if [[ -n ${PUBLIC_IP:-} && ! $PUBLIC_IP =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]]; then
    echo "--public-ip must be an IPv4 address" >&2; exit 2
  fi
  if [[ -n $PUBLIC_HOSTNAME && ! $PUBLIC_HOSTNAME =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$ ]]; then
    echo "--public-hostname must be a lower-case hostname such as panel.example.com" >&2; exit 2
  fi
  if [[ -n $MCP_HOSTNAME && $MCP_HOSTNAME != none && ! $MCP_HOSTNAME =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$ ]]; then
    echo "--mcp-hostname must be a lower-case hostname such as mcp.example.com, or none" >&2; exit 2
  fi
  if [[ -n $OWNER_EMAILS && ! $OWNER_EMAILS =~ ^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}(,[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,})*$ ]]; then
    echo "--owner-emails must be one or more email addresses, comma-separated" >&2; exit 2
  fi
  if [[ -n $ACCESS_TEAM && ! $ACCESS_TEAM =~ ^[a-z0-9][a-z0-9-]{0,62}\.cloudflareaccess\.com$ ]]; then
    echo "--access-team must be <team>.cloudflareaccess.com" >&2; exit 2
  fi
  if [[ -n $ACCESS_AUD && ! $ACCESS_AUD =~ ^[A-Za-z0-9]{16,128}$ ]]; then
    echo "--access-aud must be the Access application's AUD tag" >&2; exit 2
  fi
}

preflight() {
  section "Preflight"
  [[ $EUID -eq 0 ]] || die "run as root"
  getent passwd "$PANEL_USER" >/dev/null || die "user $PANEL_USER missing: run install-agent.sh first"
  getent group "$WEB_GROUP" >/dev/null || die "group $WEB_GROUP missing (host Nginx)"
  if id -nG "$WEB_GROUP" | tr ' ' '\n' | grep -qx "$PANEL_USER"; then
    die "$WEB_GROUP is a member of $PANEL_USER: that would give the web server the agent socket"
  fi
  systemctl is-active --quiet cloudops-agent.service || die "cloudops-agent.service is not active"
  systemctl is-active --quiet mysql.service || die "mysql.service is not active"
  [[ -x $PHP && -x $FPM_BIN && -x /usr/local/bin/composer ]] || die "PHP 8.3 (CLI, FPM) and Composer are required (bootstrap-host.sh)"
  if [[ ! -f $BRIDGE ]] || ! grep -q '^include /etc/cloudops/nginx/sites/\*\.conf;' "$BRIDGE"; then
    die "$BRIDGE is missing: the CloudOps Nginx include is installed in Phase 6"
  fi
  ok "agent, MySQL, PHP, Composer and the CloudOps Nginx include present"
  if [[ $MODE == apply ]]; then
    [[ -f $TARBALL ]] || die "--tarball PATH is required"
    [[ $(sha256sum "$TARBALL" | cut -d' ' -f1) == "$EXPECTED_SHA" ]] || die "tarball sha256 does not match"
    ok "tarball sha256 matches"
  fi
}

write_fpm() {
  install -d -m 0755 -o root -g root /etc/cloudops/panel
  cat >"$FPM_CONF.tmp" <<EOF
; Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
; The panel's own PHP-FPM master, separate from the applications' master (managed by the agent).
[global]
pid = /run/cloudops/panel/php-fpm.pid
error_log = /var/log/cloudops/panel-fpm.log
daemonize = no

[cloudops-panel]
user = $PANEL_USER
group = $PANEL_USER
listen = $FPM_SOCK
listen.owner = $WEB_GROUP
listen.group = $WEB_GROUP
listen.mode = 0660

pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 30s
pm.max_requests = 500
; File Manager transfers (an upload handed to the agent, a download streamed back) can take
; minutes; ordinary pages answer in milliseconds.
request_terminate_timeout = 600s
catch_workers_output = yes
decorate_workers_output = no
clear_env = yes
security.limit_extensions = .php

php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[error_log] = $ROOT/shared/storage/logs/php-error.log
php_admin_value[open_basedir] = $ROOT/:/run/cloudops/agent.sock:/run/mysqld/:/var/run/mysqld/
php_admin_value[upload_tmp_dir] = $ROOT/shared/tmp
php_admin_value[sys_temp_dir] = $ROOT/shared/tmp
php_admin_value[session.save_path] = $ROOT/shared/tmp
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 60
; File Manager uploads arrive in chunks of 8 MiB (raw request bodies).
php_admin_value[post_max_size] = 12M
php_admin_value[upload_max_filesize] = 12M
EOF
  chmod 0644 "$FPM_CONF.tmp"
  "$FPM_BIN" --test --fpm-config "$FPM_CONF.tmp" >/dev/null 2>&1 || { rm -f "$FPM_CONF.tmp"; die "php-fpm --test refused the panel pool"; }
  mv -f "$FPM_CONF.tmp" "$FPM_CONF"

  cat >"/etc/systemd/system/$FPM_UNIT" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
[Unit]
Description=CloudOps panel PHP-FPM (pool runs as $PANEL_USER)
After=network.target mysql.service cloudops-agent.service

[Service]
Type=notify
ExecStartPre=$FPM_BIN --test --fpm-config $FPM_CONF
ExecStart=$FPM_BIN --nodaemonize --fpm-config $FPM_CONF
ExecReload=/bin/kill -USR2 \$MAINPID
RuntimeDirectory=cloudops/panel
RuntimeDirectoryMode=0755
Restart=on-failure
RestartSec=2s
PrivateTmp=yes
ProtectHome=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
MemoryMax=1G
CPUQuota=100%
TasksMax=256

[Install]
WantedBy=multi-user.target
EOF

  cat >"/etc/systemd/system/$WORKER_UNIT" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
# Runs queued deployments through the agent, one at a time, as $PANEL_USER.
[Unit]
Description=CloudOps panel queue worker (runs as $PANEL_USER)
After=network.target mysql.service cloudops-agent.service

[Service]
Type=simple
User=$PANEL_USER
Group=$PANEL_USER
UMask=0027
WorkingDirectory=$ROOT/current
ExecStart=$PHP $ROOT/current/artisan queue:work database --queue=deployments,default --tries=1 --timeout=1900 --sleep=3 --max-time=3600
Restart=always
RestartSec=5s
# queue:work finishes the job in progress on SIGTERM: a deployment is never cut short.
KillSignal=SIGTERM
TimeoutStopSec=1950
NoNewPrivileges=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=full
MemoryMax=512M
CPUQuota=100%
TasksMax=64

[Install]
WantedBy=multi-user.target
EOF

  cat >"/etc/systemd/system/$SCHEDULER.service" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
[Unit]
Description=CloudOps panel scheduler (artisan schedule:run as $PANEL_USER)
After=network.target mysql.service cloudops-agent.service

[Service]
Type=oneshot
User=$PANEL_USER
Group=$PANEL_USER
UMask=0027
WorkingDirectory=$ROOT/current
ExecStart=$PHP $ROOT/current/artisan schedule:run --no-interaction
TimeoutStartSec=600
NoNewPrivileges=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=full
MemoryMax=512M
CPUQuota=100%
TasksMax=64
EOF

  cat >"/etc/systemd/system/$SCHEDULER.timer" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
[Unit]
Description=Run the CloudOps panel scheduler every minute

[Timer]
OnCalendar=*-*-* *:*:00
AccuracySec=1s

[Install]
WantedBy=timers.target
EOF
  systemctl daemon-reload
  ok "$FPM_CONF, $FPM_UNIT, $WORKER_UNIT and $SCHEDULER.timer"
}

write_site() {
  local tmp backup=""
  tmp=$(mktemp)
  cat >"$tmp" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
# The CloudOps panel, on the loopback interface only: reachable from the server itself or an SSH
# tunnel, never from the network. Phase 8 puts it behind Cloudflare Access on its own hostname.
server {
    listen $LISTEN;
    root $ROOT/current/public;
    index index.php;
    charset utf-8;
    server_tokens off;
    client_max_body_size 12m;
    disable_symlinks if_not_owner;

    access_log /var/log/cloudops/panel-access.log;
    error_log /var/log/cloudops/panel-error.log;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "same-origin" always;

    location ~ /\.(?!well-known) {
        deny all;
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ ^/index\.php(/|\$) {
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_split_path_info ^(.+\.php)(/.*)\$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        # The loopback site is not behind Cloudflare Access (the panel skips that check here).
        fastcgi_param CLOUDOPS_LOOPBACK 1;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 600s;
    }

    location ~ \.php\$ {
        return 404;
    }
}
EOF
  install_site "$tmp" "$SITE" "listen $LISTEN"
}

# install_site TMP DEST WHAT: put a site in place under the shared Nginx lock; nginx -t first,
# the previous file back (or none) when it fails, a graceful reload when it passes.
install_site() {
  local tmp=$1 dest=$2 what=$3 backup=""
  if [[ -f $dest ]] && cmp -s "$tmp" "$dest"; then
    rm -f "$tmp"
    ok "$dest unchanged"
    return
  fi
  (
    flock -w 60 9 || die "the Nginx configuration lock is held"
    if [[ -f $dest ]]; then backup=$(mktemp) && cp -p "$dest" "$backup"; fi
    install -m 0644 -o root -g root "$tmp" "$dest"
    if ! nginx -t >/dev/null 2>&1; then
      if [[ -n $backup ]]; then cp -p "$backup" "$dest"; else rm -f "$dest"; fi
      die "nginx -t failed with $dest; the previous state was restored and nothing was reloaded"
    fi
    systemctl reload nginx
    [[ -z $backup ]] || rm -f "$backup"
  ) 9>"$NGINX_LOCK"
  rm -f "$tmp"
  ok "$dest ($what), nginx -t passed, Nginx reloaded"
}

# panel_cert HOST: the CloudOps certificate whose names cover HOST (a managed domain's, from the
# agent's tls.status), or nothing.
panel_cert() {
  "$AGENT_BIN" call tls.status 2>/dev/null | python3 -c '
import json, sys
host = sys.argv[1]
d = json.load(sys.stdin)
def covers(names):
    for n in names:
        if n == host or (n.startswith("*.") and host.count(".") >= 2 and host.split(".", 1)[1] == n[2:]):
            return True
    return False
certs = [c for c in d.get("result", {}).get("certificates", []) if covers(c["names"]) and c["status"] != "expired"]
certs.sort(key=lambda c: (not c["name"].startswith("zone-"), c["name"]))
print(certs[0]["name"] if certs else "")' "$1"
}

# The panel on HTTPS at its public hostname, behind Cloudflare Access. The panel refuses every
# request through this site until Access is configured (CLOUDOPS_PUBLIC), so writing it never
# exposes the sign-in page.
write_public_site() {
  local host cert tmp owner
  host=${PUBLIC_HOSTNAME:-$(env_value CLOUDOPS_PANEL_HOSTNAME)}
  if [[ -z $host ]]; then
    [[ -f $PUBLIC_SITE ]] && ok "$PUBLIC_SITE kept (no CLOUDOPS_PANEL_HOSTNAME)"
    return
  fi
  owner=$("$AGENT_BIN" call nginx.hostnames.read 2>/dev/null | python3 -c '
import json, sys
h = [e for e in json.load(sys.stdin)["result"]["hostnames"] if e["hostname"] == sys.argv[1]]
print("" if not h else ("panel" if h[0]["owner"] == "cloudops" and not h[0].get("slug") else h[0]["owner"] + ":" + h[0].get("slug", "")))' "$host")
  [[ -z $owner || $owner == panel ]] || die "$host is already served by $owner; choose another panel hostname"
  cert=$(panel_cert "$host")
  [[ -n $cert ]] || die "no CloudOps certificate covers $host: make its domain a managed domain first (agent tls.zone.add)"
  [[ -f $REALIP_CONF ]] || die "$REALIP_CONF is missing (written by the agent with the first HTTPS site)"
  tmp=$(mktemp)
  cat >"$tmp" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
# The CloudOps panel at https://$host, behind Cloudflare Access: the panel checks the Access
# token on every request (CLOUDOPS_PUBLIC) and refuses all of them while Access is not configured.
# Certificate: $cert (managed and renewed by the agent).
server {
    listen 80;
    listen [::]:80;
    server_name $host;
    server_tokens off;
    location / {
        return 301 https://\$host\$request_uri;
    }
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name $host;
    ssl_certificate $CERT_ROOT/$cert/live/cert.pem;
    ssl_certificate_key $CERT_ROOT/$cert/live/key.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:cloudops_tls:10m;
    ssl_session_timeout 1d;
    add_header Strict-Transport-Security "max-age=31536000" always;
    include $REALIP_CONF;

    root $ROOT/current/public;
    index index.php;
    charset utf-8;
    server_tokens off;
    client_max_body_size 12m;
    disable_symlinks if_not_owner;

    access_log /var/log/cloudops/panel-public-access.log;
    error_log /var/log/cloudops/panel-public-error.log;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "same-origin" always;

    location ~ /\.(?!well-known) {
        deny all;
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ ^/index\.php(/|\$) {
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_split_path_info ^(.+\.php)(/.*)\$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        # Through this site the panel requires a valid Cloudflare Access token on every request.
        fastcgi_param CLOUDOPS_PUBLIC 1;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 600s;
    }

    location ~ \.php\$ {
        return 404;
    }
}
EOF
  install_site "$tmp" "$PUBLIC_SITE" "https://$host, certificate $cert"
}

# The agents' own address: https://<CLOUDOPS_MCP_HOSTNAME>/mcp and nothing else. It is not behind
# Cloudflare Access, so the MCP token is the only authentication: Nginx admits only Cloudflare's
# addresses, answers 404 to every other path, and hands PHP a fixed request (/mcp served by
# index.php, not the client's URL), so no address can reach another panel page through this site.
write_mcp_site() {
  local host cert tmp owner ranges
  host=$(env_value CLOUDOPS_MCP_HOSTNAME)
  if [[ -z $host ]]; then
    if [[ -f $MCP_SITE ]]; then
      (
        flock -w 60 9 || die "the Nginx configuration lock is held"
        rm -f "$MCP_SITE"
        nginx -t >/dev/null 2>&1 || die "nginx -t failed after removing $MCP_SITE"
        systemctl reload nginx
      ) 9>"$NGINX_LOCK"
      ok "$MCP_SITE removed (no CLOUDOPS_MCP_HOSTNAME)"
    fi
    return
  fi
  owner=$("$AGENT_BIN" call nginx.hostnames.read 2>/dev/null | python3 -c '
import json, sys
h = [e for e in json.load(sys.stdin)["result"]["hostnames"] if e["hostname"] == sys.argv[1]]
print("" if not h else ("panel" if h[0]["owner"] == "cloudops" and not h[0].get("slug") else h[0]["owner"] + ":" + h[0].get("slug", "")))' "$host")
  [[ -z $owner || $owner == panel ]] || die "$host is already served by $owner; choose another MCP hostname"
  cert=$(panel_cert "$host")
  [[ -n $cert ]] || die "no CloudOps certificate covers $host: make its domain a managed domain first (agent tls.zone.add)"
  [[ -f $REALIP_CONF ]] || die "$REALIP_CONF is missing (written by the agent with the first HTTPS site)"
  ranges=$(sed -n 's/^set_real_ip_from \([0-9a-fA-F.:/]*\);$/    \1 1;/p' "$REALIP_CONF")
  [[ -n $ranges ]] || die "$REALIP_CONF lists no Cloudflare address ranges"
  tmp=$(mktemp)
  cat >"$tmp" <<EOF
# Managed by scripts/install-panel.sh (CloudOps repository) - do not edit.
# MCP for AI agents at https://$host/mcp, NOT behind Cloudflare Access: the MCP token
# (Authorization: Bearer) is the authentication. That one path only, from Cloudflare's addresses
# only (ranges copied from $REALIP_CONF). Certificate: $cert (managed and renewed by the agent).
geo \$realip_remote_addr \$cloudops_mcp_via_cloudflare {
    default 0;
$ranges
}

server {
    listen 80;
    listen [::]:80;
    server_name $host;
    server_tokens off;
    location / {
        return 301 https://\$host\$request_uri;
    }
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name $host;
    ssl_certificate $CERT_ROOT/$cert/live/cert.pem;
    ssl_certificate_key $CERT_ROOT/$cert/live/key.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:cloudops_tls:10m;
    ssl_session_timeout 1d;
    add_header Strict-Transport-Security "max-age=31536000" always;
    include $REALIP_CONF;

    root $ROOT/current/public;
    charset utf-8;
    server_tokens off;
    client_max_body_size 12m;

    access_log /var/log/cloudops/panel-mcp-access.log;
    error_log /var/log/cloudops/panel-mcp-error.log;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "no-referrer" always;

    # \$realip_remote_addr is the TCP peer before CF-Connecting-IP replaces it: it cannot be faked.
    if (\$cloudops_mcp_via_cloudflare = 0) {
        return 403;
    }

    location = /mcp {
        # A fixed request: whatever the client asked for, PHP sees /mcp served by index.php.
        fastcgi_pass unix:$FPM_SOCK;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param DOCUMENT_URI /index.php;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_param REQUEST_URI /mcp;
        fastcgi_param PATH_INFO "";
        fastcgi_param QUERY_STRING "";
        fastcgi_param REQUEST_METHOD \$request_method;
        fastcgi_param CONTENT_TYPE \$content_type;
        fastcgi_param CONTENT_LENGTH \$content_length;
        fastcgi_param SERVER_PROTOCOL \$server_protocol;
        fastcgi_param REQUEST_SCHEME https;
        fastcgi_param HTTPS on;
        fastcgi_param GATEWAY_INTERFACE CGI/1.1;
        fastcgi_param SERVER_SOFTWARE nginx;
        fastcgi_param REMOTE_ADDR \$remote_addr;
        fastcgi_param REMOTE_PORT \$remote_port;
        fastcgi_param SERVER_ADDR \$server_addr;
        fastcgi_param SERVER_PORT 443;
        fastcgi_param SERVER_NAME $host;
        fastcgi_param REDIRECT_STATUS 200;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 120s;
    }

    location / {
        return 404;
    }
}
EOF
  install_site "$tmp" "$MCP_SITE" "https://$host/mcp, certificate $cert"
}

apply() {
  section "Database (auth_socket, no password)"
  mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
    CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED WITH auth_socket AS '$PANEL_USER';
    GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';"
  ok "database $DB_NAME and user $DB_USER@localhost (auth_socket as $PANEL_USER)"

  section "Layout"
  # The web server may traverse to public/ (group $WEB_GROUP, x only) and read nothing else.
  install -d -m 0710 -o "$PANEL_USER" -g "$WEB_GROUP" "$ROOT" "$ROOT/releases"
  install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$ROOT/shared" "$ROOT/shared/tmp" "$ROOT/.cache" "$ROOT/.cache/composer"
  # File Manager uploads and downloads pass through here; the agent refuses it unless it is
  # private to the panel user (0700).
  install -d -m 0700 -o "$PANEL_USER" -g "$PANEL_USER" "$ROOT/shared/transfer"
  local d
  for d in app/public app/private framework/cache/data framework/sessions framework/views framework/testing logs; do
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$ROOT/shared/storage/$d"
  done
  ok "$ROOT (0710 $PANEL_USER:$WEB_GROUP)"

  section "Release"
  local id release
  id=$(date -u +%Y%m%dT%H%M%SZ)
  release="$ROOT/releases/$id"
  install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$release"
  install -m 0640 -o root -g "$PANEL_USER" "$TARBALL" "$ROOT/.cache/panel-release.tgz"
  as_panel tar -xzf "$ROOT/.cache/panel-release.tgz" -C "$release" --no-same-owner --no-same-permissions
  rm -f "$ROOT/.cache/panel-release.tgz"
  if [[ ! -f $release/public/build/manifest.json ]]; then
    rm -rf -- "$release"
    die "the tarball has no compiled front-end assets (public/build): build it with scripts/package-panel.sh"
  fi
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
  # Phase 7 moved the panel from no site to $LISTEN: update only the old default value.
  if grep -qx 'APP_URL=http://localhost:8000' "$ROOT/shared/.env"; then
    sed -i "s|^APP_URL=http://localhost:8000\$|APP_URL=http://$LISTEN|" "$ROOT/shared/.env"
    ok "APP_URL set to http://$LISTEN"
  fi
  # The address the Domains page tells the owner to point A records at (and checks them against).
  if [[ -n ${PUBLIC_IP:-} ]]; then
    if grep -q '^CLOUDOPS_PUBLIC_IP=' "$ROOT/shared/.env"; then
      sed -i "s|^CLOUDOPS_PUBLIC_IP=.*\$|CLOUDOPS_PUBLIC_IP=$PUBLIC_IP|" "$ROOT/shared/.env"
    else
      printf 'CLOUDOPS_PUBLIC_IP=%s\n' "$PUBLIC_IP" >>"$ROOT/shared/.env"
    fi
    ok "CLOUDOPS_PUBLIC_IP set to $PUBLIC_IP"
  fi
  # The public panel (Phase 8): its hostname, who may create the owner account in the browser,
  # and the Cloudflare Access application the panel checks every request against.
  if [[ -n $PUBLIC_HOSTNAME ]]; then
    set_env CLOUDOPS_PANEL_HOSTNAME "$PUBLIC_HOSTNAME"
    set_env APP_URL "https://$PUBLIC_HOSTNAME"
    ok "CLOUDOPS_PANEL_HOSTNAME=$PUBLIC_HOSTNAME, APP_URL=https://$PUBLIC_HOSTNAME"
  fi
  if [[ -n $OWNER_EMAILS ]]; then set_env CLOUDOPS_OWNER_EMAILS "$OWNER_EMAILS"; ok "CLOUDOPS_OWNER_EMAILS set ($OWNER_EMAILS)"; fi
  if [[ -n $ACCESS_TEAM ]]; then set_env CLOUDOPS_ACCESS_TEAM_DOMAIN "$ACCESS_TEAM"; ok "CLOUDOPS_ACCESS_TEAM_DOMAIN=$ACCESS_TEAM"; fi
  if [[ -n $ACCESS_AUD ]]; then set_env CLOUDOPS_ACCESS_AUD "$ACCESS_AUD"; ok "CLOUDOPS_ACCESS_AUD set"; fi
  # The agents' own address (MCP), outside Cloudflare Access; "none" goes back to the panel's address.
  if [[ $MCP_HOSTNAME == none ]]; then
    sed -i '/^CLOUDOPS_MCP_HOSTNAME=/d' "$ROOT/shared/.env"
    ok "CLOUDOPS_MCP_HOSTNAME removed (agents use the panel's address)"
  elif [[ -n $MCP_HOSTNAME ]]; then
    [[ $MCP_HOSTNAME != "$(env_value CLOUDOPS_PANEL_HOSTNAME)" ]] || die "--mcp-hostname must differ from the panel's hostname"
    set_env CLOUDOPS_MCP_HOSTNAME "$MCP_HOSTNAME"
    ok "CLOUDOPS_MCP_HOSTNAME=$MCP_HOSTNAME"
  fi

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
  # The domains the server already secures become verified domains of the first account (M4).
  (cd "$release" && as_panel "$PHP" artisan cloudops:domains:adopt --no-interaction 2>&1 | tail -n 1)
  (cd "$release" && as_panel "$PHP" artisan optimize --no-interaction >/dev/null)
  ok "optimize (as $PANEL_USER)"

  # Private by default; public/ alone is readable by the web server.
  chmod -R u=rwX,g=rX,o= "$release"
  chgrp "$WEB_GROUP" "$release" && chmod 0710 "$release"
  chgrp -R "$WEB_GROUP" "$release/public"
  ok "permissions: public/ readable by $WEB_GROUP, everything else private to $PANEL_USER"

  as_panel ln -sfn "releases/$id" "$ROOT/current.tmp"
  mv -T "$ROOT/current.tmp" "$ROOT/current"
  ok "current -> releases/$id"

  section "Services"
  write_fpm
  systemctl enable --quiet "$FPM_UNIT" "$WORKER_UNIT"
  systemctl restart "$FPM_UNIT"
  ok "$FPM_UNIT (re)started"
  # A worker that is running a deployment finishes it first (queue:restart is graceful).
  (cd "$ROOT/current" && as_panel "$PHP" artisan queue:restart --no-interaction >/dev/null)
  systemctl start "$WORKER_UNIT"
  ok "$WORKER_UNIT enabled (queue:restart signalled)"
  systemctl enable --now --quiet "$SCHEDULER.timer"
  ok "$SCHEDULER.timer enabled"
  write_site
  write_public_site
  write_mcp_site

  local old
  while IFS= read -r old; do
    [[ -n $old ]] && rm -rf -- "$ROOT/releases/$old" && ok "removed old release $old"
  done < <(find "$ROOT/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | head -n -"$KEEP_RELEASES")
}

verify_public_site() {
  local host team cert served file
  host=$(env_value CLOUDOPS_PANEL_HOSTNAME)
  [[ -n $host ]] || { ok "no public panel hostname (loopback only)"; return; }
  if [[ -f $PUBLIC_SITE ]] && grep -q 'fastcgi_param CLOUDOPS_PUBLIC 1;' "$PUBLIC_SITE" && ! grep -q CLOUDOPS_LOOPBACK "$PUBLIC_SITE"; then
    ok "$PUBLIC_SITE: https://$host, Access required by the panel"
  else
    bad "$PUBLIC_SITE is missing or does not require Access"
  fi
  code=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 10 -H "Host: $host" http://127.0.0.1/login || true)
  if [[ $code == "301 https://$host/login" ]]; then ok "http://$host redirects to https"; else bad "http://$host -> $code"; fi
  code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 10 --resolve "$host:443:127.0.0.1" "https://$host/login" || true)
  if [[ $code == 403 ]]; then ok "https://$host without a Cloudflare Access token: refused (403)"; else bad "https://$host without an Access token -> $code"; fi
  code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 10 --resolve "$host:443:127.0.0.1" -H 'Cf-Access-Jwt-Assertion: forged.token.value' "https://$host/setup" || true)
  if [[ $code == 403 ]]; then ok "a forged Access token: refused (403)"; else bad "a forged Access token -> $code"; fi
  file=$(sed -n 's/^ *ssl_certificate \(.*\)\/live\/cert.pem;/\1/p' "$PUBLIC_SITE" | head -n 1)
  cert=$(openssl x509 -in "$file/live/cert.pem" -noout -serial 2>/dev/null)
  served=$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$host" 2>/dev/null | openssl x509 -noout -serial 2>/dev/null)
  if [[ -n $cert && $cert == "$served" ]]; then ok "https://$host serves its managed certificate"; else bad "https://$host serves another certificate"; fi
  team=$(env_value CLOUDOPS_ACCESS_TEAM_DOMAIN)
  if [[ -n $team && -n $(env_value CLOUDOPS_ACCESS_AUD) ]]; then
    ok "Cloudflare Access configured (team $team)"
  else
    printf '  [warn] %s\n' "Cloudflare Access is not configured yet: the public panel refuses every request"
  fi
}

verify_mcp_site() {
  local host code file cert served
  host=$(env_value CLOUDOPS_MCP_HOSTNAME)
  if [[ -z $host ]]; then
    if [[ -f $MCP_SITE ]]; then bad "$MCP_SITE exists without CLOUDOPS_MCP_HOSTNAME"; else ok "no dedicated MCP hostname (agents use the panel's address)"; fi
    return
  fi
  # shellcheck disable=SC2016 # Nginx variables, matched literally
  if [[ -f $MCP_SITE ]] && grep -qF 'if ($cloudops_mcp_via_cloudflare = 0)' "$MCP_SITE" && grep -qF 'location = /mcp {' "$MCP_SITE" \
    && grep -qF 'fastcgi_param REQUEST_URI /mcp;' "$MCP_SITE" && ! grep -qE 'CLOUDOPS_PUBLIC|CLOUDOPS_LOOPBACK|try_files|include fastcgi_params' "$MCP_SITE"; then
    ok "$MCP_SITE: https://$host/mcp only, only Cloudflare's addresses admitted"
  else
    bad "$MCP_SITE is missing, or not limited to /mcp from Cloudflare's addresses"
  fi
  code=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 10 -H "Host: $host" http://127.0.0.1/mcp || true)
  if [[ $code == "301 https://$host/mcp" ]]; then ok "http://$host redirects to https"; else bad "http://$host -> $code"; fi
  code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 10 --resolve "$host:443:127.0.0.1" -X POST "https://$host/mcp" || true)
  if [[ $code == 403 ]]; then ok "https://$host/mcp from an address that is not Cloudflare's: refused (403)"; else bad "https://$host/mcp from outside Cloudflare -> $code"; fi
  file=$(sed -n 's/^ *ssl_certificate \(.*\)\/live\/cert.pem;/\1/p' "$MCP_SITE" | head -n 1)
  cert=$(openssl x509 -in "$file/live/cert.pem" -noout -serial 2>/dev/null)
  served=$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$host" 2>/dev/null | openssl x509 -noout -serial 2>/dev/null)
  if [[ -n $cert && $cert == "$served" ]]; then ok "https://$host serves its managed certificate"; else bad "https://$host serves another certificate"; fi
}

verify() {
  section "Verify"
  local st out code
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
  if id -nG "$WEB_GROUP" | tr ' ' '\n' | grep -qx "$PANEL_USER"; then bad "$WEB_GROUP is in group $PANEL_USER"; else ok "$WEB_GROUP is not in group $PANEL_USER (no path to the agent socket)"; fi
  st=$(stat -c '%U:%G %a' "$ROOT")
  if [[ $st == "$PANEL_USER:$WEB_GROUP 710" ]]; then ok "$ROOT $st"; else bad "$ROOT is $st"; fi
  st=$(stat -c '%a' "$ROOT/current/bootstrap/cache/config.php" 2>/dev/null || echo missing)
  if [[ $st =~ ^[67][04]0$ ]]; then ok "the configuration cache is private ($st)"; else bad "bootstrap/cache/config.php is $st"; fi
  if setpriv --reuid=nobody --regid=nogroup --clear-groups cat "$ROOT/current/artisan" >/dev/null 2>&1; then
    bad "another user can read the panel's code"
  else
    ok "other users cannot read the panel's code"
  fi
  # queue:restart makes the worker exit; systemd starts it again after RestartSec (5 s).
  local u i
  for u in "$FPM_UNIT" "$WORKER_UNIT"; do
    for ((i = 0; i < 20; i++)); do systemctl is-active --quiet "$u" && break; sleep 1; done
    if systemctl is-active --quiet "$u"; then ok "$u active"; else bad "$u is not active"; fi
  done
  if systemctl is-active --quiet "$SCHEDULER.timer"; then ok "$SCHEDULER.timer active"; else bad "$SCHEDULER.timer is not active"; fi
  if [[ $(stat -c '%U:%G %a' "$FPM_SOCK" 2>/dev/null) == "$WEB_GROUP:$WEB_GROUP 660" ]]; then ok "$FPM_SOCK $WEB_GROUP 0660"; else bad "$FPM_SOCK has the wrong owner or mode"; fi
  out=$(ss -H -ltn | awk '{print $4}' | grep -E ':8090$' || true)
  if [[ $out == "$LISTEN" ]]; then ok "the panel listens on $LISTEN only"; else bad "panel listeners: ${out:-none}"; fi
  if ss -H -ltnp | grep -q 'php'; then bad "a PHP process listens on the network"; else ok "no PHP process listens on the network"; fi
  code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "http://$LISTEN/up" || true)
  if [[ $code == 200 ]]; then ok "GET http://$LISTEN/up -> 200"; else bad "GET http://$LISTEN/up -> $code"; fi
  code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 -X POST -H 'Content-Type: application/json' -d '{}' "http://$LISTEN/hooks/github/nosuchapp" || true)
  if [[ $code == 403 ]]; then ok "an unsigned webhook is refused (403)"; else bad "unsigned webhook -> $code"; fi
  verify_public_site
  verify_mcp_site
  ((FAILS == 0)) || die "$FAILS check(s) failed"
  ok "panel installation verified"
}

parse_args "$@"
preflight
case $MODE in
  apply) apply; verify ;;
  verify) verify ;;
esac
