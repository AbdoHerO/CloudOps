package nginx

import (
	"bytes"
	"errors"
	"strings"
	"text/template"
)

// The parked site: a managed domain's apex and www that no application serves get a neutral
// CloudOps page over HTTPS (with the domain's managed certificate) instead of an error.
// Its file name sorts after every application site, so when an application takes one of these
// names its own site wins even before the parked site is rewritten without it.
const (
	ParkedName = "~parked"
	ParkedRoot = "/etc/cloudops/parked"
)

// ParkedPage is the page a parked hostname shows. It names nothing about the server.
const ParkedPage = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Coming soon</title>
<style>
html,body{height:100%;margin:0}
body{display:flex;align-items:center;justify-content:center;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;background:#f6f7fb;color:#1d2433}
main{max-width:520px;padding:32px;text-align:center}
.mark{width:56px;height:56px;margin:0 auto 20px;border-radius:16px;background:linear-gradient(135deg,#4f46e5,#06b6d4)}
h1{font-size:24px;margin:0 0 8px}
p{margin:0;color:#5b6475}
@media (prefers-color-scheme:dark){body{background:#0f1320;color:#e6e9f2}p{color:#9aa3b5}}
</style>
</head>
<body>
<main>
<div class="mark" aria-hidden="true"></div>
<h1>This website is coming soon</h1>
<p>The domain is set up and secured. Its website has not been published yet.</p>
</main>
</body>
</html>
`

// ParkedGroup is a set of parked hostnames served with one certificate.
type ParkedGroup struct {
	Hostnames []string
	Cert      string // zone-<domain> or host-<hostname>
}

var parkedTemplate = template.Must(template.New("parked").Funcs(template.FuncMap{"join": func(h []string) string { return strings.Join(h, " ") }}).Parse(`# Managed by the CloudOps agent - do not edit.
# Managed domains' apex and www that no application serves: a "coming soon" page over HTTPS.
{{range .Groups}}
server {
    listen 80;
    listen [::]:80;
    server_name {{join .Hostnames}};
    server_tokens off;
    location / {
        return 301 https://$host$request_uri;
    }
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {{join .Hostnames}};
    ssl_certificate {{$.CertDir}}/{{.Cert}}/live/cert.pem;
    ssl_certificate_key {{$.CertDir}}/{{.Cert}}/live/key.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:cloudops_tls:10m;
    ssl_session_timeout 1d;
    server_tokens off;
    root {{$.Root}};
    access_log off;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'" always;
    location / {
        try_files /index.html =404;
    }
}
{{end}}`))

// RenderParked renders the parked site. Every hostname and certificate name is validated.
func RenderParked(groups []ParkedGroup, certDir string) ([]byte, error) {
	if len(groups) == 0 {
		return nil, errors.New("nginx: no parked hostname")
	}
	for _, g := range groups {
		if !certNameRe.MatchString(g.Cert) || len(g.Hostnames) == 0 {
			return nil, errors.New("nginx: invalid parked group")
		}
		for _, h := range g.Hostnames {
			if !hostnameRe.MatchString(h) {
				return nil, errors.New("nginx: invalid parked hostname")
			}
		}
	}
	var buf bytes.Buffer
	err := parkedTemplate.Execute(&buf, struct {
		Groups        []ParkedGroup
		CertDir, Root string
	}{groups, or(certDir, CertDir), ParkedRoot})
	return buf.Bytes(), err
}
