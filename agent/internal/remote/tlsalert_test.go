package remote

import (
	"crypto/tls"
	"errors"
	"fmt"
	"net"
	"net/url"
	"testing"
)

func TestATLSRefusalPointsAtTheAccountID(t *testing.T) {
	remoteAlert := &url.Error{Op: "Put", URL: "https://x.r2.cloudflarestorage.com", Err: &net.OpError{Op: "remote error", Err: errors.New("tls: handshake failure")}}
	quic := &url.Error{Op: "Put", URL: "https://x.r2.cloudflarestorage.com", Err: fmt.Errorf("handshake: %w", tls.AlertError(40))}
	for _, err := range []error{remoteAlert, quic} {
		if got := classify(err); !errors.Is(got, ErrAccount) {
			t.Fatalf("classify(%v) = %v, want ErrAccount", err, got)
		}
	}
	dial := &url.Error{Op: "Put", URL: "https://x.r2.cloudflarestorage.com", Err: &net.OpError{Op: "dial", Err: errors.New("connection refused")}}
	if got := classify(dial); !errors.Is(got, ErrUnreachable) {
		t.Fatalf("a refused connection: %v, want ErrUnreachable", got)
	}
}
