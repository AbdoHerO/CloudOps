package ops

import (
	"context"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// Suspending a website takes it offline without deleting anything: every hostname answers 503
// with a neutral "temporarily unavailable" page (its HTTPS kept), its queue workers stop and its
// scheduler entry is removed. Files, database, backups, certificates, settings and the PHP pool
// stay. Deployments, workers and the scheduler are refused while it is suspended; resuming puts
// back the site, the workers and the scheduler as they were. Re-renders of the site (certificate
// renewals, hostname changes) keep it suspended: the state is in the application record.

func suspendedRefusal(a apps.Application) *protocol.Error {
	if a.Suspended {
		return fail(protocol.CodePreconditionFailed, "the website is suspended: resume it first")
	}
	return nil
}

func (d *Deps) appSuspend(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug    string `json:"slug"`
		Confirm string `json:"confirm"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if p.Confirm != p.Slug {
		return nil, fail(protocol.CodeInvalidParams, "confirm must repeat the exact slug")
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	if a.Suspended {
		return map[string]any{"suspended": true, "changed": false, "workers_stopped": true, "scheduler_stopped": true}, nil
	}
	uid, gid := d.stateOwner()
	root := d.SuspendedRoot
	if root == "" {
		root = nginx.SuspendedRoot
	}
	if err := d.FS.MkdirAll(root, 0o755, uid, gid); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the suspended page could not be written")
	}
	if err := d.FS.WriteFileAtomic(root+"/index.html", []byte(nginx.SuspendedPage), 0o644, uid, gid); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the suspended page could not be written")
	}
	next := a
	next.Suspended = true
	site, err := nginx.RenderSite(d.siteParams(next))
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the suspended site could not be rendered")
	}
	if err := d.Nginx.ApplySite(ctx, a.Slug, site); err != nil {
		if perr := refusal(err); perr != nil {
			return nil, perr
		}
		return nil, fail(protocol.CodeOperationFailed, "nginx refused the suspended site; the website still runs as before")
	}
	workersStopped, schedulerStopped := true, true
	if a.Type == apps.TypeNextJS {
		for _, s := range node.Slots {
			if err := d.Node.Stop(ctx, a.Slug, s); err != nil && a.Runtime != nil && a.Runtime.ActiveSlot == s {
				workersStopped = false
			}
		}
	}
	if a.Workers.Count > 0 {
		if _, err := d.Workers.Apply(ctx, d.workerApp(a), 0, []string{"default"}); err != nil {
			workersStopped = false
		}
	}
	if a.Scheduler {
		if err := d.Workers.Scheduler(d.workerApp(a), false); err != nil {
			schedulerStopped = false
		}
	}
	if err := d.Apps.Put(next); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the website answers as suspended but its record could not be updated")
	}
	d.writeManifest()
	return map[string]any{"suspended": true, "changed": true, "workers_stopped": workersStopped, "scheduler_stopped": schedulerStopped}, nil
}

func (d *Deps) appResume(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	if !a.Suspended {
		return map[string]any{"suspended": false, "changed": false, "workers": a.Workers.Count, "scheduler": a.Scheduler}, nil
	}
	next := a
	next.Suspended = false
	if running(next) {
		// The process first, healthy, then the traffic: a failure leaves the website suspended.
		if _, err := d.Node.Start(ctx, d.nodeApp(next), next.Runtime.ActiveSlot, d.startTimeout()); err != nil {
			_ = d.Node.Stop(context.WithoutCancel(ctx), a.Slug, next.Runtime.ActiveSlot)
			return nil, fail(protocol.CodeOperationFailed, "the Next.js process did not start healthy, so the website stays suspended: "+err.Error())
		}
		_ = d.Node.Enable(ctx, a.Slug, next.Runtime.ActiveSlot)
	}
	site, err := nginx.RenderSite(d.siteParams(next))
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the site could not be rendered")
	}
	if err := d.Nginx.ApplySite(ctx, a.Slug, site); err != nil {
		if perr := refusal(err); perr != nil {
			return nil, perr
		}
		return nil, fail(protocol.CodeOperationFailed, "nginx refused the site; the website stays suspended")
	}
	if err := d.Apps.Put(next); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the website answers again but its record could not be updated")
	}
	workers := 0
	if a.Workers.Count > 0 {
		if n, err := d.Workers.Apply(ctx, d.workerApp(next), a.Workers.Count, a.Workers.Queues); err == nil {
			workers = n
		}
	}
	if a.Scheduler {
		_ = d.Workers.Scheduler(d.workerApp(next), true)
	}
	d.writeManifest()
	return map[string]any{"suspended": false, "changed": true, "workers": workers, "scheduler": a.Scheduler}, nil
}
