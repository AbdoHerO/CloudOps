// Package server is the agent's security boundary: a Unix socket that authenticates callers by
// their kernel credentials, accepts only catalogue operations with schema-valid parameters,
// audits every request, and answers with structured, secret-free errors.
package server

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"regexp"
	"strconv"
	"sync"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/audit"
	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
	"github.com/AbdoHerO/CloudOps/agent/internal/ops"
	"github.com/AbdoHerO/CloudOps/agent/internal/peercred"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// Roles (catalogue.json "roles").
const (
	RolePanel = "panel"
	RoleRoot  = "root"
)

// Identity maps peer credentials to a role.
type Identity struct {
	PanelUID    uint32
	RootAllowed bool
	// UserName resolves a uid for the audit log; may be nil.
	UserName func(uid uint32) string
}

// Role returns the caller's role, or "" when the caller is not authorised.
func (id Identity) Role(uid uint32) string {
	switch {
	case uid == id.PanelUID:
		return RolePanel
	case uid == 0 && id.RootAllowed:
		return RoleRoot
	default:
		return ""
	}
}

// Server serves the agent protocol.
type Server struct {
	Config    config.Config
	Contracts *contracts.Set
	Handlers  map[string]ops.Handler
	Audit     *audit.Logger
	Identity  Identity
	// SocketGID is the group that may connect (socket mode 0660). -1 leaves the group unchanged.
	SocketGID int
	// Credentials returns the peer's identity; peercred.Get in production.
	Credentials func(*net.UnixConn) (peercred.Cred, error)

	wg sync.WaitGroup
}

// Listen creates the socket: a stale socket file is replaced, anything else at the path is
// refused. Mode 0660, group SocketGID.
func (s *Server) Listen() (*net.UnixListener, error) {
	p := s.Config.SocketPath
	if fi, err := os.Lstat(p); err == nil {
		if fi.Mode()&os.ModeSocket == 0 {
			return nil, fmt.Errorf("server: %s exists and is not a socket", p)
		}
		if err := os.Remove(p); err != nil {
			return nil, err
		}
	}
	l, err := net.ListenUnix("unix", &net.UnixAddr{Name: p, Net: "unix"})
	if err != nil {
		return nil, err
	}
	l.SetUnlinkOnClose(true)
	if err := os.Chmod(p, 0o660); err != nil {
		_ = l.Close()
		return nil, err
	}
	if s.SocketGID >= 0 {
		if err := os.Chown(p, 0, s.SocketGID); err != nil {
			_ = l.Close()
			return nil, err
		}
	}
	return l, nil
}

// Serve accepts connections until ctx is cancelled, then waits for in-flight requests.
func (s *Server) Serve(ctx context.Context, l *net.UnixListener) error {
	if s.Credentials == nil {
		s.Credentials = peercred.Get
	}
	sem := make(chan struct{}, s.Config.MaxConnections)
	go func() {
		<-ctx.Done()
		_ = l.Close()
	}()
	for {
		conn, err := l.AcceptUnix()
		if err != nil {
			if ctx.Err() != nil {
				s.wg.Wait()
				return nil
			}
			var ne net.Error
			if errors.As(err, &ne) && ne.Timeout() {
				continue
			}
			return err
		}
		select {
		case sem <- struct{}{}:
		default:
			s.reject(conn, protocol.Errorf(protocol.CodeBusy, "too many concurrent requests"))
			continue
		}
		s.wg.Add(1)
		go func() {
			defer s.wg.Done()
			defer func() { <-sem }()
			s.handle(ctx, conn)
		}()
	}
}

func (s *Server) reject(conn *net.UnixConn, e *protocol.Error) {
	_ = conn.SetWriteDeadline(time.Now().Add(2 * time.Second))
	writeResponse(conn, protocol.Fail("-", e))
	_ = conn.Close()
}

