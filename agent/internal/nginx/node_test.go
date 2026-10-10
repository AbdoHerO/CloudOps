package nginx

import (
	"strings"
	"testing"
)

func nodeSite(t *testing.T, p SiteParams) string {
	t.Helper()
	p.Slug, p.Hostnames, p.AppDir, p.PHPVersion, p.Socket = "shop", []string{"shop.example.com"}, "/srv/cloudops/apps/shop", "8.3", "/run/cloudops/php/8.3/shop.sock"
	b, err := RenderSite(p)
	if err != nil {
		t.Fatalf("RenderSite(%+v): %v", p, err)
	}
	return string(b)
}

func TestAStaticSiteServesFilesOnlyFromItsPublicFolder(t *testing.T) {
	site := nodeSite(t, SiteParams{Type: "static", DocumentRoot: "dist"})
	for _, want := range []string{"root /srv/cloudops/apps/shop/current/dist;", "try_files $uri $uri.html $uri/index.html =404;", "error_page 404 /404.html;", "location ~ \\.php$ {\n        return 404;"} {
		if !strings.Contains(site, want) {
			t.Fatalf("missing %q in:\n%s", want, site)
		}
	}
	if strings.Contains(site, "fastcgi_pass") || strings.Contains(site, "/index.html;\n    }") {
		t.Fatalf("a static site must not reach PHP nor fall back to index.html:\n%s", site)
	}

	spa := nodeSite(t, SiteParams{Type: "static", DocumentRoot: "build", SPAFallback: true})
	if !strings.Contains(spa, "try_files $uri $uri/index.html /index.html;") || !strings.Contains(spa, "location ~ \\.[A-Za-z0-9]+$ {\n        try_files $uri =404;") {
		t.Fatalf("the single-page fallback (missing files still 404):\n%s", spa)
	}
}

func TestANextJSSiteProxiesToItsActiveSlot(t *testing.T) {
	site := nodeSite(t, SiteParams{Type: "nextjs", DocumentRoot: ".", Proxy: "127.0.0.1:42001"})
	for _, want := range []string{"proxy_pass http://127.0.0.1:42001;", "proxy_set_header X-Forwarded-Proto $scheme;", "proxy_set_header Host $host;"} {
		if !strings.Contains(site, want) {
			t.Fatalf("missing %q in:\n%s", want, site)
		}
	}
	if strings.Contains(site, "fastcgi_pass") || strings.Contains(site, "root ") {
		t.Fatalf("a Next.js site serves no files and runs no PHP:\n%s", site)
	}
	placeholder := nodeSite(t, SiteParams{Type: "nextjs", DocumentRoot: "."})
	if strings.Contains(placeholder, "proxy_pass") || !strings.Contains(placeholder, "root /srv/cloudops/apps/shop/current;") {
		t.Fatalf("before the first deployment, the placeholder page:\n%s", placeholder)
	}
	suspended := nodeSite(t, SiteParams{Type: "nextjs", DocumentRoot: ".", Proxy: "127.0.0.1:42001", Suspended: true})
	if strings.Contains(suspended, "proxy_pass") || !strings.Contains(suspended, "return 503;") {
		t.Fatalf("a suspended Next.js site answers 503 without the process:\n%s", suspended)
	}
}

func TestANodeAppSiteProxiesToItsSlot(t *testing.T) {
	p := SiteParams{Slug: "books", Type: "node", Hostnames: []string{"books.example.com"}, AppDir: "/srv/cloudops/apps/books", PHPVersion: "8.3",
		DocumentRoot: ".", Proxy: "127.0.0.1:42002", Socket: "/run/x.sock"}
	b, err := RenderSite(p)
	if err != nil {
		t.Fatal(err)
	}
	site := string(b)
	for _, want := range []string{"proxy_pass http://127.0.0.1:42002;", "client_max_body_size 64m;", "proxy_set_header X-Forwarded-Proto $scheme;"} {
		if !strings.Contains(site, want) {
			t.Fatalf("missing %q in:\n%s", want, site)
		}
	}
	if strings.Contains(site, "fastcgi") {
		t.Fatal("a Node.js app never reaches PHP")
	}
	p.Proxy = ""
	if b, err = RenderSite(p); err != nil || !strings.Contains(string(b), "root /srv/cloudops/apps/books/current;") {
		t.Fatalf("placeholder before the first deployment: %v\n%s", err, b)
	}
}

func TestSiteParametersAreCheckedPerType(t *testing.T) {
	base := SiteParams{Slug: "shop", Hostnames: []string{"shop.example.com"}, AppDir: "/srv/cloudops/apps/shop", PHPVersion: "8.3", Socket: "/run/x.sock"}
	for name, p := range map[string]SiteParams{
		"a PHP site with a build folder":        {Type: "php", DocumentRoot: "dist"},
		"a proxy on a PHP site":                 {Type: "laravel", DocumentRoot: "public", Proxy: "127.0.0.1:42000"},
		"a proxy elsewhere than 127.0.0.1":      {Type: "nextjs", DocumentRoot: ".", Proxy: "10.0.0.5:42000"},
		"a proxy with something after the port": {Type: "nextjs", DocumentRoot: ".", Proxy: "127.0.0.1:42000; deny all"},
		"an unknown type":                       {Type: "django", DocumentRoot: "."},
		"an unknown folder":                     {Type: "static", DocumentRoot: "../etc"},
	} {
		q := base
		q.Type, q.DocumentRoot, q.Proxy = p.Type, p.DocumentRoot, p.Proxy
		if _, err := RenderSite(q); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}
}
