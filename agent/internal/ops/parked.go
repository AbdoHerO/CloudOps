package ops

import (
	"bytes"
	"context"
	"os"
	"slices"
	"sort"

	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
)

// parkedSite is the parked site's file.
func (d *Deps) parkedSite() string { return d.Nginx.SitePath(nginx.ParkedName) }

// reconcileParked keeps the parked site in step with the managed domains: each domain's apex
// and www that no application (and no other site) serves, and that a live certificate covers,
// shows the "coming soon" page. Called after every change to applications, hostnames or
// domains. Failures are reported, never fatal: the parked page is a courtesy, not a service.
func (d *Deps) reconcileParked(ctx context.Context) string {
	zones, err := d.loadZones()
	if err != nil {
		return "parked site: the managed domains could not be read"
	}
	list, err := d.Apps.List()
	if err != nil {
		return "parked site: the application registry could not be read"
	}
	taken := map[string]bool{}
	for _, a := range list {
		for _, h := range a.Hostnames {
			taken[h] = true
		}
	}
	if entries, err := d.Nginx.Hostnames(ctx); err == nil {
		for _, e := range entries {
			if e.File != d.parkedSite() {
				taken[e.Hostname] = true
			}
		}
	} else {
		return "parked site: the nginx configuration could not be read"
	}
	live, _ := d.CertStore.List()
	byCert := map[string][]string{}
	for _, z := range zones {
		for _, h := range []string{z, "www." + z} {
			if taken[h] {
				continue
			}
			tls := assignTLS([]string{h}, live)
			if c, ok := tls[h]; ok && c.Certificate != "" {
				byCert[c.Certificate] = append(byCert[c.Certificate], h)
			}
		}
	}
	if len(byCert) == 0 {
		if _, err := os.Stat(d.parkedSite()); err == nil {
			if err := d.Nginx.RemoveSite(ctx, nginx.ParkedName); err != nil {
				return "parked site: could not be removed"
			}
			return "parked site removed"
		}
		return ""
	}
	certs := make([]string, 0, len(byCert))
	for c := range byCert {
		certs = append(certs, c)
	}
	sort.Strings(certs)
	groups := make([]nginx.ParkedGroup, 0, len(certs))
	for _, c := range certs {
		hosts := byCert[c]
		slices.Sort(hosts)
		groups = append(groups, nginx.ParkedGroup{Hostnames: hosts, Cert: c})
	}
	site, err := nginx.RenderParked(groups, d.CertStore.Dir)
	if err != nil {
		return "parked site: could not be rendered"
	}
	if have, err := os.ReadFile(d.parkedSite()); err == nil && bytes.Equal(have, site) {
		return ""
	}
	uid, gid := d.stateOwner()
	if err := d.FS.MkdirAll(nginx.ParkedRoot, 0o755, uid, gid); err != nil {
		return "parked site: the page directory could not be created"
	}
	if err := d.FS.WriteFileAtomic(nginx.ParkedRoot+"/index.html", []byte(nginx.ParkedPage), 0o644, uid, gid); err != nil {
		return "parked site: the page could not be written"
	}
	if err := d.prepareHTTPS(ctx); err != nil {
		return "parked site: the HTTPS prerequisites could not be written"
	}
	if err := d.Nginx.ApplySite(ctx, nginx.ParkedName, site); err != nil {
		return "parked site: nginx rejected it; the previous configuration stays"
	}
	return "parked site updated"
}
