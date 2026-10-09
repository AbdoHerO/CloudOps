//go:build linux

package ops

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"errors"
	"math/big"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/certs"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// fakeIssuer signs what it is asked for, or fails; it counts its calls.
type fakeIssuer struct {
	days   int
	err    error
	serial atomic.Int64
	calls  []string
}

func (f *fakeIssuer) TokenReady() error { return nil }

func (f *fakeIssuer) Issue(_ context.Context, names []string) (certs.Issued, error) {
	f.calls = append(f.calls, strings.Join(names, ","))
	if f.err != nil {
		return certs.Issued{}, f.err
	}
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tmpl := &x509.Certificate{SerialNumber: big.NewInt(f.serial.Add(1)), Subject: pkix.Name{CommonName: names[0]}, DNSNames: names,
		NotBefore: time.Now().Add(-time.Minute), NotAfter: time.Now().AddDate(0, 0, f.days)}
	der, _ := x509.CreateCertificate(rand.Reader, tmpl, tmpl, &key.PublicKey, key)
	keyDER, _ := x509.MarshalECPrivateKey(key)
	return certs.Issued{CertPEM: pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}),
		KeyPEM: pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER}), NotBefore: tmpl.NotBefore, NotAfter: tmpl.NotAfter}, nil
}

// nginxRunner answers nginx -t with testOK, and everything else (reloads) successfully.
type nginxRunner struct{ testOK bool }

func (r *nginxRunner) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	if c.Path == nginx.Binary && len(c.Args) > 0 && c.Args[0] == "-t" && !r.testOK {
		return system.Result{ExitCode: 1, Stderr: []byte("nginx: [emerg] cannot load certificate")}, nil
	}
	return system.Result{}, nil
}

func tlsDeps(t *testing.T, issuer *fakeIssuer, runner *nginxRunner) *Deps {
	t.Helper()
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	files := fsx.FS{Own: own}
	c := config.Defaults()
	c.StateDir, c.AuditLog = root+"/state", root+"/log/agent-audit.log"
	_ = os.MkdirAll(root+"/log", 0o755)
	_ = os.MkdirAll(root+"/state/apps", 0o755)
	return &Deps{Config: c, FS: files, Apps: apps.Registry{Dir: root + "/state/apps", FS: files},
		Nginx: nginx.Manager{Runner: runner, FS: files, SitesDir: root + "/sites", Include: root + "/zz.conf",
			LockPath: root + "/lock", KeepOwner: true, Workers: func() map[int]bool { return nil }},
		Certs: issuer, CertStore: certs.Store{Dir: root + "/certs", FS: files, KeepOwner: true}, KeepOwner: true}
}

func TestDesiredCertsAndAssignment(t *testing.T) {
	zones := []string{"example.com"}
	list := []apps.Application{{Slug: "shop", Hostnames: []string{"shop.example.com", "example.com", "a.b.example.com", "other.org"}}}
	want := desiredCerts(zones, list)
	if len(want) != 2 || strings.Join(want["zone-example.com"], ",") != "example.com,*.example.com" || strings.Join(want["host-a.b.example.com"], ",") != "a.b.example.com" {
		t.Fatalf("desired %v", want)
	}
	live := []certs.Cert{
		{Name: "host-shop.example.com", Names: []string{"shop.example.com"}, NotAfter: time.Now().AddDate(1, 0, 0)},
		{Name: "zone-example.com", Names: certs.ZoneNames("example.com"), NotAfter: time.Now().AddDate(1, 0, 0)},
	}
	got := assignTLS(list[0].Hostnames, live)
	if got["shop.example.com"].Certificate != "zone-example.com" || got["example.com"].Certificate != "zone-example.com" {
		t.Errorf("the zone certificate comes first: %v", got)
	}
	if _, ok := got["a.b.example.com"]; ok {
		t.Error("a hostname no live certificate covers must stay on HTTP")
	}
	if _, ok := got["other.org"]; ok {
		t.Error("a hostname outside every managed domain must stay on HTTP")
	}
	if zoneOf("a.b.example.com", []string{"example.com", "b.example.com"}) != "b.example.com" || zoneOf("x.org", zones) != "" {
		t.Error("zoneOf picks the longest managed domain")
	}
}

