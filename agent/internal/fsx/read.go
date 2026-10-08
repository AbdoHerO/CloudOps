package fsx

import (
	"errors"
	"io"
	"path/filepath"
)

// ErrSymlink means a component of the path is a symlink (or not a directory), so it was not read.
var ErrSymlink = errors.New("fsx: refused to follow a symlink")

// ReadNoFollow reads the regular file at the absolute, clean path p without following a symlink
// in any component. Applications own the directories under /srv/cloudops/apps/<slug>, so they
// can swap a file or a directory there for a symlink; reading through it with the agent's
// privileges would hand them, or the panel, a file of root's choosing. At most max bytes; when
// the file is longer, its last max bytes.
func ReadNoFollow(p string, max int64) ([]byte, error) {
	p = filepath.Clean(p)
	if !filepath.IsAbs(p) {
		return nil, errors.New("fsx: path must be absolute")
	}
	f, err := openNoFollow(p)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	if !fi.Mode().IsRegular() {
		return nil, errors.New("fsx: not a regular file")
	}
	if fi.Size() > max {
		if _, err := f.Seek(fi.Size()-max, io.SeekStart); err != nil {
			return nil, err
		}
	}
	return io.ReadAll(io.LimitReader(f, max))
}
