// Package cfdns reads and changes the DNS records of a managed domain through Cloudflare (M4),
// with a token the owner made for that one domain (Zone > DNS > Edit, restricted to the zone).
// CloudOps never creates a token and never uses CloudForge's: a token that reaches more than its
// domain is refused, so no credential on the server is broader than one zone.
//
// Tokens are kept root-only (/etc/cloudops/dns/<zone>.token, 0600) and never leave the server:
// they are not returned, logged or put in an error, and Cloudflare's own messages are not passed
// on. CloudOps changes only the records it created (comment "cloudops"); a record made by anyone
// else is shown, never modified or deleted.
package cfdns

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net/http"
	"net/netip"
	"os"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
)

// Defaults.
const (
	Dir           = "/etc/cloudops/dns"
	CloudflareAPI = "https://api.cloudflare.com/client/v4"
	// Marker is the comment of every record CloudOps creates; only those are ever changed.
	Marker     = "cloudops"
	MaxRecords = 500
)

// Types are the record types shown; Settable the ones CloudOps creates (a website's address).
var (
	Types    = []string{"A", "AAAA", "CNAME", "TXT", "MX", "CAA", "NS", "SRV"}
	Settable = []string{"A", "AAAA", "CNAME"}
)

// Errors. None contains a token or a Cloudflare message.
var (
	ErrNoToken     = errors.New("no Cloudflare DNS token for this domain")
	ErrBadToken    = errors.New("the DNS token file must be a root-owned regular file, mode 0600")
	ErrToken       = errors.New("the token is not a Cloudflare API token")
	ErrRefused     = errors.New("the Cloudflare API refused the request (check the token: Zone > DNS > Edit, for this domain only)")
	ErrUnreachable = errors.New("the Cloudflare API could not be reached")
	ErrZone        = errors.New("the token does not reach this domain on Cloudflare")
	ErrBroad       = errors.New("the token reaches more than this domain: make one restricted to this domain only")
	ErrForeign     = errors.New("this record was not made by CloudOps: change it in Cloudflare")
	ErrConflict    = errors.New("another record already uses this name")
	ErrRecord      = errors.New("invalid DNS record")
	ErrNotFound    = errors.New("no such record")
)

var (
	zoneRe     = regexp.MustCompile(`^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$`)
	tokenRe    = regexp.MustCompile(`^[A-Za-z0-9_-]{20,200}$`)
	idRe       = regexp.MustCompile(`^[0-9a-f]{32}$`)
	hostnameRe = zoneRe
)

// Zone is a domain as Cloudflare describes it.
type Zone struct {
	ID          string   `json:"zone_id"`
	Name        string   `json:"zone"`
	Status      string   `json:"status"` // active, pending, initializing, moved, deleted, deactivated
	NameServers []string `json:"name_servers"`
}

// Record is one DNS record. Managed: CloudOps created it (and may change it).
type Record struct {
	ID      string `json:"id"`
	Type    string `json:"type"`
	Name    string `json:"name"`
	Content string `json:"content"`
	Proxied bool   `json:"proxied"`
	TTL     int    `json:"ttl"`
	Managed bool   `json:"managed"`
}

// Client talks to Cloudflare's DNS API with the zone tokens kept in Dir.
type Client struct {
	API  string       // default CloudflareAPI
	Dir  string       // default Dir
	HTTP *http.Client // default: 30 s timeout
	// CheckOwner verifies a token file is root's (replaced in unit tests, which run unprivileged).
	CheckOwner func(fs.FileInfo) bool

	tokens map[string]string // unit tests on systems without Unix modes: zone -> token
}

// ValidZone reports whether zone is a domain name CloudOps accepts (two labels at least).
func ValidZone(zone string) bool {
	return zoneRe.MatchString(zone) && strings.Contains(zone, ".") && len(zone) <= 253
}

// ValidToken reports whether t looks like a Cloudflare API token (nothing is sent anywhere).
func ValidToken(t string) bool { return tokenRe.MatchString(t) }

// ValidID reports whether id is a Cloudflare record id.
func ValidID(id string) bool { return idRe.MatchString(id) }

