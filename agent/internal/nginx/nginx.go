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
	"slices"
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
	// Draining reports whether a worker has stopped accepting connections (default: its process
	// title says "shutting down").
	Draining func(pid int) bool
}

func (m Manager) owner() (int, int) {
	if m.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

func (m Manager) sitesDir() string { return or(m.SitesDir, SitesDir) }

// Dir is the folder of the CloudOps sites.
func (m Manager) Dir() string { return m.sitesDir() }

// References reports whether a CloudOps site file (an application's, or the panel's public site
// written by install-panel.sh) loads the certificate directory dir.
func (m Manager) References(dir string) bool {
	entries, err := os.ReadDir(m.sitesDir())
	if err != nil {
		return false
	}
	needle := []byte(strings.TrimSuffix(dir, "/") + "/live/")
	for _, e := range entries {
		if e.IsDir() || !strings.HasSuffix(e.Name(), ".conf") {
			continue
		}
		if b, err := os.ReadFile(filepath.Join(m.sitesDir(), e.Name())); err == nil && bytes.Contains(b, needle) {
			return true
		}
	}
	return false
}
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

// Reload gracefully reloads nginx.service (never a restart) and waits until only workers with
// the new configuration accept connections: `systemctl reload` returns once the signal is sent;
// the master then starts new workers and tells the old ones to finish. An old worker closes its
// listening sockets before it calls itself "shutting down", so Reload returns once there is a
// new worker and every old one has exited or is draining.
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
		if m.reloaded(before) {
			return nil
		}
		select {
		case <-ctx.Done():
			return nil
		case <-time.After(25 * time.Millisecond):
		}
	}
	return nil // the reload was signalled and accepted; Nginx is only slow to apply it
}

// reloaded: a worker started after the reload exists, and no worker from before still accepts.
func (m Manager) reloaded(before map[int]bool) bool {
	fresh := false
	for pid := range m.workers() {
		if !before[pid] {
			fresh = true
		} else if !m.draining(pid) {
			return false
		}
	}
	return fresh
}

