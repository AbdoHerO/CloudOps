// Package nginx manages CloudOps' Nginx sites without taking ownership of /etc/nginx.
//
// CloudOps writes only /etc/cloudops/nginx/sites/<slug>.conf and the single bridge file
// /etc/nginx/conf.d/zz-cloudops.conf. Every change is followed by `nginx -t`; a failing test
// restores the previous file and Nginx is not reloaded. The shared lock
// /run/lock/nginx-config.lock (F3) is held around write, test and reload.
package nginx

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"text/template"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Paths.
const (
	Binary      = "/usr/sbin/nginx"
	Systemctl   = "/usr/bin/systemctl"
	IncludeFile = "/etc/nginx/conf.d/zz-cloudops.conf"
	SitesDir    = "/etc/cloudops/nginx/sites"
	LockFile    = "/run/lock/nginx-config.lock"
	PIDFile     = "/run/nginx.pid"
	// LogDir holds the access and error logs of CloudOps sites. Nginx's master runs as root and
	// opens these paths itself, so they must never be in a directory an application can write:
	// a log swapped for a symlink would make root append request data to any file.
	LogDir = "/var/log/cloudops/nginx"
)

// IncludeContent is the whole bridge file.
const IncludeContent = "# Managed by the CloudOps agent. The only CloudOps file inside /etc/nginx:\n" +
	"# it loads CloudOps' own sites, which live outside /etc/nginx.\n" +
	"include " + SitesDir + "/*.conf;\n"

// Owners of a hostname.
const (
	OwnerCloudOps   = "cloudops"
	OwnerCloudForge = "cloudforge"
	OwnerOther      = "other"
)

// HostEntry is one server_name and where it is served.
type HostEntry struct {
	Hostname string `json:"hostname"`
	Owner    string `json:"owner"`
	File     string `json:"file"`
	Slug     string `json:"slug,omitempty"`
}

// ErrTestFailed means `nginx -t` rejected the configuration (the change was rolled back).
var ErrTestFailed = errors.New("nginx: configuration test failed; the change was rolled back and nginx was not reloaded")

// Manager applies CloudOps' Nginx changes.
type Manager struct {
	Runner   system.Runner
	FS       fsx.FS
	SitesDir string // default SitesDir
	Include  string // default IncludeFile
	LockPath string // default LockFile
	// KeepOwner leaves file ownership unchanged instead of root:root (unit tests run unprivileged).
	KeepOwner bool
	// Workers lists the PIDs of the Nginx master's children (default: read from /proc).
	Workers func() map[int]bool
}

func (m Manager) owner() (int, int) {
	if m.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

func (m Manager) sitesDir() string { return or(m.SitesDir, SitesDir) }
func (m Manager) include() string  { return or(m.Include, IncludeFile) }
func (m Manager) lockPath() string { return or(m.LockPath, LockFile) }

func or(v, d string) string {
	if v == "" {
		return d
	}
	return v
}

// SitePath is the site file of slug.
func (m Manager) SitePath(slug string) string {
	return filepath.ToSlash(filepath.Join(m.sitesDir(), slug+".conf"))
}

func (m Manager) run(ctx context.Context, args ...string) (system.Result, error) {
	return m.Runner.Run(ctx, system.Cmd{Path: Binary, Args: args, Timeout: 30 * time.Second})
}

// Test runs `nginx -t`.
func (m Manager) Test(ctx context.Context) error {
	res, err := m.run(ctx, "-t", "-q")
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("%w: %s", ErrTestFailed, firstLine(res.Stderr))
	}
	return nil
}

// Reload gracefully reloads nginx.service (never a restart) and waits until the master runs
// workers with the new configuration: `systemctl reload` returns once the signal is sent, and a
// request in between still reaches a worker that has the old configuration.
func (m Manager) Reload(ctx context.Context) error {
	before := m.workers()
	res, err := m.Runner.Run(ctx, system.Cmd{Path: Systemctl, Args: []string{"reload", "nginx.service"}, Timeout: 60 * time.Second})
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("nginx: reload failed: %s", firstLine(res.Stderr))
	}
	if len(before) == 0 {
		return nil // no running master to watch
	}
	for deadline := time.Now().Add(10 * time.Second); time.Now().Before(deadline); {
		for pid := range m.workers() {
			if !before[pid] {
				return nil // a new worker: the master has applied the new configuration
			}
		}
		select {
		case <-ctx.Done():
			return nil
		case <-time.After(25 * time.Millisecond):
		}
	}
	return nil // the reload was signalled and accepted; Nginx is only slow to apply it
}

func (m Manager) workers() map[int]bool {
	if m.Workers != nil {
		return m.Workers()
	}
	return childrenOf(PIDFile)
}

