// Package node runs Next.js websites and Node.js apps. Each website has two systemd units, the
// blue-green slots a and b, each running the release its slot points to (`next start`, or the
// app's own `npm start`), as the website user, on 127.0.0.1 (ports Port and Port+1). One slot serves; the other starts the next release (or
// the same one, for a restart) and is health-checked on its own port before Nginx switches to it.
//
//	/etc/systemd/system/cloudops-<slug>-web-a.service   slot a (port P)
//	/etc/systemd/system/cloudops-<slug>-web-b.service   slot b (port P+1)
//	<app>/slots/a -> ../releases/<id>                  what slot a runs
//
// Only these CloudOps-written units are ever started, stopped or removed, by exact name.
package node

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"text/template"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Programs and limits.
const (
	Node      = "/usr/bin/node"
	NPMCli    = "/usr/lib/node_modules/npm/bin/npm-cli.js"
	Systemctl = "/usr/bin/systemctl"
	PortMin   = 42000
	PortMax   = 43998 // the last pair is 43998-43999
	// MemoryChoices are the memory limits a website may have, in MB.
	DefaultMemoryMB = 512
)

// MemoryChoices are the allowed memory limits (MB).
var MemoryChoices = []int{256, 512, 1024, 2048}

// Slots are the two process slots of a website.
var Slots = []string{"a", "b"}

