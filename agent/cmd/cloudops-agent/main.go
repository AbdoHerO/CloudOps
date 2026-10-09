// Command cloudops-agent is the CloudOps privileged agent.
//
//	cloudops-agent serve [-config /etc/cloudops/agent.json]   run the agent (root, systemd)
//	cloudops-agent call [-socket PATH] [-raw] OP [PARAMS]      send one request and print the answer
//	cloudops-agent check-config [-config PATH]                 validate a configuration file
//	cloudops-agent version
//
// The agent exposes only the operations in contracts/catalogue.json marked implemented. There is
// no generic command operation.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"os"
	"os/signal"
	"strconv"
	"syscall"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/backup"
	"github.com/AbdoHerO/CloudOps/agent/internal/certs"
	"github.com/AbdoHerO/CloudOps/agent/internal/cfdns"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	filemgr "github.com/AbdoHerO/CloudOps/agent/internal/files"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/manifest"
	"github.com/AbdoHerO/CloudOps/agent/internal/mysql"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/ops"
	"github.com/AbdoHerO/CloudOps/agent/internal/ownership"
	"github.com/AbdoHerO/CloudOps/agent/internal/phpfpm"
	"github.com/AbdoHerO/CloudOps/agent/internal/server"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
	"github.com/AbdoHerO/CloudOps/agent/internal/users"
	"github.com/AbdoHerO/CloudOps/agent/internal/workers"
)

// version is set at build time with -ldflags "-X main.version=...".
var version = "0.1.0-dev"

func main() {
	if len(os.Args) < 2 {
		usage()
		os.Exit(2)
	}
	var err error
	switch os.Args[1] {
	case "files-helper":
		// Started by the agent as a website's own user for one File Manager operation.
		os.Exit(filemgr.Main(os.Stdin, os.Stdout, os.Stderr))
	case "serve":
		err = serve(os.Args[2:])
	case "call":
		os.Exit(call(os.Args[2:]))
	case "check-config":
		err = checkConfig(os.Args[2:])
	case "version":
		fmt.Println(version)
	default:
		usage()
		os.Exit(2)
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "cloudops-agent:", err)
		os.Exit(1)
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, "usage: cloudops-agent serve|call|check-config|version")
}

func checkConfig(args []string) error {
	fs := flag.NewFlagSet("check-config", flag.ContinueOnError)
	path := fs.String("config", config.DefaultPath, "configuration file")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if _, err := config.Load(*path); err != nil {
		return err
	}
	fmt.Println("configuration ok")
	return nil
}

