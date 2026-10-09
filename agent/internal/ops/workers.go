package ops

import (
	"context"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/workers"
)

func (d *Deps) workerApp(a apps.Application) workers.App {
	return workers.App{Slug: a.Slug, PHPVersion: a.PHPVersion, Dir: d.appDir(a.Slug)}
}

// deployedLaravel: workers and the scheduler run artisan from current, which the placeholder
// release does not have.
func deployedLaravel(a apps.Application) *protocol.Error {
	if a.Type != "laravel" {
		return fail(protocol.CodePreconditionFailed, "queue workers and the scheduler are for Laravel applications")
	}
	if a.CurrentRelease == nil || *a.CurrentRelease == PlaceholderRelease {
		return fail(protocol.CodePreconditionFailed, "deploy the application first")
	}
	return nil
}

func (d *Deps) workerApply(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug   string   `json:"slug"`
		Count  int      `json:"count"`
		Queues []string `json:"queues"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if p.Count > 0 {
		if perr := suspendedRefusal(a); perr != nil {
			return nil, perr
		}
		if perr := deployedLaravel(a); perr != nil {
			return nil, perr
		}
		if perr := d.checkWorkerCapacity(p.Slug, p.Count); perr != nil {
			return nil, perr
		}
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	queues := p.Queues
	if len(queues) == 0 {
		queues = []string{"default"}
	}
	active, err := d.Workers.Apply(ctx, d.workerApp(a), p.Count, queues)
	if err != nil {
		if perr := refusal(err); perr != nil {
			return nil, perr
		}
		return nil, fail(protocol.CodeOperationFailed, "the worker units could not be applied")
	}
	a.Workers = apps.Workers{Count: p.Count, Queues: queues}
	if p.Count == 0 {
		a.Workers.Queues = []string{}
	}
	if err := d.Apps.Put(a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the workers run but the application record could not be updated")
	}
	return map[string]any{"count": p.Count, "active": active}, nil
}

func (d *Deps) workerRestart(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	n, err := d.Workers.Restart(ctx, a.Slug, a.Workers.Count)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the workers could not be restarted")
	}
	return map[string]any{"restarted": n}, nil
}

func (d *Deps) workerStatus(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	return map[string]any{
		"workers":   d.Workers.Status(ctx, a.Slug, a.Workers.Count),
		"scheduler": d.Workers.SchedulerEnabled(a.Slug),
	}, nil
}

func (d *Deps) schedulerApply(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug    string `json:"slug"`
		Enabled bool   `json:"enabled"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if p.Enabled {
		if perr := suspendedRefusal(a); perr != nil {
			return nil, perr
		}
		if perr := deployedLaravel(a); perr != nil {
			return nil, perr
		}
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	if err := d.Workers.Scheduler(d.workerApp(a), p.Enabled); err != nil {
		if perr := refusal(err); perr != nil {
			return nil, perr
		}
		return nil, fail(protocol.CodeOperationFailed, "the scheduler entry could not be written")
	}
	a.Scheduler = p.Enabled
	if err := d.Apps.Put(a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the scheduler changed but the application record could not be updated")
	}
	return map[string]any{"enabled": p.Enabled}, nil
}
