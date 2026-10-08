//go:build !linux

package system

import "errors"

// FreeBytes is not measured outside Linux (development machines only).
func FreeBytes(string) (uint64, error) { return 0, errors.New("system: FreeBytes is Linux-only") }
