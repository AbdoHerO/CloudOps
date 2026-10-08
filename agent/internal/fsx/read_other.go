//go:build !linux

package fsx

import (
	"io/fs"
	"os"
	"path/filepath"
	"strings"
)

// openNoFollow, outside Linux (development machines only; the agent runs on Linux): refuse a
// symlink in any component, checked before the open.
func openNoFollow(p string) (*os.File, error) {
	cur := filepath.VolumeName(p) + string(filepath.Separator)
	for _, part := range strings.Split(strings.TrimPrefix(filepath.ToSlash(p[len(filepath.VolumeName(p)):]), "/"), "/") {
		cur = filepath.Join(cur, part)
		fi, err := os.Lstat(cur)
		if err != nil {
			return nil, err
		}
		if fi.Mode()&fs.ModeSymlink != 0 {
			return nil, ErrSymlink
		}
	}
	return os.Open(p)
}
