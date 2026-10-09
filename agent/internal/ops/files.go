package ops

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/files"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// FilesHelper is the agent's own executable. Every File Manager operation runs it as
// "cloudops-agent files-helper" with the website user's identity (never root): the agent only
// validates, hands data over and relays the answer.
const FilesHelper = "/usr/local/sbin/cloudops-agent"

type filesParams struct {
	Slug           string   `json:"slug"`
	Area           string   `json:"area"`
	Path           string   `json:"path"`
	Paths          []string `json:"paths"`
	To             string   `json:"to"`
	Name           string   `json:"name"`
	Query          string   `json:"query"`
	Offset         int      `json:"offset"`
	Limit          int      `json:"limit"`
	Sort           string   `json:"sort"`
	Overwrite      bool     `json:"overwrite"`
	Parents        bool     `json:"parents"`
	StripRoot      bool     `json:"strip_root"`
	ExpectedSHA256 string   `json:"expected_sha256"`
	Transfer       string   `json:"transfer"`
}

// filesLimits are the helper's limits from the configuration.
func (d *Deps) filesLimits() files.Limits {
	l := files.DefaultLimits()
	if d.Config.FilesMaxUploadMB > 0 {
		l.UploadBytes = int64(d.Config.FilesMaxUploadMB) << 20
	}
	if d.Config.FilesMaxExtractMB > 0 {
		l.ExtractBytes = int64(d.Config.FilesMaxExtractMB) << 20
	}
	return l
}

// filesOp returns the handler of one filesystem.* operation.
func (d *Deps) filesOp(op string) Handler {
	return func(ctx context.Context, call Call) (any, *protocol.Error) {
		var p filesParams
		if e := decode(call.Params, &p); e != nil {
			return nil, e
		}
		if !d.Apps.Exists(p.Slug) {
			return nil, protocol.Errorf(protocol.CodeNotFound, "application "+p.Slug+" does not exist")
		}
		uid, gid, err := d.Host.LookupUser("co-" + p.Slug)
		if err != nil || uid == 0 || gid == 0 {
			return nil, protocol.Errorf(protocol.CodePreconditionFailed, "the Linux user of "+p.Slug+" is missing")
		}
		req := files.Request{Op: op, AppsRoot: d.Config.AppsRoot, Slug: p.Slug, Area: p.Area, Path: p.Path, Paths: p.Paths,
			To: p.To, Name: p.Name, Query: p.Query, Offset: p.Offset, Limit: p.Limit, Sort: p.Sort, Overwrite: p.Overwrite,
			Parents: p.Parents, StripRoot: p.StripRoot, ExpectedSHA256: p.ExpectedSHA256, Limits: d.filesLimits()}
		if e := req.Validate(); e != nil {
			return nil, protocol.Errorf(e.Code, e.Message)
		}

		var body io.Reader
		var out io.Writer
		var done func(ok bool) (any, error)
		switch op {
		case "write", "upload":
			f, size, err := d.Transfers.Open(call.Caller.UID, p.Transfer)
			if err != nil {
				return nil, transferError(err)
			}
			defer func() { _ = f.Close() }()
			req.Size = size
			body = f
		case "download":
			w, finish, err := d.Transfers.Create(call.Caller.UID, call.Caller.GID, p.Transfer)
			if err != nil {
				return nil, transferError(err)
			}
			out = w
			done = finish
		}
		line, _ := json.Marshal(req)
		stdin := io.Reader(bytes.NewReader(append(line, '\n')))
		if body != nil {
			stdin = io.MultiReader(stdin, body)
		}
		res, err := d.Runner.Run(ctx, system.Cmd{
			Path: d.helperPath(), Args: []string{"files-helper"}, Dir: "/",
			Env:        []string{"PATH=/usr/bin:/bin", "LANG=C.UTF-8", "HOME=" + d.Config.AppsRoot + "/" + p.Slug},
			Credential: &system.Credential{UID: uid, GID: gid}, StdinReader: stdin, StdoutWriter: out,
			Timeout: 30 * time.Minute, MaxOutput: 24 << 20,
		})
		ok := err == nil && res.ExitCode == 0
		if done != nil {
			result, ferr := done(ok)
			if ok && ferr != nil {
				return nil, protocol.Errorf(protocol.CodeOperationFailed, "the download could not be handed to the panel: "+ferr.Error())
			}
			if ok {
				return result, nil
			}
		}
		if err != nil {
			return nil, protocol.Errorf(protocol.CodeOperationFailed, "the files helper could not run: "+err.Error())
		}
		if res.ExitCode != 0 {
			return nil, helperError(res)
		}
		return json.RawMessage(bytes.TrimSpace(res.Stdout)), nil
	}
}

func (d *Deps) helperPath() string {
	if d.FilesHelperPath != "" {
		return d.FilesHelperPath
	}
	return FilesHelper
}

// helperError relays the helper's refusal (a JSON files.Error on stderr) with its code.
func helperError(res system.Result) *protocol.Error {
	var fe files.Error
	if json.Unmarshal(bytes.TrimSpace(res.Stderr), &fe) == nil && fe.Code != "" {
		switch fe.Code {
		case files.CodeInvalid, files.CodeNotFound, files.CodeConflict, files.CodeDenied, files.CodeState, files.CodeFailed:
			return protocol.Errorf(fe.Code, fe.Message)
		}
	}
	msg := strings.TrimSpace(string(res.Stderr))
	if len(msg) > 300 {
		msg = msg[:300]
	}
	return protocol.Errorf(protocol.CodeOperationFailed, fmt.Sprintf("the files helper failed (exit %d): %s", res.ExitCode, msg))
}

func transferError(err error) *protocol.Error {
	switch {
	case errors.Is(err, os.ErrNotExist):
		return protocol.Errorf(protocol.CodeNotFound, "the transfer file does not exist")
	case errors.Is(err, os.ErrExist):
		return protocol.Errorf(protocol.CodeConflict, "the transfer file already exists")
	case errors.Is(err, errTransferDenied):
		return protocol.Errorf(protocol.CodeDeniedResource, err.Error())
	default:
		return protocol.Errorf(protocol.CodeOperationFailed, "transfer: "+err.Error())
	}
}

var errTransferDenied = errors.New("the transfer folder or file does not belong to the caller")
