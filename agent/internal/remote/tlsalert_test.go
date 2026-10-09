package remote

import (
	"crypto/tls"
	"errors"
	"fmt"
	"net/url"
	"testing"
)

func TestATLSRefusalPointsAtTheAccountID(t *testing.T) {
	err := &url.Error{Op: "Put", URL: "https://x.r2.cloudflarestorage.com", Err: fmt.Errorf("handshake: %w", tls.AlertError(40))}
	if got := classify(err); !errors.Is(got, ErrAccount) {
		t.Fatalf("classify(TLS alert) = %v, want ErrAccount", got)
	}
}
