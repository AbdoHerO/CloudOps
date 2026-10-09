//go:build linux

package files

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"sort"
	"strings"
	"time"
	"unicode/utf8"

	"golang.org/x/sys/unix"
)

// Entry is one file or folder in a listing.
type Entry struct {
	Name      string `json:"name"`
	Path      string `json:"path,omitempty"` // set by search: the path within the area
	Type      string `json:"type"`           // dir, file, link or other
	Size      int64  `json:"size"`
	Modified  string `json:"modified"`
	Mode      string `json:"mode"`
	Protected bool   `json:"protected,omitempty"`
	Target    string `json:"target,omitempty"` // a symbolic link's target, shown but never followed
	Editable  bool   `json:"editable,omitempty"`
}

func entry(dirfd int, name string, st unix.Stat_t, l Limits) Entry {
	e := Entry{Name: name, Type: kind(st.Mode), Size: st.Size, Mode: fmt.Sprintf("%04o", st.Mode&0o7777),
		Modified: time.Unix(st.Mtim.Sec, 0).UTC().Format(time.RFC3339), Protected: Protected(name)}
	switch e.Type {
	case "link":
		if t, err := readlinkat(dirfd, name); err == nil {
			if len(t) > 512 {
				t = t[:512] + "…"
			}
			e.Target = t
		}
	case "file":
		e.Editable = !e.Protected && Editable(name, st.Size, l.EditorBytes)
	case "dir":
		e.Size = 0
	}
	return e
}

func run(req *Request, in io.Reader, out io.Writer) (any, error) {
	unix.Umask(0o027)
	if req.Op == "publish" {
		return publish(req)
	}
	parts, err := CleanPath(req.Path)
	if err != nil {
		return nil, err
	}
	create := req.Op == "write" || req.Op == "upload" || req.Op == "mkdir" || req.Op == "extract"
	r, exists, err := openArea(req.AppsRoot, req.Slug, req.Area, create && req.Area == AreaSource)
	if err != nil {
		return nil, err
	}
	if !exists {
		if req.Op == "list" {
			return map[string]any{"area": req.Area, "path": "", "exists": false, "entries": []Entry{}, "total": 0, "truncated": false}, nil
		}
		return nil, errf(CodeNotFound, "the website has no source files yet: upload some first")
	}
	defer r.close()
	switch req.Op {
	case "list":
		return r.list(parts, req)
	case "stat":
		return r.stat(parts, req.Limits)
	case "read":
		return r.read(parts, req.Limits)
	case "write", "upload":
		max := req.Limits.UploadBytes
		if req.Op == "write" {
			max = req.Limits.EditorBytes
		}
		return r.write(parts, in, req, max)
	case "mkdir":
		return r.mkdir(parts, req.Parents)
	case "rename":
		return r.rename(parts, req.Name)
	case "move":
		return r.move(req.Paths, req.To)
	case "copy":
		return r.copy(req.Paths, req.To, req.Limits)
	case "delete":
		return r.remove(req.Paths, req.Limits)
	case "search":
		return r.search(parts, req.Query, req.Limits)
	case "archive":
		return r.archive(req.Paths, req.To, req.Limits)
	case "extract":
		return r.extract(parts, req)
	case "download":
		return nil, r.download(parts, out, req.Limits)
	case "detect":
		return r.detect(parts)
	}
	return nil, errf(CodeInvalid, "unknown operation %q", req.Op)
}

