// Package users creates and removes application Linux users (co-<slug>). It refuses any name
// outside CloudOps' namespace and never touches existing system or admin users.
package users

import (
	"context"
	"errors"
	"fmt"
	"os/user"
	"strconv"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Binaries the package runs.
var Binaries = []string{"/usr/sbin/useradd", "/usr/sbin/usermod", "/usr/bin/gpasswd", "/usr/sbin/userdel", "/usr/sbin/groupdel"}

// WebUser is the Nginx worker user; it joins each application group to read static files.
const WebUser = "www-data"

// Manager manages application users.
type Manager struct {
	Runner system.Runner
	Own    *ownership.Checker
}

// NameFor is the Linux user and group of slug.
func NameFor(slug string) string { return "co-" + slug }

// Exists reports whether a user or a group with this name exists.
func Exists(name string) bool {
	_, uerr := user.Lookup(name)
	_, gerr := user.LookupGroup(name)
	return uerr == nil || gerr == nil
}

// IDs returns the uid and gid of name.
func IDs(name string) (uint32, uint32, error) {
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

func (m Manager) run(ctx context.Context, path string, args ...string) error {
	res, err := m.Runner.Run(ctx, system.Cmd{Path: path, Args: args, Timeout: 30 * time.Second})
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("users: %s exited %d: %s", path, res.ExitCode, strings.TrimSpace(string(res.Stderr)))
	}
	return nil
}

// Create adds the system user and group co-<slug> (no login shell, home = the application
// directory, not created here) and lets the web user read the group's files.
func (m Manager) Create(ctx context.Context, slug, home string) error {
	name := NameFor(slug)
	if err := m.Own.CheckName("linux_user", name); err != nil {
		return err
	}
	if Exists(name) {
		return &ownership.Error{Resource: "linux_user " + name, Reason: ownership.ReasonDenied}
	}
	if err := m.run(ctx, "/usr/sbin/useradd", "--system", "--user-group", "--home-dir", home, "--no-create-home",
		"--shell", "/usr/sbin/nologin", "--comment", "CloudOps application "+slug, name); err != nil {
		return err
	}
	return m.run(ctx, "/usr/sbin/usermod", "--append", "--groups", name, WebUser)
}

// Delete removes co-<slug> and its group. The web user's membership is removed first so that
// the group can be deleted.
func (m Manager) Delete(ctx context.Context, slug string) error {
	name := NameFor(slug)
	if err := m.Own.CheckName("linux_user", name); err != nil {
		return err
	}
	if _, err := user.LookupGroup(name); err == nil {
		res, err := m.Runner.Run(ctx, system.Cmd{Path: "/usr/bin/gpasswd", Args: []string{"--delete", WebUser, name}, Timeout: 30 * time.Second})
		if err != nil {
			return err
		}
		if res.ExitCode != 0 && res.ExitCode != 3 { // 3: not a member
			return fmt.Errorf("users: gpasswd exited %d", res.ExitCode)
		}
	}
	if _, err := user.Lookup(name); err == nil {
		if err := m.run(ctx, "/usr/sbin/userdel", name); err != nil {
			return err
		}
	}
	if _, err := user.LookupGroup(name); err == nil {
		if err := m.run(ctx, "/usr/sbin/groupdel", name); err != nil {
			return err
		}
	}
	if Exists(name) {
		return errors.New("users: " + name + " still exists after deletion")
	}
	return nil
}
