//go:build linux

package ops

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"sync"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
	"github.com/AbdoHerO/CloudOps/agent/internal/workers"
)

// systemRunner accepts every nginx and systemctl call and records the systemctl ones.
type systemRunner struct {
	mu    sync.Mutex
	calls []string
}

func (r *systemRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if strings.HasSuffix(c.Path, "systemctl") {
		r.calls = append(r.calls, strings.Join(c.Args, " "))
	}
	return system.Result{}, nil
}

func suspendDeps(t *testing.T) (*Deps, *systemRunner, string) {
	t.Helper()
	runner := &systemRunner{}
	d := tlsDeps(t, &fakeIssuer{}, &nginxRunner{testOK: true})
	root := strings.TrimSuffix(d.Config.StateDir, "/state")
	d.Nginx.Runner = runner
	d.Workers = workers.Manager{Runner: runner, FS: d.FS, UnitDir: root + "/units", CronDir: root + "/cron", KeepOwner: true}
	d.SuspendedRoot = root + "/suspended"
	d.Deploy = &deploy.Engine{}
	d.Apps.KeepOwner = true
	must(t, os.MkdirAll(root+"/units", 0o755))
	must(t, os.MkdirAll(root+"/cron", 0o755))
	release := "20261009T120000Z"
	a := apps.Application{Slug: "shop", Type: "laravel", PHPVersion: "8.3", Hostnames: []string{"shop.example.com"}, DocumentRoot: "public",
		HealthPath: "/up", LinuxUser: "co-shop", CurrentRelease: &release, Workers: apps.Workers{Count: 2, Queues: []string{"default"}}, Scheduler: true}
	b, _ := json.Marshal(a)
	must(t, os.WriteFile(d.Config.StateDir+"/apps/shop.json", b, 0o640))
	return d, runner, root
}

func TestSuspendTakesAWebsiteOfflineAndResumePutsItBack(t *testing.T) {
	d, runner, root := suspendDeps(t)
	ctx := context.Background()
	call := func(h Handler, params map[string]any) (map[string]any, *protocol.Error) {
		raw, _ := json.Marshal(params)
		res, perr := h(ctx, Call{Params: raw})
		if perr != nil {
			return nil, perr
		}
		out := map[string]any{}
		b, _ := json.Marshal(res)
		_ = json.Unmarshal(b, &out)
		return out, nil
	}

	if _, perr := call(d.appSuspend, map[string]any{"slug": "shop", "confirm": "nope"}); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a wrong confirmation: %v", perr)
	}
	res, perr := call(d.appSuspend, map[string]any{"slug": "shop", "confirm": "shop"})
	if perr != nil || res["changed"] != true || res["workers_stopped"] != true || res["scheduler_stopped"] != true {
		t.Fatalf("suspend: %v %v", res, perr)
	}
	site, _ := os.ReadFile(d.Nginx.SitePath("shop"))
	if !strings.Contains(string(site), "(suspended)") || !strings.Contains(string(site), "return 503;") || strings.Contains(string(site), "fastcgi_pass") {
		t.Fatalf("the suspended site still reaches PHP:\n%s", site)
	}
	if page, err := os.ReadFile(root + "/suspended/index.html"); err != nil || !strings.Contains(string(page), "temporarily unavailable") {
		t.Fatalf("the suspended page: %v", err)
	}
	a, _ := d.Apps.Get("shop")
	if !a.Suspended || a.Workers.Count != 2 || !a.Scheduler {
		t.Fatalf("suspended record (the wanted workers and scheduler are kept for resume): %+v", a)
	}
	if !strings.Contains(strings.Join(runner.calls, "\n"), "disable --now cloudops-shop-worker@1.service") {
		t.Fatalf("the workers were not stopped: %v", runner.calls)
	}

	// deployments, workers and the scheduler wait for resume; a second suspend changes nothing
	if _, perr := call(d.deployRun, map[string]any{"slug": "shop"}); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Fatalf("a deployment of a suspended website: %v", perr)
	}
	if _, perr := call(d.workerApply, map[string]any{"slug": "shop", "count": 1}); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Fatalf("workers for a suspended website: %v", perr)
	}
	if res, perr := call(d.appSuspend, map[string]any{"slug": "shop", "confirm": "shop"}); perr != nil || res["changed"] != false {
		t.Fatalf("suspend again: %v %v", res, perr)
	}

	runner.calls = nil
	res, perr = call(d.appResume, map[string]any{"slug": "shop"})
	if perr != nil || res["changed"] != true || res["scheduler"] != true {
		t.Fatalf("resume: %v %v", res, perr)
	}
	site, _ = os.ReadFile(d.Nginx.SitePath("shop"))
	if strings.Contains(string(site), "return 503;") || !strings.Contains(string(site), "fastcgi_pass") {
		t.Fatalf("the resumed site:\n%s", site)
	}
	if a, _ := d.Apps.Get("shop"); a.Suspended {
		t.Fatal("still recorded as suspended")
	}
	if !strings.Contains(strings.Join(runner.calls, "\n"), "enable --now cloudops-shop-worker@2.service") {
		t.Fatalf("the workers were not started again: %v", runner.calls)
	}
	if res, perr := call(d.appResume, map[string]any{"slug": "shop"}); perr != nil || res["changed"] != false {
		t.Fatalf("resume again: %v %v", res, perr)
	}
}

