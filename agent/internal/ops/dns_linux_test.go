//go:build linux

package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"io/fs"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/cfdns"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

const (
	dnsToken  = "Zt0kenForMyshopOnly_abcdefghijkl"
	dnsZoneID = "0123456789abcdef0123456789abcdef"
)

// cloudflareDNS is a small Cloudflare DNS API for one zone, reached only with dnsToken.
type cloudflareDNS struct {
	mu      sync.Mutex
	zones   []string
	records map[string]map[string]any
	n       int
}

func (c *cloudflareDNS) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	c.mu.Lock()
	defer c.mu.Unlock()
	reply := func(code int, result any) {
		w.WriteHeader(code)
		_ = json.NewEncoder(w).Encode(map[string]any{"success": code < 300, "result": result, "result_info": map[string]any{"total_pages": 1, "total_count": len(c.zones)}})
	}
	if r.Header.Get("Authorization") != "Bearer "+dnsToken {
		reply(http.StatusForbidden, nil)
		return
	}
	parts := strings.Split(strings.Trim(r.URL.Path, "/"), "/")
	switch {
	case len(parts) == 1:
		out := []map[string]any{}
		for i, z := range c.zones {
			if n := r.URL.Query().Get("name"); n == "" || n == z {
				out = append(out, map[string]any{"id": fmt.Sprintf("%032x", i+0x0123456789abcdef), "name": z, "status": "active", "name_servers": []string{"ada.ns.cloudflare.com", "bob.ns.cloudflare.com"}})
			}
		}
		if len(out) > 0 && out[0]["name"] == "myshop.com" {
			out[0]["id"] = dnsZoneID
		}
		reply(http.StatusOK, out)
	case len(parts) == 3 && r.Method == http.MethodGet:
		out := []map[string]any{}
		for _, rec := range c.records {
			out = append(out, rec)
		}
		reply(http.StatusOK, out)
	case len(parts) == 3 && r.Method == http.MethodPost:
		var body map[string]any
		_ = json.NewDecoder(r.Body).Decode(&body)
		c.n++
		id := fmt.Sprintf("%032x", 500+c.n)
		body["id"] = id
		c.records[id] = body
		reply(http.StatusOK, body)
	case len(parts) == 4:
		rec, ok := c.records[parts[3]]
		if !ok {
			reply(http.StatusNotFound, nil)
			return
		}
		if r.Method == http.MethodDelete {
			delete(c.records, parts[3])
			reply(http.StatusOK, map[string]any{"id": parts[3]})
			return
		}
		reply(http.StatusOK, rec)
	default:
		reply(http.StatusNotFound, nil)
	}
}

func dnsDeps(t *testing.T, cf *cloudflareDNS) (*Deps, string) {
	t.Helper()
	root := t.TempDir()
	var o contracts.Ownership
	o.Owned.PathPrefixes = []string{root + "/"}
	o.Denied.PathPrefixes = []string{"/etc/nginx/"}
	own, err := ownership.New(o)
	if err != nil {
		t.Fatal(err)
	}
	srv := httptest.NewServer(cf)
	t.Cleanup(srv.Close)
	c := config.Defaults()
	c.StateDir = root + "/state"
	return &Deps{Config: c, FS: fsx.FS{Own: own}, KeepOwner: true,
		DNS: cfdns.Client{API: srv.URL, Dir: root + "/dns", CheckOwner: func(fs.FileInfo) bool { return true }}}, root
}

func dnsCall(t *testing.T, h Handler, op string, params map[string]any) (map[string]any, *protocol.Error) {
	t.Helper()
	raw, _ := json.Marshal(params)
	res, perr := h(context.Background(), Call{ID: "t", Caller: audit.Caller{Role: "panel"}, Params: raw})
	if perr != nil {
		return nil, perr
	}
	b, _ := json.Marshal(res)
	set, err := contracts.Load()
	must(t, err)
	inst, err := contracts.DecodeInstance(b)
	must(t, err)
	if err := set.ValidateResult(op, inst); err != nil {
		t.Fatalf("%s result breaks its contract: %v: %s", op, err, b)
	}
	if strings.Contains(string(b), dnsToken) {
		t.Fatalf("%s returned the token: %s", op, b)
	}
	var m map[string]any
	must(t, json.Unmarshal(b, &m))
	return m, nil
}

