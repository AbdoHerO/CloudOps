//go:build linux

package server

import (
	"bufio"
	"context"
	"encoding/json"
	"net"
	"os"
	"path/filepath"
	"slices"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/ops"
	"github.com/AbdoHerO/CloudOps/agent/internal/peercred"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

const panelUID = 4242

var validResult = map[string]any{
	"ready": true, "agent_version": "test",
	"os":     map[string]any{"id": "ubuntu", "version_id": "24.04", "arch": "aarch64", "supported": true},
	"checks": []any{},
}

type harness struct {
	t        *testing.T
	sock     string
	auditLog string
	uid      atomic.Uint32
	calls    atomic.Int32
	result   atomic.Value // any
	block    chan struct{}
	set      *contracts.Set
}

func newHarness(t *testing.T, mutate func(*config.Config, *Server)) *harness {
	t.Helper()
	dir := t.TempDir()
	set, err := contracts.Load()
	if err != nil {
		t.Fatal(err)
	}
	h := &harness{t: t, sock: filepath.Join(dir, "agent.sock"), auditLog: filepath.Join(dir, "audit.log"), set: set}
	h.uid.Store(panelUID)
	h.result.Store(any(validResult))
	cfg := config.Defaults()
	cfg.SocketPath = h.sock
	cfg.ReadTimeoutSeconds = 2
	logger, err := audit.Open(h.auditLog, 1<<20, 2)
	if err != nil {
		t.Fatal(err)
	}
	srv := &Server{
		Config:    cfg,
		Contracts: set,
		Handlers: map[string]ops.Handler{
			"system.prerequisites.read": func(ctx context.Context, c ops.Call) (any, *protocol.Error) {
				h.calls.Add(1)
				if h.block != nil {
					select {
					case <-h.block:
					case <-ctx.Done():
					}
				}
				return h.result.Load(), nil
			},
		},
		Audit:     logger,
		Identity:  Identity{PanelUID: panelUID, RootAllowed: true},
		SocketGID: -1,
		Credentials: func(*net.UnixConn) (peercred.Cred, error) {
			return peercred.Cred{UID: h.uid.Load(), GID: 1, PID: 99}, nil
		},
	}
	// A handler for a still-*planned* operation: it must never be served.
	if planned := firstPlanned(set); planned != "" {
		srv.Handlers[planned] = func(context.Context, ops.Call) (any, *protocol.Error) {
			h.calls.Add(1)
			return map[string]any{}, nil
		}
	}
	if mutate != nil {
		mutate(&srv.Config, srv)
	}
	l, err := srv.Listen()
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { _ = srv.Serve(ctx, l); close(done) }()
	t.Cleanup(func() { cancel(); <-done; _ = logger.Close() })
	return h
}

func (h *harness) send(payload string) protocol.Response {
	h.t.Helper()
	conn, err := net.Dial("unix", h.sock)
	if err != nil {
		h.t.Fatal(err)
	}
	defer func() { _ = conn.Close() }()
	_ = conn.SetDeadline(time.Now().Add(10 * time.Second))
	_, _ = conn.Write([]byte(payload))
	line, err := bufio.NewReader(conn).ReadBytes('\n')
	if err != nil {
		h.t.Fatalf("read: %v", err)
	}
	inst, err := contracts.DecodeInstance(line)
	if err != nil {
		h.t.Fatalf("response is not JSON: %s", line)
	}
	if err := h.set.ValidateResponseEnvelope(inst); err != nil {
		h.t.Fatalf("response violates the envelope schema: %v: %s", err, line)
	}
	var r protocol.Response
	if err := json.Unmarshal(line, &r); err != nil {
		h.t.Fatal(err)
	}
	return r
}

func firstPlanned(set *contracts.Set) string {
	for _, op := range set.Operations() {
		if op.Status == contracts.StatusPlanned {
			return op.Name
		}
	}
	return ""
}

func req(op, params string) string {
	return `{"v":1,"id":"t-1","op":"` + op + `","params":` + params + "}\n"
}

func wantCode(t *testing.T, r protocol.Response, code string) {
	t.Helper()
	if r.OK || r.Error == nil || r.Error.Code != code {
		t.Fatalf("got %+v (error %+v), want %s", r, r.Error, code)
	}
}

func TestAuthorisedPanelCallSucceeds(t *testing.T) {
	h := newHarness(t, nil)
	r := h.send(req("system.prerequisites.read", "{}"))
	if !r.OK || r.ID != "t-1" {
		t.Fatalf("got %+v", r)
	}
}

func TestRootRole(t *testing.T) {
	h := newHarness(t, nil)
	h.uid.Store(0)
	if r := h.send(req("system.prerequisites.read", "{}")); !r.OK {
		t.Fatalf("root refused: %+v", r.Error)
	}
	h2 := newHarness(t, func(_ *config.Config, s *Server) { s.Identity.RootAllowed = false })
	h2.uid.Store(0)
	wantCode(t, h2.send(req("system.prerequisites.read", "{}")), protocol.CodeUnauthorized)
}

func TestUnauthorisedCallerIsRefusedBeforeAnythingRuns(t *testing.T) {
	h := newHarness(t, nil)
	for _, uid := range []uint32{1000, 33, 65534, panelUID + 1} {
		h.uid.Store(uid)
		wantCode(t, h.send(req("system.prerequisites.read", "{}")), protocol.CodeUnauthorized)
	}
	if n := h.calls.Load(); n != 0 {
		t.Fatalf("handler ran %d times for unauthorised callers", n)
	}
}

func TestMalformedRequests(t *testing.T) {
	h := newHarness(t, nil)
	cases := map[string]string{
		"not json\n": protocol.CodeBadRequest,
		"\n":         protocol.CodeBadRequest,
		`{"v":1,"id":"x","op":"system.prerequisites.read"}` + "\n":                              protocol.CodeBadRequest,
		`{"v":2,"id":"x","op":"system.prerequisites.read","params":{}}` + "\n":                  protocol.CodeUnsupportedVersion,
		`{"v":1,"id":"x","op":"system.prerequisites.read","params":{},"x":1}` + "\n":            protocol.CodeBadRequest,
		`{"v":1,"id":"bad id with spaces","op":"system.prerequisites.read","params":{}}` + "\n": protocol.CodeBadRequest,
		`[1,2,3]` + "\n": protocol.CodeBadRequest,
	}
	for payload, code := range cases {
		wantCode(t, h.send(payload), code)
	}
	if n := h.calls.Load(); n != 0 {
		t.Fatalf("handler ran %d times for malformed requests", n)
	}
}

func TestOversizedRequest(t *testing.T) {
	h := newHarness(t, nil)
	big := `{"v":1,"id":"x","op":"system.prerequisites.read","params":{"pad":"` + strings.Repeat("A", 300*1024) + `"}}` + "\n"
	wantCode(t, h.send(big), protocol.CodeRequestTooLarge)
}

func TestSlowClientTimesOut(t *testing.T) {
	h := newHarness(t, nil)
	conn, err := net.Dial("unix", h.sock)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = conn.Close() }()
	_, _ = conn.Write([]byte(`{"v":1,`)) // never finished
	_ = conn.SetReadDeadline(time.Now().Add(10 * time.Second))
	line, err := bufio.NewReader(conn).ReadBytes('\n')
	if err != nil {
		t.Fatal(err)
	}
	var r protocol.Response
	_ = json.Unmarshal(line, &r)
	wantCode(t, r, protocol.CodeTimeout)
}

