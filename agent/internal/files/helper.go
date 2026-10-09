package files

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"os"
	"regexp"
)

// HelperBinary is the agent's own executable, run as "cloudops-agent files-helper" with a
// website user's identity for every File Manager operation and every upload deployment.
const HelperBinary = "/usr/local/sbin/cloudops-agent"

// Request is what the agent sends the helper: one JSON line on stdin. For write and upload the
// file's bytes follow that line on stdin.
type Request struct {
	Op       string `json:"op"`
	AppsRoot string `json:"apps_root"`
	Slug     string `json:"slug"`
	Area     string `json:"area"`
	Path     string `json:"path,omitempty"`
	// Paths are several entries of the area (delete, move, copy, archive).
	Paths []string `json:"paths,omitempty"`
	// To is a destination: a folder (move, copy, extract) or the archive to create (archive).
	To string `json:"to,omitempty"`
	// Name is a new name (rename).
	Name   string `json:"name,omitempty"`
	Query  string `json:"query,omitempty"`
	Offset int    `json:"offset,omitempty"`
	Limit  int    `json:"limit,omitempty"`
	Sort   string `json:"sort,omitempty"`
	// Overwrite replaces existing files (write, upload, extract); otherwise they are a conflict.
	Overwrite bool `json:"overwrite,omitempty"`
	// Parents creates missing parent folders (mkdir, upload, extract).
	Parents bool `json:"parents,omitempty"`
	// ExpectedSHA256 makes a write fail if the file changed since it was opened in the editor.
	ExpectedSHA256 string `json:"expected_sha256,omitempty"`
	// StripRoot extracts the content of an archive's single top folder directly (GitHub ZIPs).
	StripRoot bool `json:"strip_root,omitempty"`
	// Size is the number of bytes that follow on stdin (write, upload).
	Size   int64  `json:"size,omitempty"`
	Limits Limits `json:"limits"`
}

// Ops the helper implements for the File Manager (each is offered as filesystem.<op>).
var Ops = map[string]bool{
	"list": true, "stat": true, "read": true, "write": true, "upload": true, "mkdir": true, "rename": true,
	"move": true, "copy": true, "delete": true, "search": true, "archive": true, "extract": true, "download": true,
	"detect": true,
}

// InternalOps are run by the agent itself and never offered as operations: publish copies an
// upload website's source folder into a new release during its deployment.
var InternalOps = map[string]bool{"publish": true}

var slugRe = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)

// Validate checks a request before anything is opened.
func (r *Request) Validate() *Error {
	if !Ops[r.Op] && !InternalOps[r.Op] {
		return errf(CodeInvalid, "unknown operation %q", r.Op)
	}
	if r.Op == "publish" && r.Area != AreaSource {
		return errf(CodeInvalid, "publish copies the source area")
	}
	if !slugRe.MatchString(r.Slug) {
		return errf(CodeInvalid, "invalid website name")
	}
	if r.AppsRoot == "" || r.AppsRoot[0] != '/' {
		return errf(CodeInvalid, "invalid applications root")
	}
	known := false
	for _, a := range Areas {
		known = known || a == r.Area
	}
	if !known {
		return errf(CodeInvalid, "unknown area %q", r.Area)
	}
	switch r.Op {
	case "list", "stat", "read", "download", "search", "detect", "publish":
	default:
		if ReadOnly(r.Area) {
			return errf(CodeDenied, "the %s area is read-only", r.Area)
		}
	}
	if r.Limits == (Limits{}) {
		r.Limits = DefaultLimits()
	}
	return nil
}

// Main runs the helper: it reads one request, performs it as the current (application) user and
// writes the JSON result on stdout (download writes the file's bytes there instead). A failure
// is written on stderr as a JSON Error and the exit status is 2. It refuses to run as root.
func Main(stdin io.Reader, stdout, stderr io.Writer) int {
	fail := func(e *Error) int {
		_ = json.NewEncoder(stderr).Encode(e)
		return 2
	}
	if os.Geteuid() == 0 {
		return fail(errf(CodeDenied, "the files helper never runs as root"))
	}
	in := bufio.NewReaderSize(stdin, 64<<10)
	line, err := in.ReadSlice('\n')
	if err != nil {
		return fail(errf(CodeInvalid, "the request line is missing or longer than 64 KiB"))
	}
	var req Request
	dec := json.NewDecoder(bytes.NewReader(line))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&req); err != nil {
		return fail(errf(CodeInvalid, "the request could not be decoded"))
	}
	if e := req.Validate(); e != nil {
		return fail(e)
	}
	result, err := run(&req, in, stdout)
	if err != nil {
		var fe *Error
		if errors.As(err, &fe) {
			return fail(fe)
		}
		return fail(errf(CodeFailed, "%v", err))
	}
	if req.Op == "download" {
		return 0
	}
	if err := json.NewEncoder(stdout).Encode(result); err != nil {
		return fail(errf(CodeFailed, "the result could not be written"))
	}
	return 0
}
