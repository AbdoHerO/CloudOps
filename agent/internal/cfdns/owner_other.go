//go:build !linux

package cfdns

import "io/fs"

// rootOwned is never true outside Linux (development machines only).
func rootOwned(fs.FileInfo) bool { return false }
