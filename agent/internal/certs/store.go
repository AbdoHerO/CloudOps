package certs

import (
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
)

// Store keeps the certificates, one directory per certificate, each version in its own directory:
//
//	/etc/cloudops/certs/<name>/                    root 0750
//	/etc/cloudops/certs/<name>/live -> v<UTC>      the version Nginx uses
//	/etc/cloudops/certs/<name>/v<UTC>/key.pem      root 0600 (never leaves the server)
//	/etc/cloudops/certs/<name>/v<UTC>/cert.pem     root 0644
//	/etc/cloudops/certs/<name>/v<UTC>/meta.json    names, dates, serial, Cloudflare's id
//
// <name> is zone-<domain> (the domain and its first-level wildcard) or host-<hostname>. A new
// version is written beside the live one and `live` is switched with one atomic rename, so Nginx
// never sees half of a certificate; the previous version stays until the next renewal, ready to
// be switched back.
type Store struct {
	Dir string // default Dir
	FS  fsx.FS
	// KeepOwner leaves file ownership unchanged instead of root:root (unit tests run unprivileged).
	KeepOwner bool
}

// Cert is the live version of a certificate.
type Cert struct {
	Name      string    `json:"name"`
	Names     []string  `json:"names"`
	NotBefore time.Time `json:"not_before"`
	NotAfter  time.Time `json:"not_after"`
	Serial    string    `json:"serial"`
	Version   string    `json:"version"`
}

// Meta is a version's meta.json (no secret in it).
type Meta struct {
	Names        []string `json:"names"`
	NotBefore    string   `json:"not_before"`
	NotAfter     string   `json:"not_after"`
	Serial       string   `json:"serial"`
	CloudflareID string   `json:"cloudflare_id,omitempty"`
	IssuedAt     string   `json:"issued_at"`
}

