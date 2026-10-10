// Package apps is the agent's application registry: one JSON file per application in
// <state_dir>/apps/<slug>.json (contracts: application). It holds no secret.
package apps

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
)

// Re-validation patterns (the agent never trusts that the panel validated).
var (
	SlugRe     = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
	HostnameRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
)

// Sources of an application's code: a Git repository (cloned at each deployment) or files
// uploaded through the File Manager into <app>/source (copied at each deployment).
const (
	SourceGit    = "git"
	SourceUpload = "upload"
)

// Types of website: Laravel and plain PHP run on PHP-FPM; a static website is files served by
// Nginx only (built from package.json when it has a build script); a Next.js website and a
// Node.js app run their own Node.js process (Runtime): `next start`, or the app's `npm start`.
const (
	TypeLaravel = "laravel"
	TypePHP     = "php"
	TypeStatic  = "static"
	TypeNextJS  = "nextjs"
	TypeNode    = "node"
)

// HasRuntime reports whether websites of type t run their own Node.js process.
func HasRuntime(t string) bool { return t == TypeNextJS || t == TypeNode }

// DocumentRoots are the public folders a website may have (the build output of a front end:
// dist, out, build).
var DocumentRoots = []string{"public", ".", "dist", "out", "build"}

// Runtime is a Next.js website's Node.js process: two systemd units (slots a and b, ports Port and
// Port+1) of which ActiveSlot serves; the other starts the next release before it takes over.
type Runtime struct {
	Port       int    `json:"port"`
	MemoryMB   int    `json:"memory_mb"`
	ActiveSlot string `json:"active_slot"` // "a", "b", or "" before the first deployment
}

// SlotPort is the port of a slot.
func (r Runtime) SlotPort(slot string) int {
	if slot == "b" {
		return r.Port + 1
	}
	return r.Port
}

// OtherSlot is the slot that is not s.
func OtherSlot(s string) string {
	if s == "a" {
		return "b"
	}
	return "a"
}

// Repository is the Git deployment source.
type Repository struct {
	URL    string `json:"url"`
	Branch string `json:"branch"`
}

// Database names the application's database, when it has one.
type Database struct {
	Name string `json:"name"`
	User string `json:"user"`
}

// Certificate is a CloudOps-issued certificate of one hostname.
type Certificate struct {
	Method   string `json:"method"` // origin_ca or lets_encrypt
	NotAfter string `json:"not_after"`
	// Certificate is the certificate of package certs serving the hostname
	// (zone-<domain> or host-<hostname>).
	Certificate string `json:"certificate,omitempty"`
}

// Workers is the queue worker configuration.
type Workers struct {
	Count  int      `json:"count"`
	Queues []string `json:"queues"`
}

// Application is one application record.
type Application struct {
	Slug         string   `json:"slug"`
	Type         string   `json:"type"`
	PHPVersion   string   `json:"php_version"`
	NodeVersion  *string  `json:"node_version"`
	Hostnames    []string `json:"hostnames"`
	DocumentRoot string   `json:"document_root"`
	HealthPath   string   `json:"health_path"`
	// Source is "upload" for a website deployed from its uploaded files; empty (or "git") for
	// a Git repository, which Repository then names. Repository is null for an upload website.
	Source         string      `json:"source,omitempty"`
	Repository     *Repository `json:"repository"`
	LinuxUser      string      `json:"linux_user"`
	CreatedAt      string      `json:"created_at"`
	CurrentRelease *string     `json:"current_release"`
	Database       *Database   `json:"database"`
	Workers        Workers     `json:"workers"`
	Scheduler      bool        `json:"scheduler"`
	// SPAFallback: a static website serves index.html for a path without a file extension that
	// matches no file (client-side routing).
	SPAFallback bool `json:"spa_fallback,omitempty"`
	// Runtime: the Node.js process of a Next.js website.
	Runtime *Runtime `json:"runtime,omitempty"`
	// Suspended: offline on purpose (every hostname answers 503 with a neutral page; workers and
	// the scheduler stopped). Nothing is deleted; app.resume undoes it.
	Suspended bool `json:"suspended,omitempty"`
	// TLS: hostnames with a certificate (Phase 8). Absent until the first one.
	TLS map[string]Certificate `json:"tls,omitempty"`
}

