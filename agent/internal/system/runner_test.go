package system

import (
	"context"
	"errors"
	"runtime"
	"testing"
	"time"
)

func TestShellsCanNeverBeAllowlisted(t *testing.T) {
	for _, p := range []string{"/bin/sh", "/bin/bash", "/usr/bin/bash", "/usr/bin/env", "/usr/bin/sudo", "/bin/su", "/usr/sbin/runuser"} {
		if _, err := NewExec([]string{p}); err == nil {
			t.Errorf("%s was accepted into the allowlist", p)
		}
	}
	if _, err := NewExec([]string{"systemctl"}); err == nil {
		t.Error("a relative program name was accepted")
	}
}

func TestOnlyAllowlistedProgramsRun(t *testing.T) {
	e, err := NewExec([]string{"/usr/bin/true"})
	if err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"/bin/sh", "/usr/bin/false", "true", "/usr/bin/../bin/sh", ""} {
		if _, err := e.Run(context.Background(), Cmd{Path: p, Args: []string{"-c", "id"}}); !errors.Is(err, ErrNotAllowed) {
			t.Errorf("%q: got %v, want ErrNotAllowed", p, err)
		}
	}
}

func TestExitCodeTimeoutAndOutputCap(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("needs Linux binaries")
	}
	e, err := NewExec([]string{"/usr/bin/false", "/usr/bin/sleep", "/usr/bin/yes"})
	if err != nil {
		t.Fatal(err)
	}
	res, err := e.Run(context.Background(), Cmd{Path: "/usr/bin/false"})
	if err != nil || res.ExitCode != 1 {
		t.Fatalf("false: %v %+v", err, res)
	}
	start := time.Now()
	if _, err := e.Run(context.Background(), Cmd{Path: "/usr/bin/sleep", Args: []string{"30"}, Timeout: 300 * time.Millisecond}); err == nil {
		t.Fatal("sleep did not time out")
	}
	if time.Since(start) > 10*time.Second {
		t.Fatal("timeout did not kill the process promptly")
	}
	res, _ = e.Run(context.Background(), Cmd{Path: "/usr/bin/yes", Timeout: 300 * time.Millisecond, MaxOutput: 1024})
	if len(res.Stdout) > 1024 {
		t.Fatalf("output not capped: %d bytes", len(res.Stdout))
	}
}
