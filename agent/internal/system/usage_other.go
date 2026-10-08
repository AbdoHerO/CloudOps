//go:build !linux

package system

import "errors"

// DiskUsage is not measured outside Linux (development machines only).
func DiskUsage(string) (total, free uint64, err error) {
	return 0, 0, errors.New("system: DiskUsage is Linux-only")
}
