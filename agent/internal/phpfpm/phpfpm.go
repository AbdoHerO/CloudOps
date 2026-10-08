// Package phpfpm manages CloudOps' own PHP-FPM masters (D-05), one per PHP version, and one
// pool per application. The distro php<ver>-fpm.service is never used or touched.
//
//	/etc/cloudops/php/<ver>/php-fpm.conf               master configuration
//	/etc/cloudops/php/<ver>/pool.d/<slug>.conf         pool, runs as co-<slug>
//	/run/cloudops/php/<ver>/<slug>.sock                socket, www-data 0660
//	/etc/systemd/system/cloudops-php<ver>-fpm.service  the master's unit
package phpfpm

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"text/template"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

const systemctl = "/usr/bin/systemctl"

var (
	versionRe = regexp.MustCompile(`^[0-9]\.[0-9]$`)
	slugRe    = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
)

// Manager manages the masters and pools.
type Manager struct {
	Runner  system.Runner
	FS      fsx.FS
	EtcDir  string // default /etc/cloudops/php
	RunDir  string // default /run/cloudops/php
	UnitDir string // default /etc/systemd/system
	LogDir  string // default /var/log/cloudops
}

func (m Manager) etc(v string) string {
	return filepath.ToSlash(filepath.Join(or(m.EtcDir, "/etc/cloudops/php"), v))
}
func (m Manager) run(v string) string {
	return filepath.ToSlash(filepath.Join(or(m.RunDir, "/run/cloudops/php"), v))
}
func or(v, d string) string {
	if v == "" {
		return d
	}
	return v
}

// Unit is the master's systemd unit name.
func Unit(v string) string { return "cloudops-php" + v + "-fpm.service" }

// Binary is the PHP-FPM binary of a version.
func Binary(v string) string { return "/usr/sbin/php-fpm" + v }

// Socket is the pool socket of slug.
func (m Manager) Socket(v, slug string) string {
	return filepath.ToSlash(filepath.Join(m.run(v), slug+".sock"))
}

// PoolPath is the pool file of slug.
func (m Manager) PoolPath(v, slug string) string {
	return filepath.ToSlash(filepath.Join(m.etc(v), "pool.d", slug+".conf"))
}

func (m Manager) confPath(v string) string { return m.etc(v) + "/php-fpm.conf" }
func (m Manager) unitPath(v string) string {
	return filepath.ToSlash(filepath.Join(or(m.UnitDir, "/etc/systemd/system"), Unit(v)))
}

var masterTemplate = template.Must(template.New("master").Parse(`; Managed by the CloudOps agent - do not edit.
; CloudOps PHP {{.V}} FPM master (D-05). Separate from the distro php{{.V}}-fpm.service.
[global]
pid = {{.Run}}/php-fpm.pid
error_log = {{.Log}}/php{{.V}}-fpm.log
daemonize = no
process_control_timeout = 30s
emergency_restart_threshold = 10
emergency_restart_interval = 1m
include = {{.Etc}}/pool.d/*.conf
`))

var unitTemplate = template.Must(template.New("unit").Parse(`# Managed by the CloudOps agent - do not edit.
[Unit]
Description=CloudOps PHP {{.V}} FPM master (CloudOps-owned pools only)
After=network.target

[Service]
Type=notify
ExecStartPre={{.Bin}} --test --fpm-config {{.Conf}}
ExecStart={{.Bin}} --nodaemonize --fpm-config {{.Conf}}
ExecReload={{.Bin}} --test --fpm-config {{.Conf}}
ExecReload=/bin/kill -USR2 $MAINPID
RuntimeDirectory=cloudops/php/{{.V}}
RuntimeDirectoryMode=0755
Restart=on-failure
RestartSec=2s
PrivateTmp=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
# Every application's pool together: the host keeps room for the services CloudForge runs.
MemoryMax={{.MemoryMax}}
CPUQuota=180%
TasksMax=2048
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
`))

