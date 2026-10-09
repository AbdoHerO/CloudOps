package backup

import "context"

// Destination is where a finished backup is copied after it is taken on the server. The agent's
// own destination is Local; off-server copies (D-23, Cloudflare R2) are made on the panel's
// request by package remote (backup.remote.upload), with the credentials the panel holds.
type Destination interface {
	// Kind is "local" (and later "s3" or "sftp").
	Kind() string
	// OffServer reports whether a backup copied there survives the loss of this server.
	OffServer() bool
	// Ship copies the backup in dir to the destination, the manifest last.
	Ship(ctx context.Context, slug, id, dir string) error
}

// Local keeps backups on the server only: nothing is copied anywhere.
type Local struct{}

// Kind implements Destination.
func (Local) Kind() string { return "local" }

// OffServer implements Destination: a local backup is lost with the server.
func (Local) OffServer() bool { return false }

// Ship implements Destination.
func (Local) Ship(context.Context, string, string, string) error { return nil }

// DestinationInfo is what backup.list reports about the destination.
type DestinationInfo struct {
	Kind      string `json:"kind"`
	OffServer bool   `json:"off_server"`
}

func (e *Engine) destination() Destination {
	if e.Destination == nil {
		return Local{}
	}
	return e.Destination
}

// Destination describes where this engine's backups go.
func (e *Engine) DestinationInfo() DestinationInfo {
	d := e.destination()
	return DestinationInfo{Kind: d.Kind(), OffServer: d.OffServer()}
}
