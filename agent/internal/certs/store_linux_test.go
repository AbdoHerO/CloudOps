//go:build linux

package certs

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"errors"
	"math/big"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
)

func testStore(t *testing.T) Store {
	t.Helper()
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	return Store{Dir: root + "/certs", FS: fsx.FS{Own: own}, KeepOwner: true}
}

// selfIssued is a certificate signed by its own key: enough for the store, which never trusts it.
func selfIssued(t *testing.T, serial int64, names []string, days int) Issued {
	t.Helper()
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tmpl := &x509.Certificate{SerialNumber: big.NewInt(serial), Subject: pkix.Name{CommonName: names[0]}, DNSNames: names,
		NotBefore: time.Now().Add(-time.Minute), NotAfter: time.Now().AddDate(0, 0, days)}
	der, err := x509.CreateCertificate(rand.Reader, tmpl, tmpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	keyDER, _ := x509.MarshalECPrivateKey(key)
	return Issued{CertPEM: pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}),
		KeyPEM: pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER}), NotBefore: tmpl.NotBefore, NotAfter: tmpl.NotAfter}
}

func TestInstallSwitchesLiveAndKeepsThePreviousVersion(t *testing.T) {
	s := testStore(t)
	name := ZoneCertName("example.com")
	v1, prev, err := s.Install(name, selfIssued(t, 1, ZoneNames("example.com"), 30))
	if err != nil || prev != "" {
		t.Fatalf("first install: %v, previous %q", err, prev)
	}
	c, err := s.Live(name)
	if err != nil || c.Version != v1 || c.Serial != "01" || !HasNames(c, ZoneNames("example.com")) {
		t.Fatalf("live %+v: %v", c, err)
	}
	fi, _ := os.Stat(filepath.Join(s.Dir, name, v1, "key.pem"))
	if fi.Mode().Perm() != 0o600 {
		t.Fatalf("key mode %v", fi.Mode().Perm())
	}
	certPath, keyPath := s.Paths(name)
	if certPath != s.Dir+"/"+name+"/live/cert.pem" || keyPath != s.Dir+"/"+name+"/live/key.pem" {
		t.Fatalf("paths %s %s", certPath, keyPath)
	}

	time.Sleep(1100 * time.Millisecond) // a new version name
	v2, prev, err := s.Install(name, selfIssued(t, 2, ZoneNames("example.com"), 365))
	if err != nil || prev != v1 || v2 == v1 {
		t.Fatalf("renewal: %v, previous %q", err, prev)
	}
	if c, _ := s.Live(name); c.Serial != "02" {
		t.Fatalf("live serial %s after renewal", c.Serial)
	}
	// Nginx refused it: the previous version is live again and the new one is gone.
	if err := s.Restore(name, prev, v2); err != nil {
		t.Fatal(err)
	}
	if c, _ := s.Live(name); c.Serial != "01" || c.Version != v1 {
		t.Fatalf("after restore: %+v", c)
	}
	if _, err := os.Stat(filepath.Join(s.Dir, name, v2)); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("the refused version was kept")
	}
}

func TestInstallRefusesACertificateForAnotherKey(t *testing.T) {
	s := testStore(t)
	a, b := selfIssued(t, 1, []string{"shop.example.com"}, 30), selfIssued(t, 2, []string{"shop.example.com"}, 30)
	a.KeyPEM = b.KeyPEM
	if _, _, err := s.Install(HostCertName("shop.example.com"), a); !errors.Is(err, ErrInvalid) {
		t.Fatalf("got %v", err)
	}
	if list, _ := s.List(); len(list) != 0 {
		t.Fatalf("something was installed: %v", list)
	}
}

func TestRestoreOfAFirstCertificateRemovesIt(t *testing.T) {
	s := testStore(t)
	name := HostCertName("a.b.example.com")
	v, prev, err := s.Install(name, selfIssued(t, 1, []string{"a.b.example.com"}, 30))
	if err != nil {
		t.Fatal(err)
	}
	if err := s.Restore(name, prev, v); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(s.Dir, name)); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("a refused first certificate was kept")
	}
}

func TestPruneKeepsLiveAndOnePrevious(t *testing.T) {
	s := testStore(t)
	name := ZoneCertName("example.com")
	var versions []string
	for i := int64(1); i <= 4; i++ {
		v, _, err := s.Install(name, selfIssued(t, i, ZoneNames("example.com"), 30))
		if err != nil {
			t.Fatal(err)
		}
		versions = append(versions, v)
	}
	if err := s.Prune(name); err != nil {
		t.Fatal(err)
	}
	entries, _ := os.ReadDir(filepath.Join(s.Dir, name))
	var kept []string
	for _, e := range entries {
		if e.IsDir() {
			kept = append(kept, e.Name())
		}
	}
	if len(kept) != 2 || kept[0] != versions[2] || kept[1] != versions[3] {
		t.Fatalf("kept %v of %v", kept, versions)
	}
	if list, _ := s.List(); len(list) != 1 || list[0].Serial != "04" {
		t.Fatalf("list %+v", list)
	}
	if err := s.Remove(name); err != nil {
		t.Fatal(err)
	}
	if list, _ := s.List(); len(list) != 0 {
		t.Fatalf("after remove: %+v", list)
	}
}
