package ops

import (
	"io/fs"
	"os"
	"os/user"
	"strconv"
)

// RealHost reads the actual machine.
type RealHost struct {
	MachineName string
}

// ReadFile reads a file.
func (RealHost) ReadFile(path string) ([]byte, error) { return os.ReadFile(path) }

// Stat stats a path.
func (RealHost) Stat(path string) (fs.FileInfo, error) { return os.Stat(path) }

// LookupUser resolves a user name.
func (RealHost) LookupUser(name string) (uint32, uint32, error) {
	u, err := user.Lookup(name)
	if err != nil {
		return 0, 0, err
	}
	uid, err := strconv.ParseUint(u.Uid, 10, 32)
	if err != nil {
		return 0, 0, err
	}
	gid, err := strconv.ParseUint(u.Gid, 10, 32)
	if err != nil {
		return 0, 0, err
	}
	return uint32(uid), uint32(gid), nil
}

// LookupGroup resolves a group name.
func (RealHost) LookupGroup(name string) (uint32, error) {
	g, err := user.LookupGroup(name)
	if err != nil {
		return 0, err
	}
	gid, err := strconv.ParseUint(g.Gid, 10, 32)
	if err != nil {
		return 0, err
	}
	return uint32(gid), nil
}

// Machine is the hardware name (uname -m).
func (h RealHost) Machine() string { return h.MachineName }
