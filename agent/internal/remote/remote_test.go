package remote

import (
	"bytes"
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/remote/s3fake"
)

const (
	testKeyID  = "0123456789abcdef0123456789abcdef"
	testSecret = "s3cr3tVALUEthatMustNeverLeakAnywhere0123456789abcdef0123456789ab"
)

func setup(t *testing.T) (*s3fake.Fake, Config) {
	t.Helper()
	TestingAllowLoopback = true
	t.Cleanup(func() { TestingAllowLoopback = false })
	f := s3fake.New("cloudops-backups", testKeyID)
	t.Cleanup(f.Close)
	return f, Config{Endpoint: f.Server.URL, Bucket: f.Bucket, Region: "auto", Prefix: "cloudops/always-free-arm/", AccessKeyID: testKeyID, SecretAccessKey: testSecret}
}

func TestValidateAcceptsOnlyR2Endpoints(t *testing.T) {
	ok := Config{Endpoint: "https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com", Bucket: "cloudops-backups", Region: "auto",
		Prefix: "cloudops/always-free-arm/", AccessKeyID: testKeyID, SecretAccessKey: testSecret}
	if err := ok.Validate(); err != nil {
		t.Fatalf("a valid configuration: %v", err)
	}
	eu := ok
	eu.Endpoint = "https://0123456789abcdef0123456789abcdef.eu.r2.cloudflarestorage.com/"
	if err := eu.Validate(); err != nil {
		t.Fatalf("an EU endpoint: %v", err)
	}
	for _, bad := range []func(c *Config){
		func(c *Config) { c.Endpoint = "http://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com" },
		func(c *Config) { c.Endpoint = "https://evil.example.com" },
		func(c *Config) {
			c.Endpoint = "https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com.evil.example"
		},
		func(c *Config) { c.Endpoint = "https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com:8443" },
		func(c *Config) {
			c.Endpoint = "https://user:pw@0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com"
		},
		func(c *Config) {
			c.Endpoint = "https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com/other-bucket"
		},
		func(c *Config) { c.Endpoint = "http://127.0.0.1:9000" }, // only when testing
		func(c *Config) { c.Bucket = "Bad_Bucket" },
		func(c *Config) { c.Prefix = "../escape/" },
		func(c *Config) { c.Prefix = "no-trailing-slash" },
		func(c *Config) { c.Prefix = "a/../b/" },
		func(c *Config) { c.AccessKeyID = "" },
		func(c *Config) { c.SecretAccessKey = "short" },
		func(c *Config) { c.Region = "" },
	} {
		c := ok
		bad(&c)
		if err := c.Validate(); !errors.Is(err, ErrConfig) {
			t.Errorf("%+v accepted: %v", c, err)
		}
	}
}

func TestConnectionTestIsRealAndLeavesNothing(t *testing.T) {
	f, c := setup(t)
	f.Put("unrelated/keep.txt", []byte("not ours"))
	res, err := Test(context.Background(), c)
	if err != nil || len(res.Steps) != 4 || res.Bytes != 64<<10 {
		t.Fatalf("Test = %+v, %v", res, err)
	}
	for _, s := range res.Steps {
		if !s.OK {
			t.Fatalf("step %s failed", s.Name)
		}
	}
	if got := f.Keys(); len(got) != 1 || got[0] != "unrelated/keep.txt" {
		t.Fatalf("objects after the test: %v", got)
	}

	wrong := c
	wrong.AccessKeyID = "ffffffffffffffffffffffffffffffff"
	if _, err := Test(context.Background(), wrong); !errors.Is(err, ErrAuth) {
		t.Fatalf("a wrong key: %v, want ErrAuth", err)
	}
	other := c
	other.Bucket = "someone-elses"
	_, err = Test(context.Background(), other)
	if !errors.Is(err, ErrBucket) {
		t.Fatalf("another bucket: %v, want ErrBucket", err)
	}
	if strings.Contains(err.Error(), testSecret[:8]) || strings.Contains(err.Error(), "provider text") {
		t.Fatalf("the error passes on the provider's text: %v", err)
	}
	unreachable := c
	unreachable.Endpoint = "http://127.0.0.1:1"
	if _, err := Test(context.Background(), unreachable); !errors.Is(err, ErrUnreachable) {
		t.Fatalf("an unreachable endpoint: %v, want ErrUnreachable", err)
	}
}

