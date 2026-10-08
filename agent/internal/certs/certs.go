// Package certs issues certificates for CloudOps hostnames. V1 issues Cloudflare Origin CA
// certificates (approved decision 11: proxied hostnames, zones on Full (strict)): the private key
// and the CSR are made here and the key never leaves the server; Cloudflare signs the CSR with
// CloudOps' own narrow API token (Zone > SSL and Certificates > Edit), never CloudForge's.
//
//	/etc/cloudops/certs/<hostname>/key.pem    root 0600
//	/etc/cloudops/certs/<hostname>/cert.pem   root 0644
package certs

import (
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net/http"
	"os"
	"regexp"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
)

// Defaults.
const (
	Dir           = "/etc/cloudops/certs"
	TokenFile     = "/etc/cloudops/cloudflare-token"
	CloudflareAPI = "https://api.cloudflare.com/client/v4"
	ValidityDays  = 5475 // 15 years, the Origin CA maximum
)

// Errors.
var (
	ErrNoToken  = errors.New("certs: no Cloudflare token (owner action: /etc/cloudops/cloudflare-token)")
	ErrBadToken = errors.New("certs: the token file must be a root-owned regular file, mode 0600")
	ErrRefused  = errors.New("certs: Cloudflare refused the request (check the token's zone and permission)")
	ErrInvalid  = errors.New("certs: the certificate returned does not match the key or the hostname")
)

var hostnameRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)

// OriginCA requests certificates from Cloudflare's Origin CA.
type OriginCA struct {
	API       string // default CloudflareAPI
	TokenFile string // default TokenFile
	Client    *http.Client
	// CheckOwner verifies the token file is root's (replaced in unit tests, which run unprivileged).
	CheckOwner func(fs.FileInfo) bool
}

// Issued is a new certificate and its key.
type Issued struct {
	CertPEM  []byte
	KeyPEM   []byte
	NotAfter time.Time
}

func (o OriginCA) token() (string, error) {
	path := TokenFile
	if o.TokenFile != "" {
		path = o.TokenFile
	}
	fi, err := os.Lstat(path)
	if errors.Is(err, fs.ErrNotExist) {
		return "", ErrNoToken
	}
	if err != nil {
		return "", err
	}
	owner := o.CheckOwner
	if owner == nil {
		owner = rootOwned
	}
	if !fi.Mode().IsRegular() || fi.Mode().Perm()&0o077 != 0 || !owner(fi) {
		return "", ErrBadToken
	}
	b, err := fsx.ReadNoFollow(path, 4096)
	if err != nil {
		return "", err
	}
	t := strings.TrimSpace(string(b))
	if t == "" || strings.ContainsAny(t, " \t\r\n") {
		return "", ErrBadToken
	}
	return t, nil
}

// Issue makes a key and a CSR for hostname and has Cloudflare's Origin CA sign it.
func (o OriginCA) Issue(ctx context.Context, hostname string) (Issued, error) {
	if !hostnameRe.MatchString(hostname) {
		return Issued{}, errors.New("certs: invalid hostname")
	}
	token, err := o.token()
	if err != nil {
		return Issued{}, err
	}
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return Issued{}, err
	}
	csrDER, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{
		Subject: pkix.Name{CommonName: hostname}, DNSNames: []string{hostname},
	}, key)
	if err != nil {
		return Issued{}, err
	}
	csrPEM := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE REQUEST", Bytes: csrDER})

	body, _ := json.Marshal(map[string]any{
		"hostnames": []string{hostname}, "request_type": "origin-ecc",
		"requested_validity": ValidityDays, "csr": string(csrPEM),
	})
	api := CloudflareAPI
	if o.API != "" {
		api = o.API
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, api+"/certificates", bytes.NewReader(body))
	if err != nil {
		return Issued{}, err
	}
	req.Header.Set("Authorization", "Bearer "+token)
	req.Header.Set("Content-Type", "application/json")
	client := o.Client
	if client == nil {
		client = &http.Client{Timeout: 60 * time.Second}
	}
	resp, err := client.Do(req)
	if err != nil {
		return Issued{}, errors.New("certs: Cloudflare could not be reached")
	}
	defer func() { _ = resp.Body.Close() }()
	var answer struct {
		Success bool `json:"success"`
		Result  struct {
			Certificate string `json:"certificate"`
		} `json:"result"`
	}
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil || json.Unmarshal(raw, &answer) != nil || !answer.Success || resp.StatusCode != http.StatusOK {
		return Issued{}, ErrRefused // Cloudflare's message is not passed on
	}

	cert, err := Validate([]byte(answer.Result.Certificate), &key.PublicKey, hostname)
	if err != nil {
		return Issued{}, err
	}
	keyDER, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		return Issued{}, err
	}
	return Issued{
		CertPEM:  []byte(answer.Result.Certificate),
		KeyPEM:   pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER}),
		NotAfter: cert.NotAfter,
	}, nil
}

// Validate checks that certPEM is for pub and hostname and is currently valid.
func Validate(certPEM []byte, pub *ecdsa.PublicKey, hostname string) (*x509.Certificate, error) {
	block, _ := pem.Decode(certPEM)
	if block == nil || block.Type != "CERTIFICATE" {
		return nil, ErrInvalid
	}
	cert, err := x509.ParseCertificate(block.Bytes)
	if err != nil {
		return nil, ErrInvalid
	}
	got, ok := cert.PublicKey.(*ecdsa.PublicKey)
	if !ok || !got.Equal(pub) {
		return nil, ErrInvalid
	}
	if cert.VerifyHostname(hostname) != nil {
		return nil, ErrInvalid
	}
	now := time.Now()
	if now.Before(cert.NotBefore.Add(-time.Hour)) || now.After(cert.NotAfter) {
		return nil, ErrInvalid
	}
	return cert, nil
}

// Paths of a hostname's certificate and key.
func Paths(dir, hostname string) (cert, key string) {
	if dir == "" {
		dir = Dir
	}
	return dir + "/" + hostname + "/cert.pem", dir + "/" + hostname + "/key.pem"
}

// Store writes the key (0600) and the certificate (0644), root-owned, atomically.
func Store(f fsx.FS, dir, hostname string, is Issued, uid, gid int) error {
	if !hostnameRe.MatchString(hostname) {
		return errors.New("certs: invalid hostname")
	}
	if dir == "" {
		dir = Dir
	}
	if err := f.MkdirAll(dir, 0o755, uid, gid); err != nil {
		return err
	}
	if err := f.MkdirAll(dir+"/"+hostname, 0o750, uid, gid); err != nil {
		return err
	}
	certPath, keyPath := Paths(dir, hostname)
	if err := f.WriteFileAtomic(keyPath, is.KeyPEM, 0o600, uid, gid); err != nil {
		return fmt.Errorf("certs: key: %w", err)
	}
	return f.WriteFileAtomic(certPath, is.CertPEM, 0o644, uid, gid)
}
