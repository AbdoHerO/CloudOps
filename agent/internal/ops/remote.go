package ops

import (
	"context"
	"errors"

	"github.com/AbdoHerO/CloudOps/agent/internal/backup"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/remote"
)

// Off-server backups (D-23) in the owner's Cloudflare R2 bucket. The panel keeps the
// configuration (the secret encrypted at rest) and sends it with each call: access_key_id,
// secret_access_key and identity are secret parameters, masked in the audit log, never stored
// here and never returned. Backups are encrypted to the panel's public recipient before they
// leave the server.

// remoteParams are the storage fields, at the top level of each request (so that the secret
// ones are masked in the audit log).
type remoteParams struct {
	remote.Config
}

func remoteFail(err error) *protocol.Error {
	switch {
	case errors.Is(err, remote.ErrConfig):
		return fail(protocol.CodeInvalidParams, err.Error())
	case errors.Is(err, remote.ErrAuth), errors.Is(err, remote.ErrBucket), errors.Is(err, remote.ErrKey):
		return fail(protocol.CodePreconditionFailed, err.Error())
	case errors.Is(err, remote.ErrNotFound), errors.Is(err, backup.ErrNotFound):
		return fail(protocol.CodeNotFound, remote.ErrNotFound.Error())
	case errors.Is(err, remote.ErrExists), errors.Is(err, backup.ErrExists):
		return fail(protocol.CodeConflict, remote.ErrExists.Error())
	case errors.Is(err, remote.ErrIntegrity), errors.Is(err, backup.ErrCorrupt):
		return fail(protocol.CodeOperationFailed, remote.ErrIntegrity.Error())
	case errors.Is(err, remote.ErrAccount):
		return fail(protocol.CodePreconditionFailed, err.Error())
	case errors.Is(err, remote.ErrUnreachable), errors.Is(err, remote.ErrFailed):
		return fail(protocol.CodeOperationFailed, err.Error())
	}
	return fail(protocol.CodeOperationFailed, "the remote backup operation failed")
}

// backupRemoteKey makes the backup encryption key, or checks one typed back (a recovery key) and
// gives its public recipient.
func (d *Deps) backupRemoteKey(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Identity string `json:"identity"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if p.Identity != "" {
		recipient, err := remote.RecipientOf(p.Identity)
		if err != nil {
			return nil, remoteFail(err)
		}
		return map[string]any{"recipient": recipient}, nil
	}
	identity, recipient, err := remote.NewKey()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the key could not be made")
	}
	return map[string]any{"recipient": recipient, "identity": identity}, nil
}

// backupRemoteTest is the connection test; with a recipient and an identity (a new recovery key,
// before the panel switches to it) the test object is also encrypted and decrypted with them.
func (d *Deps) backupRemoteTest(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		remoteParams
		Recipient string `json:"recipient"`
		Identity  string `json:"identity"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	var res remote.TestResult
	var err error
	switch {
	case p.Recipient == "" && p.Identity == "":
		res, err = remote.Test(ctx, p.Config)
	case p.Recipient != "" && p.Identity != "":
		res, err = remote.TestWithKey(ctx, p.Config, p.Recipient, p.Identity)
	default:
		return nil, fail(protocol.CodeInvalidParams, "give both the recipient and the identity, or neither")
	}
	if err != nil {
		return nil, remoteFail(err)
	}
	return res, nil
}

func (d *Deps) backupRemoteUpload(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		remoteParams
		Recipient string `json:"recipient"`
		Slug      string `json:"slug"`
		BackupID  string `json:"backup_id"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	unlock, perr := d.lockApp(p.Slug) // no retention or restore while the backup is read
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	m, dir, err := d.Backups.Local(p.Slug, p.BackupID)
	if err != nil {
		return nil, remoteFail(err)
	}
	tmp := d.Backups.Root + "/.remote-tmp"
	uid, gid := d.stateOwner()
	if err := d.FS.MkdirAll(tmp, 0o700, uid, gid); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the temporary folder could not be made")
	}
	obj, err := remote.Upload(ctx, p.Config, p.Recipient, remote.Source{
		Slug: p.Slug, ID: p.BackupID, Dir: dir, CreatedAt: m.CreatedAt, Label: m.Label, AgentVersion: d.Version,
		Database: m.Database != nil, Files: m.Files != nil,
	}, tmp)
	if err != nil {
		return nil, remoteFail(err)
	}
	return map[string]any{"object": obj}, nil
}

func (d *Deps) backupRemoteList(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		remoteParams
		Slug string `json:"slug"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	objects, usage, err := remote.List(ctx, p.Config, p.Slug)
	if err != nil {
		return nil, remoteFail(err)
	}
	return map[string]any{"objects": objects, "usage": usage}, nil
}

type remoteBackupParams struct {
	remoteParams
	Identity string `json:"identity"`
	Slug     string `json:"slug"`
	BackupID string `json:"backup_id"`
}

// backupRemoteVerify downloads, decrypts and checks a remote backup without writing anything.
func (d *Deps) backupRemoteVerify(ctx context.Context, call Call) (any, *protocol.Error) {
	var p remoteBackupParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	obj, err := remote.Verify(ctx, p.Config, p.Identity, p.Slug, p.BackupID)
	if err != nil {
		return nil, remoteFail(err)
	}
	return map[string]any{"verified": true, "object": obj}, nil
}

// backupRemoteFetch brings a remote backup back as a local one (checked), ready for the usual
// restore, which takes a safety backup first. Nothing live is changed here.
func (d *Deps) backupRemoteFetch(ctx context.Context, call Call) (any, *protocol.Error) {
	var p remoteBackupParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	staged, err := d.Backups.Staging(p.Slug, p.BackupID)
	if err != nil {
		return nil, remoteFail(err)
	}
	if _, err := remote.Fetch(ctx, p.Config, p.Identity, p.Slug, p.BackupID, staged); err != nil {
		return nil, remoteFail(err)
	}
	s, err := d.Backups.Adopt(p.Slug, p.BackupID, staged)
	if err != nil {
		return nil, remoteFail(err)
	}
	return map[string]any{"backup": s}, nil
}

// backupRemoteDelete removes exactly one remote backup (its two objects); the slug is repeated
// as the confirmation.
func (d *Deps) backupRemoteDelete(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		remoteParams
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
	if err := remote.Delete(ctx, p.Config, p.Slug, p.BackupID); err != nil {
		return nil, remoteFail(err)
	}
	return map[string]any{"deleted": true, "backup_id": p.BackupID}, nil
}
