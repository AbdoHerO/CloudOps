package ops

import (
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"strings"
	"testing"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

type fakeInfo struct{ mode fs.FileMode }

func (f fakeInfo) Name() string       { return "x" }
func (f fakeInfo) Size() int64        { return 1 }
func (f fakeInfo) Mode() fs.FileMode  { return f.mode }
func (f fakeInfo) ModTime() time.Time { return time.Time{} }
func (f fakeInfo) IsDir() bool        { return false }
func (f fakeInfo) Sys() any           { return nil }

type fakeHost struct {
	files  map[string]string
	paths  map[string]bool
	users  map[string]bool
	groups map[string]bool
}

func (h fakeHost) ReadFile(p string) ([]byte, error) {
	if s, ok := h.files[p]; ok {
		return []byte(s), nil
	}
	return nil, fs.ErrNotExist
}
func (h fakeHost) Stat(p string) (fs.FileInfo, error) {
	if h.paths[p] {
		return fakeInfo{mode: 0o755}, nil
	}
	return nil, fs.ErrNotExist
}
func (h fakeHost) LookupUser(n string) (uint32, uint32, error) {
	if h.users[n] {
		return 65534, 65534, nil
	}
	return 0, 0, errors.New("unknown user")
}
func (h fakeHost) LookupGroup(n string) (uint32, error) {
	if h.groups[n] {
		return 1, nil
	}
	return 0, errors.New("unknown group")
}
func (h fakeHost) Machine() string { return "aarch64" }

type fakeRunner struct {
	out  map[string]string // "path args..." -> stdout
	seen []system.Cmd
}

func (r *fakeRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	r.seen = append(r.seen, c)
	key := strings.TrimSpace(c.Path + " " + strings.Join(c.Args, " "))
	if s, ok := r.out[key]; ok {
		return system.Result{Stdout: []byte(s)}, nil
	}
	return system.Result{ExitCode: 1}, nil
}

const phpModules = "[PHP Modules]\nbcmath\nctype\ncurl\ndom\nfileinfo\nfilter\ngd\nhash\nintl\nmbstring\nopenssl\npcntl\npcre\nPDO\npdo_mysql\nsession\ntokenizer\nxml\nzip\n\n[Zend Modules]\nZend OPcache\n"

func healthyHost() fakeHost {
	paths := map[string]bool{}
	for _, p := range []string{"/usr/sbin/nginx", "/usr/bin/php8.3", "/usr/sbin/php-fpm8.3", "/usr/local/bin/composer",
		"/usr/bin/node", "/usr/bin/git", "/usr/bin/openssl", "/usr/bin/unzip"} {
		paths[p] = true
	}
	return fakeHost{
		files: map[string]string{
			"/etc/os-release":       "ID=ubuntu\nVERSION_ID=\"24.04\"\n",
			"/etc/nginx/nginx.conf": "http {\n\tinclude /etc/nginx/conf.d/*.conf;\n}\n",
			"/proc/swaps":           "Filename Type Size Used Priority\n/swapfile file 4194300 0 -2\n",
		},
		paths:  paths,
		users:  map[string]bool{"cloudops": true, "nobody": true},
		groups: map[string]bool{"cloudops": true},
	}
}

func healthyRunner() *fakeRunner {
	return &fakeRunner{out: map[string]string{
		"/usr/bin/systemctl is-active nginx.service":              "active\n",
		"/usr/bin/systemctl is-active mysql.service":              "active\n",
		"/usr/bin/systemctl is-enabled php8.3-fpm.service":        "disabled\n",
		"/usr/bin/systemctl is-active php8.3-fpm.service":         "inactive\n",
		"/usr/bin/php8.3 -m":                                      phpModules,
		"/usr/bin/ss -H -ltn ( sport = :3306 or sport = :33060 )": "LISTEN 0 151 127.0.0.1:3306 0.0.0.0:*\nLISTEN 0 70 127.0.0.1:33060 0.0.0.0:*\n",
		"/usr/bin/dpkg-query -W -f=${Version} nodejs":             "24.21.0-1nodesource1",
	}}
}

func run(t *testing.T, host fakeHost, runner *fakeRunner) PrerequisitesResult {
	t.Helper()
	d := &Deps{Config: config.Defaults(), Runner: runner, Host: host, Version: "test"}
	res, perr := d.prerequisites(context.Background(), Call{Params: json.RawMessage("{}")})
	if perr != nil {
		t.Fatal(perr)
	}
	pr := res.(PrerequisitesResult)

	// The result must satisfy the contract.
	set, err := contracts.Load()
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(pr)
	inst, _ := contracts.DecodeInstance(b)
	if err := set.ValidateResult("system.prerequisites.read", inst); err != nil {
		t.Fatalf("result violates its schema: %v", err)
	}
	// Only allowlisted programs are ever requested; php -m runs as nobody.
	allowed := map[string]bool{}
	for _, p := range Binaries(config.Defaults()) {
		allowed[p] = true
	}
	for _, c := range runner.seen {
		if !allowed[c.Path] {
			t.Errorf("requested non-allowlisted program %s", c.Path)
		}
		if strings.HasPrefix(c.Path, "/usr/bin/php") && (c.Credential == nil || c.Credential.UID == 0) {
			t.Errorf("%s run as root", c.Path)
		}
	}
	return pr
}

func status(r PrerequisitesResult, name string) string {
	for _, c := range r.Checks {
		if c.Name == name {
			return c.Status
		}
	}
	return "absent"
}

func TestPrerequisitesHealthyHost(t *testing.T) {
	r := run(t, healthyHost(), healthyRunner())
	if !r.Ready {
		for _, c := range r.Checks {
			if c.Required && c.Status != StatusOK {
				t.Errorf("%s: %s (%s)", c.Name, c.Status, c.Detail)
			}
		}
		t.Fatal("healthy host not ready")
	}
	if !r.OS.Supported || r.OS.Arch != "aarch64" {
		t.Fatalf("os: %+v", r.OS)
	}
}

func TestPrerequisitesDetectProblems(t *testing.T) {
	cases := map[string]func(*fakeHost, *fakeRunner){
		"os.supported":  func(h *fakeHost, _ *fakeRunner) { h.files["/etc/os-release"] = "ID=debian\nVERSION_ID=12\n" },
		"docker.absent": func(h *fakeHost, _ *fakeRunner) { h.groups["docker"] = true },
		"nginx.active":  func(_ *fakeHost, r *fakeRunner) { r.out["/usr/bin/systemctl is-active nginx.service"] = "inactive\n" },
		"nginx.conf_d_included": func(h *fakeHost, _ *fakeRunner) {
			h.files["/etc/nginx/nginx.conf"] = "http { include sites-enabled/*; }"
		},
		"php.8.3.modules": func(_ *fakeHost, r *fakeRunner) { r.out["/usr/bin/php8.3 -m"] = "ctype\n" },
		"mysql.loopback_only": func(_ *fakeHost, r *fakeRunner) {
			r.out["/usr/bin/ss -H -ltn ( sport = :3306 or sport = :33060 )"] = "LISTEN 0 151 0.0.0.0:3306 0.0.0.0:*\n"
		},
		"composer":   func(h *fakeHost, _ *fakeRunner) { delete(h.paths, "/usr/local/bin/composer") },
		"panel_user": func(h *fakeHost, _ *fakeRunner) { delete(h.users, "cloudops") },
	}
	for name, breakIt := range cases {
		t.Run(name, func(t *testing.T) {
			h, r := healthyHost(), healthyRunner()
			breakIt(&h, r)
			res := run(t, h, r)
			if res.Ready {
				t.Fatal("broken host reported ready")
			}
			if s := status(res, name); s == StatusOK {
				t.Fatalf("%s still ok", name)
			}
		})
	}
}