func TestKeptBackupsOfADeletedWebsiteAreListedDeletedAndNeverAdoptedSilently(t *testing.T) {
	d, _, _ := remoteDeps(t)
	ctx := context.Background()
	call := func(h Handler, params map[string]any) (map[string]any, *protocol.Error) {
		raw, _ := json.Marshal(params)
		res, perr := h(ctx, Call{Params: raw})
		if perr != nil {
			return nil, perr
		}
		out := map[string]any{}
		b, _ := json.Marshal(res)
		_ = json.Unmarshal(b, &out)
		return out, nil
	}
	// while the website exists, its backups are its own
	if res, perr := call(d.backupKeptList, map[string]any{}); perr != nil || len(res["websites"].([]any)) != 0 {
		t.Fatalf("kept list with the website present: %v %v", res, perr)
	}
	if _, perr := call(d.backupKeptDelete, map[string]any{"slug": "shop", "confirm": "shop"}); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Fatalf("deleting an existing website's backups here: %v", perr)
	}

	// the website is deleted, its backups kept
	must(t, os.Remove(d.Config.StateDir+"/apps/shop.json"))
	res, perr := call(d.backupKeptList, map[string]any{})
	if perr != nil || len(res["websites"].([]any)) != 1 {
		t.Fatalf("kept list: %v %v", res, perr)
	}
	w := res["websites"].([]any)[0].(map[string]any)
	if w["slug"] != "shop" || len(w["backups"].([]any)) != 1 || w["size_bytes"].(float64) <= 0 {
		t.Fatalf("kept website: %v", w)
	}

	// a new website may not take the name silently: its owner would see the old backups
	d.Config.PHPVersions = []string{"8.3"}
	if _, perr := call(d.appCreate, map[string]any{"slug": "shop", "type": "php", "php_version": "8.3", "hostnames": []string{"new.example.com"}, "source": "upload"}); perr == nil || perr.Code != protocol.CodeConflict || !strings.Contains(perr.Message, "backups of an earlier website") {
		t.Fatalf("a new website with the name of kept backups: %v", perr)
	}

	if _, perr := call(d.backupKeptDelete, map[string]any{"slug": "shop", "confirm": "nope"}); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a wrong confirmation: %v", perr)
	}
	if _, perr := call(d.backupKeptDelete, map[string]any{"slug": "shop", "backup_id": "20990101T000000Z", "confirm": "shop"}); perr == nil || perr.Code != protocol.CodeNotFound {
		t.Fatalf("an unknown kept backup: %v", perr)
	}
	res, perr = call(d.backupKeptDelete, map[string]any{"slug": "shop", "backup_id": backupID, "confirm": "shop"})
	if perr != nil || len(res["deleted"].([]any)) != 1 {
		t.Fatalf("delete the kept backup: %v %v", res, perr)
	}
	if _, err := os.Stat(d.Backups.Root + "/shop"); !os.IsNotExist(err) {
		t.Fatal("the former website's backup folder is left behind")
	}
	if res, perr := call(d.backupKeptList, map[string]any{}); perr != nil || len(res["websites"].([]any)) != 0 {
		t.Fatalf("kept list afterwards: %v %v", res, perr)
	}
}

func TestARestoreKeepsTheLiveDatabaseSettings(t *testing.T) {
	a := apps.Application{Slug: "shop", Database: &apps.Database{Name: "co_shop", User: "co_shop"}}
	live := "APP_KEY=base64:live\nDB_CONNECTION=mysql\nDB_DATABASE=co_shop\nDB_USERNAME=co_shop\nDB_PASSWORD=rotated-and-working\n"
	keep := liveDBSettings(live, a)
	restored := "APP_KEY=base64:fromthebackup\nDB_CONNECTION=mysql\nDB_DATABASE=co_shop\nDB_USERNAME=co_shop\nDB_PASSWORD=old-from-the-backup\nMAIL_HOST=smtp\n"
	got := setEnv(restored, keep)
	if !strings.Contains(got, "DB_PASSWORD=rotated-and-working") || strings.Contains(got, "old-from-the-backup") {
		t.Fatalf("the restored .env must keep the working database password:\n%s", got)
	}
	if !strings.Contains(got, "APP_KEY=base64:fromthebackup") || !strings.Contains(got, "MAIL_HOST=smtp") {
		t.Fatalf("everything else comes from the backup:\n%s", got)
	}
	if liveDBSettings(live, apps.Application{Slug: "shop"}) != nil {
		t.Fatal("a website without a database keeps nothing")
	}
}
