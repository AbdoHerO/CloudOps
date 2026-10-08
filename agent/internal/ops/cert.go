package ops

import (
	"context"
	"slices"

	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// certIssue makes sure one hostname of an application is served over HTTPS now, instead of
// waiting for the daily run: the hostname must be under a managed domain (tls.zone.add); its
// zone certificate, or a certificate of its own when the zone's does not cover it, is issued if
// missing, and the site is rewritten (nginx -t first). The key is made on this server.
func (d *Deps) certIssue(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug     string `json:"slug"`
		Hostname string `json:"hostname"`
		Method   string `json:"method"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if !slices.Contains(a.Hostnames, p.Hostname) {
		return nil, fail(protocol.CodeInvalidParams, "not a hostname of this application")
	}
	if p.Method == "lets_encrypt" {
		return nil, fail(protocol.CodePreconditionFailed, "Let's Encrypt needs certbot on the server, which is not installed yet (owner decision)")
	}
	zones, err := d.loadZones()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the managed domains could not be read")
	}
	if zoneOf(p.Hostname, zones) == "" {
		return nil, fail(protocol.CodePreconditionFailed, "the hostname is not under a managed domain: add its domain first (tls.zone.add)")
	}
	unlock, perr := d.lockAppAndRegistry(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()

	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	next := a
	var results []tlsResult
	next.TLS, results = d.coverHostnames(ctx, a.Hostnames, certsInUse(list))
	d.recordTLS(callerName(call), results, false)
	c, ok := next.TLS[p.Hostname]
	if !ok {
		detail := "the certificate could not be issued"
		for _, r := range results {
			if r.Action == "failed" {
				detail = r.Detail
			}
		}
		return nil, fail(protocol.CodeOperationFailed, detail+"; the hostname stays on HTTP")
	}
	if err := d.prepareHTTPS(ctx); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the HTTPS prerequisites (Cloudflare real-IP snippet, HTTPS default site) could not be written")
	}
	site, err := nginx.RenderSite(d.siteParams(next))
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the HTTPS site could not be rendered")
	}
	if err := d.Nginx.ApplySite(ctx, p.Slug, site); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "nginx refused the HTTPS site; the previous site is still served")
	}
	if err := d.Apps.Put(next); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "HTTPS is served but the application record could not be updated")
	}
	d.writeManifest()
	return map[string]any{"hostname": p.Hostname, "method": "origin_ca", "not_after": c.NotAfter}, nil
}
