//go:build linux

package backup

import (
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// fakeDB "dumps" a fixed text and records imports.
type fakeDB struct {
	imported    string
	recreated   bool
	dumpErrors  bool
	failImports int // the next n imports fail
	imports     int
}

func (f *fakeDB) Dump(_ context.Context, _ string, w io.Writer) error {
	if f.dumpErrors {
		return errors.New("dump failed")
	}
	_, err := io.WriteString(w, "CREATE TABLE fixture_items (id int);\nINSERT INTO fixture_items VALUES (1);\n")
	return err
}
func (f *fakeDB) Recreate(context.Context, string) error { f.recreated = true; return nil }
func (f *fakeDB) Import(_ context.Context, _ string, r io.Reader) error {
	b, err := io.ReadAll(r)
	f.imports++
	if f.failImports > 0 {
		f.failImports--
		return errors.New("import failed")
	}
	f.imported = string(b)
	return err
}

// fakeTar: --create writes a fixed archive body; --extract writes marker into the directory.
type fakeTar struct{ extracted string }

func (f *fakeTar) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	if c.Args[0] == "--create" {
		_, _ = c.StdoutWriter.Write([]byte("tar-bytes"))
		return system.Result{}, nil
	}
	b, _ := io.ReadAll(c.StdinReader)
	f.extracted = string(b)
	for _, a := range c.Args {
		if dir, ok := strings.CutPrefix(a, "--directory="); ok {
			_ = os.WriteFile(dir+"/.env", []byte("APP_KEY=restored\n"), 0o600)
		}
	}
	return system.Result{}, nil
}

func testEngine(t *testing.T) (*Engine, *fakeDB, *fakeTar, apps.Application) {
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{root + "/denied/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(root+"/apps/shop/shared", 0o750); err != nil {
		t.Fatal(err)
	}
	_ = os.WriteFile(root+"/apps/shop/shared/.env", []byte("APP_KEY=live\n"), 0o600)
	db, tar := &fakeDB{}, &fakeTar{}
	uid, gid := uint32(os.Getuid()), uint32(os.Getgid())
	e := &Engine{Runner: tar, FS: fsx.FS{Own: own}, DB: db, Root: root + "/backups", AppsRoot: root + "/apps", Version: "test",
		IDs: func(string) (uint32, uint32, error) { return uid, gid, nil }, KeepOwner: true}
	return e, db, tar, apps.Application{Slug: "shop", LinuxUser: "co-shop", Database: &apps.Database{Name: "co_shop", User: "co_shop"}}
}

func TestRunListAndRestore(t *testing.T) {
	e, db, tar, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	if !s.Database || !s.Files || s.Location != "local" || len(s.SHA256) != 64 || s.SizeBytes == 0 {
		t.Fatalf("summary %+v", s)
	}
	for _, f := range []string{"db.sql.gz", "shared.tar.gz", "manifest.json"} {
		fi, err := os.Stat(e.dir("shop", s.ID) + "/" + f)
		if err != nil || fi.Mode().Perm() != 0o600 {
			t.Fatalf("%s: %v %v", f, fi, err)
		}
	}
	list, err := e.List("shop")
	if err != nil || len(list) != 1 || list[0] != s {
		t.Fatalf("list %+v %v (want %+v)", list, err, s)
	}

	dbOK, filesOK, _, err := e.Restore(context.Background(), app, s.ID)
	if err != nil || !dbOK || !filesOK {
		t.Fatalf("restore: %v %v %v", dbOK, filesOK, err)
	}
	if !db.recreated || !strings.Contains(db.imported, "INSERT INTO fixture_items") {
		t.Fatalf("database not restored: %q", db.imported)
	}
	if tar.extracted != "tar-bytes" {
		t.Fatalf("archive not extracted: %q", tar.extracted)
	}
	env, _ := os.ReadFile(e.AppsRoot + "/shop/shared/.env")
	if string(env) != "APP_KEY=restored\n" {
		t.Fatalf("shared/ was not swapped: %q", env)
	}
	if entries, _ := os.ReadDir(e.AppsRoot + "/shop"); len(entries) != 1 {
		t.Fatalf("staging or old directories left behind: %v", entries)
	}
}