var poolTemplate = template.Must(template.New("pool").Parse(`; Managed by the CloudOps agent - do not edit. Application: {{.Slug}}
[{{.Slug}}]
user = {{.User}}
group = {{.User}}
listen = {{.Socket}}
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = ondemand
pm.max_children = {{.MaxChildren}}
pm.process_idle_timeout = 10s
pm.max_requests = 500
request_terminate_timeout = 60s
request_slowlog_timeout = 5s
slowlog = {{.LogDir}}/{{.Slug}}-slow.log
catch_workers_output = yes
decorate_workers_output = no
clear_env = yes
security.limit_extensions = .php

php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[error_log] = {{.App}}/logs/php-error.log
php_admin_value[open_basedir] = {{.App}}/
php_admin_value[upload_tmp_dir] = {{.App}}/tmp
php_admin_value[sys_temp_dir] = {{.App}}/tmp
php_admin_value[session.save_path] = {{.App}}/tmp
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 16M
php_admin_value[post_max_size] = 16M
php_admin_value[max_execution_time] = 60
`))

// Pool describes one application pool.
type Pool struct {
	Version string
	Slug    string
	User    string // co-<slug>
	AppDir  string // /srv/cloudops/apps/<slug>
}

func render(t *template.Template, data any) ([]byte, error) {
	var b bytes.Buffer
	err := t.Execute(&b, data)
	return b.Bytes(), err
}

// EnsureMaster writes the master configuration and unit for version v.
func (m Manager) EnsureMaster(ctx context.Context, v string) error {
	if !versionRe.MatchString(v) {
		return errors.New("phpfpm: invalid version")
	}
	if err := m.FS.MkdirAll(m.SlowLogDir(), 0o750, 0, 0); err != nil {
		return err
	}
	if err := m.FS.MkdirAll(m.etc(v)+"/pool.d", 0o755, 0, 0); err != nil {
		return err
	}
	conf, err := render(masterTemplate, map[string]string{"V": v, "Run": m.run(v), "Etc": m.etc(v), "Log": or(m.LogDir, "/var/log/cloudops")})
	if err != nil {
		return err
	}
	if err := writeIfChanged(m.FS, m.confPath(v), conf, 0o644); err != nil {
		return err
	}
	unit, err := render(unitTemplate, map[string]string{"V": v, "Bin": Binary(v), "Conf": m.confPath(v), "MemoryMax": "6G"})
	if err != nil {
		return err
	}
	if b, err := os.ReadFile(m.unitPath(v)); err == nil && bytes.Equal(b, unit) {
		return nil
	}
	if err := m.FS.WriteFileAtomic(m.unitPath(v), unit, 0o644, 0, 0); err != nil {
		return err
	}
	return m.systemctl(ctx, "daemon-reload")
}

func writeIfChanged(f fsx.FS, p string, data []byte, mode fs.FileMode) error {
	if b, err := os.ReadFile(p); err == nil && bytes.Equal(b, data) {
		return nil
	}
	return f.WriteFileAtomic(p, data, mode, 0, 0)
}

// Capacity figures (system.capacity.read): every pool may run this many PHP processes, and the
// master of a PHP version (all its pools together) may use this much memory.
const (
	MaxChildrenPerPool = 5
	MasterMemoryMax    = 6 << 30
)

// SlowLogDir holds the PHP-FPM slow logs (<LogDir>/php). The master runs as root and opens
// slowlog itself, so it never lives in a directory an application can write (see nginx.LogDir).
func (m Manager) SlowLogDir() string { return or(m.LogDir, "/var/log/cloudops") + "/php" }

// RenderPool renders the pool of p.
func RenderPool(m Manager, p Pool) ([]byte, error) {
	return render(poolTemplate, map[string]string{"Slug": p.Slug, "User": p.User, "Socket": m.Socket(p.Version, p.Slug), "App": p.AppDir,
		"LogDir": m.SlowLogDir(), "MaxChildren": strconv.Itoa(MaxChildrenPerPool)})
}

