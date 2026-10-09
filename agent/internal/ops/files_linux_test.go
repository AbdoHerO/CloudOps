//go:build linux

package ops

import (
	"archive/zip"
	"bytes"
	"context"
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/files"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// helperRunner runs the files helper in-process (tests are not root and cannot switch user),
// after checking the agent asked for it the way production does.
type helperRunner struct {
	t     *testing.T
	calls []system.Cmd
}

func (r *helperRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	r.calls = append(r.calls, c)
	if c.Path != "/test/cloudops-agent" || len(c.Args) != 1 || c.Args[0] != "files-helper" {
		r.t.Fatalf("unexpected command %s %v", c.Path, c.Args)
	}
	if c.Credential == nil || c.Credential.UID != 65534 || c.Credential.GID != 65534 {
		r.t.Fatalf("the helper must run as the website user, got %+v", c.Credential)
	}
	var out, errb bytes.Buffer
	stdout := io.Writer(&out)
	if c.StdoutWriter != nil {
		stdout = c.StdoutWriter
	}
	code := files.Main(c.StdinReader, stdout, &errb)
	return system.Result{Stdout: out.Bytes(), Stderr: errb.Bytes(), ExitCode: code}, nil
}

type filesFixture struct {
	d        *Deps
	runner   *helperRunner
	app      string
	transfer string
}

func newFilesFixture(t *testing.T) *filesFixture {
	t.Helper()
	root := t.TempDir()
	c := config.Defaults()
	c.AppsRoot = root + "/apps"
	app := c.AppsRoot + "/shop"
	for _, d := range []string{app + "/source", root + "/state/apps"} {
		must(t, os.MkdirAll(d, 0o750))
	}
	must(t, os.WriteFile(app+"/source/index.php", []byte("<?php echo 1;"), 0o640))
	must(t, os.WriteFile(app+"/source/.env", []byte("APP_KEY=secret"), 0o600))
	must(t, os.WriteFile(root+"/state/apps/shop.json", []byte(`{"slug":"shop"}`), 0o640))
	transfer := root + "/transfer"
	must(t, os.Mkdir(transfer, 0o700))
	r := &helperRunner{t: t}
	d := &Deps{Config: c, Runner: r, Apps: apps.Registry{Dir: root + "/state/apps"},
		Host: fakeHost{users: map[string]bool{"co-shop": true}}, Transfers: TransferDir{Dir: transfer},
		FilesHelperPath: "/test/cloudops-agent"}
	return &filesFixture{d: d, runner: r, app: app, transfer: transfer}
}

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func (f *filesFixture) call(t *testing.T, op string, params map[string]any) (map[string]any, *protocol.Error) {
	t.Helper()
	raw, _ := json.Marshal(params)
	res, perr := f.d.filesOp(op)(context.Background(), Call{ID: "t", Caller: audit.Caller{UID: uint32(os.Getuid()), GID: uint32(os.Getgid()), Role: "panel"}, Params: raw})
	if perr != nil {
		return nil, perr
	}
	b, _ := json.Marshal(res)
	// The server refuses to send a result that breaks its contract: so do the tests.
	set, err := contracts.Load()
	must(t, err)
	inst, err := contracts.DecodeInstance(b)
	must(t, err)
	if err := set.ValidateResult("filesystem."+op, inst); err != nil {
		t.Fatalf("filesystem.%s result breaks its contract: %v: %s", op, err, b)
	}
	var m map[string]any
	must(t, json.Unmarshal(b, &m))
	return m, nil
}

const tid = "0123456789abcdef0123456789abcdef"

func TestFilesListRunsTheHelperAsTheWebsiteUser(t *testing.T) {
	f := newFilesFixture(t)
	res, perr := f.call(t, "list", map[string]any{"slug": "shop", "area": "source"})
	if perr != nil {
		t.Fatal(perr)
	}
	if len(res["entries"].([]any)) != 2 || len(f.runner.calls) != 1 {
		t.Fatalf("list %v", res)
	}
	if env := strings.Join(f.runner.calls[0].Env, " "); strings.Contains(env, "PANEL") || !strings.Contains(env, "HOME=") {
		t.Fatalf("environment %q", env)
	}
}

func TestFilesUnknownWebsiteNeverStartsTheHelper(t *testing.T) {
	f := newFilesFixture(t)
	_, perr := f.call(t, "list", map[string]any{"slug": "other", "area": "source"})
	if perr == nil || perr.Code != protocol.CodeNotFound || len(f.runner.calls) != 0 {
		t.Fatalf("%v, %d calls", perr, len(f.runner.calls))
	}
}

func TestFilesRefusalsKeepTheirCode(t *testing.T) {
	f := newFilesFixture(t)
	_, perr := f.call(t, "read", map[string]any{"slug": "shop", "area": "source", "path": ".env"})
	if perr == nil || perr.Code != protocol.CodeDeniedResource || !strings.Contains(perr.Message, "Environment page") {
		t.Fatalf("%v", perr)
	}
	_, perr = f.call(t, "write", map[string]any{"slug": "shop", "area": "logs", "path": "x", "transfer": tid})
	if perr == nil || perr.Code != protocol.CodeDeniedResource {
		t.Fatalf("logs write: %v", perr)
	}
}

func TestFilesUploadFromTheTransferFolder(t *testing.T) {
	f := newFilesFixture(t)
	must(t, os.WriteFile(filepath.Join(f.transfer, tid), []byte("body{color:red}"), 0o600))
	res, perr := f.call(t, "upload", map[string]any{"slug": "shop", "area": "source", "path": "css/site.css", "transfer": tid, "parents": true})
	if perr != nil {
		t.Fatal(perr)
	}
	if res["size"].(float64) != 15 {
		t.Fatalf("upload %v", res)
	}
	if b, _ := os.ReadFile(f.app + "/source/css/site.css"); string(b) != "body{color:red}" {
		t.Fatalf("content %q", b)
	}
}

func TestFilesTransferFolderAndFilesMustBelongToTheCaller(t *testing.T) {
	f := newFilesFixture(t)
	up := map[string]any{"slug": "shop", "area": "source", "path": "x.txt", "transfer": tid}
	// a symlink in place of the upload (to a file the caller could not read) is refused
	must(t, os.Symlink(f.app+"/source/.env", filepath.Join(f.transfer, tid)))
	if _, perr := f.call(t, "upload", up); perr == nil || perr.Code != protocol.CodeDeniedResource {
		t.Fatalf("symlink: %v", perr)
	}
	must(t, os.Remove(filepath.Join(f.transfer, tid)))
	// a second link to another file is refused
	must(t, os.Link(f.app+"/source/index.php", filepath.Join(f.transfer, tid)))
	if _, perr := f.call(t, "upload", up); perr == nil || perr.Code != protocol.CodeDeniedResource {
		t.Fatalf("hard link: %v", perr)
	}
	must(t, os.Remove(filepath.Join(f.transfer, tid)))
	// a transfer folder others can enter is refused
	must(t, os.WriteFile(filepath.Join(f.transfer, tid), []byte("x"), 0o600))
	must(t, os.Chmod(f.transfer, 0o750))
	if _, perr := f.call(t, "upload", up); perr == nil || perr.Code != protocol.CodeDeniedResource {
		t.Fatalf("open folder: %v", perr)
	}
	if _, perr := f.call(t, "upload", map[string]any{"slug": "shop", "area": "source", "path": "x", "transfer": "../../etc/passwd"}); perr == nil {
		t.Fatal("a path as transfer id was accepted")
	}
}

func TestFilesDownloadHandsAFileToThePanel(t *testing.T) {
	f := newFilesFixture(t)
	res, perr := f.call(t, "download", map[string]any{"slug": "shop", "area": "source", "path": "index.php", "transfer": tid})
	if perr != nil {
		t.Fatal(perr)
	}
	b, err := os.ReadFile(filepath.Join(f.transfer, tid))
	if err != nil || string(b) != "<?php echo 1;" || res["size"].(float64) != 13 {
		t.Fatalf("download %v %q %v", res, b, err)
	}
	// a refused download leaves nothing in the transfer folder
	const other = "fedcba9876543210fedcba9876543210"
	if _, perr := f.call(t, "download", map[string]any{"slug": "shop", "area": "source", "path": ".env", "transfer": other}); perr == nil {
		t.Fatal("protected download allowed")
	}
	entries, _ := os.ReadDir(f.transfer)
	if len(entries) != 1 {
		t.Fatalf("transfer folder holds %d entries", len(entries))
	}
	// an existing transfer name is never overwritten
	if _, perr := f.call(t, "download", map[string]any{"slug": "shop", "area": "source", "path": "index.php", "transfer": tid}); perr == nil || perr.Code != protocol.CodeConflict {
		t.Fatalf("existing transfer: %v", perr)
	}
}

func TestEveryFilesResultMatchesItsContract(t *testing.T) {
	f := newFilesFixture(t)
	src := map[string]any{"slug": "shop", "area": "source"}
	with := func(extra map[string]any) map[string]any {
		m := map[string]any{}
		for k, v := range src {
			m[k] = v
		}
		for k, v := range extra {
			m[k] = v
		}
		return m
	}
	put := func(id, body string) { must(t, os.WriteFile(filepath.Join(f.transfer, id), []byte(body), 0o600)) }
	// a ZIP with nothing to skip: its result must still list skipped entries as []
	var zbuf bytes.Buffer
	zw := zip.NewWriter(&zbuf)
	w, _ := zw.Create("site/index.php")
	_, _ = w.Write([]byte("<?php"))
	must(t, zw.Close())
	put("aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", zbuf.String())
	put("bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb", "hello")
	steps := []struct {
		op     string
		params map[string]any
	}{
		{"list", src}, {"stat", with(map[string]any{"path": "index.php"})}, {"read", with(map[string]any{"path": "index.php"})},
		{"upload", with(map[string]any{"path": "site.zip", "transfer": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"})},
		{"extract", with(map[string]any{"path": "site.zip", "to": "x", "strip_root": true})},
		{"write", with(map[string]any{"path": "hello.txt", "transfer": "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"})},
		{"mkdir", with(map[string]any{"path": "dir"})}, {"rename", with(map[string]any{"path": "dir", "name": "folder"})},
		{"copy", with(map[string]any{"paths": []string{"hello.txt"}, "to": ""})}, {"move", with(map[string]any{"paths": []string{"hello.txt"}, "to": "folder"})},
		{"search", with(map[string]any{"query": "hello"})}, {"archive", with(map[string]any{"paths": []string{"folder"}, "to": "f.zip"})},
		{"detect", src}, {"download", with(map[string]any{"path": "index.php", "transfer": "cccccccccccccccccccccccccccccccc"})},
		{"delete", with(map[string]any{"paths": []string{"folder", "x"}})},
	}
	for _, s := range steps {
		if _, perr := f.call(t, s.op, s.params); perr != nil {
			t.Fatalf("%s: %v", s.op, perr)
		}
	}
}