// InZone reports whether name is zone or a name under it.
func InZone(name, zone string) bool { return name == zone || strings.HasSuffix(name, "."+zone) }

func (c Client) dir() string {
	if c.Dir != "" {
		return c.Dir
	}
	return Dir
}

// DirPath is the folder of the tokens.
func (c Client) DirPath() string { return c.dir() }

// TokenPath is where the token of zone is kept.
func (c Client) TokenPath(zone string) string { return c.dir() + "/" + zone + ".token" }

// Connected lists the domains with a token on the server (the files are not checked here).
func (c Client) Connected() []string {
	entries, err := os.ReadDir(c.dir())
	if err != nil {
		return []string{}
	}
	out := []string{}
	for _, e := range entries {
		if zone, ok := strings.CutSuffix(e.Name(), ".token"); ok && ValidZone(zone) {
			out = append(out, zone)
		}
	}
	slices.Sort(out)
	return out
}

// HasToken reports whether zone has a usable token file.
func (c Client) HasToken(zone string) error {
	_, err := c.token(zone)
	return err
}

func (c Client) token(zone string) (string, error) {
	if !ValidZone(zone) {
		return "", ErrRecord
	}
	if c.tokens != nil {
		if t, ok := c.tokens[zone]; ok {
			return t, nil
		}
		return "", ErrNoToken
	}
	path := c.TokenPath(zone)
	fi, err := os.Lstat(path)
	if errors.Is(err, fs.ErrNotExist) {
		return "", ErrNoToken
	}
	if err != nil {
		return "", err
	}
	owner := c.CheckOwner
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
	if !ValidToken(t) {
		return "", ErrBadToken
	}
	return t, nil
}

// envelope is Cloudflare's answer around every result.
type envelope struct {
	Success    bool            `json:"success"`
	Result     json.RawMessage `json:"result"`
	ResultInfo struct {
		Page       int `json:"page"`
		TotalPages int `json:"total_pages"`
		TotalCount int `json:"total_count"`
	} `json:"result_info"`
}

func (c Client) do(ctx context.Context, token, method, path string, body any) (envelope, error) {
	var reader io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return envelope{}, err
		}
		reader = bytes.NewReader(b)
	}
	api := CloudflareAPI
	if c.API != "" {
		api = c.API
	}
	req, err := http.NewRequestWithContext(ctx, method, api+path, reader)
	if err != nil {
		return envelope{}, err
	}
	req.Header.Set("Authorization", "Bearer "+token)
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	client := c.HTTP
	if client == nil {
		client = &http.Client{Timeout: 30 * time.Second}
	}
	resp, err := client.Do(req)
	if err != nil {
		return envelope{}, ErrUnreachable
	}
	defer func() { _ = resp.Body.Close() }()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	var e envelope
	if err != nil || json.Unmarshal(raw, &e) != nil || !e.Success || resp.StatusCode/100 != 2 {
		return envelope{}, ErrRefused // Cloudflare's message is not passed on
	}
	return e, nil
}

type cfZone struct {
	ID          string   `json:"id"`
	Name        string   `json:"name"`
	Status      string   `json:"status"`
	NameServers []string `json:"name_servers"`
}

func (z cfZone) zone() Zone {
	ns := []string{}
	for _, n := range z.NameServers {
		if hostnameRe.MatchString(n) && len(ns) < 10 {
			ns = append(ns, n)
		}
	}
	status := z.Status
	if !slices.Contains([]string{"active", "pending", "initializing", "moved", "deleted", "deactivated"}, status) {
		status = "unknown"
	}
	return Zone{ID: z.ID, Name: z.Name, Status: status, NameServers: ns}
}

