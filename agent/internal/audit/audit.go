// Package audit writes the agent's audit log: one JSON line per request, root-only, rotated by
// size. Secret parameters are replaced by "***" before anything is written.
package audit

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"time"
)

// Caller identifies who sent a request.
type Caller struct {
	UID  uint32 `json:"uid"`
	GID  uint32 `json:"gid"`
	PID  int32  `json:"pid"`
	User string `json:"user,omitempty"`
	Role string `json:"role,omitempty"`
}

// Entry is one audit record.
type Entry struct {
	Time       string         `json:"time"`
	RequestID  string         `json:"request_id"`
	Caller     Caller         `json:"caller"`
	Op         string         `json:"op"`
	Params     map[string]any `json:"params,omitempty"`
	Outcome    string         `json:"outcome"` // "ok" or "error"
	ErrorCode  string         `json:"error_code,omitempty"`
	Detail     string         `json:"detail,omitempty"` // internal, secret-free
	DurationMS int64          `json:"duration_ms"`
}

// Logger appends entries to a file.
type Logger struct {
	mu       sync.Mutex
	path     string
	maxBytes int64
	keep     int
	f        *os.File
	size     int64
	now      func() time.Time
}

// Open opens (creating with mode 0600) the log at path.
func Open(path string, maxBytes int64, keep int) (*Logger, error) {
	if maxBytes <= 0 {
		maxBytes = 10 << 20
	}
	if keep <= 0 {
		keep = 5
	}
	l := &Logger{path: path, maxBytes: maxBytes, keep: keep, now: time.Now}
	if err := l.open(); err != nil {
		return nil, err
	}
	return l, nil
}

func (l *Logger) open() error {
	if err := os.MkdirAll(filepath.Dir(l.path), 0o750); err != nil {
		return err
	}
	f, err := os.OpenFile(l.path, os.O_WRONLY|os.O_APPEND|os.O_CREATE, 0o600)
	if err != nil {
		return err
	}
	if err := f.Chmod(0o600); err != nil {
		_ = f.Close()
		return err
	}
	fi, err := f.Stat()
	if err != nil {
		_ = f.Close()
		return err
	}
	l.f, l.size = f, fi.Size()
	return nil
}

// Write appends e. The time is set here.
func (l *Logger) Write(e Entry) error {
	e.Time = l.now().UTC().Format(time.RFC3339Nano)
	b, err := json.Marshal(e)
	if err != nil {
		return err
	}
	b = append(b, '\n')
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.size+int64(len(b)) > l.maxBytes {
		if err := l.rotate(); err != nil {
			return err
		}
	}
	n, err := l.f.Write(b)
	l.size += int64(n)
	return err
}

func (l *Logger) rotate() error {
	if err := l.f.Close(); err != nil {
		return err
	}
	for i := l.keep - 1; i >= 1; i-- {
		_ = os.Rename(fmt.Sprintf("%s.%d", l.path, i), fmt.Sprintf("%s.%d", l.path, i+1))
	}
	if err := os.Rename(l.path, l.path+".1"); err != nil && !os.IsNotExist(err) {
		return err
	}
	return l.open()
}

// Close closes the log.
func (l *Logger) Close() error {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.f.Close()
}

// MaxStringLen caps every string parameter written to the log.
const MaxStringLen = 200

// Mask decodes params and replaces secret keys (and any nested key in secrets) with "***".
// Strings longer than MaxStringLen are truncated. Non-object params are summarised.
func Mask(raw json.RawMessage, secrets []string) map[string]any {
	if len(raw) == 0 {
		return nil
	}
	var m map[string]any
	if err := json.Unmarshal(raw, &m); err != nil {
		return map[string]any{"_unreadable": true}
	}
	secret := map[string]bool{}
	for _, s := range secrets {
		secret[s] = true
	}
	return maskMap(m, secret)
}

func maskMap(m map[string]any, secret map[string]bool) map[string]any {
	out := make(map[string]any, len(m))
	for k, v := range m {
		if secret[k] {
			out[k] = "***"
			continue
		}
		out[k] = maskValue(v, secret)
	}
	return out
}

func maskValue(v any, secret map[string]bool) any {
	switch x := v.(type) {
	case string:
		if len(x) > MaxStringLen {
			return x[:MaxStringLen] + "…"
		}
		return x
	case map[string]any:
		return maskMap(x, secret)
	case []any:
		out := make([]any, len(x))
		for i, e := range x {
			out[i] = maskValue(e, secret)
		}
		return out
	default:
		return v
	}
}
