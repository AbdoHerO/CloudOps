//go:build !linux

package certs

import "io/fs"

// rootOwned is never true outside Linux (development machines only).
func rootOwned(fs.FileInfo) bool { return false }
