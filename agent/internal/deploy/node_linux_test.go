//go:build linux

package deploy

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// buildRunner plays git, npm and chmod: a clone writes the fixture's files, npm ci makes
// node_modules, npm run build writes the build output (unless told not to).
type buildRunner struct {
	files      map[string]string
	buildFiles map[string]string // what npm run build writes
	failBuild  bool
	mu         sync.Mutex
	ran        []string
}

func (b *buildRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	b.mu.Lock()
	b.ran = append(b.ran, filepath.Base(c.Path)+" "+strings.Join(c.Args, " "))
	b.mu.Unlock()
	switch {
	case c.Path == Git && containsArg(c.Args, "clone"):
		dest := c.Args[len(c.Args)-1]
		for name, content := range b.files {
			_ = os.MkdirAll(filepath.Dir(dest+"/"+name), 0o755)
			_ = os.WriteFile(dest+"/"+name, []byte(content), 0o644)
		}
	case c.Path == Git && containsArg(c.Args, "rev-parse"):
		return system.Result{Stdout: []byte(strings.Repeat("a", 40) + "\n")}, nil
	case c.Path == Node && containsArg(c.Args, "ci"):
		_ = os.MkdirAll(c.Dir+"/node_modules/next/dist/bin", 0o755)
	case c.Path == Node && containsArg(c.Args, "build"):
		if b.failBuild {
			return system.Result{ExitCode: 1, Stderr: []byte("Error: Build failed because of webpack errors")}, nil
		}
		for name, content := range b.buildFiles {
			_ = os.MkdirAll(filepath.Dir(c.Dir+"/"+name), 0o755)
			_ = os.WriteFile(c.Dir+"/"+name, []byte(content), 0o644)
		}
	}
	return system.Result{}, nil
}

func containsArg(args []string, want string) bool {
	for _, a := range args {
		if a == want {
			return true
		}
	}
	return false
}

// fakeRuntime records what the deploy engine asks of the process slots.
type fakeRuntime struct {
	startErr error
	calls    []string
	active   string
}

func (f *fakeRuntime) Start(_ context.Context, _ apps.Application, slot, release string) (string, error) {
	f.calls = append(f.calls, "start "+slot+" "+release)
	if f.startErr != nil {
		return "", f.startErr
	}
	return "slot " + slot + " healthy", nil
}

func (f *fakeRuntime) Route(_ context.Context, _ apps.Application, slot string) error {
	f.calls = append(f.calls, "route "+slot)
	f.active = slot
	return nil
}

func (f *fakeRuntime) Stop(_ context.Context, _ apps.Application, slot string) error {
	f.calls = append(f.calls, "stop "+slot)
	return nil
}