func (r *root) list(parts []string, req *Request) (any, error) {
	fd, err := r.dir(parts)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), join(parts))
	defer func() { _ = f.Close() }()
	names, err := f.Readdirnames(req.Limits.ListEntries + 1)
	if err != nil && !errors.Is(err, io.EOF) {
		return nil, mapErr(err, join(parts))
	}
	truncated := len(names) > req.Limits.ListEntries
	if truncated {
		names = names[:req.Limits.ListEntries]
	}
	entries := make([]Entry, 0, len(names))
	for _, n := range names {
		if strings.HasPrefix(n, tmpPrefix) {
			continue
		}
		st, err := lstatAt(fd, n)
		if err != nil {
			continue // removed meanwhile
		}
		entries = append(entries, entry(fd, n, st, req.Limits))
	}
	sortEntries(entries, req.Sort)
	total := len(entries)
	limit := req.Limit
	if limit <= 0 || limit > 1000 {
		limit = 500
	}
	offset := min(max(req.Offset, 0), total)
	end := min(offset+limit, total)
	return map[string]any{"area": r.area, "path": join(parts), "exists": true, "entries": entries[offset:end],
		"total": total, "offset": offset, "limit": limit, "truncated": truncated, "read_only": ReadOnly(r.area)}, nil
}

// sortEntries puts folders first, then sorts by name (natural, case-insensitive), size or date.
func sortEntries(e []Entry, by string) {
	sort.SliceStable(e, func(i, j int) bool {
		di, dj := e[i].Type == "dir", e[j].Type == "dir"
		if di != dj {
			return di
		}
		switch by {
		case "size":
			if e[i].Size != e[j].Size {
				return e[i].Size > e[j].Size
			}
		case "modified":
			if e[i].Modified != e[j].Modified {
				return e[i].Modified > e[j].Modified
			}
		}
		return strings.ToLower(e[i].Name) < strings.ToLower(e[j].Name)
	})
}

func (r *root) stat(parts []string, l Limits) (any, error) {
	if len(parts) == 0 {
		var st unix.Stat_t
		if err := unix.Fstat(r.fd, &st); err != nil {
			return nil, mapErr(err, r.area)
		}
		e := entry(r.fd, r.area, st, l)
		e.Name = ""
		return e, nil
	}
	dir, name, err := r.parent(parts)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(dir) }()
	st, err := lstatAt(dir, name)
	if err != nil {
		return nil, mapErr(err, join(parts))
	}
	e := entry(dir, name, st, l)
	e.Path = join(parts)
	return e, nil
}

// openRegular opens an existing regular file for reading (never a symlink, FIFO or device).
func (r *root) openRegular(parts []string) (*os.File, unix.Stat_t, error) {
	var st unix.Stat_t
	if p, bad := protectedPath(parts); bad {
		return nil, st, errProtected(p)
	}
	fd, err := openat2(r.fd, join(parts), unix.O_RDONLY|unix.O_NONBLOCK|unix.O_NOFOLLOW, 0)
	if err != nil {
		return nil, st, mapErr(err, join(parts))
	}
	if err := unix.Fstat(fd, &st); err != nil || st.Mode&unix.S_IFMT != unix.S_IFREG {
		_ = unix.Close(fd)
		return nil, st, errf(CodeInvalid, "%s is not a regular file", join(parts))
	}
	return os.NewFile(uintptr(fd), join(parts)), st, nil
}

// read returns a text file for the editor, with its SHA-256 (sent back on save to detect a
// change made meanwhile). A binary or larger file is described, not returned.
func (r *root) read(parts []string, l Limits) (any, error) {
	f, st, err := r.openRegular(parts)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	res := map[string]any{"path": join(parts), "size": st.Size, "modified": time.Unix(st.Mtim.Sec, 0).UTC().Format(time.RFC3339)}
	if st.Size > l.EditorBytes {
		res["too_large"] = true
		return res, nil
	}
	b, err := io.ReadAll(io.LimitReader(f, l.EditorBytes+1))
	if err != nil {
		return nil, mapErr(err, join(parts))
	}
	sum := sha256.Sum256(b)
	res["sha256"] = hex.EncodeToString(sum[:])
	head := b
	if len(head) > 8000 {
		head = head[:8000]
	}
	if !utf8.Valid(b) || strings.ContainsRune(string(head), 0) {
		res["binary"] = true
		return res, nil
	}
	res["content"] = string(b)
	return res, nil
}

