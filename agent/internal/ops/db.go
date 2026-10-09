package ops

import (
	"context"
	"errors"
	"regexp"
	"strings"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/mysql"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// mysqlError turns a mysql package error into a secret-free protocol error.
func mysqlError(err error) *protocol.Error {
	switch {
	case errors.Is(err, mysql.ErrExists):
		return fail(protocol.CodeDeniedResource, "a MySQL database or user with this application's name already exists; CloudOps never adopts one it did not create")
	case errors.Is(err, mysql.ErrNotFound):
		return fail(protocol.CodeNotFound, "the application has no database")
	case errors.Is(err, mysql.ErrDenied):
		return fail(protocol.CodePreconditionFailed, "cloudops_admin is missing or lacks privileges (scripts/setup-mysql.sh)")
	}
	return fail(protocol.CodeOperationFailed, "the MySQL operation failed")
}

// dbEnv are the settings db.create and db.rotate write into shared/.env. The application reaches
// MySQL through its socket as its own MySQL user.
func dbEnv(name, password string) [][2]string {
	return [][2]string{
		{"DB_CONNECTION", "mysql"},
		{"DB_HOST", "localhost"},
		{"DB_PORT", "3306"},
		{"DB_SOCKET", mysql.Socket},
		{"DB_DATABASE", name},
		{"DB_USERNAME", name},
		{"DB_PASSWORD", password},
	}
}

var envKeyRe = regexp.MustCompile(`^([A-Z][A-Z0-9_]*)=`)

// setEnv sets keys in a .env file: an existing (uncommented) line is replaced in place, later
// duplicates are dropped, missing keys are appended. Everything else is kept as it was.
func setEnv(content string, kv [][2]string) string {
	want := map[string]string{}
	for _, p := range kv {
		want[p[0]] = p[1]
	}
	done := map[string]bool{}
	var out []string
	for _, line := range strings.Split(strings.TrimRight(content, "\n"), "\n") {
		m := envKeyRe.FindStringSubmatch(line)
		if m == nil {
			out = append(out, line)
			continue
		}
		v, ok := want[m[1]]
		switch {
		case !ok:
			out = append(out, line)
		case !done[m[1]]:
			out = append(out, m[1]+"="+v)
			done[m[1]] = true
		}
	}
	added := false
	for _, p := range kv {
		if !done[p[0]] {
			if !added {
				out = append(out, "# Database (CloudOps db.create)")
				added = true
			}
			out = append(out, p[0]+"="+p[1])
		}
	}
	return strings.TrimLeft(strings.Join(out, "\n"), "\n") + "\n"
}

// lockApp takes the deployment lock of an application (nothing else may change it meanwhile).
func (d *Deps) lockApp(slug string) (func(), *protocol.Error) {
	if d.Deploy == nil || !d.Deploy.TryLock(slug) {
		return nil, fail(protocol.CodeBusy, "a deployment or another change of this application is running")
	}
	return func() { d.Deploy.Unlock(slug) }, nil
}

func (d *Deps) dbCreate(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if a.Database != nil {
		return nil, fail(protocol.CodeConflict, "the application already has a database")
	}
	if a.Type == apps.TypeStatic {
		return nil, fail(protocol.CodePreconditionFailed, "a static website runs no code on the server: it cannot use a database")
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()

	name := apps.DatabaseNameFor(a.Slug)
	password, err := mysql.NewPassword()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "no password could be generated")
	}
	env, exists, err := d.readEnv(a.Slug)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "shared/.env could not be read safely")
	}
	if !exists && a.Type == apps.TypeLaravel {
		// Before the first deployment: the complete first .env, with its one-time APP_KEY.
		if env, err = deploy.InitialEnv(a, d.appDir(a.Slug)); err != nil {
			return nil, fail(protocol.CodeOperationFailed, "no APP_KEY could be generated")
		}
	}
	if err := d.MySQL.Create(ctx, name, password); err != nil {
		return nil, mysqlError(err)
	}
	if _, perr := d.writeEnv(ctx, a, setEnv(env, dbEnv(name, password))); perr != nil {
		_ = d.MySQL.Drop(ctx, name) // nothing half-made is left behind
		return nil, perr
	}
	a.Database = &apps.Database{Name: name, User: name}
	if err := d.Apps.Put(a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the database exists but the application record could not be updated")
	}
	d.writeManifest()
	return map[string]any{"database": name, "user": name, "env_updated": true}, nil
}

// dbRotate gives the application's MySQL user a new password, written to shared/.env only.
func (d *Deps) dbRotate(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if a.Database == nil {
		return nil, fail(protocol.CodeNotFound, "the application has no database")
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	env, exists, err := d.readEnv(a.Slug)
	if err != nil || !exists {
		return nil, fail(protocol.CodeOperationFailed, "shared/.env could not be read safely")
	}
	password, err := mysql.NewPassword()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "no password could be generated")
	}
	if err := d.MySQL.SetPassword(ctx, a.Database.User, password); err != nil {
		return nil, mysqlError(err)
	}
	if _, perr := d.writeEnv(ctx, a, setEnv(env, dbEnv(a.Database.Name, password))); perr != nil {
		return nil, perr
	}
	return map[string]any{"user": a.Database.User, "env_updated": true}, nil
}

func (d *Deps) dbStatus(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	name := apps.DatabaseNameFor(a.Slug)
	st, err := d.MySQL.Inspect(ctx, name)
	if err != nil {
		return nil, mysqlError(err)
	}
	return map[string]any{
		"exists": a.Database != nil && st.DatabaseExists, "database": name, "user": name,
		"tables": st.Tables, "size_bytes": st.SizeBytes,
	}, nil
}

// dbDelete drops the application's database and its MySQL user. The DB_* settings stay in
// shared/.env, without the password.
func (d *Deps) dbDelete(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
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
	if a.Database == nil {
		return nil, fail(protocol.CodeNotFound, "the application has no database")
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	if err := d.MySQL.Drop(ctx, a.Database.Name); err != nil && !errors.Is(err, mysql.ErrNotFound) {
		return nil, mysqlError(err)
	}
	if env, exists, err := d.readEnv(a.Slug); err == nil && exists {
		_, _ = d.writeEnv(ctx, a, setEnv(env, [][2]string{{"DB_PASSWORD", ""}}))
	}
	a.Database = nil
	if err := d.Apps.Put(a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the database was dropped but the application record could not be updated")
	}
	d.writeManifest()
	return map[string]any{"deleted": true}, nil
}