// Uploaded reports whether the application deploys from its uploaded files.
func (a Application) Uploaded() bool { return a.Source == SourceUpload }

// RunsPHP reports whether requests of this website reach PHP-FPM (Laravel and plain PHP).
func (a Application) RunsPHP() bool { return a.Type == TypeLaravel || a.Type == TypePHP }

// HasRuntime reports whether the website runs its own Node.js process (Next.js, Node.js app).
func (a Application) HasRuntime() bool { return HasRuntime(a.Type) }

// LinuxUserFor is the Linux user (and group) of an application.
func LinuxUserFor(slug string) string { return "co-" + slug }

// DatabaseNameFor is the database and MySQL user name of an application.
func DatabaseNameFor(slug string) string { return "co_" + strings.ReplaceAll(slug, "-", "_") }

// Registry stores application records.
type Registry struct {
	Dir string // <state_dir>/apps
	FS  fsx.FS
	// KeepOwner leaves file ownership unchanged instead of root:root (unit tests run unprivileged).
	KeepOwner bool
}

func (r Registry) owner() (int, int) {
	if r.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

// ErrNotFound means the application is not recorded.
var ErrNotFound = errors.New("apps: application not found")

func (r Registry) path(slug string) (string, error) {
	if !SlugRe.MatchString(slug) {
		return "", fmt.Errorf("apps: invalid slug")
	}
	return filepath.ToSlash(filepath.Join(r.Dir, slug+".json")), nil
}

// Get returns one application.
func (r Registry) Get(slug string) (Application, error) {
	p, err := r.path(slug)
	if err != nil {
		return Application{}, err
	}
	b, err := os.ReadFile(p)
	if errors.Is(err, fs.ErrNotExist) {
		return Application{}, ErrNotFound
	}
	if err != nil {
		return Application{}, err
	}
	var a Application
	if err := json.Unmarshal(b, &a); err != nil {
		return Application{}, fmt.Errorf("apps: %s: %w", slug, err)
	}
	if a.Slug != slug {
		return Application{}, fmt.Errorf("apps: %s: record names %q", slug, a.Slug)
	}
	return a, nil
}

// Exists reports whether slug is recorded.
func (r Registry) Exists(slug string) bool {
	_, err := r.Get(slug)
	return err == nil
}

// List returns every application, sorted by slug.
func (r Registry) List() ([]Application, error) {
	entries, err := os.ReadDir(r.Dir)
	if errors.Is(err, fs.ErrNotExist) {
		return []Application{}, nil
	}
	if err != nil {
		return nil, err
	}
	out := []Application{}
	for _, e := range entries {
		name := e.Name()
		if e.IsDir() || !strings.HasSuffix(name, ".json") {
			continue
		}
		a, err := r.Get(strings.TrimSuffix(name, ".json"))
		if err != nil {
			continue // a malformed record is ignored here and reported by app.read
		}
		out = append(out, a)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Slug < out[j].Slug })
	return out, nil
}

// Put writes a record atomically (root, 0640).
func (r Registry) Put(a Application) error {
	p, err := r.path(a.Slug)
	if err != nil {
		return err
	}
	uid, gid := r.owner()
	if err := r.FS.MkdirAll(r.Dir, 0o750, uid, gid); err != nil {
		return err
	}
	b, err := json.MarshalIndent(a, "", "  ")
	if err != nil {
		return err
	}
	return r.FS.WriteFileAtomic(p, append(b, '\n'), 0o640, uid, gid)
}

// Delete removes a record.
func (r Registry) Delete(slug string) error {
	p, err := r.path(slug)
	if err != nil {
		return err
	}
	return r.FS.Remove(p)
}
