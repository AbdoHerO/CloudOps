package ops

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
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

// backupRestore replaces the application's database, shared/ and (upload websites) source/ with
// a backup's, then makes the live release pick them up. The live database settings in .env are
// kept: the database user and its password are not part of a backup, so a backup taken before a
// password change (or of a website made again on a new server) must not bring back a password
// that no longer works. The restored website must then pass its health check; if it does not,
// the safety backup taken first is put back. The confirmation repeats the slug.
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
	live, _, _ := d.readEnv(a.Slug)
	keep := liveDBSettings(live, a)
	r, err := d.Backups.SafeRestore(ctx, a, p.BackupID)
	if err != nil {
		if r.RolledBack {
			d.keepDBSettings(ctx, a, keep)
			_, _ = d.refreshApp(ctx, a)
			return nil, fail(protocol.CodeOperationFailed, "the restore failed half way; the website was put back as it was before (safety backup "+r.Safety+")")
		}
		return nil, backupError(err)
	}
	d.keepDBSettings(ctx, a, keep)
	if _, err := d.refreshApp(ctx, a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the backup was restored but the configuration cache could not be refreshed")
	}
	health := "no live release yet: not checked"
	if a.CurrentRelease != nil && *a.CurrentRelease != PlaceholderRelease && !a.Suspended {
		h, herr := d.Deploy.Healthy(ctx, a)
		if herr != nil {
			if _, _, _, back := d.Backups.Restore(ctx, a, r.Safety); back != nil {
				return nil, fail(protocol.CodeOperationFailed, "the restored website did not pass its health check ("+herr.Error()+"), and putting the safety backup "+r.Safety+" back failed too")
			}
			d.keepDBSettings(ctx, a, keep)
			_, _ = d.refreshApp(ctx, a)
			return nil, fail(protocol.CodeOperationFailed, "the restored website did not pass its health check ("+herr.Error()+"); it was put back as it was before (safety backup "+r.Safety+")")
		}
		health = h
	}
	return map[string]any{"restored": true, "database": r.Database, "files": r.Files, "source": r.Source, "safety_backup": r.Safety, "health": health}, nil
}

// liveDBSettings are the database lines of the live .env, kept across a restore.
func liveDBSettings(env string, a apps.Application) [][2]string {
	if a.Database == nil {
		return nil
	}
	want := map[string]bool{}
	for _, kv := range dbEnv("", "") {
		want[kv[0]] = true
	}
	var out [][2]string
	for _, line := range strings.Split(env, "\n") {
		m := envKeyRe.FindStringSubmatch(line)
		if m != nil && want[m[1]] {
			out = append(out, [2]string{m[1], strings.TrimSuffix(line[len(m[0]):], "\r")})
		}
	}
	return out
}

// keepDBSettings writes the live database lines back into the restored .env.
func (d *Deps) keepDBSettings(ctx context.Context, a apps.Application, keep [][2]string) {
	if len(keep) == 0 {
		return
	}
	env, exists, err := d.readEnv(a.Slug)
	if err != nil || !exists {
		return
	}
	_, _ = d.writeEnv(ctx, a, setEnv(env, keep))
}

// backupKeptList lists the backups kept on the server for websites that no longer exist (an
// application deleted with its backups kept): they belong to no website, so only this operation
// and backup.kept.delete reach them.
func (d *Deps) backupKeptList(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct{}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	entries, err := os.ReadDir(d.Backups.Root)
	if errors.Is(err, os.ErrNotExist) {
		return map[string]any{"websites": []any{}}, nil
	}
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the backups could not be listed")
	}
	out := []map[string]any{}
	for _, en := range entries {
		slug := en.Name()
		if !en.IsDir() || !apps.SlugRe.MatchString(slug) || d.Apps.Exists(slug) {
			continue
		}
		list, err := d.Backups.List(slug)
		if err != nil || len(list) == 0 {
			continue
		}
		var size int64
		for _, b := range list {
			size += b.SizeBytes
		}
		out = append(out, map[string]any{"slug": slug, "backups": list, "size_bytes": size})
	}
	return map[string]any{"websites": out}, nil
}

// backupKeptDelete deletes kept backups of a website that no longer exists: one backup, or all of
// them (the website's folder goes with the last one). The confirmation repeats the slug. A slug
// that belongs to an application is refused: its backups are managed with backup.delete.
func (d *Deps) backupKeptDelete(_ context.Context, call Call) (any, *protocol.Error) {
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
	if !apps.SlugRe.MatchString(p.Slug) {
		return nil, fail(protocol.CodeInvalidParams, "invalid slug")
	}
	if d.Apps.Exists(p.Slug) {
		return nil, fail(protocol.CodePreconditionFailed, "this website exists: manage its backups on its own page")
	}
	if !d.appMu.TryLock() {
		return nil, fail(protocol.CodeBusy, "another application change is in progress")
	}
	defer d.appMu.Unlock()
	list, err := d.Backups.List(p.Slug)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the backups could not be listed")
	}
	deleted := []string{}
	for _, b := range list {
		if p.BackupID != "" && b.ID != p.BackupID {
			continue
		}
		if err := d.Backups.Delete(p.Slug, b.ID); err != nil {
			return nil, backupError(err)
		}
		deleted = append(deleted, b.ID)
	}
	if p.BackupID != "" && len(deleted) == 0 {
		return nil, fail(protocol.CodeNotFound, "no such backup")
	}
	if left, err := d.Backups.List(p.Slug); err == nil && len(left) == 0 {
		_ = d.FS.RemoveAll(filepath.ToSlash(filepath.Join(d.Backups.Root, p.Slug)))
	}
	return map[string]any{"deleted": deleted}, nil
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
