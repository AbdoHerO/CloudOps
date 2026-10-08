#!/usr/bin/env bash
# =============================================================================================
# CloudOps - Phase 10 integration test: queue workers and the scheduler
# =============================================================================================
# Run as root on the CloudOps server after integration-db.sh (test-laravel has its database).
# Leaves test-laravel with no worker and no scheduler entry, as it found it.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

AGENT=/usr/local/sbin/cloudops-agent
SLUG=test-laravel
HOST=test-laravel.cloudops.internal
APP=/srv/cloudops/apps/$SLUG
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
page() { curl -s --max-time 15 -H "Host: $HOST" "http://127.0.0.1$1"; }
q() { mysql --protocol=socket -uroot -N -B co_test_laravel -e "$1"; }
current() { basename "$(readlink "$APP/current")"; }
mainpid() { systemctl show --property=MainPID --value "cloudops-$SLUG-worker@$1.service"; }
# wait_for SECONDS COMMAND...: poll until the command succeeds
wait_for() { local t=$1; shift; for ((i = 0; i < t; i++)); do "$@" && return 0; sleep 1; done; return 1; }
job_done() { [[ $(q "SELECT COUNT(*) FROM fixture_jobs WHERE token='$1'") == 1 ]]; }
UNIT="cloudops-$SLUG-worker@.service"
CRON=/etc/cron.d/cloudops-$SLUG

echo "== Setup =="
check "test-laravel has its database" test "$(call db.status "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["exists"]')" = True
check "workers are refused for an application that is not deployed" test "$(call worker.apply '{"slug":"nosuch-app","count":1}' | jget 'd["error"]["code"]')" = not_found
# The queue lives in the application's database.
ENV=$(sed 's/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=database/' "$APP/shared/.env")
PARAMS=$(python3 -c 'import json,sys; print(json.dumps({"slug": sys.argv[1], "content": sys.stdin.read()}))' "$SLUG" <<<"$ENV")
check "QUEUE_CONNECTION=database written" test "$(call app.env.write "$PARAMS" | jget 'd["ok"]')" = True
D=$(call deploy.run "{\"slug\":\"$SLUG\",\"ref\":\"fixture/test-laravel-db\",\"migrate\":true}")
check "fixture/test-laravel-db deployed" test "$(jget 'd["result"]["deployment"]["status"]' <<<"$D")" = successful
REL1=$(current)

echo "== Two workers =="
R=$(call worker.apply "{\"slug\":\"$SLUG\",\"count\":2,\"queues\":[\"default\"]}")
check "worker.apply: 2 requested, 2 active" test "$(jget 'str(d["result"]["count"]) + "/" + str(d["result"]["active"])' <<<"$R")" = 2/2
check "the template unit is CloudOps-owned, root 0644" test "$(stat -c '%U %a' "/etc/systemd/system/$UNIT")" = "root 644"
for n in 1 2; do
  check "worker $n runs as co-$SLUG" test "$(ps -o user= -p "$(mainpid $n)" | tr -d ' ')" = "co-$SLUG"
done
P1=$(mainpid 1)
check "NoNewPrivileges is in force for the worker" grep -qx 'NoNewPrivs:[[:space:]]*1' <(grep NoNewPrivs "/proc/$P1/status")
check "the worker cannot write outside its application (ProtectSystem=strict)" test "$(systemctl show --property=ProtectSystem --value "cloudops-$SLUG-worker@1.service")" = strict
check "memory limit 512M" test "$(systemctl show --property=MemoryMax --value "cloudops-$SLUG-worker@1.service")" = 536870912
check "worker.status reports both active" test "$(call worker.status "{\"slug\":\"$SLUG\"}" | jget '",".join(w["active"] for w in d["result"]["workers"])')" = active,active

