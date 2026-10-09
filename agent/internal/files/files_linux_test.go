//go:build linux

package files

import (
	"archive/zip"
	"bytes"
	"compress/flate"
	"encoding/json"
	"errors"
	"hash/crc32"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"golang.org/x/sys/unix"
)

// fixture builds an application folder like the agent's: source/, a live release behind
// current, shared/storage, logs, and something outside the application to try to reach.
type fixture struct {
	root, app, outside string
}

func newFixture(t *testing.T) *fixture {
	t.Helper()
	base := t.TempDir()
	f := &fixture{root: filepath.Join(base, "apps"), outside: filepath.Join(base, "secret")}
	f.app = filepath.Join(f.root, "shop")
	must(t, os.MkdirAll(f.outside, 0o750))
	for _, d := range []string{"source/app", "releases/20261009T081500Z/public", "shared/storage/app/public", "logs"} {
		must(t, os.MkdirAll(filepath.Join(f.app, d), 0o750))
	}
	must(t, os.Symlink("releases/20261009T081500Z", filepath.Join(f.app, "current")))
	must(t, os.WriteFile(filepath.Join(f.outside, "passwd"), []byte("root:x:0:0"), 0o640))
	must(t, os.WriteFile(filepath.Join(f.app, "source/index.php"), []byte("<?php echo 'hi';\n"), 0o640))
	must(t, os.WriteFile(filepath.Join(f.app, "source/.env"), []byte("APP_KEY=secret\n"), 0o600))
	must(t, os.WriteFile(filepath.Join(f.app, "releases/20261009T081500Z/public/index.php"), []byte("live"), 0o640))
	must(t, os.WriteFile(filepath.Join(f.app, "logs/deploy-1.log"), []byte("ok\n"), 0o640))
	return f
}

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func (f *fixture) do(t *testing.T, req Request, in []byte) (map[string]any, *Error) {
	t.Helper()
	req.AppsRoot, req.Slug = f.root, "shop"
	if req.Area == "" {
		req.Area = AreaSource
	}
	if e := req.Validate(); e != nil {
		return nil, e
	}
	var out bytes.Buffer
	res, err := run(&req, bytes.NewReader(in), &out)
	if err != nil {
		var fe *Error
		if !errors.As(err, &fe) {
			t.Fatalf("%s: non-protocol error %v", req.Op, err)
		}
		return nil, fe
	}
	if req.Op == "download" {
		return map[string]any{"bytes": out.Bytes()}, nil
	}
	b, _ := json.Marshal(res)
	var m map[string]any
	_ = json.Unmarshal(b, &m)
	return m, nil
}

func wantCode(t *testing.T, e *Error, code string) {
	t.Helper()
	if e == nil || e.Code != code {
		t.Fatalf("want %s, got %v", code, e)
	}
}

func TestListShowsEntriesAndHidesTemporaryFiles(t *testing.T) {
	f := newFixture(t)
	must(t, os.WriteFile(filepath.Join(f.app, "source", tmpPrefix+"x.tmp"), nil, 0o640))
	res, e := f.do(t, Request{Op: "list"}, nil)
	if e != nil {
		t.Fatal(e)
	}
	names := []string{}
	for _, x := range res["entries"].([]any) {
		m := x.(map[string]any)
		names = append(names, m["name"].(string))
		if m["name"] == ".env" && m["protected"] != true {
			t.Fatal(".env must be marked protected")
		}
	}
	if strings.Join(names, ",") != "app,.env,index.php" {
		t.Fatalf("entries %v (folders first, then names, no temporary file)", names)
	}
}