func TestDNSConnectKeepsTheTokenRootOnlyAndNeverReturnsIt(t *testing.T) {
	cf := &cloudflareDNS{zones: []string{"myshop.com"}, records: map[string]map[string]any{}}
	d, root := dnsDeps(t, cf)

	if _, perr := dnsCall(t, d.dnsZoneConnect, "dns.zone.connect", map[string]any{"zone": "myshop.com", "token": "Wr0ngTokenButWellFormed_abcdefg"}); perr == nil || perr.Code != protocol.CodeOperationFailed {
		t.Fatalf("a refused token: %v", perr)
	}
	if _, err := os.Stat(root + "/dns/myshop.com.token"); err == nil {
		t.Fatal("a refused token was kept")
	}
	res, perr := dnsCall(t, d.dnsZoneConnect, "dns.zone.connect", map[string]any{"zone": "myshop.com", "token": dnsToken})
	if perr != nil || res["zone_id"] != dnsZoneID {
		t.Fatalf("connect = %v, %v", res, perr)
	}
	fi, err := os.Stat(root + "/dns/myshop.com.token")
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("token file: %v %v", fi, err)
	}
	if di, err := os.Stat(root + "/dns"); err != nil || di.Mode().Perm() != 0o700 {
		t.Fatalf("token folder: %v %v", di, err)
	}

	broad := &cloudflareDNS{zones: []string{"myshop.com", "client.ma"}, records: map[string]map[string]any{}}
	d2, root2 := dnsDeps(t, broad)
	if _, perr := dnsCall(t, d2.dnsZoneConnect, "dns.zone.connect", map[string]any{"zone": "myshop.com", "token": dnsToken}); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a token for two domains: %v", perr)
	}
	if _, err := os.Stat(root2 + "/dns/myshop.com.token"); err == nil {
		t.Fatal("a too broad token was kept")
	}

	st, perr := dnsCall(t, d.dnsZoneStatus, "dns.zone.status", map[string]any{"zones": []string{"myshop.com", "client.ma"}})
	zones, _ := st["zones"].([]any)
	if perr != nil || len(zones) != 2 || zones[0].(map[string]any)["token"] != "ok" || zones[1].(map[string]any)["token"] != "missing" {
		t.Fatalf("status = %v, %v", st, perr)
	}
	if res, perr := dnsCall(t, d.dnsZoneDisconnect, "dns.zone.disconnect", map[string]any{"zone": "myshop.com"}); perr != nil || res["removed"] != true {
		t.Fatalf("disconnect = %v, %v", res, perr)
	}
	if _, err := os.Stat(root + "/dns/myshop.com.token"); err == nil {
		t.Fatal("the token is still there")
	}
}

func TestDNSRecordsChangeOnlyWhatCloudOpsMade(t *testing.T) {
	cf := &cloudflareDNS{zones: []string{"myshop.com"}, records: map[string]map[string]any{
		"00000000000000000000000000000abc": {"id": "00000000000000000000000000000abc", "type": "MX", "name": "myshop.com", "content": "mail.example.net", "proxied": false, "ttl": 1, "comment": ""},
	}}
	d, _ := dnsDeps(t, cf)
	if _, perr := dnsCall(t, d.dnsRecordsList, "dns.records.list", map[string]any{"zone": "myshop.com"}); perr == nil || perr.Code != protocol.CodePreconditionFailed {
		t.Fatalf("records before connecting: %v", perr)
	}
	if _, perr := dnsCall(t, d.dnsZoneConnect, "dns.zone.connect", map[string]any{"zone": "myshop.com", "token": dnsToken}); perr != nil {
		t.Fatal(perr)
	}
	set, perr := dnsCall(t, d.dnsRecordSet, "dns.record.set", map[string]any{"zone": "myshop.com", "name": "www.myshop.com", "type": "A", "content": "51.170.131.166", "proxied": true})
	if perr != nil || set["action"] != "created" {
		t.Fatalf("set = %v, %v", set, perr)
	}
	list, perr := dnsCall(t, d.dnsRecordsList, "dns.records.list", map[string]any{"zone": "myshop.com"})
	records, _ := list["records"].([]any)
	if perr != nil || len(records) != 2 {
		t.Fatalf("list = %v, %v", list, perr)
	}
	if _, perr := dnsCall(t, d.dnsRecordDelete, "dns.record.delete", map[string]any{"zone": "myshop.com", "id": "00000000000000000000000000000abc"}); perr == nil || perr.Code != protocol.CodeConflict {
		t.Fatalf("deleting someone else's record: %v", perr)
	}
	id := set["record"].(map[string]any)["id"].(string)
	if _, perr := dnsCall(t, d.dnsRecordDelete, "dns.record.delete", map[string]any{"zone": "myshop.com", "id": id}); perr != nil {
		t.Fatalf("delete = %v", perr)
	}
	if _, perr := dnsCall(t, d.dnsRecordSet, "dns.record.set", map[string]any{"zone": "myshop.com", "name": "www.client.ma", "type": "A", "content": "51.170.131.166", "proxied": true}); perr == nil || perr.Code != protocol.CodeInvalidParams {
		t.Fatalf("a record outside the domain: %v", perr)
	}
}
