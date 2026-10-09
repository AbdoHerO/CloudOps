package cfdns

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"testing"
)

const (
	testToken = "Zt0kenForMyshopOnly_abcdefghijkl"
	zoneID    = "0123456789abcdef0123456789abcdef"
)

// fakeCloudflare serves the few DNS API calls cfdns makes, for the zones a token reaches.
type fakeCloudflare struct {
	mu      sync.Mutex
	zones   []map[string]any // what the token reaches
	records map[string]map[string]any
	next    int
	calls   []string
}

func newFake(zones ...string) *fakeCloudflare {
	f := &fakeCloudflare{records: map[string]map[string]any{}}
	for i, z := range zones {
		id := zoneID
		if i > 0 {
			id = fmt.Sprintf("%032x", i)
		}
		f.zones = append(f.zones, map[string]any{"id": id, "name": z, "status": "active", "name_servers": []string{"ada.ns.cloudflare.com", "bob.ns.cloudflare.com"}})
	}
	return f
}

func (f *fakeCloudflare) add(typ, name, content string, managed bool) string {
	f.next++
	id := fmt.Sprintf("%032x", 1000+f.next)
	comment := ""
	if managed {
		comment = Marker
	}
	f.records[id] = map[string]any{"id": id, "type": typ, "name": name, "content": content, "proxied": true, "ttl": 1, "comment": comment}
	return id
}

func (f *fakeCloudflare) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls = append(f.calls, r.Method+" "+r.URL.Path)
	reply := func(code int, result any) {
		w.WriteHeader(code)
		_ = json.NewEncoder(w).Encode(map[string]any{"success": code < 300, "result": result,
			"errors":      []map[string]any{{"message": "secret-free? " + r.Header.Get("Authorization")}}, // a message that must never be passed on
			"result_info": map[string]any{"page": 1, "total_pages": 1, "total_count": len(f.zones)}})
	}
	if r.Header.Get("Authorization") != "Bearer "+testToken {
		reply(http.StatusForbidden, nil)
		return
	}
	parts := strings.Split(strings.Trim(r.URL.Path, "/"), "/")
	switch {
	case len(parts) == 1 && parts[0] == "zones":
		out := []map[string]any{}
		for _, z := range f.zones {
			if n := r.URL.Query().Get("name"); n == "" || n == z["name"] {
				out = append(out, z)
			}
		}
		reply(http.StatusOK, out)
	case len(parts) == 3 && parts[2] == "dns_records" && r.Method == http.MethodGet:
		out := []map[string]any{}
		for _, rec := range f.records {
			out = append(out, rec)
		}
		reply(http.StatusOK, out)
	case len(parts) == 3 && parts[2] == "dns_records" && r.Method == http.MethodPost:
		var body map[string]any
		_ = json.NewDecoder(r.Body).Decode(&body)
		id := f.add(body["type"].(string), body["name"].(string), body["content"].(string), body["comment"] == Marker)
		reply(http.StatusOK, f.records[id])
	case len(parts) == 4 && parts[2] == "dns_records":
		rec, ok := f.records[parts[3]]
		if !ok {
			reply(http.StatusNotFound, nil)
			return
		}
		switch r.Method {
		case http.MethodGet:
			reply(http.StatusOK, rec)
		case http.MethodPut:
			var body map[string]any
			b, _ := io.ReadAll(r.Body)
			_ = json.Unmarshal(b, &body)
			for k, v := range body {
				rec[k] = v
			}
			reply(http.StatusOK, rec)
		case http.MethodDelete:
			delete(f.records, parts[3])
			reply(http.StatusOK, map[string]any{"id": parts[3]})
		}
	default:
		reply(http.StatusNotFound, nil)
	}
}

func client(t *testing.T, f *fakeCloudflare) Client {
	t.Helper()
	srv := httptest.NewServer(f)
	t.Cleanup(srv.Close)
	return Client{API: srv.URL, Dir: t.TempDir(), tokens: map[string]string{"myshop.com": testToken}}
}

