package ops

import (
	"context"
	"errors"
	"io/fs"
	"os"

	"github.com/AbdoHerO/CloudOps/agent/internal/cfdns"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// DNS management of managed domains (M4) through Cloudflare, with one token per domain that the
// owner made for that domain only (cfdns). The token arrives once, in dns.zone.connect (a secret
// parameter: masked in the audit log), is verified, then kept root-only; it is never returned.
// CloudOps changes only the records it created.

// MaxDNSZones bounds the domains dns.zone.status describes in one call.
const MaxDNSZones = 50

func dnsFail(err error) *protocol.Error {
	switch {
	case errors.Is(err, cfdns.ErrNoToken):
		return fail(protocol.CodePreconditionFailed, "Cloudflare DNS is not connected for this domain")
	case errors.Is(err, cfdns.ErrBadToken):
		return fail(protocol.CodePreconditionFailed, err.Error())
	case errors.Is(err, cfdns.ErrToken), errors.Is(err, cfdns.ErrZone), errors.Is(err, cfdns.ErrBroad), errors.Is(err, cfdns.ErrRecord):
		return fail(protocol.CodeInvalidParams, err.Error())
	case errors.Is(err, cfdns.ErrForeign), errors.Is(err, cfdns.ErrConflict):
		return fail(protocol.CodeConflict, err.Error())
	case errors.Is(err, cfdns.ErrNotFound):
		return fail(protocol.CodeNotFound, err.Error())
	case errors.Is(err, cfdns.ErrRefused), errors.Is(err, cfdns.ErrUnreachable):
		return fail(protocol.CodeOperationFailed, err.Error())
	}
	return fail(protocol.CodeOperationFailed, "the DNS request failed")
}

func zoneResult(z cfdns.Zone) map[string]any {
	return map[string]any{"zone": z.Name, "zone_id": z.ID, "status": z.Status, "name_servers": z.NameServers}
}

func (d *Deps) dnsZoneConnect(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone  string `json:"zone"`
		Token string `json:"token"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if !cfdns.ValidZone(p.Zone) {
		return nil, fail(protocol.CodeInvalidParams, "the domain must be a lower-case name such as example.com")
	}
	if !cfdns.ValidToken(p.Token) {
		return nil, dnsFail(cfdns.ErrToken)
	}
	d.dnsMu.Lock()
	defer d.dnsMu.Unlock()
	z, err := d.DNS.Verify(ctx, p.Zone, p.Token)
	if err != nil {
		return nil, dnsFail(err)
	}
	uid, gid := d.stateOwner()
	if err := d.FS.MkdirAll(d.DNS.DirPath(), 0o700, uid, gid); err != nil {
		if r := refusal(err); r != nil {
			return nil, r
		}
		return nil, fail(protocol.CodeOperationFailed, "the token could not be kept")
	}
	if err := d.FS.WriteFileAtomic(d.DNS.TokenPath(p.Zone), []byte(p.Token+"\n"), 0o600, uid, gid); err != nil {
		if r := refusal(err); r != nil {
			return nil, r
		}
		return nil, fail(protocol.CodeOperationFailed, "the token could not be kept")
	}
	return zoneResult(z), nil
}

func (d *Deps) dnsZoneDisconnect(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone string `json:"zone"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if !cfdns.ValidZone(p.Zone) {
		return nil, fail(protocol.CodeInvalidParams, "the domain must be a lower-case name such as example.com")
	}
	d.dnsMu.Lock()
	defer d.dnsMu.Unlock()
	removed := false
	if _, err := os.Lstat(d.DNS.TokenPath(p.Zone)); err == nil {
		if err := d.FS.Remove(d.DNS.TokenPath(p.Zone)); err != nil {
			if r := refusal(err); r != nil {
				return nil, r
			}
			return nil, fail(protocol.CodeOperationFailed, "the token could not be removed")
		}
		removed = true
	} else if !errors.Is(err, fs.ErrNotExist) {
		return nil, fail(protocol.CodeOperationFailed, "the token could not be read")
	}
	return map[string]any{"zone": p.Zone, "removed": removed}, nil
}

func (d *Deps) dnsZoneStatus(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zones []string `json:"zones"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	zones := p.Zones
	if len(zones) == 0 {
		zones = d.DNS.Connected()
	}
	if len(zones) > MaxDNSZones {
		zones = zones[:MaxDNSZones]
	}
	out := []map[string]any{}
	for _, zone := range zones {
		if !cfdns.ValidZone(zone) {
			return nil, fail(protocol.CodeInvalidParams, "the domain must be a lower-case name such as example.com")
		}
		entry := map[string]any{"zone": zone, "connected": false, "token": "missing", "zone_id": nil, "status": nil, "name_servers": []string{}}
		switch err := d.DNS.HasToken(zone); {
		case errors.Is(err, cfdns.ErrNoToken):
		case err != nil:
			entry["token"] = "invalid"
		default:
			entry["connected"] = true
			z, err := d.DNS.Zone(ctx, zone)
			switch {
			case errors.Is(err, cfdns.ErrUnreachable):
				entry["token"] = "unreachable"
			case errors.Is(err, cfdns.ErrBroad):
				entry["token"] = "broad"
			case err != nil:
				entry["token"] = "refused"
			default:
				entry["token"], entry["zone_id"], entry["status"], entry["name_servers"] = "ok", z.ID, z.Status, z.NameServers
			}
		}
		out = append(out, entry)
	}
	return map[string]any{"zones": out}, nil
}

func (d *Deps) dnsRecordsList(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone string `json:"zone"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	records, err := d.DNS.Records(ctx, p.Zone)
	if err != nil {
		return nil, dnsFail(err)
	}
	return map[string]any{"zone": p.Zone, "records": records}, nil
}

func (d *Deps) dnsRecordSet(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone string `json:"zone"`
		cfdns.Want
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	d.dnsMu.Lock()
	defer d.dnsMu.Unlock()
	record, action, err := d.DNS.Set(ctx, p.Zone, p.Want)
	if err != nil {
		return nil, dnsFail(err)
	}
	return map[string]any{"action": action, "record": record}, nil
}

func (d *Deps) dnsRecordDelete(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Zone string `json:"zone"`
		ID   string `json:"id"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	d.dnsMu.Lock()
	defer d.dnsMu.Unlock()
	record, err := d.DNS.Delete(ctx, p.Zone, p.ID)
	if err != nil {
		return nil, dnsFail(err)
	}
	return map[string]any{"deleted": true, "record": record}, nil
}
