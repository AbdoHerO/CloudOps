#!/usr/bin/env bash
# =============================================================================================
# CloudOps - off-server backups to Cloudflare R2 (D-23), live, with the settings the owner saved
# in the panel (Settings → Backup storage).
# =============================================================================================
# Run as root on the CloudOps server; needs the test-laravel fixture (run-server-suites.sh).
# cloudops:backup:remote-check runs, against the real bucket:
#  - the connection test (a test object written, read back by SHA-256, listed, deleted);
#  - a deliberately wrong secret, refused, with the saved settings unchanged;
#  - a real backup of test-laravel, uploaded encrypted, listed complete, downloaded, decrypted
#    and checked;
#  - the local copy deleted, brought back from R2, and restored into test-laravel (a safety
#    backup first);
#  - the copy it made deleted from R2.
# Then a backup is queued as the nightly one is, and the panel's worker must copy it to R2 by
# itself (that copy is deleted too).
# Then the secret and the recovery key are looked for in every log, the journal, the panel
# database and the panel's files: they are held in shell variables and never printed.
# Without saved settings the suite reports BLOCKED (the owner enters them in the panel).
# =============================================================================================
set -uo pipefail
export LC_ALL=C

SLUG=test-laravel
PASSED=0
FAILED=0
pass() { printf '  [pass] %s\n' "$*"; PASSED=$((PASSED + 1)); }
fail() { printf '  [FAIL] %s\n' "$*"; FAILED=$((FAILED + 1)); }
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }
artisan() { (cd /srv/cloudops/panel/current && setpriv --reuid=cloudops --regid=cloudops --init-groups env -i PATH=/usr/bin:/bin HOME=/srv/cloudops/panel /usr/bin/php8.3 artisan "$@"); }

AGENT=/usr/local/sbin/cloudops-agent
AUDIT=/var/log/cloudops/agent-audit.log
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call "$@" 2>/dev/null; }
field() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1]))" "$1"; }

echo "== Without any credential =="
out=$(call backup.remote.key '{}')
ID=$(field 'd["result"]["identity"]' <<<"$out")
RCPT=$(field 'd["result"]["recipient"]' <<<"$out")
[[ $ID == AGE-SECRET-KEY-1* && $RCPT == age1* ]] && pass "backup.remote.key makes an age key pair (not printed)" || fail "key: ${out:0:80}"
back=$(call backup.remote.key "{\"identity\":\"$ID\"}")
[[ $(field 'd["result"]["recipient"]' <<<"$back") == "$RCPT" && $back != *"$ID"* ]] && pass "  ... a recovery key typed back gives the same public key, and is not returned" || fail "check key"
if grep -qF "$ID" "$AUDIT"; then fail "  ... the key is in the agent audit log"; else pass "  ... the key is not in the agent audit log (masked)"; fi
unset ID
ACCOUNT=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
KEYID=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
FAKE=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
out=$(call backup.remote.test "{\"endpoint\":\"https://$ACCOUNT.r2.cloudflarestorage.com\",\"bucket\":\"cloudops-backups\",\"region\":\"auto\",\"prefix\":\"cloudops/check/\",\"access_key_id\":\"$KEYID\",\"secret_access_key\":\"$FAKE\"}")
msg=$(field 'd["error"]["message"]' <<<"$out")
[[ $(field 'd["error"]["code"]' <<<"$out") == precondition_failed && $msg == *"Account ID"* && $out != *"$FAKE"* ]] &&
  pass "an unknown R2 account is refused by Cloudflare, in plain words: $msg" || fail "unknown account: ${out:0:200}"
last=$(grep '"backup.remote.test"' "$AUDIT" | tail -n 1)
[[ $last == *'"secret_access_key":"***"'* && $last == *'"access_key_id":"***"'* && $last != *"$FAKE"* ]] && pass "  ... the agent audit log masks the credentials as ***" || fail "  ... audit: ${last:0:200}"
out=$(call backup.remote.test "{\"endpoint\":\"https://evil.example.com\",\"bucket\":\"cloudops-backups\",\"region\":\"auto\",\"prefix\":\"cloudops/check/\",\"access_key_id\":\"$KEYID\",\"secret_access_key\":\"$FAKE\"}")
[[ $(field 'd["error"]["code"]' <<<"$out") == invalid_params ]] && pass "an endpoint that is not Cloudflare R2's is refused before anything is sent" || fail "foreign endpoint: ${out:0:200}"
unset FAKE KEYID

configured=$(artisan tinker --execute='echo App\Models\BackupStorage::current()->isConfigured() && App\Models\BackupStorage::current()->hasKey() ? "yes" : "no";' 2>/dev/null | tail -n 1)
if [[ $configured != yes ]]; then
  printf '  [blkd] R2 is not configured in the panel (Settings → Backup storage): the owner enters the bucket and the API token\n'
  echo
  echo "Remote backup integration: $PASSED passed, $FAILED failed (the live part is blocked: not configured)"
  ((FAILED == 0))
  exit
fi

