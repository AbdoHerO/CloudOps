package ops

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/phpfpm"
)

// LogrotateDir holds one CloudOps entry per application (contracts/ownership.json).
const LogrotateDir = "/etc/logrotate.d"

func (d *Deps) siteParams(a apps.Application) nginx.SiteParams {
	var certs map[string]nginx.SiteCert
	for h, c := range a.TLS {
		if c.Certificate == "" {
			continue // a record from before managed certificates: refreshed at start
		}
		if certs == nil {
			certs = map[string]nginx.SiteCert{}
		}
		certs[h] = nginx.SiteCert{Name: c.Certificate, Proxied: c.Method == "origin_ca"} // Origin CA: proxied through Cloudflare
	}
	return nginx.SiteParams{Slug: a.Slug, Hostnames: a.Hostnames, AppDir: d.appDir(a.Slug), DocumentRoot: a.DocumentRoot,
		PHPVersion: a.PHPVersion, Type: a.Type, Socket: d.FPM.Socket(a.PHPVersion, a.Slug), Certs: certs, Suspended: a.Suspended,
		SPAFallback: a.SPAFallback && a.Type == apps.TypeStatic, Proxy: proxyOf(a)}
}

// proxyOf is where Nginx sends a Next.js website's requests: its active slot, once deployed.
func proxyOf(a apps.Application) string {
	if a.Type != apps.TypeNextJS || a.Runtime == nil || a.Runtime.ActiveSlot == "" {
		return ""
	}
	return fmt.Sprintf("127.0.0.1:%d", a.Runtime.SlotPort(a.Runtime.ActiveSlot))
}

func (d *Deps) pool(a apps.Application) phpfpm.Pool {
	return phpfpm.Pool{Version: a.PHPVersion, Slug: a.Slug, User: a.LinuxUser, AppDir: d.appDir(a.Slug)}
}

func logrotatePath(slug string) string { return LogrotateDir + "/cloudops-" + slug }

// renderLogrotate rotates the logs the application itself writes. logrotate opens them as the
// application user (su), so a log swapped for a symlink can only reach the application's own files.
func renderLogrotate(slug, appDir string) []byte {
	return []byte(fmt.Sprintf(`# Managed by the CloudOps agent - do not edit. Application: %[1]s
# Logs the application writes itself, rotated as the application user.
%[2]s/logs/php-error.log %[2]s/logs/scheduler.log %[2]s/shared/storage/logs/*.log {
	su co-%[1]s co-%[1]s
	weekly
	rotate 8
	maxsize 50M
	missingok
	notifempty
	compress
	delaycompress
	copytruncate
}
`, slug, appDir))
}

func (d *Deps) writeLogrotate(a apps.Application) error {
	if !apps.SlugRe.MatchString(a.Slug) {
		return errors.New("logrotate: invalid slug")
	}
	content := renderLogrotate(a.Slug, d.appDir(a.Slug))
	if old, err := os.ReadFile(logrotatePath(a.Slug)); err == nil && bytes.Equal(old, content) {
		return nil
	}
	return d.FS.WriteFileAtomic(logrotatePath(a.Slug), content, 0o644, 0, 0)
}

func (d *Deps) removeLogrotate(slug string) error {
	if _, err := os.Lstat(logrotatePath(slug)); errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	return d.FS.Remove(logrotatePath(slug))
}

// RefreshApplications brings every application's pool, site and logrotate entry to what this
// agent version renders (agent 0.6.0 moved the logs root opens out of application directories).
// A file is applied only when it differs, through the usual php-fpm --test and nginx -t gates.
func (d *Deps) RefreshApplications(ctx context.Context) []string {
	d.appMu.Lock()
	defer d.appMu.Unlock()
	list, err := d.Apps.List()
	if err != nil {
		return []string{"refresh: the application registry could not be read"}
	}
	var report []string
	versions := map[string]bool{}
	for _, a := range list {
		if a.RunsPHP() && !versions[a.PHPVersion] {
			versions[a.PHPVersion] = true
			if err := d.FPM.EnsureMaster(ctx, a.PHPVersion); err != nil {
				report = append(report, outcome("php "+a.PHPVersion+" master unit", err))
			}
		}
	}
	// Each hostname is served by the live certificate covering it (nothing is issued here: the
	// daily tls.renew run and application changes do that).
	live, _ := d.CertStore.List()
	httpsReady := false
	for i, a := range list {
		next := a
		next.TLS = assignTLS(a.Hostnames, live)
		if !sameTLS(a.TLS, next.TLS) {
			if err := d.Apps.Put(next); err != nil {
				report = append(report, outcome(a.Slug+": certificates", err))
				continue
			}
			list[i] = next
		}
		if len(next.TLS) > 0 && !httpsReady {
			if err := d.prepareHTTPS(ctx); err != nil {
				report = append(report, outcome("https prerequisites", err))
			}
			httpsReady = true
		}
	}
	for _, a := range list {
		pool := d.pool(a)
		if want, err := phpfpm.RenderPool(d.FPM, pool); err == nil && a.RunsPHP() {
			if have, _ := os.ReadFile(d.FPM.PoolPath(a.PHPVersion, a.Slug)); !bytes.Equal(have, want) {
				report = append(report, outcome(a.Slug+": php-fpm pool", d.FPM.ApplyPool(ctx, pool)))
			}
		}
		if want, err := nginx.RenderSite(d.siteParams(a)); err == nil {
			if have, _ := os.ReadFile(d.Nginx.SitePath(a.Slug)); !bytes.Equal(have, want) {
				report = append(report, outcome(a.Slug+": nginx site", d.Nginx.ApplySite(ctx, a.Slug, want)))
			}
		}
		if err := d.writeLogrotate(a); err != nil {
			report = append(report, outcome(a.Slug+": logrotate", err))
		}
		if a.Type == apps.TypeNextJS && a.Runtime != nil {
			if changed, err := d.Node.EnsureUnits(ctx, d.nodeApp(a)); err != nil || changed {
				report = append(report, outcome(a.Slug+": runtime units", err))
			}
		}
		// Logs that root processes used to open inside the application directory (before 0.6.0).
		for _, old := range []string{"nginx-access.log", "nginx-error.log", "php-slow.log"} {
			p := d.appDir(a.Slug) + "/logs/" + old
			if fi, err := os.Lstat(p); err == nil && fi.Mode().IsRegular() {
				if st, ok := statOwner(fi); ok && st == 0 {
					_ = d.FS.Remove(p)
				}
			}
		}
	}
	if msg := d.reconcileParked(ctx); msg != "" {
		report = append(report, msg)
	}
	return report
}

func outcome(what string, err error) string {
	if err != nil {
		return what + ": FAILED (" + err.Error() + ")"
	}
	return what + ": updated"
}

// removeAppLogs deletes the logs that root processes wrote for an application outside its
// directory (nginx.LogDir and the PHP-FPM slow log), rotated copies included. The patterns end
// in the log's own name, so another application's slug that starts with this one never matches.
func (d *Deps) removeAppLogs(slug string) ([]string, error) {
	var removed []string
	for _, pattern := range []string{
		nginx.LogDir + "/" + slug + "-access.log*",
		nginx.LogDir + "/" + slug + "-error.log*",
		d.FPM.SlowLogDir() + "/" + slug + "-slow.log*",
	} {
		matches, err := filepath.Glob(pattern)
		if err != nil {
			return removed, err
		}
		for _, m := range matches {
			if err := d.FS.Remove(m); err != nil && !errors.Is(err, fs.ErrNotExist) {
				return removed, err
			}
			removed = append(removed, m)
		}
	}
	return removed, nil
}
