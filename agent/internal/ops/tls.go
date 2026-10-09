package ops

// HTTPS for CloudOps hostnames: managed domains, certificate coverage and renewal.
//
// The owner registers a managed domain once (tls.zone.add). CloudOps then keeps one certificate
// for the domain and its first-level wildcard (example.com, *.example.com), shared by every
// application hostname it covers, and a certificate of its own for a hostname deeper than that
// (a.b.example.com). Creating an application or changing its hostnames maps each hostname to the
// certificate that covers it, issuing one first when needed: HTTPS needs no further step. A
// hostname outside every managed domain stays on HTTP; it is never given a certificate that does
// not cover it.
//
// tls.renew (daily, cloudops-tls-renew.timer) renews every certificate within renew_before days
// of its end. A certificate in use is switched under the Nginx lock and kept only when nginx -t
// accepts it; otherwise the previous version is put back and keeps serving. Results go to
// /var/log/cloudops/tls.log and /var/lib/cloudops/tls/last-run.json; nothing secret is logged.

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/certs"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// MaxZones is the most managed domains one server keeps.
const MaxZones = 20

var zoneRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)

// tlsResult is what happened to one certificate or one application's site.
type tlsResult struct {
	Certificate string `json:"certificate,omitempty"`
	Application string `json:"application,omitempty"`
	Action      string `json:"action"` // valid issued renewed failed removed site_updated site_failed
	NotAfter    string `json:"not_after,omitempty"`
	Detail      string `json:"detail,omitempty"`
}

// tlsRun is one renewal run, kept as the last run.
type tlsRun struct {
	At      string      `json:"at"`
	Trigger string      `json:"trigger"`
	Failed  int         `json:"failed"`
	Results []tlsResult `json:"results"`
}

func (d *Deps) tlsDir() string       { return d.Config.StateDir + "/tls" }
func (d *Deps) tlsZonesPath() string { return d.tlsDir() + "/zones.json" }
func (d *Deps) tlsRunPath() string   { return d.tlsDir() + "/last-run.json" }
func (d *Deps) tlsLogPath() string {
	return filepath.ToSlash(filepath.Dir(d.Config.AuditLog)) + "/tls.log"
}

func (d *Deps) renewBefore() time.Duration {
	days := d.Config.TLSRenewBeforeDays
	if days <= 0 {
		days = 30
	}
	return time.Duration(days) * 24 * time.Hour
}

func (d *Deps) loadZones() ([]string, error) {
	b, err := os.ReadFile(d.tlsZonesPath())
	if errors.Is(err, fs.ErrNotExist) {
		return []string{}, nil
	}
	if err != nil {
		return nil, err
	}
	var z struct {
		Zones []string `json:"zones"`
	}
	if err := json.Unmarshal(b, &z); err != nil {
		return nil, err
	}
	out := []string{}
	for _, zone := range z.Zones {
		if zoneRe.MatchString(zone) && !slices.Contains(out, zone) {
			out = append(out, zone)
		}
	}
	return out, nil
}