func TestVerifyAcceptsOnlyATokenForThisOneDomain(t *testing.T) {
	ctx := context.Background()
	c := client(t, newFake("myshop.com"))
	z, err := c.Verify(ctx, "myshop.com", testToken)
	if err != nil || z.ID != zoneID || z.Status != "active" || len(z.NameServers) != 2 {
		t.Fatalf("Verify = %+v, %v", z, err)
	}
	if _, err := c.Verify(ctx, "client.ma", testToken); !errors.Is(err, ErrZone) {
		t.Fatalf("another domain: %v, want ErrZone", err)
	}
	if _, err := client(t, newFake("myshop.com", "client.ma")).Verify(ctx, "myshop.com", testToken); !errors.Is(err, ErrBroad) {
		t.Fatalf("a token for two domains: %v, want ErrBroad", err)
	}
	if _, err := c.Verify(ctx, "myshop.com", "Wr0ngTokenButWellFormed_abcdefg"); !errors.Is(err, ErrRefused) {
		t.Fatalf("a refused token: %v, want ErrRefused", err)
	}
	for _, bad := range []string{"", "short", "with space inside the token value!!", strings.Repeat("a", 201)} {
		if _, err := c.Verify(ctx, "myshop.com", bad); !errors.Is(err, ErrToken) {
			t.Fatalf("token %q: %v, want ErrToken", bad, err)
		}
	}
}

func TestErrorsNeverCarryTheTokenOrCloudflaresMessage(t *testing.T) {
	ctx := context.Background()
	c := client(t, newFake("myshop.com", "client.ma"))
	_, err := c.Verify(ctx, "myshop.com", testToken)
	c2 := client(t, newFake("myshop.com"))
	_, err2 := c2.Verify(ctx, "myshop.com", "Wr0ngTokenButWellFormed_abcdefg")
	for _, e := range []error{err, err2} {
		if e == nil || strings.Contains(e.Error(), "Bearer") || strings.Contains(e.Error(), testToken) || strings.Contains(e.Error(), "secret-free") {
			t.Fatalf("error %v leaks", e)
		}
	}
}

func TestRecordsMarksWhatCloudOpsMade(t *testing.T) {
	f := newFake("myshop.com")
	f.add("A", "myshop.com", "51.170.131.166", true)
	f.add("MX", "myshop.com", "mail.example.net", false)
	f.add("PTR", "x.myshop.com", "ignored", false) // a type that is not shown
	c := client(t, f)
	recs, err := c.Records(context.Background(), "myshop.com")
	if err != nil || len(recs) != 2 {
		t.Fatalf("Records = %+v, %v", recs, err)
	}
	if recs[0].Type != "A" || !recs[0].Managed || recs[1].Type != "MX" || recs[1].Managed {
		t.Fatalf("Records = %+v", recs)
	}
	if _, err := c.Records(context.Background(), "client.ma"); !errors.Is(err, ErrNoToken) {
		t.Fatalf("a domain without a token: %v, want ErrNoToken", err)
	}
}

func TestAKeptTokenThatNowReachesMoreDomainsIsNotUsed(t *testing.T) {
	f := newFake("myshop.com", "client.ma") // widened at Cloudflare after it was connected
	f.add("A", "www.myshop.com", "51.170.131.166", true)
	c := client(t, f)
	if _, err := c.Records(context.Background(), "myshop.com"); !errors.Is(err, ErrBroad) {
		t.Fatalf("Records with a widened token: %v, want ErrBroad", err)
	}
	if _, _, err := c.Set(context.Background(), "myshop.com", Want{Name: "shop.myshop.com", Type: "A", Content: "51.170.131.166"}); !errors.Is(err, ErrBroad) {
		t.Fatalf("Set with a widened token: %v, want ErrBroad", err)
	}
	if _, err := c.Zone(context.Background(), "myshop.com"); !errors.Is(err, ErrBroad) {
		t.Fatalf("Zone with a widened token: %v, want ErrBroad", err)
	}
}