func (s *Server) handle(ctx context.Context, conn *net.UnixConn) {
	defer func() { _ = conn.Close() }()
	start := time.Now()
	entry := audit.Entry{RequestID: "-", Op: "-"}
	finish := func(resp protocol.Response, detail string) {
		_ = conn.SetWriteDeadline(time.Now().Add(5 * time.Second))
		writeResponse(conn, resp)
		entry.DurationMS = time.Since(start).Milliseconds()
		entry.Outcome = "ok"
		if !resp.OK {
			entry.Outcome = "error"
			entry.ErrorCode = resp.Error.Code
		}
		entry.Detail = detail
		if s.Audit != nil {
			_ = s.Audit.Write(entry)
		}
	}

	// 1. Who is calling? Decided before a single byte of the request is read.
	cred, err := s.Credentials(conn)
	if err != nil {
		finish(protocol.Fail("-", protocol.Errorf(protocol.CodeUnauthorized, "caller identity unavailable")), "peercred: "+err.Error())
		return
	}
	entry.Caller = audit.Caller{UID: cred.UID, GID: cred.GID, PID: cred.PID}
	if s.Identity.UserName != nil {
		entry.Caller.User = s.Identity.UserName(cred.UID)
	}
	role := s.Identity.Role(cred.UID)
	if role == "" {
		finish(protocol.Fail("-", protocol.Errorf(protocol.CodeUnauthorized, "caller is not an authorised CloudOps caller")), "uid "+strconv.FormatUint(uint64(cred.UID), 10)+" not authorised")
		return
	}
	entry.Caller.Role = role

	// 2. Read one bounded request within the read timeout.
	_ = conn.SetReadDeadline(time.Now().Add(time.Duration(s.Config.ReadTimeoutSeconds) * time.Second))
	line, rerr := readRequest(conn, s.Config.MaxRequestBytes)
	if rerr != nil {
		finish(protocol.Fail("-", rerr), rerr.Message)
		return
	}

	// 3. Envelope.
	inst, err := contracts.DecodeInstance(line)
	if err != nil {
		finish(protocol.Fail("-", protocol.Errorf(protocol.CodeBadRequest, "request is not valid JSON")), "json")
		return
	}
	obj, _ := inst.(map[string]any)
	respID := "-" // echoed only once known to be a valid id
	if id, ok := obj["id"].(string); ok && len(id) <= 64 {
		entry.RequestID = sanitizeID(id)
		if validID.MatchString(id) {
			respID = id
		}
	}
	if op, ok := obj["op"].(string); ok && len(op) <= 64 {
		entry.Op = sanitizeID(op)
	}
	if v, ok := obj["v"]; ok && fmt.Sprint(v) != "1" {
		finish(protocol.Fail(respID, protocol.Errorf(protocol.CodeUnsupportedVersion, "only protocol version 1 is supported")), "version")
		return
	}
	if err := s.Contracts.ValidateRequestEnvelope(inst); err != nil {
		finish(protocol.Fail(respID, protocol.Errorf(protocol.CodeBadRequest, "request envelope: "+err.Error())), err.Error())
		return
	}
	var req protocol.Request
	if err := json.Unmarshal(line, &req); err != nil {
		finish(protocol.Fail(respID, protocol.Errorf(protocol.CodeBadRequest, "request could not be decoded")), "decode")
		return
	}
	entry.RequestID, entry.Op = req.ID, req.Op

	// 4. Allowlist: implemented in the catalogue AND handled. Everything else, including every
	// never_offered name, is an unknown operation.
	spec, inCatalogue := s.Contracts.Operation(req.Op)
	handler, hasHandler := s.Handlers[req.Op]
	if !inCatalogue || spec.Status != contracts.StatusImplemented || !hasHandler || s.Contracts.NeverOffered(req.Op) {
		finish(protocol.Fail(req.ID, protocol.Errorf(protocol.CodeUnknownOperation, "operation is not offered by this agent")), "")
		return
	}
	entry.Params = audit.Mask(req.Params, spec.SecretParams)

	// 5. Authorisation by role.
	if !spec.HasRole(role) {
		finish(protocol.Fail(req.ID, protocol.Errorf(protocol.CodeForbidden, "this caller may not run this operation")), "")
		return
	}

	// 6. Parameters.
	if err := s.Contracts.ValidateParams(req.Op, obj["params"]); err != nil {
		finish(protocol.Fail(req.ID, protocol.Errorf(protocol.CodeInvalidParams, err.Error())), err.Error())
		return
	}

	// 7. Run with the operation's timeout.
	timeout := time.Duration(spec.TimeoutSeconds) * time.Second
	opCtx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	_ = conn.SetWriteDeadline(time.Now().Add(timeout + 10*time.Second))
	type outcome struct {
		result any
		err    *protocol.Error
	}
	done := make(chan outcome, 1)
	go func() {
		defer func() {
			if r := recover(); r != nil {
				done <- outcome{err: protocol.Errorf(protocol.CodeInternal, "internal error")}
			}
		}()
		res, perr := handler(opCtx, ops.Call{ID: req.ID, Caller: entry.Caller, Params: req.Params})
		done <- outcome{res, perr}
	}()
	var out outcome
	select {
	case out = <-done:
	case <-opCtx.Done():
		finish(protocol.Fail(req.ID, protocol.Errorf(protocol.CodeTimeout, "operation timed out")), "timeout after "+timeout.String())
		return
	}
	if out.err != nil {
		finish(protocol.Fail(req.ID, out.err), out.err.Message)
		return
	}

	// 8. The result must match its own schema; a mismatch is an agent bug, never sent.
	raw, err := json.Marshal(out.result)
	if err != nil {
		finish(protocol.Fail(req.ID, protocol.Errorf(protocol.CodeInternal, "internal error")), "result marshal")
		return
	}
	rinst, err := contracts.DecodeInstance(raw)
	if err == nil {
		err = s.Contracts.ValidateResult(req.Op, rinst)
	}
	if err != nil {
		finish(protocol.Fail(req.ID, protocol.Errorf(protocol.CodeInternal, "internal error")), "result schema: "+err.Error())
		return
	}
	finish(protocol.OK(req.ID, json.RawMessage(raw)), "")
}

