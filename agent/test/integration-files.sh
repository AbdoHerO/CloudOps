#!/usr/bin/env bash
# =============================================================================================
# CloudOps - File Manager integration suite (M5), on the CloudOps server, as root.
# =============================================================================================
# Exercises the filesystem.* operations end to end on the test-laravel fixture: the agent, the
# files helper running as co-test-laravel, the panel's transfer folder, real permissions and
# real openat2. Includes what a website's own code could try (planted symlinks, hard links, a
# swapped transfer file, hostile ZIP members). Changes only the fixture and transfer files it
# creates; run by run-server-suites.sh, which creates and removes the fixture.
# =============================================================================================
set -uo pipefail
export LC_ALL=C

SLUG=test-laravel
APP=/srv/cloudops/apps/$SLUG
TRANSFER=/srv/cloudops/panel/shared/transfer
AGENT=/usr/local/sbin/cloudops-agent
[[ $EUID -eq 0 ]] || { echo "run as root" >&2; exit 2; }
PASS=0
FAIL=0
pass() { echo "  [pass] $1"; PASS=$((PASS + 1)); }
fail() { echo "  [FAIL] $1"; FAIL=$((FAIL + 1)); }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }

# The agent as the panel calls it (peer uid cloudops), and the website user (for attacks).
call() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$AGENT" call -timeout 900s "$1" "$2" 2>/dev/null; }
as_app() { setpriv --reuid="co-$SLUG" --regid="co-$SLUG" --init-groups "$@"; }
as_panel() { setpriv --reuid=cloudops --regid=cloudops --init-groups "$@"; }
field() { python3 -c 'import json,sys; d=json.load(sys.stdin); r=d.get("result") or {}; e=d.get("error") or {}; print(eval(sys.argv[1]))' "$1"; }
ok() { [[ $(field 'd.get("ok")' <<<"$1") == True ]]; }
code() { field 'e.get("code","")' <<<"$1"; }
tid() { head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n'; }
put_transfer() { # put_transfer ID <content file> : written by the panel user, 0600
  as_panel install -m 0600 /dev/null "$TRANSFER/$1" && as_panel tee "$TRANSFER/$1" <"$2" >/dev/null
}

echo "== F0 preconditions"
check "fixture $SLUG exists" "[[ -d $APP ]]"
check "transfer folder private to the panel user" "[[ \$(stat -c '%U %a' $TRANSFER) == 'cloudops 700' ]]"
r=$(call filesystem.list "{\"slug\":\"$SLUG\",\"area\":\"live\"}")
check "list the live version (placeholder release)" "ok \"\$r\" && [[ \$(field 'len(r[\"entries\"])' <<<\"\$r\") -ge 1 ]]"
r=$(call filesystem.list "{\"slug\":\"$SLUG\",\"area\":\"source\"}")
check "source area absent before the first upload" "ok \"\$r\" && [[ \$(field 'r[\"exists\"]' <<<\"\$r\") == False ]]"
refused=no
[[ $("$AGENT" files-helper </dev/null 2>&1) == *'never runs as root'* ]] && refused=yes
check "the files helper refuses to run as root" "[[ $refused == yes ]]"

echo "== F1 upload, read, edit with conflict detection"
work=$(mktemp -d)
printf '<h1>Hello from the File Manager</h1>\n' >"$work/index.html"
id=$(tid)
put_transfer "$id" "$work/index.html"
r=$(call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"public/index.html\",\"transfer\":\"$id\",\"parents\":true}")
check "upload through the transfer folder" "ok \"\$r\""
rm -f "$TRANSFER/$id"
check "uploaded file belongs to the website user, 0640" "[[ \$(stat -c '%U:%G %a' $APP/source/public/index.html) == 'co-$SLUG:co-$SLUG 640' ]]"
check "created folders belong to the website user, 0750" "[[ \$(stat -c '%U %a' $APP/source/public) == 'co-$SLUG 750' ]]"
r=$(call filesystem.read "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"public/index.html\"}")
sha=$(field 'r.get("sha256","")' <<<"$r")
check "read back with its SHA-256" "[[ \$(field 'r[\"content\"]' <<<\"\$r\") == '<h1>Hello from the File Manager</h1>' && \${#sha} -eq 64 ]]"
printf '<h1>Edited</h1>\n' >"$work/edit.html"
id=$(tid); put_transfer "$id" "$work/edit.html"
r=$(call filesystem.write "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"public/index.html\",\"transfer\":\"$id\",\"expected_sha256\":\"$sha\"}")
check "save with the SHA it was opened with" "ok \"\$r\""
id2=$(tid); put_transfer "$id2" "$work/edit.html"
r=$(call filesystem.write "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"public/index.html\",\"transfer\":\"$id2\",\"expected_sha256\":\"$sha\"}")
check "a stale save is refused (conflict)" "[[ \$(code \"\$r\") == conflict ]]"
rm -f "$TRANSFER/$id" "$TRANSFER/$id2"

echo "== F2 what the website's own code could plant"
as_app ln -s /etc "$APP/source/etc-link"
as_app ln -s "$APP/../" "$APP/source/up-link"
for p in etc-link/shadow etc-link up-link/$SLUG; do
  r=$(call filesystem.read "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"$p\"}")
  check "read through a planted symlink ($p) refused" "! ok \"\$r\""
done
r=$(call filesystem.list "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"etc-link\"}")
check "list through a planted symlink refused" "[[ \$(code \"\$r\") == denied_resource ]]"
id=$(tid)
r=$(call filesystem.download "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"etc-link/shadow\",\"transfer\":\"$id\"}")
check "download through a planted symlink refused, nothing handed over" "! ok \"\$r\" && [[ ! -e $TRANSFER/$id && ! -e $TRANSFER/$id.part ]]"
check "the kernel refuses a hard link to /etc/shadow by the website user" "! as_app ln /etc/shadow $APP/source/shadow-hard 2>/dev/null"
r=$(call filesystem.delete "{\"slug\":\"$SLUG\",\"area\":\"source\",\"paths\":[\"etc-link\",\"up-link\"]}")
check "deleting the symlinks removes only the links" "ok \"\$r\" && [[ -e /etc/shadow && ! -L $APP/source/etc-link ]]"
r=$(call filesystem.list "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"../../$SLUG\"}")
check "a parent path is refused" "[[ \$(code \"\$r\") == invalid_params ]]"
r=$(call filesystem.list "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"/etc\"}")
check "an absolute path is refused" "[[ \$(code \"\$r\") == invalid_params ]]"

echo "== F3 protected files"
as_app sh -c "printf 'APP_KEY=base64:secret\n' > $APP/source/.env"
r=$(call filesystem.read "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\".env\"}")
check ".env is never read" "[[ \$(code \"\$r\") == denied_resource ]] && [[ \"\$r\" != *base64:secret* ]]"
id=$(tid); put_transfer "$id" "$work/edit.html"
r=$(call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\".env\",\"transfer\":\"$id\",\"overwrite\":true}")
check ".env is never overwritten" "[[ \$(code \"\$r\") == denied_resource ]] && grep -q base64:secret $APP/source/.env"
rm -f "$TRANSFER/$id"
r=$(call filesystem.delete "{\"slug\":\"$SLUG\",\"area\":\"source\",\"paths\":[\"public\",\".env\"]}")
check "a delete naming .env is refused as a whole" "[[ \$(code \"\$r\") == denied_resource ]] && [[ -f $APP/source/public/index.html ]]"
id=$(tid)
r=$(call filesystem.download "{\"slug\":\"$SLUG\",\"area\":\"source\",\"transfer\":\"$id\"}")
check "the area downloads as a ZIP without .env" "ok \"\$r\" && ! python3 -c 'import zipfile,sys; sys.exit(0 if any(\".env\" in n for n in zipfile.ZipFile(sys.argv[1]).namelist()) else 1)' $TRANSFER/$id"
check "the download belongs to the panel user, 0600" "[[ \$(stat -c '%U %a' $TRANSFER/$id) == 'cloudops 600' ]]"
rm -f "$TRANSFER/$id"
r=$(call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"logs\",\"path\":\"x.log\",\"transfer\":\"$(tid)\"}")
check "the logs area is read-only" "[[ \$(code \"\$r\") == denied_resource ]]"

echo "== F4 the transfer folder"
id=$(tid)
as_panel ln -s "$APP/source/.env" "$TRANSFER/$id"
r=$(call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"leak.txt\",\"transfer\":\"$id\"}")
check "a symlink in place of an upload is refused" "[[ \$(code \"\$r\") == denied_resource ]] && [[ ! -e $APP/source/leak.txt ]]"
rm -f "$TRANSFER/$id"
r=$(call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"x\",\"transfer\":\"../../../../etc/passwd\"}")
check "a path as transfer id is refused by the contract" "! ok \"\$r\""
r=$(setpriv --reuid="co-$SLUG" --regid="co-$SLUG" --init-groups "$AGENT" call filesystem.list "{\"slug\":\"$SLUG\",\"area\":\"source\"}" 2>&1)
check "the website user cannot reach the agent socket" "! ok \"\$r\" 2>/dev/null"

echo "== F5 archives"
python3 - "$work" <<'PY'
import sys, zipfile, os
w = sys.argv[1]
with zipfile.ZipFile(f"{w}/site.zip", "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("site-main/index.php", "<?php echo 'zip';")
    z.writestr("site-main/public/app.css", "body{}")
    z.writestr("site-main/.env", "APP_KEY=from-zip")
    info = zipfile.ZipInfo("site-main/link"); info.external_attr = (0o120777 << 16); z.writestr(info, "/etc/shadow")
with zipfile.ZipFile(f"{w}/evil.zip", "w") as z:
    z.writestr("ok.txt", "fine")
    z.writestr("../../../../tmp/cloudops-zip-slip.php", "<?php system($_GET[0]);")
PY
id=$(tid); put_transfer "$id" "$work/site.zip"
call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"site.zip\",\"transfer\":\"$id\"}" >/dev/null
rm -f "$TRANSFER/$id"
r=$(call filesystem.extract "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"site.zip\",\"to\":\"site\",\"strip_root\":true}")
check "a ZIP extracts into a new folder (top folder stripped)" "ok \"\$r\" && [[ -f $APP/source/site/index.php && -f $APP/source/site/public/app.css ]]"
check "its .env and symlink were left out" "[[ ! -e $APP/source/site/.env && ! -L $APP/source/site/link ]] && [[ \$(field 'len(r[\"skipped\"])' <<<\"\$r\") == 2 ]]"
check "extracted files belong to the website user" "[[ -z \$(find $APP/source/site ! -user co-$SLUG -print -quit) ]]"
id=$(tid); put_transfer "$id" "$work/evil.zip"
call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"evil.zip\",\"transfer\":\"$id\"}" >/dev/null
rm -f "$TRANSFER/$id"
r=$(call filesystem.extract "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"evil.zip\",\"to\":\"evil\"}")
check "a zip-slip archive is refused and nothing is extracted" "[[ \$(code \"\$r\") == invalid_params && ! -e /tmp/cloudops-zip-slip.php && ! -e $APP/source/evil ]]"
r=$(call filesystem.archive "{\"slug\":\"$SLUG\",\"area\":\"source\",\"paths\":[\"site\",\"public\"],\"to\":\"backup.zip\"}")
check "a selection compresses into a ZIP" "ok \"\$r\" && [[ \$(stat -c %U $APP/source/backup.zip) == co-$SLUG ]]"

echo "== F6 folders, copies, moves, search"
r=$(call filesystem.mkdir "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"assets/img\",\"parents\":true}")
check "mkdir with parents" "ok \"\$r\" && [[ -d $APP/source/assets/img ]]"
r=$(call filesystem.copy "{\"slug\":\"$SLUG\",\"area\":\"source\",\"paths\":[\"site\"],\"to\":\"\"}")
check "copy next to the original gets a new name" "ok \"\$r\" && [[ -d '$APP/source/site (copy)' ]]"
r=$(call filesystem.move "{\"slug\":\"$SLUG\",\"area\":\"source\",\"paths\":[\"site (copy)\"],\"to\":\"assets\"}")
check "move into another folder" "ok \"\$r\" && [[ -d '$APP/source/assets/site (copy)' ]]"
r=$(call filesystem.rename "{\"slug\":\"$SLUG\",\"area\":\"source\",\"path\":\"assets/site (copy)\",\"name\":\"old-site\"}")
check "rename" "ok \"\$r\" && [[ -d $APP/source/assets/old-site ]]"
r=$(call filesystem.search "{\"slug\":\"$SLUG\",\"area\":\"source\",\"query\":\"APP.CSS\"}")
check "search by name, case-insensitive" "ok \"\$r\" && [[ \$(field 'len(r[\"results\"])' <<<\"\$r\") -ge 2 ]]"

echo "== F7 a large upload"
dd if=/dev/urandom of="$work/big.bin" bs=1M count=64 status=none
id=$(tid); put_transfer "$id" "$work/big.bin"
start=$(date +%s)
r=$(call filesystem.upload "{\"slug\":\"$SLUG\",\"area\":\"storage\",\"path\":\"app/big.bin\",\"transfer\":\"$id\"}")
took=$(($(date +%s) - start))
check "a 64 MiB upload lands intact (${took}s)" "ok \"\$r\" && cmp -s $work/big.bin $APP/shared/storage/app/big.bin"
rm -f "$TRANSFER/$id"
r=$(call filesystem.delete "{\"slug\":\"$SLUG\",\"area\":\"storage\",\"paths\":[\"app/big.bin\"]}")
check "and is deleted" "ok \"\$r\" && [[ ! -e $APP/shared/storage/app/big.bin ]]"

echo "== F8 nothing escaped, nothing left"
check "no file in the website folder belongs to root after all of this" "[[ -z \$(find $APP/source $APP/shared/storage -user root -print -quit) ]]"
check "no temporary helper file left" "[[ -z \$(find $APP -name '.cloudops-*' -print -quit) ]]"
check "no transfer file left by this suite" "[[ -z \$(find $TRANSFER -newer $work -type f -print -quit) ]]"
check "the agent audit log records the operations, never file contents" "grep -q '\"filesystem.upload\"' /var/log/cloudops/agent-audit.log && ! grep -q 'Hello from the File Manager' /var/log/cloudops/agent-audit.log"
rm -rf "$work" "$APP/source"
echo
echo "files: $PASS pass / $FAIL fail"
((FAIL == 0))