// Verify checks token without keeping it: it must reach zone and nothing else, and be able to
// read its DNS records.
func (c Client) Verify(ctx context.Context, zone, token string) (Zone, error) {
	if !ValidZone(zone) {
		return Zone{}, ErrRecord
	}
	if !ValidToken(token) {
		return Zone{}, ErrToken
	}
	e, err := c.do(ctx, token, http.MethodGet, "/zones?per_page=50", nil)
	if err != nil {
		return Zone{}, err
	}
	var zones []cfZone
	if json.Unmarshal(e.Result, &zones) != nil {
		return Zone{}, ErrRefused
	}
	var found *cfZone
	for i := range zones {
		if zones[i].Name == zone && idRe.MatchString(zones[i].ID) {
			found = &zones[i]
		}
	}
	if found == nil {
		return Zone{}, ErrZone
	}
	if len(zones) > 1 || e.ResultInfo.TotalCount > 1 {
		return Zone{}, ErrBroad
	}
	if _, err := c.do(ctx, token, http.MethodGet, "/zones/"+found.ID+"/dns_records?per_page=1", nil); err != nil {
		return Zone{}, err
	}
	return found.zone(), nil
}

// Zone describes zone as Cloudflare sees it now (status, nameservers), with its kept token.
func (c Client) Zone(ctx context.Context, zone string) (Zone, error) {
	token, err := c.token(zone)
	if err != nil {
		return Zone{}, err
	}
	return c.lookup(ctx, token, zone)
}

// lookup finds zone with the kept token, and checks again, on every use, that the token still
// reaches nothing else (a token widened at Cloudflare after it was connected stops working).
func (c Client) lookup(ctx context.Context, token, zone string) (Zone, error) {
	e, err := c.do(ctx, token, http.MethodGet, "/zones?per_page=50", nil)
	if err != nil {
		return Zone{}, err
	}
	var zones []cfZone
	if json.Unmarshal(e.Result, &zones) != nil {
		return Zone{}, ErrRefused
	}
	for _, z := range zones {
		if z.Name == zone && idRe.MatchString(z.ID) {
			if len(zones) > 1 || e.ResultInfo.TotalCount > 1 {
				return Zone{}, ErrBroad
			}
			return z.zone(), nil
		}
	}
	return Zone{}, ErrZone
}

type cfRecord struct {
	ID      string `json:"id"`
	Type    string `json:"type"`
	Name    string `json:"name"`
	Content string `json:"content"`
	Proxied bool   `json:"proxied"`
	TTL     int    `json:"ttl"`
	Comment string `json:"comment"`
}

func (r cfRecord) record() Record {
	content := r.Content
	if len(content) > 1024 {
		content = content[:1024]
	}
	return Record{ID: r.ID, Type: r.Type, Name: r.Name, Content: content, Proxied: r.Proxied, TTL: r.TTL, Managed: r.Comment == Marker}
}

// Records lists the zone's records of the shown types (at most MaxRecords).
func (c Client) Records(ctx context.Context, zone string) ([]Record, error) {
	token, err := c.token(zone)
	if err != nil {
		return nil, err
	}
	z, err := c.lookup(ctx, token, zone)
	if err != nil {
		return nil, err
	}
	return c.records(ctx, token, z.ID)
}

func (c Client) records(ctx context.Context, token, zoneID string) ([]Record, error) {
	out := []Record{}
	for page := 1; page <= MaxRecords/100; page++ {
		e, err := c.do(ctx, token, http.MethodGet, fmt.Sprintf("/zones/%s/dns_records?per_page=100&page=%d", zoneID, page), nil)
		if err != nil {
			return nil, err
		}
		var list []cfRecord
		if json.Unmarshal(e.Result, &list) != nil {
			return nil, ErrRefused
		}
		for _, r := range list {
			if slices.Contains(Types, r.Type) && idRe.MatchString(r.ID) && hostnameRe.MatchString(strings.TrimPrefix(r.Name, "*.")) {
				out = append(out, r.record())
			}
		}
		if len(list) < 100 || page >= e.ResultInfo.TotalPages {
			break
		}
	}
	slices.SortFunc(out, func(a, b Record) int {
		if c := strings.Compare(a.Name, b.Name); c != 0 {
			return c
		}
		return strings.Compare(a.Type, b.Type)
	})
	return out, nil
}

// Want is a record CloudOps should hold: a website's address.
type Want struct {
	Name    string `json:"name"`
	Type    string `json:"type"`
	Content string `json:"content"`
	Proxied bool   `json:"proxied"`
}

