package ops

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
	"github.com/AbdoHerO/CloudOps/agent/internal/workers"
)

// Journalctl reads the queue workers' output (systemd journal).
const Journalctl = "/usr/bin/journalctl"

const (
	maxLogLine   = 4000
	logReadBytes = 2 << 20 // the tail read of a file
)

// logPath is the one file behind a log source. Each source is a fixed path of this application:
// a caller can choose the source, never a path.
func (d *Deps) logPath(slug, source string) (string, error) {
	app := d.appDir(slug)
	switch source {
	case "nginx-access":
		return nginx.LogDir + "/" + slug + "-access.log", nil
	case "nginx-error":
		return nginx.LogDir + "/" + slug + "-error.log", nil
	case "php-slow":
		return d.FPM.SlowLogDir() + "/" + slug + "-slow.log", nil
	case "php-error":
		return app + "/logs/php-error.log", nil
	case "laravel":
		// The single channel writes laravel.log, the daily channel laravel-YYYY-MM-DD.log.
		matches, _ := filepath.Glob(app + "/shared/storage/logs/laravel*.log")
		if len(matches) == 0 {
			return app + "/shared/storage/logs/laravel.log", nil
		}
		sort.Slice(matches, func(i, j int) bool { return mtime(matches[i]).After(mtime(matches[j])) })
		return filepath.ToSlash(matches[0]), nil
	}
	return "", errors.New("unknown log source")
}

func mtime(p string) time.Time {
	fi, err := os.Lstat(p)
	if err != nil {
		return time.Time{}
	}
	return fi.ModTime()
}

func (d *Deps) logsRead(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug   string `json:"slug"`
		Source string `json:"source"`
		Lines  int    `json:"lines"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if p.Lines == 0 {
		p.Lines = 100
	}

	var raw string
	truncated := false
	if p.Source == "worker" || p.Source == "runtime" {
		units := []string{}
		if p.Source == "worker" {
			for i := 1; i <= workers.MaxWorkers; i++ {
				units = append(units, workers.UnitName(a.Slug, i))
			}
		} else {
			if a.Type != apps.TypeNextJS {
				return nil, fail(protocol.CodePreconditionFailed, "this website has no Node.js runtime")
			}
			for _, s := range node.Slots {
				units = append(units, node.UnitName(a.Slug, s))
			}
		}
		out, err := d.journal(ctx, units, p.Lines)
		if err != nil {
			return nil, fail(protocol.CodeOperationFailed, "the journal could not be read")
		}
		raw = out
	} else {
		path, err := d.logPath(a.Slug, p.Source)
		if err != nil {
			return nil, fail(protocol.CodeInvalidParams, "unknown log source")
		}
		// Application directories belong to the application: never follow a symlink there.
		b, err := fsx.ReadNoFollow(path, logReadBytes)
		switch {
		case errors.Is(err, fs.ErrNotExist):
			return map[string]any{"lines": []string{}, "truncated": false}, nil
		case err != nil:
			return nil, fail(protocol.CodeOperationFailed, "the log could not be read safely")
		}
		if fi, err := os.Lstat(path); err == nil && fi.Size() > logReadBytes {
			truncated = true
		}
		raw = string(b)
	}

	mask := deploy.SecretMasker(d.appDir(a.Slug) + "/shared/.env")
	lines := strings.Split(strings.TrimRight(raw, "\n"), "\n")
	if raw == "" {
		lines = []string{}
	}
	if len(lines) > p.Lines {
		lines = lines[len(lines)-p.Lines:]
		truncated = true
	}
	for i, l := range lines {
		l = mask(l)
		if len(l) > maxLogLine {
			l = l[:maxLogLine]
			truncated = true
		}
		lines[i] = strings.ToValidUTF8(l, "?")
	}
	return map[string]any{"lines": lines, "truncated": truncated}, nil
}

// journal is the tail of some of the application's own units in the systemd journal.
func (d *Deps) journal(ctx context.Context, units []string, n int) (string, error) {
	args := []string{"--no-pager", "--quiet", "--output=short-iso", "--lines=" + strconv.Itoa(n)}
	for _, u := range units {
		args = append(args, "--unit="+u)
	}
	res, err := d.Runner.Run(ctx, system.Cmd{Path: Journalctl, Args: args, Env: []string{"PATH=/usr/bin:/bin", "LC_ALL=C"},
		Timeout: 8 * time.Second, MaxOutput: logReadBytes})
	if err != nil {
		return "", err
	}
	if res.ExitCode != 0 {
		return "", errors.New("journalctl failed")
	}
	return string(res.Stdout), nil
}
