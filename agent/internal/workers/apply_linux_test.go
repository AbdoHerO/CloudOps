//go:build linux

package workers

import (
	"context"
	"os"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// fakeSystemctl records systemctl calls; every unit reports active.
type fakeSystemctl struct{ calls []string }

func (f *fakeSystemctl) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	f.calls = append(f.calls, strings.Join(c.Args, " "))
	if len(c.Args) > 0 && c.Args[0] == "show" {
		return system.Result{Stdout: []byte("active\n")}, nil
	}
	return system.Result{}, nil
}

func testManager(t *testing.T) (Manager, *fakeSystemctl, string) {
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{root + "/denied/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	for _, d := range []string{"/units", "/cron"} {
		if err := os.MkdirAll(root+d, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	f := &fakeSystemctl{}
	return Manager{Runner: f, FS: fsx.FS{Own: own}, UnitDir: root + "/units", CronDir: root + "/cron", KeepOwner: true}, f, root
}

func TestApplyStartsExactlyCountAndStopsTheRest(t *testing.T) {
	m, f, root := testManager(t)
	active, err := m.Apply(context.Background(), shop, 2, []string{"default"})
	if err != nil || active != 2 {
		t.Fatalf("active %d, %v", active, err)
	}
	if _, err := os.Stat(root + "/units/cloudops-shop-worker@.service"); err != nil {
		t.Fatal("template not written")
	}
	joined := strings.Join(f.calls, "\n")
	for _, want := range []string{"daemon-reload", "enable --now cloudops-shop-worker@1.service", "enable --now cloudops-shop-worker@2.service",
		"disable --now cloudops-shop-worker@3.service", "disable --now cloudops-shop-worker@4.service"} {
		if !strings.Contains(joined, want) {
			t.Errorf("missing %q in\n%s", want, joined)
		}
	}

	// Same configuration again: no reload, no restart.
	f.calls = nil
	if _, err := m.Apply(context.Background(), shop, 2, []string{"default"}); err != nil {
		t.Fatal(err)
	}
	if j := strings.Join(f.calls, "\n"); strings.Contains(j, "daemon-reload") || strings.Contains(j, "restart") {
		t.Fatalf("unchanged configuration restarted workers:\n%s", j)
	}

	// Other queues: the running workers are restarted to pick them up.
	f.calls = nil
	if _, err := m.Apply(context.Background(), shop, 2, []string{"high", "default"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(f.calls, "\n"), "restart --no-block cloudops-shop-worker@2.service") {
		t.Fatalf("changed queues did not restart workers: %v", f.calls)
	}

	// Zero: everything stopped and the template removed.
	if active, err := m.Apply(context.Background(), shop, 0, nil); err != nil || active != 0 {
		t.Fatalf("%d %v", active, err)
	}
	if _, err := os.Stat(root + "/units/cloudops-shop-worker@.service"); !os.IsNotExist(err) {
		t.Fatal("template still present")
	}
}

func TestSchedulerEntry(t *testing.T) {
	m, _, root := testManager(t)
	if err := m.Scheduler(shop, true); err != nil || !m.SchedulerEnabled("shop") {
		t.Fatalf("enable: %v", err)
	}
	fi, err := os.Stat(root + "/cron/cloudops-shop")
	if err != nil || fi.Mode().Perm() != 0o644 {
		t.Fatalf("mode %v %v (cron ignores group- or world-writable files)", fi, err)
	}
	if err := m.Scheduler(shop, false); err != nil || m.SchedulerEnabled("shop") {
		t.Fatalf("disable: %v", err)
	}
	if err := m.Scheduler(shop, false); err != nil {
		t.Fatal("disabling twice must be fine")
	}
}
