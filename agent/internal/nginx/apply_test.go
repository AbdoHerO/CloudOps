//go:build linux

package nginx

import (
	"context"
	"errors"
	"os"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
)

func testManager(t *testing.T, r *fakeRunner) (Manager, string) {
	t.Helper()
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	return Manager{Runner: r, FS: fsx.FS{Own: own}, SitesDir: root + "/sites", Include: root + "/zz-cloudops.conf", LockPath: root + "/lock", KeepOwner: true, Workers: func() map[int]bool { return nil }}, root
}

func TestApplySiteWritesTestsAndReloads(t *testing.T) {
	r := &fakeRunner{}
	m, root := testManager(t, r)
	if err := m.ApplySite(context.Background(), "shop", []byte("server {}\n")); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(root + "/sites/shop.conf"); string(b) != "server {}\n" {
		t.Fatalf("site content %q", b)
	}
	if !m.IncludePresent() {
		t.Fatal("bridge include not installed")
	}
	if r.reloads != 1 {
		t.Fatalf("reloads = %d, want 1", r.reloads)
	}
}

func TestFailedTestRestoresAndNeverReloads(t *testing.T) {
	r := &fakeRunner{}
	m, root := testManager(t, r)
	if err := m.ApplySite(context.Background(), "shop", []byte("server { good }\n")); err != nil {
		t.Fatal(err)
	}
	r.failTest = true
	err := m.ApplySite(context.Background(), "shop", []byte("server { broken\n"))
	if !errors.Is(err, ErrTestFailed) {
		t.Fatalf("err = %v, want ErrTestFailed", err)
	}
	if b, _ := os.ReadFile(root + "/sites/shop.conf"); string(b) != "server { good }\n" {
		t.Fatalf("previous site not restored: %q", b)
	}
	if r.reloads != 1 {
		t.Fatalf("reloads = %d: nginx was reloaded after a failed test", r.reloads)
	}
	// A new site that fails the test is removed entirely.
	if err := m.ApplySite(context.Background(), "other", []byte("x")); !errors.Is(err, ErrTestFailed) {
		t.Fatalf("err = %v", err)
	}
	if _, err := os.Stat(root + "/sites/other.conf"); !os.IsNotExist(err) {
		t.Fatal("a rejected new site was left in place")
	}
}

func TestRemoveSiteRestoresOnFailedTest(t *testing.T) {
	r := &fakeRunner{}
	m, root := testManager(t, r)
	if err := m.ApplySite(context.Background(), "shop", []byte("server {}\n")); err != nil {
		t.Fatal(err)
	}
	r.failTest = true
	if err := m.RemoveSite(context.Background(), "shop"); !errors.Is(err, ErrTestFailed) {
		t.Fatalf("err = %v", err)
	}
	if _, err := os.Stat(root + "/sites/shop.conf"); err != nil {
		t.Fatal("site not restored after a failed removal test")
	}
}

func TestReferencesFindsACertificateLoadedByAnySite(t *testing.T) {
	m, root := testManager(t, &fakeRunner{})
	if err := os.MkdirAll(root+"/sites", 0o755); err != nil {
		t.Fatal(err)
	}
	_ = os.WriteFile(root+"/sites/_panel-public.conf", []byte("ssl_certificate /etc/cloudops/certs/zone-example.com/live/cert.pem;\n"), 0o644)
	if !m.References("/etc/cloudops/certs/zone-example.com") {
		t.Error("the panel's site loads zone-example.com")
	}
	if m.References("/etc/cloudops/certs/zone-example.org") || m.References("/etc/cloudops/certs/zone-example") {
		t.Error("another certificate (or a prefix of the name) is not referenced")
	}
}