func TestCoverHostnamesIssuesOnlyWhatIsMissing(t *testing.T) {
	is := &fakeIssuer{days: 365}
	d := tlsDeps(t, is, &nginxRunner{testOK: true})
	if err := d.saveZones([]string{"example.com"}); err != nil {
		t.Fatal(err)
	}
	m, results := d.coverHostnames(context.Background(), []string{"shop.example.com", "api.example.com", "a.b.example.com", "x.cloudops.internal"}, nil)
	if len(is.calls) != 2 || is.calls[0] != "example.com,*.example.com" || is.calls[1] != "a.b.example.com" {
		t.Fatalf("issued %v (one zone certificate for both first-level names, one for the deeper name)", is.calls)
	}
	if m["shop.example.com"].Certificate != "zone-example.com" || m["api.example.com"].Certificate != "zone-example.com" ||
		m["a.b.example.com"].Certificate != "host-a.b.example.com" || len(m) != 3 || len(results) != 2 {
		t.Fatalf("map %v results %v", m, results)
	}
	// A new application later: covered by the existing zone certificate, nothing is issued.
	m, _ = d.coverHostnames(context.Background(), []string{"client1.example.com"}, nil)
	if len(is.calls) != 2 || m["client1.example.com"].Certificate != "zone-example.com" {
		t.Fatalf("issued %v for a covered hostname", is.calls)
	}
}

func TestRenewalOnlyInsideTheWindowAndIdempotent(t *testing.T) {
	is := &fakeIssuer{days: 365}
	d := tlsDeps(t, is, &nginxRunner{testOK: true})
	name, names := certs.ZoneCertName("example.com"), certs.ZoneNames("example.com")
	if r := d.ensureCert(context.Background(), name, names, false, 30*24*time.Hour, false); r.Action != "issued" {
		t.Fatalf("first: %+v", r)
	}
	for i := 0; i < 3; i++ {
		if r := d.ensureCert(context.Background(), name, names, true, 30*24*time.Hour, false); r.Action != "valid" {
			t.Fatalf("run %d: %+v (nothing is due)", i, r)
		}
	}
	if len(is.calls) != 1 {
		t.Fatalf("issued %d times", len(is.calls))
	}
	if r := d.ensureCert(context.Background(), name, names, true, 400*24*time.Hour, false); r.Action != "renewed" {
		t.Fatalf("inside the window: %+v", r)
	}
	if c, _ := d.CertStore.Live(name); c.Serial != "02" {
		t.Fatalf("live serial %s after renewal", c.Serial)
	}
}

func TestAFailedRenewalLeavesTheLiveCertificate(t *testing.T) {
	is := &fakeIssuer{days: 30}
	runner := &nginxRunner{testOK: true}
	d := tlsDeps(t, is, runner)
	name, names := certs.ZoneCertName("example.com"), certs.ZoneNames("example.com")
	d.ensureCert(context.Background(), name, names, false, 0, false)
	before, _ := d.CertStore.Live(name)

	// Cloudflare refuses: nothing changes.
	is.err = certs.ErrRefused
	r := d.ensureCert(context.Background(), name, names, true, 400*24*time.Hour, false)
	if r.Action != "failed" || !strings.Contains(r.Detail, "stays in use") {
		t.Fatalf("refused: %+v", r)
	}
	// Nginx rejects the new certificate: the previous version is put back.
	is.err = nil
	runner.testOK = false
	time.Sleep(1100 * time.Millisecond) // a distinct version name
	r = d.ensureCert(context.Background(), name, names, true, 400*24*time.Hour, false)
	if r.Action != "failed" || !strings.Contains(r.Detail, "put back") {
		t.Fatalf("rejected: %+v", r)
	}
	after, err := d.CertStore.Live(name)
	if err != nil || after.Serial != before.Serial || after.Version != before.Version {
		t.Fatalf("live changed: %+v -> %+v (%v)", before, after, err)
	}
	entries, _ := os.ReadDir(d.CertStore.Dir + "/" + name)
	versions := 0
	for _, e := range entries {
		if e.IsDir() {
			versions++
		}
	}
	if versions != 1 {
		t.Fatalf("%d versions kept: the rejected one must be removed", versions)
	}
	for _, s := range []string{"BEGIN", "PRIVATE"} {
		if strings.Contains(r.Detail, s) {
			t.Fatal("key material in a result")
		}
	}
}

