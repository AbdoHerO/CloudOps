package audit

import (
	"encoding/json"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

func TestMaskReplacesSecretsAndTruncates(t *testing.T) {
	raw := json.RawMessage(`{"slug":"shop","content":"APP_KEY=base64:supersecret","nested":{"content":"x"},"long":"` + strings.Repeat("a", 500) + `"}`)
	m := Mask(raw, []string{"content"})
	b, _ := json.Marshal(m)
	s := string(b)
	if strings.Contains(s, "supersecret") || strings.Contains(s, `"x"`) {
		t.Fatalf("secret leaked: %s", s)
	}
	if m["slug"] != "shop" {
		t.Fatalf("non-secret lost: %v", m)
	}
	if l, _ := m["long"].(string); len(l) > MaxStringLen+4 {
		t.Fatalf("long string not truncated: %d", len(l))
	}
}

func TestWriteRotateAndMode(t *testing.T) {
	dir := t.TempDir()
	p := filepath.Join(dir, "audit.log")
	l, err := Open(p, 300, 2)
	if err != nil {
		t.Fatal(err)
	}
	for i := 0; i < 10; i++ {
		if err := l.Write(Entry{RequestID: "r", Op: "system.prerequisites.read", Outcome: "ok"}); err != nil {
			t.Fatal(err)
		}
	}
	if err := l.Close(); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(p + ".1"); err != nil {
		t.Fatalf("no rotation: %v", err)
	}
	if _, err := os.Stat(p + ".3"); err == nil {
		t.Fatal("kept more files than configured")
	}
	if runtime.GOOS != "windows" {
		fi, _ := os.Stat(p)
		if fi.Mode().Perm() != 0o600 {
			t.Fatalf("mode %v, want 0600", fi.Mode().Perm())
		}
	}
}
