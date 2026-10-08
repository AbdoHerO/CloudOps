//go:build linux

package certs

import (
	"io/fs"
	"syscall"
)

func rootOwned(fi fs.FileInfo) bool {
	st, ok := fi.Sys().(*syscall.Stat_t)
	return ok && st.Uid == 0
}
