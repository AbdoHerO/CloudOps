// Package deploy is the release-based deployment engine (02-architecture.md section 10).
//
// Every build command (git, Composer, npm, artisan) runs as the application's Linux user in the
// release directory, with a clean environment. A release goes live only after a pre-switch health
// check against its own PHP-FPM pool; a failed post-switch check re-points `current` to the
// previous release without rebuilding it.
package deploy

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"crypto/tls"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/fcgi"
	"github.com/AbdoHerO/CloudOps/agent/internal/files"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Programs.
const (
	PHPPrefix = "/usr/bin/php"
	Composer  = "/usr/local/bin/composer"
	Git       = "/usr/bin/git"
	Node      = "/usr/bin/node"
	NPMCli    = "/usr/lib/node_modules/npm/bin/npm-cli.js"
	Chmod     = "/usr/bin/chmod"
)

// Statuses (contracts: deployment).
const (
	StatusRunning    = "running"
	StatusSuccessful = "successful"
	StatusFailed     = "failed"
	StatusRolledBack = "rolled_back"
)

// Step is one recorded step.
type Step struct {
	Name       string `json:"name"`
	Status     string `json:"status"`
	DurationMS int64  `json:"duration_ms"`
	Detail     string `json:"detail,omitempty"`
}

// StepError says where a deployment failed.
type StepError struct {
	Step    string `json:"step"`
	Message string `json:"message"`
}

// Record is a deployment (contracts: deployment).
type Record struct {
	ID              string     `json:"id"`
	Slug            string     `json:"slug"`
	Status          string     `json:"status"`
	Trigger         string     `json:"trigger"`
	Ref             string     `json:"ref"`
	Commit          *string    `json:"commit"`
	Release         *string    `json:"release"`
	PreviousRelease *string    `json:"previous_release"`
	StartedAt       string     `json:"started_at"`
	FinishedAt      *string    `json:"finished_at"`
	Steps           []Step     `json:"steps"`
	Error           *StepError `json:"error"`
}

// Options of one deployment.
type Options struct {
	Ref         string
	Migrate     bool
	BuildAssets bool
	Trigger     string
}

// Engine deploys applications.
type Engine struct {
	Runner   system.Runner
	FS       fsx.FS
	Apps     apps.Registry
	Socket   func(phpVersion, slug string) string
	AppsRoot string
	StateDir string
	Keep     int
	// HTTPStatus performs the post-switch check through Nginx (replaceable in tests).
	HTTPStatus func(ctx context.Context, hostname, path string) (int, error)
	// RestartWorkers restarts the application's queue workers (nil: none configured).
	RestartWorkers func(ctx context.Context, a apps.Application) error
	// IDs resolves the application user.
	IDs func(name string) (uint32, uint32, error)
	// MinFreeBytes: below this much free space under AppsRoot a deployment is refused
	// (0: DefaultMinFree). FreeBytes measures it (default system.FreeBytes).
	MinFreeBytes uint64
	FreeBytes    func(path string) (uint64, error)
	// FilesHelper is the files helper (files.HelperBinary; tests replace it). An upload
	// website's release is published from its source folder through it.
	FilesHelper string
	// Runtime switches a Next.js website's process slots (nil: Next.js websites cannot deploy).
	Runtime Runtime

	mu     sync.Mutex
	active map[string]bool
}

// DefaultMinFree is the disk-space floor for a deployment (roadmap Phase 11).
const DefaultMinFree = 2 << 30

// ErrLowDisk means there is too little free disk space to build a release.
var ErrLowDisk = errors.New("deploy: not enough free disk space")

// ErrBusy means another deployment or change of the application is running.
var ErrBusy = errors.New("deploy: another deployment of this application is running")

// TryLock reserves slug; Unlock releases it.
func (e *Engine) TryLock(slug string) bool {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.active == nil {
		e.active = map[string]bool{}
	}
	if e.active[slug] {
		return false
	}
	e.active[slug] = true
	return true
}

// Unlock releases slug.
func (e *Engine) Unlock(slug string) {
	e.mu.Lock()
	defer e.mu.Unlock()
	delete(e.active, slug)
}

// Busy reports whether slug is being deployed.
func (e *Engine) Busy(slug string) bool {
	e.mu.Lock()
	defer e.mu.Unlock()
	return e.active[slug]
}

type run struct {
	e       *Engine
	app     apps.Application
	rec     Record
	appDir  string
	release string // absolute release directory
	cred    *system.Credential
	gid     int
	env     []string
	log     bytes.Buffer
	mask    func(string) string
}

// Deploy runs a deployment. Deployment failures are reported in the record, not as an error.
func (e *Engine) Deploy(ctx context.Context, slug string, opts Options) (Record, error) {
	app, err := e.Apps.Get(slug)
	if err != nil {
		return Record{}, err
	}
	if !e.TryLock(slug) {
		return Record{}, ErrBusy
	}
	defer e.Unlock(slug)
	if err := e.checkDisk(); err != nil {
		return Record{}, err
	}

	r, err := e.newRun(app, opts)
	if err != nil {
		return Record{}, err
	}
	r.execute(ctx, opts)
	return r.rec, nil
}

