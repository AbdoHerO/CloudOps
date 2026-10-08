// Package system runs the few external programs the agent needs. There is no shell: a command
// is an absolute path from a fixed allowlist plus an argument array. Anything else is refused,
// so no code path can turn into generic command execution.
package system

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os/exec"
	"strings"
	"time"
)

// DefaultEnv is the environment of every command unless Cmd.Env is set.
var DefaultEnv = []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL=C", "LANG=C"}

// Cmd describes one program invocation.
type Cmd struct {
	Path string   // absolute, allowlisted
	Args []string // arguments, never parsed by a shell
	Dir  string
	Env  []string
	// Credential, when set, runs the program as that user (the agent itself runs as root).
	Credential *Credential
	Stdin      []byte
	// StdinReader, when set, is streamed to the program (instead of Stdin): large inputs such as
	// a database dump never have to fit in memory.
	StdinReader io.Reader
	// StdoutWriter, when set, receives the program's output instead of Result.Stdout.
	StdoutWriter io.Writer
	Timeout      time.Duration
	MaxOutput    int // bytes kept per stream (default 1 MiB)
}

// Credential is a target identity.
type Credential struct {
	UID    uint32
	GID    uint32
	Groups []uint32
}

// Result is a finished command.
type Result struct {
	Stdout   []byte
	Stderr   []byte
	ExitCode int
}

// Runner runs commands.
type Runner interface {
	Run(ctx context.Context, c Cmd) (Result, error)
}

// ErrNotAllowed is returned for a program outside the allowlist.
var ErrNotAllowed = errors.New("system: program not allowlisted")

// Exec is the real runner.
type Exec struct {
	allowed map[string]bool
}

// shells can never be allowlisted, whatever a later change tries.
var shells = map[string]bool{
	"/bin/sh": true, "/bin/bash": true, "/usr/bin/sh": true, "/usr/bin/bash": true,
	"/bin/dash": true, "/usr/bin/dash": true, "/usr/bin/env": true, "/usr/bin/sudo": true,
	"/bin/su": true, "/usr/bin/su": true, "/usr/sbin/runuser": true, "/usr/bin/setpriv": true,
}

// NewExec returns a runner limited to the given absolute paths.
func NewExec(allowed []string) (*Exec, error) {
	e := &Exec{allowed: map[string]bool{}}
	for _, p := range allowed {
		if !strings.HasPrefix(p, "/") {
			return nil, fmt.Errorf("system: %q is not absolute", p)
		}
		if shells[p] {
			return nil, fmt.Errorf("system: %q may never be allowlisted", p)
		}
		e.allowed[p] = true
	}
	return e, nil
}

// Allowed reports whether path may be run.
func (e *Exec) Allowed(path string) bool { return e.allowed[path] }

// Run executes c.
func (e *Exec) Run(ctx context.Context, c Cmd) (Result, error) {
	if !e.allowed[c.Path] {
		return Result{}, fmt.Errorf("%w: %s", ErrNotAllowed, c.Path)
	}
	timeout := c.Timeout
	if timeout <= 0 {
		timeout = 30 * time.Second
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()

	cmd := exec.CommandContext(ctx, c.Path, c.Args...)
	cmd.Dir = c.Dir
	cmd.Env = c.Env
	if cmd.Env == nil {
		cmd.Env = DefaultEnv
	}
	if c.Stdin != nil {
		cmd.Stdin = bytes.NewReader(c.Stdin)
	}
	if c.StdinReader != nil {
		cmd.Stdin = c.StdinReader
	}
	max := c.MaxOutput
	if max <= 0 {
		max = 1 << 20
	}
	stdout := &capped{max: max}
	stderr := &capped{max: max}
	cmd.Stdout, cmd.Stderr = stdout, stderr
	if c.StdoutWriter != nil {
		cmd.Stdout = c.StdoutWriter
	}
	configure(cmd, c.Credential)
	cmd.WaitDelay = 5 * time.Second

	err := cmd.Run()
	res := Result{Stdout: stdout.buf.Bytes(), Stderr: stderr.buf.Bytes(), ExitCode: -1}
	if cmd.ProcessState != nil {
		res.ExitCode = cmd.ProcessState.ExitCode()
	}
	if ctx.Err() == context.DeadlineExceeded {
		return res, fmt.Errorf("system: %s timed out after %s", c.Path, timeout)
	}
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) {
		return res, nil // a non-zero exit is a result, not a runner failure
	}
	return res, err
}

// capped keeps at most max bytes.
type capped struct {
	buf bytes.Buffer
	max int
}

func (c *capped) Write(p []byte) (int, error) {
	if room := c.max - c.buf.Len(); room > 0 {
		if len(p) > room {
			c.buf.Write(p[:room])
		} else {
			c.buf.Write(p)
		}
	}
	return len(p), nil
}
