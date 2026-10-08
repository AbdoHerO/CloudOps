// Package certs issues and keeps the certificates of CloudOps hostnames. V1 issues Cloudflare
// Origin CA certificates (approved decision 11: proxied hostnames, zones on Full (strict)): the
// private key and the CSR are made here and the key never leaves the server; Cloudflare signs the
// CSR with CloudOps' own narrow API token (Zone > SSL and Certificates > Edit), never CloudForge's.
//
// A managed domain (zone) gets one certificate for the zone and its first-level wildcard
// (example.com and *.example.com), shared by every application hostname it covers; a hostname
// deeper than that (a.b.example.com) gets a certificate of its own. See store.go for the layout.
package certs

import (
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"io"
	"io/fs"
	"net/http"
	"os"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
)

// Defaults.
const (
	Dir                 = "/etc/cloudops/certs"
	TokenFile           = "/etc/cloudops/cloudflare-token"
	CloudflareAPI       = "https://api.cloudflare.com/client/v4"
	DefaultValidityDays = 365 // renewed automatically RenewBefore days before it ends
	MaxNames            = 10
)

// Validities are the lifetimes Cloudflare's Origin CA accepts, in days.
var Validities = []int{7, 30, 90, 365, 730, 1095, 5475}

// Errors.
var (
	ErrNoToken  = errors.New("certs: no Cloudflare token (owner action: /etc/cloudops/cloudflare-token)")
	ErrBadToken = errors.New("certs: the token file must be a root-owned regular file, mode 0600")
	ErrRefused  = errors.New("certs: Cloudflare refused the request (check the token's zone and permission)")
	ErrInvalid  = errors.New("certs: the certificate returned does not match the key or the hostnames")
	ErrNames    = errors.New("certs: invalid certificate names")
)

var (
	hostnameRe = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
	idRe       = regexp.MustCompile(`^[0-9a-f]{1,64}$`)
)

// ValidName reports whether n is a hostname, or a wildcard one label above a hostname of at
// least two labels (*.example.com; never *.com).
func ValidName(n string) bool {
	if rest, ok := strings.CutPrefix(n, "*."); ok {
		return hostnameRe.MatchString(rest) && strings.Contains(rest, ".")
	}
	return hostnameRe.MatchString(n)
}

// Covers reports whether a certificate with these names serves hostname: an exact name, or a
// wildcard exactly one label above it (*.example.com covers shop.example.com, but neither
// example.com nor a.shop.example.com).
func Covers(names []string, hostname string) bool {
	for _, n := range names {
		if n == hostname {
			return true
		}
		if parent, ok := strings.CutPrefix(n, "*."); ok {
			if label, rest, found := strings.Cut(hostname, "."); found && label != "" && rest == parent {
				return true
			}
		}
	}
	return false
}

// InZone reports whether hostname is zone or a name under it.
func InZone(hostname, zone string) bool {
	return hostname == zone || strings.HasSuffix(hostname, "."+zone)
}

// OriginCA requests certificates from Cloudflare's Origin CA.
type OriginCA struct {
	API          string // default CloudflareAPI
	TokenFile    string // default TokenFile
	ValidityDays int    // default DefaultValidityDays; one of Validities
	Client       *http.Client
	// CheckOwner verifies the token file is root's (replaced in unit tests, which run unprivileged).
	CheckOwner func(fs.FileInfo) bool
}

// Issued is a new certificate and its key.
type Issued struct {
	CertPEM      []byte
	KeyPEM       []byte
	NotBefore    time.Time
	NotAfter     time.Time
	Serial       string
	CloudflareID string // Cloudflare's id of the certificate (for a later revocation), when given
}

func (o OriginCA) tokenPath() string {
	if o.TokenFile != "" {
		return o.TokenFile
	}
	return TokenFile
}

// TokenReady reports whether the token file is in place and well-formed (nothing is sent anywhere).
func (o OriginCA) TokenReady() error {
	_, err := o.token()
	return err
}

