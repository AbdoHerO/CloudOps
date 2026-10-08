// Package fcgi is a minimal FastCGI client: one GET request to a PHP-FPM socket. The deployment
// engine uses it for the pre-switch health check, which asks the application's own pool to run
// the NEW release directly, before Nginx or any visitor can reach it.
package fcgi

import (
	"bufio"
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"net"
	"net/textproto"
	"strconv"
	"strings"
	"time"
)

const (
	typeBeginRequest = 1
	typeEndRequest   = 3
	typeParams       = 4
	typeStdin        = 5
	typeStdout       = 6
	typeStderr       = 7
	roleResponder    = 1
	requestID        = 1
	maxResponse      = 4 << 20
)

// Response is the parsed CGI response.
type Response struct {
	Status int
	Header textproto.MIMEHeader
	Body   []byte
	Stderr []byte
}

// Get sends one GET request with the given CGI params to the FastCGI socket.
func Get(ctx context.Context, socket string, params map[string]string, timeout time.Duration) (Response, error) {
	d := net.Dialer{Timeout: timeout}
	conn, err := d.DialContext(ctx, "unix", socket)
	if err != nil {
		return Response{}, err
	}
	defer func() { _ = conn.Close() }()
	_ = conn.SetDeadline(time.Now().Add(timeout))

	var req bytes.Buffer
	begin := []byte{0, roleResponder, 0, 0, 0, 0, 0, 0} // role, flags (no keep-alive), reserved
	writeRecord(&req, typeBeginRequest, begin)
	writeRecord(&req, typeParams, encodeParams(params))
	writeRecord(&req, typeParams, nil)
	writeRecord(&req, typeStdin, nil)
	if _, err := conn.Write(req.Bytes()); err != nil {
		return Response{}, err
	}

	var stdout, stderr bytes.Buffer
	r := bufio.NewReader(conn)
	for {
		typ, content, err := readRecord(r)
		if err != nil {
			return Response{}, fmt.Errorf("fcgi: %w", err)
		}
		switch typ {
		case typeStdout:
			stdout.Write(content)
		case typeStderr:
			stderr.Write(content)
		case typeEndRequest:
			resp, err := parse(stdout.Bytes())
			resp.Stderr = stderr.Bytes()
			return resp, err
		}
		if stdout.Len()+stderr.Len() > maxResponse {
			return Response{}, errors.New("fcgi: response too large")
		}
	}
}

func writeRecord(w *bytes.Buffer, typ byte, content []byte) {
	for {
		n := len(content)
		if n > 65535 {
			n = 65535
		}
		pad := (8 - n%8) % 8
		hdr := []byte{1, typ, 0, requestID, byte(n >> 8), byte(n), byte(pad), 0}
		w.Write(hdr)
		w.Write(content[:n])
		w.Write(make([]byte, pad))
		content = content[n:]
		if len(content) == 0 {
			return
		}
	}
}

func readRecord(r *bufio.Reader) (byte, []byte, error) {
	var hdr [8]byte
	if _, err := io.ReadFull(r, hdr[:]); err != nil {
		return 0, nil, err
	}
	if hdr[0] != 1 {
		return 0, nil, errors.New("unsupported FastCGI version")
	}
	n := int(binary.BigEndian.Uint16(hdr[4:6]))
	pad := int(hdr[6])
	buf := make([]byte, n+pad)
	if _, err := io.ReadFull(r, buf); err != nil {
		return 0, nil, err
	}
	return hdr[1], buf[:n], nil
}

func encodeParams(params map[string]string) []byte {
	var b bytes.Buffer
	for k, v := range params {
		writeLen(&b, len(k))
		writeLen(&b, len(v))
		b.WriteString(k)
		b.WriteString(v)
	}
	return b.Bytes()
}

func writeLen(b *bytes.Buffer, n int) {
	if n < 128 {
		b.WriteByte(byte(n))
		return
	}
	var x [4]byte
	binary.BigEndian.PutUint32(x[:], uint32(n)|0x80000000)
	b.Write(x[:])
}

// parse splits a CGI response into status, headers and body. Without a Status header, PHP means
// 200.
func parse(out []byte) (Response, error) {
	resp := Response{Status: 200, Header: textproto.MIMEHeader{}}
	tp := textproto.NewReader(bufio.NewReader(bytes.NewReader(out)))
	h, err := tp.ReadMIMEHeader()
	if err != nil && !errors.Is(err, io.EOF) {
		return resp, fmt.Errorf("fcgi: malformed response headers: %w", err)
	}
	resp.Header = h
	if s := h.Get("Status"); s != "" {
		code, convErr := strconv.Atoi(strings.Fields(s)[0])
		if convErr != nil {
			return resp, fmt.Errorf("fcgi: malformed status %q", s)
		}
		resp.Status = code
	}
	if i := bytes.Index(out, []byte("\r\n\r\n")); i >= 0 {
		resp.Body = out[i+4:]
	} else if i := bytes.Index(out, []byte("\n\n")); i >= 0 {
		resp.Body = out[i+2:]
	}
	return resp, nil
}
