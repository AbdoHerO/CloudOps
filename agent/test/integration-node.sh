#!/usr/bin/env bash
# =============================================================================================
# CloudOps - static and Next.js websites, end to end on the server (docs/NODE-RUNTIME.md)
# =============================================================================================
# Run as root on the CloudOps server, in three steps (run-integration-node.sh does all three from
# a workstation with the GitHub CLI):
#
#   integration-node.sh create    creates four disposable websites through the panel's own
#                                 command (Provisioner: agent + panel records + DNS):
#                                   nx-next    Next.js (fixture/test-nextjs), also nx-next.<zone>
#                                   nx-spa     static, dist/, single-page fallback
#                                              (fixture/test-vite-react), also nx-spa.<zone>
#                                   nx-vue     static, build/, single-page fallback (fixture/test-vue)
#                                   nx-export  static, out/, no fallback (fixture/test-nextjs-export)
#                                   nx-node    Node.js app, npm start (fixture/test-node)
#                                 and prints each PUBLIC deploy key as "DEPLOY_KEY <slug> <key>"
#   (add the keys to the fixture repository as read-only deploy keys)
#   integration-node.sh run       N1-N30: deployments (from the console and from signed Git
#                                 pushes), SSR, API routes, proxy (middleware), images,
#                                 environment variables, restarts, crash recovery, memory
#                                 limits, failed builds, rollbacks, revert, logs, suspension,
#                                 backup and restore, isolation, single-page and export routing,
#                                 a Node.js app (npm start, loopback only), the public addresses
#                                 through Cloudflare, then the removal of all five websites
#   (remove the keys)
#
#   integration-node.sh cleanup   removes leftovers of an interrupted run
#
# The live integration-test website (test1) and CloudForge's resources must stay exactly as they
# were. The test secret is held in a variable to look for leaks; it is never printed.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
APPS=/srv/cloudops/apps
STATE=/var/lib/cloudops
AUDIT=/var/log/cloudops/agent-audit.log
PANEL=http://127.0.0.1:8090
REPO=git@github.com:AbdoHerO/CloudOps.git
ZONE=abdocloud.com
NX=nx-next
NXH=nx-next.cloudops.internal
NXP=nx-next.$ZONE
SP=nx-spa
SPH=nx-spa.cloudops.internal
SPP=nx-spa.$ZONE
VU=nx-vue
VUH=nx-vue.cloudops.internal
EX=nx-export
EXH=nx-export.cloudops.internal
ND=nx-node
NDH=nx-node.cloudops.internal
SITES=("$NX" "$SP" "$VU" "$EX" "$ND")
KEEP=test1 # the live integration-test website: untouched from start to end
KEEPH=test1.$ZONE
WORK=/root/.cloudops-node-test
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
check() { local desc=$1; shift; if "$@"; then pass "$desc"; else fail "$desc"; fi; }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }

call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 1900s "$@" 2>/dev/null; }
jget() { python3 -c "import json,sys
d = json.load(sys.stdin)
try:
    v = $1
except Exception:
    v = None
print('' if v is None else (json.dumps(v) if isinstance(v, (list, dict)) else v))"; }
ok_of() { jget 'd["ok"]' <<<"$1"; }
code_of() { jget 'd["error"]["code"]' <<<"$1"; }
artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel /usr/bin/php8.3 artisan "$@"); }
sql() { mysql --protocol=socket -uroot -N -B cloudops_panel -e "$1"; }
# Pages through Nginx on the loopback, with the website's Host header. React's <!-- --> markers
# between text and values are removed.
get() { curl -s --max-time 30 -H "Host: $1" "http://127.0.0.1$2" | sed 's/<!-- -->//g'; }
code() { curl -s -o /dev/null -w '%{http_code}' --max-time 30 -H "Host: $1" "http://127.0.0.1$2"; }
headers() { curl -s -D - -o /dev/null --max-time 30 -H "Host: $1" "http://127.0.0.1$2" | tr -d '\r'; }
has() { grep -qF -- "$2" <<<"$1"; }
wait_for() { local t=$1; shift; for ((i = 0; i < t; i++)); do "$@" && return 0; sleep 1; done; return 1; }
unit() { echo "cloudops-$1-web-$2.service"; }
prop() { systemctl show -p "$3" --value "$(unit "$1" "$2")"; }
record() { call app.read "{\"slug\":\"$1\"}"; }
slot_of() { record "$1" | jget 'd["result"]["application"]["runtime"]["active_slot"]'; }
other() { [[ $1 == a ]] && echo b || echo a; }
port_of() { record "$1" | jget 'd["result"]["application"]["runtime"]["port"]'; }
# local_listeners PORT: the local address column of the listeners on PORT and PORT+1, one per line
local_listeners() { ss -Hltn | awk -v a=":$1" -v b=":$(($1 + 1))" '{ n = split($4, p, ":"); port = ":" p[n]; if (port == a || port == b) print $4 }'; }
step_status() { jget "[s['status'] for s in d['result']['deployment']['steps'] if s['name']=='$2'][0]" <<<"$1"; }
dstatus() { jget 'd["result"]["deployment"]["status"]' <<<"$1"; }
derror() { jget 'd["result"]["deployment"]["error"]["step"]' <<<"$1"; }
drelease() { jget 'd["result"]["deployment"]["release"]' <<<"$1"; }
deploy() { call deploy.run "{\"slug\":\"$1\",\"ref\":\"$2\"}"; }
current() { basename "$(readlink "$APPS/$1/current")"; }
nginx_hash() { find /etc/nginx -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum | sha256sum | cut -c1-16; }
fw_hash() { nft -s list ruleset 2>/dev/null | sha256sum | cut -c1-16; }
boundary() { echo "nginx=$(nginx_hash) fw=$(fw_hash) docker=$(command -v docker || echo none) jenkins=$(systemctl list-unit-files 'jenkins*' --no-legend 2>/dev/null | wc -l)"; }
keep_print() {
  {
    sha256sum "/etc/cloudops/nginx/sites/$KEEP.conf" "/etc/cloudops/php/8.3/pool.d/$KEEP.conf" 2>/dev/null
    readlink "$APPS/$KEEP/current"
    stat -c '%U:%G %a' "$APPS/$KEEP"
    getent passwd "co-$KEEP"
  } | sha256sum | cut -c1-16
}
keep_answers() { [[ $(curl -s -o /dev/null -w '%{http_code}' --max-time 15 -k --resolve "$KEEPH:443:127.0.0.1" "https://$KEEPH/") == 200 ]]; }
env_write() { # env_write SLUG CONTENT -> the agent's answer
  call app.env.write "$(python3 -c 'import json,sys; print(json.dumps({"slug": sys.argv[1], "content": sys.stdin.read()}))' "$1" <<<"$2")"
}
next_env() { # the .env of nx-next: MESSAGE, PUBLIC label
  printf 'CLOUDOPS_TEST_MESSAGE=%s\nCLOUDOPS_TEST_SECRET=%s\nNEXT_PUBLIC_BUILD_LABEL=%s\n' "$1" "$SECRET" "$2"
}
# A request every 0.2 s while something changes: a restart without downtime answers every one.
watch_start() {
  : >"$WORK/watch"
  touch "$WORK/watching"
  (while [[ -e $WORK/watching ]]; do
    curl -s -o /dev/null -w '%{http_code}\n' --max-time 5 -H "Host: $1" "http://127.0.0.1$2" >>"$WORK/watch"
    sleep 0.2
  done) &
  WATCH_PID=$!
}
watch_stop() { rm -f "$WORK/watching"; wait "$WATCH_PID" 2>/dev/null; }
no_failed_request() { [[ $(wc -l <"$WORK/watch") -ge 3 ]] && ! grep -qv '^200$' "$WORK/watch"; }
watch_summary() { printf '%s requests, %s not 200' "$(wc -l <"$WORK/watch")" "$(grep -cv '^200$' "$WORK/watch")"; }
sign() { printf 'sha256=%s' "$(printf '%s' "$1" | openssl dgst -sha256 -hmac "$2" -r | cut -d' ' -f1)"; }
push() { # push SLUG BRANCH -> the panel deployment id queued by a signed GitHub push
  local secret body delivery
  secret=$(artisan cloudops:app:webhook "$1" | sed -n 's/^Secret: //p')
  body="{\"ref\":\"refs/heads/$2\",\"after\":\"$(openssl rand -hex 20)\",\"repository\":{\"full_name\":\"AbdoHerO/CloudOps\"}}"
  delivery="node-$1-$(date +%s)-$RANDOM"
  curl -s --max-time 15 -X POST "$PANEL/hooks/github/$1" -H 'Content-Type: application/json' -H 'X-GitHub-Event: push' \
    -H "X-GitHub-Delivery: $delivery" -H "X-Hub-Signature-256: $(sign "$body" "$secret")" --data-binary "$body" |
    python3 -c 'import json,sys; print(json.load(sys.stdin).get("deployment", ""))'
}
wait_deployment() { # wait_deployment ID -> final panel status
  local st=""
  for _ in $(seq 1 600); do
    st=$(sql "SELECT status FROM deployments WHERE id=$1")
    [[ $st == successful || $st == failed || $st == rolled_back ]] && break
    sleep 2
  done
  printf '%s' "$st"
}
summary() {
  echo
  echo "RESULT passed=$PASSED failed=$FAILED"
  [[ $FAILED -eq 0 ]]
}

