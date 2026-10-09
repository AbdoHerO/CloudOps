// Package files is the File Manager's filesystem layer. It runs inside the files helper: a
// process the agent starts as the application's own Linux user, never as root (cmd/cloudops-agent
// "files-helper"). Whatever the input, it can only reach the application's areas:
//
//   - every path is checked lexically first (relative, no "..", no control characters), then
//     resolved with openat2(RESOLVE_BENEATH|RESOLVE_NO_SYMLINKS|RESOLVE_NO_MAGICLINKS|RESOLVE_NO_XDEV)
//     from the area's directory, so a symlink, an absolute path or a mount point never leads out;
//   - names and moves are applied with *at() calls on directory descriptors, never by path;
//   - it runs with the application user's rights, so other applications, the agent's state and
//     the system stay out of reach even if a check were wrong, and new files belong to that user;
//   - protected files (.env, private keys, credentials) are never read, written, moved or deleted.
package files

import (
	"errors"
	"fmt"
	"path"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"
)

// Areas a File Manager request may name. Each maps to a directory of the application.
const (
	AreaSource  = "source"  // <app>/source: the website's own files (uploaded websites deploy from it)
	AreaLive    = "live"    // the live release (<app>/current): changes apply at once, until the next deployment
	AreaStorage = "storage" // <app>/shared/storage: files kept across deployments (uploads, Laravel storage)
	AreaLogs    = "logs"    // <app>/logs: deployment logs, read-only
)

// Areas lists the areas in display order.
var Areas = []string{AreaSource, AreaLive, AreaStorage, AreaLogs}

// ReadOnly reports whether an area refuses every change.
func ReadOnly(area string) bool { return area == AreaLogs }

// Limits bound what one request may do. The agent passes its configured values to the helper.
type Limits struct {
	EditorBytes  int64 `json:"editor_bytes"`  // largest file opened in the editor (default 2 MiB)
	UploadBytes  int64 `json:"upload_bytes"`  // largest uploaded or written file (default 1 GiB)
	ExtractBytes int64 `json:"extract_bytes"` // most bytes an archive may expand to (default 2 GiB)
	CopyBytes    int64 `json:"copy_bytes"`    // most bytes one copy or archive may read (default 2 GiB)
	Entries      int   `json:"entries"`       // most entries one copy, delete, archive or extract may touch (default 20000)
	ListEntries  int   `json:"list_entries"`  // most names read from one directory (default 20000)
	ReserveBytes int64 `json:"reserve_bytes"` // free space always left on the disk (default 512 MiB)
}

// DefaultLimits are the limits when the configuration sets none.
func DefaultLimits() Limits {
	return Limits{EditorBytes: 2 << 20, UploadBytes: 1 << 30, ExtractBytes: 2 << 30, CopyBytes: 2 << 30,
		Entries: 20000, ListEntries: 20000, ReserveBytes: 512 << 20}
}

// Error is a refusal or failure the helper reports; Code is one of the agent protocol's codes.
type Error struct {
	Code    string `json:"code"`
	Message string `json:"message"`
}

func (e *Error) Error() string { return e.Code + ": " + e.Message }

func errf(code, format string, a ...any) *Error {
	return &Error{Code: code, Message: fmt.Sprintf(format, a...)}
}

// Codes used by the helper (a subset of the agent's protocol codes).
const (
	CodeInvalid  = "invalid_params"
	CodeNotFound = "not_found"
	CodeConflict = "conflict"
	CodeDenied   = "denied_resource"
	CodeState    = "precondition_failed"
	CodeFailed   = "operation_failed"
)

const (
	maxPath      = 4096
	maxComponent = 255
	maxDepth     = 64
)

// CleanPath validates a path relative to an area and returns its components. "" (or ".") is
// the area itself. Refused: absolute paths, "..", ".", empty components, NUL and control
// characters, invalid UTF-8, a component over 255 bytes, more than 64 levels.
func CleanPath(p string) ([]string, error) {
	if p == "" || p == "." {
		return nil, nil
	}
	if len(p) > maxPath {
		return nil, errf(CodeInvalid, "the path is too long")
	}
	if !utf8.ValidString(p) {
		return nil, errf(CodeInvalid, "the path is not valid UTF-8")
	}
	if strings.HasPrefix(p, "/") {
		return nil, errf(CodeInvalid, "the path must be relative to the area")
	}
	parts := strings.Split(strings.TrimSuffix(p, "/"), "/")
	if len(parts) > maxDepth {
		return nil, errf(CodeInvalid, "the path is too deep")
	}
	for _, c := range parts {
		if err := CheckName(c); err != nil {
			return nil, err
		}
	}
	return parts, nil
}