// ApplyPool writes the pool of p, validates the master configuration, and starts or gracefully
// reloads the master. On a failed validation the previous pool file is restored.
func (m Manager) ApplyPool(ctx context.Context, p Pool) error {
	if !versionRe.MatchString(p.Version) || !slugRe.MatchString(p.Slug) || p.User != "co-"+p.Slug ||
		p.AppDir != "/srv/cloudops/apps/"+p.Slug {
		return errors.New("phpfpm: invalid pool parameters")
	}
	if err := m.EnsureMaster(ctx, p.Version); err != nil {
		return err
	}
	content, err := RenderPool(m, p)
	if err != nil {
		return err
	}
	path := m.PoolPath(p.Version, p.Slug)
	prev, readErr := os.ReadFile(path)
	if err := m.FS.WriteFileAtomic(path, content, 0o644, 0, 0); err != nil {
		return err
	}
	if err := m.test(ctx, p.Version); err != nil {
		if readErr == nil {
			_ = m.FS.WriteFileAtomic(path, prev, 0o644, 0, 0)
		} else {
			_ = m.FS.Remove(path)
		}
		return err
	}
	if err := m.startOrReload(ctx, p.Version); err != nil {
		return err
	}
	return waitFor(func() bool { return isSocket(m.Socket(p.Version, p.Slug)) }, 10*time.Second)
}

// RemovePool removes a pool. The master is stopped and disabled when no pool is left.
func (m Manager) RemovePool(ctx context.Context, v, slug string) error {
	path := m.PoolPath(v, slug)
	if _, err := os.Stat(path); errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err := m.FS.Remove(path); err != nil {
		return err
	}
	pools, _ := filepath.Glob(m.etc(v) + "/pool.d/*.conf")
	if len(pools) == 0 {
		return m.systemctl(ctx, "disable", "--now", Unit(v))
	}
	if err := m.test(ctx, v); err != nil {
		return err
	}
	if err := m.systemctl(ctx, "reload", Unit(v)); err != nil {
		return err
	}
	if waitFor(func() bool { return !isSocket(m.Socket(v, slug)) }, 5*time.Second) != nil {
		return m.FS.Remove(m.Socket(v, slug)) // a stale socket file of the removed pool
	}
	return nil
}

// Reload gracefully reloads the master of v.
func (m Manager) Reload(ctx context.Context, v string) error {
	return m.systemctl(ctx, "reload", Unit(v))
}

func (m Manager) test(ctx context.Context, v string) error {
	res, err := m.Runner.Run(ctx, system.Cmd{Path: Binary(v), Args: []string{"--test", "--fpm-config", m.confPath(v)}, Timeout: 30 * time.Second})
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("phpfpm: configuration test failed: %s", lastLine(res.Stderr))
	}
	return nil
}

func (m Manager) startOrReload(ctx context.Context, v string) error {
	res, err := m.Runner.Run(ctx, system.Cmd{Path: systemctl, Args: []string{"is-active", Unit(v)}})
	if err == nil && strings.TrimSpace(string(res.Stdout)) == "active" {
		return m.systemctl(ctx, "reload", Unit(v))
	}
	return m.systemctl(ctx, "enable", "--now", Unit(v))
}

func (m Manager) systemctl(ctx context.Context, args ...string) error {
	res, err := m.Runner.Run(ctx, system.Cmd{Path: systemctl, Args: args, Timeout: 90 * time.Second})
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("phpfpm: systemctl %s failed: %s", args[0], lastLine(res.Stderr))
	}
	return nil
}

func isSocket(p string) bool {
	fi, err := os.Stat(p)
	return err == nil && fi.Mode()&fs.ModeSocket != 0
}

func waitFor(cond func() bool, max time.Duration) error {
	deadline := time.Now().Add(max)
	for !cond() {
		if time.Now().After(deadline) {
			return errors.New("phpfpm: timed out waiting for the pool socket")
		}
		time.Sleep(100 * time.Millisecond)
	}
	return nil
}

func lastLine(b []byte) string {
	s := strings.TrimSpace(string(b))
	if i := strings.LastIndexByte(s, '\n'); i >= 0 {
		s = s[i+1:]
	}
	if len(s) > 300 {
		s = s[:300]
	}
	return s
}
