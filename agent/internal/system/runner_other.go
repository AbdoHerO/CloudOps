//go:build !linux

package system

import "os/exec"

// configure: credentials are only supported on Linux; elsewhere the command runs unchanged
// (development and unit tests only — the agent refuses to serve outside Linux).
func configure(_ *exec.Cmd, _ *Credential) {}