func serve(args []string) error {
	fs := flag.NewFlagSet("serve", flag.ContinueOnError)
	path := fs.String("config", config.DefaultPath, "configuration file")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if err := platformCheck(); err != nil {
		return err
	}
	if fi, err := os.Stat(*path); err == nil && fi.Mode().Perm()&0o077 != 0 {
		return fmt.Errorf("%s must not be readable by group or others (mode %o)", *path, fi.Mode().Perm())
	}
	cfg, err := config.Load(*path)
	if err != nil {
		return err
	}
	set, err := contracts.Load()
	if err != nil {
		return err
	}
	own, err := ownership.New(set.Ownership)
	if err != nil {
		return err
	}
	runner, err := system.NewExec(ops.Binaries(cfg))
	if err != nil {
		return err
	}
	host := ops.RealHost{MachineName: machine()}
	panelUID, _, err := host.LookupUser(cfg.PanelUser)
	if err != nil {
		return fmt.Errorf("panel user %q: %w", cfg.PanelUser, err)
	}
	gid, err := host.LookupGroup(cfg.SocketGroup)
	if err != nil {
		return fmt.Errorf("socket group %q: %w", cfg.SocketGroup, err)
	}
	logger, err := audit.Open(cfg.AuditLog, 10<<20, 5)
	if err != nil {
		return err
	}
	defer func() { _ = logger.Close() }()

	files := fsx.FS{Own: own}
	deps := &ops.Deps{
		Config: cfg, Runner: runner, FS: files, Host: host, Version: version,
		Apps:  apps.Registry{Dir: cfg.StateDir + "/apps", FS: files},
		Nginx: nginx.Manager{Runner: runner, FS: files},
		FPM:   phpfpm.Manager{Runner: runner, FS: files},
		Users: users.Manager{Runner: runner, Own: own},
	}
	deps.MySQL = mysql.Admin{Runner: runner}
	deps.Transfers = ops.TransferDir{Dir: cfg.TransferDir}
	deps.Workers = workers.Manager{Runner: runner, FS: files}
	deps.Node = node.Manager{Runner: runner, FS: files}
	deps.Certs = certs.OriginCA{ValidityDays: cfg.TLSValidityDays}
	deps.CertStore = certs.Store{FS: files}
	deps.DNS = cfdns.Client{} // tokens in /etc/cloudops/dns, one per managed domain (M4)
	deps.Backups = &backup.Engine{Runner: runner, FS: files, DB: mysql.Admin{Runner: runner},
		Root: cfg.StateDir + "/backups", AppsRoot: cfg.AppsRoot, Version: version, IDs: users.IDs}
	deps.Deploy = &deploy.Engine{
		Runner: runner, FS: files, Apps: deps.Apps, Socket: deps.FPM.Socket,
		AppsRoot: cfg.AppsRoot, StateDir: cfg.StateDir, Keep: 5, MinFreeBytes: uint64(cfg.DeployMinFreeMB) << 20,
		HTTPStatus: deploy.HTTPStatusVia127, IDs: users.IDs,
		// After the switch: each worker finishes its job, then starts again from the new release.
		RestartWorkers: func(ctx context.Context, a apps.Application) error {
			_, err := deps.Workers.Restart(ctx, a.Slug, a.Workers.Count)
			return err
		},
		// Next.js websites: blue-green process slots (docs/NODE-RUNTIME.md).
		Runtime: ops.NodeRuntime{D: deps},
	}
	if err := manifest.Write(files, cfg.StateDir, version, cfg.PHPVersions, nil); err != nil {
		return fmt.Errorf("manifest: %w", err)
	}
	deps.RefreshManifest()
	// Templates of this version (log locations, logrotate) for applications created before it.
	for _, line := range deps.RefreshApplications(context.Background()) {
		fmt.Fprintln(os.Stderr, "cloudops-agent: "+line)
	}

	srv := &server.Server{
		Config:    cfg,
		Contracts: set,
		Handlers:  ops.Registry(deps),
		Audit:     logger,
		Identity:  server.Identity{PanelUID: panelUID, RootAllowed: cfg.RootIsAllowed(), UserName: userName},
		SocketGID: int(gid),
	}
	l, err := srv.Listen()
	if err != nil {
		return err
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	fmt.Fprintf(os.Stderr, "cloudops-agent %s listening on %s\n", version, cfg.SocketPath)
	return srv.Serve(ctx, l)
}

func userName(uid uint32) string {
	if u, err := lookupUID(uid); err == nil {
		return u
	}
	return strconv.FormatUint(uint64(uid), 10)
}

// call sends one request. Exit status: 0 ok, 1 error response, 2 connection or usage failure.
func call(args []string) int {
	fs := flag.NewFlagSet("call", flag.ContinueOnError)
	socket := fs.String("socket", config.Defaults().SocketPath, "agent socket")
	raw := fs.Bool("raw", false, "send standard input unchanged (for protocol tests)")
	timeout := fs.Duration("timeout", 30*time.Minute, "overall timeout")
	id := fs.String("id", "", "request id (default: generated)")
	if err := fs.Parse(args); err != nil {
		return 2
	}
	var payload []byte
	if *raw {
		b, err := io.ReadAll(io.LimitReader(os.Stdin, 8<<20))
		if err != nil {
			fmt.Fprintln(os.Stderr, "read stdin:", err)
			return 2
		}
		payload = b
	} else {
		if fs.NArg() < 1 || fs.NArg() > 2 {
			fmt.Fprintln(os.Stderr, "usage: cloudops-agent call [-socket PATH] OP [PARAMS-JSON]")
			return 2
		}
		params := json.RawMessage("{}")
		if fs.NArg() == 2 {
			params = json.RawMessage(fs.Arg(1))
		}
		reqID := *id
		if reqID == "" {
			reqID = "cli-" + strconv.FormatInt(time.Now().UnixNano(), 36)
		}
		b, err := json.Marshal(map[string]any{"v": 1, "id": reqID, "op": fs.Arg(0), "params": params})
		if err != nil {
			fmt.Fprintln(os.Stderr, "params are not valid JSON")
			return 2
		}
		payload = append(b, '\n')
	}
	conn, err := net.DialTimeout("unix", *socket, 5*time.Second)
	if err != nil {
		fmt.Fprintln(os.Stderr, "connect:", err)
		return 2
	}
	defer func() { _ = conn.Close() }()
	_ = conn.SetDeadline(time.Now().Add(*timeout))
	if _, err := conn.Write(payload); err != nil && !errors.Is(err, syscall.EPIPE) {
		fmt.Fprintln(os.Stderr, "write:", err)
	}
	if uc, ok := conn.(*net.UnixConn); ok {
		_ = uc.CloseWrite()
	}
	resp, err := io.ReadAll(io.LimitReader(conn, 16<<20))
	if err != nil && len(resp) == 0 {
		fmt.Fprintln(os.Stderr, "read:", err)
		return 2
	}
	_, _ = os.Stdout.Write(resp)
	var r struct {
		OK bool `json:"ok"`
	}
	if json.Unmarshal(resp, &r) != nil {
		return 2
	}
	if r.OK {
		return 0
	}
	return 1
}
