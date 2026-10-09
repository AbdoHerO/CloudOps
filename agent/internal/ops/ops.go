// Package ops holds the agent's operation handlers. Each handler is one catalogue entry; the
// server serves a name only if the catalogue marks it implemented AND it is in Registry.
package ops

import (
	"context"
	"encoding/json"
	"io"
	"io/fs"
	"strings"
	"sync"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/backup"
	"github.com/AbdoHerO/CloudOps/agent/internal/certs"
	"github.com/AbdoHerO/CloudOps/agent/internal/cfdns"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/files"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/mysql"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/phpfpm"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
	"github.com/AbdoHerO/CloudOps/agent/internal/users"
	"github.com/AbdoHerO/CloudOps/agent/internal/workers"
)

// Call is one authorised, schema-validated request.
type Call struct {
	ID     string
	Caller audit.Caller
	Params json.RawMessage
}

// Handler runs one operation. A non-nil *protocol.Error is returned to the caller as is, so it
// must be secret-free.
type Handler func(ctx context.Context, call Call) (any, *protocol.Error)

// Host is read-only access to the machine, replaceable in tests.
type Host interface {
	ReadFile(path string) ([]byte, error)
	Stat(path string) (fs.FileInfo, error)
	LookupUser(name string) (uid, gid uint32, err error)
	LookupGroup(name string) (gid uint32, err error)
	Machine() string
}

// Databases manages application databases (mysql.Admin on the server, a fake in tests).
type Databases interface {
	Inspect(ctx context.Context, name string) (mysql.Status, error)
	Create(ctx context.Context, name, password string) error
	SetPassword(ctx context.Context, name, password string) error
	Drop(ctx context.Context, name string) error
}

// Issuer issues a certificate for names (certs.OriginCA on the server).
type Issuer interface {
	Issue(ctx context.Context, names []string) (certs.Issued, error)
	// TokenReady checks the token file without sending anything.
	TokenReady() error
}

// Deps are the shared dependencies of handlers.
type Deps struct {
	Config  config.Config
	Runner  system.Runner
	FS      fsx.FS
	Host    Host
	Version string
	Apps    apps.Registry
	Nginx   nginx.Manager
	FPM     phpfpm.Manager
	Users   users.Manager
	Deploy  *deploy.Engine
	MySQL   Databases
	Workers workers.Manager
	Backups *backup.Engine
	Certs   Issuer
	// CertStore keeps the certificates (/etc/cloudops/certs).
	CertStore certs.Store
	// KeepOwner leaves the owner of the state files the agent writes unchanged instead of
	// root:root (unit tests run unprivileged).
	KeepOwner bool
	// Transfers hands File Manager uploads and downloads to and from the panel (TransferDir).
	Transfers Transfers
	// FilesHelperPath overrides FilesHelper (tests run a test binary).
	FilesHelperPath string
	// DNS manages the records of managed domains through Cloudflare (M4).
	DNS cfdns.Client
	// SuspendedRoot holds the page of suspended websites (default nginx.SuspendedRoot; tests).
	SuspendedRoot string
	// Node runs Next.js websites' processes (docs/NODE-RUNTIME.md).
	Node node.Manager
	// PortInUse overrides node.Listening when ports are allocated (tests).
	PortInUse func(port int) bool
	// RuntimeStartTimeout bounds a Next.js slot's start (default 90 s; tests shorten it).
	RuntimeStartTimeout time.Duration

	appMu sync.Mutex // serialises application mutations
	dnsMu sync.Mutex // serialises DNS changes
}