func nodeEngine(t *testing.T, a apps.Application, r *buildRunner, rt *fakeRuntime, health int) *Engine {
	t.Helper()
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	files := fsx.FS{Own: own}
	appDir := root + "/apps/" + a.Slug
	for _, d := range []string{"releases/00000000T000000Z", "shared/storage", "logs", ".ssh"} {
		if err := os.MkdirAll(appDir+"/"+d, 0o750); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Symlink("releases/00000000T000000Z", appDir+"/current"); err != nil {
		t.Fatal(err)
	}
	reg := apps.Registry{Dir: root + "/state/apps", FS: files, KeepOwner: true}
	if err := reg.Put(a); err != nil {
		t.Fatal(err)
	}
	uid, gid := uint32(os.Getuid()), uint32(os.Getgid())
	return &Engine{Runner: r, FS: files, Apps: reg, AppsRoot: root + "/apps", StateDir: root + "/state", Keep: 5,
		HTTPStatus: func(context.Context, string, string) (int, error) { return health, nil },
		IDs:        func(string) (uint32, uint32, error) { return uid, gid, nil },
		FreeBytes:  func(string) (uint64, error) { return 100 << 30, nil }, Runtime: rt}
}

func stepsOf(rec Record) string {
	var out []string
	for _, s := range rec.Steps {
		out = append(out, s.Name+":"+s.Status)
	}
	return strings.Join(out, " ")
}

func gitApp(slug, typ, docroot string) apps.Application {
	a := apps.Application{Slug: slug, Type: typ, PHPVersion: "8.3", Hostnames: []string{slug + ".example.com"}, DocumentRoot: docroot,
		HealthPath: "/", LinuxUser: "co-" + slug, Repository: &apps.Repository{URL: "git@github.com:example/" + slug + ".git", Branch: "main"}}
	if apps.HasRuntime(typ) {
		a.Runtime = &apps.Runtime{Port: 42000, MemoryMB: 512}
	}
	return a
}

func TestANodeAppRunsItsStartScriptInTheOtherSlotFirst(t *testing.T) {
	files := map[string]string{"package.json": `{"scripts":{"start":"node server.js"},"dependencies":{"mysql2":"^3.11.0"}}`,
		"package-lock.json": "{}", "server.js": "require('http').createServer().listen(process.env.PORT, process.env.HOST)"}
	r := &buildRunner{files: files}
	rt := &fakeRuntime{}
	e := nodeEngine(t, gitApp("books", apps.TypeNode, "."), r, rt, 200)

	first, err := e.Deploy(context.Background(), "books", Options{BuildAssets: true})
	if err != nil || first.Status != StatusSuccessful {
		t.Fatalf("first deployment: %v %s %+v", err, stepsOf(first), first.Error)
	}
	if !strings.Contains(stepsOf(first), "validate:ok link_shared:ok npm_ci:ok npm_build:skipped permissions:ok pre_switch_health:ok switch:ok post_switch_health:ok") {
		t.Fatalf("steps (no build script: the build is skipped): %s", stepsOf(first))
	}
	if strings.Join(rt.calls, ",") != "start a "+first.ID+",route a" {
		t.Fatalf("slots: %v", rt.calls)
	}
	if l, _ := os.Readlink(e.AppsRoot + "/books/releases/" + first.ID + "/.env"); l != "../../shared/.env" {
		t.Fatalf(".env is not linked to shared: %q", l)
	}

	// with a build script, it runs before the start
	files["package.json"] = `{"scripts":{"build":"tsc","start":"node dist/server.js"}}`
	rt.calls = nil
	second, _ := e.Deploy(context.Background(), "books", Options{BuildAssets: true})
	if second.Status != StatusSuccessful || !strings.Contains(stepsOf(second), "npm_build:ok") || strings.Join(rt.calls, ",") != "start b "+second.ID+",route b,stop a" {
		t.Fatalf("second deployment: %s %v", stepsOf(second), rt.calls)
	}

	// without a start script there is nothing to run: refused before anything starts
	files["package.json"] = `{"scripts":{"build":"tsc"}}`
	rt.calls = nil
	bad, _ := e.Deploy(context.Background(), "books", Options{BuildAssets: true})
	if bad.Status != StatusFailed || bad.Error == nil || bad.Error.Step != "validate" || !strings.Contains(bad.Error.Message, `"start" script`) || len(rt.calls) != 0 {
		t.Fatalf("no start script: %s %+v %v", stepsOf(bad), bad.Error, rt.calls)
	}
}

func TestAStaticWebsiteIsBuiltFromGitIntoItsPublicFolder(t *testing.T) {
	r := &buildRunner{
		files:      map[string]string{"package.json": `{"scripts":{"build":"vite build"}}`, "package-lock.json": "{}", "src/main.js": "x"},
		buildFiles: map[string]string{"dist/index.html": "<h1>built</h1>", "dist/assets/app.js": "js"},
	}
	e := nodeEngine(t, gitApp("vite", apps.TypeStatic, "dist"), r, nil, 200)
	rec, err := e.Deploy(context.Background(), "vite", Options{BuildAssets: true})
	if err != nil || rec.Status != StatusSuccessful {
		t.Fatalf("deploy: %v %s %+v", err, stepsOf(rec), rec.Error)
	}
	if !strings.Contains(stepsOf(rec), "npm_ci:ok npm_build:ok check_output:ok permissions:ok pre_switch_health:skipped switch:ok post_switch_health:ok") {
		t.Fatalf("steps: %s", stepsOf(rec))
	}
	live, _ := os.Readlink(e.AppsRoot + "/vite/current")
	if live != "releases/"+rec.ID {
		t.Fatalf("current -> %s", live)
	}
	if _, err := os.Stat(e.AppsRoot + "/vite/releases/" + rec.ID + "/node_modules"); !os.IsNotExist(err) {
		t.Fatal("node_modules (build-time only) was kept")
	}
	if _, err := os.Stat(e.AppsRoot + "/vite/releases/" + rec.ID + "/dist/index.html"); err != nil {
		t.Fatal("the build output is missing")
	}
}

func TestAStaticBuildWithoutItsOutputNeverGoesLive(t *testing.T) {
	r := &buildRunner{files: map[string]string{"package.json": `{"scripts":{"build":"vite build"}}`, "package-lock.json": "{}"},
		buildFiles: map[string]string{"build/index.html": "wrong folder"}}
	e := nodeEngine(t, gitApp("vite", apps.TypeStatic, "dist"), r, nil, 200)
	rec, _ := e.Deploy(context.Background(), "vite", Options{BuildAssets: true})
	if rec.Status != StatusFailed || rec.Error == nil || rec.Error.Step != "check_output" {
		t.Fatalf("a build without dist/index.html: %s %+v", stepsOf(rec), rec.Error)
	}
	if live, _ := os.Readlink(e.AppsRoot + "/vite/current"); live != "releases/00000000T000000Z" {
		t.Fatalf("current moved: %s", live)
	}
	// no build script and no index.html: refused before anything is built
	r2 := &buildRunner{files: map[string]string{"README.md": "nothing to serve"}}
	e2 := nodeEngine(t, gitApp("empty", apps.TypeStatic, "."), r2, nil, 200)
	rec2, _ := e2.Deploy(context.Background(), "empty", Options{BuildAssets: true})
	if rec2.Status != StatusFailed || rec2.Error.Step != "validate" {
		t.Fatalf("nothing to serve: %s", stepsOf(rec2))
	}
}

func nextFiles() map[string]string {
	return map[string]string{"package.json": `{"scripts":{"build":"next build","start":"next start"},"dependencies":{"next":"15.5.0","react":"19.0.0"}}`,
		"package-lock.json": "{}", "app/page.js": "export default function Page() { return 'hi' }"}
}

func TestANextJSWebsiteStartsInTheOtherSlotBeforeItTakesTheTraffic(t *testing.T) {
	r := &buildRunner{files: nextFiles(), buildFiles: map[string]string{".next/BUILD_ID": "x"}}
	rt := &fakeRuntime{}
	e := nodeEngine(t, gitApp("shop", apps.TypeNextJS, "."), r, rt, 200)

	first, err := e.Deploy(context.Background(), "shop", Options{BuildAssets: true})
	if err != nil || first.Status != StatusSuccessful {
		t.Fatalf("first deployment: %v %s %+v", err, stepsOf(first), first.Error)
	}
	if strings.Join(rt.calls, ",") != "start a "+first.ID+",route a" {
		t.Fatalf("first deployment slots: %v", rt.calls)
	}
	if !strings.Contains(stepsOf(first), "npm_ci:ok npm_build:ok permissions:ok pre_switch_health:ok switch:ok post_switch_health:ok stop_previous:skipped") {
		t.Fatalf("steps: %s", stepsOf(first))
	}
	if _, err := os.Stat(e.AppsRoot + "/shop/releases/" + first.ID + "/node_modules"); err != nil {
		t.Fatal("a Next.js release keeps its node_modules (next start needs them)")
	}
	if l, _ := os.Readlink(e.AppsRoot + "/shop/releases/" + first.ID + "/.env"); l != "../../shared/.env" {
		t.Fatalf(".env is not linked to shared: %q", l)
	}
	if fi, err := os.Stat(e.AppsRoot + "/shop/shared/.env"); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("shared/.env made for the panel's editor: %v", err)
	}
	a, _ := e.Apps.Get("shop")
	if a.Runtime.ActiveSlot != "a" || a.CurrentRelease == nil || *a.CurrentRelease != first.ID {
		t.Fatalf("record: %+v %v", a.Runtime, a.CurrentRelease)
	}

	rt.calls = nil
	second, _ := e.Deploy(context.Background(), "shop", Options{BuildAssets: true})
	if second.Status != StatusSuccessful || strings.Join(rt.calls, ",") != "start b "+second.ID+",route b,stop a" {
		t.Fatalf("second deployment: %s %v", stepsOf(second), rt.calls)
	}
	if a, _ := e.Apps.Get("shop"); a.Runtime.ActiveSlot != "b" {
		t.Fatalf("active slot %q", a.Runtime.ActiveSlot)
	}

	// a manual rollback runs the previous release in the other slot first
	rt.calls = nil
	back, err := e.Revert(context.Background(), "shop", first.ID)
	if err != nil || back.Status != StatusSuccessful || strings.Join(rt.calls, ",") != "start a "+first.ID+",route a,stop b" {
		t.Fatalf("revert: %v %s %v", err, stepsOf(back), rt.calls)
	}
	if live, _ := os.Readlink(e.AppsRoot + "/shop/current"); live != "releases/"+first.ID {
		t.Fatalf("current after the rollback: %s", live)
	}
}

