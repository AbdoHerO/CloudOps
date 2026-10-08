//go:build linux

package nginx

import (
	"os"

	"golang.org/x/sys/unix"
)

// lock takes the shared Nginx configuration lock (F3). The file is a lock only; nothing is
// ever written to it.
func lock(path string) (func(), error) {
	f, err := os.OpenFile(path, os.O_RDONLY|os.O_CREATE, 0o644)
	if err != nil {
		return nil, err
	}
	if err := unix.Flock(int(f.Fd()), unix.LOCK_EX); err != nil {
		_ = f.Close()
		return nil, err
	}
	return func() {
		_ = unix.Flock(int(f.Fd()), unix.LOCK_UN)
		_ = f.Close()
	}, nil
}