var (
	certNameRe = regexp.MustCompile(`^(zone|host)-([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
	versionRe  = regexp.MustCompile(`^v[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)
)

// ZoneCertName is the certificate of a managed domain: the domain and *.domain.
func ZoneCertName(zone string) string { return "zone-" + zone }

// HostCertName is the certificate of one hostname a zone certificate does not cover.
func HostCertName(hostname string) string { return "host-" + hostname }

// ZoneNames are the names of a managed domain's certificate.
func ZoneNames(zone string) []string { return []string{zone, "*." + zone} }

// ValidCertName reports whether n is a certificate name of this store.
func ValidCertName(n string) bool { return certNameRe.MatchString(n) }

func (s Store) dir() string {
	if s.Dir != "" {
		return s.Dir
	}
	return Dir
}

func (s Store) owner() (int, int) {
	if s.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

// Directory is a certificate's directory.
func (s Store) Directory(name string) string { return filepath.ToSlash(filepath.Join(s.dir(), name)) }

// Paths are the files Nginx loads for a certificate (through `live`).
func (s Store) Paths(name string) (cert, key string) {
	d := filepath.ToSlash(filepath.Join(s.dir(), name, "live"))
	return d + "/cert.pem", d + "/key.pem"
}

// PathsIn is Paths for a certificate directory other than the default (tests, rendering).
func PathsIn(dir, name string) (cert, key string) { return Store{Dir: dir}.Paths(name) }

// Live returns the live version of a certificate. The files are root's, in a root-only tree.
func (s Store) Live(name string) (Cert, error) {
	if !ValidCertName(name) {
		return Cert{}, ErrNames
	}
	link := filepath.Join(s.dir(), name, "live")
	ver, err := os.Readlink(link)
	if err != nil {
		return Cert{}, err
	}
	if !versionRe.MatchString(ver) {
		return Cert{}, fmt.Errorf("certs: %s: unexpected live version", name)
	}
	pemBytes, err := os.ReadFile(filepath.Join(s.dir(), name, ver, "cert.pem"))
	if err != nil {
		return Cert{}, err
	}
	c, err := parse(pemBytes)
	if err != nil {
		return Cert{}, fmt.Errorf("certs: %s: %w", name, ErrInvalid)
	}
	return Cert{Name: name, Names: c.DNSNames, NotBefore: c.NotBefore.UTC(), NotAfter: c.NotAfter.UTC(),
		Serial: hex.EncodeToString(c.SerialNumber.Bytes()), Version: ver}, nil
}

// List returns every certificate with a readable live version, by name.
func (s Store) List() ([]Cert, error) {
	entries, err := os.ReadDir(s.dir())
	if errors.Is(err, fs.ErrNotExist) {
		return []Cert{}, nil
	}
	if err != nil {
		return nil, err
	}
	out := []Cert{}
	for _, e := range entries {
		if !e.IsDir() || !ValidCertName(e.Name()) {
			continue
		}
		if c, err := s.Live(e.Name()); err == nil {
			out = append(out, c)
		}
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, nil
}

// Install writes a new version of the certificate and makes it live. It returns the new version
// and the one it replaced ("" for a first certificate), for Restore. A failure before the switch
// removes what was written and leaves the live version as it was.
func (s Store) Install(name string, is Issued) (version, previous string, err error) {
	if !ValidCertName(name) {
		return "", "", ErrNames
	}
	if !KeyMatches(is.CertPEM, is.KeyPEM) {
		return "", "", ErrInvalid
	}
	uid, gid := s.owner()
	if err := s.FS.MkdirAll(s.dir(), 0o755, uid, gid); err != nil {
		return "", "", err
	}
	base := filepath.ToSlash(filepath.Join(s.dir(), name))
	if err := s.FS.MkdirAll(base, 0o750, uid, gid); err != nil {
		return "", "", err
	}
	version = "v" + time.Now().UTC().Format("20060102T150405Z")
	for i := 2; ; i++ {
		if _, err := os.Lstat(base + "/" + version); errors.Is(err, fs.ErrNotExist) {
			break
		}
		if i > 999 {
			return "", "", errors.New("certs: no free version name")
		}
		version = strings.SplitN(version, "-", 2)[0] + "-" + strconv.Itoa(i)
	}
	vdir := base + "/" + version
	if err := s.FS.MkdirAll(vdir, 0o750, uid, gid); err != nil {
		return "", "", err
	}
	meta, _ := json.MarshalIndent(Meta{
		Names: certNames(is.CertPEM), NotBefore: is.NotBefore.UTC().Format(time.RFC3339), NotAfter: is.NotAfter.UTC().Format(time.RFC3339),
		Serial: is.Serial, CloudflareID: is.CloudflareID, IssuedAt: time.Now().UTC().Format(time.RFC3339),
	}, "", "  ")
	for _, f := range []struct {
		file string
		data []byte
		mode fs.FileMode
	}{{"key.pem", is.KeyPEM, 0o600}, {"cert.pem", is.CertPEM, 0o644}, {"meta.json", append(meta, '\n'), 0o644}} {
		if err := s.FS.WriteFileAtomic(vdir+"/"+f.file, f.data, f.mode, uid, gid); err != nil {
			_ = s.FS.RemoveAll(vdir)
			return "", "", err
		}
	}
	if prev, err := os.Readlink(base + "/live"); err == nil && versionRe.MatchString(prev) {
		previous = prev
	}
	if err := s.FS.SymlinkAtomic(version, base+"/live", uid, gid); err != nil {
		_ = s.FS.RemoveAll(vdir)
		return "", "", err
	}
	return version, previous, nil
}

// Restore makes previous live again and removes version (a renewal Nginx refused). Without a
// previous version the certificate is removed entirely.
func (s Store) Restore(name, previous, version string) error {
	if !ValidCertName(name) || (previous != "" && !versionRe.MatchString(previous)) || !versionRe.MatchString(version) {
		return ErrNames
	}
	base := filepath.ToSlash(filepath.Join(s.dir(), name))
	if previous == "" {
		return s.FS.RemoveAll(base)
	}
	uid, gid := s.owner()
	if err := s.FS.SymlinkAtomic(previous, base+"/live", uid, gid); err != nil {
		return err
	}
	return s.FS.RemoveAll(base + "/" + version)
}

// Prune keeps the live version and the newest earlier one, and removes the rest.
func (s Store) Prune(name string) error {
	if !ValidCertName(name) {
		return ErrNames
	}
	base := filepath.ToSlash(filepath.Join(s.dir(), name))
	live, err := os.Readlink(base + "/live")
	if err != nil {
		return err
	}
	entries, err := os.ReadDir(base)
	if err != nil {
		return err
	}
	var older []string
	for _, e := range entries {
		if e.IsDir() && versionRe.MatchString(e.Name()) && e.Name() != live {
			older = append(older, e.Name())
		}
	}
	sort.Strings(older)
	for len(older) > 1 {
		if err := s.FS.RemoveAll(base + "/" + older[0]); err != nil {
			return err
		}
		older = older[1:]
	}
	return nil
}

// Remove deletes a certificate and all its versions.
func (s Store) Remove(name string) error {
	if !ValidCertName(name) {
		return ErrNames
	}
	return s.FS.RemoveAll(filepath.ToSlash(filepath.Join(s.dir(), name)))
}

// NeedsRenewal reports whether c ends within before of now (or already has).
func NeedsRenewal(c Cert, now time.Time, before time.Duration) bool {
	return !now.Add(before).Before(c.NotAfter)
}

// HasNames reports whether c names every one of names.
func HasNames(c Cert, names []string) bool {
	for _, n := range names {
		if !slices.Contains(c.Names, n) {
			return false
		}
	}
	return true
}

func certNames(certPEM []byte) []string {
	c, err := parse(certPEM)
	if err != nil {
		return nil
	}
	return c.DNSNames
}