// checkDisk refuses a deployment that could fill the disk the live applications share.
func (e *Engine) checkDisk() error {
	free := e.FreeBytes
	if free == nil {
		free = system.FreeBytes
	}
	floor := e.MinFreeBytes
	if floor == 0 {
		floor = DefaultMinFree
	}
	n, err := free(e.AppsRoot)
	if err != nil {
		return nil // unknown: do not block deployments on a measurement failure
	}
	if n < floor {
		return ErrLowDisk
	}
	return nil
}

func (e *Engine) newRun(app apps.Application, opts Options) (*run, error) {
	uid, gid, err := e.IDs(app.LinuxUser)
	if err != nil {
		return nil, err
	}
	appDir := filepath.ToSlash(filepath.Join(e.AppsRoot, app.Slug))
	ref := opts.Ref
	switch {
	case app.Uploaded():
		ref = "upload"
	case ref == "" && app.Repository != nil:
		ref = app.Repository.Branch
	}
	trigger := opts.Trigger
	if trigger == "" {
		trigger = "api"
	}
	id := e.newReleaseID(appDir)
	now := time.Now().UTC().Format(time.RFC3339)
	r := &run{
		e: e, app: app, appDir: appDir, release: appDir + "/releases/" + id,
		cred: &system.Credential{UID: uid, GID: gid}, gid: int(gid),
		rec: Record{ID: id, Slug: app.Slug, Status: StatusRunning, Trigger: trigger, Ref: ref, StartedAt: now, Steps: []Step{}},
	}
	r.env = []string{
		"PATH=/usr/local/bin:/usr/bin:/bin", "HOME=" + appDir, "LANG=C.UTF-8", "LC_ALL=C.UTF-8", "CI=1", "NO_COLOR=1",
		"COMPOSER_HOME=" + appDir + "/.cache/composer", "COMPOSER_CACHE_DIR=" + appDir + "/.cache/composer/cache",
		"npm_config_cache=" + appDir + "/.cache/npm", "npm_config_update_notifier=false", "npm_config_fund=false",
		"GIT_TERMINAL_PROMPT=0", "GIT_CONFIG_NOSYSTEM=1",
		"GIT_SSH_COMMAND=ssh -i " + appDir + "/.ssh/id_ed25519 -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=" +
			appDir + "/.ssh/known_hosts -o BatchMode=yes -o ConnectTimeout=20",
	}
	r.mask = secretMasker(appDir + "/shared/.env")
	if prev, err := os.Readlink(appDir + "/current"); err == nil {
		p := filepath.Base(prev)
		r.rec.PreviousRelease = &p
	}
	return r, nil
}

func (e *Engine) newReleaseID(appDir string) string {
	base := time.Now().UTC().Format("20060102T150405Z")
	id := base
	for i := 1; i < 1000; i++ {
		if _, err := os.Lstat(appDir + "/releases/" + id); errors.Is(err, os.ErrNotExist) {
			return id
		}
		id = fmt.Sprintf("%s-%d", base, i)
	}
	return id
}

// step runs fn and records it. It returns false when the step failed.
func (r *run) step(name string, fn func() (string, error)) bool {
	start := time.Now()
	r.logf("== %s", name)
	detail, err := fn()
	st := Step{Name: name, Status: "ok", DurationMS: time.Since(start).Milliseconds(), Detail: r.mask(trim(detail, 300))}
	if err != nil {
		st.Status = "failed"
		msg := r.mask(trim(err.Error(), 400))
		st.Detail = msg
		r.rec.Error = &StepError{Step: name, Message: msg}
		r.logf("FAILED: %s", msg)
	}
	r.rec.Steps = append(r.rec.Steps, st)
	r.flushLog()
	return err == nil
}

func (r *run) skip(name, why string) {
	r.rec.Steps = append(r.rec.Steps, Step{Name: name, Status: "skipped", Detail: why})
	r.logf("== %s: skipped (%s)", name, why)
}

