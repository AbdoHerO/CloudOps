package ops

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/manifest"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/phpfpm"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
	"github.com/AbdoHerO/CloudOps/agent/internal/users"
)

// reservedSlugs name CloudOps' own components.
var reservedSlugs = []string{"agent", "panel", "cloudops"}

// PlaceholderRelease is the release every new application points to until its first deployment.
const PlaceholderRelease = "00000000T000000Z"

// GitHubKnownHosts are GitHub's SSH host keys (api.github.com/meta), pinned so that a deploy
// key never trusts a host on first use. TestGitHubKnownHostsFingerprints checks them against
// GitHub's published fingerprints.
const GitHubKnownHosts = `github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl
github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/++Tpockg=
github.com ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQCj7ndNxQowgcQnjshcLrqPEiiphnt+VTTvDP6mHBL9j1aNUkY4Ue1gvwnGLVlOhGeYrnZaMgRK6+PKCUXaDbC7qtbW8gIkhL7aGCsOr/C56SJMy/BCZfxd1nWzAOxSDPgVsmerOBYfNqltV9/hWCqBywINIR+5dIg6JTJ72pcEpEjcYgXkE2YEFXV1JHnsKgbLWNlhScqb2UmyRkQyytRLtL+38TGxkxCflmO+5Z8CSSNY7GidjMIZ7Q4zMjA2n1nGrlTDkzwDCsw+wqFPGQA179cnfGWOWRVruj16z6XyvxvjJwbz0wQZ75XK5tKSb7FNyeIEs4TT4jk+S4dhPeAUC5y+bDYirYgM4GC7uEnztnZyaVWQ7B381AK4Qdrwt51ZqExKbQpTUNn+EjqoTwvqNj4kqx5QUCI0ThS/YkOxJCXmPUWZbhjpCg56i+2aB6CmK2JGhn57K5mj0MNdBXA4/WnwH6XoPWJzK5Nyu2zB3nAZp+S5hpQs+p1vN1/wsjk=
`

const sshKeygen = "/usr/bin/ssh-keygen"

// placeholderPHP is served until the first deployment. It proves the whole path: Nginx, the
// application's own PHP-FPM pool and its Linux user.
const placeholderPHP = `<?php
// CloudOps placeholder, replaced by the first deployment.
header('Content-Type: text/plain; charset=utf-8');
$user = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : '?';
if (strtok($_SERVER['REQUEST_URI'] ?? '/', '?') === '/up') {
    echo "ok\n";
    return;
}
echo "CloudOps: application %s has not been deployed yet.\n";
echo 'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ") running as {$user}.\n";
`

// placeholderHTML is what a static or Next.js website shows until its first deployment.
const placeholderHTML = `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Not published yet</title></head>
<body><p>CloudOps: website %s has not been published yet.</p></body></html>
`

// checkTypeOptions validates what each type of website accepts.
func checkTypeOptions(p appCreateParams) *protocol.Error {
	switch p.Type {
	case apps.TypeLaravel, apps.TypePHP:
		if p.DocumentRoot != "public" && p.DocumentRoot != "." {
			return fail(protocol.CodeInvalidParams, "a "+p.Type+" website's public folder is public or the top folder")
		}
	case apps.TypeStatic:
		if !slices.Contains(apps.DocumentRoots, p.DocumentRoot) {
			return fail(protocol.CodeInvalidParams, "invalid public folder")
		}
	case apps.TypeNextJS, apps.TypeNode:
		what := map[string]string{apps.TypeNextJS: "a Next.js website", apps.TypeNode: "a Node.js app"}[p.Type]
		if p.Source == apps.SourceUpload {
			return fail(protocol.CodeInvalidParams, what+" deploys from Git")
		}
		if p.DocumentRoot != "." {
			return fail(protocol.CodeInvalidParams, what+" has no public folder to choose")
		}
		if !slices.Contains(node.MemoryChoices, p.MemoryMB) {
			return fail(protocol.CodeInvalidParams, "the memory limit is 256, 512, 1024 or 2048 MB")
		}
	default:
		return fail(protocol.CodeInvalidParams, "unknown website type")
	}
	if p.SPAFallback && p.Type != apps.TypeStatic {
		return fail(protocol.CodeInvalidParams, "the single-page fallback is for static websites")
	}
	if p.MemoryMB != 0 && !apps.HasRuntime(p.Type) {
		return fail(protocol.CodeInvalidParams, "a memory limit is for Next.js websites and Node.js apps")
	}
	return nil
}

