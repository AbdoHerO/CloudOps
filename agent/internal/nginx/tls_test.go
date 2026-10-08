package nginx

import (
	"strings"
	"testing"
)

var tlsShop = SiteParams{Slug: "shop", Hostnames: []string{"shop.example.com", "www.shop.example.com", "legacy.example.org"},
	AppDir: "/srv/cloudops/apps/shop", DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel",
	Socket: "/run/cloudops/php/8.3/shop.sock", Certs: map[string]bool{"shop.example.com": true, "www.shop.example.com": false}}

func TestRenderSiteWithCertificates(t *testing.T) {
	b, err := RenderSite(tlsShop)
	if err != nil {
		t.Fatal(err)
	}
	s := string(b)
	for _, want := range []string{
		"server_name legacy.example.org;\n    root /srv/cloudops/apps/shop/current/public;", // still served over HTTP
		"server_name shop.example.com www.shop.example.com;\n    server_tokens off;\n    location / {\n        return 301 https://$host$request_uri;",
		"listen 443 ssl http2;", "server_name shop.example.com;\n    ssl_certificate /etc/cloudops/certs/shop.example.com/cert.pem;",
		"ssl_certificate_key /etc/cloudops/certs/www.shop.example.com/key.pem;", "ssl_protocols TLSv1.2 TLSv1.3;",
		`add_header Strict-Transport-Security "max-age=31536000" always;`,
	} {
		if !strings.Contains(s, want) {
			t.Errorf("missing %q", want)
		}
	}
	if strings.Count(s, "listen 443 ssl http2;") != 2 || strings.Count(s, "fastcgi_pass unix:/run/cloudops/php/8.3/shop.sock;") != 3 {
		t.Errorf("one HTTPS server per certificate and the application in each serving block:\n%s", s)
	}
	// The real-IP snippet only in the proxied hostname's server.
	if strings.Count(s, "include "+RealIPConf+";") != 1 {
		t.Errorf("real-ip include count: %d", strings.Count(s, "include "+RealIPConf+";"))
	}
	www := s[strings.Index(s, "server_name www.shop.example.com;\n    ssl_certificate"):]
	if strings.Contains(www[:strings.Index(www, "root ")], RealIPConf) {
		t.Error("a DNS-only hostname must not trust CF-Connecting-IP")
	}
}

func TestACertificateMustBelongToTheApplication(t *testing.T) {
	p := tlsShop
	p.Certs = map[string]bool{"other.example.com": true}
	if _, err := RenderSite(p); err == nil {
		t.Fatal("a certificate for a foreign hostname was rendered")
	}
}

func TestRealIPConfig(t *testing.T) {
	c := string(RealIPConfig())
	if !strings.Contains(c, "set_real_ip_from 173.245.48.0/20;") || !strings.Contains(c, "set_real_ip_from 2606:4700::/32;") ||
		!strings.HasSuffix(c, "real_ip_header CF-Connecting-IP;\n") {
		t.Fatalf("%s", c)
	}
}
