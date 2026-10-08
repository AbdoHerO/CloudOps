//go:build !linux

package ops

import "io/fs"

// statOwner is unknown outside Linux (development machines only).
func statOwner(fs.FileInfo) (uint32, bool) { return 0, false }
