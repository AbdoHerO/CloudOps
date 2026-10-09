//go:build linux

package ops

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/backup"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/remote"
	"github.com/AbdoHerO/CloudOps/agent/internal/remote/s3fake"
)

const (
	r2KeyID  = "0123456789abcdef0123456789abcdef"
	r2Secret = "s3cr3tVALUEthatMustNeverLeakAnywhere0123456789abcdef0123456789ab"
	backupID = "20261009T120000Z"
)

func remoteDeps(t *testing.T) (*Deps, *s3fake.Fake, map[string]any) {
	t.Helper()
	remote.TestingAllowLoopback = true
	t.Cleanup(func() { remote.TestingAllowLoopback = false })
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	must(t, err)
	files := fsx.FS{Own: own}
	c := config.Defaults()
	c.StateDir = root + "/state"
	must(t, os.MkdirAll(root+"/state/apps", 0o755))
	rec, _ := json.Marshal(apps.Application{Slug: "shop", Hostnames: []string{"shop.example.com"}})
	must(t, os.WriteFile(root+"/state/apps/shop.json", rec, 0o640))

	// a finished local backup, as backup.run leaves it
	dir := root + "/backups/shop/" + backupID
	must(t, os.MkdirAll(dir, 0o700))
	part := func(name, content string) *backup.Part {
		must(t, os.WriteFile(dir+"/"+name, []byte(content), 0o600))
		sum := sha256.Sum256([]byte(content))
		return &backup.Part{File: name, SHA256: hex.EncodeToString(sum[:]), Size: int64(len(content))}
	}
	db := part("db.sql.gz", strings.Repeat("rows ", 4000))
	db.Database = "co_shop"
	m := backup.Manifest{Format: 1, ID: backupID, Slug: "shop", CreatedAt: "2026-10-09T12:00:00Z", AgentVersion: "test", Database: db, Files: part("shared.tar.gz", strings.Repeat("files ", 3000))}
	b, _ := json.MarshalIndent(m, "", "  ")
	must(t, os.WriteFile(dir+"/manifest.json", append(b, '\n'), 0o600))

	f := s3fake.New("cloudops-backups", r2KeyID)
	t.Cleanup(f.Close)
	d := &Deps{Config: c, FS: files, KeepOwner: true, Version: "test", Apps: apps.Registry{Dir: root + "/state/apps", FS: files},
		Deploy: &deploy.Engine{}, Backups: &backup.Engine{Root: root + "/backups", FS: files, KeepOwner: true, Version: "test"}}
	cfg := map[string]any{"endpoint": f.Server.URL, "bucket": "cloudops-backups", "region": "auto", "prefix": "cloudops/always-free-arm/",
		"access_key_id": r2KeyID, "secret_access_key": r2Secret}
	return d, f, cfg
}

// remoteCall runs a handler and checks its result against the contract, and that no secret came back.
func remoteCall(t *testing.T, h Handler, op string, params map[string]any) (map[string]any, *protocol.Error) {
	t.Helper()
	raw, _ := json.Marshal(params)
	set, err := contracts.Load()
	must(t, err)
	pinst, err := contracts.DecodeInstance(raw)
	must(t, err)
	if err := set.ValidateParams(op, pinst); err != nil {
		t.Fatalf("%s params break the contract: %v", op, err)
	}
	res, perr := h(context.Background(), Call{ID: "t", Caller: audit.Caller{Role: "panel"}, Params: raw})
	if perr != nil {
		if strings.Contains(perr.Message, r2Secret[:10]) || strings.Contains(perr.Message, "provider text") {
			t.Fatalf("%s error leaks: %s", op, perr.Message)
		}
		return nil, perr
	}
	b, _ := json.Marshal(res)
	inst, err := contracts.DecodeInstance(b)
	must(t, err)
	if err := set.ValidateResult(op, inst); err != nil {
		t.Fatalf("%s result breaks its contract: %v: %s", op, err, b)
	}
	if strings.Contains(string(b), r2Secret) || strings.Contains(string(b), r2KeyID) {
		t.Fatalf("%s returned a credential: %s", op, b)
	}
	var out map[string]any
	must(t, json.Unmarshal(b, &out))
	return out, nil
}

func with(base map[string]any, extra map[string]any) map[string]any {
	out := map[string]any{}
	for k, v := range base {
		out[k] = v
	}
	for k, v := range extra {
		out[k] = v
	}
	return out
}