echo "== The check, against the real bucket =="
out=$(artisan cloudops:backup:remote-check "$SLUG" --restore 2>&1)
rc=$?
printf '%s\n' "$out" | sed -n '/^  \[/p; /^Bucket /p'
PASSED=$((PASSED + $(grep -c '^  \[pass\]' <<<"$out")))
FAILED=$((FAILED + $(grep -c '^  \[FAIL\]' <<<"$out")))
((rc == 0)) || [[ $(grep -c '^  \[FAIL\]' <<<"$out") -gt 0 ]] || fail "the check stopped: ${out:0:300}"

echo "== The panel's own path: a queued backup, copied off the server by the worker =="
# What the nightly backups and "Back up now" do: RunBackupTask takes the backup, then RemoteBackups
# copies it to R2 and records the outcome on the run.
RUN=$(artisan cloudops:backup "$SLUG" 2>/dev/null | sed -n 's/.*queued (#\([0-9]*\)).*/\1/p')
runstate() { artisan tinker --execute='$r = App\Models\BackupRun::find('"$RUN"'); echo $r->status." ".($r->remote_status ?? "-")." ".($r->backup_id ?? "-")." ".strlen((string) $r->remote_sha256);' 2>/dev/null | tail -n 1; }
state=""
if [[ -n $RUN ]]; then
  for ((i = 0; i < 60; i++)); do
    state=$(runstate)
    [[ $state == *" uploaded "* || $state == *" failed "* || $state == *" skipped "* || $state == failed* ]] && break
    sleep 3
  done
fi
read -r st rst BID shalen <<<"$state"
[[ $st == successful && $rst == uploaded && $shalen == 64 ]] &&
  pass "a backup queued like the nightly one ($BID) was taken, then copied to R2 by the panel's worker, its SHA-256 recorded" ||
  fail "the queued backup: run ${RUN:-none}, state '${state}'"
if [[ $rst == uploaded ]]; then
  got=$(artisan tinker --execute='$s = App\Models\BackupStorage::current(); foreach (app(App\Agent\Agent::class)->remoteList($s->params(), "'"$SLUG"'")["objects"] as $o) { if ($o["id"] === "'"$BID"'") { echo $o["complete"] ? "complete" : "incomplete"; } }' 2>/dev/null | tail -n 1)
  [[ $got == complete ]] && pass "  ... and listed in R2 as complete" || fail "  ... listed as '${got}'"
  artisan tinker --execute='$s = App\Models\BackupStorage::current(); app(App\Agent\Agent::class)->remoteDelete($s->params(), "'"$SLUG"'", "'"$BID"'");' >/dev/null 2>&1
fi

echo "== The bucket afterwards =="
left=$(artisan tinker --execute='$s = App\Models\BackupStorage::current(); $l = app(App\Agent\Agent::class)->remoteList($s->params(), "test-laravel"); echo count($l["objects"]);' 2>/dev/null | tail -n 1)
[[ $left == 0 ]] && pass "no copy of $SLUG left in R2 after the check" || fail "copies of $SLUG left in R2: $left"

echo "== The secret and the recovery key appear nowhere =="
SECRET=$(artisan tinker --execute='echo App\Models\BackupStorage::current()->secret_access_key;' 2>/dev/null | tail -n 1)
IDENTITY=$(artisan tinker --execute='echo App\Models\BackupStorage::current()->identity;' 2>/dev/null | tail -n 1)
if [[ ${#SECRET} -lt 16 || ${#IDENTITY} -lt 20 ]]; then
  fail "the saved secret or key could not be read for the scan"
else
  for v in SECRET IDENTITY; do
    val=${!v}
    hits=0
    for f in /var/log/cloudops /srv/cloudops/panel/shared/storage/logs /var/log/nginx; do
      [[ -e $f ]] && hits=$((hits + $(grep -rlF -- "$val" "$f" 2>/dev/null | wc -l)))
    done
    [[ $hits == 0 ]] && pass "${v,,}: in no log (/var/log/cloudops, the panel's, Nginx's)" || fail "${v,,}: in $hits log file(s)"
    n=$(journalctl -u cloudops-agent -u cloudops-panel-fpm -u cloudops-panel-worker --since "-30 days" --no-pager 2>/dev/null | grep -cF -- "$val")
    [[ $n == 0 ]] && pass "${v,,}: not in the journal of the agent and panel services" || fail "${v,,}: in the journal ($n lines)"
    n=$(mysqldump --protocol=socket -uroot --single-transaction --skip-extended-insert cloudops_panel 2>/dev/null | grep -cF -- "$val")
    [[ $n == 0 ]] && pass "${v,,}: not in the panel database in clear (only encrypted)" || fail "${v,,}: in the database in clear ($n rows)"
    n=$(grep -rlF -- "$val" /srv/cloudops/panel/shared --exclude-dir=logs 2>/dev/null | wc -l)
    [[ $n == 0 ]] && pass "${v,,}: not in the panel's shared files (.env, cache, sessions)" || fail "${v,,}: in $n panel file(s)"
  done
  last=$(grep '"backup.remote.upload"' /var/log/cloudops/agent-audit.log | tail -n 1)
  [[ $last == *'"secret_access_key":"***"'* && $last == *'"access_key_id":"***"'* ]] && pass "the agent audit log masks the credentials as ***" || fail "audit entry: ${last:0:200}"
fi
unset SECRET IDENTITY

echo
echo "Remote backup integration: $PASSED passed, $FAILED failed"
((FAILED == 0))