// Registry returns every implemented handler.
func Registry(d *Deps) map[string]Handler {
	ops := map[string]Handler{
		"system.prerequisites.read": d.prerequisites,
		"nginx.hostnames.read":      d.hostnamesRead,
		"app.list":                  d.appList,
		"app.read":                  d.appRead,
		"app.create":                d.appCreate,
		"app.delete":                d.appDelete,
		"app.env.write":             d.appEnvWrite,
		"app.deploykey.read":        d.appDeployKeyRead,
		"app.git.check":             d.appGitCheck,
		"deploy.run":                d.deployRun,
		"deploy.revert":             d.deployRevert,
		"deploy.list":               d.deployList,
		"deploy.read":               d.deployRead,
		"db.create":                 d.dbCreate,
		"db.rotate":                 d.dbRotate,
		"db.status":                 d.dbStatus,
		"db.delete":                 d.dbDelete,
		"worker.apply":              d.workerApply,
		"app.suspend":               d.appSuspend,
		"app.runtime.status":        d.appRuntimeStatus,
		"app.runtime.restart":       d.appRuntimeRestart,
		"app.resume":                d.appResume,
		"backup.kept.list":          d.backupKeptList,
		"backup.kept.delete":        d.backupKeptDelete,
		"worker.restart":            d.workerRestart,
		"worker.status":             d.workerStatus,
		"scheduler.apply":           d.schedulerApply,
		"logs.read":                 d.logsRead,
		"backup.run":                d.backupRun,
		"backup.list":               d.backupList,
		"backup.restore":            d.backupRestore,
		"backup.delete":             d.backupDelete,
		"cert.issue":                d.certIssue,
		"app.hostnames.set":         d.appHostnamesSet,
		"app.update":                d.appUpdate,
		"app.env.read":              d.appEnvRead,
		"system.capacity.read":      d.systemCapacity,
		"tls.status":                d.tlsStatus,
		"tls.zone.add":              d.tlsZoneAdd,
		"tls.renew":                 d.tlsRenew,
		"tls.zone.remove":           d.tlsZoneRemove,
		"dns.zone.connect":          d.dnsZoneConnect,
		"dns.zone.disconnect":       d.dnsZoneDisconnect,
		"dns.zone.status":           d.dnsZoneStatus,
		"dns.records.list":          d.dnsRecordsList,
		"dns.record.set":            d.dnsRecordSet,
		"dns.record.delete":         d.dnsRecordDelete,
		"backup.remote.key":         d.backupRemoteKey,
		"backup.remote.test":        d.backupRemoteTest,
		"backup.remote.upload":      d.backupRemoteUpload,
		"backup.remote.list":        d.backupRemoteList,
		"backup.remote.verify":      d.backupRemoteVerify,
		"backup.remote.fetch":       d.backupRemoteFetch,
		"backup.remote.delete":      d.backupRemoteDelete,
	}
	for op := range files.Ops {
		ops["filesystem."+op] = d.filesOp(op)
	}
	return ops
}

// Transfers hands File Manager data between the panel and the agent.
type Transfers interface {
	// Open opens an upload the caller wrote, with its size.
	Open(callerUID uint32, id string) (io.ReadCloser, int64, error)
	// Create makes a new download for the caller; finish(true) hands it over and returns the
	// result, finish(false) removes it.
	Create(callerUID, callerGID uint32, id string) (io.Writer, func(ok bool) (any, error), error)
}

// Binaries returns the absolute paths the handlers may run. The runner refuses everything else.
func Binaries(cfg config.Config) []string {
	bins := []string{"/usr/bin/systemctl", "/usr/bin/ss", "/usr/bin/dpkg-query", nginx.Binary, sshKeygen, deploy.Git, deploy.Node, deploy.Chmod, mysql.Client, mysql.Dumper, backup.Tar, Journalctl, FilesHelper}
	bins = append(bins, users.Binaries...)
	for _, v := range cfg.PHPVersions {
		bins = append(bins, "/usr/bin/php"+v, phpfpm.Binary(v))
	}
	return bins
}

// decode strictly decodes already-validated params into v.
func decode(raw json.RawMessage, v any) *protocol.Error {
	if len(raw) == 0 {
		raw = json.RawMessage("{}")
	}
	if err := json.Unmarshal(raw, v); err != nil {
		return protocol.Errorf(protocol.CodeInvalidParams, "parameters could not be decoded")
	}
	return nil
}

// tailFile returns the last n lines of a file (already masked when written). The file lives in
// a directory the application owns, so it is read without following symlinks.
func tailFile(path string, n int) []string {
	b, err := fsx.ReadNoFollow(path, 4<<20)
	if err != nil {
		return []string{}
	}
	lines := strings.Split(strings.TrimRight(string(b), "\n"), "\n")
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	for i, l := range lines {
		if len(l) > 2000 {
			lines[i] = l[:2000]
		}
	}
	return lines
}
