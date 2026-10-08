// Package workers manages an application's Laravel queue workers (systemd) and its scheduler
// entry (cron), both running as the application user, never as root.
//
//	/etc/systemd/system/cloudops-<slug>-worker@.service   template; instances @1..@4
//	/etc/cron.d/cloudops-<slug>                            schedule:run every minute
//
// Only these CloudOps-written units are ever started, stopped or restarted, by exact name.
package workers

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"text/template"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Limits.
const (
	MaxWorkers = 4
	JobTimeout = 300 // seconds a job may run; stopping a worker waits for it
	Systemctl  = "/usr/bin/systemctl"
)

var (
	slugRe  = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
	queueRe = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,31}$`) // contracts: queueName
	verRe   = regexp.MustCompile(`^[0-9]\.[0-9]$`)
)

// Manager writes the units and the cron entry and drives systemctl.
type Manager struct {
	Runner  system.Runner
	FS      fsx.FS
	UnitDir string // default /etc/systemd/system
	CronDir string // default /etc/cron.d
	// KeepOwner leaves file ownership unchanged instead of root:root (unit tests run unprivileged).
	KeepOwner bool
}

func (m Manager) owner() (int, int) {
	if m.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

// App is what the templates need about an application.
type App struct {
	Slug       string
	PHPVersion string
	Dir        string // /srv/cloudops/apps/<slug>
}

func (a App) valid() error {
	if !slugRe.MatchString(a.Slug) || !verRe.MatchString(a.PHPVersion) || a.Dir != "/srv/cloudops/apps/"+a.Slug {
		return errors.New("workers: invalid application")
	}
	return nil
}

func or(v, d string) string {
	if v == "" {
		return d
	}
	return v
}

// TemplateName is the systemd template of an application's workers.
func TemplateName(slug string) string { return "cloudops-" + slug + "-worker@.service" }

// UnitName is worker instance n.
func UnitName(slug string, n int) string {
	return fmt.Sprintf("cloudops-%s-worker@%d.service", slug, n)
}

func (m Manager) templatePath(slug string) string {
	return filepath.ToSlash(filepath.Join(or(m.UnitDir, "/etc/systemd/system"), TemplateName(slug)))
}

// CronPath is the scheduler entry of an application.
func (m Manager) CronPath(slug string) string {
	return filepath.ToSlash(filepath.Join(or(m.CronDir, "/etc/cron.d"), "cloudops-"+slug))
}

var unitTemplate = template.Must(template.New("unit").Parse(`# Managed by the CloudOps agent - do not edit. Application: {{.Slug}}
[Unit]
Description=CloudOps queue worker %i of {{.Slug}} (runs as co-{{.Slug}})
After=network.target mysql.service

[Service]
Type=simple
User=co-{{.Slug}}
Group=co-{{.Slug}}
UMask=0027
WorkingDirectory={{.Dir}}/current
Environment=HOME={{.Dir}}
ExecStart=/usr/bin/php{{.PHPVersion}} {{.Dir}}/current/artisan queue:work --queue={{.Queues}} --sleep=3 --tries=3 --timeout={{.JobTimeout}} --max-time=3600 --no-interaction
Restart=always
RestartSec=3s
# queue:work finishes the job in progress on SIGTERM: a restart never drops a job.
KillSignal=SIGTERM
TimeoutStopSec={{.StopTimeout}}
NoNewPrivileges=yes
RestrictSUIDSGID=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=strict
ReadWritePaths={{.Dir}}
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
LockPersonality=yes
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
MemoryMax=512M
CPUQuota=50%
TasksMax=64
LimitNOFILE=4096