func TestOnlyImplementedCatalogueOperationsAreServed(t *testing.T) {
	h := newHarness(t, nil)
	for _, op := range []string{
		"shell.execute", "exec.run", "command.run", "run.command", "docker.container.stop", "jenkins.job.build",
		"firewall.port.open", "apt.package.install", "nginx.conf.write", "systemd.unit.restart", "sql.query",
		"app.create", // implemented in the catalogue, but this server has no handler for it
		"no.such.thing",
	} {
		wantCode(t, h.send(req(op, "{}")), protocol.CodeUnknownOperation)
	}
	if planned := firstPlanned(h.set); planned != "" {
		// Planned AND has a handler here: still refused.
		wantCode(t, h.send(req(planned, "{}")), protocol.CodeUnknownOperation)
	}
	// Single-word names fail the envelope pattern before the allowlist.
	for _, op := range []string{"exec", "bash", "sudo"} {
		wantCode(t, h.send(req(op, "{}")), protocol.CodeBadRequest)
	}
	if n := h.calls.Load(); n != 0 {
		t.Fatalf("a handler ran %d times for a refused operation", n)
	}
}

func TestInvalidParamsAreRejectedWithoutEchoingValues(t *testing.T) {
	h := newHarness(t, nil)
	r := h.send(req("system.prerequisites.read", `{"path":"/etc/nginx/nginx.conf"}`))
	wantCode(t, r, protocol.CodeInvalidParams)
	if strings.Contains(r.Error.Message, "/etc/nginx") {
		t.Fatalf("error echoes the rejected value: %s", r.Error.Message)
	}
}

