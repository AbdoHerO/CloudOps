//go:build linux

package fsx

import (
	"errors"
	"os"
	"strings"
	"testing"

	"golang.org/x/sys/unix"
)

func TestReadNoFollow(t *testing.T) {
	root := t.TempDir()
	app := root + "/app"
	if err := os.MkdirAll(app+"/logs", 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(root+"/secret", []byte("root-only"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(app+"/logs/deploy.log", []byte("line1\nline2\nline3\n"), 0o640); err != nil {
		t.Fatal(err)
	}

	b, err := ReadNoFollow(app+"/logs/deploy.log", 1<<20)
	if err != nil || string(b) != "line1\nline2\nline3\n" {
		t.Fatalf("%q %v", b, err)
	}
	if b, _ := ReadNoFollow(app+"/logs/deploy.log", 6); string(b) != "line3\n" {
		t.Fatalf("tail: %q", b)
	}

	// The application swaps its log for a symlink to a root-only file.
	_ = os.Remove(app + "/logs/deploy.log")
	if err := os.Symlink(root+"/secret", app+"/logs/deploy.log"); err != nil {
		t.Fatal(err)
	}
	if b, err := ReadNoFollow(app+"/logs/deploy.log", 1<<20); !errors.Is(err, ErrSymlink) || strings.Contains(string(b), "root-only") {
		t.Fatalf("followed a final symlink: %q %v", b, err)
	}

	// ... or the whole directory.
	_ = os.RemoveAll(app + "/logs")
	if err := os.MkdirAll(root+"/elsewhere", 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(root+"/elsewhere/deploy.log", []byte("root-only"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(root+"/elsewhere", app+"/logs"); err != nil {
		t.Fatal(err)
	}
	if _, err := ReadNoFollow(app+"/logs/deploy.log", 1<<20); !errors.Is(err, ErrSymlink) {
		t.Fatalf("followed a directory symlink: %v", err)
	}

	// ... or a FIFO, which must not block the reader.
	if err := os.MkdirAll(app+"/shared", 0o750); err != nil {
		t.Fatal(err)
	}
	if err := unix.Mkfifo(app+"/shared/.env", 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := ReadNoFollow(app+"/shared/.env", 10); err == nil {
		t.Fatal("a FIFO was read")
	}

	if _, err := ReadNoFollow(app+"/missing", 10); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("missing file: %v", err)
	}
	if _, err := ReadNoFollow("relative/path", 10); err == nil {
		t.Fatal("relative path accepted")
	}
	if _, err := ReadNoFollow(app, 10); err == nil {
		t.Fatal("a directory was read")
	}
}