// Check validates w for zone.
func (w Want) Check(zone string) error {
	if !hostnameRe.MatchString(w.Name) || !InZone(w.Name, zone) || !slices.Contains(Settable, w.Type) {
		return ErrRecord
	}
	switch w.Type {
	case "A":
		if a, err := netip.ParseAddr(w.Content); err != nil || !a.Is4() || !a.IsGlobalUnicast() || a.IsPrivate() {
			return ErrRecord
		}
	case "AAAA":
		if a, err := netip.ParseAddr(w.Content); err != nil || !a.Is6() || a.Is4In6() || !a.IsGlobalUnicast() || a.IsPrivate() {
			return ErrRecord
		}
	case "CNAME":
		if !hostnameRe.MatchString(w.Content) || w.Content == w.Name {
			return ErrRecord
		}
	}
	return nil
}

// Set makes w true: it creates the record, or updates the record CloudOps made earlier. A record
// someone else made under the same name is never touched (ErrForeign or ErrConflict). Returns
// what was done: created, updated or unchanged.
func (c Client) Set(ctx context.Context, zone string, w Want) (Record, string, error) {
	if err := w.Check(zone); err != nil {
		return Record{}, "", err
	}
	token, err := c.token(zone)
	if err != nil {
		return Record{}, "", err
	}
	z, err := c.lookup(ctx, token, zone)
	if err != nil {
		return Record{}, "", err
	}
	all, err := c.records(ctx, token, z.ID)
	if err != nil {
		return Record{}, "", err
	}
	var mine *Record
	for i, r := range all {
		if r.Name != w.Name {
			continue
		}
		// A CNAME excludes every other record of its name, and A/AAAA exclude a CNAME.
		clash := r.Type == w.Type || r.Type == "CNAME" || w.Type == "CNAME"
		if !clash {
			continue
		}
		if !r.Managed {
			if r.Type == w.Type {
				return Record{}, "", ErrForeign
			}
			return Record{}, "", ErrConflict
		}
		if r.Type != w.Type {
			return Record{}, "", ErrConflict // CloudOps' own record of another type: removed first, by the caller
		}
		mine = &all[i]
	}
	body := map[string]any{"type": w.Type, "name": w.Name, "content": w.Content, "proxied": w.Proxied, "ttl": 1, "comment": Marker}
	if mine != nil {
		if mine.Content == w.Content && mine.Proxied == w.Proxied {
			return *mine, "unchanged", nil
		}
		e, err := c.do(ctx, token, http.MethodPut, "/zones/"+z.ID+"/dns_records/"+mine.ID, body)
		if err != nil {
			return Record{}, "", err
		}
		r, err := decodeRecord(e)
		return r, "updated", err
	}
	e, err := c.do(ctx, token, http.MethodPost, "/zones/"+z.ID+"/dns_records", body)
	if err != nil {
		return Record{}, "", err
	}
	r, err := decodeRecord(e)
	return r, "created", err
}

// Delete removes a record CloudOps made. Any other record is refused (ErrForeign).
func (c Client) Delete(ctx context.Context, zone, id string) (Record, error) {
	if !ValidID(id) {
		return Record{}, ErrRecord
	}
	token, err := c.token(zone)
	if err != nil {
		return Record{}, err
	}
	z, err := c.lookup(ctx, token, zone)
	if err != nil {
		return Record{}, err
	}
	e, err := c.do(ctx, token, http.MethodGet, "/zones/"+z.ID+"/dns_records/"+id, nil)
	if err != nil {
		return Record{}, ErrNotFound
	}
	r, err := decodeRecord(e)
	if err != nil {
		return Record{}, err
	}
	if !r.Managed {
		return Record{}, ErrForeign
	}
	if _, err := c.do(ctx, token, http.MethodDelete, "/zones/"+z.ID+"/dns_records/"+id, nil); err != nil {
		return Record{}, err
	}
	return r, nil
}

func decodeRecord(e envelope) (Record, error) {
	var r cfRecord
	if json.Unmarshal(e.Result, &r) != nil || !idRe.MatchString(r.ID) {
		return Record{}, ErrRefused
	}
	return r.record(), nil
}
