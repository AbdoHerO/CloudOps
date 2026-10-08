package certs

import (
	"testing"
	"time"
)

func TestCovers(t *testing.T) {
	zone := ZoneNames("example.com")
	for host, want := range map[string]bool{
		"example.com":           true, // the apex, named explicitly
		"shop.example.com":      true, // one label under the wildcard
		"www.example.com":       true,
		"a.shop.example.com":    false, // a wildcard covers exactly one label
		"example.org":           false,
		"badexample.com":        false,
		"shop.example.com.evil": false,
	} {
		if Covers(zone, host) != want {
			t.Errorf("%s: covered %v", host, !want)
		}
	}
	if !Covers([]string{"a.shop.example.com"}, "a.shop.example.com") || Covers([]string{"a.shop.example.com"}, "shop.example.com") {
		t.Error("a hostname certificate covers exactly its name")
	}
}

func TestInZone(t *testing.T) {
	for host, want := range map[string]bool{
		"example.com": true, "shop.example.com": true, "a.b.example.com": true,
		"badexample.com": false, "example.com.evil.org": false,
	} {
		if InZone(host, "example.com") != want {
			t.Errorf("%s: in zone %v", host, !want)
		}
	}
}

func TestValidNamesAndCertNames(t *testing.T) {
	for n, want := range map[string]bool{"example.com": true, "*.example.com": true, "*.shop.example.com": true, "*.com": false, "*": false, "a.*.example.com": false} {
		if ValidName(n) != want {
			t.Errorf("%q: valid %v", n, !want)
		}
	}
	for n, want := range map[string]bool{"zone-example.com": true, "host-a.b.example.com": true, "zone-*.example.com": false, "example.com": false, "zone-../x": false} {
		if ValidCertName(n) != want {
			t.Errorf("%q: valid cert name %v", n, !want)
		}
	}
}

func TestNeedsRenewal(t *testing.T) {
	now := time.Date(2026, 10, 8, 12, 0, 0, 0, time.UTC)
	c := Cert{NotAfter: now.AddDate(0, 0, 40)}
	if NeedsRenewal(c, now, 30*24*time.Hour) {
		t.Error("40 days left, 30-day window: not due")
	}
	if !NeedsRenewal(c, now, 45*24*time.Hour) || !NeedsRenewal(Cert{NotAfter: now.Add(-time.Hour)}, now, 0) {
		t.Error("inside the window, or expired: due")
	}
}
