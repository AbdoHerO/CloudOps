//go:build linux

package nginx

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"math/big"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// TestRenderedHTTPSSiteIsValidNginx runs the server's own nginx -t on a rendered HTTPS site, in a
// throwaway configuration on high loopback ports (nginx -t binds them briefly; no live file is used).
func TestRenderedHTTPSSiteIsValidNginx(t *testing.T) {
	if _, err := os.Stat(Binary); err != nil {
		t.Skip("nginx is not installed here")
	}
	dir := t.TempDir()
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tmpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "shop.example.com"},
		DNSNames: []string{"shop.example.com", "*.shop.example.com", "a.b.shop.example.com"}, NotBefore: time.Now(), NotAfter: time.Now().Add(time.Hour)}
	der, _ := x509.CreateCertificate(rand.Reader, tmpl, tmpl, &key.PublicKey, key)
	keyDER, _ := x509.MarshalECPrivateKey(key)
	for _, name := range []string{"zone-shop.example.com", "host-a.b.shop.example.com"} {
		v := filepath.Join(dir, "certs", name, "v20261008T120000Z")
		_ = os.MkdirAll(v, 0o700)
		_ = os.WriteFile(filepath.Join(v, "cert.pem"), pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), 0o644)
		_ = os.WriteFile(filepath.Join(v, "key.pem"), pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: keyDER}), 0o600)
		_ = os.Symlink("v20261008T120000Z", filepath.Join(dir, "certs", name, "live"))
	}
	_ = os.MkdirAll(filepath.Join(dir, "logs"), 0o755)
	params, _ := os.ReadFile("/etc/nginx/fastcgi_params")
	_ = os.WriteFile(filepath.Join(dir, "fastcgi_params"), params, 0o644)
	_ = os.WriteFile(filepath.Join(dir, "realip.conf"), RealIPConfig(), 0o644)

	p := tlsShop
	p.LogDir, p.CertDir = filepath.Join(dir, "logs"), filepath.Join(dir, "certs")
	site, err := RenderSite(p)
	if err != nil {
		t.Fatal(err)
	}
	// nginx -t binds the listen addresses: an unprivileged test uses high loopback ports.
	site = []byte(strings.NewReplacer(
		RealIPConf, filepath.Join(dir, "realip.conf"),
		"listen 80;", "listen 127.0.0.1:18080;", "listen [::]:80;", "listen [::1]:18080;",
		"listen 443 ssl http2;", "listen 127.0.0.1:18443 ssl http2;", "listen [::]:443 ssl http2;", "listen [::1]:18443 ssl http2;",
	).Replace(string(site)))
	// The HTTPS default site goes with the first HTTPS site: both must load together.
	site = append(site, []byte(strings.NewReplacer(
		"listen 443 ssl http2 default_server;", "listen 127.0.0.1:18443 ssl http2 default_server;",
		"listen [::]:443 ssl http2 default_server;", "listen [::1]:18443 ssl http2 default_server;",
	).Replace(HTTPSDefaultContent))...)
	_ = os.WriteFile(filepath.Join(dir, "site.conf"), site, 0o644)
	conf := "pid " + filepath.Join(dir, "nginx.pid") + ";\nerror_log " + filepath.Join(dir, "error.log") + ";\n" +
		"events {}\nhttp {\n    access_log off;\n    client_body_temp_path " + dir + ";\n    proxy_temp_path " + dir + ";\n" +
		"    fastcgi_temp_path " + dir + ";\n    uwsgi_temp_path " + dir + ";\n    scgi_temp_path " + dir + ";\n" +
		"    include " + filepath.Join(dir, "site.conf") + ";\n}\n"
	_ = os.WriteFile(filepath.Join(dir, "nginx.conf"), []byte(conf), 0o644)

	out, err := exec.Command(Binary, "-t", "-q", "-p", dir, "-c", filepath.Join(dir, "nginx.conf")).CombinedOutput()
	if err != nil {
		t.Fatalf("nginx -t rejected the rendered HTTPS site: %v\n%s\n%s", err, out, site)
	}
}
