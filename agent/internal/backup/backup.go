// Package backup takes and restores backups of an application: its database (mysqldump as
// cloudops_admin), its shared/ directory (.env and storage/), and, for a website deployed from its
// uploaded files, those files (source/). Directories are archived by tar running as the
// application user, so root never reads through a symlink the application planted.
//
//	/var/lib/cloudops/backups/<slug>/<id>/   root 0700
//	    db.sql.gz      shared.tar.gz    source.tar.gz (upload websites)   root 0600
//	    manifest.json  the parts' SHA-256; the backup's sha256 is the manifest's
//
// A Git website's code comes back from its repository; an upload website's only copy of its code
// is source/, so it is in every backup. Off-server copies (D-23) are made by package remote.
package backup

import (
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Programs and limits.
const (
	Tar  = "/usr/bin/tar"
	Keep = 7
)

var idRe = regexp.MustCompile(`^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)

// Errors.
var (
	ErrNotFound  = errors.New("backup: no such backup")
	ErrCorrupt   = errors.New("backup: a part does not match its checksum")
	ErrNoDB      = errors.New("backup: the backup holds a database but the application has none")
	ErrMoveFiles = errors.New("backup: shared/ could not be swapped")
	ErrSafety    = errors.New("backup: the safety backup before the restore failed; nothing was restored")
)

// Database dumps and imports an application database (mysql.Admin).
type Database interface {
	Dump(ctx context.Context, name string, w io.Writer) error
	Recreate(ctx context.Context, name string) error
	Import(ctx context.Context, name string, r io.Reader) error
}

// Part is one file of a backup.
type Part struct {
	File     string `json:"file"`
	SHA256   string `json:"sha256"`
	Size     int64  `json:"size"`
	Database string `json:"database,omitempty"`
}

// Manifest describes a backup.
type Manifest struct {
	Format       int     `json:"format"`
	ID           string  `json:"id"`
	Slug         string  `json:"slug"`
	CreatedAt    string  `json:"created_at"`
	AgentVersion string  `json:"agent_version"`
	Release      *string `json:"release"`
	Database     *Part   `json:"database"`
	Files        *Part   `json:"files"`
	// Source is the website's own files (source/), for a website deployed from its uploaded files.
	Source *Part `json:"source,omitempty"`
	// Label says why a backup was taken when it was not asked for: "safety" for the backup a
	// restore takes first.
	Label string `json:"label,omitempty"`
}

// Summary is a backup as the contracts describe it.
type Summary struct {
	ID        string `json:"id"`
	Slug      string `json:"slug"`
	CreatedAt string `json:"created_at"`
	Database  bool   `json:"database"`
	Files     bool   `json:"files"`
	Source    bool   `json:"source"`
	SizeBytes int64  `json:"size_bytes"`
	SHA256    string `json:"sha256"`
	Location  string `json:"location"`
	Label     string `json:"label,omitempty"`
}

// Engine runs backups.
type Engine struct {
	Runner   system.Runner
	FS       fsx.FS
	DB       Database
	Root     string // /var/lib/cloudops/backups
	AppsRoot string // /srv/cloudops/apps
	Version  string
	IDs      func(name string) (uint32, uint32, error)
	// KeepOwner leaves file ownership unchanged instead of root:root (unit tests run unprivileged).
	KeepOwner bool
	// Destination receives every finished backup (nil: Local, the server only).
	Destination Destination
}

func (e *Engine) root() (int, int) {
	if e.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

func (e *Engine) dir(slug, id string) string {
	return filepath.ToSlash(filepath.Join(e.Root, slug, id))
}

func (e *Engine) appDir(slug string) string { return filepath.ToSlash(filepath.Join(e.AppsRoot, slug)) }

// hashingFile writes to a file and hashes what it writes.
type hashingFile struct {
	f    *os.File
	h    io.Writer
	size int64
}

func (w *hashingFile) Write(p []byte) (int, error) {
	n, err := w.f.Write(p)
	_, _ = w.h.Write(p[:n])
	w.size += int64(n)
	return n, err
}

// create opens a new part file in a root-only backup directory.
func create(path string) (*os.File, error) {
	return os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
}

// Run takes a backup of the application.
func (e *Engine) Run(ctx context.Context, a apps.Application) (Summary, error) {
	return e.run(ctx, a, "", "")
}

// run takes a backup with a label; the retention that follows never removes keep.
func (e *Engine) run(ctx context.Context, a apps.Application, label, keep string) (Summary, error) {
	if !apps.SlugRe.MatchString(a.Slug) {
		return Summary{}, errors.New("backup: invalid slug")
	}
	id := e.newID(a.Slug)
	dir := e.dir(a.Slug, id)
	uid, gid := e.root()
	if err := e.FS.MkdirAll(filepath.Dir(dir), 0o700, uid, gid); err != nil {
		return Summary{}, err
	}
	if err := e.FS.MkdirAll(dir, 0o700, uid, gid); err != nil {
		return Summary{}, err
	}
	ok := false
	defer func() {
		if !ok {
			_ = e.FS.RemoveAll(dir)
		}
	}()
	m := Manifest{Format: 1, ID: id, Slug: a.Slug, CreatedAt: time.Now().UTC().Format(time.RFC3339),
		AgentVersion: e.Version, Release: a.CurrentRelease, Label: label}

	if a.Database != nil {
		part, err := e.dumpDatabase(ctx, dir, a.Database.Name)
		if err != nil {
			return Summary{}, fmt.Errorf("backup: database: %w", err)
		}
		m.Database = part
	}
	part, err := e.archiveDir(ctx, dir, a, "shared", "shared.tar.gz",
		"--exclude=./storage/framework/cache/data/*", "--exclude=./storage/framework/sessions/*", "--exclude=./storage/framework/views/*")
	if err != nil {
		return Summary{}, fmt.Errorf("backup: files: %w", err)
	}
	m.Files = part
	if a.Uploaded() {
		part, err := e.archiveDir(ctx, dir, a, "source", "source.tar.gz")
		if err != nil {
			return Summary{}, fmt.Errorf("backup: website files: %w", err)
		}
		m.Source = part
	}

	b, err := json.MarshalIndent(m, "", "  ")
	if err != nil {
		return Summary{}, err
	}
	if err := e.FS.WriteFileAtomic(dir+"/manifest.json", append(b, '\n'), 0o600, uid, gid); err != nil {
		return Summary{}, err
	}
	ok = true
	e.prune(a.Slug, keep)
	sum := summarize(m, b)
	if err := e.destination().Ship(ctx, a.Slug, id, dir); err != nil {
		return sum, fmt.Errorf("backup: kept on the server, but copying it to %s failed: %w", e.destination().Kind(), err)
	}
	return sum, nil
}

func (e *Engine) dumpDatabase(ctx context.Context, dir, name string) (*Part, error) {
	f, err := create(dir + "/db.sql.gz")
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	h := sha256.New()
	hf := &hashingFile{f: f, h: h}
	gz := gzip.NewWriter(hf)
	if err := e.DB.Dump(ctx, name, gz); err != nil {
		return nil, err
	}
	if err := gz.Close(); err != nil {
		return nil, err
	}
	if err := f.Sync(); err != nil {
		return nil, err
	}
	return &Part{File: "db.sql.gz", SHA256: hex.EncodeToString(h.Sum(nil)), Size: hf.size, Database: name}, nil
}

// archiveDir archives one of the application's directories (shared or source) with tar running
// as the application user: it can only read what the application can.
func (e *Engine) archiveDir(ctx context.Context, dir string, a apps.Application, name, file string, excludes ...string) (*Part, error) {
	uid, gid, err := e.IDs(a.LinuxUser)
	if err != nil {
		return nil, err
	}
	f, err := create(dir + "/" + file)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	h := sha256.New()
	hf := &hashingFile{f: f, h: h}
	src := e.appDir(a.Slug) + "/" + name
	if name == "source" {
		uid, gid := int(uid), int(gid)
		if err := e.FS.MkdirAll(src, 0o750, uid, gid); err != nil { // an upload website before its first files
			return nil, err
		}
	}
	args := append([]string{"--create", "--gzip", "--file=-", "--directory=" + src}, excludes...)
	res, err := e.Runner.Run(ctx, system.Cmd{
		Path: Tar, Args: append(args, "--warning=no-file-changed", "."),
		Dir: src, Env: []string{"PATH=/usr/bin:/bin", "LC_ALL=C"},
		Credential: &system.Credential{UID: uid, GID: gid}, StdoutWriter: hf, Timeout: 25 * time.Minute,
	})
	if err != nil {
		return nil, err
	}
	// 1: a file changed while it was read (a live log); the archive is still complete.
	if res.ExitCode != 0 && res.ExitCode != 1 {
		return nil, fmt.Errorf("tar exited with %d", res.ExitCode)
	}
	if err := f.Sync(); err != nil {
		return nil, err
	}
	return &Part{File: file, SHA256: hex.EncodeToString(h.Sum(nil)), Size: hf.size}, nil
}

// parts are the backup's files that exist.
func (m Manifest) parts() []*Part {
	out := []*Part{}
	for _, p := range []*Part{m.Database, m.Files, m.Source} {
		if p != nil {
			out = append(out, p)
		}
	}
	return out
}

func summarize(m Manifest, manifestJSON []byte) Summary {
	sum := sha256.Sum256(append(manifestJSON, '\n'))
	var size int64
	for _, p := range m.parts() {
		size += p.Size
	}
	return Summary{ID: m.ID, Slug: m.Slug, CreatedAt: m.CreatedAt, Database: m.Database != nil, Files: m.Files != nil, Source: m.Source != nil,
		SizeBytes: size, SHA256: hex.EncodeToString(sum[:]), Location: "local", Label: m.Label}
}

func (e *Engine) newID(slug string) string {
	base := time.Now().UTC().Format("20060102T150405Z")
	id := base
	for i := 1; i < 1000; i++ {
		if _, err := os.Lstat(e.dir(slug, id)); errors.Is(err, os.ErrNotExist) {
			return id
		}
		id = fmt.Sprintf("%s-%d", base, i)
	}
	return id
}

// manifest reads and checks one backup's manifest.
func (e *Engine) manifest(slug, id string) (Manifest, []byte, error) {
	if !apps.SlugRe.MatchString(slug) || !idRe.MatchString(id) {
		return Manifest{}, nil, ErrNotFound
	}
	b, err := os.ReadFile(e.dir(slug, id) + "/manifest.json")
	if errors.Is(err, os.ErrNotExist) {
		return Manifest{}, nil, ErrNotFound
	}
	if err != nil {
		return Manifest{}, nil, err
	}
	var m Manifest
	if err := json.Unmarshal(b, &m); err != nil || m.ID != id || m.Slug != slug {
		return Manifest{}, nil, ErrCorrupt
	}
	return m, b, nil
}

// List returns the application's backups, newest first.
func (e *Engine) List(slug string) ([]Summary, error) {
	out := []Summary{}
	entries, err := os.ReadDir(filepath.Join(e.Root, slug))
	if errors.Is(err, os.ErrNotExist) {
		return out, nil
	}
	if err != nil {
		return nil, err
	}
	for _, en := range entries {
		if !en.IsDir() || !idRe.MatchString(en.Name()) {
			continue
		}
		m, b, err := e.manifest(slug, en.Name())
		if err != nil {
			continue
		}
		out = append(out, summarize(m, bytesTrimNL(b)))
	}
	sort.Slice(out, func(i, j int) bool { return out[i].ID > out[j].ID })
	return out, nil
}

func bytesTrimNL(b []byte) []byte {
	if len(b) > 0 && b[len(b)-1] == '\n' {
		return b[:len(b)-1]
	}
	return b
}

// prune keeps the Keep newest backups; keep (a backup being restored) is never removed.
func (e *Engine) prune(slug, keep string) {
	list, err := e.List(slug)
	if err != nil {
		return
	}
	for i, s := range list {
		if i >= Keep && s.ID != keep {
			_ = e.FS.RemoveAll(e.dir(slug, s.ID))
		}
	}
}

// Local describes a finished local backup for a copy elsewhere: its manifest and its folder.
func (e *Engine) Local(slug, id string) (Manifest, string, error) {
	m, _, err := e.manifest(slug, id)
	if err != nil {
		return Manifest{}, "", err
	}
	return m, e.dir(slug, id), nil
}

// ErrExists: a backup with this id is already on the server.
var ErrExists = errors.New("backup: this backup is already on the server")

// Staging is the folder where a backup brought back from off-server storage is assembled before
// Adopt (it does not exist yet; its parent is created root 0700). Its name is not a backup id,
// so List and the retention ignore it.
func (e *Engine) Staging(slug, id string) (string, error) {
	if !apps.SlugRe.MatchString(slug) || !idRe.MatchString(id) {
		return "", ErrNotFound
	}
	if _, err := os.Lstat(e.dir(slug, id)); err == nil {
		return "", ErrExists
	}
	uid, gid := e.root()
	if err := e.FS.MkdirAll(filepath.Join(e.Root, slug), 0o700, uid, gid); err != nil {
		return "", err
	}
	staged := filepath.ToSlash(filepath.Join(e.Root, slug, ".incoming-"+id))
	_ = e.FS.RemoveAll(staged) // a leftover of an interrupted fetch
	return staged, nil
}

// Adopt makes a staged backup a local one, once its manifest and every part's checksum hold;
// otherwise nothing is kept.
func (e *Engine) Adopt(slug, id, staged string) (Summary, error) {
	dir := e.dir(slug, id)
	if _, err := os.Lstat(dir); err == nil {
		_ = e.FS.RemoveAll(staged)
		return Summary{}, ErrExists
	}
	if err := os.Rename(staged, dir); err != nil {
		_ = e.FS.RemoveAll(staged)
		return Summary{}, err
	}
	m, b, err := e.manifest(slug, id)
	if err == nil {
		for _, p := range m.parts() {
			if err == nil {
				err = verify(dir+"/"+p.File, p.SHA256)
			}
		}
	}
	if err != nil {
		_ = e.FS.RemoveAll(dir)
		return Summary{}, ErrCorrupt
	}
	return summarize(m, bytesTrimNL(b)), nil
}

// Delete removes one backup of an application.
func (e *Engine) Delete(slug, id string) error {
	if _, _, err := e.manifest(slug, id); err != nil {
		return err
	}
	return e.FS.RemoveAll(e.dir(slug, id))
}

func verify(path, want string) error {
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer func() { _ = f.Close() }()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return err
	}
	if hex.EncodeToString(h.Sum(nil)) != want {
		return ErrCorrupt
	}
	return nil
}

// SafeRestore is a restore with a way back: every part of the backup is verified, then a safety
// backup of the current state is taken (label "safety"), then the backup is restored. When the
// restore fails half way, the safety backup is restored at once, so the website is as it was
// before. Retention never removes the backup being restored meanwhile.
func (e *Engine) SafeRestore(ctx context.Context, a apps.Application, id string) (r RestoreResult, err error) {
	if err := e.Check(a, id); err != nil {
		return r, err
	}
	safety, err := e.run(ctx, a, "safety", id)
	if err != nil {
		return r, fmt.Errorf("%w: %v", ErrSafety, err)
	}
	r.Safety = safety.ID
	r.Database, r.Files, r.Source, err = e.Restore(ctx, a, id)
	if err == nil {
		return r, nil
	}
	if _, _, _, back := e.Restore(ctx, a, safety.ID); back != nil {
		return r, fmt.Errorf("%w (and putting the safety backup %s back failed too: %v)", err, safety.ID, back)
	}
	r.RolledBack = true
	return r, err
}

// RestoreResult is what SafeRestore did.
type RestoreResult struct {
	Database, Files bool
	Source          bool   // the website's own files (source/) were put back
	Safety          string // the safety backup taken first
	RolledBack      bool   // the restore failed and the safety backup was put back
}

// Check verifies a backup without changing anything: its manifest, every part's checksum, and
// that the application has the database it holds.
func (e *Engine) Check(a apps.Application, id string) error {
	m, _, err := e.manifest(a.Slug, id)
	if err != nil {
		return err
	}
	dir := e.dir(a.Slug, id)
	for _, p := range m.parts() {
		if err := verify(dir+"/"+p.File, p.SHA256); err != nil {
			return err
		}
	}
	if m.Database != nil && (a.Database == nil || a.Database.Name != m.Database.Database) {
		return ErrNoDB
	}
	return nil
}

// Restore puts a backup back over the application's database, shared/ directory and, for an
// upload website, its files (source/). Every part is verified first; nothing is changed when one
// does not match. SafeRestore wraps it.
func (e *Engine) Restore(ctx context.Context, a apps.Application, id string) (db, files, source bool, err error) {
	m, _, err := e.manifest(a.Slug, id)
	if err != nil {
		return false, false, false, err
	}
	dir := e.dir(a.Slug, id)
	for _, p := range m.parts() {
		if err := verify(dir+"/"+p.File, p.SHA256); err != nil {
			return false, false, false, err
		}
	}
	if m.Database != nil && (a.Database == nil || a.Database.Name != m.Database.Database) {
		return false, false, false, ErrNoDB
	}

	if m.Database != nil {
		if err := e.restoreDatabase(ctx, dir+"/"+m.Database.File, m.Database.Database); err != nil {
			return false, false, false, fmt.Errorf("backup: database: %w", err)
		}
		db = true
	}
	if m.Files != nil {
		if err := e.restoreDir(ctx, dir+"/"+m.Files.File, a, "shared", id); err != nil {
			return db, false, false, fmt.Errorf("backup: files: %w", err)
		}
		files = true
	}
	if m.Source != nil {
		if err := e.restoreDir(ctx, dir+"/"+m.Source.File, a, "source", id); err != nil {
			return db, files, false, fmt.Errorf("backup: website files: %w", err)
		}
		source = true
	}
	return db, files, source, nil
}

func (e *Engine) restoreDatabase(ctx context.Context, path, name string) error {
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer func() { _ = f.Close() }()
	gz, err := gzip.NewReader(f)
	if err != nil {
		return ErrCorrupt
	}
	if err := e.DB.Recreate(ctx, name); err != nil {
		return err
	}
	return e.DB.Import(ctx, name, gz)
}

// restoreDir extracts the archive as the application user next to the directory (shared or
// source), then swaps the two, so the application never sees a half-restored directory.
func (e *Engine) restoreDir(ctx context.Context, path string, a apps.Application, name, id string) error {
	uid, gid, err := e.IDs(a.LinuxUser)
	if err != nil {
		return err
	}
	appDir := e.appDir(a.Slug)
	staging := appDir + "/" + name + ".restore-" + id
	_ = e.FS.RemoveAll(staging)
	if err := e.FS.MkdirAll(staging, 0o750, int(uid), int(gid)); err != nil {
		return err
	}
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer func() { _ = f.Close() }()
	res, err := e.Runner.Run(ctx, system.Cmd{
		Path: Tar, Args: []string{"--extract", "--gzip", "--file=-", "--directory=" + staging, "--no-same-owner",
			"--preserve-permissions", "--delay-directory-restore"},
		Dir: staging, Env: []string{"PATH=/usr/bin:/bin", "LC_ALL=C"},
		Credential: &system.Credential{UID: uid, GID: gid}, StdinReader: f, Timeout: 25 * time.Minute,
	})
	if err != nil || res.ExitCode != 0 {
		_ = e.FS.RemoveAll(staging)
		return errors.New("tar could not extract the archive")
	}
	old := appDir + "/" + name + ".pre-restore-" + id
	hadOld := true
	if err := os.Rename(appDir+"/"+name, old); errors.Is(err, os.ErrNotExist) {
		hadOld = false
	} else if err != nil {
		_ = e.FS.RemoveAll(staging)
		return ErrMoveFiles
	}
	if err := os.Rename(staging, appDir+"/"+name); err != nil {
		if hadOld {
			_ = os.Rename(old, appDir+"/"+name)
		}
		return ErrMoveFiles
	}
	if hadOld {
		if err := e.FS.RemoveAll(old); err != nil {
			return err
		}
	}
	if name != "shared" {
		return nil
	}
	return e.ensureStorage(appDir, int(uid), int(gid))
}

// StorageDirs is Laravel's storage skeleton. A restore recreates any that are missing, so a
// backup taken without them still gives a working application.
var StorageDirs = []string{
	"storage", "storage/app", "storage/app/public", "storage/framework", "storage/framework/cache",
	"storage/framework/cache/data", "storage/framework/sessions", "storage/framework/views", "storage/logs",
}

func (e *Engine) ensureStorage(appDir string, uid, gid int) error {
	for _, d := range StorageDirs {
		p := appDir + "/shared/" + d
		if _, err := os.Lstat(p); err == nil {
			continue
		}
		if err := e.FS.MkdirAll(p, 0o750, uid, gid); err != nil {
			return err
		}
	}
	return nil
}