// CheckName validates one file name (a single path component).
func CheckName(name string) error {
	switch {
	case name == "" || name == "." || name == "..":
		return errf(CodeInvalid, "%q is not a valid name", name)
	case len(name) > maxComponent:
		return errf(CodeInvalid, "a name is longer than 255 bytes")
	case !utf8.ValidString(name):
		return errf(CodeInvalid, "a name is not valid UTF-8")
	case strings.ContainsRune(name, '/'):
		return errf(CodeInvalid, "a name cannot contain /")
	}
	for _, r := range name {
		if r < 0x20 || r == 0x7f {
			return errf(CodeInvalid, "a name cannot contain control characters")
		}
	}
	return nil
}

var (
	protectedExact = map[string]bool{
		".env": true, ".ssh": true, ".git-credentials": true, ".netrc": true, ".npmrc": true, ".pgpass": true,
		"auth.json": true, ".my.cnf": true, ".htpasswd": true, ".cloudops": true,
		"id_rsa": true, "id_dsa": true, "id_ecdsa": true, "id_ed25519": true,
	}
	protectedSuffix = []string{".pem", ".key", ".p12", ".pfx", ".jks", ".keystore", ".gpg", ".asc"}
	envVariant      = regexp.MustCompile(`^\.env\..+$`)
)

// Protected reports whether a name is a secret the File Manager never exposes or changes:
// .env files (except .env.example), private keys and certificates' keys, credential files.
// Environment variables are managed on the Environment page instead.
func Protected(name string) bool {
	n := strings.ToLower(name)
	if protectedExact[n] {
		return true
	}
	if envVariant.MatchString(n) && n != ".env.example" && n != ".env.dist" && n != ".env.sample" {
		return true
	}
	for _, s := range protectedSuffix {
		if strings.HasSuffix(n, s) {
			return true
		}
	}
	return false
}

// protectedPath reports the first protected component of a path, if any.
func protectedPath(parts []string) (string, bool) {
	for _, p := range parts {
		if Protected(p) {
			return p, true
		}
	}
	return "", false
}

// errProtected refuses an operation on a protected file.
func errProtected(name string) *Error {
	if strings.HasPrefix(strings.ToLower(name), ".env") {
		return errf(CodeDenied, "%s is protected: manage the website's settings on its Environment page", name)
	}
	return errf(CodeDenied, "%s is protected: the File Manager never opens or changes private keys and credentials", name)
}

// tmpPrefix starts the names of the helper's temporary files (skipped by listings and archives).
const tmpPrefix = ".cloudops-"

// join returns the display path of parts.
func join(parts []string) string { return path.Join(parts...) }

// textExtensions open in the editor (by extension; the content must also be valid UTF-8 text).
var textExtensions = map[string]bool{
	"php": true, "phtml": true, "blade.php": true, "html": true, "htm": true, "css": true, "scss": true, "sass": true, "less": true,
	"js": true, "mjs": true, "cjs": true, "ts": true, "tsx": true, "jsx": true, "vue": true, "svelte": true, "json": true,
	"yml": true, "yaml": true, "xml": true, "svg": true, "md": true, "markdown": true, "txt": true, "csv": true, "ini": true,
	"conf": true, "env": true, "example": true, "lock": true, "log": true, "sql": true, "sh": true, "htaccess": true,
	"toml": true, "neon": true, "twig": true, "editorconfig": true, "gitignore": true, "gitattributes": true, "map": true,
}

// Editable reports whether a file of this name and size opens in the editor.
func Editable(name string, size int64, limit int64) bool {
	if size > limit {
		return false
	}
	n := strings.ToLower(name)
	if n == "artisan" || n == "makefile" || n == "dockerfile" || n == "license" || n == "readme" || n == "procfile" {
		return true
	}
	if i := strings.LastIndexByte(n, '.'); i >= 0 {
		return textExtensions[n[i+1:]]
	}
	return false
}

// ErrUnsupported is returned where the helper cannot run (it needs Linux openat2).
var ErrUnsupported = errors.New("files: the file manager needs Linux 5.6 or later")

func trimZero(v float64) string { return strings.TrimSuffix(strconv.FormatFloat(v, 'f', 1, 64), ".0") }

func itoa(v int64) string { return strconv.FormatInt(v, 10) }