func TestSymlinksNeverLeadOutside(t *testing.T) {
	f := newFixture(t)
	must(t, os.Symlink(f.outside, filepath.Join(f.app, "source/evil")))
	must(t, os.Symlink(filepath.Join(f.outside, "passwd"), filepath.Join(f.app, "source/abs")))
	must(t, os.Symlink("..", filepath.Join(f.app, "source/up")))
	must(t, os.Symlink("index.php", filepath.Join(f.app, "source/inside")))
	for _, p := range []string{"evil/passwd", "abs", "up/releases", "inside", "evil"} {
		if _, e := f.do(t, Request{Op: "read", Path: p}, nil); e == nil || e.Code == "" {
			t.Errorf("read %s was allowed", p)
		}
	}
	if _, e := f.do(t, Request{Op: "list", Path: "evil"}, nil); e == nil || e.Code != CodeDenied {
		t.Errorf("listing a symlinked folder: %v, want denied", e)
	}
	if _, e := f.do(t, Request{Op: "write", Path: "evil/planted", Size: 1}, []byte("x")); e == nil {
		t.Error("writing through a symlink was allowed")
	}
	if _, e := f.do(t, Request{Op: "extract", Path: "evil/x.zip", To: "x"}, nil); e == nil {
		t.Error("extracting through a symlink was allowed")
	}
	// deleting a symlink removes the link, never its target
	if _, e := f.do(t, Request{Op: "delete", Paths: []string{"evil"}}, nil); e != nil {
		t.Fatal(e)
	}
	if _, err := os.Stat(filepath.Join(f.outside, "passwd")); err != nil {
		t.Fatal("the symlink's target was touched")
	}
}

func TestTheApplicationFolderMustNotBeASymlink(t *testing.T) {
	f := newFixture(t)
	must(t, os.Rename(f.app, f.app+"-real"))
	must(t, os.Symlink(f.app+"-real", f.app))
	_, e := f.do(t, Request{Op: "list"}, nil)
	wantCode(t, e, CodeDenied)
}

func TestProtectedFilesAreNeverReadWrittenOrRemoved(t *testing.T) {
	f := newFixture(t)
	for _, r := range []Request{
		{Op: "read", Path: ".env"}, {Op: "download", Path: ".env"}, {Op: "write", Path: ".env", Overwrite: true},
		{Op: "write", Path: "app/.env.production"}, {Op: "delete", Paths: []string{".env"}}, {Op: "rename", Path: "index.php", Name: ".env"},
		{Op: "move", Paths: []string{".env"}, To: "app"}, {Op: "copy", Paths: []string{".env"}, To: "app"}, {Op: "mkdir", Path: ".ssh"},
		{Op: "write", Path: "keys/server.key"},
	} {
		if _, e := f.do(t, r, nil); e == nil || e.Code != CodeDenied {
			t.Errorf("%s %s%v: %v, want denied", r.Op, r.Path, r.Paths, e)
		}
	}
	// a folder holding a protected file is not deleted, and nothing else in the request is
	_, e := f.do(t, Request{Op: "delete", Paths: []string{"app", "."}}, nil)
	wantCode(t, e, CodeInvalid)
	must(t, os.WriteFile(filepath.Join(f.app, "source/app/id_rsa"), []byte("key"), 0o600))
	_, e = f.do(t, Request{Op: "delete", Paths: []string{"index.php", "app"}}, nil)
	wantCode(t, e, CodeDenied)
	if _, err := os.Stat(filepath.Join(f.app, "source/index.php")); err != nil {
		t.Fatal("index.php was deleted although the request was refused")
	}
	if b, _ := os.ReadFile(filepath.Join(f.app, "source/.env")); string(b) != "APP_KEY=secret\n" {
		t.Fatal(".env changed")
	}
}

