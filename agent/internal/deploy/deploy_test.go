package deploy

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestSecretMaskerMasksSecretValuesOnly(t *testing.T) {
	dir := t.TempDir()
	env := filepath.Join(dir, ".env")
	content := "APP_NAME=shop\nAPP_KEY=base64:c2VjcmV0LWtleS1tYXRlcmlhbC1oZXJl\nDB_PASSWORD=\"hunter2-but-longer\"\nAWS_SECRET_ACCESS_KEY=abcdefgh\nAPP_URL=http://shop.example.com\nSHORT_TOKEN=abc\n# PASSWORD=commented-out-value\n"
	if err := os.WriteFile(env, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	mask := secretMasker(env)
	in := "key base64:c2VjcmV0LWtleS1tYXRlcmlhbC1oZXJl and c2VjcmV0LWtleS1tYXRlcmlhbC1oZXJl, pw hunter2-but-longer, aws abcdefgh, url http://shop.example.com, short abc"
	out := mask(in)
	for _, secret := range []string{"c2VjcmV0LWtleS1tYXRlcmlhbC1oZXJl", "hunter2-but-longer", "abcdefgh"} {
		if strings.Contains(out, secret) {
			t.Errorf("secret %q not masked: %s", secret, out)
		}
	}
	if !strings.Contains(out, "http://shop.example.com") {
		t.Errorf("a non-secret value was masked: %s", out)
	}
	if !strings.Contains(out, "short abc") {
		t.Errorf("values shorter than 6 characters are left alone: %s", out)
	}
}

func TestSecretMaskerWithoutEnvIsIdentity(t *testing.T) {
	if got := secretMasker("/nonexistent/.env")("x"); got != "x" {
		t.Fatalf("got %q", got)
	}
}

func TestHasBuildScript(t *testing.T) {
	dir := t.TempDir()
	p := filepath.Join(dir, "package.json")
	_ = os.WriteFile(p, []byte(`{"scripts":{"build":"vite build","dev":"vite"}}`), 0o644)
	if !hasBuildScript(p) {
		t.Fatal("build script not detected")
	}
	_ = os.WriteFile(p, []byte(`{"scripts":{"dev":"vite"}}`), 0o644)
	if hasBuildScript(p) {
		t.Fatal("absent build script detected")
	}
}

func TestHealthy(t *testing.T) {
	if !healthy("laravel", 200) || healthy("laravel", 302) || healthy("laravel", 500) {
		t.Fatal("laravel: only 200 is healthy")
	}
	if !healthy("php", 200) || !healthy("php", 302) || healthy("php", 404) {
		t.Fatal("php: 2xx and 3xx are healthy")
	}
}

func TestPlaceholderOr(t *testing.T) {
	prev := "20261008T120000Z"
	if PlaceholderOr(&prev) != prev || PlaceholderOr(nil) != "00000000T000000Z" {
		t.Fatal("PlaceholderOr")
	}
}

func TestReleaseIDsAreUnique(t *testing.T) {
	appDir := t.TempDir()
	e := &Engine{}
	first := e.newReleaseID(appDir)
	if err := os.MkdirAll(filepath.Join(appDir, "releases", first), 0o755); err != nil {
		t.Fatal(err)
	}
	second := e.newReleaseID(appDir)
	if second == first {
		t.Fatalf("second id %q after %q", second, first)
	}
}

func TestTrimStripsTerminalSequences(t *testing.T) {
	if got := trim("\x1b[37;44m INFO \x1b[39;49m Discovering \x1b[90m.\x1b[39m done", 100); got != "INFO  Discovering . done" {
		t.Fatalf("got %q", got)
	}
	if got := trim("abcdef", 3); got != "abc..." {
		t.Fatalf("got %q", got)
	}
}

func TestLock(t *testing.T) {
	e := &Engine{}
	if !e.TryLock("shop") || e.TryLock("shop") || !e.Busy("shop") {
		t.Fatal("lock not exclusive")
	}
	e.Unlock("shop")
	if e.Busy("shop") || !e.TryLock("shop") {
		t.Fatal("unlock failed")
	}
}