func TestTLSRecordIsSecretFreeAndCountsFailures(t *testing.T) {
	d := tlsDeps(t, &fakeIssuer{days: 30}, &nginxRunner{testOK: true})
	run := d.recordTLS("root", []tlsResult{{Certificate: "zone-example.com", Action: "renewed"}, {Certificate: "host-a.example.com", Action: "failed", Detail: "x"}}, true)
	if run.Failed != 1 || d.lastTLSRun() == nil || d.lastTLSRun().Failed != 1 {
		t.Fatalf("run %+v", run)
	}
	b, err := os.ReadFile(d.tlsLogPath())
	if err != nil || strings.Count(string(b), "\n") != 2 || !strings.Contains(string(b), `"action":"renewed"`) {
		t.Fatalf("log %q: %v", b, err)
	}
	if errors.Is(err, os.ErrNotExist) {
		t.Fatal("no log")
	}
}

func TestZoneRemoveRefusesWhileAWebsiteServesAHostnameUnderIt(t *testing.T) {
	d := tlsDeps(t, &fakeIssuer{days: 365}, &nginxRunner{testOK: true})
	must(t, d.saveZones([]string{"example.com", "other.org"}))
	rec, _ := json.Marshal(apps.Application{Slug: "shop", Hostnames: []string{"shop.example.com"}})
	must(t, os.WriteFile(d.Apps.Dir+"/shop.json", rec, 0o640))
	call := func(zone, confirm string) (any, *protocol.Error) {
		raw, _ := json.Marshal(map[string]string{"zone": zone, "confirm": confirm})
		return d.tlsZoneRemove(context.Background(), Call{Caller: audit.Caller{Role: "panel"}, Params: raw})
	}
	if _, perr := call("other.org", "example.com"); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a wrong confirmation: %v", perr)
	}
	if _, perr := call("example.com", "example.com"); perr == nil || perr.Code != protocol.CodeConflict || !strings.Contains(perr.Message, "shop.example.com") {
		t.Fatalf("a domain a website still uses: %v", perr)
	}
	// the panel's own public site serves with other.org's certificate: refused while it does
	must(t, os.MkdirAll(d.Nginx.Dir(), 0o755))
	must(t, os.WriteFile(d.Nginx.Dir()+"/_panel-public.conf", []byte("ssl_certificate /etc/cloudops/certs/zone-other.org/live/cert.pem;\n"), 0o644))
	if _, perr := call("other.org", "other.org"); perr == nil || perr.Code != protocol.CodeConflict || !strings.Contains(perr.Message, "_panel-public.conf") {
		t.Fatalf("a domain whose certificate the panel uses: %v", perr)
	}
	must(t, os.Remove(d.Nginx.Dir()+"/_panel-public.conf"))
	res, perr := call("other.org", "other.org")
	if perr != nil || res.(map[string]any)["removed"] != true {
		t.Fatalf("remove = %v, %v", res, perr)
	}
	if zones, _ := d.loadZones(); len(zones) != 1 || zones[0] != "example.com" {
		t.Fatalf("zones after removal: %v", zones)
	}
	if res, perr := call("other.org", "other.org"); perr != nil || res.(map[string]any)["removed"] != false {
		t.Fatalf("again = %v, %v", res, perr)
	}
}
