#!/usr/bin/env bash
#
# CloudOps — read-only VPS audit (v1.1)
#
# Collects what CloudOps needs to know about an existing VPS before anything is
# designed for it. Works on Debian/Ubuntu and RHEL-family servers (Oracle Linux,
# Rocky, Alma), x86_64 and ARM.
#
# Details that CloudForge already records reliably (Docker networks and volumes,
# Jenkins pipeline definitions, Cloudflare DNS and zone settings, provider
# firewall rules) are not rediscovered here; they are copied from CloudForge
# into docs/03-infrastructure-audit.md section 0. This script verifies what is
# actually on disk, including CloudForge's footprint (section 19).
#
# The script is strictly read-only:
#   - it never writes, moves or deletes files (not even temp files)
#   - it never starts, stops, restarts or reloads services
#   - it never installs or updates packages
#   - it makes no network calls
#   - it never prints passwords, keys, tokens, .env values or DB credentials
# Anything it cannot inspect safely is labelled [NOT INSPECTED].
#
# Recommended way to run it (the script is never stored on the server and the
# report is written on your own machine):
#
#   ssh root@your-vps 'bash -s' < scripts/vps-audit.sh > vps-audit-report.txt
#
# See docs/03-infrastructure-audit.md for other ways to run it.
#
# Everything below is wrapped in functions and only executed by the last line,
# so bash has read the whole script before running anything. That matters when
# the script is piped through `bash -s`: no command can swallow the rest of it.

set -u
export LC_ALL=C
export HISTFILE=/dev/null MYSQL_HISTFILE=/dev/null
export PATH="$PATH:/usr/local/sbin:/usr/sbin:/sbin"

AUDIT_VERSION="1.1"
IS_ROOT=0
[ "$(id -u)" -eq 0 ] && IS_ROOT=1

NOT_INSPECTED=()   # things skipped during this run
RISKS=()           # findings that matter for CloudOps taking over ports 80/443
DOMAINS=""         # "domain<TAB>source" lines collected from every config source
NGINX_FILES=()
APACHE_FILES=()
LISTEN=""
DOCKER_OK=0
UFW_ACTIVE=0
CF_ORIGIN_CERTS=0
CF_CERTBOT=0
CLOUDFORGE_SITES=""  # "file<TAB>server_names" lines for CloudForge-managed Nginx sites

# ---------------------------------------------------------------- helpers ----

section()   { printf '\n\n======================================================================\n## %s\n======================================================================\n' "$1"; }
sub()       { printf '\n--- %s ---\n' "$1"; }
have()      { command -v "$1" >/dev/null 2>&1; }
skip()      { printf '[NOT INSPECTED] %s\n' "$1"; NOT_INSPECTED+=("$1"); }
risk()      { RISKS+=("$1"); }
run()       { timeout 25 "$@" 2>/dev/null; }      # bounded, errors hidden
nocomment() { grep -vE '^[[:space:]]*(#|;|$)'; }  # drop comments and blank lines
yesno()     { if "$@" >/dev/null 2>&1; then echo yes; else echo no; fi; }
add_domain() { DOMAINS+="$1"$'\t'"$2"$'\n'; }

# Who owns an Nginx config file: CloudForge marks its sites by file name and header,
# CloudOps keeps its sites under /etc/cloudops; everything else is "other".
nginx_owner() {
  case "$1" in
    /etc/cloudops/*) echo "cloudops"; return ;;
    */cloudforge-*) echo "cloudforge"; return ;;
  esac
  if grep -qE '^# (cloudforge-site:|Managed by CloudForge|cloudforge-domain:)' "$1" 2>/dev/null; then echo "cloudforge"
  else echo "other"; fi
}

# Masks anything that looks like a secret. Applied to every line taken from
# config files, cron entries, process arguments and service definitions.
redact() {
  sed -E \
    -e 's#://[^/[:space:]:@]+:[^/[:space:]@]+@#://***:***@#g' \
    -e 's/((pass(word|wd)?|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth[_-]?key|credentials?)[[:space:]]*[=:][[:space:]]*)[^[:space:]]+/\1***REDACTED***/Ig' \
    -e 's/((Bearer|Basic)[[:space:]]+)[^[:space:]]+/\1***REDACTED***/Ig' \
    -e 's/(--password[= ])[^[:space:]]+/\1***REDACTED***/Ig' \
    -e 's/((mysql|mysqldump|mariadb|mariadb-dump|mysqladmin)[^|;&]*[[:space:]]-p)[^[:space:]]+/\1***REDACTED***/g' \
    -e 's/[A-Za-z0-9_-]{32,}/***REDACTED-TOKEN***/g'
}

# Version probes for tools that may create caches in $HOME (composer, npm) run
# as 'nobody' with a non-existent home, so they cannot write anything.
probe() {
  local envs=(HOME=/nonexistent COMPOSER_HOME=/nonexistent COMPOSER_CACHE_DIR=/nonexistent
              COMPOSER_DISABLE_NETWORK=1 npm_config_cache=/nonexistent npm_config_update_notifier=false)
  if [ "$IS_ROOT" -eq 1 ]; then
    have runuser || return 0
    timeout 25 runuser -u nobody -- env "${envs[@]}" "$@" 2>/dev/null
  else
    timeout 25 env "${envs[@]}" "$@" 2>/dev/null
  fi
}

# Prints domains, issuer and expiry of one PEM certificate. Never touches keys.
cert_info() {
  local c="$1" end days issuer sans d
  end=$(openssl x509 -in "$c" -noout -enddate 2>/dev/null | cut -d= -f2)
  if [ -z "$end" ]; then echo "  $c (could not be parsed)"; return; fi
  days=$(( ( $(date -d "$end" +%s) - $(date +%s) ) / 86400 ))
  issuer=$(openssl x509 -in "$c" -noout -issuer 2>/dev/null | sed 's/^issuer= *//')
  sans=$(openssl x509 -in "$c" -noout -text 2>/dev/null | grep -A1 'Subject Alternative Name' | tail -1 | sed 's/DNS://g; s/^[[:space:]]*//')
  echo "  $c"
  echo "    domains: ${sans:-$(openssl x509 -in "$c" -noout -subject 2>/dev/null)}"
  echo "    issuer:  $issuer"
  echo "    expires: $end ($days days left)"
  case "$issuer" in
    *[Cc]loud[Ff]lare*) echo "    note:    Cloudflare Origin certificate"; CF_ORIGIN_CERTS=$((CF_ORIGIN_CERTS + 1)) ;;
  esac
  [ "$days" -lt 15 ] && risk "Certificate $c expires in $days days."
  for d in $(printf '%s' "$sans" | tr ',' ' '); do add_domain "$d" "certificate"; done
}

# ---------------------------------------------------------------- sections ---

s00_header() {
  printf '# CloudOps VPS audit report (script v%s)\n' "$AUDIT_VERSION"
  printf 'Generated: %s\n' "$(date -u '+%Y-%m-%d %H:%M:%S UTC')"
  if [ "$IS_ROOT" -eq 1 ]; then echo "Running as root: yes"
  else echo "Running as root: NO — many sections will be incomplete. Re-run with sudo."; fi
  echo "Mode: read-only. Secrets are masked as ***REDACTED***. Skipped items are marked [NOT INSPECTED]."
}

s01_os() {
  section "1. Operating system and host"
  grep -E '^(PRETTY_NAME|ID|VERSION_ID)=' /etc/os-release 2>/dev/null || skip "/etc/os-release not readable"
  echo "Kernel: $(uname -r) ($(uname -m))"
  have systemd-detect-virt && echo "Virtualization: $(systemd-detect-virt 2>/dev/null)"
  echo "Uptime: $(uptime -p 2>/dev/null)"
  echo "Load average (1/5/15 min): $(cut -d' ' -f1-3 /proc/loadavg 2>/dev/null)"
  have timedatectl && echo "Timezone: $(run timedatectl show -p Timezone --value)"
  have systemctl && echo "Init: systemd $(systemctl --version 2>/dev/null | head -1 | awk '{print $2}')"
}