func TestWriteReadAndConflicts(t *testing.T) {
	f := newFixture(t)
	res, e := f.do(t, Request{Op: "read", Path: "index.php"}, nil)
	if e != nil || res["content"] != "<?php echo 'hi';\n" {
		t.Fatalf("read: %v %v", res, e)
	}
	sum := res["sha256"].(string)
	_, e = f.do(t, Request{Op: "write", Path: "index.php", Size: 4}, []byte("new!"))
	wantCode(t, e, CodeConflict) // exists, no overwrite, no expected sum
	if _, e := f.do(t, Request{Op: "write", Path: "index.php", ExpectedSHA256: sum, Size: 4}, []byte("new!")); e != nil {
		t.Fatal(e)
	}
	_, e = f.do(t, Request{Op: "write", Path: "index.php", ExpectedSHA256: sum, Size: 4}, []byte("old?"))
	wantCode(t, e, CodeConflict) // changed since it was opened
	if b, _ := os.ReadFile(filepath.Join(f.app, "source/index.php")); string(b) != "new!" {
		t.Fatalf("content %q", b)
	}
	st, _ := os.Stat(filepath.Join(f.app, "source/index.php"))
	if st.Mode().Perm() != 0o640 {
		t.Fatalf("mode %v, want the original 0640 kept", st.Mode().Perm())
	}
	// binary and oversized files are described, not returned
	must(t, os.WriteFile(filepath.Join(f.app, "source/logo.png"), []byte{0x89, 'P', 'N', 'G', 0, 1, 2}, 0o640))
	res, _ = f.do(t, Request{Op: "read", Path: "logo.png"}, nil)
	if res["binary"] != true || res["content"] != nil {
		t.Fatalf("binary read %v", res)
	}
	res, _ = f.do(t, Request{Op: "read", Path: "index.php", Limits: Limits{EditorBytes: 2, UploadBytes: 1, ExtractBytes: 1, CopyBytes: 1, Entries: 1, ListEntries: 1}}, nil)
	if res["too_large"] != true {
		t.Fatalf("large read %v", res)
	}
}

func TestUploadIsAllOrNothing(t *testing.T) {
	f := newFixture(t)
	if _, e := f.do(t, Request{Op: "upload", Path: "assets/css/site.css", Parents: true, Size: 5}, []byte("body{")); e != nil {
		t.Fatal(e)
	}
	// fewer bytes than announced: nothing is left behind
	_, e := f.do(t, Request{Op: "upload", Path: "big.bin", Size: 10}, []byte("short"))
	wantCode(t, e, CodeFailed)
	// more than the limit
	l := DefaultLimits()
	l.UploadBytes = 3
	_, e = f.do(t, Request{Op: "upload", Path: "big.bin", Limits: l}, []byte("too long"))
	wantCode(t, e, CodeState)
	entries, _ := os.ReadDir(filepath.Join(f.app, "source"))
	for _, x := range entries {
		if x.Name() == "big.bin" || strings.HasPrefix(x.Name(), tmpPrefix) {
			t.Fatalf("left behind: %s", x.Name())
		}
	}
}

func TestFolderOperations(t *testing.T) {
	f := newFixture(t)
	if _, e := f.do(t, Request{Op: "mkdir", Path: "app/Models"}, nil); e != nil {
		t.Fatal(e)
	}
	_, e := f.do(t, Request{Op: "mkdir", Path: "app/Models"}, nil)
	wantCode(t, e, CodeConflict)
	if _, e := f.do(t, Request{Op: "rename", Path: "app/Models", Name: "Entities"}, nil); e != nil {
		t.Fatal(e)
	}
	if _, e := f.do(t, Request{Op: "move", Paths: []string{"index.php"}, To: "app"}, nil); e != nil {
		t.Fatal(e)
	}
	_, e = f.do(t, Request{Op: "move", Paths: []string{"app"}, To: "app/Entities"}, nil)
	wantCode(t, e, CodeInvalid) // into itself
	res, e := f.do(t, Request{Op: "copy", Paths: []string{"app/index.php"}, To: "app"}, nil)
	if e != nil || res["copied"].([]any)[0] != "app/index (copy).php" {
		t.Fatalf("copy next to the original: %v %v", res, e)
	}
	must(t, os.Symlink("/etc/passwd", filepath.Join(f.app, "source/app/link")))
	res, e = f.do(t, Request{Op: "copy", Paths: []string{"app"}, To: ""}, nil)
	if e != nil || res["skipped"].(float64) != 1 {
		t.Fatalf("copy of a folder (symlink skipped): %v %v", res, e)
	}
	if _, err := os.Lstat(filepath.Join(f.app, "source/app (copy)/link")); err == nil {
		t.Fatal("a symlink was copied")
	}
	res, e = f.do(t, Request{Op: "search", Query: "INDEX"}, nil)
	if e != nil || len(res["results"].([]any)) != 4 { // index.php and its copy, in app and in app (copy)
		t.Fatalf("search: %v %v", res, e)
	}
	if _, e := f.do(t, Request{Op: "delete", Paths: []string{"app (copy)"}}, nil); e != nil {
		t.Fatal(e)
	}
}

