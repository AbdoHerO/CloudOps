package backup

import "context"

// Destination is where a finished backup is copied after it is taken on the server. V1 has only
// Local: an off-server destination (S3-compatible object storage, SFTP) waits for the owner's
// choice of provider and key custody (D-23), and CloudOps never invents its credentials.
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
