package node

import (
	"context"
	"errors"
	"net"
	"strings"
	"testing"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

func testApp() App {
	return App{Slug: "shop", Dir: "/srv/cloudops/apps/shop", Port: 42000, MemoryMB: 512, Host: "shop.example.com", HealthPath: "/"}
}

func TestTheUnitRunsNextStartAsTheWebsiteUserWithLimitsAndHardening(t *testing.T) {
	b, err := RenderUnit(testApp(), "b")
	if err != nil {
		t.Fatal(err)
	}
	unit := string(b)
	for _, want := range []string{
		"User=co-shop", "Group=co-shop", "WorkingDirectory=/srv/cloudops/apps/shop/slots/b",
		"ExecStart=/usr/bin/node /srv/cloudops/apps/shop/slots/b/node_modules/next/dist/bin/next start --port 42001 --hostname 127.0.0.1",
		"Restart=always", "KillSignal=SIGTERM", "SuccessExitStatus=143", "MemoryMax=512M", "MemoryHigh=460M", "CPUQuota=100%", "TasksMax=256",
		"NoNewPrivileges=yes", "CapabilityBoundingSet=\n", "ProtectSystem=strict", "ReadWritePaths=/srv/cloudops/apps/shop\n",
		"PrivateTmp=yes", "ProtectHome=yes", "InaccessiblePaths=-/etc/cloudops -/var/lib/cloudops -/var/log/cloudops -/run/cloudops -/srv/cloudops/panel", "RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6", "WantedBy=multi-user.target",
	} {
		if !strings.Contains(unit, want) {
			t.Fatalf("missing %q in:\n%s", want, unit)
		}
	}
	if UnitName("shop", "a") != "cloudops-shop-web-a.service" {
		t.Fatal(UnitName("shop", "a"))
	}
	for name, a := range map[string]App{
		"an odd port":       {Slug: "shop", Dir: "/srv/cloudops/apps/shop", Port: 42001, MemoryMB: 512},
		"a port outside":    {Slug: "shop", Dir: "/srv/cloudops/apps/shop", Port: 8080, MemoryMB: 512},
		"an unknown memory": {Slug: "shop", Dir: "/srv/cloudops/apps/shop", Port: 42000, MemoryMB: 300},
		"a bad slug":        {Slug: "../x", Dir: "/srv/cloudops/apps/x", Port: 42000, MemoryMB: 512},
	} {
		if _, err := RenderUnit(a, "a"); err == nil {
			t.Errorf("%s was accepted", name)
		}
	}
	if _, err := RenderUnit(testApp(), "c"); err == nil {
		t.Error("an unknown slot was accepted")
	}
}

func TestANodeAppUnitRunsNpmStartOnLoopback(t *testing.T) {
	a := testApp()
	a.Kind = KindNode
	b, err := RenderUnit(a, "a")
	if err != nil {
		t.Fatal(err)
	}
	unit := string(b)
	for _, want := range []string{
		"Description=CloudOps Node.js runtime of shop", "ExecStart=/usr/bin/node /usr/lib/node_modules/npm/bin/npm-cli.js start\n",
		"PORT=42000 HOSTNAME=127.0.0.1 HOST=127.0.0.1 npm_config_update_notifier=false", "npm_config_cache=/srv/cloudops/apps/shop/.cache/npm",
		"User=co-shop", "WorkingDirectory=/srv/cloudops/apps/shop/slots/a", "MemoryMax=512M", "SuccessExitStatus=143", "ProtectSystem=strict",
	} {
		if !strings.Contains(unit, want) {
			t.Fatalf("missing %q in:\n%s", want, unit)
		}
	}
	if strings.Contains(unit, "next start") {
		t.Fatal("a Node.js app does not run next start")
	}
	a.Kind = "python"
	if _, err := RenderUnit(a, "a"); err == nil {
		t.Fatal("an unknown kind was accepted")
	}
}

func TestOnlyALoopbackListenerTakesTheTraffic(t *testing.T) {
	tcp := `  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 0100007F:A410 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1001        0 1 1 0000000000000000 100 0 0 10 0
   1: 00000000:A411 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1002        0 2 1 0000000000000000 100 0 0 10 0
   2: 0100007F:A411 0100007F:D431 01 00000000:00000000 00:00000000 00000000  1002        0 3 1 0000000000000000 100 0 0 10 0
`
	tcp6 := `  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 00000000000000000000000001000000:A412 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000  1003        0 4 1 0000000000000000 100 0 0 10 0
   1: 00000000000000000000000000000000:A413 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000  1004        0 5 1 0000000000000000 100 0 0 10 0
`
	show := func(ips []net.IP) string {
		var s []string
		for _, ip := range ips {
			s = append(s, ip.String())
		}
		return strings.Join(s, ",")
	}
	for port, want := range map[int]string{42000: "127.0.0.1", 42001: "0.0.0.0", 42005: ""} {
		if got := show(parseListeners(tcp, port)); got != want {
			t.Errorf("tcp port %d: %q, want %q (the established connection is not a listener)", port, got, want)
		}
	}
	for port, want := range map[int]string{42002: "::1", 42003: "::"} {
		if got := show(parseListeners(tcp6, port)); got != want {
			t.Errorf("tcp6 port %d: %q, want %q", port, got, want)
		}
	}

	healthy := func(context.Context, int, string, string) (int, error) { return 200, nil }
	public := Manager{Runner: statusRunner{state: "active"}, Interval: time.Millisecond, Probe: healthy,
		Listeners: func(int) ([]net.IP, error) { return []net.IP{net.ParseIP("0.0.0.0")}, nil }}
	if _, err := public.WaitHealthy(context.Background(), testApp(), "a", time.Second); err == nil || !strings.Contains(err.Error(), "127.0.0.1 only") {
		t.Fatalf("a process listening on every interface was accepted: %v", err)
	}
	local := Manager{Runner: statusRunner{state: "active"}, Interval: time.Millisecond, Probe: healthy,
		Listeners: func(int) ([]net.IP, error) { return []net.IP{net.ParseIP("127.0.0.1"), net.ParseIP("::1")}, nil }}
	if detail, err := local.WaitHealthy(context.Background(), testApp(), "a", time.Second); err != nil || !strings.Contains(detail, "listening on 127.0.0.1 only") {
		t.Fatalf("a loopback listener: %q %v", detail, err)
	}
}

func TestPortsAreAllocatedInFreePairs(t *testing.T) {
	busy := map[int]bool{42003: true} // something else listens on 42003
	p, err := AllocatePort([]int{42000}, func(port int) bool { return busy[port] })
	if err != nil || p != 42004 {
		t.Fatalf("AllocatePort = %d, %v (want 42004: 42000 is taken, 42002-42003 half busy)", p, err)
	}
	all := []int{}
	for q := PortMin; q <= PortMax; q += 2 {
		all = append(all, q)
	}
	if _, err := AllocatePort(all, func(int) bool { return false }); err == nil {
		t.Fatal("a full range must be refused")
	}
}

// statusRunner answers systemctl show with a fixed state.
type statusRunner struct{ state string }

func (s statusRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	if len(c.Args) > 0 && c.Args[0] == "show" {
		return system.Result{Stdout: []byte("ActiveState=" + s.state + "\nMainPID=4242\nMemoryCurrent=104857600\nNRestarts=1\nUnitFileState=enabled\nLoadState=loaded\n")}, nil
	}
	return system.Result{}, nil
}

func TestWaitHealthyWaitsForTheHealthPathOnTheSlotsPort(t *testing.T) {
	answers := []int{0, 502, 200}
	ports := []int{}
	m := Manager{Runner: statusRunner{state: "active"}, Interval: time.Millisecond,
		Probe: func(_ context.Context, port int, host, path string) (int, error) {
			ports = append(ports, port)
			code := answers[0]
			answers = answers[1:]
			if code == 0 {
				return 0, errors.New("connection refused")
			}
			if host != "shop.example.com" || path != "/" {
				t.Errorf("probe %s %s", host, path)
			}
			return code, nil
		}}
	detail, err := m.WaitHealthy(context.Background(), testApp(), "b", time.Second)
	if err != nil || !strings.Contains(detail, "slot b (port 42001): / -> 200 (attempt 3)") || ports[0] != 42001 {
		t.Fatalf("WaitHealthy = %q, %v, ports %v", detail, err, ports)
	}

	// a process that exits for good is reported at once, not after the whole timeout
	crashed := Manager{Runner: statusRunner{state: "failed"}, Interval: time.Millisecond,
		Probe: func(context.Context, int, string, string) (int, error) { return 0, errors.New("connection refused") }}
	start := time.Now()
	if _, err := crashed.WaitHealthy(context.Background(), testApp(), "a", 30*time.Second); err == nil || !strings.Contains(err.Error(), "process exited") || time.Since(start) > 5*time.Second {
		t.Fatalf("a crashed slot: %v after %s", err, time.Since(start))
	}

	st := Manager{Runner: statusRunner{state: "active"}}.Status(context.Background(), "shop", "a")
	if st.State != "active" || st.PID != 4242 || st.Memory != 104857600 || st.Restarts != 1 || !st.Enabled {
		t.Fatalf("status %+v", st)
	}
}
