package nginx

import (
	"context"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

const dump = `# configuration file /etc/nginx/nginx.conf:
http {
    include /etc/nginx/conf.d/*.conf;
    include /etc/nginx/sites-enabled/*;
}

# configuration file /etc/nginx/conf.d/cloudforge-shop.example.com.conf:
# cloudforge-site: shop.example.com
server {
    server_name shop.example.com www.shop.example.com;
}

# configuration file /etc/nginx/conf.d/legacy.conf:
# cloudforge-site: legacy.example.com
server { server_name legacy.example.com; }

# configuration file /etc/nginx/sites-enabled/default:
server {
    listen 80 default_server;
    server_name _;
}

# configuration file /etc/nginx/sites-enabled/handmade:
server { server_name *.handmade.example.org; }

# configuration file /etc/cloudops/nginx/sites/blog.conf:
server {
    server_name blog.example.com;
}

# configuration file /etc/cloudops/nginx/sites/_panel.conf:
server {
    listen 127.0.0.1:8090;
    server_name panel.cloudops.internal;
}
`

func TestParseHostnames(t *testing.T) {
	got := map[string]HostEntry{}
	for _, e := range ParseHostnames([]byte(dump), SitesDir) {
		got[e.Hostname] = e
	}
	want := map[string]string{
		"shop.example.com":        OwnerCloudForge,
		"www.shop.example.com":    OwnerCloudForge,
		"legacy.example.com":      OwnerCloudForge, // recognised by its header, not its file name
		"*.handmade.example.org":  OwnerOther,
		"blog.example.com":        OwnerCloudOps,
		"panel.cloudops.internal": OwnerCloudOps,
	}
	if len(got) != len(want) {
		t.Fatalf("got %d entries: %+v", len(got), got)
	}
	for h, owner := range want {
		if got[h].Owner != owner {
			t.Errorf("%s: owner %q, want %q", h, got[h].Owner, owner)
		}
	}
	if got["blog.example.com"].Slug != "blog" {
		t.Errorf("CloudOps slug not extracted: %+v", got["blog.example.com"])
	}
	if got["panel.cloudops.internal"].Slug != "" {
		t.Errorf("the panel's own site belongs to no application: %+v", got["panel.cloudops.internal"])
	}
	if _, ok := got["_"]; ok {
		t.Error("the catch-all '_' must be ignored")
	}
}

func TestMatches(t *testing.T) {
	cases := []struct {
		pattern, host string
		want          bool
	}{
		{"a.example.com", "a.example.com", true},
		{"a.example.com", "b.example.com", false},
		{"*.example.com", "a.example.com", true},
		{"*.example.com", "example.com", false},
		{".example.com", "example.com", true},
		{".example.com", "x.example.com", true},
		{"www.example.*", "www.example.org", true},
		{"~^(.+)\\.example\\.com$", "anything.else", true}, // regex: conservatively a match
	}
	for _, c := range cases {
		if got := Matches(c.pattern, c.host); got != c.want {
			t.Errorf("Matches(%q, %q) = %v, want %v", c.pattern, c.host, got, c.want)
		}
	}
}

func TestRenderSite(t *testing.T) {
	p := SiteParams{Slug: "shop", Hostnames: []string{"shop.example.com", "www.shop.example.com"}, AppDir: "/srv/cloudops/apps/shop",
		DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel", Socket: "/run/cloudops/php/8.3/shop.sock"}
	b, err := RenderSite(p)
	if err != nil {
		t.Fatal(err)
	}
	s := string(b)
	for _, want := range []string{
		"server_name shop.example.com www.shop.example.com;",
		"root /srv/cloudops/apps/shop/current/public;",
		"fastcgi_pass unix:/run/cloudops/php/8.3/shop.sock;",
		"fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;",
		"location ~ \\.php$ {\n        return 404;",
	} {
		if !strings.Contains(s, want) {
			t.Errorf("site lacks %q", want)
		}
	}
	for _, bad := range []SiteParams{
		{Slug: "shop", Hostnames: []string{"a.example.com; include /etc/shadow"}, AppDir: p.AppDir, DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel", Socket: p.Socket},
		{Slug: "../x", Hostnames: p.Hostnames, AppDir: p.AppDir, DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel", Socket: p.Socket},
		{Slug: "shop", Hostnames: p.Hostnames, AppDir: "/srv/a b", DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel", Socket: p.Socket},
		{Slug: "shop", Hostnames: p.Hostnames, AppDir: p.AppDir, DocumentRoot: "/etc", PHPVersion: "8.3", Type: "laravel", Socket: p.Socket},
		{Slug: "shop", Hostnames: nil, AppDir: p.AppDir, DocumentRoot: "public", PHPVersion: "8.3", Type: "laravel", Socket: p.Socket},
	} {
		if _, err := RenderSite(bad); err == nil {
			t.Errorf("rendered invalid parameters %+v", bad)
		}
	}
}

// fakeRunner fails `nginx -t` when failTest is set and records reloads.
type fakeRunner struct {
	failTest bool
	reloads  int
}

func (f *fakeRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	if c.Path == Binary && len(c.Args) > 0 && c.Args[0] == "-t" {
		if f.failTest {
			return system.Result{ExitCode: 1, Stderr: []byte("nginx: [emerg] test failure")}, nil
		}
		return system.Result{}, nil
	}
	if c.Path == Systemctl && len(c.Args) > 0 && c.Args[0] == "reload" {
		f.reloads++
	}
	return system.Result{}, nil
}

func TestReloadWaitsForNewWorkers(t *testing.T) {
	calls := 0
	m := Manager{Runner: &fakeRunner{}, Workers: func() map[int]bool {
		calls++
		if calls < 4 { // before the reload, then twice still the old workers
			return map[int]bool{100: true, 101: true}
		}
		return map[int]bool{100: true, 101: true, 202: true}
	}, Draining: func(int) bool { return true }}
	if err := m.Reload(context.Background()); err != nil {
		t.Fatal(err)
	}
	if calls != 4 {
		t.Fatalf("Reload returned after %d worker listings, want 4 (it must wait for a new worker)", calls)
	}
}

func TestReloadWaitsUntilOldWorkersStopAccepting(t *testing.T) {
	listings, drained := 0, false
	m := Manager{Runner: &fakeRunner{}, Workers: func() map[int]bool {
		listings++
		if listings == 1 {
			return map[int]bool{100: true, 101: true}
		}
		return map[int]bool{100: true, 101: true, 202: true, 203: true}
	}, Draining: func(pid int) bool {
		// Worker 101 is still accepting for the first three looks after the reload.
		if pid == 101 && listings < 4 {
			return false
		}
		drained = true
		return true
	}}
	if err := m.Reload(context.Background()); err != nil {
		t.Fatal(err)
	}
	if listings != 4 || !drained {
		t.Fatalf("Reload returned after %d listings (drained %v), want 4: an old worker was still accepting", listings, drained)
	}
}

func TestReloadWithoutMasterDoesNotWait(t *testing.T) {
	calls := 0
	m := Manager{Runner: &fakeRunner{}, Workers: func() map[int]bool { calls++; return map[int]bool{} }}
	if err := m.Reload(context.Background()); err != nil || calls != 1 {
		t.Fatalf("err %v, %d listings", err, calls)
	}
}
