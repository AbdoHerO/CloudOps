//go:build linux

package ops

import (
	"context"
	"encoding/json"
	"os"
	"os/user"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// systemdRunner plays systemctl (units start "active" when started, "inactive" when stopped),
// nginx and journalctl; it records the systemctl calls.
type systemdRunner struct {
	mu     sync.Mutex
	calls  []string
	active map[string]bool
}

func (r *systemdRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if strings.HasSuffix(c.Path, "journalctl") {
		return system.Result{Stdout: []byte("2026-10-09T18:00:00+0000 always-free-arm node[42]: ▲ Next.js ready on 127.0.0.1:42000\n")}, nil
	}
	if !strings.HasSuffix(c.Path, "systemctl") {
		return system.Result{}, nil
	}
	r.calls = append(r.calls, strings.Join(c.Args, " "))
	if r.active == nil {
		r.active = map[string]bool{}
	}
	switch c.Args[0] {
	case "restart":
		r.active[c.Args[1]] = true
	case "stop":
		r.active[c.Args[1]] = false
	case "show":
		state := "inactive"
		if r.active[c.Args[1]] {
			state = "active"
		}
		return system.Result{Stdout: []byte("ActiveState=" + state + "\nMainPID=7\nMemoryCurrent=1000\nNRestarts=0\nLoadState=loaded\n")}, nil
	}
	return system.Result{}, nil
}

func nextDeps(t *testing.T) (*Deps, *systemdRunner) {
	t.Helper()
	runner := &systemdRunner{}
	d := tlsDeps(t, &fakeIssuer{}, &nginxRunner{testOK: true})
	root := strings.TrimSuffix(d.Config.StateDir, "/state")
	// The agent accepts only lower-case application paths: a lower-case folder for them.
	appsRoot, err := os.MkdirTemp("", "cloudops-apps-")
	must(t, err)
	t.Cleanup(func() { _ = os.RemoveAll(appsRoot) })
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/", appsRoot + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	must(t, err)
	files := fsx.FS{Own: own}
	d.FS, d.Apps.FS, d.Nginx.FS, d.CertStore.FS = files, files, files, files
	d.Config.AppsRoot = appsRoot
	d.Nginx.Runner = runner
	d.Runner = runner
	d.Node = node.Manager{Runner: runner, FS: files, UnitDir: root + "/units", KeepOwner: true, Interval: time.Millisecond,
		Probe: func(context.Context, int, string, string) (int, error) { return 200, nil }}
	d.Deploy = &deploy.Engine{}
	d.Apps.KeepOwner = true
	must(t, os.MkdirAll(root+"/units", 0o755))
	release := "20261009T120000Z"
	a := apps.Application{Slug: "shop", Type: apps.TypeNextJS, PHPVersion: "8.3", Hostnames: []string{"shop.example.com"}, DocumentRoot: ".",
		HealthPath: "/", LinuxUser: currentUser(t), CurrentRelease: &release, Runtime: &apps.Runtime{Port: 42000, MemoryMB: 512, ActiveSlot: "a"},
		Workers: apps.Workers{Queues: []string{}}}
	must(t, os.MkdirAll(d.appDir("shop")+"/releases/"+release, 0o750))
	b, _ := json.Marshal(a)
	must(t, os.WriteFile(d.Config.StateDir+"/apps/shop.json", b, 0o640))
	runner.active = map[string]bool{node.UnitName("shop", "a"): true}
	return d, runner
}

// currentUser is the user running the tests: slot links are made as the website user.
func currentUser(t *testing.T) string {
	t.Helper()
	u, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	return u.Username
}

func callOp(t *testing.T, h Handler, params map[string]any) (map[string]any, *protocol.Error) {
	t.Helper()
	raw, _ := json.Marshal(params)
	res, perr := h(context.Background(), Call{Params: raw})
	if perr != nil {
		return nil, perr
	}
	out := map[string]any{}
	b, _ := json.Marshal(res)
	_ = json.Unmarshal(b, &out)
	return out, nil
}

func TestEachWebsiteTypeAcceptsOnlyItsOwnOptions(t *testing.T) {
	ok := []appCreateParams{
		{Type: "laravel", DocumentRoot: "public"}, {Type: "php", DocumentRoot: "."},
		{Type: "static", DocumentRoot: "dist", SPAFallback: true}, {Type: "static", DocumentRoot: "."},
		{Type: "nextjs", DocumentRoot: ".", MemoryMB: 1024}, {Type: "node", DocumentRoot: ".", MemoryMB: 512},
	}
	for _, p := range ok {
		if perr := checkTypeOptions(p); perr != nil {
			t.Errorf("%+v refused: %v", p, perr)
		}
	}
	bad := []appCreateParams{
		{Type: "php", DocumentRoot: "dist"}, {Type: "laravel", DocumentRoot: "public", SPAFallback: true},
		{Type: "static", DocumentRoot: "../etc"}, {Type: "static", DocumentRoot: ".", MemoryMB: 512},
		{Type: "nextjs", DocumentRoot: ".", MemoryMB: 300}, {Type: "nextjs", DocumentRoot: "out", MemoryMB: 512},
		{Type: "nextjs", DocumentRoot: ".", MemoryMB: 512, Source: apps.SourceUpload}, {Type: "docker", DocumentRoot: "."},
		{Type: "node", DocumentRoot: ".", MemoryMB: 512, Source: apps.SourceUpload}, {Type: "node", DocumentRoot: "dist", MemoryMB: 512},
		{Type: "node", DocumentRoot: ".", MemoryMB: 512, SPAFallback: true},
	}
	for _, p := range bad {
		if perr := checkTypeOptions(p); perr == nil || perr.Code != protocol.CodeInvalidParams {
			t.Errorf("%+v accepted", p)
		}
	}
}

func TestTheRuntimeStatusRestartAndMemoryLimit(t *testing.T) {
	d, runner := nextDeps(t)
	res, perr := callOp(t, d.appRuntimeStatus, map[string]any{"slug": "shop"})
	if perr != nil || res["state"] != "running" || res["active_slot"] != "a" || len(res["slots"].([]any)) != 2 {
		t.Fatalf("status: %v %v", res, perr)
	}

	runner.calls = nil
	res, perr = callOp(t, d.appRuntimeRestart, map[string]any{"slug": "shop"})
	if perr != nil || res["active_slot"] != "b" {
		t.Fatalf("restart: %v %v", res, perr)
	}
	calls := strings.Join(runner.calls, "\n")
	// b starts the same release and is checked before the traffic moves; then a stops
	if !strings.Contains(calls, "restart cloudops-shop-web-b.service") || !strings.Contains(calls, "enable cloudops-shop-web-b.service") ||
		!strings.Contains(calls, "stop cloudops-shop-web-a.service") || strings.Index(calls, "restart cloudops-shop-web-b") > strings.Index(calls, "stop cloudops-shop-web-a") {
		t.Fatalf("restart order:\n%s", calls)
	}
	if l, _ := os.Readlink(d.appDir("shop") + "/slots/b"); l != "../releases/20261009T120000Z" {
		t.Fatalf("slot b runs %q", l)
	}
	site, _ := os.ReadFile(d.Nginx.SitePath("shop"))
	if !strings.Contains(string(site), "proxy_pass http://127.0.0.1:42001;") {
		t.Fatalf("Nginx does not proxy to slot b:\n%s", site)
	}

	// a new memory limit rewrites the units and restarts without downtime (back to slot a)
	if _, perr := callOp(t, d.appUpdate, map[string]any{"slug": "shop", "memory_mb": 1024}); perr != nil {
		t.Fatalf("memory: %v", perr)
	}
	unit, _ := os.ReadFile(strings.TrimSuffix(d.Config.StateDir, "/state") + "/units/cloudops-shop-web-a.service")
	if !strings.Contains(string(unit), "MemoryMax=1024M") {
		t.Fatalf("unit after the change:\n%s", unit)
	}
	if a, _ := d.Apps.Get("shop"); a.Runtime.MemoryMB != 1024 || a.Runtime.ActiveSlot != "a" {
		t.Fatalf("record: %+v", a.Runtime)
	}
	if _, perr := callOp(t, d.appUpdate, map[string]any{"slug": "shop", "memory_mb": 300}); perr == nil {
		t.Fatal("an unknown memory limit was accepted")
	}
	if _, perr := callOp(t, d.appUpdate, map[string]any{"slug": "shop", "spa_fallback": true}); perr == nil {
		t.Fatal("a single-page fallback on a Next.js website was accepted")
	}

	// the runtime log is the journal of both slot units
	res, perr = callOp(t, d.logsRead, map[string]any{"slug": "shop", "source": "runtime", "lines": 10})
	if perr != nil || !strings.Contains(res["lines"].([]any)[0].(string), "Next.js ready") {
		t.Fatalf("runtime log: %v %v", res, perr)
	}
}

func TestSuspendingANextJSWebsiteStopsItsProcessAndResumeStartsItHealthyFirst(t *testing.T) {
	d, runner := nextDeps(t)
	d.SuspendedRoot = strings.TrimSuffix(d.Config.StateDir, "/state") + "/suspended"
	if _, perr := callOp(t, d.appSuspend, map[string]any{"slug": "shop", "confirm": "shop"}); perr != nil {
		t.Fatalf("suspend: %v", perr)
	}
	if runner.active[node.UnitName("shop", "a")] {
		t.Fatal("slot a still runs while the website is suspended")
	}
	if res, _ := callOp(t, d.appRuntimeStatus, map[string]any{"slug": "shop"}); res["state"] != "suspended" {
		t.Fatalf("status while suspended: %v", res)
	}
	if _, perr := callOp(t, d.appRuntimeRestart, map[string]any{"slug": "shop"}); perr == nil {
		t.Fatal("a suspended website was restarted")
	}
	runner.calls = nil
	if _, perr := callOp(t, d.appResume, map[string]any{"slug": "shop"}); perr != nil {
		t.Fatalf("resume: %v", perr)
	}
	if !runner.active[node.UnitName("shop", "a")] || !strings.Contains(strings.Join(runner.calls, "\n"), "restart cloudops-shop-web-a.service") {
		t.Fatalf("resume did not start slot a: %v", runner.calls)
	}
	site, _ := os.ReadFile(d.Nginx.SitePath("shop"))
	if !strings.Contains(string(site), "proxy_pass http://127.0.0.1:42000;") {
		t.Fatalf("after resume:\n%s", site)
	}

	// a process that does not come up healthy keeps the website suspended
	if _, perr := callOp(t, d.appSuspend, map[string]any{"slug": "shop", "confirm": "shop"}); perr != nil {
		t.Fatal(perr)
	}
	d.Node.Probe = func(context.Context, int, string, string) (int, error) { return 500, nil }
	d.Node.Interval = time.Millisecond
	d.RuntimeStartTimeout = 50 * time.Millisecond
	if _, perr := callOp(t, d.appResume, map[string]any{"slug": "shop"}); perr == nil {
		t.Fatal("a website whose process answers 500 was resumed")
	}
	if a, _ := d.Apps.Get("shop"); !a.Suspended {
		t.Fatal("the website is no longer suspended")
	}
}

func TestAStaticWebsitesPublicFolderAndFallbackChangeAtOnce(t *testing.T) {
	d, _ := nextDeps(t)
	release := "20261009T120000Z"
	a := apps.Application{Slug: "spa", Type: apps.TypeStatic, PHPVersion: "8.3", Hostnames: []string{"spa.example.com"}, DocumentRoot: ".",
		HealthPath: "/", LinuxUser: currentUser(t), CurrentRelease: &release, Workers: apps.Workers{Queues: []string{}}}
	b, _ := json.Marshal(a)
	must(t, os.WriteFile(d.Config.StateDir+"/apps/spa.json", b, 0o640))
	if _, perr := callOp(t, d.appUpdate, map[string]any{"slug": "spa", "document_root": "dist", "spa_fallback": true}); perr != nil {
		t.Fatalf("update: %v", perr)
	}
	site, _ := os.ReadFile(d.Nginx.SitePath("spa"))
	if !strings.Contains(string(site), "current/dist;") || !strings.Contains(string(site), "try_files $uri $uri/index.html /index.html;") {
		t.Fatalf("site after the change:\n%s", site)
	}
	if _, perr := callOp(t, d.appUpdate, map[string]any{"slug": "spa", "memory_mb": 512}); perr == nil {
		t.Fatal("a memory limit on a static website was accepted")
	}
	if _, perr := callOp(t, d.appUpdate, map[string]any{"slug": "spa", "document_root": "../x"}); perr == nil {
		t.Fatal("an unknown public folder was accepted")
	}
}