func TestRemoteBackupLifecycleThroughTheOperations(t *testing.T) {
	d, f, cfg := remoteDeps(t)
	key, perr := remoteCall(t, d.backupRemoteKey, "backup.remote.key", map[string]any{})
	if perr != nil {
		t.Fatal(perr)
	}
	identity, recipient := key["identity"].(string), key["recipient"].(string)
	if back, perr := remoteCall(t, d.backupRemoteKey, "backup.remote.key", map[string]any{"identity": identity}); perr != nil || back["recipient"] != recipient || back["identity"] != nil {
		t.Fatalf("checking the recovery key: %v %v", back, perr)
	}

	if _, perr := remoteCall(t, d.backupRemoteTest, "backup.remote.test", cfg); perr != nil {
		t.Fatalf("test: %v", perr)
	}
	// a new recovery key, proven through the bucket before the panel switches to it
	next, perr := remoteCall(t, d.backupRemoteKey, "backup.remote.key", map[string]any{})
	if perr != nil {
		t.Fatal(perr)
	}
	res, perr := remoteCall(t, d.backupRemoteTest, "backup.remote.test", with(cfg, map[string]any{"recipient": next["recipient"], "identity": next["identity"]}))
	if perr != nil || len(res["steps"].([]any)) != 5 || res["steps"].([]any)[2].(map[string]any)["name"] != "decrypt" {
		t.Fatalf("test with a new key: %v %v", res, perr)
	}
	if _, perr := remoteCall(t, d.backupRemoteTest, "backup.remote.test", with(cfg, map[string]any{"recipient": recipient, "identity": next["identity"]})); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Fatalf("a key that does not open what was encrypted: %v", perr)
	}
	if _, perr := remoteCall(t, d.backupRemoteTest, "backup.remote.test", with(cfg, map[string]any{"recipient": recipient})); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a recipient without an identity: %v", perr)
	}
	bad := with(cfg, map[string]any{"secret_access_key": "wrongButWellFormedSecret0123456789"})
	bad["access_key_id"] = "ffffffffffffffffffffffffffffffff"
	if _, perr := remoteCall(t, d.backupRemoteTest, "backup.remote.test", bad); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Fatalf("refused credentials: %v", perr)
	}

	up, perr := remoteCall(t, d.backupRemoteUpload, "backup.remote.upload", with(cfg, map[string]any{"recipient": recipient, "slug": "shop", "backup_id": backupID}))
	if perr != nil || up["object"].(map[string]any)["complete"] != true {
		t.Fatalf("upload: %v %v", up, perr)
	}
	list, perr := remoteCall(t, d.backupRemoteList, "backup.remote.list", with(cfg, map[string]any{"slug": "shop"}))
	if perr != nil || len(list["objects"].([]any)) != 1 || list["objects"].([]any)[0].(map[string]any)["recipient"] != recipient {
		t.Fatalf("list (each copy names the key that opens it): %v %v", list, perr)
	}
	if _, perr := remoteCall(t, d.backupRemoteVerify, "backup.remote.verify", with(cfg, map[string]any{"identity": identity, "slug": "shop", "backup_id": backupID})); perr != nil {
		t.Fatalf("verify: %v", perr)
	}

	// the server lost its copy: fetch brings it back as a local backup, checked
	must(t, os.RemoveAll(d.Backups.Root+"/shop/"+backupID))
	got, perr := remoteCall(t, d.backupRemoteFetch, "backup.remote.fetch", with(cfg, map[string]any{"identity": identity, "slug": "shop", "backup_id": backupID}))
	if perr != nil || got["backup"].(map[string]any)["id"] != backupID {
		t.Fatalf("fetch: %v %v", got, perr)
	}
	if err := d.Backups.Check(apps.Application{Slug: "shop", Database: &apps.Database{Name: "co_shop", User: "co_shop"}}, backupID); err != nil {
		t.Fatalf("the fetched backup does not check: %v", err)
	}
	if _, perr := remoteCall(t, d.backupRemoteFetch, "backup.remote.fetch", with(cfg, map[string]any{"identity": identity, "slug": "shop", "backup_id": backupID})); perr == nil || perr.Code != protocol.CodeConflict {
		t.Fatalf("fetching over a local backup: %v", perr)
	}

	if _, perr := remoteCall(t, d.backupRemoteDelete, "backup.remote.delete", with(cfg, map[string]any{"slug": "shop", "backup_id": backupID, "confirm": "nope"})); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a wrong confirmation: %v", perr)
	}
	if _, perr := remoteCall(t, d.backupRemoteDelete, "backup.remote.delete", with(cfg, map[string]any{"slug": "shop", "backup_id": backupID, "confirm": "shop"})); perr != nil {
		t.Fatalf("delete: %v", perr)
	}
	if keys := f.Keys(); len(keys) != 0 {
		t.Fatalf("left in the bucket: %v", keys)
	}
}

func TestRemoteSecretsAreMaskedInTheAuditLog(t *testing.T) {
	set, err := contracts.Load()
	must(t, err)
	creds := map[string]any{"endpoint": "https://x", "access_key_id": r2KeyID, "secret_access_key": r2Secret, "slug": "shop"}
	for op, params := range map[string]map[string]any{
		"backup.remote.test":   with(creds, map[string]any{"identity": "AGE-SECRET-KEY-1ABC"}),
		"backup.remote.upload": creds,
		"backup.remote.list":   creds,
		"backup.remote.delete": creds,
		"backup.remote.verify": with(creds, map[string]any{"identity": "AGE-SECRET-KEY-1ABC"}),
		"backup.remote.fetch":  with(creds, map[string]any{"identity": "AGE-SECRET-KEY-1ABC"}),
		"backup.remote.key":    {"identity": "AGE-SECRET-KEY-1ABC"},
	} {
		spec, ok := set.Operation(op)
		if !ok {
			t.Fatalf("%s is not in the catalogue", op)
		}
		raw, _ := json.Marshal(params)
		masked, _ := json.Marshal(audit.Mask(raw, spec.SecretParams))
		for _, secret := range []string{r2Secret, r2KeyID, "AGE-SECRET-KEY"} {
			if strings.Contains(string(masked), secret) {
				t.Fatalf("%s audit params leak: %s", op, masked)
			}
		}
	}
}
