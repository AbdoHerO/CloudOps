package deploy

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
)

// Runtime switches a Next.js website's traffic between its two process slots (blue-green). The
// agent's ops package implements it: it owns the Nginx site and the systemd units.
type Runtime interface {
	// Start points slot at release, (re)starts it and waits until its health path answers on
	// the slot's own port.
	Start(ctx context.Context, app apps.Application, slot, release string) (string, error)
	// Route makes Nginx send the website's traffic to slot ("" = the placeholder page), keeps
	// slot enabled (it starts after a reboot) and records it as the active slot.
	Route(ctx context.Context, app apps.Application, slot string) error
	// Stop stops and disables slot.
	Stop(ctx context.Context, app apps.Application, slot string) error
}

// packageJSON is what a deployment reads of package.json.
type packageJSON struct {
	Scripts         map[string]string `json:"scripts"`
	Dependencies    map[string]string `json:"dependencies"`
	DevDependencies map[string]string `json:"devDependencies"`
}

func readPackageJSON(path string) (packageJSON, bool) {
	var p packageJSON
	b, err := os.ReadFile(path)
	if err != nil || len(b) > 1<<20 || json.Unmarshal(b, &p) != nil {
		return packageJSON{}, false
	}
	return p, true
}

// executeStatic deploys a static website: its files, optionally built from package.json, are
// served by Nginx from the public folder; nothing runs on the server afterwards.
func (r *run) executeStatic(ctx context.Context, opts Options) {
	r.env = append(r.env, "NEXT_TELEMETRY_DISABLED=1")
	if !r.step("fetch", func() (string, error) { return r.fetch(ctx) }) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("validate", r.validateStatic) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("link_shared", r.linkShared) {
		r.failBeforeSwitch()
		return
	}
	pkg, hasPkg := readPackageJSON(r.release + "/package.json")
	if hasPkg && pkg.Scripts["build"] != "" && opts.BuildAssets {
		if !r.step("npm_ci", func() (string, error) {
			if !fileExists(r.release + "/package-lock.json") {
				return "", errors.New("a package-lock.json is required to build (npm ci installs exactly what it lists)")
			}
			return r.cmd(ctx, 15*time.Minute, Node, NPMCli, "ci", "--no-audit", "--no-fund")
		}) {
			r.failBeforeSwitch()
			return
		}
		if !r.step("npm_build", func() (string, error) { return r.cmd(ctx, 15*time.Minute, Node, NPMCli, "run", "build") }) {
			r.failBeforeSwitch()
			return
		}
		_ = r.e.FS.RemoveAll(r.release + "/node_modules") // build-time only
	} else {
		why := "no build script in package.json"
		if !opts.BuildAssets {
			why = "the build was not requested"
		}
		r.skip("npm_build", why)
	}
	if !r.step("check_output", r.checkOutput) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("permissions", func() (string, error) { return r.permissions(ctx) }) {
		r.failBeforeSwitch()
		return
	}
	r.skip("pre_switch_health", "static website: nothing runs on the server (checked through Nginx after the switch)")
	if !r.step("switch", r.switchCurrent) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("post_switch_health", func() (string, error) { return r.postSwitchHealth(ctx) }) {
		r.revert(ctx)
		return
	}
	rel := r.rec.ID
	r.rec.Release = &rel
	r.rec.Status = StatusSuccessful
	r.app.CurrentRelease = &rel
	_ = r.e.Apps.Put(r.app)
	r.step("cleanup", r.cleanup)
}

// validateStatic: the public folder must hold index.html, or package.json must have a build
// script that produces it (checked after the build by check_output).
func (r *run) validateStatic() (string, error) {
	root := r.release
	if r.app.DocumentRoot != "." {
		root += "/" + r.app.DocumentRoot
	}
	if pkg, ok := readPackageJSON(r.release + "/package.json"); ok && pkg.Scripts["build"] != "" {
		return "package.json builds the website into " + r.app.DocumentRoot + "/", nil
	}
	if fi, err := os.Lstat(root + "/index.html"); err == nil && fi.Mode().IsRegular() {
		return "static website: " + r.app.DocumentRoot + "/index.html", nil
	}
	return "", fmt.Errorf("%s/index.html is missing, and package.json has no build script to produce it", r.app.DocumentRoot)
}

