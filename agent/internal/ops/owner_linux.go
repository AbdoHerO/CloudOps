//go:build linux

package ops

import (
	"io/fs"
	"syscall"
)

// statOwner returns the uid that owns fi.
func statOwner(fi fs.FileInfo) (uint32, bool) {
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, false
	}
	return st.Uid, true
}