// write creates or replaces a file with the bytes on stdin: they go to a temporary file in the
// same folder, which is renamed over the target only once complete, so a failed or partial
// upload never leaves a truncated file behind.
func (r *root) write(parts []string, in io.Reader, req *Request, max int64) (any, error) {
	if len(parts) == 0 {
		return nil, errf(CodeInvalid, "a file name is needed")
	}
	if p, bad := protectedPath(parts); bad {
		return nil, errProtected(p)
	}
	if req.Size > max {
		return nil, errf(CodeState, "%s is too large (%s; the limit is %s)", parts[len(parts)-1], human(req.Size), human(max))
	}
	var dir int
	var err error
	if req.Parents {
		dir, err = r.ensureDir(parts[:len(parts)-1])
	} else {
		dir, err = r.dir(parts[:len(parts)-1])
	}
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(dir) }()
	name := parts[len(parts)-1]
	if err := needSpace(dir, req.Size, req.Limits); err != nil {
		return nil, err
	}
	mode := uint32(0o640)
	st, statErr := lstatAt(dir, name)
	switch {
	case statErr == nil && st.Mode&unix.S_IFMT != unix.S_IFREG:
		return nil, errf(CodeConflict, "%s exists and is not a file", join(parts))
	case statErr == nil && !req.Overwrite && req.ExpectedSHA256 == "":
		return nil, errf(CodeConflict, "%s already exists", join(parts))
	case statErr == nil:
		mode = st.Mode & 0o777
		if req.ExpectedSHA256 != "" {
			sum, err := r.sha256(parts)
			if err != nil {
				return nil, err
			}
			if sum != req.ExpectedSHA256 {
				return nil, errf(CodeConflict, "%s changed since it was opened (a deployment or another window): reload it before saving", join(parts))
			}
		}
	case !errors.Is(statErr, unix.ENOENT):
		return nil, mapErr(statErr, join(parts))
	case req.ExpectedSHA256 != "":
		return nil, errf(CodeConflict, "%s was deleted since it was opened", join(parts))
	}
	tmp := tmpName()
	fd, err := unix.Openat(dir, tmp, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, mode)
	if err != nil {
		return nil, mapErr(err, join(parts))
	}
	f := os.NewFile(uintptr(fd), tmp)
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(f, h), io.LimitReader(in, max+1))
	if err == nil && n > max {
		err = errf(CodeState, "%s is larger than the limit of %s", name, human(max))
	}
	if err == nil && req.Size > 0 && n != req.Size {
		err = errf(CodeFailed, "the upload of %s is incomplete (%s of %s)", name, human(n), human(req.Size))
	}
	if err == nil {
		err = f.Chmod(os.FileMode(mode))
	}
	if err == nil {
		err = f.Sync()
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		if req.Overwrite || req.ExpectedSHA256 != "" {
			err = unix.Renameat(dir, tmp, dir, name)
		} else {
			err = unix.Renameat2(dir, tmp, dir, name, unix.RENAME_NOREPLACE)
		}
	}
	if err != nil {
		_ = unix.Unlinkat(dir, tmp, 0)
		return nil, mapErr(err, join(parts))
	}
	return map[string]any{"path": join(parts), "size": n, "sha256": hex.EncodeToString(h.Sum(nil)), "replaced": statErr == nil}, nil
}

func (r *root) sha256(parts []string) (string, error) {
	f, _, err := r.openRegular(parts)
	if err != nil {
		return "", err
	}
	defer func() { _ = f.Close() }()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", mapErr(err, join(parts))
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

func (r *root) mkdir(parts []string, parents bool) (any, error) {
	if p, bad := protectedPath(parts); bad {
		return nil, errProtected(p)
	}
	if parents {
		fd, err := r.ensureDir(parts)
		if err != nil {
			return nil, err
		}
		_ = unix.Close(fd)
		return map[string]any{"path": join(parts)}, nil
	}
	dir, name, err := r.parent(parts)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(dir) }()
	if err := unix.Mkdirat(dir, name, 0o750); err != nil {
		return nil, mapErr(err, join(parts))
	}
	return map[string]any{"path": join(parts)}, nil
}