func TestAreasAndReadOnlyLogs(t *testing.T) {
	f := newFixture(t)
	res, e := f.do(t, Request{Op: "read", Area: AreaLive, Path: "public/index.php"}, nil)
	if e != nil || res["content"] != "live" {
		t.Fatalf("live area: %v %v", res, e)
	}
	if _, e := f.do(t, Request{Op: "write", Area: AreaLogs, Path: "x.log"}, nil); e == nil {
		t.Fatal("logs must be read-only")
	}
	if _, e := f.do(t, Request{Op: "list", Area: AreaStorage, Path: "app/public"}, nil); e != nil {
		t.Fatal(e)
	}
	// a current link that does not name a release is refused
	must(t, os.Remove(filepath.Join(f.app, "current")))
	must(t, os.Symlink(f.outside, filepath.Join(f.app, "current")))
	_, e = f.do(t, Request{Op: "list", Area: AreaLive}, nil)
	wantCode(t, e, CodeNotFound)
	// a missing source area lists as empty and is created by the first upload
	must(t, os.RemoveAll(filepath.Join(f.app, "source")))
	res, e = f.do(t, Request{Op: "list"}, nil)
	if e != nil || res["exists"] != false {
		t.Fatalf("missing source: %v %v", res, e)
	}
	if _, e := f.do(t, Request{Op: "upload", Path: "index.html", Size: 2}, []byte("hi")); e != nil {
		t.Fatal(e)
	}
}

// zipOf builds an archive; a nil body makes a folder entry, a body starting with "->" a symlink.
func zipOf(t *testing.T, files map[string]string) []byte {
	t.Helper()
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	for name, body := range files {
		h := &zip.FileHeader{Name: name, Method: zip.Deflate}
		switch {
		case strings.HasSuffix(name, "/"):
			h.SetMode(os.ModeDir | 0o755)
		case strings.HasPrefix(body, "->"):
			h.SetMode(os.ModeSymlink | 0o777)
			body = body[2:]
		default:
			h.SetMode(0o644)
		}
		w, err := zw.CreateHeader(h)
		must(t, err)
		_, _ = w.Write([]byte(body))
	}
	must(t, zw.Close())
	return buf.Bytes()
}

func (f *fixture) put(t *testing.T, name string, b []byte) {
	t.Helper()
	must(t, os.WriteFile(filepath.Join(f.app, "source", name), b, 0o640))
}