s02_resources() {
  local mem_mb root_use
  section "2. CPU, memory and disk"
  echo "CPU cores: $(nproc 2>/dev/null)"
  have lscpu && lscpu 2>/dev/null | grep -E '^(Model name|Architecture|Socket\(s\)|Thread\(s\) per core)'

  sub "Memory"
  free -h 2>/dev/null
  mem_mb=$(awk '/^MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null)
  [ -n "$mem_mb" ] && [ "$mem_mb" -lt 2048 ] && risk "Less than 2 GB RAM (${mem_mb} MB): Composer and npm builds may fail or slow down live sites."

  sub "Swap"
  if swapon --show 2>/dev/null | grep -q .; then swapon --show 2>/dev/null
  else echo "(no swap configured)"; risk "No swap configured: a Composer or npm build can push the server out of memory."; fi

  sub "Disk"
  df -hT -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs 2>/dev/null
  root_use=$(df -P / 2>/dev/null | awk 'NR==2 {gsub("%","",$5); print $5}')
  [ -n "$root_use" ] && [ "$root_use" -ge 80 ] && risk "Root filesystem is ${root_use}% full: releases and backups need free space."

  sub "Top 15 processes by memory (arguments redacted and truncated)"
  ps -eo user:16,pid,%mem,rss,args --sort=-rss 2>/dev/null | head -16 | cut -c1-180 | redact
}

s03_network() {
  local p80 owners
  section "3. Network and listening ports"
  sub "Network interfaces (Docker bridges hidden; mask the addresses before sharing if you prefer)"
  have ip && ip -brief address 2>/dev/null | grep -vE '^(lo|veth|br-|docker)'

  if have ss; then LISTEN=$(ss -tulpn 2>/dev/null | tail -n +2)
  elif have netstat; then LISTEN=$(netstat -tulpn 2>/dev/null | tail -n +3)
  else skip "listening ports (neither ss nor netstat is available)"; fi
  [ "$IS_ROOT" -eq 0 ] && skip "process names of sockets owned by other users (needs root)"

  sub "All listening sockets"
  printf '%s\n' "$LISTEN"

  sub "Who is listening on ports 80 and 443"
  p80=$(printf '%s\n' "$LISTEN" | grep -E '[:.](80|443)[[:space:]]')
  if [ -z "$p80" ]; then
    echo "Nothing is listening on port 80 or 443."
  else
    printf '%s\n' "$p80"
    owners=$( { printf '%s\n' "$p80" | grep -oE '\(\("[^"]+"' | tr -d '("'
                printf '%s\n' "$p80" | grep -oE '[0-9]+/[^[:space:]]+' | cut -d/ -f2; } | sort -u | tr '\n' ' ')
    echo "Owning processes: ${owners:-unknown}"
    case "$owners" in
      *docker-proxy*) risk "Ports 80/443 are published by a Docker container (docker-proxy). CloudOps needs host Nginx on 80/443; changing the edge is done through CloudForge (D-14)." ;;
      "nginx ") echo "Host Nginx owns 80/443: the expected setup (scenario A in docs/02-architecture.md section 7)." ;;
      *) risk "Ports 80/443 are currently owned by: ${owners:-unknown process}. CloudOps needs host Nginx on 80/443; changing the edge is done through CloudForge (D-14)." ;;
    esac
  fi
}

s04_services() {
  section "4. Services"
  if ! have systemctl; then skip "services (systemd not present)"; return; fi
  sub "Running services"
  systemctl list-units --type=service --state=running --no-pager --no-legend --plain 2>/dev/null | cut -c1-150
  sub "Failed units"
  systemctl --failed --no-pager --no-legend --plain 2>/dev/null | cut -c1-150
  sub "Timers (unit -> what it runs)"
  systemctl list-timers --all --no-pager --no-legend 2>/dev/null | awk '{print $(NF-1), "->", $NF}'
}

