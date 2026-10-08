//go:build linux

package system

import (
	"os/exec"
	"syscall"
)

// configure runs the command in its own process group, killed as a whole on timeout, and as the
// requested user.
func configure(cmd *exec.Cmd, cred *Credential) {
	attr := &syscall.SysProcAttr{Setpgid: true, Pdeathsig: syscall.SIGKILL}
	if cred != nil {
		attr.Credential = &syscall.Credential{Uid: cred.UID, Gid: cred.GID, Groups: cred.Groups}
	}
	cmd.SysProcAttr = attr
	cmd.Cancel = func() error {
		if cmd.Process == nil {
			return nil
		}
		return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
	}
}