func (r *root) rename(parts []string, newName string) (any, error) {
	if err := CheckName(newName); err != nil {
		return nil, err
	}
	if p, bad := protectedPath(append(append([]string{}, parts...), newName)); bad {
		return nil, errProtected(p)
	}
	dir, name, err := r.parent(parts)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(dir) }()
	if err := unix.Renameat2(dir, name, dir, newName, unix.RENAME_NOREPLACE); err != nil {
		return nil, mapErr(err, newName)
	}
	return map[string]any{"path": join(append(parts[:len(parts)-1:len(parts)-1], newName))}, nil
}

// items validates several paths of the area (a selection); none may be the area itself.
func items(paths []string) ([][]string, error) {
	if len(paths) == 0 || len(paths) > 1000 {
		return nil, errf(CodeInvalid, "select between 1 and 1000 items")
	}
	out := make([][]string, 0, len(paths))
	for _, p := range paths {
		parts, err := CleanPath(p)
		if err != nil {
			return nil, err
		}
		if len(parts) == 0 {
			return nil, errf(CodeInvalid, "the whole area cannot be selected")
		}
		if bad, ok := protectedPath(parts); ok {
			return nil, errProtected(bad)
		}
		out = append(out, parts)
	}
	return out, nil
}

func (r *root) move(paths []string, to string) (any, error) {
	list, err := items(paths)
	if err != nil {
		return nil, err
	}
	dest, err := CleanPath(to)
	if err != nil {
		return nil, err
	}
	dfd, err := r.dir(dest)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(dfd) }()
	moved := []string{}
	for _, parts := range list {
		dir, name, err := r.parent(parts)
		if err != nil {
			return nil, err
		}
		err = unix.Renameat2(dir, name, dfd, name, unix.RENAME_NOREPLACE)
		_ = unix.Close(dir)
		if err != nil {
			return map[string]any{"moved": moved}, mapErr(err, join(append(dest[:len(dest):len(dest)], name)))
		}
		moved = append(moved, join(append(dest[:len(dest):len(dest)], name)))
	}
	return map[string]any{"moved": moved}, nil
}

// walkStats counts what a tree holds before anything is changed.
type walkStats struct {
	entries, protected, skipped int
	bytes                       int64
	firstProtected              string
}

// scan walks a tree without following symlinks, up to limit entries.
func scan(dirfd int, name, rel string, s *walkStats, limit int) error {
	st, err := lstatAt(dirfd, name)
	if err != nil {
		return mapErr(err, rel)
	}
	s.entries++
	if s.entries > limit {
		return errf(CodeState, "more than %d files and folders: too many for one operation", limit)
	}
	if Protected(name) {
		s.protected++
		if s.firstProtected == "" {
			s.firstProtected = rel
		}
		return nil
	}
	switch kind(st.Mode) {
	case "file":
		s.bytes += st.Size
	case "dir":
		fd, err := openat2(dirfd, name, unix.O_RDONLY|unix.O_DIRECTORY, 0)
		if err != nil {
			return mapErr(err, rel)
		}
		f := os.NewFile(uintptr(fd), rel)
		names, err := f.Readdirnames(-1)
		if err != nil {
			_ = f.Close()
			return mapErr(err, rel)
		}
		for _, n := range names {
			if err := scan(fd, n, rel+"/"+n, s, limit); err != nil {
				_ = f.Close()
				return err
			}
		}
		_ = f.Close()
	default:
		s.skipped++
	}
	return nil
}