func TestResultViolatingItsSchemaIsNeverSent(t *testing.T) {
	h := newHarness(t, nil)
	h.result.Store(any(map[string]any{"ready": true, "leak": "secret-should-not-appear"}))
	r := h.send(req("system.prerequisites.read", "{}"))
	wantCode(t, r, protocol.CodeInternal)
	b, _ := json.Marshal(r)
	if strings.Contains(string(b), "secret-should-not-appear") {
		t.Fatal("invalid result leaked into the response")
	}
}

func TestConcurrencyLimit(t *testing.T) {
	h := newHarness(t, func(c *config.Config, _ *Server) { c.MaxConnections = 1 })
	h.block = make(chan struct{})
	var wg sync.WaitGroup
	wg.Add(1)
	go func() { defer wg.Done(); h.send(req("system.prerequisites.read", "{}")) }()
	deadline := time.Now().Add(5 * time.Second)
	for h.calls.Load() == 0 && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	wantCode(t, h.send(req("system.prerequisites.read", "{}")), protocol.CodeBusy)
	close(h.block)
	wg.Wait()
}

func TestEveryRequestIsAudited(t *testing.T) {
	h := newHarness(t, nil)
	h.send(req("system.prerequisites.read", "{}"))
	h.send(req("shell.execute", `{"command":"id"}`))
	h.uid.Store(1000)
	h.send(req("system.prerequisites.read", "{}"))
	time.Sleep(100 * time.Millisecond)
	b, err := os.ReadFile(h.auditLog)
	if err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(string(b)), "\n")
	if len(lines) != 3 {
		t.Fatalf("want 3 audit lines, got %d:\n%s", len(lines), b)
	}
	// Each line is written once its request is answered, so lines of back-to-back connections
	// may land in either order: compare them as a set.
	got := make([]string, 0, len(lines))
	for _, line := range lines {
		var e audit.Entry
		if err := json.Unmarshal([]byte(line), &e); err != nil {
			t.Fatal(err)
		}
		got = append(got, e.Outcome+"/"+e.ErrorCode)
	}
	sort.Strings(got)
	if want := []string{"error/unauthorized", "error/unknown_operation", "ok/"}; !slices.Equal(got, want) {
		t.Errorf("audit outcomes %v, want %v", got, want)
	}
	fi, err := os.Stat(h.auditLog)
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("audit log mode %v, want 0600", fi.Mode().Perm())
	}
}

func TestSocketMode(t *testing.T) {
	h := newHarness(t, nil)
	fi, err := os.Stat(h.sock)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode()&os.ModeSocket == 0 || fi.Mode().Perm() != 0o660 {
		t.Fatalf("socket mode %v, want socket 0660", fi.Mode())
	}
}

func TestListenRefusesNonSocketPath(t *testing.T) {
	dir := t.TempDir()
	p := filepath.Join(dir, "agent.sock")
	if err := os.WriteFile(p, []byte("not a socket"), 0o600); err != nil {
		t.Fatal(err)
	}
	s := &Server{Config: config.Config{SocketPath: p}, SocketGID: -1}
	if _, err := s.Listen(); err == nil {
		t.Fatal("Listen replaced a regular file")
	}
}