// checkOutput: after the build, the public folder holds index.html.
func (r *run) checkOutput() (string, error) {
	root := r.release
	if r.app.DocumentRoot != "." {
		root += "/" + r.app.DocumentRoot
	}
	fi, err := os.Lstat(root + "/index.html")
	if err != nil || !fi.Mode().IsRegular() {
		return "", fmt.Errorf("the public folder %s/ has no index.html after the build: check the build output folder in the website's settings", r.app.DocumentRoot)
	}
	entries, _ := os.ReadDir(root)
	return fmt.Sprintf("%s/index.html present (%d entries in %s/)", r.app.DocumentRoot, len(entries), r.app.DocumentRoot), nil
}

// validateNext: a Next.js project with a build script and a lockfile.
func (r *run) validateNext() (string, error) {
	pkg, ok := readPackageJSON(r.release + "/package.json")
	if !ok {
		return "", errors.New("package.json is missing or not valid JSON")
	}
	version := pkg.Dependencies["next"]
	if version == "" {
		return "", errors.New(`package.json does not list "next" in its dependencies`)
	}
	if pkg.Scripts["build"] == "" {
		return "", errors.New(`package.json has no "build" script (next build)`)
	}
	if !fileExists(r.release + "/package-lock.json") {
		return "", errors.New("a package-lock.json is required (npm ci installs exactly what it lists)")
	}
	return "Next.js " + version + ", build script: " + pkg.Scripts["build"], nil
}

// validateNodeApp: a Node.js app with a start script (npm start) and a lockfile.
func (r *run) validateNodeApp() (string, error) {
	pkg, ok := readPackageJSON(r.release + "/package.json")
	if !ok {
		return "", errors.New("package.json is missing or not valid JSON")
	}
	if pkg.Scripts["start"] == "" {
		return "", errors.New(`package.json has no "start" script (CloudOps runs npm start)`)
	}
	if !fileExists(r.release + "/package-lock.json") {
		return "", errors.New("a package-lock.json is required (npm ci installs exactly what it lists)")
	}
	detail := "Node.js app, start script: " + pkg.Scripts["start"]
	if pkg.Scripts["build"] != "" {
		detail += "; build script: " + pkg.Scripts["build"]
	}
	return detail, nil
}

// executeNext deploys a Next.js website or a Node.js app: built from Git, then started in the
// inactive process slot and health-checked there, then given the traffic; the previous slot
// stops last. A failure before the switch leaves the live slot serving; after it, traffic goes
// back to the previous slot, still running.
func (r *run) executeNext(ctx context.Context) {
	rt := r.e.Runtime
	if rt == nil || r.app.Runtime == nil {
		r.step("validate", func() (string, error) { return "", errors.New("this website has no Node.js runtime configured") })
		r.rec.Status = StatusFailed
		return
	}
	r.env = append(r.env, "NEXT_TELEMETRY_DISABLED=1")
	if !r.step("fetch", func() (string, error) { return r.fetch(ctx) }) {
		r.failBeforeSwitch()
		return
	}
	nodeApp := r.app.Type == apps.TypeNode
	validate := r.validateNext
	if nodeApp {
		validate = r.validateNodeApp
	}
	if !r.step("validate", validate) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("link_shared", r.linkShared) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("npm_ci", func() (string, error) {
		return r.cmd(ctx, 15*time.Minute, Node, NPMCli, "ci", "--no-audit", "--no-fund")
	}) {
		r.failBeforeSwitch()
		return
	}
	if pkg, _ := readPackageJSON(r.release + "/package.json"); nodeApp && pkg.Scripts["build"] == "" {
		r.skip("npm_build", "no build script in package.json")
	} else if !r.step("npm_build", func() (string, error) { return r.cmd(ctx, 20*time.Minute, Node, NPMCli, "run", "build") }) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("permissions", func() (string, error) {
		// Nginx never reads the release of a Node.js process (it proxies): the release stays
		// private to the website user (builds run with umask 0077).
		if _, err := r.cmd(ctx, time.Minute, Chmod, "u=rwx,g=,o=", "--", r.release); err != nil {
			return "", err
		}
		return "release private to the website user (Nginx proxies to the process)", nil
	}) {
		r.failBeforeSwitch()
		return
	}
	previous := r.app.Runtime.ActiveSlot
	slot := apps.OtherSlot(previous)
	if !r.step("pre_switch_health", func() (string, error) { return rt.Start(ctx, r.app, slot, r.rec.ID) }) {
		_ = rt.Stop(context.WithoutCancel(ctx), r.app, slot)
		r.failBeforeSwitch()
		return
	}
	if !r.step("switch", func() (string, error) {
		if err := rt.Route(ctx, r.app, slot); err != nil {
			return "", err
		}
		r.app.Runtime.ActiveSlot = slot
		detail, err := r.switchCurrent()
		return fmt.Sprintf("Nginx proxies to slot %s (port %d); %s", slot, r.app.Runtime.SlotPort(slot), detail), err
	}) {
		if r.app.Runtime.ActiveSlot == slot { // routed, but current could not move: route back
			_ = rt.Route(context.WithoutCancel(ctx), r.app, previous)
			r.app.Runtime.ActiveSlot = previous
		}
		_ = rt.Stop(context.WithoutCancel(ctx), r.app, slot)
		r.failBeforeSwitch()
		return
	}
	if !r.step("post_switch_health", func() (string, error) { return r.postSwitchHealth(ctx) }) {
		r.revertNext(ctx, previous, slot)
		return
	}
	if previous != "" {
		r.step("stop_previous", func() (string, error) {
			return fmt.Sprintf("slot %s stopped and disabled", previous), rt.Stop(ctx, r.app, previous)
		})
	} else {
		r.skip("stop_previous", "first deployment: no previous process")
	}
	rel := r.rec.ID
	r.rec.Release = &rel
	r.rec.Status = StatusSuccessful
	r.app.CurrentRelease = &rel
	_ = r.e.Apps.Put(r.app)
	r.step("cleanup", r.cleanup)
}