func (r *root) copy(paths []string, to string, l Limits) (any, error) {
	list, err := items(paths)
	if err != nil {
		return nil, err
	}
	dest, err := CleanPath(to)
	if err != nil {
		return nil, err
	}
	dfd, err := r.dir(dest)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(dfd) }()
	var s walkStats
	for _, parts := range list {
		dir, name, err := r.parent(parts)
		if err != nil {
			return nil, err
		}
		err = scan(dir, name, join(parts), &s, l.Entries)
		_ = unix.Close(dir)
		if err != nil {
			return nil, err
		}
	}
	if s.bytes > l.CopyBytes {
		return nil, errf(CodeState, "the selection holds %s: more than the %s one copy may handle", human(s.bytes), human(l.CopyBytes))
	}
	if err := needSpace(dfd, s.bytes, l); err != nil {
		return nil, err
	}
	copied := []string{}
	var c copier
	for _, parts := range list {
		dir, name, err := r.parent(parts)
		if err != nil {
			return nil, err
		}
		target := name
		if sameDir(r, dir, dfd) {
			target = freeName(dfd, name)
		}
		err = c.tree(dir, name, dfd, target)
		_ = unix.Close(dir)
		if err != nil {
			return map[string]any{"copied": copied}, err
		}
		copied = append(copied, join(append(dest[:len(dest):len(dest)], target)))
	}
	return map[string]any{"copied": copied, "skipped": c.skipped}, nil
}

// sameDir reports whether two descriptors are the same folder (copying next to the original).
func sameDir(_ *root, a, b int) bool {
	var sa, sb unix.Stat_t
	return unix.Fstat(a, &sa) == nil && unix.Fstat(b, &sb) == nil && sa.Dev == sb.Dev && sa.Ino == sb.Ino
}

// freeName returns "name (copy)", "name (copy 2)"… for a copy made in the same folder.
func freeName(dirfd int, name string) string {
	base, ext := name, ""
	if i := strings.LastIndexByte(name, '.'); i > 0 {
		base, ext = name[:i], name[i:]
	}
	for n := 1; n < 1000; n++ {
		cand := base + " (copy)" + ext
		if n > 1 {
			cand = fmt.Sprintf("%s (copy %d)%s", base, n, ext)
		}
		if _, err := lstatAt(dirfd, cand); errors.Is(err, unix.ENOENT) {
			return cand
		}
	}
	return name + " (copy)"
}

// copier copies trees: folders and regular files only; symlinks, special files and protected
// files are skipped and counted.
type copier struct{ files, skipped int }

func (c *copier) tree(sdir int, name string, ddir int, target string) error {
	st, err := lstatAt(sdir, name)
	if err != nil {
		return mapErr(err, name)
	}
	if Protected(name) {
		c.skipped++
		return nil
	}
	switch kind(st.Mode) {
	case "dir":
		if err := unix.Mkdirat(ddir, target, 0o750); err != nil {
			return mapErr(err, target)
		}
		sfd, err := openat2(sdir, name, unix.O_RDONLY|unix.O_DIRECTORY, 0)
		if err != nil {
			return mapErr(err, name)
		}
		defer func() { _ = unix.Close(sfd) }()
		dfd, err := openat2(ddir, target, unix.O_RDONLY|unix.O_DIRECTORY, 0)
		if err != nil {
			return mapErr(err, target)
		}
		defer func() { _ = unix.Close(dfd) }()
		names, err := listNames(sfd)
		if err != nil {
			return mapErr(err, name)
		}
		for _, n := range names {
			if strings.HasPrefix(n, tmpPrefix) {
				continue
			}
			if err := c.tree(sfd, n, dfd, n); err != nil {
				return err
			}
		}
		return nil
	case "file":
		in, err := openat2(sdir, name, unix.O_RDONLY|unix.O_NOFOLLOW|unix.O_NONBLOCK, 0)
		if err != nil {
			return mapErr(err, name)
		}
		src := os.NewFile(uintptr(in), name)
		defer func() { _ = src.Close() }()
		out, err := unix.Openat(ddir, target, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, fileMode(st.Mode))
		if err != nil {
			return mapErr(err, target)
		}
		dst := os.NewFile(uintptr(out), target)
		_, err = io.Copy(dst, src)
		if cerr := dst.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			_ = unix.Unlinkat(ddir, target, 0)
			return mapErr(err, target)
		}
		c.files++
		return nil
	default:
		c.skipped++
		return nil
	}
}

// listNames reads every name of an open folder without closing it.
func listNames(dirfd int) ([]string, error) {
	dup, err := unix.Dup(dirfd)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(dup), "")
	defer func() { _ = f.Close() }()
	if _, err := f.Seek(0, io.SeekStart); err != nil {
		return nil, err
	}
	return f.Readdirnames(-1)
}

