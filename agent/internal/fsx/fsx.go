// Package fsx is the agent's only way to change the filesystem. Every write is checked against
// the ownership rules, both lexically and after resolving symlinks in the parent directory, so a
// symlink planted inside an owned tree cannot redirect a write outside it.
package fsx

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"

	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
)

// NoChange keeps the current owner when passed as uid or gid.
const NoChange = -1

// FS applies ownership checks to filesystem changes.
type FS struct {
	Own *ownership.Checker
}

// check verifies p and, when its parent exists, the parent's resolved real path.
func (f FS) check(p string) error {
	if err := f.Own.CheckPath(p); err != nil {
		return err
	}
	parent := filepath.Dir(p)
	if real, err := filepath.EvalSymlinks(parent); err == nil {
		resolved := filepath.ToSlash(filepath.Join(real, filepath.Base(p)))
		if resolved != filepath.ToSlash(p) {
			if err := f.Own.CheckPath(resolved); err != nil {
				return fmt.Errorf("%w (via symlink)", err)
			}
		}
	}
	return nil
}

// WriteFileAtomic writes data to p through a temporary file in the same directory, then
// renames it into place. An existing symlink at p is refused rather than followed.
func (f FS) WriteFileAtomic(p string, data []byte, mode fs.FileMode, uid, gid int) error {
	if err := f.check(p); err != nil {
		return err
	}
	if fi, err := os.Lstat(p); err == nil && fi.Mode()&fs.ModeSymlink != 0 {
		return &ownership.Error{Resource: p, Reason: ownership.ReasonDenied}
	}
	dir := filepath.Dir(p)
	tmp, err := os.CreateTemp(dir, "."+filepath.Base(p)+".tmp-*")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	ok := false
	defer func() {
		if !ok {
			_ = os.Remove(tmpName)
		}
	}()
	if _, err := tmp.Write(data); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		_ = tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Chmod(tmpName, mode); err != nil {
		return err
	}
	if uid != NoChange || gid != NoChange {
		if err := os.Chown(tmpName, uid, gid); err != nil {
			return err
		}
	}
	if err := os.Rename(tmpName, p); err != nil {
		return err
	}
	ok = true
	return syncDir(dir)
}

// MkdirAll creates p and missing parents inside an owned tree, then sets mode and owner on p.
// Existing directories keep their permissions except p itself.
func (f FS) MkdirAll(p string, mode fs.FileMode, uid, gid int) error {
	if err := f.check(p); err != nil {
		return err
	}
	if fi, err := os.Lstat(p); err == nil && fi.Mode()&fs.ModeSymlink != 0 {
		return &ownership.Error{Resource: p, Reason: ownership.ReasonDenied}
	}
	if err := os.MkdirAll(p, mode); err != nil {
		return err
	}
	if err := os.Chmod(p, mode); err != nil {
		return err
	}
	if uid != NoChange || gid != NoChange {
		return os.Lchown(p, uid, gid)
	}
	return nil
}

// Remove deletes the file or empty directory p. A symlink is removed, never its target.
func (f FS) Remove(p string) error {
	if err := f.check(p); err != nil {
		return err
	}
	err := os.Remove(p)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	return err
}

// RemoveAll deletes the tree p. os.RemoveAll does not follow symlinks below p.
func (f FS) RemoveAll(p string) error {
	if err := f.check(p); err != nil {
		return err
	}
	if fi, err := os.Lstat(p); err == nil && fi.Mode()&fs.ModeSymlink != 0 {
		return os.Remove(p)
	}
	return os.RemoveAll(p)
}

// SymlinkAtomic points link at target (a relative target, resolved inside link's directory)
// by creating a temporary symlink and renaming it over link.
func (f FS) SymlinkAtomic(target, link string, uid, gid int) error {
	if err := f.check(link); err != nil {
		return err
	}
	if filepath.IsAbs(target) {
		return fmt.Errorf("fsx: symlink target must be relative: %s", target)
	}
	resolved := filepath.ToSlash(filepath.Join(filepath.Dir(link), target))
	if err := f.Own.CheckPath(resolved); err != nil {
		return err
	}
	tmp := filepath.Join(filepath.Dir(link), "."+filepath.Base(link)+".tmp-link")
	_ = os.Remove(tmp)
	if err := os.Symlink(target, tmp); err != nil {
		return err
	}
	if uid != NoChange || gid != NoChange {
		if err := os.Lchown(tmp, uid, gid); err != nil {
			_ = os.Remove(tmp)
			return err
		}
	}
	if err := os.Rename(tmp, link); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return syncDir(filepath.Dir(link))
}

func syncDir(dir string) error {
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	_ = d.Sync() // best effort: directory fsync is not supported on every filesystem
	return d.Close()
}