// revertNext gives the traffic back to the previous slot (still running), points current back
// and stops the new slot.
func (r *run) revertNext(ctx context.Context, previous, slot string) {
	rt := r.e.Runtime
	r.rec.Status = StatusRolledBack
	rel := r.rec.ID
	r.rec.Release = &rel
	r.step("revert", func() (string, error) {
		cctx := context.WithoutCancel(ctx)
		if err := rt.Route(cctx, r.app, previous); err != nil {
			return "", err
		}
		r.app.Runtime.ActiveSlot = previous
		target := "releases/" + PlaceholderOr(r.rec.PreviousRelease)
		if err := r.e.FS.SymlinkAtomic(target, r.appDir+"/current", int(r.cred.UID), r.gid); err != nil {
			return "", err
		}
		_ = rt.Stop(cctx, r.app, slot)
		if previous == "" {
			return "back to the placeholder page; current -> " + target, nil
		}
		return fmt.Sprintf("Nginx back on slot %s (still running); current -> %s; slot %s stopped", previous, target, slot), nil
	})
}

// revertNextTo is a manual rollback of a Next.js website to an older release: the release starts
// in the inactive slot, is health-checked, takes the traffic, and the live slot stops.
func (r *run) revertNextTo(ctx context.Context, app apps.Application, target, current string) {
	rt := r.e.Runtime
	r.rec.Release = &target
	if rt == nil || app.Runtime == nil {
		r.step("switch", func() (string, error) { return "", errors.New("this website has no Node.js runtime configured") })
		r.rec.Status = StatusFailed
		return
	}
	previous := app.Runtime.ActiveSlot
	slot := apps.OtherSlot(previous)
	if !r.step("pre_switch_health", func() (string, error) { return rt.Start(ctx, app, slot, target) }) {
		_ = rt.Stop(context.WithoutCancel(ctx), app, slot)
		r.rec.Status = StatusFailed
		return
	}
	ok := r.step("switch", func() (string, error) {
		if err := rt.Route(ctx, app, slot); err != nil {
			return "", err
		}
		app.Runtime.ActiveSlot = slot
		return "Nginx proxies to slot " + slot + "; current -> releases/" + target,
			r.e.FS.SymlinkAtomic("releases/"+target, r.appDir+"/current", int(r.cred.UID), r.gid)
	})
	if ok && r.step("post_switch_health", func() (string, error) { return r.postSwitchHealth(ctx) }) {
		if previous != "" {
			r.step("stop_previous", func() (string, error) { return "slot " + previous + " stopped", rt.Stop(ctx, app, previous) })
		}
		r.rec.Status = StatusSuccessful
		app.CurrentRelease = &target
		_ = r.e.Apps.Put(app)
		return
	}
	r.rec.Status = StatusFailed
	r.step("switch_back", func() (string, error) {
		cctx := context.WithoutCancel(ctx)
		if err := rt.Route(cctx, app, previous); err != nil {
			return "", err
		}
		app.Runtime.ActiveSlot = previous
		_ = rt.Stop(cctx, app, slot)
		return "Nginx back on slot " + previous + "; current -> releases/" + current,
			r.e.FS.SymlinkAtomic("releases/"+current, r.appDir+"/current", int(r.cred.UID), r.gid)
	})
}
