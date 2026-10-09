package files

import (
	"strings"
	"testing"
)

func TestCleanPathRefusesEveryEscape(t *testing.T) {
	for _, p := range []string{
		"../x", "a/../../b", "/etc/passwd", "a/./b", "a//b", "..", "a/..", "x\x00y", "line\nbreak", "tab\there",
		"del\x7f", strings.Repeat("a", 256), strings.Repeat("a/", 65) + "a", "\xff\xfe",
	} {
		if _, err := CleanPath(p); err == nil {
			t.Errorf("CleanPath(%q) accepted", p)
		}
	}
	for p, want := range map[string]int{"": 0, ".": 0, "a": 1, "a/b/c.php": 3, "dir/": 1, "spaces ok/é.txt": 2} {
		parts, err := CleanPath(p)
		if err != nil || len(parts) != want {
			t.Errorf("CleanPath(%q) = %v, %v; want %d parts", p, parts, err, want)
		}
	}
}

func TestProtectedNames(t *testing.T) {
	for _, n := range []string{".env", ".ENV", ".env.production", ".env.local", "id_rsa", "id_ed25519", "server.key", "cert.PEM",
		"auth.json", ".git-credentials", ".npmrc", ".ssh", "store.p12", ".htpasswd"} {
		if !Protected(n) {
			t.Errorf("%s should be protected", n)
		}
	}
	for _, n := range []string{".env.example", ".env.dist", "env.php", "index.php", "keys.txt", "id_rsa.pub", "composer.json", "README.md"} {
		if Protected(n) {
			t.Errorf("%s should not be protected", n)
		}
	}
}

func TestRequestValidation(t *testing.T) {
	ok := Request{Op: "list", AppsRoot: "/srv/cloudops/apps", Slug: "shop", Area: AreaSource}
	if e := ok.Validate(); e != nil {
		t.Fatal(e)
	}
	for name, r := range map[string]Request{
		"unknown op":       {Op: "exec", AppsRoot: "/a", Slug: "shop", Area: AreaSource},
		"bad slug":         {Op: "list", AppsRoot: "/a", Slug: "../shop", Area: AreaSource},
		"relative root":    {Op: "list", AppsRoot: "a", Slug: "shop", Area: AreaSource},
		"unknown area":     {Op: "list", AppsRoot: "/a", Slug: "shop", Area: "etc"},
		"write to logs":    {Op: "write", AppsRoot: "/a", Slug: "shop", Area: AreaLogs},
		"delete from logs": {Op: "delete", AppsRoot: "/a", Slug: "shop", Area: AreaLogs},
	} {
		if e := r.Validate(); e == nil {
			t.Errorf("%s accepted", name)
		}
	}
}

func TestEditable(t *testing.T) {
	if !Editable("app.php", 10, 1<<20) || !Editable("artisan", 10, 1<<20) || !Editable("site.blade.php", 10, 1<<20) {
		t.Fatal("text files should be editable")
	}
	if Editable("photo.jpg", 10, 1<<20) || Editable("big.php", 2<<20, 1<<20) {
		t.Fatal("binaries and large files should not be editable")
	}
}