var (
	slugRe = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
	pathRe = regexp.MustCompile(`^/[a-z0-9/._-]+$`)
	relRe  = regexp.MustCompile(`^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)
)

// Kinds of process.
const (
	KindNextJS = "nextjs" // next start
	KindNode   = "node"   // npm start (the app's own start script)
)

// App is what the runtime needs of a website.
type App struct {
	Kind       string // KindNextJS (the default) or KindNode
	Slug       string
	Dir        string // /srv/cloudops/apps/<slug>
	Port       int    // slot a; slot b is Port+1
	MemoryMB   int
	Host       string // the primary hostname (the Host header of health checks)
	HealthPath string
}

// SlotPort is the port of a slot.
func (a App) SlotPort(slot string) int {
	if slot == "b" {
		return a.Port + 1
	}
	return a.Port
}

func (a App) valid() error {
	if !slugRe.MatchString(a.Slug) || !pathRe.MatchString(a.Dir) || a.Port < PortMin || a.Port > PortMax || a.Port%2 != 0 ||
		(a.Kind != "" && a.Kind != KindNextJS && a.Kind != KindNode) {
		return errors.New("node: invalid application")
	}
	ok := false
	for _, m := range MemoryChoices {
		ok = ok || m == a.MemoryMB
	}
	if !ok {
		return errors.New("node: invalid memory limit")
	}
	return nil
}

func validSlot(s string) bool { return s == "a" || s == "b" }

// UnitName is the systemd unit of a slot.
func UnitName(slug, slot string) string { return "cloudops-" + slug + "-web-" + slot + ".service" }

// Manager writes the units and drives systemctl.
type Manager struct {
	Runner  system.Runner
	FS      fsx.FS
	UnitDir string // default /etc/systemd/system
	// KeepOwner leaves file ownership unchanged instead of root:root (unit tests run unprivileged).
	KeepOwner bool
	// Probe returns the HTTP status of path on 127.0.0.1:port with the Host header (tests replace it).
	Probe func(ctx context.Context, port int, host, path string) (int, error)
	// Wait between health probes (tests shorten it).
	Interval time.Duration
	// Listeners returns the addresses a port is listened on (tests replace it; default: the
	// kernel's socket tables).
	Listeners func(port int) ([]net.IP, error)
}

func (m Manager) unitPath(slug, slot string) string {
	dir := m.UnitDir
	if dir == "" {
		dir = "/etc/systemd/system"
	}
	return filepath.ToSlash(filepath.Join(dir, UnitName(slug, slot)))
}

func (m Manager) owner() (int, int) {
	if m.KeepOwner {
		return fsx.NoChange, fsx.NoChange
	}
	return 0, 0
}

var unitTemplate = template.Must(template.New("unit").Parse(`# Managed by the CloudOps agent - do not edit. Application: {{.Slug}}
[Unit]
Description=CloudOps {{.Label}} runtime of {{.Slug}}, slot {{.Slot}} (runs as co-{{.Slug}})
After=network.target
StartLimitIntervalSec=120
StartLimitBurst=5

[Service]
Type=simple
User=co-{{.Slug}}
Group=co-{{.Slug}}
UMask=0027
WorkingDirectory={{.Dir}}/slots/{{.Slot}}
Environment=NODE_ENV=production NEXT_TELEMETRY_DISABLED=1 HOME={{.Dir}} PORT={{.Port}} HOSTNAME=127.0.0.1 HOST=127.0.0.1{{if .Npm}} npm_config_update_notifier=false npm_config_fund=false npm_config_cache={{.Dir}}/.cache/npm{{end}}
ExecStart={{.Exec}}
Restart=always
RestartSec=2s
# On SIGTERM the process finishes the requests in progress; Next.js and npm then exit with
# status 143: a clean stop.
KillSignal=SIGTERM
SuccessExitStatus=143
TimeoutStopSec=20
NoNewPrivileges=yes
CapabilityBoundingSet=
RestrictSUIDSGID=yes
RestrictNamespaces=yes
LockPersonality=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=strict
ReadWritePaths={{.Dir}}
# CloudOps's own state, settings, logs, sockets and panel do not exist for the website.
InaccessiblePaths=-/etc/cloudops -/var/lib/cloudops -/var/log/cloudops -/run/cloudops -/srv/cloudops/panel
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
MemoryMax={{.MemoryMB}}M
MemoryHigh={{.MemoryHigh}}M
CPUQuota=100%
TasksMax=256
LimitNOFILE=8192

[Install]
WantedBy=multi-user.target
`))

// RenderUnit is the unit of one slot.
func RenderUnit(a App, slot string) ([]byte, error) {
	if err := a.valid(); err != nil {
		return nil, err
	}
	if !validSlot(slot) {
		return nil, errors.New("node: invalid slot")
	}
	label, exec, npm := "Next.js", Node+" "+a.Dir+"/slots/"+slot+"/node_modules/next/dist/bin/next start --port "+strconv.Itoa(a.SlotPort(slot))+" --hostname 127.0.0.1", false
	if a.Kind == KindNode {
		// The app's own start script; it must listen on PORT, on 127.0.0.1 (HOST, HOSTNAME).
		label, exec, npm = "Node.js", Node+" "+NPMCli+" start", true
	}
	var b bytes.Buffer
	err := unitTemplate.Execute(&b, map[string]any{"Slug": a.Slug, "Slot": slot, "Dir": a.Dir, "Port": a.SlotPort(slot),
		"MemoryMB": a.MemoryMB, "MemoryHigh": a.MemoryMB * 9 / 10, "Label": label, "Exec": exec, "Npm": npm})
	return b.Bytes(), err
}

func (m Manager) systemctl(ctx context.Context, args ...string) (system.Result, error) {
	return m.Runner.Run(ctx, system.Cmd{Path: Systemctl, Args: args, Env: []string{"PATH=/usr/bin:/bin", "LC_ALL=C"}, Timeout: 90 * time.Second})
}

func (m Manager) must(ctx context.Context, args ...string) error {
	res, err := m.systemctl(ctx, args...)
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return fmt.Errorf("systemctl %s: exit %d: %s", strings.Join(args, " "), res.ExitCode, strings.TrimSpace(string(res.Stderr)))
	}
	return nil
}

// EnsureUnits writes both units when they differ from what this agent renders.
func (m Manager) EnsureUnits(ctx context.Context, a App) (bool, error) {
	changed := false
	for _, slot := range Slots {
		want, err := RenderUnit(a, slot)
		if err != nil {
			return false, err
		}
		path := m.unitPath(a.Slug, slot)
		if have, err := os.ReadFile(path); err == nil && bytes.Equal(have, want) {
			continue
		}
		uid, gid := m.owner()
		if err := m.FS.WriteFileAtomic(path, want, 0o644, uid, gid); err != nil {
			return false, err
		}
		changed = true
	}
	if changed {
		return true, m.must(ctx, "daemon-reload")
	}
	return false, nil
}

// Point makes slot run release: <app>/slots/<slot> -> ../releases/<release>, owned by the
// website user (uid, gid).
func (m Manager) Point(a App, slot, release string, uid, gid int) error {
	if err := a.valid(); err != nil {
		return err
	}
	if !validSlot(slot) || !relRe.MatchString(release) {
		return errors.New("node: invalid slot or release")
	}
	if err := m.FS.MkdirAll(a.Dir+"/slots", 0o750, uid, gid); err != nil {
		return err
	}
	return m.FS.SymlinkAtomic("../releases/"+release, a.Dir+"/slots/"+slot, uid, gid)
}

// Start (re)starts slot, so it runs what it points to, and waits until its health path answers
// on its own port (status 200-399) or timeout passes.
func (m Manager) Start(ctx context.Context, a App, slot string, timeout time.Duration) (string, error) {
	if err := a.valid(); err != nil {
		return "", err
	}
	if !validSlot(slot) {
		return "", errors.New("node: invalid slot")
	}
	unit := UnitName(a.Slug, slot)
	_, _ = m.systemctl(ctx, "reset-failed", unit)
	if err := m.must(ctx, "restart", unit); err != nil {
		return "", err
	}
	return m.WaitHealthy(ctx, a, slot, timeout)
}

// WaitHealthy probes the slot's port until its health path answers 200-399. A unit that failed
// for good is reported at once.
func (m Manager) WaitHealthy(ctx context.Context, a App, slot string, timeout time.Duration) (string, error) {
	probe := m.Probe
	if probe == nil {
		probe = HTTPStatus
	}
	every := m.Interval
	if every == 0 {
		every = time.Second
	}
	port := a.SlotPort(slot)
	deadline := time.Now().Add(timeout)
	for attempt := 1; ; attempt++ {
		code, err := probe(ctx, port, a.Host, a.HealthPath)
		if err == nil && code >= 200 && code < 400 {
			if perr := m.loopbackOnly(port); perr != nil {
				return "", perr
			}
			return fmt.Sprintf("slot %s (port %d): %s -> %d (attempt %d), listening on 127.0.0.1 only", slot, port, a.HealthPath, code, attempt), nil
		}
		last := fmt.Sprintf("status %d", code)
		if err != nil {
			last = err.Error()
		}
		if st := m.Status(ctx, a.Slug, slot); st.State == "failed" {
			return "", fmt.Errorf("slot %s stopped: the process exited (see the runtime log); last answer: %s", slot, last)
		}
		if time.Now().After(deadline) {
			return "", fmt.Errorf("slot %s (port %d) did not become healthy within %s: %s", slot, port, timeout, last)
		}
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(every):
		}
	}
}

// Stop stops and disables slot.
func (m Manager) Stop(ctx context.Context, slug, slot string) error {
	if !slugRe.MatchString(slug) || !validSlot(slot) {
		return errors.New("node: invalid slot")
	}
	_, _ = m.systemctl(ctx, "disable", UnitName(slug, slot))
	if err := m.must(ctx, "stop", UnitName(slug, slot)); err != nil {
		return err
	}
	// A slot that crashed until systemd gave up stays "failed" until it is reset.
	_, _ = m.systemctl(ctx, "reset-failed", UnitName(slug, slot))
	return nil
}

// Enable makes slot start after a reboot.
func (m Manager) Enable(ctx context.Context, slug, slot string) error {
	if !slugRe.MatchString(slug) || !validSlot(slot) {
		return errors.New("node: invalid slot")
	}
	return m.must(ctx, "enable", UnitName(slug, slot))
}

// Status is a slot's process state.
type Status struct {
	Slot      string `json:"slot"`
	State     string `json:"state"` // active, activating, inactive, failed, …
	PID       int    `json:"pid"`
	Memory    int64  `json:"memory_bytes"`
	Restarts  int    `json:"restarts"`
	Since     string `json:"since"`
	Port      int    `json:"port"`
	Enabled   bool   `json:"enabled"`
	UnitFound bool   `json:"-"`
}

// Status reads a slot's state from systemd.
func (m Manager) Status(ctx context.Context, slug, slot string) Status {
	st := Status{Slot: slot, State: "unknown"}
	if !slugRe.MatchString(slug) || !validSlot(slot) {
		return st
	}
	res, err := m.systemctl(ctx, "show", UnitName(slug, slot), "--property=ActiveState,MainPID,MemoryCurrent,NRestarts,ActiveEnterTimestamp,UnitFileState,LoadState")
	if err != nil || res.ExitCode != 0 {
		return st
	}
	for _, line := range strings.Split(string(res.Stdout), "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), "=")
		if !ok {
			continue
		}
		switch k {
		case "ActiveState":
			st.State = v
		case "MainPID":
			st.PID, _ = strconv.Atoi(v)
		case "MemoryCurrent":
			st.Memory, _ = strconv.ParseInt(v, 10, 64) // "[not set]" stays 0
		case "NRestarts":
			st.Restarts, _ = strconv.Atoi(v)
		case "ActiveEnterTimestamp":
			st.Since = v
		case "UnitFileState":
			st.Enabled = v == "enabled"
		case "LoadState":
			st.UnitFound = v == "loaded"
		}
	}
	return st
}

// Remove stops, disables and deletes both units of a website.
func (m Manager) Remove(ctx context.Context, slug string) error {
	if !slugRe.MatchString(slug) {
		return errors.New("node: invalid slug")
	}
	removed := false
	for _, slot := range Slots {
		_, _ = m.systemctl(ctx, "disable", "--now", UnitName(slug, slot))
		path := m.unitPath(slug, slot)
		if _, err := os.Lstat(path); err == nil {
			if err := m.FS.Remove(path); err != nil {
				return err
			}
			removed = true
		}
	}
	if removed {
		if err := m.must(ctx, "daemon-reload"); err != nil {
			return err
		}
	}
	// systemd keeps a failed unit listed after its file is gone, until it is reset.
	_, _ = m.systemctl(ctx, "reset-failed", UnitName(slug, "a"), UnitName(slug, "b"))
	return nil
}

// AllocatePort picks the lowest free pair of ports (even base) that no other website uses and
// nothing listens on.
func AllocatePort(used []int, listening func(port int) bool) (int, error) {
	taken := map[int]bool{}
	for _, p := range used {
		taken[p] = true
	}
	for p := PortMin; p <= PortMax; p += 2 {
		if taken[p] || listening(p) || listening(p+1) {
			continue
		}
		return p, nil
	}
	return 0, errors.New("node: no free port pair left")
}

// Listening reports whether something accepts connections on 127.0.0.1:port (or the port cannot
// be bound).
func Listening(port int) bool {
	l, err := net.Listen("tcp", "127.0.0.1:"+strconv.Itoa(port))
	if err != nil {
		return true
	}
	_ = l.Close()
	return false
}

// loopbackOnly refuses a process that listens on another address than the loopback one: Nginx
// is the only way in, so the port must not be reachable from the network.
func (m Manager) loopbackOnly(port int) error {
	list := m.Listeners
	if list == nil {
		list = ProcListeners
	}
	addrs, err := list(port)
	if err != nil {
		return fmt.Errorf("the listening address of port %d could not be checked: %w", port, err)
	}
	for _, ip := range addrs {
		if !ip.IsLoopback() {
			return fmt.Errorf("the process listens on %s port %d, reachable from the network: it must listen on 127.0.0.1 only (use the HOST or HOSTNAME environment variable, set to 127.0.0.1)", ip, port)
		}
	}
	return nil
}

// ProcListeners reads the kernel's TCP socket tables (/proc/net/tcp and tcp6) for the addresses
// a port is listened on.
func ProcListeners(port int) ([]net.IP, error) {
	var out []net.IP
	for _, f := range []string{"/proc/net/tcp", "/proc/net/tcp6"} {
		data, err := os.ReadFile(f)
		if err != nil {
			if errors.Is(err, os.ErrNotExist) {
				continue
			}
			return nil, err
		}
		out = append(out, parseListeners(string(data), port)...)
	}
	return out, nil
}

// parseListeners returns the local addresses of the LISTEN (state 0A) sockets on port in a
// /proc/net/tcp or tcp6 table, whose addresses are hexadecimal 32-bit words in host order.
func parseListeners(table string, port int) []net.IP {
	var out []net.IP
	for _, line := range strings.Split(table, "\n")[1:] {
		fields := strings.Fields(line)
		if len(fields) < 4 || fields[3] != "0A" {
			continue
		}
		hostHex, portHex, ok := strings.Cut(fields[1], ":")
		if !ok {
			continue
		}
		p, err := strconv.ParseUint(portHex, 16, 32)
		if err != nil || int(p) != port || (len(hostHex) != 8 && len(hostHex) != 32) {
			continue
		}
		raw := make([]byte, 0, len(hostHex)/2)
		for w := 0; w < len(hostHex); w += 8 {
			v, err := strconv.ParseUint(hostHex[w:w+8], 16, 32)
			if err != nil {
				raw = nil
				break
			}
			raw = append(raw, byte(v), byte(v>>8), byte(v>>16), byte(v>>24)) // little-endian words
		}
		if raw != nil {
			out = append(out, net.IP(raw))
		}
	}
	return out
}

// HTTPStatus is the status of GET http://127.0.0.1:port<path> with the Host header, not
// following redirects.
func HTTPStatus(ctx context.Context, port int, host, path string) (int, error) {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "http://127.0.0.1:"+strconv.Itoa(port)+path, nil)
	if err != nil {
		return 0, err
	}
	req.Host = host
	req.Header.Set("User-Agent", "cloudops-agent health check")
	req.Header.Set("X-Forwarded-Proto", "https")
	client := &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	resp, err := client.Do(req)
	if err != nil {
		return 0, err
	}
	_ = resp.Body.Close()
	return resp.StatusCode, nil
}