func (m Manager) draining(pid int) bool {
	if m.Draining != nil {
		return m.Draining(pid)
	}
	b, err := os.ReadFile("/proc/" + strconv.Itoa(pid) + "/cmdline")
	return err != nil || bytes.Contains(b, []byte("shutting down"))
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

// Change runs mutate under the shared Nginx lock, then `nginx -t`: a failed test runs the undo
// function returned by mutate and nothing is reloaded; a passing test reloads gracefully.
// Certificate renewals use it to switch a certificate exactly as a site is changed.
func (m Manager) Change(ctx context.Context, mutate func() (func() error, error)) error {
	return m.change(ctx, mutate)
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
	// Certs are the hostnames with a certificate: which one, and whether the hostname is proxied
	// through Cloudflare. Hostnames sharing a certificate share one HTTPS server.
	Certs map[string]SiteCert
	// Suspended: every hostname answers 503 with SuspendedPage (HTTPS kept); nothing reaches PHP.
	Suspended bool
	// SPAFallback (static websites): a path without a file extension that matches no file serves
	// index.html (client-side routing); a missing file still answers 404.
	SPAFallback bool
	// Proxy (Next.js websites): the address of the active runtime slot, 127.0.0.1:<port>; empty
	// before the first deployment (the placeholder page is served).
	Proxy string
	// LogDir and CertDir override LogDir and certs.Dir (tests only).
	LogDir  string
	CertDir string
}

// SuspendedRoot holds the page of a suspended website (root 0755, the page 0644).
const SuspendedRoot = "/etc/cloudops/suspended"

// SuspendedPage is what a suspended website shows. It names nothing about the server or why.
const SuspendedPage = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Temporarily unavailable</title>
<style>
html,body{height:100%;margin:0}
body{display:flex;align-items:center;justify-content:center;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;background:#f6f7fb;color:#1d2433}
main{max-width:520px;padding:32px;text-align:center}
.mark{width:56px;height:56px;margin:0 auto 20px;border-radius:16px;background:linear-gradient(135deg,#94a3b8,#64748b)}
h1{font-size:24px;margin:0 0 8px}
p{margin:0;color:#5b6475}
@media (prefers-color-scheme:dark){body{background:#0f1320;color:#e6e9f2}p{color:#9aa3b5}}
</style>
</head>
<body>
<main>
<div class="mark" aria-hidden="true"></div>
<h1>This website is temporarily unavailable</h1>
<p>Please come back later.</p>
</main>
</body>
</html>
`

// SiteCert is the certificate serving a hostname.
type SiteCert struct {
	Name    string // a certificate of package certs: zone-<domain> or host-<hostname>
	Proxied bool
}

// CertDir is where CloudOps keeps certificates (package certs).
const CertDir = "/etc/cloudops/certs"

// RealIPConf restores the client address for hostnames proxied through Cloudflare.
const RealIPConf = "/etc/cloudops/nginx/cloudflare-realip.conf"

// CloudflareRanges are Cloudflare's published ranges (https://www.cloudflare.com/ips/,
// checked 2026-10-08). Only a connection from one of them may set the client address.
var CloudflareRanges = []string{
	"173.245.48.0/20", "103.21.244.0/22", "103.22.200.0/22", "103.31.4.0/22", "141.101.64.0/18",
	"108.162.192.0/18", "190.93.240.0/20", "188.114.96.0/20", "197.234.240.0/22", "198.41.128.0/17",
	"162.158.0.0/15", "104.16.0.0/13", "104.24.0.0/14", "172.64.0.0/13", "131.0.72.0/22",
	"2400:cb00::/32", "2606:4700::/32", "2803:f800::/32", "2405:b500::/32", "2405:8100::/32",
	"2a06:98c0::/29", "2c0f:f248::/32",
}

// HTTPSDefaultName is the CloudOps site that answers port 443 for any name CloudOps does not
// serve: the TLS handshake is refused for an unknown name, and a request whose Host is not a
// CloudOps hostname gets no answer. It is written with the first HTTPS site.
const HTTPSDefaultName = "_https-default"

// HTTPSDefaultContent is the content of the HTTPS default site.
const HTTPSDefaultContent = `# Managed by the CloudOps agent - do not edit.
# Port 443 answers only for CloudOps HTTPS hostnames: the TLS handshake is refused for any other
# name, and a request whose Host is not a CloudOps hostname is closed without an answer.
server {
    listen 443 ssl http2 default_server;
    listen [::]:443 ssl http2 default_server;
    server_name _;
    ssl_reject_handshake on;
    return 444;
}
`

var (
	default443Re    = regexp.MustCompile(`^\s*listen\s+[^;#]*\b443\b[^;#]*\bdefault_server\b`)
	errHTTPSDefault = errors.New("nginx: another configuration already has a default server on port 443")
)

// EnsureHTTPSDefault installs the HTTPS default site (nginx -t first) unless it is in place, or
// a configuration CloudOps does not own already has a default server on port 443 (then nothing is
// written: that configuration's owner decides what port 443 answers).
func (m Manager) EnsureHTTPSDefault(ctx context.Context) error {
	p := filepath.ToSlash(filepath.Join(m.sitesDir(), HTTPSDefaultName+".conf"))
	if b, err := os.ReadFile(p); err == nil && string(b) == HTTPSDefaultContent {
		return nil
	}
	res, err := m.run(ctx, "-T", "-q")
	if err != nil {
		return err
	}
	file := ""
	s := bufio.NewScanner(bytes.NewReader(res.Stdout))
	s.Buffer(make([]byte, 0, 64*1024), 4<<20)
	for s.Scan() {
		line := s.Text()
		if mm := confFileRe.FindStringSubmatch(line); mm != nil {
			file = mm[1]
			continue
		}
		if file != p && !strings.HasPrefix(file, m.sitesDir()+"/") && default443Re.MatchString(line) {
			return errHTTPSDefault
		}
	}
	return m.change(ctx, func() (func() error, error) {
		uid, gid := m.owner()
		if err := m.FS.WriteFileAtomic(p, []byte(HTTPSDefaultContent), 0o644, uid, gid); err != nil {
			return nil, err
		}
		return func() error { return m.FS.Remove(p) }, nil
	})
}

// IsHTTPSDefaultConflict reports whether err means another configuration owns port 443's default.
func IsHTTPSDefaultConflict(err error) bool { return errors.Is(err, errHTTPSDefault) }

// EnsureRealIP writes RealIPConf when it is missing or out of date.
func (m Manager) EnsureRealIP() error {
	want := RealIPConfig()
	if have, err := os.ReadFile(RealIPConf); err == nil && bytes.Equal(have, want) {
		return nil
	}
	uid, gid := m.owner()
	return m.FS.WriteFileAtomic(RealIPConf, want, 0o644, uid, gid)
}

// RealIPConfig is the content of RealIPConf.
func RealIPConfig() []byte {
	var b strings.Builder
	b.WriteString("# Managed by the CloudOps agent - do not edit.\n# Cloudflare's ranges; included only by the HTTPS server of a proxied hostname.\n")
	for _, r := range CloudflareRanges {
		b.WriteString("set_real_ip_from " + r + ";\n")
	}
	b.WriteString("real_ip_header CF-Connecting-IP;\n")
	return []byte(b.String())
}

var (
	slugRe     = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
	hostnameRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
	pathRe     = regexp.MustCompile(`^/[a-z0-9/._-]+$`)
	versionRe  = regexp.MustCompile(`^[0-9]\.[0-9]$`)
	proxyRe    = regexp.MustCompile(`^127\.0\.0\.1:[1-9][0-9]{3,4}$`)
	certNameRe = regexp.MustCompile(`^(zone|host)-([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
)

var siteTemplate = template.Must(template.New("site").Funcs(template.FuncMap{"join": func(h []string) string { return strings.Join(h, " ") }}).Parse(`# Managed by the CloudOps agent - do not edit. Application: {{.Slug}}{{if .Suspended}} (suspended){{end}}
{{- define "body"}}{{if .Suspended}}
    # Suspended: a neutral page with 503 for every request; nothing reaches PHP.
    root {{.SuspendedRoot}};
    charset utf-8;
    server_tokens off;
    access_log {{.LogDir}}/{{.Slug}}-access.log;
    error_log {{.LogDir}}/{{.Slug}}-error.log;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Retry-After "3600" always;
    error_page 503 /index.html;
    location = /index.html {
        internal;
    }
    location / {
        return 503;
    }
{{else if eq .Type "static"}}
    # A static website: files only; nothing reaches PHP.
    root {{.Root}};
    index index.html;
    charset utf-8;
    server_tokens off;
    disable_symlinks if_not_owner;

    access_log {{.LogDir}}/{{.Slug}}-access.log;
    error_log {{.LogDir}}/{{.Slug}}-error.log;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;

    location ~ /\.(?!well-known) {
        deny all;
    }
    location ~ \.php$ {
        return 404;
    }
{{- if .SPAFallback}}
    # Single-page application: a path that is not a file serves index.html; a missing file
    # (a path with an extension) still answers 404.
    location ~ \.[A-Za-z0-9]+$ {
        try_files $uri =404;
    }
    location / {
        try_files $uri $uri/index.html /index.html;
    }
{{- else}}
    # /about serves about.html, else about/index.html (static exports with or without trailing
    # slashes; a Next.js export also writes an about/ folder of route data next to about.html). A
    # folder without index.html answers 404, never a listing or 403.
    location / {
        try_files $uri $uri.html $uri/index.html =404;
    }
    error_page 404 /404.html;
{{- end}}
{{else if and (or (eq .Type "nextjs") (eq .Type "node")) .Proxy}}
    # A Next.js website or a Node.js app: its own Node.js process, as the website user, on 127.0.0.1.
    charset utf-8;
    client_max_body_size 64m;
    server_tokens off;

    access_log {{.LogDir}}/{{.Slug}}-access.log;
    error_log {{.LogDir}}/{{.Slug}}-error.log;

    add_header X-Content-Type-Options "nosniff" always;

    location ~ /\.(?!well-known) {
        deny all;
    }
    location / {
        proxy_pass http://{{.Proxy}};
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
        proxy_connect_timeout 5s;
        proxy_read_timeout 60s;
        proxy_send_timeout 60s;
    }
{{else if or (eq .Type "nextjs") (eq .Type "node")}}
    # A Next.js website or a Node.js app before its first deployment: the placeholder page.
    root {{.Root}};
    index index.html;
    server_tokens off;
    access_log {{.LogDir}}/{{.Slug}}-access.log;
    error_log {{.LogDir}}/{{.Slug}}-error.log;
    location / {
        try_files $uri $uri/ /index.html;
    }
{{else}}
    root {{.Root}};
    index index.php index.html;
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
{{end}}{{end}}{{end}}
{{if .Plain}}server {
    listen 80;
    listen [::]:80;
    server_name {{join .Plain}};
{{- template "body" .}}}
{{end}}{{if .Secure}}
# Hostnames with a certificate: HTTP only redirects to HTTPS.
server {
    listen 80;
    listen [::]:80;
    server_name {{join .Secure}};
    server_tokens off;
    location / {
        return 301 https://$host$request_uri;
    }
}
{{range .TLS}}
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {{join .Hostnames}};
    ssl_certificate {{.Cert}};
    ssl_certificate_key {{.Key}};
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:cloudops_tls:10m;
    ssl_session_timeout 1d;
    add_header Strict-Transport-Security "max-age=31536000" always;
{{- if .Proxied}}
    # Proxied through Cloudflare: the client address comes from CF-Connecting-IP, and only when
    # the connection itself comes from Cloudflare's published ranges.
    include {{$.RealIP}};
{{- end}}
{{- template "body" $}}}
{{end}}{{end}}`))

// RenderSite renders the HTTP site of an application.
func RenderSite(p SiteParams) ([]byte, error) {
	if !slugRe.MatchString(p.Slug) || !pathRe.MatchString(p.AppDir) || !pathRe.MatchString(p.Socket) ||
		!versionRe.MatchString(p.PHPVersion) || !slices.Contains([]string{"laravel", "php", "static", "nextjs", "node"}, p.Type) || len(p.Hostnames) == 0 {
		return nil, errors.New("nginx: invalid site parameters")
	}
	if p.Proxy != "" && ((p.Type != "nextjs" && p.Type != "node") || !proxyRe.MatchString(p.Proxy)) {
		return nil, errors.New("nginx: invalid proxy address")
	}
	if (p.Type == "laravel" || p.Type == "php") && p.DocumentRoot != "public" && p.DocumentRoot != "." {
		return nil, errors.New("nginx: invalid document root")
	}
	for _, h := range p.Hostnames {
		if !hostnameRe.MatchString(h) {
			return nil, errors.New("nginx: invalid hostname")
		}
	}
	root := p.AppDir + "/current"
	switch p.DocumentRoot {
	case "public", "dist", "out", "build":
		root += "/" + p.DocumentRoot
	case ".":
	default:
		return nil, errors.New("nginx: invalid document root")
	}
	if p.Type == "nextjs" || p.Type == "node" {
		root = p.AppDir + "/current" // the placeholder page, until the runtime serves
	}
	logDir, certDir := or(p.LogDir, LogDir), or(p.CertDir, CertDir)
	type tlsServer struct {
		Hostnames []string
		Cert, Key string
		Proxied   bool
	}
	var plain, secure []string
	var tls []*tlsServer
	byCert := map[string]*tlsServer{}
	for _, h := range p.Hostnames {
		c, ok := p.Certs[h]
		if !ok {
			plain = append(plain, h)
			continue
		}
		if !certNameRe.MatchString(c.Name) {
			return nil, errors.New("nginx: invalid certificate name")
		}
		secure = append(secure, h)
		key := c.Name + "|" + strconv.FormatBool(c.Proxied)
		srv := byCert[key]
		if srv == nil {
			d := certDir + "/" + c.Name + "/live"
			srv = &tlsServer{Cert: d + "/cert.pem", Key: d + "/key.pem", Proxied: c.Proxied}
			byCert[key] = srv
			tls = append(tls, srv)
		}
		srv.Hostnames = append(srv.Hostnames, h)
	}
	for h := range p.Certs {
		if !slices.Contains(p.Hostnames, h) {
			return nil, errors.New("nginx: a certificate for a hostname the application does not have")
		}
	}
	var buf bytes.Buffer
	err := siteTemplate.Execute(&buf, struct {
		SiteParams
		Root, LogDir, RealIP, SuspendedRoot string
		Plain, Secure                       []string
		TLS                                 []*tlsServer
	}{p, root, logDir, RealIPConf, SuspendedRoot, plain, secure, tls})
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