// allocatePort picks a free port pair for a new Next.js website.
func (d *Deps) allocatePort() (int, error) {
	list, err := d.Apps.List()
	if err != nil {
		return 0, err
	}
	var used []int
	for _, a := range list {
		if a.Runtime != nil {
			used = append(used, a.Runtime.Port)
		}
	}
	listening := d.PortInUse
	if listening == nil {
		listening = node.Listening
	}
	return node.AllocatePort(used, listening)
}

type appCreateParams struct {
	Slug         string           `json:"slug"`
	Type         string           `json:"type"`
	PHPVersion   string           `json:"php_version"`
	NodeVersion  *string          `json:"node_version"`
	Hostnames    []string         `json:"hostnames"`
	DocumentRoot string           `json:"document_root"`
	HealthPath   string           `json:"health_path"`
	Source       string           `json:"source"`
	Repository   *apps.Repository `json:"repository"`
	// AdoptBackups: backups kept from an earlier website of the same name become this website's.
	AdoptBackups bool `json:"adopt_backups"`
	// SPAFallback (static websites) and MemoryMB (Next.js websites, default 512).
	SPAFallback bool `json:"spa_fallback"`
	MemoryMB    int  `json:"memory_mb"`
}

type slugParams struct {
	Slug    string `json:"slug"`
	Confirm string `json:"confirm"`
}

// PublicKey is a deploy key's public half.
type PublicKey struct {
	PublicKey   string `json:"public_key"`
	Fingerprint string `json:"fingerprint"`
}

func (d *Deps) appDir(slug string) string {
	return filepath.ToSlash(filepath.Join(d.Config.AppsRoot, slug))
}

func fail(code, msg string) *protocol.Error { return protocol.Errorf(code, msg) }

func refusal(err error) *protocol.Error {
	if ownership.IsRefusal(err) {
		return fail(protocol.CodeDeniedResource, err.Error())
	}
	return nil
}

func (d *Deps) appList(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct{}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	return map[string]any{"applications": list}, nil
}

func (d *Deps) appRead(_ context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, err := d.Apps.Get(p.Slug)
	if errors.Is(err, apps.ErrNotFound) {
		return nil, fail(protocol.CodeNotFound, "no CloudOps application with this slug")
	}
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application record could not be read")
	}
	return map[string]any{"application": a}, nil
}

func (d *Deps) hostnamesRead(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct{}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	entries, err := d.Nginx.Hostnames(ctx)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the nginx configuration could not be read")
	}
	if entries == nil {
		entries = []nginx.HostEntry{}
	}
	return map[string]any{"hostnames": entries}, nil
}