func backupDir(t *testing.T) Source {
	t.Helper()
	dir := t.TempDir()
	files := map[string]string{
		"manifest.json": `{"format":1,"id":"20261009T120000Z","slug":"shop","note":"MANIFEST-PLAINTEXT-MARKER"}`,
		"db.sql.gz":     strings.Repeat("database rows ", 5000),
		"shared.tar.gz": strings.Repeat("shared files ", 3000),
	}
	for name, content := range files {
		if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return Source{Slug: "shop", ID: "20261009T120000Z", Dir: dir, CreatedAt: "2026-10-09T12:00:00Z", AgentVersion: "test", Database: true, Files: true}
}

func TestUploadEncryptsVerifiesFetchesAndDeletesExactlyItsObjects(t *testing.T) {
	ctx := context.Background()
	f, c := setup(t)
	f.Put("cloudops/always-free-arm/notes.txt", []byte("not a backup"))
	identity, recipient, err := NewKey()
	if err != nil {
		t.Fatal(err)
	}
	src := backupDir(t)
	obj, err := Upload(ctx, c, recipient, src, t.TempDir())
	if err != nil || !obj.Complete || obj.Key != "cloudops/always-free-arm/backups/shop/20261009T120000Z.tar.age" {
		t.Fatalf("Upload = %+v, %v", obj, err)
	}
	stored, _ := f.Get(obj.Key)
	if bytes.Contains(stored.Data, []byte("MANIFEST-PLAINTEXT-MARKER")) || bytes.Contains(stored.Data, []byte("database rows")) ||
		!bytes.HasPrefix(stored.Data, []byte("age-encryption.org/v1")) {
		t.Fatal("the uploaded data is not encrypted")
	}
	if _, ok := f.Get("cloudops/always-free-arm/backups/shop/20261009T120000Z.json"); !ok {
		t.Fatalf("no metadata: %v", f.Keys())
	}

	list, usage, err := List(ctx, c, "shop")
	if err != nil || len(list) != 1 || !list[0].Complete || list[0].ID != src.ID || !list[0].Database {
		t.Fatalf("List = %+v, %v", list, err)
	}
	if usage.Objects != 3 || usage.Bytes <= int64(len(stored.Data)) {
		t.Fatalf("usage = %+v", usage)
	}

	if _, err := Verify(ctx, c, identity, "shop", src.ID); err != nil {
		t.Fatalf("Verify: %v", err)
	}
	other, _, _ := NewKey()
	if _, err := Verify(ctx, c, other, "shop", src.ID); !errors.Is(err, ErrKey) {
		t.Fatalf("another key: %v, want ErrKey", err)
	}

	dest := filepath.Join(t.TempDir(), src.ID)
	if _, err := Fetch(ctx, c, identity, "shop", src.ID, dest); err != nil {
		t.Fatalf("Fetch: %v", err)
	}
	for _, name := range Parts {
		a, _ := os.ReadFile(filepath.Join(src.Dir, name))
		b, _ := os.ReadFile(filepath.Join(dest, name))
		if !bytes.Equal(a, b) {
			t.Fatalf("%s differs after a fetch", name)
		}
	}
	if _, err := Fetch(ctx, c, identity, "shop", src.ID, dest); !errors.Is(err, ErrExists) {
		t.Fatalf("fetching over an existing backup: %v, want ErrExists", err)
	}

	// a corrupted copy is refused, and a failed fetch leaves nothing
	f.Put(obj.Key, append(bytes.Clone(stored.Data[:len(stored.Data)-10]), bytes.Repeat([]byte{0}, 10)...))
	if _, err := Verify(ctx, c, identity, "shop", src.ID); err == nil {
		t.Fatal("a corrupted copy verified")
	}
	broken := filepath.Join(t.TempDir(), "broken")
	if _, err := Fetch(ctx, c, identity, "shop", src.ID, broken); err == nil {
		t.Fatal("a corrupted copy was fetched")
	}
	if _, err := os.Stat(broken); err == nil {
		t.Fatal("a failed fetch left its folder")
	}

	if err := Delete(ctx, c, "shop", src.ID); err != nil {
		t.Fatalf("Delete: %v", err)
	}
	if got := f.Keys(); len(got) != 1 || got[0] != "cloudops/always-free-arm/notes.txt" {
		t.Fatalf("after Delete: %v (only the backup's two objects may go)", got)
	}
	for _, bad := range [][2]string{{"../x", src.ID}, {"shop", "*"}, {"shop", "../../notes"}} {
		if err := Delete(ctx, c, bad[0], bad[1]); !errors.Is(err, ErrConfig) {
			t.Fatalf("Delete(%v) = %v, want ErrConfig", bad, err)
		}
	}
}

func TestDataWithoutMetadataIsIncomplete(t *testing.T) {
	f, c := setup(t)
	f.Put("cloudops/always-free-arm/backups/shop/20261009T110000Z.tar.age", []byte("partial"))
	list, _, err := List(context.Background(), c, "")
	if err != nil || len(list) != 1 || list[0].Complete {
		t.Fatalf("List = %+v, %v", list, err)
	}
}

func TestUploadRefusesALinkInTheBackup(t *testing.T) {
	_, c := setup(t)
	src := backupDir(t)
	_ = os.Remove(filepath.Join(src.Dir, "db.sql.gz"))
	if err := os.Symlink("/etc/shadow", filepath.Join(src.Dir, "db.sql.gz")); err != nil {
		t.Skip("no symlinks here")
	}
	_, recipient, _ := NewKey()
	if _, err := Upload(context.Background(), c, recipient, src, t.TempDir()); err == nil {
		t.Fatal("a symlinked part was uploaded")
	}
}

func TestRecoveryKeyRoundTrip(t *testing.T) {
	identity, recipient, err := NewKey()
	if err != nil || !strings.HasPrefix(identity, "AGE-SECRET-KEY-1") || !strings.HasPrefix(recipient, "age1") {
		t.Fatalf("NewKey = %q %v", recipient, err)
	}
	if got, err := RecipientOf("  " + identity + "\n"); err != nil || got != recipient {
		t.Fatalf("RecipientOf = %q, %v", got, err)
	}
	if _, err := RecipientOf("not a key"); !errors.Is(err, ErrKey) {
		t.Fatalf("a bad key: %v", err)
	}
}