// stateOwner is root, except in unit tests.
func (d *Deps) stateOwner() (int, int) {
	if d.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

func (d *Deps) saveZones(zones []string) error {
	uid, gid := d.stateOwner()
	if err := d.FS.MkdirAll(d.tlsDir(), 0o755, uid, gid); err != nil {
		return err
	}
	b, _ := json.MarshalIndent(map[string]any{"zones": zones}, "", "  ")
	return d.FS.WriteFileAtomic(d.tlsZonesPath(), append(b, '\n'), 0o644, uid, gid)
}

// zoneOf is the managed domain hostname belongs to (the longest match), or "".
func zoneOf(hostname string, zones []string) string {
	best := ""
	for _, z := range zones {
		if certs.InZone(hostname, z) && len(z) > len(best) {
			best = z
		}
	}
	return best
}

// certFor is the certificate a hostname under zone needs: the zone certificate when its names
// cover the hostname, the hostname's own otherwise.
func certFor(hostname, zone string) (string, []string) {
	if certs.Covers(certs.ZoneNames(zone), hostname) {
		return certs.ZoneCertName(zone), certs.ZoneNames(zone)
	}
	return certs.HostCertName(hostname), []string{hostname}
}

// desiredCerts are every certificate the managed domains and the applications' hostnames need.
func desiredCerts(zones []string, list []apps.Application) map[string][]string {
	want := map[string][]string{}
	for _, z := range zones {
		want[certs.ZoneCertName(z)] = certs.ZoneNames(z)
	}
	for _, a := range list {
		for _, h := range a.Hostnames {
			if z := zoneOf(h, zones); z != "" {
				name, names := certFor(h, z)
				want[name] = names
			}
		}
	}
	return want
}

// assignTLS maps each hostname to the live certificate covering it (a zone certificate first),
// and leaves out a hostname no live certificate covers: it stays on HTTP.
func assignTLS(hostnames []string, live []certs.Cert) map[string]apps.Certificate {
	var out map[string]apps.Certificate
	for _, h := range hostnames {
		var pick *certs.Cert
		for i := range live {
			c := &live[i]
			if !certs.Covers(c.Names, h) {
				continue
			}
			if pick == nil || (strings.HasPrefix(c.Name, "zone-") && !strings.HasPrefix(pick.Name, "zone-")) {
				pick = c
			}
		}
		if pick == nil {
			continue
		}
		if out == nil {
			out = map[string]apps.Certificate{}
		}
		out[h] = apps.Certificate{Method: "origin_ca", NotAfter: pick.NotAfter.UTC().Format(time.RFC3339), Certificate: pick.Name}
	}
	return out
}

func sameTLS(a, b map[string]apps.Certificate) bool {
	if len(a) != len(b) {
		return false
	}
	for h, c := range a {
		if b[h] != c {
			return false
		}
	}
	return true
}

// certReferenced reports whether any CloudOps site file loads certificate name.
func (d *Deps) certReferenced(name string) bool {
	return d.Nginx.References(d.CertStore.Directory(name))
}

// certsInUse are the certificates application sites reference.
func certsInUse(list []apps.Application) map[string]bool {
	used := map[string]bool{}
	for _, a := range list {
		for _, c := range a.TLS {
			if c.Certificate != "" {
				used[c.Certificate] = true
			}
		}
	}
	return used
}

func certFailure(err error) string {
	switch {
	case errors.Is(err, certs.ErrNoToken):
		return "no Cloudflare token on the server (/etc/cloudops/cloudflare-token)"
	case errors.Is(err, certs.ErrBadToken):
		return "the Cloudflare token file must be root's, mode 0600, the token only"
	case errors.Is(err, certs.ErrRefused):
		return "Cloudflare refused the certificate (the token needs SSL and Certificates: Edit on this zone)"
	case errors.Is(err, certs.ErrInvalid):
		return "the certificate Cloudflare returned does not match the key or the names"
	case errors.Is(err, certs.ErrNames):
		return "invalid certificate names"
	}
	return "the certificate could not be issued"
}

func daysLeft(c certs.Cert, now time.Time) int {
	return int(c.NotAfter.Sub(now).Hours() / 24)
}

// ensureCert makes certificate name (for names) live and outside its renewal window, renewing
// it otherwise (always with force). A certificate in use is switched under the Nginx lock and
// kept only when nginx -t accepts it; the previous version keeps serving otherwise. A failure
// never changes the live certificate.
func (d *Deps) ensureCert(ctx context.Context, name string, names []string, inUse bool, before time.Duration, force bool) tlsResult {
	// A site that is not an application's (the panel's public site) may load it too: then the
	// switch must go through nginx -t and a reload like any certificate in use.
	inUse = inUse || d.certReferenced(name)
	cur, err := d.CertStore.Live(name)
	exists := err == nil
	now := time.Now()
	if exists && !force && certs.HasNames(cur, names) && !certs.NeedsRenewal(cur, now, before) {
		return tlsResult{Certificate: name, Action: "valid", NotAfter: cur.NotAfter.Format(time.RFC3339),
			Detail: fmt.Sprintf("%d days left", daysLeft(cur, now))}
	}
	keep := ""
	if exists {
		keep = "; the current certificate stays in use"
	}
	if d.Certs == nil {
		return tlsResult{Certificate: name, Action: "failed", Detail: "certificates are not configured on this agent" + keep}
	}
	is, err := d.Certs.Issue(ctx, names)
	if err != nil {
		return tlsResult{Certificate: name, Action: "failed", Detail: certFailure(err) + keep}
	}
	action := "issued"
	if exists {
		action = "renewed"
	}
	if inUse {
		installed := false
		err = d.Nginx.Change(ctx, func() (func() error, error) {
			version, previous, err := d.CertStore.Install(name, is)
			if err != nil {
				return nil, err
			}
			installed = true
			return func() error { return d.CertStore.Restore(name, previous, version) }, nil
		})
		switch {
		case errors.Is(err, nginx.ErrTestFailed):
			return tlsResult{Certificate: name, Action: "failed", Detail: "nginx -t rejected the new certificate; the previous one was put back and stays in use"}
		case err != nil && !installed:
			return tlsResult{Certificate: name, Action: "failed", Detail: "the new certificate could not be stored" + keep}
		case err != nil:
			return tlsResult{Certificate: name, Action: action, NotAfter: is.NotAfter.UTC().Format(time.RFC3339),
				Detail: "nginx -t accepted it but the reload failed: the next reload uses it"}
		}
	} else if _, _, err := d.CertStore.Install(name, is); err != nil {
		return tlsResult{Certificate: name, Action: "failed", Detail: "the new certificate could not be stored" + keep}
	}
	_ = d.CertStore.Prune(name)
	return tlsResult{Certificate: name, Action: action, NotAfter: is.NotAfter.UTC().Format(time.RFC3339),
		Detail: fmt.Sprintf("valid for %d days", int(time.Until(is.NotAfter).Hours()/24))}
}

// coverHostnames gives every hostname under a managed domain a live certificate, issuing the
// zone certificate or the hostname's own when needed, and returns the hostnames' TLS map. A
// hostname whose certificate could not be issued stays on HTTP (the daily run retries).
func (d *Deps) coverHostnames(ctx context.Context, hostnames []string, inUse map[string]bool) (map[string]apps.Certificate, []tlsResult) {
	zones, _ := d.loadZones()
	var results []tlsResult
	for _, h := range hostnames {
		z := zoneOf(h, zones)
		if z == "" {
			continue
		}
		live, _ := d.CertStore.List()
		if assignTLS([]string{h}, live) != nil {
			continue
		}
		name, names := certFor(h, z)
		results = append(results, d.ensureCert(ctx, name, names, inUse[name], d.renewBefore(), false))
	}
	live, _ := d.CertStore.List()
	return assignTLS(hostnames, live), results
}

// prepareHTTPS writes what every HTTPS site needs: the Cloudflare real-IP snippet and the
// HTTPS default site (unless another configuration owns port 443's default).
func (d *Deps) prepareHTTPS(ctx context.Context) error {
	if err := d.Nginx.EnsureRealIP(); err != nil {
		return err
	}
	if err := d.Nginx.EnsureHTTPSDefault(ctx); err != nil && !nginx.IsHTTPSDefaultConflict(err) {
		return err
	}
	return nil
}

// applyTLS brings every application's TLS map and site up to date with the live certificates.
// A site Nginx refuses keeps its previous version and its previous TLS map.
func (d *Deps) applyTLS(ctx context.Context, list []apps.Application) []tlsResult {
	live, _ := d.CertStore.List()
	var results []tlsResult
	prepared := false
	for _, a := range list {
		next := a
		next.TLS = assignTLS(a.Hostnames, live)
		site, err := nginx.RenderSite(d.siteParams(next))
		if err != nil {
			results = append(results, tlsResult{Application: a.Slug, Action: "site_failed", Detail: "the site could not be rendered"})
			continue
		}
		have, _ := os.ReadFile(d.Nginx.SitePath(a.Slug))
		if string(have) != string(site) {
			if len(next.TLS) > 0 && !prepared {
				if err := d.prepareHTTPS(ctx); err != nil {
					results = append(results, tlsResult{Application: a.Slug, Action: "site_failed", Detail: "the HTTPS prerequisites could not be written"})
					continue
				}
				prepared = true
			}
			if err := d.Nginx.ApplySite(ctx, a.Slug, site); err != nil {
				results = append(results, tlsResult{Application: a.Slug, Action: "site_failed", Detail: "nginx rejected the site; the previous one is still served"})
				continue
			}
			results = append(results, tlsResult{Application: a.Slug, Action: "site_updated", Detail: fmt.Sprintf("%d HTTPS hostname(s)", len(next.TLS))})
		}
		if !sameTLS(a.TLS, next.TLS) {
			if err := d.Apps.Put(next); err != nil {
				results = append(results, tlsResult{Application: a.Slug, Action: "site_failed", Detail: "the application record could not be updated"})
			}
		}
	}
	return results
}

// pruneHostCerts removes hostname certificates no application needs any more (zone
// certificates stay while their domain is managed).
func (d *Deps) pruneHostCerts() []tlsResult {
	zones, err := d.loadZones()
	if err != nil {
		return nil
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil
	}
	want, used := desiredCerts(zones, list), certsInUse(list)
	live, _ := d.CertStore.List()
	var results []tlsResult
	for _, c := range live {
		if strings.HasPrefix(c.Name, "host-") && want[c.Name] == nil && !used[c.Name] && !d.certReferenced(c.Name) {
			if err := d.CertStore.Remove(c.Name); err == nil {
				results = append(results, tlsResult{Certificate: c.Name, Action: "removed", Detail: "no application uses it"})
			}
		}
	}
	return results
}

// tlsReconcile renews or issues every needed certificate, then brings every site up to date and
// removes certificates nothing needs. The caller holds appMu.
func (d *Deps) tlsReconcile(ctx context.Context, before time.Duration, force bool) ([]tlsResult, error) {
	zones, err := d.loadZones()
	if err != nil {
		return nil, err
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil, err
	}
	want, used := desiredCerts(zones, list), certsInUse(list)
	names := make([]string, 0, len(want))
	for n := range want {
		names = append(names, n)
	}
	sort.Strings(names)
	results := []tlsResult{}
	for _, n := range names {
		results = append(results, d.ensureCert(ctx, n, want[n], used[n], before, force))
	}
	if list, err = d.Apps.List(); err == nil {
		results = append(results, d.applyTLS(ctx, list)...)
	}
	return append(results, d.pruneHostCerts()...), nil
}

// recordTLS appends results to the TLS log (one JSON line each) and, for a run, keeps it as
// the last run. Names, dates and outcomes only: never a key or a token.
func (d *Deps) recordTLS(trigger string, results []tlsResult, run bool) tlsRun {
	r := tlsRun{At: time.Now().UTC().Format(time.RFC3339), Trigger: trigger, Results: results}
	if r.Results == nil {
		r.Results = []tlsResult{}
	}
	for _, x := range results {
		if x.Action == "failed" || x.Action == "site_failed" {
			r.Failed++
		}
	}
	if f, err := os.OpenFile(d.tlsLogPath(), os.O_WRONLY|os.O_APPEND|os.O_CREATE, 0o600); err == nil {
		for _, x := range results {
			line, _ := json.Marshal(map[string]any{"time": r.At, "trigger": trigger, "certificate": x.Certificate,
				"application": x.Application, "action": x.Action, "not_after": x.NotAfter, "detail": x.Detail})
			_, _ = f.Write(append(line, '\n'))
		}
		_ = f.Close()
	}
	if run {
		if b, err := json.MarshalIndent(r, "", "  "); err == nil {
			uid, gid := d.stateOwner()
			if d.FS.MkdirAll(d.tlsDir(), 0o755, uid, gid) == nil {
				_ = d.FS.WriteFileAtomic(d.tlsRunPath(), append(b, '\n'), 0o644, uid, gid)
			}
		}
	}
	return r
}

func (d *Deps) lastTLSRun() *tlsRun {
	b, err := os.ReadFile(d.tlsRunPath())
	if err != nil {
		return nil
	}
	var r tlsRun
	if json.Unmarshal(b, &r) != nil {
		return nil
	}
	return &r
}

func callerName(c Call) string {
	if c.Caller.Role != "" {
		return c.Caller.Role
	}
	return "unknown"
}

// --- operations -------------------------------------------------------------------------------

// tlsZoneAdd makes a domain managed: its zone certificate is issued first (the domain is not
// added when Cloudflare refuses it), then every application hostname under it gets HTTPS.
func (d *Deps) tlsZoneAdd(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone string `json:"zone"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if !zoneRe.MatchString(p.Zone) || !strings.Contains(p.Zone, ".") {
		return nil, fail(protocol.CodeInvalidParams, "the domain must be a lower-case name such as example.com")
	}
	if !d.appMu.TryLock() {
		return nil, fail(protocol.CodeBusy, "another application change is in progress")
	}
	defer d.appMu.Unlock()
	zones, err := d.loadZones()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the managed domains could not be read")
	}
	if !slices.Contains(zones, p.Zone) {
		if len(zones) >= MaxZones {
			return nil, fail(protocol.CodePreconditionFailed, fmt.Sprintf("at most %d managed domains", MaxZones))
		}
		for _, z := range zones {
			if certs.InZone(p.Zone, z) {
				return nil, fail(protocol.CodeConflict, "the domain is already covered by the managed domain "+z)
			}
		}
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	name := certs.ZoneCertName(p.Zone)
	first := d.ensureCert(ctx, name, certs.ZoneNames(p.Zone), certsInUse(list)[name], d.renewBefore(), false)
	if first.Action == "failed" {
		d.recordTLS(callerName(call), []tlsResult{first}, false)
		return nil, fail(protocol.CodeOperationFailed, "the domain was not added: "+first.Detail)
	}
	if !slices.Contains(zones, p.Zone) {
		if err := d.saveZones(append(zones, p.Zone)); err != nil {
			return nil, fail(protocol.CodeOperationFailed, "the managed domains could not be written")
		}
	}
	results, err := d.tlsReconcile(ctx, d.renewBefore(), false)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the domain was added but the sites could not be brought up to date")
	}
	run := d.recordTLS(callerName(call), append([]tlsResult{first}, results...), true)
	d.writeManifest()
	d.reconcileParked(ctx)
	return map[string]any{"zone": p.Zone, "run": run}, nil
}

// siteUsing names the CloudOps site file that serves with certificate cert, or "".
func (d *Deps) siteUsing(cert string) string {
	entries, err := os.ReadDir(d.Nginx.Dir())
	if err != nil {
		return ""
	}
	for _, e := range entries {
		if e.IsDir() || !strings.HasSuffix(e.Name(), ".conf") {
			continue
		}
		b, err := fsx.ReadNoFollow(d.Nginx.Dir()+"/"+e.Name(), 1<<20)
		if err == nil && strings.Contains(string(b), "/"+cert+"/") {
			return e.Name()
		}
	}
	return ""
}

// tlsZoneRemove stops managing a domain (M4): it leaves the managed domains, and its certificate
// goes with the next reconciliation (nothing uses it). Refused while a website still serves a
// hostname under it: that website would fall back to HTTP.
func (d *Deps) tlsZoneRemove(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone    string `json:"zone"`
		Confirm string `json:"confirm"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if !zoneRe.MatchString(p.Zone) || !strings.Contains(p.Zone, ".") {
		return nil, fail(protocol.CodeInvalidParams, "the domain must be a lower-case name such as example.com")
	}
	if p.Confirm != p.Zone {
		return nil, fail(protocol.CodeInvalidParams, "confirm must repeat the domain")
	}
	if !d.appMu.TryLock() {
		return nil, fail(protocol.CodeBusy, "another application change is in progress")
	}
	defer d.appMu.Unlock()
	zones, err := d.loadZones()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the managed domains could not be read")
	}
	if !slices.Contains(zones, p.Zone) {
		return map[string]any{"zone": p.Zone, "removed": false}, nil
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	for _, a := range list {
		for _, h := range a.Hostnames {
			if zoneOf(h, zones) == p.Zone {
				return nil, fail(protocol.CodeConflict, "the website "+a.Slug+" still serves "+h+": remove that hostname first")
			}
		}
	}
	// The panel's own public site serves with the zone certificate too: removing the zone would
	// let the certificate expire under it.
	if site := d.siteUsing(certs.ZoneCertName(p.Zone)); site != "" {
		return nil, fail(protocol.CodeConflict, "the CloudOps site "+site+" uses this domain's certificate")
	}
	rest := slices.DeleteFunc(slices.Clone(zones), func(z string) bool { return z == p.Zone })
	if err := d.saveZones(rest); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the managed domains could not be written")
	}
	if results, err := d.tlsReconcile(ctx, d.renewBefore(), false); err == nil {
		d.recordTLS(callerName(call), results, true)
	}
	d.writeManifest()
	d.reconcileParked(ctx)
	return map[string]any{"zone": p.Zone, "removed": true}, nil
}