// checkHostnames refuses a hostname served by any non-CloudOps configuration (denied_resource)
// or already attached to a CloudOps application (conflict).
func (d *Deps) checkHostnames(ctx context.Context, hostnames []string, self string) *protocol.Error {
	entries, err := d.Nginx.Hostnames(ctx)
	if err != nil {
		return fail(protocol.CodeOperationFailed, "the nginx configuration could not be read")
	}
	for _, h := range hostnames {
		for _, e := range entries {
			if !nginx.Matches(e.Hostname, h) || e.File == d.parkedSite() {
				continue // the parked page gives a managed domain's name up to any application
			}
			if e.Owner == nginx.OwnerCloudOps && self != "" && e.Slug == self {
				continue // the application's own site
			}
			if e.Owner == nginx.OwnerCloudOps && e.Slug == "" {
				return fail(protocol.CodeConflict, "hostname "+h+" is reserved by CloudOps itself (the panel)")
			}
			if e.Owner == nginx.OwnerCloudOps {
				return fail(protocol.CodeConflict, "hostname "+h+" is already attached to CloudOps application "+e.Slug)
			}
			return fail(protocol.CodeDeniedResource, "hostname "+h+" is served by "+e.Owner+" configuration ("+e.File+"); CloudOps never takes it over")
		}
	}
	list, err := d.Apps.List()
	if err != nil {
		return fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	for _, a := range list {
		if a.Slug == self {
			continue
		}
		for _, h := range hostnames {
			if slices.Contains(a.Hostnames, h) {
				return fail(protocol.CodeConflict, "hostname "+h+" is already attached to CloudOps application "+a.Slug)
			}
		}
	}
	return nil
}

var refRe = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9._/-]{0,99}$`)

func (d *Deps) appCreate(ctx context.Context, call Call) (any, *protocol.Error) {
	var p appCreateParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	// Re-validate: the agent never trusts that the caller validated.
	if !apps.SlugRe.MatchString(p.Slug) {
		return nil, fail(protocol.CodeInvalidParams, "invalid slug")
	}
	// A Git website names its repository; an upload website (deployed from the files uploaded to
	// <app>/source) has none.
	switch p.Source {
	case apps.SourceUpload:
		if p.Repository != nil {
			return nil, fail(protocol.CodeInvalidParams, "an upload website has no repository")
		}
	case "", apps.SourceGit:
		p.Source = ""
		if p.Repository == nil || !refRe.MatchString(p.Repository.Branch) || strings.Contains(p.Repository.Branch, "..") {
			return nil, fail(protocol.CodeInvalidParams, "invalid or missing repository branch")
		}
	default:
		return nil, fail(protocol.CodeInvalidParams, "unknown source "+p.Source)
	}
	// cloudops-panel-*.service and cloudops-agent.service are CloudOps' own units: an
	// application's units (cloudops-<slug>-worker@) must never be mistaken for them.
	if slices.Contains(reservedSlugs, p.Slug) {
		return nil, fail(protocol.CodeInvalidParams, "the slug "+p.Slug+" is reserved by CloudOps")
	}
	for _, h := range p.Hostnames {
		if !apps.HostnameRe.MatchString(h) {
			return nil, fail(protocol.CodeInvalidParams, "invalid hostname")
		}
	}
	if !slices.Contains(d.Config.PHPVersions, p.PHPVersion) {
		return nil, fail(protocol.CodeInvalidParams, "PHP "+p.PHPVersion+" is not installed on this server")
	}
	if p.DocumentRoot == "" {
		p.DocumentRoot = map[string]string{"laravel": "public", "php": ".", "static": ".", "nextjs": ".", "node": "."}[p.Type]
	}
	if p.HealthPath == "" {
		p.HealthPath = map[string]string{"laravel": "/up", "php": "/", "static": "/", "nextjs": "/", "node": "/"}[p.Type]
	}
	if apps.HasRuntime(p.Type) && p.MemoryMB == 0 {
		p.MemoryMB = node.DefaultMemoryMB
	}
	if perr := checkTypeOptions(p); perr != nil {
		return nil, perr
	}
	if !d.appMu.TryLock() {
		return nil, fail(protocol.CodeBusy, "another application change is in progress")
	}
	defer d.appMu.Unlock()

	if d.Apps.Exists(p.Slug) {
		return nil, fail(protocol.CodeConflict, "an application with this slug already exists")
	}
	// Backups kept when an earlier website of the same name was deleted would otherwise appear
	// as this website's (and could be restored into it): reusing the name needs adopt_backups.
	if kept, _ := d.Backups.List(p.Slug); len(kept) > 0 && !p.AdoptBackups {
		return nil, fail(protocol.CodeConflict, "backups of an earlier website named "+p.Slug+" are kept on this server: delete them first, or reuse them explicitly (adopt_backups)")
	}
	name := users.NameFor(p.Slug)
	appDir := d.appDir(p.Slug)
	if users.Exists(name) {
		return nil, fail(protocol.CodeDeniedResource, "Linux user or group "+name+" already exists and was not created by CloudOps")
	}
	if _, err := os.Lstat(appDir); err == nil {
		return nil, fail(protocol.CodeDeniedResource, appDir+" already exists and is not a CloudOps application")
	}
	if perr := d.checkCapacity(); perr != nil {
		return nil, perr
	}
	if perr := d.checkHostnames(ctx, p.Hostnames, ""); perr != nil {
		return nil, perr
	}
	var runtime *apps.Runtime
	if apps.HasRuntime(p.Type) {
		port, err := d.allocatePort()
		if err != nil {
			return nil, fail(protocol.CodePreconditionFailed, "no free port pair is left for another Node.js process")
		}
		runtime = &apps.Runtime{Port: port, MemoryMB: p.MemoryMB}
	}

	var undo []func()
	rollback := func(step string, err error) *protocol.Error {
		for i := len(undo) - 1; i >= 0; i-- {
			undo[i]()
		}
		if perr := refusal(err); perr != nil {
			return perr
		}
		if errors.Is(err, nginx.ErrTestFailed) {
			return fail(protocol.CodeOperationFailed, "app.create: "+step+": nginx rejected the configuration; nothing was reloaded and the application was rolled back")
		}
		return fail(protocol.CodeOperationFailed, "app.create: "+step+" failed; the application was rolled back").
			WithDetails(map[string]any{"step": step})
	}
	cleanCtx := context.WithoutCancel(ctx)

	if err := d.Users.Create(ctx, p.Slug, appDir); err != nil {
		return nil, rollback("linux_user", err)
	}
	undo = append(undo, func() { _ = d.Users.Delete(cleanCtx, p.Slug) })
	uid, gid, err := users.IDs(name)
	if err != nil {
		return nil, rollback("linux_user", err)
	}

	if err := d.createLayout(appDir, int(uid), int(gid), p); err != nil {
		return nil, rollback("directories", err)
	}
	undo = append(undo, func() { _ = d.FS.RemoveAll(appDir) })

	key, err := d.createDeployKey(ctx, p.Slug, appDir, uid, gid)
	if err != nil {
		return nil, rollback("deploy_key", err)
	}

	// Laravel: shared/.env with an APP_KEY generated here, once (deployments keep it).
	if p.Type == "laravel" {
		env, err := deploy.InitialEnv(apps.Application{Slug: p.Slug, Hostnames: p.Hostnames}, appDir)
		if err != nil {
			return nil, rollback("environment", err)
		}
		if err := d.FS.WriteFileAtomic(appDir+"/shared/.env", []byte(env), 0o600, int(uid), int(gid)); err != nil {
			return nil, rollback("environment", err)
		}
	}

	// Only Laravel and plain PHP websites have a PHP-FPM pool: nothing of a static or Next.js
	// website is ever executed by PHP.
	if (apps.Application{Type: p.Type}).RunsPHP() {
		pool := phpfpm.Pool{Version: p.PHPVersion, Slug: p.Slug, User: name, AppDir: appDir}
		if err := d.FPM.ApplyPool(ctx, pool); err != nil {
			return nil, rollback("php_fpm_pool", err)
		}
		undo = append(undo, func() { _ = d.FPM.RemovePool(cleanCtx, p.PHPVersion, p.Slug) })
	}

	record := apps.Application{
		Slug: p.Slug, Type: p.Type, PHPVersion: p.PHPVersion, NodeVersion: p.NodeVersion, Hostnames: p.Hostnames,
		DocumentRoot: p.DocumentRoot, HealthPath: p.HealthPath, Source: p.Source, Repository: p.Repository, LinuxUser: name,
		CreatedAt: time.Now().UTC().Format(time.RFC3339), Workers: apps.Workers{Count: 0, Queues: []string{}},
		SPAFallback: p.Type == apps.TypeStatic && p.SPAFallback, Runtime: runtime,
	}
	if runtime != nil {
		// The two process units, stopped and disabled until the first deployment.
		if _, err := d.Node.EnsureUnits(ctx, d.nodeApp(record)); err != nil {
			return nil, rollback("runtime_units", err)
		}
		undo = append(undo, func() { _ = d.Node.Remove(cleanCtx, p.Slug) })
	}
	// Hostnames under a managed domain are HTTPS from the start: the certificate covering them
	// is used, or issued first. One that cannot be issued stays on HTTP (the daily run retries).
	if list, err := d.Apps.List(); err == nil {
		var results []tlsResult
		record.TLS, results = d.coverHostnames(ctx, p.Hostnames, certsInUse(list))
		d.recordTLS(callerName(call), results, false)
	}
	if len(record.TLS) > 0 {
		if err := d.prepareHTTPS(ctx); err != nil {
			return nil, rollback("nginx_site", err)
		}
	}
	site, err := nginx.RenderSite(d.siteParams(record))
	if err != nil {
		return nil, rollback("nginx_site", err)
	}
	if err := d.Nginx.ApplySite(ctx, p.Slug, site); err != nil {
		return nil, rollback("nginx_site", err)
	}
	undo = append(undo, func() { _ = d.Nginx.RemoveSite(cleanCtx, p.Slug) })
	if err := d.writeLogrotate(record); err != nil {
		return nil, rollback("logrotate", err)
	}
	undo = append(undo, func() { _ = d.removeLogrotate(p.Slug) })
	if err := d.Apps.Put(record); err != nil {
		return nil, rollback("registry", err)
	}
	d.writeManifest()
	d.reconcileParked(ctx)
	return map[string]any{"application": record, "deploy_key": key}, nil
}

// createLayout builds /srv/cloudops/apps/<slug>/ owned by the application user.
func (d *Deps) createLayout(appDir string, uid, gid int, p appCreateParams) error {
	dirs := []struct {
		rel  string
		mode os.FileMode
	}{
		{"", 0o750}, {"releases", 0o750}, {"shared", 0o750}, {"shared/storage", 0o750},
		{"shared/storage/app", 0o750}, {"shared/storage/app/public", 0o750}, {"shared/storage/framework", 0o750},
		{"shared/storage/framework/cache", 0o750}, {"shared/storage/framework/cache/data", 0o750},
		{"shared/storage/framework/sessions", 0o750}, {"shared/storage/framework/views", 0o750},
		{"shared/storage/logs", 0o750}, {"logs", 0o750}, {"tmp", 0o700}, {".cache", 0o700}, {".ssh", 0o700},
		{"releases/" + PlaceholderRelease, 0o750},
	}
	for _, dir := range dirs {
		if err := d.FS.MkdirAll(filepath.ToSlash(filepath.Join(appDir, dir.rel)), dir.mode, uid, gid); err != nil {
			return err
		}
	}
	webRoot := filepath.ToSlash(filepath.Join(appDir, "releases", PlaceholderRelease))
	if p.DocumentRoot != "." && !apps.HasRuntime(p.Type) {
		webRoot += "/" + p.DocumentRoot
		if err := d.FS.MkdirAll(webRoot, 0o750, uid, gid); err != nil {
			return err
		}
	}
	if p.Type == apps.TypeStatic || apps.HasRuntime(p.Type) {
		// Nginx serves it as a file: no PHP behind a static or Node.js website.
		if err := d.FS.WriteFileAtomic(webRoot+"/index.html", []byte(fmt.Sprintf(placeholderHTML, p.Slug)), 0o644, uid, gid); err != nil {
			return err
		}
	} else if err := d.FS.WriteFileAtomic(webRoot+"/index.php", []byte(fmt.Sprintf(placeholderPHP, p.Slug)), 0o644, uid, gid); err != nil {
		return err
	}
	if apps.HasRuntime(p.Type) {
		if err := d.FS.MkdirAll(appDir+"/slots", 0o750, uid, gid); err != nil {
			return err
		}
	}
	if err := d.FS.WriteFileAtomic(appDir+"/.ssh/known_hosts", []byte(GitHubKnownHosts), 0o644, uid, gid); err != nil {
		return err
	}
	return d.FS.SymlinkAtomic("releases/"+PlaceholderRelease, appDir+"/current", uid, gid)
}

// createDeployKey generates the application's read-only deploy key as the application user.
func (d *Deps) createDeployKey(ctx context.Context, slug, appDir string, uid, gid uint32) (PublicKey, error) {
	keyPath := appDir + "/.ssh/id_ed25519"
	cred := &system.Credential{UID: uid, GID: gid}
	env := []string{"PATH=/usr/bin:/bin", "HOME=" + appDir, "LC_ALL=C"}
	res, err := d.Runner.Run(ctx, system.Cmd{Path: sshKeygen, Args: []string{"-q", "-t", "ed25519", "-N", "", "-C", "cloudops-" + slug, "-f", keyPath},
		Credential: cred, Env: env, Dir: appDir, Timeout: 30 * time.Second})
	if err != nil || res.ExitCode != 0 {
		return PublicKey{}, fmt.Errorf("ssh-keygen failed")
	}
	return d.readDeployKey(ctx, appDir, uid, gid)
}

func (d *Deps) readDeployKey(ctx context.Context, appDir string, uid, gid uint32) (PublicKey, error) {
	pub, err := fsx.ReadNoFollow(appDir+"/.ssh/id_ed25519.pub", 16<<10) // .ssh/ belongs to the application
	if err != nil {
		return PublicKey{}, err
	}
	res, err := d.Runner.Run(ctx, system.Cmd{Path: sshKeygen, Args: []string{"-l", "-E", "sha256", "-f", appDir + "/.ssh/id_ed25519.pub"},
		Credential: &system.Credential{UID: uid, GID: gid}, Env: []string{"PATH=/usr/bin:/bin", "HOME=" + appDir}, Timeout: 10 * time.Second})
	if err != nil || res.ExitCode != 0 {
		return PublicKey{}, fmt.Errorf("ssh-keygen -l failed")
	}
	fields := strings.Fields(string(res.Stdout))
	if len(fields) < 2 {
		return PublicKey{}, fmt.Errorf("unexpected fingerprint output")
	}
	return PublicKey{PublicKey: strings.TrimSpace(string(pub)), Fingerprint: fields[1]}, nil
}

func (d *Deps) appDelete(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug          string `json:"slug"`
		Confirm       string `json:"confirm"`
		DeleteBackups bool   `json:"delete_backups"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if p.Confirm != p.Slug {
		return nil, fail(protocol.CodeInvalidParams, "confirm must repeat the exact slug")
	}
	if !d.appMu.TryLock() {
		return nil, fail(protocol.CodeBusy, "another application change is in progress")
	}
	defer d.appMu.Unlock()
	if d.Deploy != nil {
		if !d.Deploy.TryLock(p.Slug) {
			return nil, fail(protocol.CodeBusy, "a deployment of this application is running")
		}
		defer d.Deploy.Unlock(p.Slug)
	}
	a, err := d.Apps.Get(p.Slug)
	if errors.Is(err, apps.ErrNotFound) {
		return nil, fail(protocol.CodeNotFound, "no CloudOps application with this slug; nothing that CloudOps did not create is ever deleted")
	}
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application record could not be read")
	}
	if a.Database != nil {
		return nil, fail(protocol.CodePreconditionFailed, "the application has a database: delete it first (db.delete)")
	}
	if a.Workers.Count > 0 || a.Scheduler {
		return nil, fail(protocol.CodePreconditionFailed, "the application has workers or a scheduler: remove them first")
	}
	appDir := d.appDir(p.Slug)
	var removed []string
	step := func(name string, err error) *protocol.Error {
		if perr := refusal(err); perr != nil {
			return perr
		}
		return fail(protocol.CodeOperationFailed, "app.delete: "+name+" failed; already removed: "+strings.Join(removed, ", "))
	}
	if err := d.Nginx.RemoveSite(ctx, p.Slug); err != nil {
		return nil, step("nginx_site", err)
	}
	removed = append(removed, d.Nginx.SitePath(p.Slug))
	if a.HasRuntime() {
		if err := d.Node.Remove(ctx, p.Slug); err != nil {
			return nil, step("runtime_units", err)
		}
		removed = append(removed, node.UnitName(p.Slug, "a"), node.UnitName(p.Slug, "b"))
	}
	if err := d.FPM.RemovePool(ctx, a.PHPVersion, p.Slug); err != nil { // nothing to do without one
		return nil, step("php_fpm_pool", err)
	}
	if a.RunsPHP() {
		removed = append(removed, d.FPM.PoolPath(a.PHPVersion, p.Slug))
	}
	if err := d.removeLogrotate(p.Slug); err != nil {
		return nil, step("logrotate", err)
	}
	removed = append(removed, logrotatePath(p.Slug))
	logs, err := d.removeAppLogs(p.Slug)
	removed = append(removed, logs...)
	if err != nil {
		return nil, step("logs", err)
	}
	if err := d.Users.Delete(ctx, p.Slug); err != nil {
		return nil, step("linux_user", err)
	}
	removed = append(removed, "linux user and group "+users.NameFor(p.Slug))
	if err := d.FS.RemoveAll(appDir); err != nil {
		return nil, step("directories", err)
	}
	removed = append(removed, appDir)
	records := d.Config.StateDir + "/deployments/" + p.Slug
	if err := d.FS.RemoveAll(records); err != nil {
		return nil, step("deployment_records", err)
	}
	removed = append(removed, records)
	if p.DeleteBackups {
		backups := d.Config.StateDir + "/backups/" + p.Slug
		if err := d.FS.RemoveAll(backups); err != nil {
			return nil, step("backups", err)
		}
		removed = append(removed, backups)
	}
	if err := d.Apps.Delete(p.Slug); err != nil {
		return nil, step("registry", err)
	}
	removed = append(removed, "registry record")
	// A hostname certificate only this application used goes with it; zone certificates stay.
	for _, r := range d.pruneHostCerts() {
		removed = append(removed, "certificate "+r.Certificate)
	}
	d.writeManifest()
	d.reconcileParked(ctx)
	return map[string]any{"deleted": true, "removed": removed}, nil
}

// RefreshManifest rewrites the manifest from the registry (at start-up and after mutations).
func (d *Deps) RefreshManifest() { d.writeManifest() }

// writeManifest rewrites the manifest from the registry. Failures are not fatal to the operation
// that triggered them; the next operation rewrites it again.
func (d *Deps) writeManifest() {
	list, err := d.Apps.List()
	if err != nil {
		return
	}
	var out []manifest.App
	for _, a := range list {
		status := "created"
		if a.CurrentRelease != nil {
			status = "deployed"
		}
		out = append(out, manifest.App{Slug: a.Slug, Type: a.Type, Hostnames: a.Hostnames, PHPVersion: a.PHPVersion, Status: status})
	}
	_ = manifest.Write(d.FS, d.Config.StateDir, d.Version, d.Config.PHPVersions, out)
}