// childrenOf returns the PIDs whose parent is the process named in pidFile.
func childrenOf(pidFile string) map[int]bool {
	out := map[int]bool{}
	b, err := os.ReadFile(pidFile)
	if err != nil {
		return out
	}
	master, err := strconv.Atoi(strings.TrimSpace(string(b)))
	if err != nil || master <= 1 {
		return out
	}
	entries, _ := os.ReadDir("/proc")
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil {
			continue
		}
		stat, err := os.ReadFile("/proc/" + e.Name() + "/stat")
		if err != nil {
			continue
		}
		// "pid (comm) state ppid ...": comm may contain spaces, so parse after the last ')'.
		i := bytes.LastIndexByte(stat, ')')
		if i < 0 {
			continue
		}
		if f := strings.Fields(string(stat[i+1:])); len(f) >= 2 && f[1] == strconv.Itoa(master) {
			out[pid] = true
		}
	}
	return out
}

// EnsureInclude installs the bridge file if it is missing or differs. Returns whether it changed.
func (m Manager) EnsureInclude() (bool, error) {
	if b, err := os.ReadFile(m.include()); err == nil && string(b) == IncludeContent {
		return false, nil
	}
	uid, gid := m.owner()
	if err := m.FS.MkdirAll(m.sitesDir(), 0o755, uid, gid); err != nil {
		return false, err
	}
	return true, m.FS.WriteFileAtomic(m.include(), []byte(IncludeContent), 0o644, uid, gid)
}

// IncludePresent reports whether the bridge file is in place.
func (m Manager) IncludePresent() bool {
	b, err := os.ReadFile(m.include())
	return err == nil && string(b) == IncludeContent
}

// ApplySite writes slug's site, tests and reloads. On a failed test the previous state is
// restored (the file removed if it did not exist) and nginx is not reloaded.
func (m Manager) ApplySite(ctx context.Context, slug string, content []byte) error {
	return m.change(ctx, func() (func() error, error) {
		includeChanged, err := m.EnsureInclude()
		if err != nil {
			return nil, err
		}
		uid, gid := m.owner()
		if !m.KeepOwner {
			if err := m.FS.MkdirAll(LogDir, 0o750, 0, 0); err != nil {
				return nil, err
			}
		}
		p := m.SitePath(slug)
		prev, readErr := os.ReadFile(p)
		if err := m.FS.WriteFileAtomic(p, content, 0o644, uid, gid); err != nil {
			return nil, err
		}
		return func() error {
			if readErr == nil {
				_ = m.FS.WriteFileAtomic(p, prev, 0o644, uid, gid)
			} else {
				_ = m.FS.Remove(p)
			}
			if includeChanged {
				_ = m.FS.Remove(m.include())
			}
			return nil
		}, nil
	})
}

// RemoveSite removes slug's site, tests and reloads; on a failed test the file is restored.
func (m Manager) RemoveSite(ctx context.Context, slug string) error {
	p := m.SitePath(slug)
	prev, err := os.ReadFile(p)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	return m.change(ctx, func() (func() error, error) {
		if err := m.FS.Remove(p); err != nil {
			return nil, err
		}
		uid, gid := m.owner()
		return func() error { return m.FS.WriteFileAtomic(p, prev, 0o644, uid, gid) }, nil
	})
}

// change runs mutate under the shared lock, then tests; a failed test runs the undo function.
func (m Manager) change(ctx context.Context, mutate func() (func() error, error)) error {
	unlock, err := lock(m.lockPath())
	if err != nil {
		return err
	}
	defer unlock()
	undo, err := mutate()
	if err != nil {
		return err
	}
	if err := m.Test(ctx); err != nil {
		_ = undo()
		return err
	}
	return m.Reload(ctx)
}

var (
	confFileRe   = regexp.MustCompile(`^# configuration file (.+):$`)
	serverNameRe = regexp.MustCompile(`(?:^|[\s{;])server_name\s+([^;]*);`)
	cfSiteFileRe = regexp.MustCompile(`^/etc/nginx/conf\.d/cloudforge-.+\.conf$`)
)

// Hostnames lists every server_name in the running configuration (`nginx -T`).
func (m Manager) Hostnames(ctx context.Context) ([]HostEntry, error) {
	res, err := m.run(ctx, "-T", "-q")
	if err != nil {
		return nil, err
	}
	if res.ExitCode != 0 {
		return nil, fmt.Errorf("nginx: -T failed: %s", firstLine(res.Stderr))
	}
	return ParseHostnames(res.Stdout, m.sitesDir()), nil
}

