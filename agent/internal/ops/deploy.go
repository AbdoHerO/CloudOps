package ops

import (
	"bufio"
	"context"
	"errors"
	"os"
	"regexp"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/users"
)

var releaseIDRe = regexp.MustCompile(`^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)

func (d *Deps) getApp(slug string) (apps.Application, *protocol.Error) {
	a, err := d.Apps.Get(slug)
	if errors.Is(err, apps.ErrNotFound) {
		return a, fail(protocol.CodeNotFound, "no CloudOps application with this slug")
	}
	if err != nil {
		return a, fail(protocol.CodeOperationFailed, "the application record could not be read")
	}
	return a, nil
}

func deployError(err error) *protocol.Error {
	switch {
	case errors.Is(err, deploy.ErrBusy):
		return fail(protocol.CodeBusy, "another deployment or change of this application is running")
	case errors.Is(err, apps.ErrNotFound):
		return fail(protocol.CodeNotFound, "no CloudOps application with this slug")
	case errors.Is(err, deploy.ErrNoTarget):
		return fail(protocol.CodePreconditionFailed, "no retained release to revert to")
	case errors.Is(err, deploy.ErrAlreadyLive):
		return fail(protocol.CodeConflict, "that release is already live")
	case errors.Is(err, deploy.ErrLowDisk):
		return fail(protocol.CodePreconditionFailed, "less free disk space than the deployment floor; nothing was changed")
	}
	return fail(protocol.CodeOperationFailed, "the deployment could not start")
}

func (d *Deps) deployRun(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug        string `json:"slug"`
		Ref         string `json:"ref"`
		Migrate     bool   `json:"migrate"`
		BuildAssets *bool  `json:"build_assets"`
		Trigger     string `json:"trigger"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if p.Ref != "" && (!refRe.MatchString(p.Ref) || strings.Contains(p.Ref, "..")) {
		return nil, fail(protocol.CodeInvalidParams, "invalid ref")
	}
	if a, err := d.Apps.Get(p.Slug); err == nil && a.Suspended {
		return nil, suspendedRefusal(a)
	}
	build := p.BuildAssets == nil || *p.BuildAssets
	rec, err := d.Deploy.Deploy(ctx, p.Slug, deploy.Options{Ref: p.Ref, Migrate: p.Migrate, BuildAssets: build, Trigger: p.Trigger})
	if err != nil {
		return nil, deployError(err)
	}
	d.writeManifest()
	return map[string]any{"deployment": rec}, nil
}

func (d *Deps) deployRevert(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug    string `json:"slug"`
		Release string `json:"release"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if p.Release != "" && !releaseIDRe.MatchString(p.Release) {
		return nil, fail(protocol.CodeInvalidParams, "invalid release id")
	}
	if a, err := d.Apps.Get(p.Slug); err == nil && a.Suspended {
		return nil, suspendedRefusal(a)
	}
	rec, err := d.Deploy.Revert(ctx, p.Slug, p.Release)
	if err != nil {
		return nil, deployError(err)
	}
	d.writeManifest()
	return map[string]any{"deployment": rec}, nil
}

func (d *Deps) deployList(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug  string `json:"slug"`
		Limit int    `json:"limit"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	if p.Limit == 0 {
		p.Limit = 20
	}
	recs, err := d.Deploy.Records(p.Slug, p.Limit)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "deployment records could not be read")
	}
	var current any
	if c := d.Deploy.Current(p.Slug); c != "" && c != PlaceholderRelease {
		current = c
	}
	releases := []string{}
	for _, r := range d.Deploy.Releases(p.Slug) {
		if r != PlaceholderRelease {
			releases = append(releases, r)
		}
	}
	return map[string]any{"current_release": current, "releases": releases, "deployments": recs}, nil
}