func TestRestoreRefusesACorruptBackupAndChangesNothing(t *testing.T) {
	e, db, _, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	f := e.dir("shop", s.ID) + "/db.sql.gz"
	b, _ := os.ReadFile(f)
	b[len(b)-1] ^= 0xff
	_ = os.WriteFile(f, b, 0o600)
	if _, _, _, err := e.Restore(context.Background(), app, s.ID); !errors.Is(err, ErrCorrupt) {
		t.Fatalf("corrupt backup: %v", err)
	}
	if db.recreated {
		t.Fatal("the database was touched")
	}
	if env, _ := os.ReadFile(e.AppsRoot + "/shop/shared/.env"); !bytes.Equal(env, []byte("APP_KEY=live\n")) {
		t.Fatal("shared/ was touched")
	}
}

func TestRestoreNeedsTheDatabase(t *testing.T) {
	e, _, _, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	app.Database = nil
	if _, _, _, err := e.Restore(context.Background(), app, s.ID); !errors.Is(err, ErrNoDB) {
		t.Fatalf("got %v", err)
	}
	if _, _, _, err := e.Restore(context.Background(), app, "20990101T000000Z"); !errors.Is(err, ErrNotFound) {
		t.Fatalf("unknown backup: %v", err)
	}
	if _, _, _, err := e.Restore(context.Background(), app, "../../etc"); !errors.Is(err, ErrNotFound) {
		t.Fatalf("path in the id: %v", err)
	}
}

func TestAFailedRunLeavesNothingAndRetentionKeepsSeven(t *testing.T) {
	e, db, _, app := testEngine(t)
	db.dumpErrors = true
	if _, err := e.Run(context.Background(), app); err == nil {
		t.Fatal("a failed dump must fail the backup")
	}
	if list, _ := e.List("shop"); len(list) != 0 {
		t.Fatalf("a failed backup was kept: %+v", list)
	}
	db.dumpErrors = false
	for i := 0; i < Keep+2; i++ {
		if _, err := e.Run(context.Background(), app); err != nil {
			t.Fatal(err)
		}
	}
	if list, _ := e.List("shop"); len(list) != Keep {
		t.Fatalf("%d backups kept, want %d", len(list), Keep)
	}
}

func TestDefaultDestinationIsLocalOnly(t *testing.T) {
	e := &Engine{}
	if info := e.DestinationInfo(); info.Kind != "local" || info.OffServer {
		t.Errorf("default destination = %+v", info)
	}
}

func TestSafeRestoreTakesASafetyBackupFirst(t *testing.T) {
	e, _, _, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	r, err := e.SafeRestore(context.Background(), app, s.ID)
	if err != nil || !r.Database || !r.Files || r.RolledBack || r.Safety == "" || r.Safety == s.ID {
		t.Fatalf("safe restore %+v %v", r, err)
	}
	list, _ := e.List("shop")
	if len(list) != 2 || list[0].ID != r.Safety || list[0].Label != "safety" || list[1].Label != "" {
		t.Fatalf("backups after the restore: %+v", list)
	}
}

func TestSafeRestorePutsTheSafetyBackupBackWhenTheRestoreFails(t *testing.T) {
	e, db, tar, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	db.failImports = 1 // the restore's import fails; putting the safety backup back works
	r, err := e.SafeRestore(context.Background(), app, s.ID)
	if err == nil || !r.RolledBack || r.Safety == "" || db.imports != 2 || !strings.Contains(db.imported, "INSERT INTO fixture_items") {
		t.Fatalf("failed restore %+v %v (imports %d)", r, err, db.imports)
	}
	// The restore stopped at the database; putting the safety backup back restored its files too
	// (the fake tar writes its marker on every extraction).
	if tar.extracted != "tar-bytes" {
		t.Fatalf("the safety backup's files were not put back: %q", tar.extracted)
	}
}

