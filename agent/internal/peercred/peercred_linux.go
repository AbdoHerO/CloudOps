//go:build linux

// Package peercred reads the kernel-verified identity of the process at the other end of a Unix
// socket (SO_PEERCRED). It is the agent's only authentication mechanism.
package peercred

import (
	"errors"
	"net"

	"golang.org/x/sys/unix"
)

// Cred is the peer's identity at connect time.
type Cred struct {
	UID uint32
	GID uint32
	PID int32
}

// Get returns the credentials of the peer of conn.
func Get(conn *net.UnixConn) (Cred, error) {
	raw, err := conn.SyscallConn()
	if err != nil {
		return Cred{}, err
	}
	var ucred *unix.Ucred
	var serr error
	if err := raw.Control(func(fd uintptr) {
		ucred, serr = unix.GetsockoptUcred(int(fd), unix.SOL_SOCKET, unix.SO_PEERCRED)
	}); err != nil {
		return Cred{}, err
	}
	if serr != nil {
		return Cred{}, serr
	}
	if ucred == nil {
		return Cred{}, errors.New("peercred: no credentials")
	}
	return Cred{UID: ucred.Uid, GID: ucred.Gid, PID: ucred.Pid}, nil
}