func TestExtractIsSafe(t *testing.T) {
	f := newFixture(t)
	f.put(t, "site.zip", zipOf(t, map[string]string{
		"project-main/":                  "",
		"project-main/index.php":         "<?php",
		"project-main/public/":           "",
		"project-main/public/app.css":    "body{}",
		"project-main/.env":              "APP_KEY=leak",
		"project-main/link":              "->/etc/passwd",
		"project-main/__MACOSX/._x":      "junk",
		"project-main/sub/.DS_Store":     "junk",
		"project-main/storage/logs/.gi":  "x",
		"project-main/config/server.key": "PRIVATE",
	}))
	res, e := f.do(t, Request{Op: "extract", Path: "site.zip", To: "site", StripRoot: true}, nil)
	if e != nil {
		t.Fatal(e)
	}
	if res["files"].(float64) != 3 {
		t.Fatalf("extract result %v", res)
	}
	for _, p := range []string{"site/index.php", "site/public/app.css", "site/storage/logs/.gi"} {
		if _, err := os.Stat(filepath.Join(f.app, "source", p)); err != nil {
			t.Fatalf("%s missing", p)
		}
	}
	for _, p := range []string{"site/.env", "site/link", "site/__MACOSX", "site/sub/.DS_Store", "site/config/server.key", "site/project-main"} {
		if _, err := os.Lstat(filepath.Join(f.app, "source", p)); err == nil {
			t.Fatalf("%s was extracted", p)
		}
	}
	if len(res["skipped"].([]any)) != 3 {
		t.Fatalf("skipped %v (.env, symlink, key)", res["skipped"])
	}
	// into the same existing folder again: every file collides
	_, e = f.do(t, Request{Op: "extract", Path: "site.zip", To: "site", StripRoot: true}, nil)
	wantCode(t, e, CodeConflict)
	if _, e := f.do(t, Request{Op: "extract", Path: "site.zip", To: "site", StripRoot: true, Overwrite: true}, nil); e != nil {
		t.Fatal(e)
	}
}

func TestExtractRefusesZipSlipAndAbsolutePaths(t *testing.T) {
	for _, evil := range []string{"../../outside.php", "a/../../outside.php", "/etc/cron.d/x", "..\\..\\win.php"} {
		f := newFixture(t)
		f.put(t, "evil.zip", zipOf(t, map[string]string{"ok.txt": "fine", evil: "<?php system($_GET[0]);"}))
		_, e := f.do(t, Request{Op: "extract", Path: "evil.zip", To: "out"}, nil)
		if e == nil || e.Code != CodeInvalid {
			t.Fatalf("%q: %v, want invalid", evil, e)
		}
		if _, err := os.Stat(filepath.Join(f.app, "source/out")); err == nil {
			t.Fatalf("%q: something was extracted", evil)
		}
	}
}

// rawZip writes one member with chosen declared sizes, to lie about them.
func rawZip(t *testing.T, name string, payload []byte, declared uint64) []byte {
	t.Helper()
	var comp bytes.Buffer
	fw, _ := flate.NewWriter(&comp, flate.BestCompression)
	_, _ = fw.Write(payload)
	_ = fw.Close()
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	w, err := zw.CreateRaw(&zip.FileHeader{Name: name, Method: zip.Deflate, CRC32: crc32.ChecksumIEEE(payload),
		CompressedSize64: uint64(comp.Len()), UncompressedSize64: declared})
	must(t, err)
	_, _ = io.Copy(w, &comp)
	must(t, zw.Close())
	return buf.Bytes()
}

func TestExtractRefusesBombsAndLiesAndLeavesNothing(t *testing.T) {
	f := newFixture(t)
	// declares 10 bytes but expands to 1 MiB: stopped at byte 11, nothing kept
	f.put(t, "liar.zip", rawZip(t, "big.txt", bytes.Repeat([]byte("A"), 1<<20), 10))
	_, e := f.do(t, Request{Op: "extract", Path: "liar.zip", To: "liar"}, nil)
	wantCode(t, e, CodeInvalid)
	// declares a huge expansion ratio
	f.put(t, "bomb.zip", rawZip(t, "zeros.bin", make([]byte, 64<<10), 200<<20))
	_, e = f.do(t, Request{Op: "extract", Path: "bomb.zip", To: "bomb"}, nil)
	wantCode(t, e, CodeInvalid)
	// more than the extraction limit
	l := DefaultLimits()
	l.ExtractBytes = 1000
	f.put(t, "large.zip", zipOf(t, map[string]string{"a.txt": strings.Repeat("x", 2000)}))
	_, e = f.do(t, Request{Op: "extract", Path: "large.zip", To: "large", Limits: l}, nil)
	wantCode(t, e, CodeState)
	entries, _ := os.ReadDir(filepath.Join(f.app, "source"))
	for _, x := range entries {
		if x.Name() == "liar" || x.Name() == "bomb" || x.Name() == "large" || strings.HasPrefix(x.Name(), tmpPrefix) {
			t.Fatalf("left behind after a refused extraction: %s", x.Name())
		}
	}
	// not a ZIP
	f.put(t, "fake.zip", []byte("not a zip"))
	_, e = f.do(t, Request{Op: "extract", Path: "fake.zip", To: "x"}, nil)
	wantCode(t, e, CodeInvalid)
}