[Install]
WantedBy=multi-user.target
`))

// RenderUnit is the worker template of an application.
func RenderUnit(a App, queues []string) ([]byte, error) {
	if err := a.valid(); err != nil {
		return nil, err
	}
	if len(queues) == 0 {
		queues = []string{"default"}
	}
	for _, q := range queues {
		if !queueRe.MatchString(q) {
			return nil, errors.New("workers: invalid queue name")
		}
	}
	var b bytes.Buffer
	err := unitTemplate.Execute(&b, map[string]any{
		"Slug": a.Slug, "PHPVersion": a.PHPVersion, "Dir": a.Dir, "Queues": strings.Join(queues, ","),
		"JobTimeout": JobTimeout, "StopTimeout": JobTimeout + 30,
	})
	return b.Bytes(), err
}

var cronTemplate = template.Must(template.New("cron").Parse(`# Managed by the CloudOps agent - do not edit. Application: {{.Slug}}
# The Laravel scheduler, every minute, as the application user.
SHELL=/bin/sh
PATH=/usr/bin:/bin
* * * * * co-{{.Slug}} cd {{.Dir}}/current && /usr/bin/php{{.PHPVersion}} artisan schedule:run --no-interaction >> {{.Dir}}/logs/scheduler.log 2>&1
`))

// RenderCron is the scheduler entry of an application.
func RenderCron(a App) ([]byte, error) {
	if err := a.valid(); err != nil {
		return nil, err
	}
	var b bytes.Buffer
	err := cronTemplate.Execute(&b, a)
	return b.Bytes(), err
}

func (m Manager) systemctl(ctx context.Context, args ...string) (system.Result, error) {
	return m.Runner.Run(ctx, system.Cmd{Path: Systemctl, Args: args, Timeout: 90 * time.Second})
}

func (m Manager) must(ctx context.Context, args ...string) error {
	res, err := m.systemctl(ctx, args...)
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("workers: systemctl %s failed", args[0])
	}
	return nil
}

// Apply runs exactly count workers (0 stops them and removes the template) and returns how many
// are active. A changed template (other queues, other PHP version) restarts the running ones.
func (m Manager) Apply(ctx context.Context, a App, count int, queues []string) (int, error) {
	if err := a.valid(); err != nil {
		return 0, err
	}
	if count < 0 || count > MaxWorkers {
		return 0, errors.New("workers: count out of range")
	}
	path := m.templatePath(a.Slug)
	changed := false
	if count > 0 {
		unit, err := RenderUnit(a, queues)
		if err != nil {
			return 0, err
		}
		if old, err := os.ReadFile(path); err != nil || !bytes.Equal(old, unit) {
			uid, gid := m.owner()
			if err := m.FS.WriteFileAtomic(path, unit, 0o644, uid, gid); err != nil {
				return 0, err
			}
			changed = true
			if err := m.must(ctx, "daemon-reload"); err != nil {
				return 0, err
			}
		}
	}
	for n := count + 1; n <= MaxWorkers; n++ {
		// Not loaded or already gone is fine: the goal is "not running, not enabled".
		_, _ = m.systemctl(ctx, "disable", "--now", UnitName(a.Slug, n))
	}
	for n := 1; n <= count; n++ {
		if err := m.must(ctx, "enable", "--now", UnitName(a.Slug, n)); err != nil {
			return 0, err
		}
		if changed {
			_, _ = m.systemctl(ctx, "restart", "--no-block", UnitName(a.Slug, n))
		}
	}
	if count == 0 {
		if _, err := os.Lstat(path); err == nil {
			if err := m.FS.Remove(path); err != nil {
				return 0, err
			}
			if err := m.must(ctx, "daemon-reload"); err != nil {
				return 0, err
			}
		}
		return 0, nil
	}
	return m.waitActive(ctx, a.Slug, count), nil
}

func (m Manager) waitActive(ctx context.Context, slug string, count int) int {
	active := 0
	for deadline := time.Now().Add(10 * time.Second); time.Now().Before(deadline); {
		active = 0
		for _, u := range m.Status(ctx, slug, count) {
			if u.Active == "active" {
				active++
			}
		}
		if active == count {
			break
		}
		time.Sleep(250 * time.Millisecond)
	}
	return active
}

// Restart asks each worker to restart; each finishes its current job first (no waiting here).
func (m Manager) Restart(ctx context.Context, slug string, count int) (int, error) {
	if !slugRe.MatchString(slug) {
		return 0, errors.New("workers: invalid slug")
	}
	n := 0
	for i := 1; i <= count && i <= MaxWorkers; i++ {
		if err := m.must(ctx, "restart", "--no-block", UnitName(slug, i)); err != nil {
			return n, err
		}
		n++
	}
	return n, nil
}

// Unit is the state of one worker unit.
type Unit struct {
	Unit   string `json:"unit"`
	Active string `json:"active"`
}

// Status reports the ActiveState of each configured worker.
func (m Manager) Status(ctx context.Context, slug string, count int) []Unit {
	out := []Unit{}
	for i := 1; i <= count && i <= MaxWorkers; i++ {
		name := UnitName(slug, i)
		state := "unknown"
		if res, err := m.systemctl(ctx, "show", "--property=ActiveState", "--value", name); err == nil && res.ExitCode == 0 {
			if s := strings.TrimSpace(string(res.Stdout)); s != "" && len(s) <= 20 {
				state = s
			}
		}
		out = append(out, Unit{Unit: name, Active: state})
	}
	return out
}

// Scheduler writes (enabled) or removes the cron entry. cron reads /etc/cron.d by itself.
func (m Manager) Scheduler(a App, enabled bool) error {
	if err := a.valid(); err != nil {
		return err
	}
	path := m.CronPath(a.Slug)
	if !enabled {
		if _, err := os.Lstat(path); errors.Is(err, os.ErrNotExist) {
			return nil
		}
		return m.FS.Remove(path)
	}
	entry, err := RenderCron(a)
	if err != nil {
		return err
	}
	// cron ignores a file that is group- or world-writable: 0644, root.
	uid, gid := m.owner()
	return m.FS.WriteFileAtomic(path, entry, 0o644, uid, gid)
}

// SchedulerEnabled reports whether the cron entry exists.
func (m Manager) SchedulerEnabled(slug string) bool {
	_, err := os.Lstat(m.CronPath(slug))
	return err == nil
}
