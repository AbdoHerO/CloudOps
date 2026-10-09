package ops

import (
	"context"
	"errors"

	"github.com/AbdoHerO/CloudOps/agent/internal/backup"
	"github.com/AbdoHerO/CloudOps/agent/internal/mysql"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

func backupError(err error) *protocol.Error {
	switch {
	case errors.Is(err, backup.ErrNotFound):
		return fail(protocol.CodeNotFound, "no such backup of this application")
	case errors.Is(err, backup.ErrCorrupt):
		return fail(protocol.CodeOperationFailed, "the backup does not match its checksums; nothing was restored")
	case errors.Is(err, backup.ErrNoDB):
		return fail(protocol.CodePreconditionFailed, "the backup holds a database: create the application's database first (db.create)")
	case errors.Is(err, mysql.ErrDenied):
		return fail(protocol.CodePreconditionFailed, "cloudops_admin is missing or lacks privileges (scripts/setup-mysql.sh)")
	case errors.Is(err, backup.ErrSafety):
		return fail(protocol.CodeOperationFailed, "the safety backup of the current state could not be taken, so nothing was restored")
	}
	return fail(protocol.CodeOperationFailed, "the backup operation failed")
}

func (d *Deps) backupRun(ctx context.Context, call Call) (any, *protocol.Error) {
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
	s, err := d.Backups.Run(ctx, a)
	if err != nil {
		return nil, backupError(err)
	}
	return map[string]any{"backup": s}, nil
}

func (d *Deps) backupList(_ context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	list, err := d.Backups.List(p.Slug)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the backups could not be listed")
	}
	return map[string]any{"backups": list, "destination": d.Backups.DestinationInfo()}, nil
}

// backupRestore replaces the application's database and shared/ with a backup's, then makes the
// live release pick them up. The confirmation repeats the slug.
func (d *Deps) backupRestore(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug     string `json:"slug"`
		BackupID string `json:"backup_id"`
		Confirm  string `json:"confirm"`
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
	r, err := d.Backups.SafeRestore(ctx, a, p.BackupID)
	if err != nil {
		if r.RolledBack {
			_, _ = d.refreshApp(ctx, a)
			return nil, fail(protocol.CodeOperationFailed, "the restore failed half way; the website was put back as it was before (safety backup "+r.Safety+")")
		}
		return nil, backupError(err)
	}
	if _, err := d.refreshApp(ctx, a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the backup was restored but the configuration cache could not be refreshed")
	}
	return map[string]any{"restored": true, "database": r.Database, "files": r.Files, "safety_backup": r.Safety}, nil
}

// backupDelete removes one backup. The confirmation repeats the slug.
func (d *Deps) backupDelete(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug     string `json:"slug"`
		BackupID string `json:"backup_id"`
		Confirm  string `json:"confirm"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if p.Confirm != p.Slug {
		return nil, fail(protocol.CodeInvalidParams, "confirm must repeat the exact slug")
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	if err := d.Backups.Delete(p.Slug, p.BackupID); err != nil {
		return nil, backupError(err)
	}
	return map[string]any{"deleted": true, "backup_id": p.BackupID}, nil
}
