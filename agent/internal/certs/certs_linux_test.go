//go:build linux

package certs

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
	"io/fs"
	"math/big"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"
)

const testToken = "cf-test-token-0123456789abcdef"

// fakeOriginCA signs the CSR it receives, like Cloudflare's /certificates endpoint.
func fakeOriginCA(t *testing.T, mutate func(csr *x509.CertificateRequest) any) *httptest.Server {
	t.Helper()
	caKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	ca := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "Test Origin CA"},
		NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(24 * time.Hour), IsCA: true, BasicConstraintsValid: true,
		KeyUsage: x509.KeyUsageCertSign}
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/certificates" || r.Header.Get("Authorization") != "Bearer "+testToken {
			w.WriteHeader(http.StatusForbidden)
			_, _ = w.Write([]byte(`{"success":false,"errors":[{"message":"Authentication error ` + testToken + `"}]}`))
			return
		}
		var req struct {
			Hostnames   []string `json:"hostnames"`
			RequestType string   `json:"request_type"`
			Validity    int      `json:"requested_validity"`
			CSR         string   `json:"csr"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.RequestType != "origin-ecc" || !slices.Contains(Validities, req.Validity) {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		block, _ := pem.Decode([]byte(req.CSR))
		csr, err := x509.ParseCertificateRequest(block.Bytes)
		if err != nil || csr.CheckSignature() != nil {
			w.WriteHeader(http.StatusBadRequest)
			return
		}
		pub := csr.PublicKey
		if mutate != nil {
			pub = mutate(csr)
		}
		tmpl := &x509.Certificate{SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: req.Hostnames[0]}, DNSNames: req.Hostnames,
			NotBefore: time.Now().Add(-time.Minute), NotAfter: time.Now().AddDate(0, 0, req.Validity)}
		der, _ := x509.CreateCertificate(rand.Reader, tmpl, ca, pub, caKey)
		_ = json.NewEncoder(w).Encode(map[string]any{"success": true, "result": map[string]any{
			"id": "328578533902268680212849205732770752308931942346", "certificate": string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})),
		}})
	}))
}

func tokenFile(t *testing.T, content string, mode os.FileMode) string {
	t.Helper()
	p := filepath.Join(t.TempDir(), "cloudflare-token")
	if err := os.WriteFile(p, []byte(content), mode); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(p, mode); err != nil {
		t.Fatal(err)
	}
	return p
}

func anyOwner(fs.FileInfo) bool { return true }

func TestIssueSignsAKeyMadeHere(t *testing.T) {
	srv := fakeOriginCA(t, nil)
	defer srv.Close()
	o := OriginCA{API: srv.URL, TokenFile: tokenFile(t, testToken+"\n", 0o600), CheckOwner: anyOwner}

	is, err := o.Issue(context.Background(), []string{"shop.example.com"})
	if err != nil {
		t.Fatal(err)
	}
	keyBlock, _ := pem.Decode(is.KeyPEM)
	key, err := x509.ParseECPrivateKey(keyBlock.Bytes)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Validate(is.CertPEM, &key.PublicKey, []string{"shop.example.com"}); err != nil {
		t.Fatalf("certificate does not match the key: %v", err)
	}
	if d := time.Until(is.NotAfter); d < 364*24*time.Hour || d > 366*24*time.Hour {
		t.Fatalf("not_after %v: want the default validity of a year", is.NotAfter)
	}
	if is.CloudflareID == "" || is.Serial == "" || !KeyMatches(is.CertPEM, is.KeyPEM) {
		t.Fatalf("id %q serial %q", is.CloudflareID, is.Serial)
	}
}

func TestIssueAZoneCertificate(t *testing.T) {
	srv := fakeOriginCA(t, nil)
	defer srv.Close()
	o := OriginCA{API: srv.URL, TokenFile: tokenFile(t, testToken, 0o600), CheckOwner: anyOwner, ValidityDays: 90}
	is, err := o.Issue(context.Background(), ZoneNames("example.com"))
	if err != nil {
		t.Fatal(err)
	}
	c, err := parse(is.CertPEM)
	if err != nil || !slices.Equal(c.DNSNames, []string{"example.com", "*.example.com"}) {
		t.Fatalf("names %v: %v", c.DNSNames, err)
	}
	if d := time.Until(is.NotAfter); d < 89*24*time.Hour || d > 91*24*time.Hour {
		t.Fatalf("validity %v", d)
	}
}

func TestATokenOthersCanReadIsRefused(t *testing.T) {
	if os.PathSeparator != '/' {
		t.Skip("file modes are POSIX")
	}
	o := OriginCA{API: "http://127.0.0.1:1", TokenFile: tokenFile(t, testToken, 0o644), CheckOwner: anyOwner}
	if _, err := o.Issue(context.Background(), []string{"shop.example.com"}); !errors.Is(err, ErrBadToken) {
		t.Fatalf("got %v", err)
	}
	o = OriginCA{TokenFile: filepath.Join(t.TempDir(), "missing"), CheckOwner: anyOwner}
	if _, err := o.Issue(context.Background(), []string{"shop.example.com"}); !errors.Is(err, ErrNoToken) {
		t.Fatalf("got %v", err)
	}
	o = OriginCA{TokenFile: tokenFile(t, testToken, 0o600)} // default owner check: root only
	if _, err := o.Issue(context.Background(), []string{"shop.example.com"}); !errors.Is(err, ErrBadToken) && os.Getuid() != 0 {
		t.Fatalf("a token file not owned by root: %v", err)
	}
}

func TestRefusalsNeverCarryTheToken(t *testing.T) {
	srv := fakeOriginCA(t, nil)
	defer srv.Close()
	o := OriginCA{API: srv.URL, TokenFile: tokenFile(t, "a-wrong-token", 0o600), CheckOwner: anyOwner}
	_, err := o.Issue(context.Background(), []string{"shop.example.com"})
	if !errors.Is(err, ErrRefused) || strings.Contains(err.Error(), testToken) || strings.Contains(err.Error(), "wrong") {
		t.Fatalf("got %v", err)
	}
}

func TestACertificateForAnotherKeyIsRejected(t *testing.T) {
	other, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	srv := fakeOriginCA(t, func(*x509.CertificateRequest) any { return &other.PublicKey })
	defer srv.Close()
	o := OriginCA{API: srv.URL, TokenFile: tokenFile(t, testToken, 0o600), CheckOwner: anyOwner}
	if _, err := o.Issue(context.Background(), []string{"shop.example.com"}); !errors.Is(err, ErrInvalid) {
		t.Fatalf("got %v", err)
	}
}

func TestInvalidHostnames(t *testing.T) {
	o := OriginCA{TokenFile: "/nonexistent"}
	for _, h := range []string{"", "localhost", "-a.example.com", "a..example.com", "Shop.example.com", "*.com", "a.*.example.com", "*", "**.example.com"} {
		if _, err := o.Issue(context.Background(), []string{h}); err == nil || errors.Is(err, ErrNoToken) {
			t.Errorf("%q: %v", h, err)
		}
	}
	if _, err := o.Issue(context.Background(), []string{"example.com", "example.com"}); !errors.Is(err, ErrNames) {
		t.Errorf("a repeated name: %v", err)
	}
	if _, err := o.Issue(context.Background(), nil); !errors.Is(err, ErrNames) {
		t.Errorf("no name: %v", err)
	}
}