func (r *run) execute(ctx context.Context, opts Options) {
	defer r.finish()
	switch r.app.Type {
	case apps.TypeNextJS:
		r.executeNext(ctx)
		return
	case apps.TypeStatic:
		r.executeStatic(ctx, opts)
		return
	}
	laravel := r.app.Type == "laravel"
	php := PHPPrefix + r.app.PHPVersion

	if !r.step("fetch", func() (string, error) { return r.fetch(ctx) }) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("validate", r.validate) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("link_shared", r.linkShared) {
		r.failBeforeSwitch()
		return
	}
	if laravel {
		if !r.step("environment", r.ensureEnv) {
			r.failBeforeSwitch()
			return
		}
	}
	if fileExists(r.release + "/composer.json") {
		if !r.step("composer", func() (string, error) {
			return r.cmd(ctx, 15*time.Minute, php, Composer, "install", "--no-dev", "--optimize-autoloader", "--no-interaction", "--no-progress", "--prefer-dist")
		}) {
			r.failBeforeSwitch()
			return
		}
	} else {
		r.skip("composer", "no composer.json")
	}
	if opts.BuildAssets && fileExists(r.release+"/package-lock.json") {
		if !r.step("npm_ci", func() (string, error) {
			return r.cmd(ctx, 15*time.Minute, Node, NPMCli, "ci", "--no-audit", "--no-fund")
		}) {
			r.failBeforeSwitch()
			return
		}
		if hasBuildScript(r.release + "/package.json") {
			if !r.step("npm_build", func() (string, error) { return r.cmd(ctx, 15*time.Minute, Node, NPMCli, "run", "build") }) {
				r.failBeforeSwitch()
				return
			}
		} else {
			r.skip("npm_build", "no build script")
		}
		_ = r.e.FS.RemoveAll(r.release + "/node_modules") // build-time only
	} else {
		r.skip("npm_ci", "assets not built (no package-lock.json or disabled)")
	}
	if laravel {
		if !r.step("storage_link", func() (string, error) {
			return r.cmd(ctx, 2*time.Minute, php, "artisan", "storage:link", "--no-interaction")
		}) {
			r.failBeforeSwitch()
			return
		}
		if opts.Migrate {
			if !r.step("migrate", func() (string, error) {
				return r.cmd(ctx, 10*time.Minute, php, "artisan", "migrate", "--force", "--no-interaction")
			}) {
				r.failBeforeSwitch()
				return
			}
		} else {
			r.skip("migrate", "migrations not requested")
		}
		if !r.step("optimize", func() (string, error) {
			return r.cmd(ctx, 5*time.Minute, php, "artisan", "optimize", "--no-interaction")
		}) {
			r.failBeforeSwitch()
			return
		}
	}
	if !r.step("permissions", func() (string, error) { return r.permissions(ctx) }) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("pre_switch_health", func() (string, error) { return r.preSwitchHealth(ctx) }) {
		r.failBeforeSwitch()
		return
	}
	if !r.step("switch", r.switchCurrent) {
		r.failBeforeSwitch()
		return
	}
	if r.e.RestartWorkers != nil && r.app.Workers.Count > 0 {
		r.step("workers", func() (string, error) { return "restarted", r.e.RestartWorkers(ctx, r.app) })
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

func (r *run) failBeforeSwitch() {
	r.rec.Status = StatusFailed
	// The release never went live: remove it; the log keeps what happened.
	_ = r.e.FS.RemoveAll(r.release)
	r.logf("release %s removed; current is unchanged", r.rec.ID)
}

func (r *run) revert(ctx context.Context) {
	r.rec.Status = StatusRolledBack
	rel := r.rec.ID
	r.rec.Release = &rel
	r.step("revert", func() (string, error) {
		target := "releases/" + PlaceholderOr(r.rec.PreviousRelease)
		if err := r.e.FS.SymlinkAtomic(target, r.appDir+"/current", int(r.cred.UID), r.gid); err != nil {
			return "", err
		}
		if r.e.RestartWorkers != nil && r.app.Workers.Count > 0 {
			_ = r.e.RestartWorkers(ctx, r.app)
		}
		return "current -> " + target + " (not rebuilt)", nil
	})
}

// PlaceholderOr returns the previous release, or the placeholder release when there is none.
func PlaceholderOr(prev *string) string {
	if prev == nil || *prev == "" {
		return "00000000T000000Z"
	}
	return *prev
}

func (r *run) finish() {
	now := time.Now().UTC().Format(time.RFC3339)
	r.rec.FinishedAt = &now
	r.logf("== result: %s", r.rec.Status)
	r.flushLog()
	_ = r.e.saveRecord(r.rec)
}

func (r *run) fetch(ctx context.Context) (string, error) {
	if r.app.Uploaded() {
		return r.publish(ctx)
	}
	if r.app.Repository == nil {
		return "", errors.New("the application has no Git repository")
	}
	url := r.app.Repository.URL
	if !strings.HasPrefix(url, "https://") && !strings.HasPrefix(url, "git@") {
		return "", errors.New("repository URL must be https:// or git@host:path")
	}
	if _, err := r.cmdIn(ctx, r.appDir+"/releases", 10*time.Minute, Git,
		"-c", "protocol.allow=never", "-c", "protocol.https.allow=always", "-c", "protocol.ssh.allow=always",
		"clone", "--depth", "1", "--single-branch", "--no-tags", "--branch", r.rec.Ref, "--", url, r.release); err != nil {
		return "", err
	}
	out, err := r.cmd(ctx, time.Minute, Git, "rev-parse", "HEAD")
	if err != nil {
		return "", err
	}
	sha := strings.TrimSpace(out)
	if !regexp.MustCompile(`^[0-9a-f]{40}$`).MatchString(sha) {
		return "", errors.New("unexpected commit id")
	}
	r.rec.Commit = &sha
	if err := r.e.FS.RemoveAll(r.release + "/.git"); err != nil {
		return "", err
	}
	return "commit " + sha, nil
}

// publish copies the website's uploaded files (<app>/source) into the new release. The files
// helper does it as the application user, with the File Manager's rules: symlinks, special and
// protected files (.env, keys) are left out; the release then gets the shared .env and storage.
func (r *run) publish(ctx context.Context) (string, error) {
	req, _ := json.Marshal(map[string]any{"op": "publish", "apps_root": r.e.AppsRoot, "slug": r.app.Slug, "area": "source",
		"to": "releases/" + r.rec.ID, "limits": map[string]any{}})
	helper := r.e.FilesHelper
	if helper == "" {
		helper = files.HelperBinary
	}
	res, err := r.e.Runner.Run(ctx, system.Cmd{Path: helper, Args: []string{"files-helper"}, Dir: "/", Env: []string{"PATH=/usr/bin:/bin", "LANG=C.UTF-8"},
		Credential: r.cred, StdinReader: bytes.NewReader(append(req, '\n')), Timeout: 20 * time.Minute, MaxOutput: 1 << 20})
	if err != nil {
		return "", err
	}
	if res.ExitCode != 0 {
		var fe files.Error
		if json.Unmarshal(bytes.TrimSpace(res.Stderr), &fe) == nil && fe.Message != "" {
			return "", errors.New(fe.Message)
		}
		return "", fmt.Errorf("publishing the uploaded files failed (exit %d)", res.ExitCode)
	}
	var out struct {
		Files   int `json:"files"`
		Skipped int `json:"skipped"`
	}
	_ = json.Unmarshal(res.Stdout, &out)
	detail := fmt.Sprintf("%d uploaded file(s) copied from source/", out.Files)
	if out.Skipped > 0 {
		detail += fmt.Sprintf(" (%d link(s) or protected file(s) left out)", out.Skipped)
	}
	return detail, nil
}

// static reports a document root holding index.html but no index.php: a static website.
func (r *run) static() bool {
	root := r.release
	if r.app.DocumentRoot == "public" {
		root += "/public"
	}
	_, phpErr := os.Lstat(root + "/index.php")
	fi, htmlErr := os.Lstat(root + "/index.html")
	return r.app.Type == "php" && errors.Is(phpErr, os.ErrNotExist) && htmlErr == nil && fi.Mode().IsRegular()
}

func (r *run) validate() (string, error) {
	required := []string{"index.php"}
	if r.app.DocumentRoot == "public" {
		required = []string{"public/index.php"}
	}
	if r.static() {
		return "static website: index.html, no PHP entry point", nil
	}
	if r.app.Type == "laravel" {
		required = append(required, "artisan", "composer.json")
	}
	for _, f := range required {
		fi, err := os.Lstat(r.release + "/" + f)
		if err != nil || !fi.Mode().IsRegular() {
			return "", fmt.Errorf("%s is missing or not a regular file", f)
		}
	}
	return "source layout ok", nil
}

// permissions lets the web server (a member of the application group) read the document root
// and nothing else: builds run under the agent's umask 0077, so the release starts out private.
// chmod runs as the application user, so it can only ever change the application's own files,
// and it ignores the symlinks it meets while recursing.
func (r *run) permissions(ctx context.Context) (string, error) {
	if r.app.DocumentRoot == "." {
		if _, err := r.cmd(ctx, 2*time.Minute, Chmod, "-R", "u=rwX,g=rX,o=", "--", r.release); err != nil {
			return "", err
		}
		return "release readable by the web server (document root is the release)", nil
	}
	if _, err := r.cmd(ctx, time.Minute, Chmod, "u=rwx,g=x,o=", "--", r.release); err != nil {
		return "", err
	}
	if _, err := r.cmd(ctx, 2*time.Minute, Chmod, "-R", "u=rwX,g=rX,o=", "--", r.release+"/"+r.app.DocumentRoot); err != nil {
		return "", err
	}
	return r.app.DocumentRoot + "/ readable by the web server; the rest of the release is private", nil
}

func (r *run) linkShared() (string, error) {
	node := r.app.Type == apps.TypeNextJS || r.app.Type == apps.TypeStatic
	if !node {
		if err := r.e.FS.RemoveAll(r.release + "/storage"); err != nil {
			return "", err
		}
		if err := r.e.FS.SymlinkAtomic("../../shared/storage", r.release+"/storage", int(r.cred.UID), r.gid); err != nil {
			return "", err
		}
	}
	if node {
		// Next.js reads .env at build and at start, a static build (Vite, a Next.js export) at
		// build only: the shared one, managed in the panel. Nginx never serves dot files.
		shared := r.appDir + "/shared/.env"
		if _, err := os.Lstat(shared); errors.Is(err, os.ErrNotExist) {
			if err := r.e.FS.WriteFileAtomic(shared, []byte("# Environment variables of this website (its Environment page).\n"), 0o600, int(r.cred.UID), r.gid); err != nil {
				return "", err
			}
		}
	}
	if r.app.Type == "laravel" || node {
		if err := r.e.FS.Remove(r.release + "/.env"); err != nil {
			return "", err
		}
		if err := r.e.FS.SymlinkAtomic("../../shared/.env", r.release+"/.env", int(r.cred.UID), r.gid); err != nil {
			return "", err
		}
	}
	switch {
	case r.app.Type == apps.TypeStatic:
		return ".env linked to shared/ (read by the build only)", nil
	case node:
		return ".env linked to shared/", nil
	case r.app.Type == "laravel":
		return "storage and .env linked to shared/", nil
	}
	return "storage linked to shared/", nil
}

// NewAppKey is a Laravel APP_KEY: 32 random bytes, base64, as key:generate makes it.
func NewAppKey() (string, error) {
	key := make([]byte, 32)
	if _, err := rand.Read(key); err != nil {
		return "", err
	}
	return "base64:" + base64.StdEncoding.EncodeToString(key), nil
}

var (
	appKeyRe     = regexp.MustCompile(`(?m)^APP_KEY=\S+`)
	appKeyLineRe = regexp.MustCompile(`(?m)^APP_KEY=[ \t]*(\n|$)`)
)

// ensureEnv creates shared/.env once, with an APP_KEY generated here and never again.
func (r *run) ensureEnv() (string, error) {
	p := r.appDir + "/shared/.env"
	if fileExists(p) {
		if r.app.Type != "laravel" {
			return "shared/.env kept", nil
		}
		have, err := fsx.ReadNoFollow(p, 1<<20)
		if err != nil {
			return "", err
		}
		if appKeyRe.Match(have) {
			return "shared/.env kept", nil
		}
		// An .env written without an APP_KEY (by hand, or before CloudOps made it at creation):
		// one is generated now, once; an existing key is never replaced.
		key, err := NewAppKey()
		if err != nil {
			return "", err
		}
		if err := r.e.FS.WriteFileAtomic(p, []byte(withAppKey(string(have), key)), 0o600, int(r.cred.UID), r.gid); err != nil {
			return "", err
		}
		r.mask = secretMasker(p)
		return "shared/.env kept; APP_KEY was missing and was generated (once)", nil
	}
	env, err := InitialEnv(r.app, r.appDir)
	if err != nil {
		return "", err
	}
	if err := r.e.FS.WriteFileAtomic(p, []byte(env), 0o600, int(r.cred.UID), r.gid); err != nil {
		return "", err
	}
	r.mask = secretMasker(p)
	return "shared/.env created with a new APP_KEY (generated once)", nil
}

// withAppKey adds APP_KEY=key to an .env that has no key (an empty APP_KEY= line is dropped).
func withAppKey(env, key string) string {
	env = strings.TrimRight(appKeyLineRe.ReplaceAllString(env, ""), "\n")
	if env != "" {
		env += "\n"
	}
	return env + "APP_KEY=" + key + "\n"
}

// InitialEnv is the first shared/.env of an application, with a newly generated APP_KEY. It is
// written once (by the first deployment, or by db.create if that comes first) and never again.
func InitialEnv(app apps.Application, appDir string) (string, error) {
	key, err := NewAppKey()
	if err != nil {
		return "", err
	}
	return strings.Join([]string{
		"APP_NAME=" + app.Slug,
		"APP_ENV=production",
		"APP_KEY=" + key,
		"APP_DEBUG=false",
		"APP_URL=http://" + app.Hostnames[0],
		"LOG_CHANNEL=single",
		"LOG_LEVEL=info",
		"DB_CONNECTION=sqlite",
		"DB_DATABASE=" + appDir + "/shared/database.sqlite",
		"SESSION_DRIVER=file",
		"CACHE_STORE=file",
		"QUEUE_CONNECTION=sync",
		"",
	}, "\n"), nil
}

func (r *run) preSwitchHealth(ctx context.Context) (string, error) {
	if r.static() {
		return "static website: nothing to run before the switch (checked through Nginx after it)", nil
	}
	docRoot := r.release
	if r.app.DocumentRoot == "public" {
		docRoot += "/public"
	}
	host := r.app.Hostnames[0]
	params := map[string]string{
		"GATEWAY_INTERFACE": "CGI/1.1", "SERVER_SOFTWARE": "cloudops-agent", "SERVER_PROTOCOL": "HTTP/1.1",
		"REQUEST_METHOD": "GET", "REQUEST_URI": r.app.HealthPath, "QUERY_STRING": "",
		"SCRIPT_NAME": "/index.php", "SCRIPT_FILENAME": docRoot + "/index.php", "DOCUMENT_ROOT": docRoot,
		"DOCUMENT_URI": "/index.php", "SERVER_NAME": host, "HTTP_HOST": host, "SERVER_PORT": "80",
		"REMOTE_ADDR": "127.0.0.1", "REMOTE_PORT": "0", "SERVER_ADDR": "127.0.0.1",
	}
	socket := r.e.Socket(r.app.PHPVersion, r.app.Slug)
	var last string
	for attempt := 1; attempt <= 3; attempt++ {
		resp, err := fcgi.Get(ctx, socket, params, 10*time.Second)
		if err == nil && healthy(r.app.Type, resp.Status) {
			return fmt.Sprintf("%s -> %d through the application's pool (attempt %d)", r.app.HealthPath, resp.Status, attempt), nil
		}
		if err != nil {
			last = err.Error()
		} else {
			last = fmt.Sprintf("status %d", resp.Status)
		}
		r.logf("pre-switch attempt %d: %s", attempt, last)
		time.Sleep(time.Second)
	}
	return "", fmt.Errorf("pre-switch health check failed: %s", last)
}

func (r *run) postSwitchHealth(ctx context.Context) (string, error) {
	var last string
	for attempt := 1; attempt <= 3; attempt++ {
		code, err := r.e.HTTPStatus(ctx, r.app.Hostnames[0], r.app.HealthPath)
		if err == nil && healthy(r.app.Type, code) {
			return fmt.Sprintf("%s -> %d through Nginx (attempt %d)", r.app.HealthPath, code, attempt), nil
		}
		if err != nil {
			last = err.Error()
		} else {
			last = fmt.Sprintf("status %d", code)
		}
		r.logf("post-switch attempt %d: %s", attempt, last)
		time.Sleep(time.Second)
	}
	return "", fmt.Errorf("post-switch health check failed: %s", last)
}

func healthy(appType string, status int) bool {
	if appType == "laravel" {
		return status == 200
	}
	return status >= 200 && status < 400
}

func (r *run) switchCurrent() (string, error) {
	target := "releases/" + r.rec.ID
	if err := r.e.FS.SymlinkAtomic(target, r.appDir+"/current", int(r.cred.UID), r.gid); err != nil {
		return "", err
	}
	return "current -> " + target, nil
}

// cleanup keeps the newest Keep releases; the live one and the one before it are never removed.
func (r *run) cleanup() (string, error) {
	entries, err := os.ReadDir(r.appDir + "/releases")
	if err != nil {
		return "", err
	}
	var names []string
	for _, e := range entries {
		if e.IsDir() {
			names = append(names, e.Name())
		}
	}
	sort.Sort(sort.Reverse(sort.StringSlice(names)))
	keep := r.e.Keep
	if keep < 2 {
		keep = 5
	}
	protected := map[string]bool{r.rec.ID: true}
	if r.rec.PreviousRelease != nil {
		protected[*r.rec.PreviousRelease] = true
	}
	var removed []string
	for i, n := range names {
		if i < keep || protected[n] {
			continue
		}
		if err := r.e.FS.RemoveAll(r.appDir + "/releases/" + n); err != nil {
			return "", err
		}
		removed = append(removed, n)
	}
	pruned := r.e.pruneHistory(r.app.Slug, r.appDir, KeepHistory)
	return fmt.Sprintf("%d release(s) kept, %d removed; %d old deployment log(s) removed", len(names)-len(removed), len(removed), pruned), nil
}

// KeepHistory is how many deployment records and logs are kept per application.
const KeepHistory = 30

// pruneHistory removes the records and logs of all but the keep newest deployments.
func (e *Engine) pruneHistory(slug, appDir string, keep int) int {
	entries, err := os.ReadDir(e.recordDir(slug))
	if err != nil {
		return 0
	}
	var ids []string
	for _, en := range entries {
		if id, ok := strings.CutSuffix(en.Name(), ".json"); ok && releaseIDRe.MatchString(id) {
			ids = append(ids, id)
		}
	}
	sort.Sort(sort.Reverse(sort.StringSlice(ids)))
	n := 0
	for i, id := range ids {
		if i < keep {
			continue
		}
		_ = e.FS.Remove(e.recordDir(slug) + "/" + id + ".json")
		if e.FS.Remove(appDir+"/logs/deploy-"+id+".log") == nil {
			n++
		}
	}
	return n
}

func (r *run) cmd(ctx context.Context, timeout time.Duration, path string, args ...string) (string, error) {
	return r.cmdIn(ctx, r.release, timeout, path, args...)
}

// cmdIn runs a program as the application user. Output goes to the deployment log, masked.
func (r *run) cmdIn(ctx context.Context, dir string, timeout time.Duration, path string, args ...string) (string, error) {
	r.logf("$ %s %s", filepath.Base(path), strings.Join(args, " "))
	res, err := r.e.Runner.Run(ctx, system.Cmd{Path: path, Args: args, Dir: dir, Env: r.env, Credential: r.cred, Timeout: timeout, MaxOutput: 512 * 1024})
	r.logRaw(res.Stdout)
	r.logRaw(res.Stderr)
	if err != nil {
		return "", err
	}
	if res.ExitCode != 0 {
		return "", fmt.Errorf("%s exited with %d: %s", filepath.Base(path), res.ExitCode, lastLine(res.Stderr, res.Stdout))
	}
	return string(res.Stdout), nil
}

func (r *run) logf(format string, a ...any) {
	fmt.Fprintf(&r.log, "%s %s\n", time.Now().UTC().Format("15:04:05"), r.mask(fmt.Sprintf(format, a...)))
}

func (r *run) logRaw(b []byte) {
	if len(b) == 0 {
		return
	}
	s := r.mask(ansiRe.ReplaceAllString(string(b), ""))
	r.log.WriteString(s)
	if !strings.HasSuffix(s, "\n") {
		r.log.WriteByte('\n')
	}
}

func (r *run) flushLog() {
	b := r.log.Bytes()
	if len(b) > 2<<20 {
		b = append([]byte("[log truncated]\n"), b[len(b)-(2<<20):]...)
	}
	_ = r.e.FS.WriteFileAtomic(r.appDir+"/logs/deploy-"+r.rec.ID+".log", b, 0o640, 0, r.gid)
}

// Revert points current at target (default: the newest release older than the live one), restarts
// workers and checks health through Nginx; a failed check switches back.
func (e *Engine) Revert(ctx context.Context, slug, target string) (Record, error) {
	app, err := e.Apps.Get(slug)
	if err != nil {
		return Record{}, err
	}
	if !e.TryLock(slug) {
		return Record{}, ErrBusy
	}
	defer e.Unlock(slug)
	r, err := e.newRun(app, Options{Trigger: "revert"})
	if err != nil {
		return Record{}, err
	}
	current := e.Current(slug)
	if target == "" {
		for _, rel := range e.Releases(slug) {
			if rel < current && rel != "00000000T000000Z" {
				target = rel
				break
			}
		}
	}
	if target == "" {
		return Record{}, ErrNoTarget
	}
	if target == current {
		return Record{}, ErrAlreadyLive
	}
	if fi, err := os.Lstat(r.appDir + "/releases/" + target); err != nil || !fi.IsDir() {
		return Record{}, ErrNoTarget
	}
	defer r.finish()
	if app.Repository != nil && !app.Uploaded() {
		r.rec.Ref = app.Repository.Branch
	}
	if app.Type == apps.TypeNextJS {
		r.revertNextTo(ctx, app, target, current)
		return r.rec, nil
	}
	r.rec.Release = &target
	ok := r.step("switch", func() (string, error) {
		return "current -> releases/" + target, e.FS.SymlinkAtomic("releases/"+target, r.appDir+"/current", int(r.cred.UID), r.gid)
	})
	if ok && e.RestartWorkers != nil && app.Workers.Count > 0 {
		r.step("workers", func() (string, error) { return "restarted", e.RestartWorkers(ctx, app) })
	}
	if ok && r.step("post_switch_health", func() (string, error) { return r.postSwitchHealth(ctx) }) {
		r.rec.Status = StatusSuccessful
		app.CurrentRelease = &target
		_ = e.Apps.Put(app)
		return r.rec, nil
	}
	r.rec.Status = StatusFailed
	r.step("switch_back", func() (string, error) {
		return "current -> releases/" + current, e.FS.SymlinkAtomic("releases/"+current, r.appDir+"/current", int(r.cred.UID), r.gid)
	})
	return r.rec, nil
}

// Revert errors.
var (
	ErrNoTarget    = errors.New("deploy: no retained release to revert to")
	ErrAlreadyLive = errors.New("deploy: that release is already live")
)

// AsApp runs a program as the application user, in dir, with the deployment environment.
func (e *Engine) AsApp(ctx context.Context, app apps.Application, dir string, timeout time.Duration, path string, args ...string) (string, error) {
	r, err := e.newRun(app, Options{})
	if err != nil {
		return "", err
	}
	return r.cmdIn(ctx, dir, timeout, path, args...)
}

// LogPath is the deployment log of a release.
func (e *Engine) LogPath(slug, id string) string {
	return filepath.ToSlash(filepath.Join(e.AppsRoot, slug, "logs", "deploy-"+id+".log"))
}

func (e *Engine) recordDir(slug string) string {
	return filepath.ToSlash(filepath.Join(e.StateDir, "deployments", slug))
}

func (e *Engine) saveRecord(rec Record) error {
	dir := e.recordDir(rec.Slug)
	if err := e.FS.MkdirAll(dir, 0o750, 0, 0); err != nil {
		return err
	}
	b, err := json.MarshalIndent(rec, "", "  ")
	if err != nil {
		return err
	}
	return e.FS.WriteFileAtomic(dir+"/"+rec.ID+".json", append(b, '\n'), 0o640, 0, 0)
}

// Healthy checks the live website through Nginx, as after a deployment (three attempts): a
// restore uses it to know the restored website still answers.
func (e *Engine) Healthy(ctx context.Context, app apps.Application) (string, error) {
	if e.HTTPStatus == nil || len(app.Hostnames) == 0 {
		return "not checked", nil
	}
	var last string
	for attempt := 1; attempt <= 3; attempt++ {
		code, err := e.HTTPStatus(ctx, app.Hostnames[0], app.HealthPath)
		if err == nil && healthy(app.Type, code) {
			return fmt.Sprintf("%s -> %d through Nginx (attempt %d)", app.HealthPath, code, attempt), nil
		}
		if err != nil {
			last = err.Error()
		} else {
			last = fmt.Sprintf("status %d", code)
		}
		if attempt < 3 {
			time.Sleep(time.Second)
		}
	}
	return "", fmt.Errorf("%s answered %s", app.HealthPath, last)
}

// SaveRecord stores a record produced outside Deploy (reverts).
func (e *Engine) SaveRecord(rec Record) error { return e.saveRecord(rec) }

// Records returns the newest deployments first.
func (e *Engine) Records(slug string, limit int) ([]Record, error) {
	entries, err := os.ReadDir(e.recordDir(slug))
	if errors.Is(err, os.ErrNotExist) {
		return []Record{}, nil
	}
	if err != nil {
		return nil, err
	}
	var names []string
	for _, en := range entries {
		if strings.HasSuffix(en.Name(), ".json") {
			names = append(names, strings.TrimSuffix(en.Name(), ".json"))
		}
	}
	sort.Sort(sort.Reverse(sort.StringSlice(names)))
	out := []Record{}
	for _, n := range names {
		if limit > 0 && len(out) >= limit {
			break
		}
		if rec, err := e.Record(slug, n); err == nil {
			out = append(out, rec)
		}
	}
	return out, nil
}

// Record returns one deployment.
func (e *Engine) Record(slug, id string) (Record, error) {
	if !releaseIDRe.MatchString(id) {
		return Record{}, errors.New("invalid deployment id")
	}
	b, err := os.ReadFile(e.recordDir(slug) + "/" + id + ".json")
	if err != nil {
		return Record{}, err
	}
	var rec Record
	return rec, json.Unmarshal(b, &rec)
}

// Releases lists release directories, newest first.
func (e *Engine) Releases(slug string) []string {
	entries, _ := os.ReadDir(filepath.Join(e.AppsRoot, slug, "releases"))
	out := []string{}
	for _, en := range entries {
		if en.IsDir() {
			out = append(out, en.Name())
		}
	}
	sort.Sort(sort.Reverse(sort.StringSlice(out)))
	return out
}

// Current is the live release name.
func (e *Engine) Current(slug string) string {
	t, err := os.Readlink(filepath.Join(e.AppsRoot, slug, "current"))
	if err != nil {
		return ""
	}
	return filepath.Base(t)
}

// HTTPStatusVia127 is the production post-switch check: GET through Nginx on 127.0.0.1.
func HTTPStatusVia127(ctx context.Context, hostname, path string) (int, error) {
	status, location, err := via127(ctx, "http://127.0.0.1", hostname, path, nil)
	if err != nil {
		return 0, err
	}
	// A hostname with a certificate only redirects on port 80: check its HTTPS server, on
	// 127.0.0.1:443 with the hostname as SNI. Origin CA certificates are not publicly trusted
	// and this is the loopback interface, so the certificate itself is not verified here.
	if (status == http.StatusMovedPermanently || status == http.StatusPermanentRedirect) && strings.HasPrefix(location, "https://"+hostname+"/") {
		status, _, err = via127(ctx, "https://127.0.0.1", hostname, path, &tls.Config{ServerName: hostname, InsecureSkipVerify: true}) //nolint:gosec // loopback status check
	}
	return status, err
}

func via127(ctx context.Context, base, hostname, path string, tlsConf *tls.Config) (int, string, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, base+path, nil)
	if err != nil {
		return 0, "", err
	}
	req.Host = hostname
	client := &http.Client{Timeout: 10 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport: &http.Transport{TLSClientConfig: tlsConf, Proxy: nil}}
	resp, err := client.Do(req)
	if err != nil {
		return 0, "", err
	}
	_ = resp.Body.Close()
	return resp.StatusCode, resp.Header.Get("Location"), nil
}

var releaseIDRe = regexp.MustCompile(`^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)

var secretKeyRe = regexp.MustCompile(`(?i)(KEY|SECRET|PASSWORD|PASS|TOKEN|PRIVATE|CREDENTIAL)`)

// IsSecretKey reports whether an .env key looks like it holds a secret (key, secret, password,
// token, private, credential).
func IsSecretKey(k string) bool { return secretKeyRe.MatchString(k) }

// SecretMasker replaces every secret value of an application's .env (keys that look like a key,
// secret, password or token; values of 6 characters or more) with ***.
func SecretMasker(envPath string) func(string) string { return secretMasker(envPath) }

func secretMasker(envPath string) func(string) string {
	b, err := fsx.ReadNoFollow(envPath, 1<<20)
	if err != nil {
		return func(s string) string { return s }
	}
	var secrets []string
	s := bufio.NewScanner(bytes.NewReader(b))
	for s.Scan() {
		k, v, ok := strings.Cut(s.Text(), "=")
		if !ok || strings.HasPrefix(strings.TrimSpace(k), "#") || !secretKeyRe.MatchString(k) {
			continue
		}
		v = strings.Trim(strings.TrimSpace(v), `"'`)
		if len(v) >= 6 {
			secrets = append(secrets, v)
			if strings.HasPrefix(v, "base64:") && len(v) > 13 {
				secrets = append(secrets, strings.TrimPrefix(v, "base64:"))
			}
		}
	}
	sort.Slice(secrets, func(i, j int) bool { return len(secrets[i]) > len(secrets[j]) })
	return func(in string) string {
		for _, sec := range secrets {
			in = strings.ReplaceAll(in, sec, "***")
		}
		return in
	}
}

func fileExists(p string) bool {
	fi, err := os.Stat(p)
	return err == nil && fi.Mode().IsRegular()
}

func hasBuildScript(packageJSON string) bool {
	b, err := fsx.ReadNoFollow(packageJSON, 1<<20)
	if err != nil {
		return false
	}
	var p struct {
		Scripts map[string]string `json:"scripts"`
	}
	return json.Unmarshal(b, &p) == nil && p.Scripts["build"] != ""
}

// ansiRe matches terminal colour and cursor sequences, which some tools print even with NO_COLOR.
var ansiRe = regexp.MustCompile(`\x1b\[[0-9;?]*[ -/]*[@-~]`)

func trim(s string, n int) string {
	s = strings.TrimSpace(ansiRe.ReplaceAllString(s, ""))
	if len(s) > n {
		return s[:n] + "..."
	}
	return s
}

func lastLine(bufs ...[]byte) string {
	for _, b := range bufs {
		s := strings.TrimSpace(string(b))
		if s == "" {
			continue
		}
		if i := strings.LastIndexByte(s, '\n'); i >= 0 {
			s = s[i+1:]
		}
		return trim(s, 300)
	}
	return ""
}