func TestSafeRestoreChangesNothingWhenTheBackupIsCorrupt(t *testing.T) {
	e, db, _, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(e.dir("shop", s.ID)+"/db.sql.gz", []byte("tampered"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := e.SafeRestore(context.Background(), app, s.ID); !errors.Is(err, ErrCorrupt) {
		t.Fatalf("corrupt backup: %v", err)
	}
	if list, _ := e.List("shop"); len(list) != 1 || db.imports != 0 {
		t.Fatalf("a safety backup was taken or something imported for a corrupt backup: %+v, %d imports", list, db.imports)
	}
}

func TestRetentionNeverRemovesTheBackupBeingRestored(t *testing.T) {
	e, _, _, app := testEngine(t)
	var ids []string
	for i := 0; i < Keep; i++ {
		s, err := e.Run(context.Background(), app)
		if err != nil {
			t.Fatal(err)
		}
		ids = append(ids, s.ID)
	}
	oldest := ids[0]
	if _, err := e.SafeRestore(context.Background(), app, oldest); err != nil {
		t.Fatal(err)
	}
	list, _ := e.List("shop")
	found := false
	for _, s := range list {
		found = found || s.ID == oldest
	}
	if !found || len(list) != Keep+1 {
		t.Fatalf("the restored backup was pruned or retention is wrong: %d backups, oldest kept %v", len(list), found)
	}
}

func TestDelete(t *testing.T) {
	e, _, _, app := testEngine(t)
	s, err := e.Run(context.Background(), app)
	if err != nil {
		t.Fatal(err)
	}
	if err := e.Delete("shop", s.ID); err != nil {
		t.Fatal(err)
	}
	if list, _ := e.List("shop"); len(list) != 0 {
		t.Fatalf("still listed: %+v", list)
	}
	if err := e.Delete("shop", s.ID); !errors.Is(err, ErrNotFound) {
		t.Fatalf("second delete: %v", err)
	}
	if err := e.Delete("shop", "../../etc"); !errors.Is(err, ErrNotFound) {
		t.Fatalf("path as id: %v", err)
	}
}

// An upload website's only copy of its code is source/: every backup holds it, and a restore puts
// it back (swapped, never half-written). A Git website's backup does not need it.
func TestAnUploadWebsitesFilesAreBackedUpAndRestored(t *testing.T) {
	e, _, tar, app := testEngine(t)
	if err := os.MkdirAll(e.AppsRoot+"/shop/source", 0o750); err != nil {
		t.Fatal(err)
	}
	_ = os.WriteFile(e.AppsRoot+"/shop/source/index.html", []byte("<h1>edited after the backup</h1>"), 0o640)
	app.Source = apps.SourceUpload
	s, err := e.Run(context.Background(), app)
	if err != nil || !s.Source {
		t.Fatalf("run: %+v %v", s, err)
	}
	m, _, err := e.manifest("shop", s.ID)
	if err != nil || m.Source == nil || m.Source.File != "source.tar.gz" || len(m.Source.SHA256) != 64 {
		t.Fatalf("manifest: %+v %v", m.Source, err)
	}
	if err := e.Check(app, s.ID); err != nil {
		t.Fatalf("check: %v", err)
	}
	_, _, sourceOK, err := e.Restore(context.Background(), app, s.ID)
	if err != nil || !sourceOK || tar.extracted != "tar-bytes" {
		t.Fatalf("restore: %v %v", sourceOK, err)
	}
	if _, err := os.Stat(e.AppsRoot + "/shop/source/index.html"); !os.IsNotExist(err) {
		t.Fatal("source/ was not replaced by the backup's")
	}
	if _, err := os.Stat(e.AppsRoot + "/shop/source/.env"); err != nil { // the fake tar's marker
		t.Fatalf("the restored source/ is missing: %v", err)
	}
	if entries, _ := os.ReadDir(e.AppsRoot + "/shop"); len(entries) != 2 {
		t.Fatalf("staging or old directories left behind: %v", entries)
	}

	// a corrupted website-files part refuses the restore, changing nothing
	_ = os.WriteFile(e.dir("shop", s.ID)+"/source.tar.gz", []byte("tampered"), 0o600)
	if _, _, _, err := e.Restore(context.Background(), app, s.ID); !errors.Is(err, ErrCorrupt) {
		t.Fatalf("a corrupted source part: %v, want ErrCorrupt", err)
	}

	git := app
	git.Source = ""
	g, err := e.Run(context.Background(), git)
	if err != nil || g.Source {
		t.Fatalf("a Git website's backup: %+v %v", g, err)
	}
}
