package ops

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

const sampleEnv = `APP_NAME=Shop
APP_KEY=base64:c2VjcmV0LWtleS12YWx1ZS1mb3ItdGVzdHMtb25seQ==
# a comment with PASSWORD=inside
DB_PASSWORD="p4ss word"
MAIL_PASSWORD=
STRIPE_SECRET='sk_test_value'
APP_URL=http://shop.example.test
`

func TestMaskEnvHidesEverySecretValue(t *testing.T) {
	masked, keys := maskEnv(sampleEnv)
	for _, secret := range []string{"c2VjcmV0", "p4ss", "sk_test_value"} {
		if strings.Contains(masked, secret) {
			t.Errorf("masked content still contains %q", secret)
		}
	}
	if want := []string{"APP_KEY", "DB_PASSWORD", "STRIPE_SECRET"}; strings.Join(keys, ",") != strings.Join(want, ",") {
		t.Errorf("masked keys = %v, want %v", keys, want)
	}
	for _, kept := range []string{"APP_NAME=Shop", "MAIL_PASSWORD=\n", "APP_URL=http://shop.example.test", "# a comment with PASSWORD=inside"} {
		if !strings.Contains(masked, kept) {
			t.Errorf("masked content lost %q", kept)
		}
	}
}

func TestUnmaskEnvKeepsCurrentValues(t *testing.T) {
	masked, _ := maskEnv(sampleEnv)
	back, err := unmaskEnv(masked, sampleEnv)
	if err != nil || back != sampleEnv {
		t.Fatalf("round trip changed the .env (err %v):\n%s", err, back)
	}
	edited := strings.Replace(masked, "APP_NAME=Shop", "APP_NAME=Store", 1)
	edited = strings.Replace(edited, "DB_PASSWORD=***", "DB_PASSWORD=new-one", 1)
	back, err = unmaskEnv(edited, sampleEnv)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(back, "APP_NAME=Store") || !strings.Contains(back, "DB_PASSWORD=new-one") ||
		!strings.Contains(back, "APP_KEY=base64:c2VjcmV0") {
		t.Errorf("edits or kept values are wrong:\n%s", back)
	}
	if _, err := unmaskEnv("NEW_TOKEN=***\n", sampleEnv); err == nil {
		t.Error("a masked key with no current value was accepted")
	}
}

func TestRepeatedKeysKeepTheirOwnValues(t *testing.T) {
	current := "API_SECRET=first\nAPP_NAME=x\nAPI_SECRET=second\n"
	masked, keys := maskEnv(current)
	if len(keys) != 1 || keys[0] != "API_SECRET" {
		t.Errorf("masked keys = %v, want [API_SECRET] once", keys)
	}
	back, err := unmaskEnv(masked, current)
	if err != nil || back != current {
		t.Fatalf("repeated keys changed (err %v): %q", err, back)
	}
	if _, err := unmaskEnv(masked+"API_SECRET=***\n", current); err == nil {
		t.Error("a third API_SECRET=*** with two current values was accepted")
	}
}

func capacityDeps(t *testing.T, records ...apps.Application) *Deps {
	t.Helper()
	dir := t.TempDir()
	for _, a := range records {
		b, err := json.Marshal(a)
		if err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, a.Slug+".json"), b, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	c := config.Defaults()
	c.MaxApplications, c.MaxWorkers = 2, 3
	return &Deps{Config: c, Apps: apps.Registry{Dir: dir}}
}

func TestCapacityLimitsAreEnforced(t *testing.T) {
	d := capacityDeps(t, apps.Application{Slug: "one"})
	if perr := d.checkCapacity(); perr != nil {
		t.Fatalf("one of two applications refused: %v", perr)
	}
	d = capacityDeps(t, apps.Application{Slug: "one", Workers: apps.Workers{Count: 2}}, apps.Application{Slug: "two"})
	if perr := d.checkCapacity(); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Errorf("a third application was not refused: %v", perr)
	}
	if perr := d.checkWorkerCapacity("two", 1); perr != nil {
		t.Errorf("3 of 3 workers refused: %v", perr)
	}
	if perr := d.checkWorkerCapacity("two", 2); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Errorf("4 of 3 workers accepted: %v", perr)
	}
	// An application's own current workers are replaced, not added to.
	if perr := d.checkWorkerCapacity("one", 3); perr != nil {
		t.Errorf("changing one's workers from 2 to 3 refused: %v", perr)
	}
}

func TestDefaultCapacityLimits(t *testing.T) {
	d := &Deps{Config: config.Defaults()}
	if d.maxApplications() != 20 || d.maxWorkers() != 12 {
		t.Errorf("defaults = %d applications, %d workers", d.maxApplications(), d.maxWorkers())
	}
}