// tlsRenew renews every certificate within renew_before_days of its end (all with force), then
// brings the sites up to date. Idempotent: a run with nothing due changes nothing. Called daily
// by cloudops-tls-renew.timer; a run with a failure answers operation_failed (the unit fails and
// shows in systemctl), with the results in the details.
func (d *Deps) tlsRenew(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Force           bool `json:"force"`
		RenewBeforeDays *int `json:"renew_before_days"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	before := d.renewBefore()
	if p.RenewBeforeDays != nil {
		if *p.RenewBeforeDays < 1 || *p.RenewBeforeDays > 5475 {
			return nil, fail(protocol.CodeInvalidParams, "renew_before_days must be between 1 and 5475")
		}
		before = time.Duration(*p.RenewBeforeDays) * 24 * time.Hour
	}
	d.appMu.Lock() // the daily run waits for an application change rather than skipping a day
	defer d.appMu.Unlock()
	results, err := d.tlsReconcile(ctx, before, p.Force)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the managed domains or the application registry could not be read")
	}
	run := d.recordTLS(callerName(call), results, true)
	d.writeManifest()
	d.reconcileParked(ctx)
	if run.Failed > 0 {
		b, _ := json.Marshal(run)
		var details map[string]any
		_ = json.Unmarshal(b, &details)
		return nil, fail(protocol.CodeOperationFailed,
			fmt.Sprintf("%d certificate or site change(s) failed; the certificates in use are unchanged", run.Failed)).WithDetails(details)
	}
	return run, nil
}

// tlsStatus reports the managed domains, the certificates and which hostnames are served over
// HTTPS. Read-only: nothing is sent to Cloudflare.
func (d *Deps) tlsStatus(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct{}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	zones, err := d.loadZones()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the managed domains could not be read")
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	live, _ := d.CertStore.List()
	used := certsInUse(list)
	now := time.Now()
	certList := []map[string]any{}
	for _, c := range live {
		status := "valid"
		switch {
		case !now.Before(c.NotAfter):
			status = "expired"
		case certs.NeedsRenewal(c, now, d.renewBefore()):
			status = "renewal_due"
		}
		certList = append(certList, map[string]any{"name": c.Name, "names": c.Names,
			"not_before": c.NotBefore.Format(time.RFC3339), "not_after": c.NotAfter.Format(time.RFC3339),
			"days_left": daysLeft(c, now), "status": status, "in_use": used[c.Name] || d.certReferenced(c.Name)})
	}
	hosts := []map[string]any{}
	for _, a := range list {
		for _, h := range a.Hostnames {
			e := map[string]any{"hostname": h, "slug": a.Slug, "zone": nil, "certificate": nil, "status": "http"}
			if z := zoneOf(h, zones); z != "" {
				e["zone"] = z
				e["status"] = "pending"
			}
			if c, ok := a.TLS[h]; ok && c.Certificate != "" {
				e["certificate"] = c.Certificate
				e["status"] = "https"
			}
			hosts = append(hosts, e)
		}
	}
	token := "ok"
	if d.Certs == nil {
		token = "not_configured"
	} else if err := d.Certs.TokenReady(); errors.Is(err, certs.ErrNoToken) {
		token = "missing"
	} else if err != nil {
		token = "invalid"
	}
	validity := d.Config.TLSValidityDays
	if validity == 0 {
		validity = certs.DefaultValidityDays
	}
	var last any
	if r := d.lastTLSRun(); r != nil {
		last = r
	}
	return map[string]any{
		"zones": zones, "token": token, "validity_days": validity, "renew_before_days": int(d.renewBefore().Hours() / 24),
		"certificates": certList, "hostnames": hosts, "last_run": last,
	}, nil
}

// tlsWarnings are the TLS lines of system.capacity.read's warnings.
func (d *Deps) tlsWarnings() []string {
	var out []string
	live, _ := d.CertStore.List()
	now := time.Now()
	for _, c := range live {
		switch {
		case !now.Before(c.NotAfter):
			out = append(out, "certificate "+c.Name+" has EXPIRED")
		case certs.NeedsRenewal(c, now, d.renewBefore()):
			out = append(out, fmt.Sprintf("certificate %s ends in %d days (renewal due)", c.Name, daysLeft(c, now)))
		}
	}
	if r := d.lastTLSRun(); r != nil && r.Failed > 0 {
		out = append(out, fmt.Sprintf("the last certificate run (%s) had %d failure(s): see /var/log/cloudops/tls.log", r.At, r.Failed))
	}
	zones, _ := d.loadZones()
	if list, err := d.Apps.List(); err == nil && len(zones) > 0 {
		pending := 0
		for _, a := range list {
			for _, h := range a.Hostnames {
				if _, ok := a.TLS[h]; !ok && zoneOf(h, zones) != "" {
					pending++
				}
			}
		}
		if pending > 0 {
			out = append(out, fmt.Sprintf("%d hostname(s) under a managed domain are still on HTTP (certificate pending)", pending))
		}
	}
	return out
}
