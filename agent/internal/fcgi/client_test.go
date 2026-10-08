//go:build linux

package fcgi

import (
	"context"
	"net"
	"net/http"
	"net/http/fcgi"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// The client is tested against Go's own FastCGI server implementation.
func serve(t *testing.T, h http.HandlerFunc) string {
	t.Helper()
	sock := filepath.Join(t.TempDir(), "fpm.sock")
	l, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = l.Close() })
	go func() { _ = fcgi.Serve(l, h) }()
	return sock
}

func params(uri string) map[string]string {
	return map[string]string{
		"GATEWAY_INTERFACE": "CGI/1.1", "REQUEST_METHOD": "GET", "REQUEST_URI": uri, "SCRIPT_NAME": "/index.php",
		"SCRIPT_FILENAME": "/srv/app/index.php", "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "app.example.com",
		"SERVER_PORT": "80", "HTTP_HOST": "app.example.com", "QUERY_STRING": "", "REMOTE_ADDR": "127.0.0.1",
		"SERVER_SOFTWARE": "cloudops-agent", "LONG_PARAM": strings.Repeat("x", 300),
	}
}

func TestGetOK(t *testing.T) {
	var seen *http.Request
	sock := serve(t, func(w http.ResponseWriter, r *http.Request) {
		seen = r
		w.Header().Set("X-Test", "yes")
		_, _ = w.Write([]byte("ok\n"))
	})
	resp, err := Get(context.Background(), sock, params("/up"), 5*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	if resp.Status != 200 || string(resp.Body) != "ok\n" || resp.Header.Get("X-Test") != "yes" {
		t.Fatalf("got %+v body %q", resp, resp.Body)
	}
	if seen.URL.Path != "/up" || seen.Host != "app.example.com" {
		t.Fatalf("request seen by the server: %s %s", seen.Host, seen.URL)
	}
}

func TestGetStatus(t *testing.T) {
	sock := serve(t, func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusInternalServerError)
		_, _ = w.Write([]byte("broken"))
	})
	resp, err := Get(context.Background(), sock, params("/up"), 5*time.Second)
	if err != nil {
		t.Fatal(err)
	}
	if resp.Status != 500 {
		t.Fatalf("status %d, want 500", resp.Status)
	}
}

func TestGetUnreachable(t *testing.T) {
	if _, err := Get(context.Background(), "/nonexistent/fpm.sock", params("/"), time.Second); err == nil {
		t.Fatal("no error for a missing socket")
	}
}
