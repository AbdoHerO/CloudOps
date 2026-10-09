package nginx

import (
	"strings"
	"testing"
)

// The managed domain shop.example.com: three hostnames share its zone certificate, a deeper one
// has its own, and legacy.example.org (not managed) stays on HTTP.
var tlsShop = SiteParams{Slug: "shop", Hostnames: []string{"shop.example.com", "www.shop.example.com", "legacy.example.org", "api.shop.example.com", "a.b.shop.example.com"},
	AppDir: "/srv/cloudops/apps/shop", DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel",
	Socket: "/run/cloudops/php/8.3/shop.sock", Certs: map[string]SiteCert{
		"shop.example.com":     {Name: "zone-shop.example.com", Proxied: true},
		"www.shop.example.com": {Name: "zone-shop.example.com", Proxied: true},
		"api.shop.example.com": {Name: "zone-shop.example.com", Proxied: true},
		"a.b.shop.example.com": {Name: "host-a.b.shop.example.com", Proxied: true},
	}}

func TestRenderSiteWithCertificates(t *testing.T) {
	b, err := RenderSite(tlsShop)
	if err != nil {
		t.Fatal(err)
	}
	s := string(b)
	for _, want := range []string{
		"server_name legacy.example.org;\n    root /srv/cloudops/apps/shop/current/public;", // still served over HTTP
		"server_name shop.example.com www.shop.example.com api.shop.example.com a.b.shop.example.com;\n    server_tokens off;\n    location / {\n        return 301 https://$host$request_uri;",
		"listen 443 ssl http2;",
		"server_name shop.example.com www.shop.example.com api.shop.example.com;\n    ssl_certificate /etc/cloudops/certs/zone-shop.example.com/live/cert.pem;\n    ssl_certificate_key /etc/cloudops/certs/zone-shop.example.com/live/key.pem;",
		"server_name a.b.shop.example.com;\n    ssl_certificate /etc/cloudops/certs/host-a.b.shop.example.com/live/cert.pem;",
		"ssl_protocols TLSv1.2 TLSv1.3;", `add_header Strict-Transport-Security "max-age=31536000" always;`,
	} {
		if !strings.Contains(s, want) {
			t.Errorf("missing %q", want)
		}
	}
	if strings.Count(s, "listen 443 ssl http2;") != 2 || strings.Count(s, "fastcgi_pass unix:/run/cloudops/php/8.3/shop.sock;") != 3 {
		t.Errorf("one HTTPS server per certificate and the application in each serving block:\n%s", s)
	}
	if strings.Count(s, "include "+RealIPConf+";") != 2 {
		t.Errorf("real-ip include count: %d", strings.Count(s, "include "+RealIPConf+";"))
	}
}

func TestADNSOnlyHostnameDoesNotTrustCloudflareHeaders(t *testing.T) {
	p := tlsShop
	p.Hostnames = []string{"shop.example.com", "direct.shop.example.com"}
	p.Certs = map[string]SiteCert{
		"shop.example.com":        {Name: "zone-shop.example.com", Proxied: true},
		"direct.shop.example.com": {Name: "zone-shop.example.com", Proxied: false},
	}
	b, err := RenderSite(p)
	if err != nil {
		t.Fatal(err)
	}
	s := string(b)
	direct := s[strings.Index(s, "server_name direct.shop.example.com;\n    ssl_certificate"):]
	if strings.Contains(direct[:strings.Index(direct, "root ")], RealIPConf) {
		t.Error("a DNS-only hostname must not trust CF-Connecting-IP")
	}
}

func TestACertificateMustBelongToTheApplication(t *testing.T) {
	p := tlsShop
	p.Certs = map[string]SiteCert{"other.example.com": {Name: "zone-example.com"}}
	if _, err := RenderSite(p); err == nil {
		t.Fatal("a certificate for a foreign hostname was rendered")
	}
	p.Certs = map[string]SiteCert{"shop.example.com": {Name: "../../etc/ssl"}}
	if _, err := RenderSite(p); err == nil {
		t.Fatal("an invalid certificate name was rendered into a path")
	}
}

func TestRealIPConfig(t *testing.T) {
	c := string(RealIPConfig())
	if !strings.Contains(c, "set_real_ip_from 173.245.48.0/20;") || !strings.Contains(c, "set_real_ip_from 2606:4700::/32;") ||
		!strings.HasSuffix(c, "real_ip_header CF-Connecting-IP;\n") {
		t.Fatalf("%s", c)
	}
}

func TestHTTPSDefaultRefusesUnknownNames(t *testing.T) {
	for _, want := range []string{"listen 443 ssl http2 default_server;", "ssl_reject_handshake on;", "return 444;"} {
		if !strings.Contains(HTTPSDefaultContent, want) {
			t.Errorf("missing %q", want)
		}
	}
	for line, conflict := range map[string]bool{
		"    listen 443 ssl default_server;":            true,
		"listen [::]:443 ssl http2 default_server;":     true,
		"    # listen 443 ssl default_server;":          false,
		"    listen 443 ssl http2;":                     false,
		"    listen 80 default_server;":                 false,
		"    listen 127.0.0.1:8443 ssl default_server;": false,
	} {
		if default443Re.MatchString(line) != conflict {
			t.Errorf("%q: conflict %v", line, !conflict)
		}
	}
}

func TestRenderParked(t *testing.T) {
	b, err := RenderParked([]ParkedGroup{{Hostnames: []string{"example.com", "www.example.com"}, Cert: "zone-example.com"}}, "")
	if err != nil {
		t.Fatal(err)
	}
	s := string(b)
	for _, want := range []string{
		"server_name example.com www.example.com;\n    server_tokens off;\n    location / {\n        return 301 https://$host$request_uri;",
		"ssl_certificate /etc/cloudops/certs/zone-example.com/live/cert.pem;", "root /etc/cloudops/parked;", "try_files /index.html =404;",
	} {
		if !strings.Contains(s, want) {
			t.Errorf("missing %q", want)
		}
	}
	if strings.Contains(s, "fastcgi") {
		t.Error("the parked site never runs PHP")
	}
	for _, bad := range [][]ParkedGroup{nil, {{Hostnames: []string{"x.com"}, Cert: "../etc"}}, {{Hostnames: []string{"Bad Host"}, Cert: "zone-x.com"}}} {
		if _, err := RenderParked(bad, ""); err == nil {
			t.Errorf("rendered %+v", bad)
		}
	}
	if ParkedName <= "zzzzzzzzzzzzzzzzzzzzzzzzzz" || ParkedName <= "_panel-public" {
		// The parked file must sort after every application site (slugs are [a-z][a-z0-9-]*).
		t.Errorf("%q does not sort after application sites", ParkedName)
	}
}