func TestSetCreatesUpdatesAndLeavesOtherRecordsAlone(t *testing.T) {
	ctx := context.Background()
	f := newFake("myshop.com")
	c := client(t, f)
	want := Want{Name: "www.myshop.com", Type: "A", Content: "51.170.131.166", Proxied: true}
	if _, action, err := c.Set(ctx, "myshop.com", want); err != nil || action != "created" {
		t.Fatalf("first Set = %q, %v", action, err)
	}
	if _, action, err := c.Set(ctx, "myshop.com", want); err != nil || action != "unchanged" {
		t.Fatalf("same Set = %q, %v", action, err)
	}
	want.Content = "51.170.131.167"
	if r, action, err := c.Set(ctx, "myshop.com", want); err != nil || action != "updated" || r.Content != "51.170.131.167" {
		t.Fatalf("changed Set = %+v %q, %v", r, action, err)
	}

	f.add("A", "shop.myshop.com", "203.0.113.9", false)
	if _, _, err := c.Set(ctx, "myshop.com", Want{Name: "shop.myshop.com", Type: "A", Content: "51.170.131.166", Proxied: true}); !errors.Is(err, ErrForeign) {
		t.Fatalf("someone else's record: %v, want ErrForeign", err)
	}
	f.add("CNAME", "blog.myshop.com", "ghs.example.net", false)
	if _, _, err := c.Set(ctx, "myshop.com", Want{Name: "blog.myshop.com", Type: "A", Content: "51.170.131.166", Proxied: true}); !errors.Is(err, ErrConflict) {
		t.Fatalf("a CNAME of the same name: %v, want ErrConflict", err)
	}
	for _, bad := range []Want{
		{Name: "www.client.ma", Type: "A", Content: "51.170.131.166"},
		{Name: "www.myshop.com", Type: "A", Content: "10.0.0.5"},
		{Name: "www.myshop.com", Type: "A", Content: "127.0.0.1"},
		{Name: "www.myshop.com", Type: "TXT", Content: "v=spf1 -all"},
		{Name: "www.myshop.com", Type: "CNAME", Content: "www.myshop.com"},
		{Name: "../myshop.com", Type: "A", Content: "51.170.131.166"},
	} {
		if _, _, err := c.Set(ctx, "myshop.com", bad); !errors.Is(err, ErrRecord) {
			t.Fatalf("Set(%+v) = %v, want ErrRecord", bad, err)
		}
	}
	for id, rec := range f.records {
		if rec["name"] == "shop.myshop.com" && rec["content"] != "203.0.113.9" {
			t.Fatalf("someone else's record %s was changed: %v", id, rec)
		}
	}
}

func TestDeleteRemovesOnlyCloudOpsRecords(t *testing.T) {
	ctx := context.Background()
	f := newFake("myshop.com")
	mine := f.add("A", "www.myshop.com", "51.170.131.166", true)
	theirs := f.add("MX", "myshop.com", "mail.example.net", false)
	c := client(t, f)
	if _, err := c.Delete(ctx, "myshop.com", theirs); !errors.Is(err, ErrForeign) {
		t.Fatalf("deleting someone else's record: %v, want ErrForeign", err)
	}
	if _, err := c.Delete(ctx, "myshop.com", mine); err != nil {
		t.Fatalf("Delete: %v", err)
	}
	if _, ok := f.records[theirs]; !ok || len(f.records) != 1 {
		t.Fatalf("records after delete: %v", f.records)
	}
	if _, err := c.Delete(ctx, "myshop.com", "not-an-id"); !errors.Is(err, ErrRecord) {
		t.Fatalf("a bad id: %v", err)
	}
}

func TestTokenFileMustBeRootOnly(t *testing.T) {
	if runtime.GOOS != "linux" {
		t.Skip("Unix file modes")
	}
	dir := t.TempDir()
	c := Client{Dir: dir, CheckOwner: func(os.FileInfo) bool { return true }}
	if err := c.HasToken("myshop.com"); !errors.Is(err, ErrNoToken) {
		t.Fatalf("no file: %v", err)
	}
	path := filepath.Join(dir, "myshop.com.token")
	if err := os.WriteFile(path, []byte(testToken+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := c.HasToken("myshop.com"); !errors.Is(err, ErrBadToken) {
		t.Fatalf("mode 0644: %v, want ErrBadToken", err)
	}
	if err := os.Chmod(path, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := c.HasToken("myshop.com"); err != nil {
		t.Fatalf("mode 0600: %v", err)
	}
	if got := c.Connected(); len(got) != 1 || got[0] != "myshop.com" {
		t.Fatalf("Connected = %v", got)
	}
	notRoot := Client{Dir: dir, CheckOwner: func(os.FileInfo) bool { return false }}
	if err := notRoot.HasToken("myshop.com"); !errors.Is(err, ErrBadToken) {
		t.Fatalf("not root's: %v, want ErrBadToken", err)
	}
	if err := os.Symlink(path, filepath.Join(dir, "client.ma.token")); err != nil {
		t.Fatal(err)
	}
	if err := c.HasToken("client.ma"); !errors.Is(err, ErrBadToken) {
		t.Fatalf("a symlink: %v, want ErrBadToken", err)
	}
}