func TestArchiveAndDownload(t *testing.T) {
	f := newFixture(t)
	_, e := f.do(t, Request{Op: "archive", Paths: []string{"app", "index.php", "../x"}, To: "backup.zip"}, nil)
	wantCode(t, e, CodeInvalid)
	must(t, os.WriteFile(filepath.Join(f.app, "source/app/Kernel.php"), []byte("<?php"), 0o640))
	res, e := f.do(t, Request{Op: "archive", Paths: []string{"app", "index.php"}, To: "backup.zip"}, nil)
	if e != nil {
		t.Fatal(e)
	}
	zr, err := zip.OpenReader(filepath.Join(f.app, "source/backup.zip"))
	must(t, err)
	names := []string{}
	for _, x := range zr.File {
		names = append(names, x.Name)
	}
	_ = zr.Close()
	if strings.Join(names, ",") != "app/,app/Kernel.php,index.php" {
		t.Fatalf("archive holds %v (%v)", names, res)
	}
	// a folder downloads as a ZIP that never holds a protected file
	out, e := f.do(t, Request{Op: "download"}, nil)
	if e != nil {
		t.Fatal(e)
	}
	b := out["bytes"].([]byte)
	zr2, err := zip.NewReader(bytes.NewReader(b), int64(len(b)))
	must(t, err)
	for _, x := range zr2.File {
		if strings.Contains(x.Name, ".env") {
			t.Fatal("the download holds .env")
		}
	}
	out, e = f.do(t, Request{Op: "download", Path: "index.php"}, nil)
	if e != nil || string(out["bytes"].([]byte)) != "<?php echo 'hi';\n" {
		t.Fatalf("file download: %v", e)
	}
}

func TestMainReadsOneLineAndRejectsUnknownFields(t *testing.T) {
	f := newFixture(t)
	line, _ := json.Marshal(Request{Op: "list", AppsRoot: f.root, Slug: "shop", Area: AreaSource})
	var out, errb bytes.Buffer
	if code := Main(bytes.NewReader(append(line, '\n')), &out, &errb); code != 0 {
		t.Fatalf("exit %d: %s", code, errb.String())
	}
	if !strings.Contains(out.String(), `"index.php"`) {
		t.Fatalf("output %s", out.String())
	}
	out.Reset()
	errb.Reset()
	if code := Main(strings.NewReader(`{"op":"list","command":"id"}`+"\n"), &out, &errb); code != 2 || !strings.Contains(errb.String(), "invalid_params") {
		t.Fatalf("unknown field accepted: %d %s", code, errb.String())
	}
}

