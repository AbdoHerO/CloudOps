package ops

import (
	"context"
	"errors"
	"slices"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/certs"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

func certError(err error) *protocol.Error {
	switch {
	case errors.Is(err, certs.ErrNoToken):
		return fail(protocol.CodePreconditionFailed, "no Cloudflare token: the owner puts CloudOps' own narrow token in /etc/cloudops/cloudflare-token (root, 0600)")
	case errors.Is(err, certs.ErrBadToken):
		return fail(protocol.CodePreconditionFailed, "/etc/cloudops/cloudflare-token must be a root-owned regular file, mode 0600, with the token only")
	case errors.Is(err, certs.ErrRefused):
		return fail(protocol.CodeOperationFailed, "Cloudflare refused the certificate (check that the token has SSL and Certificates: Edit on this zone)")
	case errors.Is(err, certs.ErrInvalid):
		return fail(protocol.CodeOperationFailed, "the certificate Cloudflare returned does not match the key or the hostname; nothing was installed")
	}
	return fail(protocol.CodeOperationFailed, "the certificate could not be issued")
}

// certIssue issues a certificate for one of the application's hostnames and switches that
// hostname to HTTPS (HTTP then only redirects). The key is made on this server and never leaves it.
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
	if d.Certs == nil {
		return nil, fail(protocol.CodePreconditionFailed, "certificates are not configured on this agent")
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()

	issued, err := d.Certs.Issue(ctx, p.Hostname)
	if err != nil {
		return nil, certError(err)
	}
	if err := certs.Store(d.FS, nginx.CertDir, p.Hostname, issued, 0, 0); err != nil {
		if perr := refusal(err); perr != nil {
			return nil, perr
		}
		return nil, fail(protocol.CodeOperationFailed, "the certificate could not be stored")
	}
	if err := d.Nginx.EnsureRealIP(); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the Cloudflare real-IP snippet could not be written")
	}
	next := a
	next.TLS = map[string]apps.Certificate{}
	for h, c := range a.TLS {
		next.TLS[h] = c
	}
	notAfter := issued.NotAfter.UTC().Format(time.RFC3339)
	next.TLS[p.Hostname] = apps.Certificate{Method: "origin_ca", NotAfter: notAfter}
	site, err := nginx.RenderSite(d.siteParams(next))
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the HTTPS site could not be rendered")
	}
	// nginx -t first; a failed test restores the previous site and nothing is reloaded.
	if err := d.Nginx.ApplySite(ctx, p.Slug, site); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "nginx refused the HTTPS site; the previous site is still served")
	}
	if err := d.Apps.Put(next); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "HTTPS is served but the application record could not be updated")
	}
	d.writeManifest()
	return map[string]any{"hostname": p.Hostname, "method": "origin_ca", "not_after": notAfter}, nil
}
