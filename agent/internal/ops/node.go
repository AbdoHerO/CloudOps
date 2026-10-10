package ops

import (
	"context"
	"errors"
	"fmt"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/users"
)

// The Next.js runtime (docs/NODE-RUNTIME.md): two process slots per website, each a systemd unit
// running `next start` as the website user on 127.0.0.1. NodeRuntime is what the deploy engine
// uses to start a slot, route Nginx to it and stop the other; restarts use the same swap.

// startTimeout bounds how long a slot may take to answer its health path after a (re)start.
func (d *Deps) startTimeout() time.Duration {
	if d.RuntimeStartTimeout > 0 {
		return d.RuntimeStartTimeout
	}
	return 90 * time.Second
}

func (d *Deps) nodeApp(a apps.Application) node.App {
	host := ""
	if len(a.Hostnames) > 0 {
		host = a.Hostnames[0]
	}
	rt := apps.Runtime{}
	if a.Runtime != nil {
		rt = *a.Runtime
	}
	kind := node.KindNextJS
	if a.Type == apps.TypeNode {
		kind = node.KindNode
	}
	return node.App{Kind: kind, Slug: a.Slug, Dir: d.appDir(a.Slug), Port: rt.Port, MemoryMB: rt.MemoryMB, Host: host, HealthPath: a.HealthPath}
}

// NodeRuntime implements deploy.Runtime.
type NodeRuntime struct{ D *Deps }

// Start points slot at release, (re)starts it and waits for its health path on its own port.
func (n NodeRuntime) Start(ctx context.Context, a apps.Application, slot, release string) (string, error) {
	d := n.D
	if a.Runtime == nil {
		return "", errors.New("no Node.js runtime configured")
	}
	na := d.nodeApp(a)
	if _, err := d.Node.EnsureUnits(ctx, na); err != nil {
		return "", err
	}
	uid, gid, err := users.IDs(a.LinuxUser)
	if err != nil {
		return "", err
	}
	if err := d.Node.Point(na, slot, release, int(uid), int(gid)); err != nil {
		return "", err
	}
	return d.Node.Start(ctx, na, slot, d.startTimeout())
}

// Route makes Nginx proxy the website to slot ("" = the placeholder page), keeps slot enabled
// and records it as the active slot.
func (n NodeRuntime) Route(ctx context.Context, a apps.Application, slot string) error {
	d := n.D
	cur, err := d.Apps.Get(a.Slug) // the latest record (its certificates, hostnames)
	if err != nil {
		return err
	}
	if cur.Runtime == nil {
		return errors.New("no Node.js runtime configured")
	}
	rt := *cur.Runtime
	rt.ActiveSlot = slot
	cur.Runtime = &rt
	site, err := nginx.RenderSite(d.siteParams(cur))
	if err != nil {
		return err
	}
	if err := d.Nginx.ApplySite(ctx, a.Slug, site); err != nil {
		return err
	}
	if slot != "" {
		if err := d.Node.Enable(ctx, a.Slug, slot); err != nil {
			return err
		}
	}
	return d.Apps.Put(cur)
}

// Stop stops and disables slot.
func (n NodeRuntime) Stop(ctx context.Context, a apps.Application, slot string) error {
	if slot == "" {
		return nil
	}
	return n.D.Node.Stop(ctx, a.Slug, slot)
}

// running reports whether a Next.js website has a live process to restart.
func running(a apps.Application) bool {
	return a.HasRuntime() && a.Runtime != nil && a.Runtime.ActiveSlot != "" && !a.Suspended &&
		a.CurrentRelease != nil && *a.CurrentRelease != PlaceholderRelease
}

// restartRuntime restarts a Next.js website without downtime: the other slot starts the live
// release and is health-checked, then takes the traffic, then the old slot stops.
func (d *Deps) restartRuntime(ctx context.Context, a apps.Application) (string, error) {
	if !running(a) {
		return "not running: nothing to restart", nil
	}
	rt := NodeRuntime{D: d}
	old := a.Runtime.ActiveSlot
	slot := apps.OtherSlot(old)
	detail, err := rt.Start(ctx, a, slot, *a.CurrentRelease)
	if err != nil {
		_ = rt.Stop(context.WithoutCancel(ctx), a, slot)
		return "", err
	}
	if err := rt.Route(ctx, a, slot); err != nil {
		_ = rt.Stop(context.WithoutCancel(ctx), a, slot)
		return "", err
	}
	if err := rt.Stop(ctx, a, old); err != nil {
		return "", fmt.Errorf("slot %s took the traffic, but slot %s did not stop: %w", slot, old, err)
	}
	return detail + "; traffic moved to slot " + slot + ", slot " + old + " stopped", nil
}

func (d *Deps) nextApp(slug string) (apps.Application, *protocol.Error) {
	a, perr := d.getApp(slug)
	if perr != nil {
		return a, perr
	}
	if !a.HasRuntime() || a.Runtime == nil {
		return a, fail(protocol.CodePreconditionFailed, "this website has no Node.js process (it is neither a Next.js website nor a Node.js app)")
	}
	return a, nil
}

// appRuntimeStatus reports a Next.js website's processes.
func (d *Deps) appRuntimeStatus(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.nextApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	slots := []node.Status{}
	for _, s := range node.Slots {
		st := d.Node.Status(ctx, a.Slug, s)
		st.Port = a.Runtime.SlotPort(s)
		slots = append(slots, st)
	}
	state := "not_deployed"
	switch {
	case a.Suspended:
		state = "suspended"
	case a.Runtime.ActiveSlot != "":
		state = "stopped"
		for _, st := range slots {
			if st.Slot == a.Runtime.ActiveSlot && st.State == "active" {
				state = "running"
			}
		}
	}
	return map[string]any{"state": state, "active_slot": a.Runtime.ActiveSlot, "port": a.Runtime.Port,
		"memory_mb": a.Runtime.MemoryMB, "slots": slots}, nil
}

// appRuntimeRestart restarts a Next.js website without downtime (slot swap).
func (d *Deps) appRuntimeRestart(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.nextApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if !running(a) {
		return nil, fail(protocol.CodePreconditionFailed, "the website has no running process to restart (deploy it first, or resume it)")
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	detail, err := d.restartRuntime(ctx, a)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the restart failed; the running process keeps serving: "+err.Error())
	}
	cur, _ := d.Apps.Get(p.Slug)
	active := ""
	if cur.Runtime != nil {
		active = cur.Runtime.ActiveSlot
	}
	return map[string]any{"restarted": true, "active_slot": active, "detail": trimDetail(detail)}, nil
}

func trimDetail(s string) string {
	if len(s) > 280 {
		return s[:280]
	}
	return s
}