// The agent's systemd unit blocks openat2 (RestrictSUIDSGID): every rule must hold the same
// with the component-by-component walk that replaces it there.
func TestEverythingAlsoHoldsWithoutOpenat2(t *testing.T) {
	noOpenat2.Store(true)
	defer noOpenat2.Store(false)
	for name, test := range map[string]func(*testing.T){
		"list": TestListShowsEntriesAndHidesTemporaryFiles, "symlinks": TestSymlinksNeverLeadOutside,
		"app folder": TestTheApplicationFolderMustNotBeASymlink, "protected": TestProtectedFilesAreNeverReadWrittenOrRemoved,
		"write": TestWriteReadAndConflicts, "upload": TestUploadIsAllOrNothing, "folders": TestFolderOperations,
		"areas": TestAreasAndReadOnlyLogs, "extract": TestExtractIsSafe, "zip slip": TestExtractRefusesZipSlipAndAbsolutePaths,
		"bombs": TestExtractRefusesBombsAndLiesAndLeavesNothing, "archive": TestArchiveAndDownload,
	} {
		t.Run(name, test)
	}
}

func TestWalkRefusesWhatOpenat2Refuses(t *testing.T) {
	f := newFixture(t)
	must(t, os.Symlink(f.outside, filepath.Join(f.app, "source/out")))
	must(t, os.Symlink("index.php", filepath.Join(f.app, "source/alias.php")))
	root, err := unix.Open(filepath.Join(f.app, "source"), unix.O_RDONLY|unix.O_DIRECTORY, 0)
	must(t, err)
	defer func() { _ = unix.Close(root) }()
	for rel, want := range map[string]error{
		"out/passwd": unix.ELOOP, "out": unix.ELOOP, "alias.php": unix.ELOOP, "../shop": unix.EXDEV, "/etc/passwd": unix.EXDEV, "a//b": unix.EXDEV,
	} {
		if fd, err := walk(root, rel, unix.O_RDONLY, 0); !errors.Is(err, want) {
			if err == nil {
				_ = unix.Close(fd)
			}
			t.Errorf("walk(%q) = %v, want %v", rel, err, want)
		}
	}
	if fd, err := walk(root, "out", unix.O_PATH, 0); !errors.Is(err, unix.ELOOP) {
		if err == nil {
			_ = unix.Close(fd)
		}
		t.Errorf("walk O_PATH on a symlink = %v, want ELOOP", err)
	}
	if fd, err := walk(root, "out", unix.O_RDONLY|unix.O_DIRECTORY, 0); !errors.Is(err, unix.ELOOP) {
		if err == nil {
			_ = unix.Close(fd)
		}
		t.Errorf("walk O_DIRECTORY on a symlink = %v, want ELOOP", err)
	}
	fd, err := walk(root, "app", unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		t.Fatal(err)
	}
	_ = unix.Close(fd)
}

func TestDetectRecognisesLaravelPHPAndStaticWebsites(t *testing.T) {
	f := newFixture(t)
	put := func(rel, body string) {
		p := filepath.Join(f.app, "source", rel)
		must(t, os.MkdirAll(filepath.Dir(p), 0o750))
		must(t, os.WriteFile(p, []byte(body), 0o640))
	}
	// a GitHub-style ZIP: everything inside one top folder
	must(t, os.RemoveAll(filepath.Join(f.app, "source")))
	put("shop-main/artisan", "#!/usr/bin/env php")
	put("shop-main/composer.json", `{"require":{"php":"^8.2","laravel/framework":"^11.0"}}`)
	put("shop-main/public/index.php", "<?php")
	put("shop-main/package.json", "{}")
	put("shop-main/.env.example", "APP_NAME=Shop\nDB_CONNECTION=sqlite\n")
	put("shop-main/.env", "APP_KEY=leaked")
	res, e := f.do(t, Request{Op: "detect"}, nil)
	if e != nil {
		t.Fatal(e)
	}
	if res["type"] != "laravel" || res["document_root"] != "public" || res["root"] != "shop-main" || res["php"] != "^8.2" ||
		res["framework"] != "^11.0" || res["database"] != true || res["package_json"] != true || len(res["exposed_secrets"].([]any)) != 1 {
		t.Fatalf("laravel: %v", res)
	}
	must(t, os.RemoveAll(filepath.Join(f.app, "source")))
	put("index.php", "<?php echo 1;")
	put("composer.json", `{"require":{"php":">=8.1"}}`)
	put(".env.example", "DB_CONNECTION=mysql\n")
	res, _ = f.do(t, Request{Op: "detect"}, nil)
	if res["type"] != "php" || res["document_root"] != "." || res["database"] != true || len(res["notes"].([]any)) != 1 {
		t.Fatalf("php at the top: %v", res)
	}
	must(t, os.RemoveAll(filepath.Join(f.app, "source")))
	put("public/index.html", "<h1>hi</h1>")
	res, _ = f.do(t, Request{Op: "detect"}, nil)
	if res["type"] != "static" || res["document_root"] != "public" || res["database"] != false {
		t.Fatalf("static: %v", res)
	}
}