// readRequest reads up to the first newline (or EOF) and at most max bytes.
func readRequest(r io.Reader, max int) ([]byte, *protocol.Error) {
	br := bufio.NewReaderSize(io.LimitReader(r, int64(max)+1), 64*1024)
	var buf bytes.Buffer
	for {
		chunk, err := br.ReadSlice('\n')
		buf.Write(chunk)
		if buf.Len() > max {
			return nil, protocol.Errorf(protocol.CodeRequestTooLarge, fmt.Sprintf("request exceeds %d bytes", max))
		}
		if err == nil {
			return bytes.TrimRight(buf.Bytes(), "\r\n"), nil
		}
		if errors.Is(err, bufio.ErrBufferFull) {
			continue
		}
		if errors.Is(err, io.EOF) {
			if buf.Len() == 0 {
				return nil, protocol.Errorf(protocol.CodeBadRequest, "empty request")
			}
			return buf.Bytes(), nil
		}
		var ne net.Error
		if errors.As(err, &ne) && ne.Timeout() {
			return nil, protocol.Errorf(protocol.CodeTimeout, "request not received in time")
		}
		return nil, protocol.Errorf(protocol.CodeBadRequest, "request could not be read")
	}
}

func writeResponse(w io.Writer, resp protocol.Response) {
	b, err := json.Marshal(resp)
	if err != nil {
		b = []byte(`{"v":1,"id":"-","ok":false,"error":{"code":"internal","message":"internal error"}}`)
	}
	_, _ = w.Write(append(b, '\n'))
}

// validID is the request id pattern of envelope.schema.json.
var validID = regexp.MustCompile(`^[A-Za-z0-9._:-]{1,64}$`)

// sanitizeID keeps audit fields printable before the envelope is validated.
func sanitizeID(s string) string {
	out := make([]rune, 0, len(s))
	for _, r := range s {
		if r >= 0x20 && r < 0x7f {
			out = append(out, r)
		} else {
			out = append(out, '?')
		}
	}
	return string(out)
}