func (o OriginCA) token() (string, error) {
	path := o.tokenPath()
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

func (o OriginCA) validity() int {
	if slices.Contains(Validities, o.ValidityDays) {
		return o.ValidityDays
	}
	return DefaultValidityDays
}

// Issue makes a key and a CSR for names (hostnames and at most first-level wildcards) and has
// Cloudflare's Origin CA sign it. Nothing is written: Store.Install does that.
func (o OriginCA) Issue(ctx context.Context, names []string) (Issued, error) {
	if len(names) == 0 || len(names) > MaxNames {
		return Issued{}, ErrNames
	}
	for i, n := range names {
		if !ValidName(n) || slices.Index(names, n) != i {
			return Issued{}, ErrNames
		}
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
		Subject: pkix.Name{CommonName: names[0]}, DNSNames: names,
	}, key)
	if err != nil {
		return Issued{}, err
	}
	csrPEM := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE REQUEST", Bytes: csrDER})

	body, _ := json.Marshal(map[string]any{
		"hostnames": names, "request_type": "origin-ecc",
		"requested_validity": o.validity(), "csr": string(csrPEM),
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
			ID          string `json:"id"`
			Certificate string `json:"certificate"`
		} `json:"result"`
	}
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil || json.Unmarshal(raw, &answer) != nil || !answer.Success || resp.StatusCode != http.StatusOK {
		return Issued{}, ErrRefused // Cloudflare's message is not passed on
	}

	certPEM := []byte(answer.Result.Certificate)
	cert, err := Validate(certPEM, &key.PublicKey, names)
	if err != nil {
		return Issued{}, err
	}
	keyDER, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		return Issued{}, err
	}
	id := answer.Result.ID // Cloudflare's ids are decimal or hexadecimal digits; anything else is dropped
	if !idRe.MatchString(id) {
		id = ""
	}
	return Issued{
		CertPEM: certPEM, KeyPEM: pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER}),
		NotBefore: cert.NotBefore, NotAfter: cert.NotAfter, Serial: hex.EncodeToString(cert.SerialNumber.Bytes()),
		CloudflareID: id,
	}, nil
}

// Validate checks that certPEM is for pub, names every one of names and is valid now.
func Validate(certPEM []byte, pub *ecdsa.PublicKey, names []string) (*x509.Certificate, error) {
	cert, err := parse(certPEM)
	if err != nil {
		return nil, ErrInvalid
	}
	got, ok := cert.PublicKey.(*ecdsa.PublicKey)
	if !ok || !got.Equal(pub) {
		return nil, ErrInvalid
	}
	for _, n := range names {
		if !slices.Contains(cert.DNSNames, n) {
			return nil, ErrInvalid
		}
	}
	now := time.Now()
	if now.Before(cert.NotBefore.Add(-time.Hour)) || !now.Add(time.Hour).Before(cert.NotAfter) {
		return nil, ErrInvalid
	}
	return cert, nil
}

// parse decodes the first certificate of a PEM file.
func parse(certPEM []byte) (*x509.Certificate, error) {
	block, _ := pem.Decode(certPEM)
	if block == nil || block.Type != "CERTIFICATE" {
		return nil, ErrInvalid
	}
	return x509.ParseCertificate(block.Bytes)
}

// KeyMatches reports whether keyPEM is the private key of certPEM.
func KeyMatches(certPEM, keyPEM []byte) bool {
	cert, err := parse(certPEM)
	if err != nil {
		return false
	}
	block, _ := pem.Decode(keyPEM)
	if block == nil {
		return false
	}
	key, err := x509.ParseECPrivateKey(block.Bytes)
	if err != nil {
		return false
	}
	pub, ok := cert.PublicKey.(*ecdsa.PublicKey)
	return ok && pub.Equal(&key.PublicKey)
}