func TestPublishCopiesTheSourceIntoANewRelease(t *testing.T) {
	f := newFixture(t)
	must(t, os.MkdirAll(filepath.Join(f.app, "source/public"), 0o750))
	must(t, os.WriteFile(filepath.Join(f.app, "source/public/index.php"), []byte("<?php"), 0o640))
	must(t, os.WriteFile(filepath.Join(f.app, "source/artisan"), []byte("#!php"), 0o750))
	must(t, os.Symlink("/etc/passwd", filepath.Join(f.app, "source/public/passwd")))
	res, e := f.do(t, Request{Op: "publish", To: "releases/20261010T000000Z"}, nil)
	if e != nil {
		t.Fatal(e)
	}
	rel := filepath.Join(f.app, "releases/20261010T000000Z")
	if res["files"].(float64) != 3 || res["skipped"].(float64) != 2 { // index.php, artisan, app/.. ; .env and the symlink left out
		t.Fatalf("publish %v", res)
	}
	for _, p := range []string{"public/index.php", "artisan"} {
		if _, err := os.Stat(filepath.Join(rel, p)); err != nil {
			t.Fatalf("%s missing from the release", p)
		}
	}
	if st, _ := os.Stat(filepath.Join(rel, "artisan")); st.Mode().Perm() != 0o750 {
		t.Fatalf("artisan mode %v, want 0750 (executable kept)", st.Mode().Perm())
	}
	for _, p := range []string{".env", "public/passwd"} {
		if _, err := os.Lstat(filepath.Join(rel, p)); err == nil {
			t.Fatalf("%s was published", p)
		}
	}
	_, e = f.do(t, Request{Op: "publish", To: "releases/20261010T000000Z"}, nil)
	wantCode(t, e, CodeConflict) // never over an existing release
	for _, to := range []string{"current", "releases/../../etc", "shared/storage", "releases/x"} {
		if _, e := f.do(t, Request{Op: "publish", To: to}, nil); e == nil || e.Code != CodeInvalid {
			t.Fatalf("publish to %q: %v", to, e)
		}
	}
	if _, e := f.do(t, Request{Op: "publish", Area: AreaLive, To: "releases/20261011T000000Z"}, nil); e == nil {
		t.Fatal("publish from another area was accepted")
	}
	must(t, os.RemoveAll(filepath.Join(f.app, "source")))
	_, e = f.do(t, Request{Op: "publish", To: "releases/20261011T000000Z"}, nil)
	wantCode(t, e, CodeState)
}

func TestExtractKeepsALonePublicFolder(t *testing.T) {
	f := newFixture(t)
	f.put(t, "static.zip", zipOf(t, map[string]string{"public/index.html": "<h1>hi</h1>", "public/app.css": "body{}"}))
	if _, e := f.do(t, Request{Op: "extract", Path: "static.zip", To: "site", StripRoot: true}, nil); e != nil {
		t.Fatal(e)
	}
	if _, err := os.Stat(filepath.Join(f.app, "source/site/public/index.html")); err != nil {
		t.Fatal("a lone public/ folder must not be stripped")
	}
}