s05_webservers() {
  local found=0 entry dir name
  section "5. Web servers, reverse proxies and existing control panels"
  sub "Web-server / proxy processes running (count)"
  ps -eo comm= 2>/dev/null | grep -Ex 'nginx|apache2|httpd|caddy|traefik|haproxy|lshttpd|litespeed|openlitespeed|envoy|varnishd|docker-proxy' | sort | uniq -c

  sub "Nginx (host)"
  if have nginx; then
    echo "Version: $(nginx -v 2>&1)"
    have systemctl && echo "Service: $(systemctl is-active nginx 2>/dev/null) / enabled: $(systemctl is-enabled nginx 2>/dev/null)"
    for dir in /etc/nginx/nginx.conf /etc/nginx/sites-enabled /etc/nginx/sites-available /etc/nginx/conf.d /etc/nginx/default.d /etc/nginx/snippets; do
      [ -e "$dir" ] && echo "Exists: $dir"
    done
    if [ -r /etc/nginx/nginx.conf ]; then
      if grep -qE '^[[:space:]]*include[[:space:]]+(/etc/nginx/)?conf\.d/\*\.conf' /etc/nginx/nginx.conf; then
        echo "nginx.conf includes conf.d/*.conf: yes"
      else
        echo "nginx.conf includes conf.d/*.conf: NO"
        risk "nginx.conf does not include conf.d/*.conf. CloudOps' single include file (D-17) would not be loaded; the edge must be adjusted through CloudForge first."
      fi
    fi
  else
    echo "nginx is not installed on the host (it may run inside Docker; see section 11)."
  fi

  sub "Apache (host)"
  if have apache2 || have httpd; then
    { apache2 -v 2>/dev/null || httpd -v 2>/dev/null; } | head -1
    have systemctl && for name in apache2 httpd; do
      systemctl cat "$name" >/dev/null 2>&1 && echo "Service $name: $(systemctl is-active "$name" 2>/dev/null) / enabled: $(systemctl is-enabled "$name" 2>/dev/null)"
    done
    if have systemctl && systemctl is-active -q nginx 2>/dev/null && { systemctl is-active -q apache2 2>/dev/null || systemctl is-active -q httpd 2>/dev/null; }; then
      risk "Both Nginx and Apache are running on the host. Only one process can own ports 80/443."
    fi
  else
    echo "Apache is not installed on the host."
  fi

  sub "Other proxies / web servers"
  have caddy   && echo "Caddy: $(run caddy version | head -1)"
  have haproxy && echo "HAProxy: $(run haproxy -v | head -1)"
  have traefik && echo "Traefik binary: $(command -v traefik)"
  have varnishd && echo "Varnish: $(run varnishd -V 2>&1 | head -1)"
  [ -d /usr/local/lsws ] && echo "LiteSpeed/OpenLiteSpeed: /usr/local/lsws exists"

  sub "Existing hosting control panels / deploy tools"
  for entry in "/usr/local/cpanel:cPanel" "/usr/local/psa:Plesk" "/home/clp:CloudPanel" "/usr/local/hestia:HestiaCP" \
               "/usr/local/vesta:VestaCP" "/www/server/panel:aaPanel" "/usr/local/CyberCP:CyberPanel" "/etc/webmin:Webmin/Virtualmin" \
               "/usr/local/ispconfig:ISPConfig" "/data/coolify:Coolify" "/etc/dokploy:Dokploy" "/captain:CapRover" \
               "/home/forge:Laravel Forge" "/home/ploi:Ploi" "/RunCloud:RunCloud"; do
    dir=${entry%%:*}; name=${entry#*:}
    if [ -e "$dir" ]; then
      echo "$name detected ($dir)"; found=1
      risk "$name is installed ($dir). It manages Nginx/PHP itself; CloudOps must not edit what it owns."
    fi
  done
  [ "$found" -eq 0 ] && echo "(none detected)"
}

s06_vhosts() {
  local f d b owner names
  section "6. Websites, virtual hosts and domains in web-server config"

  # /etc/cloudops/nginx/sites only exists if CloudOps was installed before (re-runs).
  for f in /etc/nginx/nginx.conf /etc/nginx/conf.d/*.conf /etc/nginx/sites-enabled/* /etc/cloudops/nginx/sites/*.conf; do
    [ -f "$f" ] && NGINX_FILES+=("$f")
  done
  for f in /etc/apache2/sites-enabled/* /etc/httpd/conf.d/*.conf /etc/httpd/conf/httpd.conf; do
    [ -f "$f" ] && APACHE_FILES+=("$f")
  done

  sub "Nginx enabled config (selected directives only)"
  if [ ${#NGINX_FILES[@]} -eq 0 ]; then echo "(no host Nginx config found)"; fi
  for f in "${NGINX_FILES[@]}"; do
    if [ ! -r "$f" ]; then skip "Nginx config $f (not readable)"; continue; fi
    owner=$(nginx_owner "$f")
    if [ -L "$f" ]; then echo ">> $f -> $(readlink -f "$f")  [$owner]"; else echo ">> $f  [$owner]"; fi
    # Directives may also follow '{' or ';' on one-line blocks; commented lines are dropped first.
    grep -nE '(^|[{;])[[:space:]]*(server_name|listen|root|proxy_pass|fastcgi_pass|ssl_certificate|return|include|set_real_ip_from|real_ip_header|auth_basic_user_file)[[:space:]]' "$f" \
      | grep -vE '^[0-9]+:[[:space:]]*#' | head -80 | redact | sed 's/^/   /'
    names=$(grep -vE '^[[:space:]]*#' "$f" | grep -oE '(^|[{;[:space:]])server_name[[:space:]]+[^;]+' | sed -E 's/^.*server_name[[:space:]]+//' \
              | tr ' \t' '\n\n' | grep -vE '^$|^_$|^localhost$|^\$|^~|^[0-9.]+$')
    while read -r d; do [ -n "$d" ] && add_domain "$d" "nginx:$owner"; done < <(printf '%s\n' "$names")
    [ "$owner" = "cloudforge" ] && CLOUDFORGE_SITES+="$f"$'\t'"$(printf '%s' "$names" | tr '\n' ' ')"$'\n'
  done
  [ ${#NGINX_FILES[@]} -gt 3 ] && risk "There are ${#NGINX_FILES[@]} existing Nginx config files. CloudOps must add its own files and never edit these."

  if [ -d /etc/nginx/sites-available ]; then
    sub "Nginx sites-available that are NOT enabled"
    for f in /etc/nginx/sites-available/*; do
      [ -f "$f" ] || continue
      b=$(basename "$f"); [ -e "/etc/nginx/sites-enabled/$b" ] || echo "$b"
    done
  fi

  sub "Apache enabled config (selected directives only)"
  if [ ${#APACHE_FILES[@]} -eq 0 ]; then echo "(no host Apache config found)"; fi
  for f in "${APACHE_FILES[@]}"; do
    if [ ! -r "$f" ]; then skip "Apache config $f (not readable)"; continue; fi
    echo ">> $f"
    grep -niE '^[[:space:]]*(<VirtualHost|ServerName|ServerAlias|DocumentRoot|ProxyPass|SSLCertificateFile|SetHandler)' "$f" \
      | head -60 | redact | sed 's/^/   /'
    while read -r d; do add_domain "$d" "apache"; done < <(
      grep -hiE '^[[:space:]]*(ServerName|ServerAlias)[[:space:]]' "$f" | sed -E 's/^[[:space:]]*[A-Za-z]+[[:space:]]+//' \
        | tr ' \t' '\n\n' | sed -E 's/:[0-9]+$//' | grep -vE '^$|^localhost$|^[0-9.]+$')
  done

  for f in /etc/caddy/Caddyfile /etc/caddy/conf.d/*; do
    [ -f "$f" ] && [ -r "$f" ] || continue
    sub "Caddy: $f (site addresses and upstreams only)"
    grep -nE '^[^[:space:]#][^{]*\{[[:space:]]*$|^[[:space:]]*(reverse_proxy|root|php_fastcgi|file_server)([[:space:]]|$)' "$f" | head -60 | redact | sed 's/^/   /'
    while read -r d; do add_domain "$d" "caddy"; done < <(
      grep -E '^[^[:space:]#(][^{]*\{[[:space:]]*$' "$f" | sed 's/{.*//' | tr ', ' '\n\n' \
        | sed -E 's#^https?://##; s#:[0-9]+$##' | grep -vE '^$|^:|^localhost$')
  done
}

s07_ssl() {
  local d f p seen real
  section "7. SSL/TLS certificates (public certificates only; private keys are never read)"
  if ! have openssl; then skip "certificate details (openssl not installed)"; fi

  local certs=() live
  # /opt/cloudforge/certs is CloudForge's default certificate volume; /etc/cloudops/certs is CloudOps'.
  for live in /etc/letsencrypt/live /opt/cloudforge/certs/live /etc/cloudops/certs; do
    [ -d "$live" ] || continue
    if [ "$IS_ROOT" -eq 1 ]; then
      for d in "$live"/*/; do
        if [ -f "${d}cert.pem" ]; then certs+=("${d}cert.pem")
        elif [ -f "${d}fullchain.pem" ]; then certs+=("${d}fullchain.pem"); fi
      done
    else
      skip "$live (needs root)"
    fi
  done
  # Certificates referenced by web-server config that live elsewhere.
  while read -r p; do
    [ -n "$p" ] && [ -f "$p" ] && certs+=("$p")
  done < <(
    { [ ${#NGINX_FILES[@]} -gt 0 ] && grep -hE '^[[:space:]]*ssl_certificate[[:space:]]' "${NGINX_FILES[@]}" 2>/dev/null \
        | sed -E 's/^[[:space:]]*ssl_certificate[[:space:]]+//; s/;.*$//'
      [ ${#APACHE_FILES[@]} -gt 0 ] && grep -hiE '^[[:space:]]*SSLCertificateFile[[:space:]]' "${APACHE_FILES[@]}" 2>/dev/null \
        | awk '{print $2}'; } | grep -v '\$' | sort -u)

  sub "Certificates"
  seen=" "
  if [ ${#certs[@]} -eq 0 ]; then echo "(no certificates found on the host)"; fi
  for f in "${certs[@]}"; do
    real=$(readlink -f "$f"); case "$seen" in *" $real "*) continue ;; esac
    seen="$seen$real "
    have openssl && cert_info "$f"
  done

  sub "Let's Encrypt renewal method per certificate"
  if [ -d /etc/letsencrypt/renewal ] && [ "$IS_ROOT" -eq 1 ]; then
    for f in /etc/letsencrypt/renewal/*.conf; do
      [ -f "$f" ] || continue
      echo "$(basename "$f" .conf): $(grep -hE '^[[:space:]]*(authenticator|installer)[[:space:]]*=' "$f" | tr -d ' ' | tr '\n' ' ')"
      grep -q 'dns_cloudflare' "$f" && CF_CERTBOT=1
    done
    risk "Existing certificates are renewed by certbot. CloudOps must not take over, renew or delete them."
  else
    echo "(no certbot renewal config found, or not running as root)"
  fi
  have certbot && echo "certbot binary: $(command -v certbot)"

  sub "acme.sh (certificate names only; account files are never read)"
  ls -d /root/.acme.sh/*/ /home/*/.acme.sh/*/ 2>/dev/null | grep '\.' || echo "(none)"
}

# Reports one PHP installation: $1 label, $2 CLI binary, $3 FPM service, $4 pool directory, $5... ini files.
php_report() {
  local label="$1" cli="$2" svc="$3" pooldir="$4" p ini
  shift 4
  sub "PHP $label"
  if [ -x "$cli" ]; then echo "CLI: $cli — $("$cli" -v 2>/dev/null | head -1)"; else echo "CLI: $cli not found"; fi
  if have systemctl && systemctl cat "$svc" >/dev/null 2>&1; then
    echo "FPM service $svc: $(systemctl is-active "$svc" 2>/dev/null) / enabled: $(systemctl is-enabled "$svc" 2>/dev/null)"
  else
    echo "FPM service $svc: not installed"
  fi
  for p in "$pooldir"/*.conf; do
    [ -f "$p" ] || continue
    echo "  pool file: $p"
    grep -hE '^[[:space:]]*(\[[^]]+\]|user|group|listen|listen\.owner|listen\.group|pm|pm\.max_children|pm\.max_requests|chdir|php_admin_value\[open_basedir\])[[:space:]]*(=|$)' "$p" \
      | redact | sed 's/^[[:space:]]*/    /'
  done
  [ -x "$cli" ] && echo "  extensions (CLI): $("$cli" -m 2>/dev/null | grep -vE '^\[|^$' | tr '\n' ' ')"
  for ini in "$@"; do
    [ -r "$ini" ] || continue
    echo "  $ini: $(grep -hE '^[[:space:]]*(memory_limit|upload_max_filesize|post_max_size|max_execution_time|opcache\.enable)[[:space:]]*=' "$ini" | tr -d ' ' | tr '\n' ' ')"
  done
}

s08_php() {
  local v versions d name diffs found=0
  section "8. PHP versions, PHP-FPM pools and extensions"
  sub "Default 'php' on PATH"
  if have php; then
    echo "$(command -v php) -> $(readlink -f "$(command -v php)")"
    php -v 2>/dev/null | head -1
  else
    echo "(no 'php' on PATH)"
  fi

  # Debian/Ubuntu (distribution or ondrej/sury packages): /etc/php/<ver>/
  versions=$( { ls -d /etc/php/*/ 2>/dev/null | xargs -r -n1 basename
                ls /usr/bin/php[0-9]* 2>/dev/null | sed -E 's#.*/php##'; } | grep -E '^[0-9]+\.[0-9]+$' | sort -uV)
  for v in $versions; do
    found=1
    php_report "$v (Debian/Ubuntu)" "/usr/bin/php$v" "php$v-fpm" "/etc/php/$v/fpm/pool.d" \
      "/etc/php/$v/fpm/php.ini" "/etc/php/$v/cli/php.ini"
    if [ -d "/etc/php/$v/fpm/conf.d" ] && [ -d "/etc/php/$v/cli/conf.d" ]; then
      diffs=$(diff <(ls "/etc/php/$v/cli/conf.d") <(ls "/etc/php/$v/fpm/conf.d") 2>/dev/null | grep -E '^[<>]' | tr '\n' ' ')
      [ -n "$diffs" ] && echo "  enabled ini files differ between CLI (<) and FPM (>): $diffs"
    fi
  done

  # RHEL-family, distribution/module stream: /etc/php.ini, /etc/php-fpm.d/
  if [ -f /etc/php.ini ] || [ -d /etc/php-fpm.d ]; then
    found=1
    php_report "system (RHEL-family)" "/usr/bin/php" "php-fpm" "/etc/php-fpm.d" "/etc/php.ini"
  fi

  # RHEL-family, Remi parallel versions ("SCL"): /opt/remi/php83/root, /etc/opt/remi/php83/
  for d in /opt/remi/php*/; do
    [ -d "$d" ] || continue
    found=1
    name=$(basename "$d")
    v=$(printf '%s' "$name" | sed -E 's/^php([0-9])([0-9]+)$/\1.\2/')
    php_report "$v (Remi $name)" "${d}root/usr/bin/php" "$name-php-fpm" "/etc/opt/remi/$name/php-fpm.d" "/etc/opt/remi/$name/php.ini"
  done

  [ "$found" -eq 0 ] && echo "(no PHP installation found: none under /etc/php, /etc/php.ini, /etc/php-fpm.d or /opt/remi)"

  sub "PHP-FPM worker processes (count, user, pool)"
  ps -eo user=,args= 2>/dev/null | awk '/[p]hp-fpm: pool/ {print $1, $NF}' | sort | uniq -c

  sub "PHP packages and their source"
  if have rpm; then
    rpm -qa --qf '%{NAME}-%{VERSION}\n' 2>/dev/null | grep -E '^php[0-9]*(-php)?-(cli|fpm)-' | sort
    d=$(grep -lsi 'remi' /etc/yum.repos.d/*.repo 2>/dev/null)
    if [ -n "$d" ]; then printf '%s\n' "$d" | sed 's/^/repository file: /'; else echo "(no Remi repository configured)"; fi
  fi
  if [ -d /etc/apt ]; then
    grep -rlsiE 'ondrej|sury' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null || echo "(no ondrej/sury PHP repository configured)"
  fi
}

s09_tools() {
  local out b
  section "9. Build and deploy tools"
  if have composer; then
    out=$(probe "$(command -v composer)" --version --no-ansi --no-interaction --no-plugins | head -1)
    echo "Composer: $(command -v composer) — ${out:-version not readable without a writable home directory}"
  else
    echo "Composer: not found on PATH"
  fi
  if have node; then echo "Node.js: $(command -v node) — $(run node --version)"; else echo "Node.js: not found on PATH"; fi
  if have npm; then
    out=$(probe "$(command -v npm)" --version | head -1)
    echo "npm: $(command -v npm) — ${out:-version not readable}"
  else
    echo "npm: not found on PATH"
  fi
  for b in yarn pnpm; do have "$b" && echo "$b: $(command -v "$b")"; done
  if have git; then echo "Git: $(git --version 2>/dev/null)"; else echo "Git: not installed"; fi
  have supervisorctl && echo "Supervisor: $(command -v supervisorctl)"
  have python3 && echo "Python: $(python3 --version 2>&1)"

  sub "Node.js versions installed through nvm (per user)"
  ls -d /root/.nvm/versions/node/*/ /home/*/.nvm/versions/node/*/ 2>/dev/null || echo "(none)"

  sub "PM2 (pm2 commands are not run because they can start a daemon; dump files are not read because they contain environment variables)"
  ps -eo user=,args= 2>/dev/null | grep -E '[P]M2' | cut -c1-150 | redact
  ls -d /root/.pm2 /home/*/.pm2 2>/dev/null || echo "(no PM2 home directories)"
}

s10_databases() {
  local b s dbs how q
  section "10. Databases"
  sub "MySQL / MariaDB on the host"
  for b in mysqld mariadbd; do have "$b" && echo "Server: $(run "$b" --version)"; done
  have mysql && echo "Client: $(mysql --version 2>/dev/null)"
  if have systemctl; then
    for s in mysql mariadb mysqld; do
      systemctl cat "$s" >/dev/null 2>&1 && echo "Service $s: $(systemctl is-active "$s" 2>/dev/null) / enabled: $(systemctl is-enabled "$s" 2>/dev/null)"
    done
  fi
  ps -eo user=,comm= 2>/dev/null | awk '$2 ~ /^(mysqld|mariadbd)$/ {print "Process:", $2, "running as", $1}' | sort -u
  echo "Config (bind address, port, data directory, socket only):"
  grep -rhsE '^[[:space:]]*(bind-address|port|datadir|socket)[[:space:]]*=' /etc/mysql/ /etc/my.cnf /etc/my.cnf.d/ 2>/dev/null | sort -u | sed 's/^[[:space:]]*/   /'
  printf '%s\n' "$LISTEN" | grep -E '[:.](3306|33060)[[:space:]]' | sed 's/^/Listening: /'
  printf '%s\n' "$LISTEN" | grep -qE '(0\.0\.0\.0:|\*:|\[::\]:|:::)3306[[:space:]]' \
    && risk "MySQL/MariaDB listens on all interfaces (port 3306). Unless that is intended, it should only listen locally."

  sub "Databases (names, table count and size only — no data, no users, no passwords)"
  q="SELECT s.schema_name, COUNT(t.table_name), ROUND(COALESCE(SUM(t.data_length + t.index_length), 0) / 1024 / 1024, 1) FROM information_schema.schemata s LEFT JOIN information_schema.tables t ON t.table_schema = s.schema_name GROUP BY s.schema_name ORDER BY s.schema_name"
  dbs=""
  if have mysql && [ "$IS_ROOT" -eq 1 ]; then
    dbs=$(timeout 20 mysql --no-defaults --protocol=socket -uroot --batch --skip-column-names -e "$q" 2>/dev/null)
    how="unix-socket authentication as root (no password used)"
    if [ -z "$dbs" ]; then
      dbs=$(timeout 20 mysql --batch --skip-column-names -e "$q" 2>/dev/null)
      how="root's existing MySQL client configuration (this script never reads or prints it)"
    fi
  fi
  if [ -n "$dbs" ]; then
    echo "Connected via: $how"
    printf '%-40s %8s %10s\n' "DATABASE" "TABLES" "SIZE_MB"
    printf '%s\n' "$dbs" | awk -F'\t' '{printf "%-40s %8s %10s\n", $1, $2, $3}'
  elif have mysql; then
    skip "MySQL database list (could not connect as root without a password; no credentials were read or guessed)"
  else
    echo "(no MySQL/MariaDB client on the host)"
  fi

  sub "PostgreSQL / Redis on the host"
  have psql && echo "PostgreSQL client: $(psql --version 2>/dev/null)"
  have redis-server && echo "Redis: $(redis-server --version 2>/dev/null | cut -c1-80)"
  printf '%s\n' "$LISTEN" | grep -E '[:.](5432|6379)[[:space:]]' | sed 's/^/Listening: /'
  printf '%s\n' "$LISTEN" | grep -qE '(0\.0\.0\.0:|\*:|\[::\]:|:::)6379[[:space:]]' && risk "Redis listens on all interfaces (port 6379)."

  if [ "$DOCKER_OK" -eq 1 ]; then
    sub "Database containers"
    run docker ps -a --format '{{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}' | grep -Ei 'mysql|mariadb|percona|postgres|redis|mongo' || echo "(none)"
    run docker ps -a --format '{{.Image}}' | grep -qEi 'mysql|mariadb|percona|postgres|mongo' \
      && skip "databases inside containers (listing them would need the container's credentials)"
  fi
}

s11_docker() {
  local id name rules vhosts d proxies
  section "11. Docker (summary; networks, volumes and Runtime ownership come from CloudForge)"
  if ! have docker; then echo "Docker is not installed."; return; fi
  if [ "$DOCKER_OK" -ne 1 ]; then skip "Docker (installed, but the daemon is not reachable as this user; run with sudo)"; return; fi

  echo "Docker Engine: $(run docker version --format '{{.Server.Version}}')"
  echo "Compose plugin: $(run docker compose version --short || echo 'not installed')"
  have docker-compose && echo "docker-compose (standalone): $(run docker-compose version --short)"
  run docker info --format 'Containers: {{.Containers}} ({{.ContainersRunning}} running) | Images: {{.Images}}'

  sub "Containers"
  run docker ps -a --format 'table {{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}'

  sub "Docker Compose projects (from container labels; compose files are not printed because they often contain secrets)"
  echo "count | project | working dir | compose files"
  run docker ps -a --format '{{.Label "com.docker.compose.project"}} | {{.Label "com.docker.compose.project.working_dir"}} | {{.Label "com.docker.compose.project.config_files"}}' \
    | grep -vxF ' |  | ' | sort | uniq -c

  sub "Hostnames routed by containers (Traefik rules, VIRTUAL_HOST; environment variables are otherwise NOT read)"
  while read -r id; do
    [ -n "$id" ] || continue
    name=$(run docker inspect --format '{{.Name}}' "$id" | sed 's#^/##')
    rules=$(run docker inspect --format '{{range $k, $v := .Config.Labels}}{{$v}}{{"\n"}}{{end}}' "$id" | grep -oE 'Host(SNI)?\(`[^)]*\)' | sort -u)
    vhosts=$(run docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$id" | grep -E '^(VIRTUAL_HOST|LETSENCRYPT_HOST)=')
    [ -n "$rules" ] && echo "$name: routing rules: $(printf '%s' "$rules" | tr '\n' ' ')"
    [ -n "$vhosts" ] && echo "$name: $(printf '%s' "$vhosts" | tr '\n' ' ')"
    while read -r d; do [ -n "$d" ] && add_domain "$d" "docker:$name"; done < <(
      { printf '%s\n' "$rules" | grep -oE '`[^`]+`' | tr -d '`'
        printf '%s\n' "$vhosts" | cut -s -d= -f2 | tr ',' '\n'; } | sed 's/[[:space:]]//g')
  done < <(run docker ps -aq)

  sub "Ports published on all host interfaces"
  run docker ps --format '{{.Names}}\t{{.Ports}}' | grep -E '0\.0\.0\.0:|\[::\]:|:::' || echo "(none)"
  if run docker ps --format '{{.Ports}}' | grep -qE '(0\.0\.0\.0|\[::\]|::):(80|443)->'; then
    risk "Container(s) publishing host port 80/443: $(run docker ps --format '{{.Names}} {{.Ports}}' | grep -E ':(80|443)->' | awk '{print $1}' | tr '\n' ' ')"
  fi

  proxies=$(run docker ps -a --format '{{.Names}} ({{.Image}})' | grep -Ei 'traefik|nginx|proxy-manager|jc21|jwilder|caddy|haproxy|swag')
  if [ -n "$proxies" ]; then
    sub "Proxy / web-server containers"
    printf '%s\n' "$proxies"
    risk "Reverse-proxy or web-server containers exist: $(printf '%s' "$proxies" | tr '\n' ' '). Check whether one of them owns 80/443 or routes domains today."
  fi
}

git_info() {
  local d="$1" branch remote
  if [ ! -d "$d/.git" ]; then echo "   git: not a git checkout"; return; fi
  branch=$(sed 's#^ref: refs/heads/##' "$d/.git/HEAD" 2>/dev/null)
  remote=$(grep -m1 -E '^[[:space:]]*url[[:space:]]*=' "$d/.git/config" 2>/dev/null | sed -E 's/^[[:space:]]*url[[:space:]]*=[[:space:]]*//' | redact)
  echo "   git: branch=${branch:-unknown} remote=${remote:-none}"
}

laravel_info() {
  local d="$1" ver phpreq extras served f
  echo ">> $d"
  echo "   owner: $(stat -c '%U:%G' "$d" 2>/dev/null)   storage/: $(stat -c '%U:%G mode %a' "$d/storage" 2>/dev/null)"
  ver=$(grep -A4 '"name": "laravel/framework"' "$d/composer.lock" 2>/dev/null | grep -m1 '"version"' | sed -E 's/.*"version": "([^"]+)".*/\1/')
  phpreq=$(grep -m1 -E '"php"[[:space:]]*:' "$d/composer.json" 2>/dev/null | sed -E 's/.*:[[:space:]]*"([^"]+)".*/\1/')
  echo "   laravel/framework: ${ver:-unknown (no composer.lock)}   PHP requirement: ${phpreq:-unknown}"
  echo "   .env present: $(yesno test -e "$d/.env") (contents not read)   vendor/ installed: $(yesno test -d "$d/vendor")"
  echo "   frontend: package.json=$(yesno test -f "$d/package.json") package-lock.json=$(yesno test -f "$d/package-lock.json") vite.config=$(yesno compgen -G "$d/vite.config.*") public/build=$(yesno test -d "$d/public/build")"
  extras=$(grep -oE '"name": "laravel/(horizon|octane|reverb|pulse|telescope)"' "$d/composer.lock" 2>/dev/null | sed -E 's/.*laravel\/([a-z]+)"/\1/' | sort -u | tr '\n' ' ')
  [ -n "$extras" ] && echo "   Laravel packages: $extras"
  git_info "$d"
  served=""
  for f in "${NGINX_FILES[@]}" "${APACHE_FILES[@]}"; do grep -qsF "$d" "$f" && served+="$f "; done
  echo "   referenced by web-server config: ${served:-none found}"
  case "$d" in */releases/*) echo "   note: looks like a release directory (releases/ + current layout)" ;; esac
}

s12_apps() {
  local d dirs
  section "12. Application directories and detected applications"
  for d in /var/www /srv /opt /usr/share/nginx/html; do
    [ -d "$d" ] || continue
    sub "$d"
    ls -la "$d" 2>/dev/null | tail -n +2 | head -40
    echo "sizes:"
    timeout 60 du -sh "$d"/* 2>/dev/null | sort -rh | head -20 | sed 's/^/   /'
  done
  sub "/home"
  ls -la /home 2>/dev/null | tail -n +2
  timeout 60 du -sh /home/* 2>/dev/null | sort -rh | head -20 | sed 's/^/   /'

  sub "Laravel applications (found by their 'artisan' file)"
  dirs=$(timeout 90 find /var/www /srv /opt /home /root -maxdepth 6 -type f -name artisan \
           -not -path '*/vendor/*' -not -path '*/node_modules/*' -printf '%h\n' 2>/dev/null | sort -u | head -60)
  [ -z "$dirs" ] && echo "(none found)"
  while read -r d; do [ -n "$d" ] && laravel_info "$d"; done < <(printf '%s\n' "$dirs")

  sub "WordPress sites (found by wp-config.php; that file is never read)"
  dirs=$(timeout 90 find /var/www /srv /opt /home -maxdepth 6 -type f -name wp-config.php -printf '%h\n' 2>/dev/null | sort -u | head -40)
  [ -z "$dirs" ] && echo "(none found)"
  while read -r d; do
    [ -n "$d" ] || continue
    echo ">> $d  WordPress $(grep -m1 '^\$wp_version' "$d/wp-includes/version.php" 2>/dev/null | cut -d"'" -f2)  owner: $(stat -c '%U:%G' "$d" 2>/dev/null)"
  done < <(printf '%s\n' "$dirs")

  sub "Web roots from Nginx/Apache config"
  { [ ${#NGINX_FILES[@]} -gt 0 ] && grep -hE '^[[:space:]]*root[[:space:]]' "${NGINX_FILES[@]}" 2>/dev/null | sed -E 's/^[[:space:]]*root[[:space:]]+//; s/;.*$//'
    [ ${#APACHE_FILES[@]} -gt 0 ] && grep -hiE '^[[:space:]]*DocumentRoot[[:space:]]' "${APACHE_FILES[@]}" 2>/dev/null | awk '{print $2}' | tr -d '"'; } \
    | sort -u | while read -r d; do
        [ -n "$d" ] || continue
        if [ -d "$d" ]; then echo "$d  (owner $(stat -c '%U:%G' "$d" 2>/dev/null), index.php: $(yesno test -f "$d/index.php"))"
        else echo "$d  (not found on the host: may be inside a container or use a variable)"; fi
      done

  sub "Git checkouts (remote URLs are redacted if they contain credentials)"
  dirs=$(timeout 90 find /var/www /srv /opt /home -maxdepth 5 -type d -name .git -not -path '*/vendor/*' -not -path '*/node_modules/*' -printf '%h\n' 2>/dev/null | sort -u | head -60)
  [ -z "$dirs" ] && echo "(none found)"
  while read -r d; do [ -n "$d" ] && { echo ">> $d"; git_info "$d"; }; done < <(printf '%s\n' "$dirs")
}

cron_lines() { nocomment < "$1" | grep -vE '^[A-Za-z_]+=' | redact | cut -c1-220 | sed 's/^/   /'; }

s13_cron() {
  local f d n
  section "13. Cron jobs (commands redacted; variable lines such as MAILTO/PATH hidden)"
  for f in /etc/crontab /etc/cron.d/*; do
    [ -f "$f" ] || continue
    if [ -r "$f" ]; then echo ">> $f"; cron_lines "$f"; else skip "$f (not readable)"; fi
  done

  sub "User crontabs"
  if [ "$IS_ROOT" -eq 1 ]; then
    n=0
    for f in /var/spool/cron/crontabs/* /var/spool/cron/*; do
      [ -f "$f" ] || continue
      echo ">> user: $(basename "$f")"; cron_lines "$f"; n=$((n + 1))
    done
    [ "$n" -eq 0 ] && echo "(none)"
  else
    skip "user crontabs (needs root)"
  fi

  sub "Periodic scripts (names only)"
  for d in /etc/cron.hourly /etc/cron.daily /etc/cron.weekly /etc/cron.monthly; do
    [ -d "$d" ] && echo "$d: $(ls "$d" 2>/dev/null | tr '\n' ' ')"
  done
}

s14_processes() {
  local f
  section "14. Supervisor, custom systemd services and background workers"
  sub "Supervisor"
  if have supervisorctl; then
    run supervisorctl status | cut -c1-160
    for f in /etc/supervisor/conf.d/*.conf /etc/supervisor/conf.d/*.ini /etc/supervisord.d/*.ini /etc/supervisord.d/*.conf; do
      [ -f "$f" ] || continue
      echo ">> $f (environment lines not printed)"
      grep -hE '^[[:space:]]*(\[program:|command|directory|user|numprocs|autostart|autorestart)' "$f" | redact | cut -c1-200 | sed 's/^[[:space:]]*/   /'
    done
  else
    echo "Supervisor is not installed."
  fi

  sub "Custom systemd services in /etc/systemd/system (Environment= lines not printed)"
  for f in /etc/systemd/system/*.service; do
    [ -f "$f" ] && [ ! -L "$f" ] || continue
    echo ">> $(basename "$f")  [$(systemctl is-active "$(basename "$f")" 2>/dev/null)]"
    grep -hE '^[[:space:]]*(Description|ExecStart|User|Group|WorkingDirectory|EnvironmentFile)=' "$f" | redact | cut -c1-200 | sed 's/^[[:space:]]*/   /'
  done

  sub "Running workers (artisan queue/horizon/schedule/octane/reverb, node, PM2)"
  ps -eo user:16,pid,args 2>/dev/null | grep -E 'artisan (queue:|horizon|schedule:work|octane|reverb)|[P]M2|[n]ode ' | cut -c1-200 | redact
}

s15_users() {
  local g h out
  section "15. Users and groups related to web applications"
  sub "Login and service users (no password data is read)"
  getent passwd 2>/dev/null | awk -F: '($3 == 0 || $3 >= 1000 || $1 ~ /^(www-data|nginx|apache|httpd|jenkins|mysql|deploy|git|forge|ploi)$/) && $1 != "nobody" {
      printf "%-18s uid=%-6s home=%-30s shell=%s\n", $1, $3, $6, $7 }'

  sub "Relevant groups (members)"
  for g in www-data docker sudo wheel adm; do
    getent group "$g" >/dev/null 2>&1 && echo "$g: $(getent group "$g" | cut -d: -f4)"
  done

  sub "SSH access (keys are counted, never printed)"
  for h in /root /home/*; do
    [ -f "$h/.ssh/authorized_keys" ] && echo "$h/.ssh/authorized_keys: $(grep -cvE '^[[:space:]]*(#|$)' "$h/.ssh/authorized_keys" 2>/dev/null) key(s)"
  done
  out=$(grep -hiE '^[[:space:]]*(Port|PermitRootLogin|PasswordAuthentication|PubkeyAuthentication|AllowUsers|AllowGroups)[[:space:]]' \
          /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null)
  echo "sshd settings: ${out:-(defaults, nothing set explicitly)}"
  [ -d /etc/sudoers.d ] && echo "sudoers.d files (names only): $(ls /etc/sudoers.d 2>/dev/null | tr '\n' ' ')"
}

s16_firewall() {
  local out
  section "16. Firewall and host security"
  sub "UFW"
  if have ufw; then
    if [ "$IS_ROOT" -eq 1 ]; then
      out=$(run ufw status verbose); printf '%s\n' "${out:-(no output)}"
      case "$out" in *"Status: active"*) UFW_ACTIVE=1 ;; esac
    else
      skip "ufw status (needs root)"
    fi
  else
    echo "ufw is not installed."
  fi

  if have firewall-cmd; then
    sub "firewalld"
    echo "State: $(run firewall-cmd --state)"
    run firewall-cmd --list-all
  fi

  sub "iptables / nftables (summary; nothing is loaded or changed)"
  if [ "$IS_ROOT" -ne 1 ]; then
    skip "iptables/nftables rules (needs root)"
  else
    if have iptables && [ -e /proc/net/ip_tables_names ]; then
      echo "INPUT chain:"; run iptables -S INPUT | head -30
      echo "DOCKER-USER chain:"; run iptables -S DOCKER-USER | head -20
    fi
    if have nft && grep -q '^nf_tables' /proc/modules 2>/dev/null; then
      echo "nftables tables:"; run nft list tables
    fi
  fi

  if [ "$UFW_ACTIVE" -eq 1 ] && [ "$DOCKER_OK" -eq 1 ] && run docker ps --format '{{.Ports}}' | grep -qE '0\.0\.0\.0:|\[::\]:'; then
    risk "UFW is active and Docker publishes ports on all interfaces. Docker-published ports bypass UFW rules, so they are reachable from the internet unless blocked elsewhere."
  fi

  sub "fail2ban"
  if have fail2ban-client; then run fail2ban-client status || echo "(not running or not readable)"; else echo "fail2ban is not installed."; fi

  sub "Other"
  echo "AppArmor enabled: $(cat /sys/module/apparmor/parameters/enabled 2>/dev/null || echo unknown)"
  if have getenforce; then
    out=$(getenforce 2>/dev/null)
    echo "SELinux: ${out:-unknown}"
    if have getsebool; then
      getsebool httpd_can_network_connect httpd_can_network_connect_db httpd_unified httpd_execmem 2>/dev/null | sed 's/^/   /'
    fi
    [ "$out" = "Enforcing" ] && risk "SELinux is enforcing: CloudOps must label its own paths and sockets (D-20); booleans stay with CloudForge/the owner."
  fi
  if have systemctl; then
    out=$(systemctl is-enabled unattended-upgrades 2>/dev/null)
    echo "unattended-upgrades: ${out:-not installed}"
  fi
  [ -f /var/run/reboot-required ] && echo "Reboot required: yes (pending updates)"
  skip "cloud-provider firewall / security groups (not visible from inside the server)"
}

s17_cloudflare() {
  local c d out tunnel=0
  section "17. Cloudflare indicators"
  sub "cloudflared (Cloudflare Tunnel)"
  if have cloudflared; then echo "cloudflared: $(command -v cloudflared) $(run cloudflared --version | head -1)"; tunnel=1; fi
  if have systemctl; then
    out=$(systemctl list-units --type=service --all --no-legend --plain 2>/dev/null | grep -i cloudflared | cut -c1-150)
    [ -n "$out" ] && { printf '%s\n' "$out"; tunnel=1; }
  fi
  if [ "$DOCKER_OK" -eq 1 ]; then
    out=$(run docker ps -a --format '{{.Names}} ({{.Image}}) {{.Status}}' | grep -i cloudflared)
    [ -n "$out" ] && { printf '%s\n' "$out"; tunnel=1; }
  fi
  for c in /etc/cloudflared/config.yml /etc/cloudflared/config.yaml /root/.cloudflared/config.yml /home/*/.cloudflared/config.yml; do
    [ -f "$c" ] || continue
    echo ">> $c (hostname/service lines only; tunnel credentials are never read)"
    grep -hE '^[[:space:]]*-?[[:space:]]*(hostname|service):' "$c" | redact | sed 's/^/   /'
    while read -r d; do [ -n "$d" ] && add_domain "$d" "cloudflared tunnel"; done < <(
      grep -hE 'hostname:' "$c" | sed -E 's/.*hostname:[[:space:]]*//; s/["'\'']//g')
  done
  [ "$tunnel" -eq 0 ] && echo "(no Cloudflare Tunnel detected)"
  [ "$tunnel" -eq 1 ] && risk "Cloudflare Tunnel (cloudflared) is present: some domains may reach apps without passing through ports 80/443."

  sub "Cloudflare-related web-server configuration"
  if [ -d /etc/nginx ]; then
    echo "set_real_ip_from lines under /etc/nginx: $(grep -rhsE '^[[:space:]]*set_real_ip_from' /etc/nginx 2>/dev/null | wc -l)"
    echo "real_ip_header: $(grep -rhsE '^[[:space:]]*real_ip_header' /etc/nginx 2>/dev/null | sort -u | tr -s ' ' | tr '\n' ' ')"
  fi
  out=$(grep -rlsiE '173\.245\.48\.0/20|103\.21\.244\.0/22|CF-Connecting-IP|cloudflare' /etc/nginx /etc/apache2 /etc/httpd /etc/caddy 2>/dev/null)
  echo "Files mentioning Cloudflare IP ranges, CF-Connecting-IP or 'cloudflare':"
  printf '%s\n' "${out:-(none)}" | sed 's/^/   /'

  sub "Certificates"
  echo "Cloudflare Origin certificates found: $CF_ORIGIN_CERTS"
  echo "certbot uses the Cloudflare DNS plugin: $([ "$CF_CERTBOT" -eq 1 ] && echo yes || echo no)"
  skip "Cloudflare account settings (DNS records, proxy status, SSL mode, WAF rules): only visible in the Cloudflare dashboard/API"
}

s18_ci() {
  local f out
  section "18. Existing CI/CD and per-project deployment files"
  sub "CI services and containers"
  out=$( { have systemctl && systemctl list-units --type=service --all --no-legend --plain 2>/dev/null \
             | grep -Ei 'jenkins|gitlab-runner|actions\.runner|drone|woodpecker' | cut -c1-150
           [ "$DOCKER_OK" -eq 1 ] && run docker ps -a --format '{{.Names}} ({{.Image}}) {{.Status}}' \
             | grep -Ei 'jenkins|gitlab-runner|drone|woodpecker|actions-runner'; } )
  printf '%s\n' "${out:-(none detected)}"
  printf '%s\n' "$LISTEN" | grep -qE '[:.]8080[[:space:]]' && echo "Note: something listens on port 8080 (Jenkins' default port)."

  sub "Jenkins top-level folders and jobs (names only; pipeline details come from CloudForge)"
  if [ -d /var/lib/jenkins/jobs ]; then
    ls /var/lib/jenkins/jobs 2>/dev/null | tr '\n' ' '; echo
  else
    echo "(no native Jenkins home at /var/lib/jenkins)"
  fi

  sub "Per-project deployment files in application directories (paths only; files are not read)"
  out=$(timeout 90 find /var/www /srv /opt /home -maxdepth 4 \( -name Jenkinsfile -o -name Dockerfile -o -name 'docker-compose*.yml' \
          -o -name 'docker-compose*.yaml' -o -name 'compose.yml' -o -name 'compose.yaml' \) \
          -not -path '*/node_modules/*' -not -path '*/vendor/*' 2>/dev/null | sort | head -80)
  printf '%s\n' "${out:-(none found)}"
}

s19_cloudforge() {
  local f n out l
  section "19. CloudForge footprint (what CloudForge has put on this server; secrets are never read)"

  sub "/opt/cloudforge"
  if [ -d /opt/cloudforge ]; then
    ls -la /opt/cloudforge 2>/dev/null | tail -n +2
    f=$(ls -d /opt/cloudforge/ansible/lib/python3*/site-packages/ansible_core-*.dist-info 2>/dev/null | head -1)
    [ -d /opt/cloudforge/ansible ] && echo "Ansible runtime: /opt/cloudforge/ansible${f:+ (ansible-core $(basename "$f" .dist-info | sed 's/^ansible_core-//'))}"
    [ -d /opt/cloudforge/compose ] && echo "Compose projects: $(ls /opt/cloudforge/compose 2>/dev/null | tr '\n' ' ')"
    [ -d /opt/cloudforge/apps ] && echo "Profile apps: $(ls /opt/cloudforge/apps 2>/dev/null | tr '\n' ' ')"
    [ -d /opt/cloudforge/apps/postgres ] && echo "PostgreSQL instances: $(ls /opt/cloudforge/apps/postgres 2>/dev/null | tr '\n' ' ') (their .env files are not read)"
    [ -d /opt/cloudforge/certs/live ] && echo "Certificate volume domains: $(ls /opt/cloudforge/certs/live 2>/dev/null | tr '\n' ' ')"
    [ -d /opt/cloudforge/www ] && echo "ACME webroot: /opt/cloudforge/www"
  else
    echo "(not present)"
  fi

  sub "/var/lib/cloudforge (Nginx backups and last reload)"
  if [ -d /var/lib/cloudforge/nginx ]; then
    n=$(ls /var/lib/cloudforge/nginx/backups 2>/dev/null | wc -l)
    echo "Nginx backups: $n (newest: $(ls -t /var/lib/cloudforge/nginx/backups 2>/dev/null | head -1))"
    for f in last-reload-at last-reload-ok; do
      [ -r "/var/lib/cloudforge/nginx/$f" ] && echo "$f: $(head -c 100 "/var/lib/cloudforge/nginx/$f")"
    done
  else
    echo "(not present)"
  fi

  sub "CloudForge-managed Nginx sites (file -> server names)"
  if [ -n "$CLOUDFORGE_SITES" ]; then
    printf '%s' "$CLOUDFORGE_SITES" | awk -F'\t' '{printf "%s -> %s\n", $1, $2}'
  else
    echo "(none)"
  fi
  [ -e /etc/nginx/.cloudforge-mount-probe ] && echo "Note: /etc/nginx/.cloudforge-mount-probe exists (CloudForge has edited a containerised Nginx)"

  sub "Docker resources labelled by CloudForge"
  if [ "$DOCKER_OK" -eq 1 ]; then
    for l in io.cloudforge.managed com.cloudforge.managed; do
      out=$(run docker ps -a --filter "label=$l" --format '{{.Names}}' | tr '\n' ' ');  echo "containers ($l): ${out:-none}"
      out=$(run docker network ls --filter "label=$l" --format '{{.Name}}' | tr '\n' ' '); echo "networks ($l): ${out:-none}"
      out=$(run docker volume ls --filter "label=$l" --format '{{.Name}}' | tr '\n' ' ');  echo "volumes ($l): ${out:-none}"
    done
    out=$(run docker ps -a --format '{{.Label "com.docker.compose.project.working_dir"}}' | grep '^/opt/cloudforge/' | sort -u | tr '\n' ' ')
    echo "Compose working directories under /opt/cloudforge: ${out:-none}"
  else
    echo "(Docker not reachable; see section 11)"
  fi

  sub "systemd drop-ins and firewall markers"
  for f in /etc/systemd/system/jenkins.service.d/cloudforge.conf /etc/systemd/system/docker.service.d/cloudforge-firewalld.conf; do
    [ -f "$f" ] && echo "present: $f"
  done
  if [ "$IS_ROOT" -eq 1 ]; then
    if have nft && grep -q '^nf_tables' /proc/modules 2>/dev/null; then
      run nft list tables | grep -q 'inet cloudforge' && echo "nftables table 'inet cloudforge': present"
    fi
    if have iptables && [ -e /proc/net/ip_tables_names ]; then
      echo "iptables rules marked 'CloudForge managed service': $(run iptables -S | grep -c 'CloudForge managed service')"
    fi
  else
    skip "CloudForge firewall markers (needs root)"
  fi

  sub "Jenkins folders created by CloudForge"
  out=$(ls -d /var/lib/jenkins/jobs/cloudforge-* 2>/dev/null | xargs -r -n1 basename | tr '\n' ' ')
  echo "${out:-(none)}"

  sub "Previous CloudOps installation"
  out=""
  for f in /etc/cloudops /srv/cloudops /var/lib/cloudops /etc/nginx/conf.d/zz-cloudops.conf; do [ -e "$f" ] && out+="$f "; done
  have systemctl && out+="$(systemctl list-units --all --no-legend --plain 'cloudops-*' 2>/dev/null | awk '{print $1}' | tr '\n' ' ')"
  echo "${out:-(none)}"
  [ -r /var/lib/cloudops/manifest.json ] && { echo "manifest:"; redact < /var/lib/cloudops/manifest.json | head -60; }
}

s20_domains() {
  section "20. All domains detected on this server"
  if [ -z "$DOMAINS" ]; then echo "(no domains found in web-server, certificate, Docker or tunnel configuration)"; return; fi
  printf '%-45s %s\n' "DOMAIN" "FOUND IN"
  printf '%s' "$DOMAINS" | awk -F'\t' 'NF >= 2 && $1 != "" {
      d = tolower($1); key = d SUBSEP $2
      if (!(key in seen)) { seen[key] = 1; src[d] = (d in src) ? src[d] ", " $2 : $2 }
    } END { for (d in src) printf "%-45s %s\n", d, src[d] }' | sort
}

s21_summary() {
  local i=1 r
  section "21. Summary: what could conflict with CloudOps on this server"
  if [ ${#RISKS[@]} -eq 0 ]; then
    echo "No obvious conflicts detected. Still review sections 3, 5 and 11."
  else
    for r in "${RISKS[@]}"; do printf '%2d. %s\n' "$i" "$r"; i=$((i + 1)); done
  fi
}

s22_not_inspected() {
  section "22. Not inspected"
  echo "Never read, by design (to protect secrets):"
  echo " - .env files, wp-config.php and other application config files"
  echo " - private keys (TLS, SSH), Cloudflare tunnel credentials, certbot/acme.sh account files"
  echo " - Docker container environment variables (except VIRTUAL_HOST/LETSENCRYPT_HOST) and Compose files"
  echo " - MySQL users, grants and passwords; database contents; CloudForge PostgreSQL .env files"
  echo " - PM2 dump files, shell histories, /etc/shadow"
  echo
  echo "Left to CloudForge (copy from the app into docs/03-infrastructure-audit.md section 0):"
  echo " - Docker networks, volumes and Runtime ownership; Jenkins pipeline definitions"
  echo " - Cloudflare zones, DNS records and zone settings; provider firewall rules"
  if [ ${#NOT_INSPECTED[@]} -gt 0 ]; then
    echo
    echo "Skipped during this run:"
    printf ' - %s\n' "${NOT_INSPECTED[@]}"
  fi
  echo
  echo "# End of CloudOps audit report"
}

main() {
  s00_header
  s01_os
  s02_resources
  s03_network
  s04_services
  s05_webservers
  s06_vhosts
  s07_ssl
  if have docker && run docker info >/dev/null; then DOCKER_OK=1; fi
  s08_php
  s09_tools
  s10_databases
  s11_docker
  s12_apps
  s13_cron
  s14_processes
  s15_users
  s16_firewall
  s17_cloudflare
  s18_ci
  s19_cloudforge
  s20_domains
  s21_summary
  s22_not_inspected
}

# stdin is closed so no command can read (and swallow) anything from it.
main < /dev/null
