package ops

import (
	"crypto/sha256"
	"encoding/base64"
	"strings"
	"testing"
)

// GitHub's published SSH host key fingerprints
// (docs.github.com, "GitHub's SSH key fingerprints").
var githubFingerprints = map[string]string{
	"ssh-ed25519":         "SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU",
	"ecdsa-sha2-nistp256": "SHA256:p2QAMXNIC1TJYWeIOttrVc98/R1BUFWu3/LiyKgUfQM",
	"ssh-rsa":             "SHA256:uNiVztksCsDhcc0u9e8BujQXVUpKZIDTMczCvj3tD2s",
}

func TestGitHubKnownHostsFingerprints(t *testing.T) {
	lines := strings.Split(strings.TrimSpace(GitHubKnownHosts), "\n")
	if len(lines) != len(githubFingerprints) {
		t.Fatalf("%d keys pinned, want %d", len(lines), len(githubFingerprints))
	}
	for _, line := range lines {
		f := strings.Fields(line)
		if len(f) != 3 || f[0] != "github.com" {
			t.Fatalf("malformed known_hosts line %q", line)
		}
		blob, err := base64.StdEncoding.DecodeString(f[2])
		if err != nil {
			t.Fatal(err)
		}
		sum := sha256.Sum256(blob)
		got := "SHA256:" + strings.TrimRight(base64.StdEncoding.EncodeToString(sum[:]), "=")
		if got != githubFingerprints[f[1]] {
			t.Errorf("%s: fingerprint %s, want %s", f[1], got, githubFingerprints[f[1]])
		}
	}
}

func TestPlaceholderHasOneSlugVerb(t *testing.T) {
	if strings.Count(placeholderPHP, "%") != 1 {
		t.Fatal("placeholderPHP must contain exactly one format verb")
	}
}