// deleteLimit allows deleting large trees (node_modules, vendor) that copies would refuse.
const deleteLimit = 500000

func (r *root) remove(paths []string, l Limits) (any, error) {
	list, err := items(paths)
	if err != nil {
		return nil, err
	}
	// Everything is checked first: nothing is deleted if one item holds a protected file.
	for _, parts := range list {
		dir, name, err := r.parent(parts)
		if err != nil {
			return nil, err
		}
		var s walkStats
		err = scan(dir, name, join(parts), &s, deleteLimit)
		_ = unix.Close(dir)
		if err != nil {
			return nil, err
		}
		if s.protected > 0 {
			return nil, errf(CodeDenied, "%s contains %s, which is protected: nothing was deleted", join(parts), s.firstProtected)
		}
	}
	deleted := []string{}
	for _, parts := range list {
		dir, name, err := r.parent(parts)
		if err != nil {
			return nil, err
		}
		err = removeAt(dir, name)
		_ = unix.Close(dir)
		if err != nil {
			return map[string]any{"deleted": deleted}, err
		}
		deleted = append(deleted, join(parts))
	}
	return map[string]any{"deleted": deleted}, nil
}

// removeAt deletes a file, a symlink (never its target) or a folder and everything in it.
func removeAt(dirfd int, name string) error {
	st, err := lstatAt(dirfd, name)
	if err != nil {
		return mapErr(err, name)
	}
	if kind(st.Mode) != "dir" {
		return mapErr(unix.Unlinkat(dirfd, name, 0), name)
	}
	fd, err := openat2(dirfd, name, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		return mapErr(err, name)
	}
	names, err := listNames(fd)
	if err == nil {
		for _, n := range names {
			if err = removeAt(fd, n); err != nil {
				break
			}
		}
	}
	_ = unix.Close(fd)
	if err != nil {
		return err
	}
	if err := unix.Unlinkat(dirfd, name, unix.AT_REMOVEDIR); err != nil {
		return mapErr(err, name)
	}
	return nil
}

// search finds names containing query below a folder (case-insensitive), breadth first.
func (r *root) search(parts []string, query string, l Limits) (any, error) {
	q := strings.ToLower(strings.TrimSpace(query))
	if q == "" || len(q) > 100 || strings.ContainsRune(q, '/') {
		return nil, errf(CodeInvalid, "type 1 to 100 characters of a file name")
	}
	start, err := r.dir(parts)
	if err != nil {
		return nil, err
	}
	type node struct {
		fd  int
		rel []string
	}
	queue := []node{{start, parts}}
	results := []Entry{}
	visited, truncated := 0, false
	for len(queue) > 0 {
		n := queue[0]
		queue = queue[1:]
		names, err := listNames(n.fd)
		if err == nil {
			sort.Strings(names)
			for _, name := range names {
				if strings.HasPrefix(name, tmpPrefix) {
					continue
				}
				visited++
				if visited > 50000 || len(results) >= 200 {
					truncated = true
					break
				}
				st, err := lstatAt(n.fd, name)
				if err != nil {
					continue
				}
				rel := append(n.rel[:len(n.rel):len(n.rel)], name)
				if strings.Contains(strings.ToLower(name), q) {
					e := entry(n.fd, name, st, l)
					e.Path = join(rel)
					results = append(results, e)
				}
				if kind(st.Mode) == "dir" && !Protected(name) && len(rel) < maxDepth {
					if fd, err := openat2(n.fd, name, unix.O_RDONLY|unix.O_DIRECTORY, 0); err == nil {
						queue = append(queue, node{fd, rel})
					}
				}
			}
		}
		_ = unix.Close(n.fd)
		if truncated {
			break
		}
	}
	for _, n := range queue {
		_ = unix.Close(n.fd)
	}
	return map[string]any{"query": query, "path": join(parts), "results": results, "truncated": truncated}, nil
}