func TestANextJSReleaseThatFailsBeforeTheSwitchNeverServes(t *testing.T) {
	r := &buildRunner{files: nextFiles(), buildFiles: map[string]string{".next/BUILD_ID": "x"}}
	rt := &fakeRuntime{}
	e := nodeEngine(t, gitApp("shop", apps.TypeNextJS, "."), r, rt, 200)
	first, _ := e.Deploy(context.Background(), "shop", Options{})
	rt.calls = nil

	rt.startErr = errors.New("slot b did not become healthy within 90s: status 500")
	bad, _ := e.Deploy(context.Background(), "shop", Options{})
	if bad.Status != StatusFailed || bad.Error.Step != "pre_switch_health" || strings.Join(rt.calls, ",") != "start b "+bad.ID+",stop b" {
		t.Fatalf("a release that does not start healthy: %s %v", stepsOf(bad), rt.calls)
	}
	if live, _ := os.Readlink(e.AppsRoot + "/shop/current"); live != "releases/"+first.ID {
		t.Fatalf("current moved: %s", live)
	}
	if _, err := os.Stat(e.AppsRoot + "/shop/releases/" + bad.ID); !os.IsNotExist(err) {
		t.Fatal("the failed release was kept")
	}

	// a failed build: nothing starts at all
	rt.startErr, rt.calls = nil, nil
	r.failBuild = true
	broken, _ := e.Deploy(context.Background(), "shop", Options{})
	if broken.Status != StatusFailed || broken.Error.Step != "npm_build" || len(rt.calls) != 0 {
		t.Fatalf("a failed build: %s %v", stepsOf(broken), rt.calls)
	}

	// no lockfile: refused before npm runs
	r.failBuild = false
	delete(r.files, "package-lock.json")
	nolock, _ := e.Deploy(context.Background(), "shop", Options{})
	if nolock.Status != StatusFailed || nolock.Error.Step != "validate" || !strings.Contains(nolock.Error.Message, "package-lock.json") {
		t.Fatalf("no lockfile: %s %+v", stepsOf(nolock), nolock.Error)
	}
}