# ---------------------------------------------------------------------------------------------
phase_create() {
  for s in "${SITES[@]}"; do
    if [[ $(ok_of "$(record "$s")") == True ]]; then
      echo "$s exists from an earlier run: run 'integration-node.sh cleanup' first" >&2
      exit 2
    fi
  done
  install -d -m 0700 "$WORK"
  boundary >"$WORK/boundary"
  keep_print >"$WORK/keep"
  wc -l <"$AUDIT" >"$WORK/audit-lines"
  openssl rand -hex 24 >"$WORK/secret"
  chmod 0600 "$WORK/secret"

  echo "== N1. Create the websites through the panel =="
  check "N1 create $NX (Next.js, 512 MB, health /api/health)" artisan cloudops:app:create "$NX" "$NXH" "$NXP" --type=nextjs --memory=512 --health=/api/health --repo="$REPO" --branch=fixture/test-nextjs
  check "N1 create $SP (static, dist/, single-page fallback)" artisan cloudops:app:create "$SP" "$SPH" "$SPP" --type=static --docroot=dist --spa --repo="$REPO" --branch=fixture/test-vite-react
  check "N1 create $VU (static, build/, single-page fallback)" artisan cloudops:app:create "$VU" "$VUH" --type=static --docroot=build --spa --repo="$REPO" --branch=fixture/test-vue
  check "N1 create $EX (static, out/, no fallback)" artisan cloudops:app:create "$EX" "$EXH" --type=static --docroot=out --repo="$REPO" --branch=fixture/test-nextjs-export
  check "N1 create $ND (Node.js app, 256 MB, health /health)" artisan cloudops:app:create "$ND" "$NDH" --type=node --memory=256 --health=/health --repo="$REPO" --branch=fixture/test-node
  check "N1 the panel records the five websites with their types" test "$(sql "SELECT GROUP_CONCAT(CONCAT(slug,':',type,':',document_root) ORDER BY slug) FROM applications WHERE slug LIKE 'nx-%'")" = "nx-export:static:out,nx-next:nextjs:.,nx-node:node:.,nx-spa:static:dist,nx-vue:static:build"
  local P; P=$(port_of "$NX")
  check "N1 $NX has a port pair in 42000-43998 ($P)" bash -c "[[ $P -ge 42000 && $P -le 43998 && \$(( $P % 2 )) == 0 ]]"
  check "N1 $NX: two process units, stopped and disabled until the first deployment" bash -c "for s in a b; do [[ -f /etc/systemd/system/cloudops-$NX-web-\$s.service ]] && [[ \$(systemctl is-enabled cloudops-$NX-web-\$s.service) == disabled ]] && ! systemctl is-active --quiet cloudops-$NX-web-\$s.service || exit 1; done"
  check "N1 the units run next start as co-$NX on 127.0.0.1 with the 512 MB limit" bash -c "grep -qx 'User=co-$NX' /etc/systemd/system/cloudops-$NX-web-a.service && grep -q -- '--hostname 127.0.0.1' /etc/systemd/system/cloudops-$NX-web-a.service && grep -qx 'MemoryMax=512M' /etc/systemd/system/cloudops-$NX-web-a.service"
  for s in "${SITES[@]}"; do
    check "N1 $s: no PHP-FPM pool (nothing of it runs PHP)" test ! -e "/etc/cloudops/php/8.3/pool.d/$s.conf"
    check "N1 $s: its own Linux user co-$s" bash -c "getent passwd co-$s >/dev/null"
  done
  check "N1 $SP and $VU and $EX have no process units" bash -c "! compgen -G '/etc/systemd/system/cloudops-nx-[sve]*-web-*' >/dev/null"
  check "N1 $ND: two units running npm start as co-$ND, stopped until the first deployment" bash -c "grep -q 'ExecStart=/usr/bin/node /usr/lib/node_modules/npm/bin/npm-cli.js start' /etc/systemd/system/cloudops-$ND-web-a.service && grep -qx 'User=co-$ND' /etc/systemd/system/cloudops-$ND-web-b.service && ! systemctl is-active --quiet cloudops-$ND-web-a.service"
  for pair in "$NX:$NXH" "$SP:$SPH" "$VU:$VUH" "$EX:$EXH" "$ND:$NDH"; do
    check "N1 ${pair%%:*}: the placeholder page is served before the first deployment" has "$(get "${pair#*:}" /)" "has not been published yet"
  done
  check "N1 nginx -t passes" nginx -t -q

  for s in "${SITES[@]}"; do
    printf 'DEPLOY_KEY %s %s\n' "$s" "$(call app.deploykey.read "{\"slug\":\"$s\"}" | jget 'd["result"]["public_key"]')"
  done
  summary
}

# ---------------------------------------------------------------------------------------------
phase_run() {
  [[ -d $WORK ]] || { echo "run 'integration-node.sh create' first" >&2; exit 2; }
  SECRET=$(cat "$WORK/secret")
  local SECRET_SHA; SECRET_SHA=$(printf '%s' "$SECRET" | sha256sum | cut -d' ' -f1)
  local R P S O PID REL1 REL2
  for s in "${SITES[@]}"; do
    check "$s: the repository is reachable with its own deploy key" test "$(call app.git.check "{\"slug\":\"$s\"}" | jget 'd["result"]["reachable"]')" = True
  done

  echo "== N2. Environment before the first deployment =="
  R=$(env_write "$NX" "$(next_env hello-one build-one)")
  check "N2 written; nothing runs yet, so nothing restarted" test "$(jget 'str(d["result"]["refreshed"])' <<<"$R")" = False
  check "N2 shared/.env is 0600, owned by co-$NX" test "$(stat -c '%U %a' "$APPS/$NX/shared/.env")" = "co-$NX 600"

  echo "== N3. First deployment, from the panel's console command =="
  check "N3 cloudops:deploy $NX succeeds" artisan cloudops:deploy "$NX"
  check "N3 the panel recorded it as successful" test "$(sql "SELECT d.status FROM deployments d JOIN applications a ON a.id=d.application_id WHERE a.slug='$NX' ORDER BY d.id DESC LIMIT 1")" = successful
  R=$(call deploy.read "{\"slug\":\"$NX\",\"deployment_id\":\"$(call deploy.list "{\"slug\":\"$NX\",\"limit\":1}" | jget 'd["result"]["deployments"][0]["id"]')\"}")
  check "N3 steps: npm ci, next build, health on its own port, switch, health through Nginx" test "$(for s in npm_ci npm_build pre_switch_health switch post_switch_health; do step_status "$R" "$s"; done | tr '\n' ' ')" = "ok ok ok ok ok "
  REL1=$(current "$NX")
  P=$(port_of "$NX")
  check "N3 slot a is live and enabled (starts after a reboot), slot b stopped and disabled" bash -c "[[ \$(systemctl is-active $(unit $NX a)) == active && \$(systemctl is-enabled $(unit $NX a)) == enabled && \$(systemctl is-enabled $(unit $NX b)) == disabled ]] && ! systemctl is-active --quiet $(unit $NX b)"
  check "N3 the record names slot a" test "$(slot_of "$NX")" = a
  PID=$(prop "$NX" a MainPID)
  check "N3 the process runs as co-$NX (pid $PID)" test "$(ps -o user= -p "$PID" | tr -d ' ')" = "co-$NX"
  check "N3 it listens on 127.0.0.1:$P only" bash -c "ss -Hltn 'sport = :$P' | grep -q '127.0.0.1:$P' && ! ss -Hltn 'sport = :$P' | grep -Eq '(0\.0\.0\.0|\*|\[::\]):$P'"
  check "N3 limits: 512 MB, one CPU, 256 tasks" test "$(prop "$NX" a MemoryMax) $(prop "$NX" a CPUQuotaPerSecUSec) $(prop "$NX" a TasksMax)" = "536870912 1s 256"
  check "N3 hardening: no new privileges, no capabilities, read-only system, private /tmp" test "$(prop "$NX" a NoNewPrivileges) $(prop "$NX" a ProtectSystem) $(prop "$NX" a PrivateTmp) [$(prop "$NX" a CapabilityBoundingSet)]" = "yes strict yes []"
  check "N3 the release is private to co-$NX (Nginx only proxies)" test "$(stat -c '%U %a' "$APPS/$NX/releases/$REL1")" = "co-$NX 700"
  check "N3 Nginx proxies to 127.0.0.1:$P" grep -q "proxy_pass http://127.0.0.1:$P;" "/etc/cloudops/nginx/sites/$NX.conf"

  echo "== N4. Server-side rendering =="
  S=$(get "$NXH" /)
  check "N4 / is rendered by Next.js v1" has "$S" "CloudOps Next.js test v1"
  check "N4 it reads the website's environment (CLOUDOPS_TEST_MESSAGE)" has "$S" "message:hello-one"
  check "N4 the NEXT_PUBLIC_ value was built in" has "$S" "public:build-one"
  O=$(grep -o 'rendered-on-server:[^<]*' <<<"$S"); sleep 1.2
  check "N4 every request is rendered again (a new server time)" bash -c "[[ -n '$O' && \$1 != '$O' ]]" _ "$(get "$NXH" / | grep -o 'rendered-on-server:[^<]*')"
  check "N4 dynamic route /items/42" has "$(get "$NXH" /items/42)" "item:42 (v1)"
  check "N4 an unknown page answers 404 with the application's page" bash -c "[[ \$(curl -s -o $WORK/nf -w '%{http_code}' -H 'Host: $NXH' http://127.0.0.1/nope) == 404 ]] && grep -q cloudops-next-not-found $WORK/nf"

  echo "== N5. API routes =="
  check "N5 GET /api/health" test "$(get "$NXH" /api/health | jget 'str(d["ok"]) + " " + d["version"]')" = "True v1"
  check "N5 POST /api/echo (JSON body)" test "$(curl -s --max-time 15 -H "Host: $NXH" -H 'Content-Type: application/json' -d '{"hello":"cloudops"}' http://127.0.0.1/api/echo | jget 'd["method"] + " " + d["body"]["hello"]')" = "POST cloudops"
  check "N5 GET /api/echo?q=abc" test "$(get "$NXH" '/api/echo?q=abc' | jget 'd["q"]')" = abc
  R=$(get "$NXH" /api/env)
  check "N5 the secret variable reaches the process (compared by SHA-256)" test "$(jget 'd["secret_sha256"]' <<<"$R")" = "$SECRET_SHA"

  echo "== N6. Proxy (Next.js middleware) =="
  check "N6 every page carries the proxy's header" grep -qix 'x-cloudops-proxy: v1' <<<"$(headers "$NXH" /)"
  check "N6 the page saw the header the proxy added to the request" has "$(get "$NXH" /)" "proxy-seen:v1"
  check "N6 /old-page is redirected by the proxy (308 to /)" bash -c "[[ \$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: $NXH' http://127.0.0.1/old-page) =~ ^308\ http://[^/]+/$ ]]"

  echo "== N7. Image optimisation (next/image) =="
  check "N7 /_next/image converts the PNG to WebP" test "$(curl -s -o /dev/null -w '%{http_code} %{content_type}' -H "Host: $NXH" -H 'Accept: image/webp,*/*' 'http://127.0.0.1/_next/image?url=%2Flogo.png&w=64&q=75')" = "200 image/webp"
  check "N7 the optimised image is cached in the website's own folder" bash -c "compgen -G '$APPS/$NX/releases/$REL1/.next/cache/images/*' >/dev/null && [[ \$(stat -c %U $APPS/$NX/releases/$REL1/.next/cache/images) == co-$NX ]]"

  echo "== N8. Isolation of the process =="
  R=$(get "$NXH" "/api/probe?other=$KEEP")
  check "N8 it runs as co-$NX, not root" test "$(jget 'd["user"]' <<<"$R")" = "$(id -u "co-$NX")"
  for k in write_etc write_usr_local read_shadow list_root_home list_other_website read_other_env list_agent_state agent_socket; do
    check "N8 refused: $k ($(jget "d['$k']" <<<"$R"))" bash -c "[[ \$1 == refused:* ]]" _ "$(jget "d['$k']" <<<"$R")"
  done
  check "N8 allowed: its own folder and a private /tmp" test "$(jget 'd["write_own_folder"] + " " + d["write_private_tmp"]' <<<"$R")" = "allowed allowed"
  check "N8 nothing it wrote is visible outside (/etc, /var/tmp, /tmp of the host)" bash -c "[[ ! -e /etc/cloudops-probe && ! -e /usr/local/cloudops-probe && ! -e /var/tmp/cloudops-probe && ! -e /tmp/cloudops-probe ]]"

  echo "== N9. Logs =="
  R=$(call logs.read "{\"slug\":\"$NX\",\"source\":\"runtime\",\"lines\":200}")
  check "N9 the Node.js log (journal of the process) shows next start" bash -c "grep -q 'Ready' <<<\"\$1\"" _ "$(jget '"\n".join(d["result"]["lines"])' <<<"$R")"
  check "N9 the Nginx access log shows the API requests" bash -c "grep -q 'GET /api/health' <<<\"\$1\"" _ "$(call logs.read "{\"slug\":\"$NX\",\"source\":\"nginx-access\",\"lines\":200}" | jget '"\n".join(d["result"]["lines"])')"
  check "N9 the runtime source is refused for a static website" test "$(code_of "$(call logs.read "{\"slug\":\"$SP\",\"source\":\"runtime\",\"lines\":10}")")" = precondition_failed

  echo "== N10. A changed variable restarts the process without downtime =="
  watch_start "$NXH" /api/health
  R=$(env_write "$NX" "$(next_env hello-two build-two)")
  watch_stop
  check "N10 saved and restarted" test "$(jget 'str(d["result"]["refreshed"])' <<<"$R")" = True
  check "N10 no request failed meanwhile ($(watch_summary))" no_failed_request
  check "N10 slot b took over; slot a stopped and disabled" bash -c "[[ \$(systemctl is-active $(unit $NX b)) == active && \$(systemctl is-enabled $(unit $NX a)) == disabled ]] && ! systemctl is-active --quiet $(unit $NX a)"
  S=$(get "$NXH" /)
  check "N10 the new value is used" has "$S" "message:hello-two"
  check "N10 a NEXT_PUBLIC_ value needs a new deployment (still the built one)" has "$S" "public:build-one"

  echo "== N11-N12. Status and restart =="
  R=$(call app.runtime.status "{\"slug\":\"$NX\"}")
  check "N11 status: running on slot b, 512 MB" test "$(jget 'd["result"]["state"] + " " + d["result"]["active_slot"] + " " + str(d["result"]["memory_mb"])' <<<"$R")" = "running b 512"
  check "N11 the live slot's process id and memory are reported" bash -c "[[ \$1 == $(prop "$NX" b MainPID) && \$2 -gt 0 ]]" _ "$(jget '[s["pid"] for s in d["result"]["slots"] if s["slot"]=="b"][0]' <<<"$R")" "$(jget '[s["memory_bytes"] for s in d["result"]["slots"] if s["slot"]=="b"][0]' <<<"$R")"
  O=$(get "$NXH" /api/health | jget 'd["pid"]')
  watch_start "$NXH" /api/health
  R=$(call app.runtime.restart "{\"slug\":\"$NX\"}")
  watch_stop
  check "N12 restart: slot a took over" test "$(jget 'd["result"]["active_slot"]' <<<"$R")" = a
  check "N12 no request failed meanwhile ($(watch_summary))" no_failed_request
  check "N12 a new process answers" bash -c "[[ \$1 != '$O' ]]" _ "$(get "$NXH" /api/health | jget 'd["pid"]')"

  echo "== N13. A crashed process is restarted by systemd =="
  PID=$(prop "$NX" a MainPID)
  O=$(prop "$NX" a NRestarts)
  kill -9 "$PID"
  check "N13 after kill -9, a new process answers within 30 s" wait_for 30 bash -c "[[ \$(systemctl show -p MainPID --value $(unit $NX a)) != $PID && \$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: $NXH' http://127.0.0.1/api/health) == 200 ]]"
  check "N13 systemd counted the restart" bash -c "[[ \$(systemctl show -p NRestarts --value $(unit $NX a)) -gt $O ]]"

  echo "== N14. A new memory limit, applied without downtime =="
  watch_start "$NXH" /api/health
  R=$(call app.update "{\"slug\":\"$NX\",\"memory_mb\":1024}")
  watch_stop
  check "N14 saved" test "$(ok_of "$R")" = True
  check "N14 the units now say 1024 MB, and the running process has it" test "$(grep -h '^MemoryMax=' /etc/systemd/system/cloudops-$NX-web-a.service /etc/systemd/system/cloudops-$NX-web-b.service | sort -u) $(prop "$NX" "$(slot_of "$NX")" MemoryMax)" = "MemoryMax=1024M 1073741824"
  check "N14 no request failed meanwhile ($(watch_summary))" no_failed_request

  echo "== N15. A second release (v2) =="
  S=$(slot_of "$NX")
  watch_start "$NXH" /
  R=$(deploy "$NX" fixture/test-nextjs-v2)
  watch_stop
  check "N15 v2 deployed" test "$(dstatus "$R")" = successful
  REL2=$(drelease "$R")
  check "N15 no request failed during the deployment ($(watch_summary))" no_failed_request
  S2=$(get "$NXH" /)
  check "N15 v2 is live, with the NEXT_PUBLIC_ value of this build" bash -c "grep -q 'CloudOps Next.js test v2' <<<\"\$1\" && grep -q 'public:build-two' <<<\"\$1\"" _ "$S2"
  check "N15 the proxy of v2 runs" grep -qix 'x-cloudops-proxy: v2' <<<"$(headers "$NXH" /)"
  check "N15 the previous slot ($S) was stopped and disabled" bash -c "[[ \$1 == ok && \$(systemctl is-enabled $(unit $NX "$S")) == disabled ]] && ! systemctl is-active --quiet $(unit $NX "$S")" _ "$(step_status "$R" stop_previous)"

  echo "== N16-N18. Failed deployments leave v2 serving =="
  S=$(slot_of "$NX")
  R=$(deploy "$NX" fixture/test-nextjs-broken)
  check "N16 a build that fails: failed at next build" test "$(dstatus "$R") $(derror "$R")" = "failed npm_build"
  check "N16 v2 still serves, from the same slot" bash -c "grep -q 'test v2' <<<\"\$1\" && [[ \$2 == $S ]]" _ "$(get "$NXH" /)" "$(slot_of "$NX")"
  R=$(deploy "$NX" fixture/test-nextjs-crash)
  check "N17 a release whose process exits at start: failed before the switch" test "$(dstatus "$R") $(derror "$R")" = "failed pre_switch_health"
  check "N17 the failure says the process exited" bash -c "grep -qi 'exited' <<<\"\$1\"" _ "$(jget 'd["result"]["deployment"]["error"]["message"]' <<<"$R")"
  check "N17 its slot was stopped and disabled; v2 still serves" bash -c "! systemctl is-active --quiet $(unit $NX "$(other "$S")") && [[ \$(systemctl is-enabled $(unit $NX "$(other "$S")")) == disabled ]] && grep -q 'test v2' <<<\"\$1\"" _ "$(get "$NXH" /)"
  watch_start "$NXH" /
  R=$(deploy "$NX" fixture/test-nextjs-broken-live)
  watch_stop
  check "N18 a release that fails its health check behind Nginx: rolled back after the switch" test "$(dstatus "$R") $(derror "$R")" = "rolled_back post_switch_health"
  check "N18 v2 serves again from slot $S; the bad slot is stopped" bash -c "grep -q 'test v2' <<<\"\$1\" && [[ \$2 == $S ]] && ! systemctl is-active --quiet $(unit $NX "$(other "$S")")" _ "$(get "$NXH" /)" "$(slot_of "$NX")"
  check "N18 visitors were served throughout ($(watch_summary))" no_failed_request
  check "N18 current points at v2 again" test "$(current "$NX")" = "$REL2"

  echo "== N19. Revert to the previous release, and forward again =="
  R=$(call deploy.revert "{\"slug\":\"$NX\"}")
  check "N19 revert succeeds" test "$(dstatus "$R")" = successful
  check "N19 v1 is live again (its own build: public:build-one)" bash -c "grep -q 'test v1' <<<\"\$1\" && grep -q 'public:build-one' <<<\"\$1\" && [[ \$2 == $REL1 ]]" _ "$(get "$NXH" /)" "$(current "$NX")"
  R=$(call deploy.revert "{\"slug\":\"$NX\",\"release\":\"$REL2\"}")
  check "N19 back to v2" bash -c "[[ \$1 == successful ]] && grep -q 'test v2' <<<\"\$2\"" _ "$(dstatus "$R")" "$(get "$NXH" /)"

  echo "== N20. Suspend and resume =="
  R=$(call app.suspend "{\"slug\":\"$NX\",\"confirm\":\"$NX\"}")
  check "N20 suspended" test "$(jget 'str(d["result"]["changed"])' <<<"$R")" = True
  check "N20 both processes stopped and disabled" bash -c "for s in a b; do systemctl is-active --quiet cloudops-$NX-web-\$s.service && exit 1; [[ \$(systemctl is-enabled cloudops-$NX-web-\$s.service) == disabled ]] || exit 1; done"
  check "N20 its address answers 503 with the neutral page" bash -c "[[ \$(curl -s -o $WORK/susp -w '%{http_code}' -H 'Host: $NXH' http://127.0.0.1/) == 503 ]] && grep -q 'temporarily unavailable' $WORK/susp"
  check "N20 status: suspended; a deployment waits" test "$(call app.runtime.status "{\"slug\":\"$NX\"}" | jget 'd["result"]["state"]') $(code_of "$(call deploy.run "{\"slug\":\"$NX\"}")")" = "suspended precondition_failed"
  R=$(call app.resume "{\"slug\":\"$NX\"}")
  check "N20 resumed: v2 answers, its slot enabled again" bash -c "[[ \$1 == True ]] && grep -q 'test v2' <<<\"\$2\" && [[ \$(systemctl is-enabled $(unit $NX "$(slot_of "$NX")")) == enabled ]]" _ "$(jget 'str(d["result"]["changed"])' <<<"$R")" "$(get "$NXH" /)"

  echo "== N21. Backup and restore =="
  R=$(call backup.run "{\"slug\":\"$NX\"}")
  local BID; BID=$(jget 'd["result"]["backup"]["id"]' <<<"$R")
  check "N21 backup $BID taken (files)" test "$(jget 'str(d["result"]["backup"]["files"])' <<<"$R")" = True
  env_write "$NX" "$(next_env changed-after-backup build-two)" >/dev/null
  check "N21 the changed value is live" has "$(get "$NXH" /)" "message:changed-after-backup"
  R=$(call backup.restore "{\"slug\":\"$NX\",\"backup_id\":\"$BID\",\"confirm\":\"$NX\"}")
  check "N21 restored, health checked" bash -c "[[ \$1 == True && -n \$2 ]]" _ "$(jget 'str(d["result"]["restored"])' <<<"$R")" "$(jget 'd["result"]["health"]' <<<"$R")"
  check "N21 the website uses the restored values at once (restarted)" has "$(get "$NXH" /)" "message:hello-two"
  check "N21 the restored .env is still 0600 and the secret unchanged" bash -c "[[ \$(stat -c '%U %a' $APPS/$NX/shared/.env) == 'co-$NX 600' && \$1 == $SECRET_SHA ]]" _ "$(get "$NXH" /api/env | jget 'd["secret_sha256"]')"

  echo "== N22. File Manager =="
  check "N22 the live files are listed (package.json, .next)" bash -c "grep -q '\"package.json\"' <<<\"\$1\" && grep -q '\".next\"' <<<\"\$1\"" _ "$(call filesystem.list "{\"slug\":\"$NX\",\"area\":\"live\",\"path\":\"\"}" | jget '[e["name"] for e in d["result"]["entries"]]')"
  check "N22 a file is read as the website user" has "$(call filesystem.read "{\"slug\":\"$NX\",\"area\":\"live\",\"path\":\"package.json\"}" | jget 'd["result"]["content"]')" "cloudops-test-nextjs"

  echo "== N23. Monitoring =="
  artisan cloudops:monitor >/dev/null 2>&1
  check "N23 the panel's health check of $NX: healthy" test "$(sql "SELECT h.healthy FROM health_checks h JOIN applications a ON a.id=h.application_id WHERE a.slug='$NX' ORDER BY h.id DESC LIMIT 1")" = 1

  echo "== N24-N26. Static websites: single-page apps and a Next.js export =="
  env_write "$SP" "VITE_APP_LABEL=label-one" >/dev/null
  local DID; DID=$(push "$SP" fixture/test-vite-react)
  check "N24 a signed Git push queues a deployment of $SP" bash -c "[[ \$1 =~ ^[0-9]+$ ]]" _ "$DID"
  check "N24 the panel worker ran it: successful" test "$(wait_deployment "${DID:-0}")" = successful
  R=$(call deploy.list "{\"slug\":\"$SP\",\"limit\":1}")
  check "N24 the agent recorded a webhook deployment: npm ci, build, output checked" test "$(jget 'd["result"]["deployments"][0]["trigger"] + " " + " ".join(s["status"] for s in d["result"]["deployments"][0]["steps"] if s["name"] in ("npm_ci","npm_build","check_output"))' <<<"$R")" = "webhook ok ok ok"
  check "N24 node_modules removed from the release (build-time only)" test ! -e "$APPS/$SP/current/node_modules"
  check "N24 / serves the built app" has "$(get "$SPH" /)" "vite-react-shell"
  for path in /about /users/42 /deep/nested/route '/about?tab=1'; do
    check "N24 direct visit or reload of $path -> 200, the app's index.html" bash -c "[[ \$(curl -s -o $WORK/spa -w '%{http_code}' -H 'Host: $SPH' 'http://127.0.0.1$path') == 200 ]] && grep -q vite-react-shell $WORK/spa"
  done
  local JS; JS=$(get "$SPH" / | grep -o '/assets/[^"]*\.js' | head -n1)
  check "N24 the bundle ($JS) is served as JavaScript, with VITE_APP_LABEL built in" bash -c "[[ \$(curl -s -o $WORK/js -w '%{http_code} %{content_type}' -H 'Host: $SPH' 'http://127.0.0.1$JS') == '200 '*javascript* ]] && grep -q label-one $WORK/js"
  check "N24 a missing file still answers 404 (/assets/missing.js)" test "$(code "$SPH" /assets/missing.js)" = 404
  check "N24 /robots.txt from public/ is served" test "$(code "$SPH" /robots.txt)" = 200
  check "N24 nothing outside dist/ or hidden is served (/package.json, /.env, /index.php)" test "$(code "$SPH" /package.json) $(code "$SPH" /.env) $(code "$SPH" /index.php)" = "404 403 404"
  R=$(call app.update "{\"slug\":\"$SP\",\"spa_fallback\":false}")
  check "N25 without the fallback, /about answers 404 at once" bash -c "[[ \$1 == True && \$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: $SPH' http://127.0.0.1/about) == 404 ]]" _ "$(ok_of "$R")"
  call app.update "{\"slug\":\"$SP\",\"spa_fallback\":true}" >/dev/null
  check "N25 with it again, /about answers 200" test "$(code "$SPH" /about)" = 200

  R=$(deploy "$VU" fixture/test-vue)
  check "N25 $VU (Vue, build/) deployed" test "$(dstatus "$R")" = successful
  for path in / /about /products/7; do
    check "N25 $VU: $path -> 200, the app's index.html" bash -c "[[ \$(curl -s -o $WORK/vue -w '%{http_code}' -H 'Host: $VUH' 'http://127.0.0.1$path') == 200 ]] && grep -q vue-shell $WORK/vue"
  done
  check "N25 $VU: a missing asset answers 404" test "$(code "$VUH" /assets/missing.css)" = 404

  env_write "$EX" "NEXT_PUBLIC_BUILD_LABEL=export-label" >/dev/null
  R=$(deploy "$EX" fixture/test-nextjs-export)
  check "N26 $EX (Next.js export, out/) deployed" test "$(dstatus "$R")" = successful
  check "N26 / is the exported home, with the build-time label" bash -c "grep -q export-home <<<\"\$1\" && grep -q 'label:export-label' <<<\"\$1\"" _ "$(get "$EXH" /)"
  check "N26 /about -> about.html (beside the about/ data folder)" has "$(get "$EXH" /about)" "export-about"
  check "N26 /blog/hello and /blog/world" bash -c "grep -q 'export-post:hello' <<<\"\$1\" && grep -q 'export-post:world' <<<\"\$2\"" _ "$(get "$EXH" /blog/hello)" "$(get "$EXH" /blog/world)"
  check "N26 a missing page -> 404 with the export's 404.html" bash -c "[[ \$(curl -s -o $WORK/ex -w '%{http_code}' -H 'Host: $EXH' http://127.0.0.1/blog/nope) == 404 ]] && grep -q export-not-found $WORK/ex"
  check "N26 a folder without index.html -> 404, not 403 (/about/)" test "$(code "$EXH" /about/)" = 404
  check "N26 its scripts load" test "$(code "$EXH" "$(get "$EXH" / | grep -o '/_next/static/[^"]*\.js' | head -n1)")" = 200

  echo "== N27. A Git push deploys the Next.js website too =="
  DID=$(push "$NX" fixture/test-nextjs)
  check "N27 a signed Git push queues a deployment of $NX" bash -c "[[ \$1 =~ ^[0-9]+$ ]]" _ "$DID"
  check "N27 the panel worker ran it: successful" test "$(wait_deployment "${DID:-0}")" = successful
  check "N27 the pushed branch (v1) is live" has "$(get "$NXH" /)" "CloudOps Next.js test v1"

  echo "== N32. A Node.js app: npm start, on 127.0.0.1 only =="
  env_write "$ND" "CLOUDOPS_TEST_MESSAGE=hello-node" >/dev/null
  R=$(deploy "$ND" fixture/test-node)
  check "N32 deployed (no build script: the build is skipped)" test "$(dstatus "$R") $(step_status "$R" npm_build)" = "successful skipped"
  check "N32 its health was checked on its own port, listening on 127.0.0.1 only" bash -c "grep -q 'listening on 127.0.0.1 only' <<<\"\$1\"" _ "$(jget "[s.get('detail','') for s in d['result']['deployment']['steps'] if s['name']=='pre_switch_health'][0]" <<<"$R")"
  S=$(slot_of "$ND")
  P=$(port_of "$ND")
  check "N32 npm start runs as co-$ND" test "$(ps -o user= -p "$(prop "$ND" "$S" MainPID)" | tr -d ' ')" = "co-$ND"
  check "N32 nothing listens on its ports except 127.0.0.1" bash -c "[[ -n \$1 && -z \$(grep -v '^127\.0\.0\.1:' <<<\"\$1\") ]]" _ "$(local_listeners "$P")"
  check "N32 / through Nginx" test "$(get "$NDH" /)" = "CloudOps Node.js app v1"
  check "N32 it reads its .env (CLOUDOPS_TEST_MESSAGE)" test "$(get "$NDH" /env | jget 'd["message"]')" = hello-node
  check "N32 POST through Nginx" test "$(curl -s --max-time 15 -H "Host: $NDH" -H 'Content-Type: application/json' -d '{"a":1}' http://127.0.0.1/echo | jget 'd["body"]["a"]')" = 1
  check "N32 the Node.js log shows npm start" bash -c "grep -q 'node --env-file=.env server.js' <<<\"\$1\"" _ "$(call logs.read "{\"slug\":\"$ND\",\"source\":\"runtime\",\"lines\":50}" | jget '"\n".join(d["result"]["lines"])')"
  watch_start "$NDH" /health
  R=$(call app.runtime.restart "{\"slug\":\"$ND\"}")
  watch_stop
  check "N32 restart without downtime ($(watch_summary))" bash -c "[[ \$1 == $(other "$S") ]] && [[ \$(wc -l <$WORK/watch) -ge 3 ]] && ! grep -qv '^200$' $WORK/watch" _ "$(jget 'd["result"]["active_slot"]' <<<"$R")"
  S=$(slot_of "$ND")
  R=$(deploy "$ND" fixture/test-node-public)
  check "N32 a release listening on every interface is refused before the switch" test "$(dstatus "$R") $(derror "$R")" = "failed pre_switch_health"
  check "N32 ... and the refusal says why (127.0.0.1 only)" bash -c "grep -q '127.0.0.1 only' <<<\"\$1\"" _ "$(jget 'd["result"]["deployment"]["error"]["message"]' <<<"$R")"
  check "N32 the refused process is stopped; v1 still serves from slot $S" bash -c "! systemctl is-active --quiet $(unit "$ND" "$(other "$S")") && [[ \$1 == $S ]] && [[ \$(curl -s -H 'Host: $NDH' http://127.0.0.1/) == 'CloudOps Node.js app v1' ]]" _ "$(slot_of "$ND")"
  check "N32 nothing listens on its ports from the network afterwards" bash -c "[[ -z \$(grep -v '^127\.0\.0\.1:' <<<\"\$1\" | grep .) ]]" _ "$(local_listeners "$P")"

  echo "== N28. The public addresses, through Cloudflare =="
  local NS EDGE1 EDGE2
  NS=$(call dns.zone.status "{\"zones\":[\"$ZONE\"]}" | jget '(d["result"]["zones"][0]["name_servers"] or [""])[0]')
  wait_for 180 bash -c "[[ -n \$(dig +short +time=3 +tries=1 @'$NS' '$NXP' A | grep -E '^[0-9.]+\$') && -n \$(dig +short +time=3 +tries=1 @'$NS' '$SPP' A | grep -E '^[0-9.]+\$') ]]"
  EDGE1=$(dig +short +time=3 +tries=2 @"$NS" "$NXP" A | grep -E '^[0-9.]+$' | head -n1)
  EDGE2=$(dig +short +time=3 +tries=2 @"$NS" "$SPP" A | grep -E '^[0-9.]+$' | head -n1)
  check "N28 CloudOps made both DNS records (proxied)" test "$(call dns.records.list "{\"zone\":\"$ZONE\"}" | jget "sorted(r['name'] + ':' + str(r['proxied']) + ':' + str(r['managed']) for r in d['result']['records'] if r['name'] in ('$NXP','$SPP'))")" = "[\"$NXP:True:True\", \"$SPP:True:True\"]"
  check "N28 https://$NXP/ through Cloudflare ($EDGE1): Next.js renders" bash -c "curl -s --max-time 30 --resolve '$NXP:443:$EDGE1' 'https://$NXP/' | sed 's/<!-- -->//g' | grep -q 'CloudOps Next.js test v1'"
  check "N28 https://$NXP/api/health through Cloudflare" test "$(curl -s --max-time 30 --resolve "$NXP:443:$EDGE1" "https://$NXP/api/health" | jget 'str(d["ok"])')" = True
  check "N28 https://$SPP/users/42 through Cloudflare -> the single-page app" bash -c "curl -s --max-time 30 --resolve '$SPP:443:$EDGE2' 'https://$SPP/users/42' | grep -q vite-react-shell"
  check "N28 https://$SPP/assets/missing.js through Cloudflare -> 404" test "$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 --resolve "$SPP:443:$EDGE2" "https://$SPP/assets/missing.js")" = 404

  echo "== N29. Secrets stay secret =="
  check "N29 the secret is in no log: Node.js journal, Nginx, deployment logs, agent audit" bash -c "! journalctl -q --no-pager -u 'cloudops-$NX-web-*' | grep -qF -- \"\$1\" && ! grep -rqsF -- \"\$1\" /var/log/cloudops $APPS/$NX/logs" _ "$SECRET"
  check "N29 the agent audit log records the operations without the .env content" bash -c "tail -n +\$(( \$(cat $WORK/audit-lines) + 1 )) $AUDIT | grep -q '\"app.runtime.restart\"' && ! tail -n +\$(( \$(cat $WORK/audit-lines) + 1 )) $AUDIT | grep -qF -- \"\$1\"" _ "$SECRET"
  check "N29 the panel user cannot read the website's .env" bash -c "! setpriv --reuid=cloudops --regid=cloudops --init-groups test -r $APPS/$NX/shared/.env"

  echo "== N30. Removing the websites removes everything they owned =="
  P=$(port_of "$NX")
  local PN; PN=$(port_of "$ND")
  for s in "${SITES[@]}"; do
    check "N30 delete $s through the panel (backups too)" artisan cloudops:app:delete "$s" --confirm="$s" --delete-backups
  done
  check "N30 $NX: no process units, none loaded, its port free" bash -c "! compgen -G '/etc/systemd/system/cloudops-$NX-web-*' >/dev/null && [[ -z \$(systemctl list-units --all --no-legend 'cloudops-$NX-web-*' 2>/dev/null) ]] && ! ss -Hltn 'sport = :$P' | grep -q ."
  check "N30 $ND: no process units, none loaded, its ports free" bash -c "! compgen -G '/etc/systemd/system/cloudops-$ND-web-*' >/dev/null && [[ -z \$(systemctl list-units --all --no-legend 'cloudops-$ND-web-*' 2>/dev/null) ]] && ! ss -Hltn 'sport = :$PN or sport = :$((PN + 1))' | grep -q ."
  for s in "${SITES[@]}"; do
    check "N30 $s: no user, folder, site, registry record or backups" bash -c "! getent passwd co-$s >/dev/null && [[ ! -e $APPS/$s && ! -e /etc/cloudops/nginx/sites/$s.conf && ! -e $STATE/apps/$s.json && ! -e $STATE/backups/$s ]]"
  done
  check "N30 the panel forgot them" test "$(sql "SELECT COUNT(*) FROM applications WHERE slug LIKE 'nx-%'")" = 0
  check "N30 their DNS records were deleted" test "$(call dns.records.list "{\"zone\":\"$ZONE\"}" | jget "len([r for r in d['result']['records'] if r['name'] in ('$NXP','$SPP')])")" = 0
  check "N30 the secret is nowhere on disk any more" bash -c "! grep -rqsF -- \"\$1\" /srv/cloudops /etc/cloudops $STATE" _ "$SECRET"
  SECRET=''

  echo "== N31. Everything else is exactly as before =="
  check "N31 $KEEP is untouched (site, pool, release, user) and answers over HTTPS" bash -c "[[ \$1 == \$(cat $WORK/keep) ]] && curl -s -o /dev/null -w '%{http_code}' --max-time 15 -k --resolve '$KEEPH:443:127.0.0.1' 'https://$KEEPH/' | grep -qx 200" _ "$(keep_print)"
  check "N31 /etc/nginx, the firewall, Docker and Jenkins unchanged" test "$(boundary)" = "$(cat "$WORK/boundary")"
  check "N31 nginx -t passes" nginx -t -q

  rm -rf "$WORK"
  summary
}

phase_cleanup() {
  for s in "${SITES[@]}"; do
    if [[ $(sql "SELECT COUNT(*) FROM applications WHERE slug='$s'") == 1 ]]; then
      echo "removing $s (panel): $(artisan cloudops:app:delete "$s" --confirm="$s" --delete-backups >/dev/null 2>&1 && echo ok || echo failed)"
    elif [[ $(ok_of "$(record "$s")") == True ]]; then
      echo "removing $s (agent): $(call app.delete "{\"slug\":\"$s\",\"confirm\":\"$s\",\"delete_backups\":true}" | jget 'd["ok"]')"
    fi
  done
  rm -rf "$WORK"
}

case ${1:-} in
  create) phase_create ;;
  run) phase_run ;;
  cleanup) phase_cleanup ;;
  *) echo "usage: integration-node.sh create|run|cleanup" >&2; exit 2 ;;
esac