echo "== A queued job is processed by the application's worker =="
T1="t1-$(date +%s)-$RANDOM"
check "dispatched through the application" test "$(page "/cloudops-queue/$T1" | jget 'd["queued"]')" = "$T1"
check "processed within 30 s" wait_for 30 job_done "$T1"
check "processed as co-$SLUG" test "$(q "SELECT user FROM fixture_jobs WHERE token='$T1'")" = "co-$SLUG"
check "processed by the live release" test "$(q "SELECT \`release\` FROM fixture_jobs WHERE token='$T1'")" = "$REL1"

echo "== A deployment restarts the workers without dropping a job =="
T2="t2-$(date +%s)-$RANDOM"
page "/cloudops-queue/$T2?sleep=25" >/dev/null
sleep 4 # a worker has picked the slow job up
D2=$(call deploy.run "{\"slug\":\"$SLUG\",\"ref\":\"fixture/test-laravel-db\"}")
REL2=$(current)
check "deployment successful, new release" bash -c "[[ '$(jget 'd["result"]["deployment"]["status"]' <<<"$D2")' == successful && '$REL2' != '$REL1' ]]"
check "the workers step ran" test "$(jget "[s['status'] for s in d['result']['deployment']['steps'] if s['name']=='workers'][0]" <<<"$D2")" = ok
check "the slow job in progress was finished, not dropped" wait_for 60 job_done "$T2"
check "  ... by the release it started on" test "$(q "SELECT \`release\` FROM fixture_jobs WHERE token='$T2'")" = "$REL1"
check "both workers are running again" wait_for 30 bash -c "[[ \$(systemctl is-active cloudops-$SLUG-worker@1.service cloudops-$SLUG-worker@2.service | sort -u) == active ]]"
T3="t3-$(date +%s)-$RANDOM"
page "/cloudops-queue/$T3" >/dev/null
check "a new job is processed" wait_for 30 job_done "$T3"
check "  ... by the new release" test "$(q "SELECT \`release\` FROM fixture_jobs WHERE token='$T3'")" = "$REL2"

echo "== A crashed worker comes back =="
P1=$(mainpid 1)
kill -9 "$P1"
check "systemd restarted worker 1 with a new process" wait_for 20 bash -c "[[ \$(systemctl show --property=MainPID --value cloudops-$SLUG-worker@1.service) != 0 && \$(systemctl show --property=MainPID --value cloudops-$SLUG-worker@1.service) != $P1 && \$(systemctl is-active cloudops-$SLUG-worker@1.service) == active ]]"
T4="t4-$(date +%s)-$RANDOM"
page "/cloudops-queue/$T4" >/dev/null
check "jobs are still processed" wait_for 30 job_done "$T4"

echo "== worker.restart =="
check "worker.restart restarts both" test "$(call worker.restart "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["restarted"]')" = 2
check "both active again" wait_for 30 bash -c "[[ \$(systemctl is-active cloudops-$SLUG-worker@1.service cloudops-$SLUG-worker@2.service | sort -u) == active ]]"

echo "== The scheduler =="
check "scheduler.apply on" test "$(call scheduler.apply "{\"slug\":\"$SLUG\",\"enabled\":true}" | jget 'd["result"]["enabled"]')" = True
check "the cron entry is root 0644" test "$(stat -c '%U %a' "$CRON")" = "root 644"
check "it runs as co-$SLUG" grep -q "^\* \* \* \* \* co-$SLUG cd $APP/current && /usr/bin/php8.3 artisan schedule:run" "$CRON"
TICKS0=$(q "SELECT COUNT(*) FROM fixture_ticks")
check "cron ran the scheduler within 2.5 minutes" wait_for 150 bash -c "[[ \$(mysql --protocol=socket -uroot -N -B co_test_laravel -e 'SELECT COUNT(*) FROM fixture_ticks') -gt $TICKS0 ]]"
check "  ... as co-$SLUG" test "$(q "SELECT user FROM fixture_ticks ORDER BY id DESC LIMIT 1")" = "co-$SLUG"
check "worker.status reports the scheduler on" test "$(call worker.status "{\"slug\":\"$SLUG\"}" | jget 'd["result"]["scheduler"]')" = True
check "app.delete is refused while workers or the scheduler exist" test "$(call app.delete "{\"slug\":\"$SLUG\",\"confirm\":\"$SLUG\"}" | jget 'd["error"]["code"]')" = precondition_failed

echo "== Back to nothing =="
check "scheduler.apply off" test "$(call scheduler.apply "{\"slug\":\"$SLUG\",\"enabled\":false}" | jget 'd["result"]["enabled"]')" = False
check "the cron entry is gone" test ! -e "$CRON"
check "worker.apply 0" test "$(call worker.apply "{\"slug\":\"$SLUG\",\"count\":0}" | jget 'd["result"]["count"]')" = 0
check "no worker process left" bash -c "! pgrep -u co-$SLUG -f 'artisan queue:work' >/dev/null"
check "the template unit is removed" test ! -e "/etc/systemd/system/$UNIT"
check "no enablement symlink left" bash -c "! ls /etc/systemd/system/multi-user.target.wants/ | grep -q cloudops-$SLUG-worker"

echo
echo "Workers integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