// ParseHostnames parses `nginx -T` output.
func ParseHostnames(dump []byte, sitesDir string) []HostEntry {
	type section struct {
		file       string
		cloudforge bool
		names      []string
	}
	var sections []*section
	var cur *section
	s := bufio.NewScanner(bytes.NewReader(dump))
	s.Buffer(make([]byte, 0, 64*1024), 4<<20)
	for s.Scan() {
		line := s.Text()
		if m := confFileRe.FindStringSubmatch(line); m != nil {
			cur = &section{file: m[1]}
			sections = append(sections, cur)
			continue
		}
		if cur == nil {
			continue
		}
		if strings.HasPrefix(strings.TrimSpace(line), "# cloudforge-site:") {
			cur.cloudforge = true
		}
		// server_name may appear anywhere on a line (one-line server blocks); comments never count.
		code := line
		if i := strings.IndexByte(code, '#'); i >= 0 {
			code = code[:i]
		}
		for _, m := range serverNameRe.FindAllStringSubmatch(code, -1) {
			for _, n := range strings.Fields(m[1]) {
				n = strings.ToLower(strings.TrimSuffix(n, "."))
				if n == "_" || n == "" || n == `""` {
					continue
				}
				cur.names = append(cur.names, n)
			}
		}
	}
	var out []HostEntry
	prefix := strings.TrimSuffix(sitesDir, "/") + "/"
	for _, sec := range sections {
		owner, slug := OwnerOther, ""
		switch {
		case strings.HasPrefix(sec.file, prefix) && strings.HasSuffix(sec.file, ".conf"):
			// <slug>.conf is an application's site; a name that cannot be a slug (_panel.conf,
			// written by install-panel.sh) is CloudOps' own and belongs to no application.
			owner = OwnerCloudOps
			if name := strings.TrimSuffix(strings.TrimPrefix(sec.file, prefix), ".conf"); slugRe.MatchString(name) {
				slug = name
			}
		case cfSiteFileRe.MatchString(sec.file) || sec.cloudforge:
			owner = OwnerCloudForge
		}
		for _, n := range sec.names {
			out = append(out, HostEntry{Hostname: n, Owner: owner, File: sec.file, Slug: slug})
		}
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].Hostname != out[j].Hostname {
			return out[i].Hostname < out[j].Hostname
		}
		return out[i].File < out[j].File
	})
	return out
}

// Matches reports whether server_name entry pattern serves hostname. Exact names, leading
// wildcards (*.example.com, .example.com) and trailing wildcards (www.example.*) are matched;
// regular-expression names (~...) are treated as matching everything, conservatively.
func Matches(pattern, hostname string) bool {
	switch {
	case strings.HasPrefix(pattern, "~"):
		return true
	case strings.HasPrefix(pattern, "*."):
		return strings.HasSuffix(hostname, pattern[1:])
	case strings.HasPrefix(pattern, "."):
		return hostname == pattern[1:] || strings.HasSuffix(hostname, pattern)
	case strings.HasSuffix(pattern, ".*"):
		return strings.HasPrefix(hostname, strings.TrimSuffix(pattern, "*"))
	default:
		return pattern == hostname
	}
}

// SiteParams are the values rendered into a site. They are re-validated before rendering.
type SiteParams struct {
	Slug         string
	Hostnames    []string
	AppDir       string // /srv/cloudops/apps/<slug>
	DocumentRoot string // "public" or "."
	PHPVersion   string
	Type         string // laravel or php
	Socket       string
}

var (
	slugRe     = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
	hostnameRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
	pathRe     = regexp.MustCompile(`^/[a-z0-9/._-]+$`)
	versionRe  = regexp.MustCompile(`^[0-9]\.[0-9]$`)
)

var siteTemplate = template.Must(template.New("site").Parse(`# Managed by the CloudOps agent - do not edit. Application: {{.Slug}}
server {
    listen 80;
    listen [::]:80;
    server_name {{range $i, $h := .Hostnames}}{{if $i}} {{end}}{{$h}}{{end}};
    root {{.Root}};
    index index.php;
    charset utf-8;
    client_max_body_size 16m;
    server_tokens off;
    # A symlink is followed only when it and its target have the same owner, so a release
    # cannot make Nginx (a member of every application group) serve another application's files.
    disable_symlinks if_not_owner;

    access_log {{.LogDir}}/{{.Slug}}-access.log;
    error_log {{.LogDir}}/{{.Slug}}-error.log;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    location ~ /\.(?!well-known) {
        deny all;
    }
{{if eq .Type "laravel"}}
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # Only the front controller reaches PHP.
    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:{{.Socket}};
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 60s;
    }

    location ~ \.php$ {
        return 404;
    }
{{else}}
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # Existing .php files only: no path info, no arbitrary file executed as PHP.
    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_pass unix:{{.Socket}};
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 60s;
    }
{{end}}}
`))

// RenderSite renders the HTTP site of an application.
func RenderSite(p SiteParams) ([]byte, error) {
	if !slugRe.MatchString(p.Slug) || !pathRe.MatchString(p.AppDir) || !pathRe.MatchString(p.Socket) ||
		!versionRe.MatchString(p.PHPVersion) || (p.Type != "laravel" && p.Type != "php") || len(p.Hostnames) == 0 {
		return nil, errors.New("nginx: invalid site parameters")
	}
	for _, h := range p.Hostnames {
		if !hostnameRe.MatchString(h) {
			return nil, errors.New("nginx: invalid hostname")
		}
	}
	root := p.AppDir + "/current"
	switch p.DocumentRoot {
	case "public":
		root += "/public"
	case ".":
	default:
		return nil, errors.New("nginx: invalid document root")
	}
	var buf bytes.Buffer
	err := siteTemplate.Execute(&buf, struct {
		SiteParams
		Root   string
		LogDir string
	}{p, root, LogDir})
	return buf.Bytes(), err
}

func firstLine(b []byte) string {
	s := strings.TrimSpace(string(b))
	if i := strings.IndexByte(s, '\n'); i >= 0 {
		s = s[:i]
	}
	if len(s) > 300 {
		s = s[:300]
	}
	return s
}
