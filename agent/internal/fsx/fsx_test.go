//go:build linux

package fsx

import (
	"os"
	"path/filepath"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
)

// testFS owns <tmp>/owned/ and denies <tmp>/denied/.
func testFS(t *testing.T) (FS, string) {
	t.Helper()
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/owned/"}
	o.Denied.PathPrefixes = []string{root + "/denied/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	for _, d := range []string{"owned", "denied"} {
		if err := os.MkdirAll(filepath.Join(root, d), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	return FS{Own: own}, root
}

func TestAtomicWriteInOwnedTree(t *testing.T) {
	f, root := testFS(t)
	p := root + "/owned/app/conf"
	if err := f.MkdirAll(root+"/owned/app", 0o750, NoChange, NoChange); err != nil {
		t.Fatal(err)
	}
	if err := f.WriteFileAtomic(p, []byte("a"), 0o640, NoChange, NoChange); err != nil {
		t.Fatal(err)
	}
	if err := f.WriteFileAtomic(p, []byte("b"), 0o640, NoChange, NoChange); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(p)
	fi, _ := os.Stat(p)
	if string(b) != "b" || fi.Mode().Perm() != 0o640 {
		t.Fatalf("content %q mode %v", b, fi.Mode().Perm())
	}
	leftovers, _ := filepath.Glob(root + "/owned/app/.conf.tmp-*")
	if len(leftovers) != 0 {
		t.Fatalf("temporary files left: %v", leftovers)
	}
}

func TestWritesOutsideOwnershipAreRefused(t *testing.T) {
	f, root := testFS(t)
	for _, p := range []string{root + "/denied/x", root + "/elsewhere", "/etc/passwd", root + "/owned/../denied/x"} {
		if err := f.WriteFileAtomic(p, []byte("x"), 0o600, NoChange, NoChange); err == nil {
			t.Errorf("%s: write allowed", p)
		}
	}
}

// A symlink planted inside the owned tree must not redirect a write outside it.
func TestSymlinkEscapeIsRefused(t *testing.T) {
	f, root := testFS(t)
	if err := os.Symlink(root+"/denied", root+"/owned/escape"); err != nil {
		t.Fatal(err)
	}
	if err := f.WriteFileAtomic(root+"/owned/escape/x", []byte("x"), 0o600, NoChange, NoChange); err == nil || !ownership.IsRefusal(err) {
		t.Fatalf("write through symlinked directory: %v", err)
	}
	if _, err := os.Stat(root + "/denied/x"); err == nil {
		t.Fatal("file was written outside the owned tree")
	}
	// A symlink as the final component is never followed either.
	if err := os.WriteFile(root+"/denied/target", []byte("orig"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(root+"/denied/target", root+"/owned/link"); err != nil {
		t.Fatal(err)
	}
	if err := f.WriteFileAtomic(root+"/owned/link", []byte("x"), 0o600, NoChange, NoChange); err == nil {
		t.Fatal("write through a final symlink allowed")
	}
	if b, _ := os.ReadFile(root + "/denied/target"); string(b) != "orig" {
		t.Fatal("symlink target was modified")
	}
}

func TestRemoveAllOnSymlinkRemovesOnlyTheLink(t *testing.T) {
	f, root := testFS(t)
	if err := os.WriteFile(root+"/denied/keep", []byte("keep"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(root+"/denied", root+"/owned/dirlink"); err != nil {
		t.Fatal(err)
	}
	if err := f.RemoveAll(root + "/owned/dirlink"); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(root + "/denied/keep"); err != nil {
		t.Fatal("RemoveAll followed the symlink")
	}
}

func TestSymlinkAtomic(t *testing.T) {
	f, root := testFS(t)
	for _, d := range []string{"releases/a", "releases/b"} {
		if err := os.MkdirAll(root+"/owned/app/"+d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	link := root + "/owned/app/current"
	for _, target := range []string{"releases/a", "releases/b"} {
		if err := f.SymlinkAtomic(target, link, NoChange, NoChange); err != nil {
			t.Fatal(err)
		}
		if got, _ := os.Readlink(link); got != target {
			t.Fatalf("current -> %s, want %s", got, target)
		}
	}
	if err := f.SymlinkAtomic("../../denied", link, NoChange, NoChange); err == nil {
		t.Fatal("symlink pointing outside the owned tree allowed")
	}
	if err := f.SymlinkAtomic("/etc", link, NoChange, NoChange); err == nil {
		t.Fatal("absolute symlink target allowed")
	}
}
