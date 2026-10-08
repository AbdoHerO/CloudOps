//go:build !linux

// Package peercred reads the kernel-verified identity of the process at the other end of a Unix
// socket. Only Linux is supported: on other systems every connection is refused.
package peercred

import (
	"errors"
	"net"
)

// Cred is the peer's identity at connect time.
type Cred struct {
	UID uint32
	GID uint32
	PID int32
}

// Get always fails outside Linux.
func Get(_ *net.UnixConn) (Cred, error) {
	return Cred{}, errors.New("peercred: unsupported operating system")
}