func TestANextJSReleaseThatFailsThroughNginxIsRolledBackToTheRunningSlot(t *testing.T) {
	r := &buildRunner{files: nextFiles(), buildFiles: map[string]string{".next/BUILD_ID": "x"}}
	rt := &fakeRuntime{}
	health := 200
	e := nodeEngine(t, gitApp("shop", apps.TypeNextJS, "."), r, rt, 200)
	e.HTTPStatus = func(context.Context, string, string) (int, error) { return health, nil }
	first, _ := e.Deploy(context.Background(), "shop", Options{})
	rt.calls = nil

	health = 500
	bad, _ := e.Deploy(context.Background(), "shop", Options{})
	if bad.Status != StatusRolledBack || strings.Join(rt.calls, ",") != "start b "+bad.ID+",route b,route a,stop b" {
		t.Fatalf("post-switch failure: %s %v", stepsOf(bad), rt.calls)
	}
	if live, _ := os.Readlink(e.AppsRoot + "/shop/current"); live != "releases/"+first.ID {
		t.Fatalf("current after the rollback: %s", live)
	}
	if a, _ := e.Apps.Get("shop"); a.Runtime.ActiveSlot != "a" || *a.CurrentRelease != first.ID {
		t.Fatalf("record after the rollback: %+v", a.Runtime)
	}
}