func (d *Deps) deployRead(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug         string `json:"slug"`
		DeploymentID string `json:"deployment_id"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	rec, err := d.Deploy.Record(p.Slug, p.DeploymentID)
	if err != nil {
		return nil, fail(protocol.CodeNotFound, "no such deployment")
	}
	return map[string]any{"deployment": rec, "log": tailFile(d.Deploy.LogPath(p.Slug, p.DeploymentID), 400)}, nil
}

// appEnvWrite replaces shared/.env (0600, the application user) and refreshes the live release's
// cached configuration. The content is a secret parameter: it is masked in the audit log.
func (d *Deps) appEnvWrite(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug           string `json:"slug"`
		Content        string `json:"content"`
		PreserveMasked bool   `json:"preserve_masked"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if strings.ContainsRune(p.Content, 0) {
		return nil, fail(protocol.CodeInvalidParams, "content contains a NUL byte")
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if !d.Deploy.TryLock(p.Slug) {
		return nil, fail(protocol.CodeBusy, "a deployment of this application is running")
	}
	defer d.Deploy.Unlock(p.Slug)
	content := p.Content
	if p.PreserveMasked {
		// The panel edits the masked .env of app.env.read: every KEY=*** keeps its current value.
		current, _, err := d.readEnv(p.Slug)
		if err != nil {
			return nil, fail(protocol.CodeOperationFailed, "shared/.env could not be read safely")
		}
		if content, err = unmaskEnv(content, current); err != nil {
			return nil, fail(protocol.CodeInvalidParams, err.Error())
		}
	}
	if content != "" && !strings.HasSuffix(content, "\n") {
		content += "\n"
	}
	refreshed, perr := d.writeEnv(ctx, a, content)
	if perr != nil {
		return nil, perr
	}
	return map[string]any{"bytes": len(content), "refreshed": refreshed}, nil
}

// writeEnv replaces shared/.env (0600, the application user) and, for a deployed Laravel
// application, refreshes the configuration cache and restarts its workers so the new values
// take effect without a deployment. The caller holds the application's deployment lock.
func (d *Deps) writeEnv(ctx context.Context, a apps.Application, content string) (bool, *protocol.Error) {
	uid, gid, err := users.IDs(a.LinuxUser)
	if err != nil {
		return false, fail(protocol.CodeOperationFailed, "the application user could not be resolved")
	}
	if err := d.FS.WriteFileAtomic(d.appDir(a.Slug)+"/shared/.env", []byte(content), 0o600, int(uid), int(gid)); err != nil {
		if perr := refusal(err); perr != nil {
			return false, perr
		}
		return false, fail(protocol.CodeOperationFailed, "shared/.env could not be written")
	}
	refreshed, err := d.refreshApp(ctx, a)
	if err != nil {
		return false, fail(protocol.CodeOperationFailed, "shared/.env was written but the configuration cache could not be refreshed")
	}
	return refreshed, nil
}

// refreshApp makes a deployed Laravel application pick up a changed shared/: it rebuilds the
// configuration cache of the live release and restarts the queue workers.
func (d *Deps) refreshApp(ctx context.Context, a apps.Application) (bool, error) {
	if a.Type == apps.TypeNextJS {
		// The live slot as recorded now: a caller's copy may predate an earlier restart.
		if cur, err := d.Apps.Get(a.Slug); err == nil {
			a = cur
		}
		if !running(a) {
			return false, nil
		}
		_, err := d.restartRuntime(ctx, a)
		return err == nil, err
	}
	if a.Type != "laravel" || a.CurrentRelease == nil || *a.CurrentRelease == PlaceholderRelease {
		return false, nil
	}
	current := d.appDir(a.Slug) + "/current"
	if _, err := d.Deploy.AsApp(ctx, a, current, 5*time.Minute, "/usr/bin/php"+a.PHPVersion, "artisan", "optimize", "--no-interaction"); err != nil {
		return false, err
	}
	if d.Deploy.RestartWorkers != nil && a.Workers.Count > 0 {
		_ = d.Deploy.RestartWorkers(ctx, a)
	}
	return true, nil
}

// readEnv returns shared/.env, read without following symlinks (the application owns shared/),
// or "" when there is none yet.
func (d *Deps) readEnv(slug string) (string, bool, error) {
	b, err := fsx.ReadNoFollow(d.appDir(slug)+"/shared/.env", 1<<20)
	if errors.Is(err, os.ErrNotExist) {
		return "", false, nil
	}
	if err != nil {
		return "", false, err
	}
	return string(b), true, nil
}

func (d *Deps) appDeployKeyRead(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	uid, gid, err := users.IDs(a.LinuxUser)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application user could not be resolved")
	}
	key, err := d.readDeployKey(ctx, d.appDir(p.Slug), uid, gid)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the deploy key could not be read")
	}
	return key, nil
}

var shaLineRe = regexp.MustCompile(`^([0-9a-f]{40})\s+refs/heads/(.+)$`)

func (d *Deps) appGitCheck(ctx context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if a.Repository == nil {
		return nil, fail(protocol.CodePreconditionFailed, "this website is deployed from its uploaded files, not from a Git repository")
	}
	out, err := d.Deploy.AsApp(ctx, a, d.appDir(p.Slug), 45*time.Second, "/usr/bin/git",
		"-c", "protocol.allow=never", "-c", "protocol.https.allow=always", "-c", "protocol.ssh.allow=always",
		"ls-remote", "--heads", "--", a.Repository.URL, a.Repository.Branch)
	result := map[string]any{"reachable": false, "ref": a.Repository.Branch, "commit": nil, "detail": ""}
	if err != nil {
		result["detail"] = "the repository is not reachable with this application's deploy key"
		return result, nil
	}
	s := bufio.NewScanner(strings.NewReader(out))
	for s.Scan() {
		if m := shaLineRe.FindStringSubmatch(strings.TrimSpace(s.Text())); m != nil && m[2] == a.Repository.Branch {
			result["reachable"], result["commit"], result["detail"] = true, m[1], "branch found"
			return result, nil
		}
	}
	result["reachable"], result["detail"] = true, "repository reachable, branch not found"
	return result, nil
}
