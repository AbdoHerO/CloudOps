//go:build linux

package files

import (
	"archive/zip"
	"errors"
	"io"
	"os"
	"strings"
	"time"

	"golang.org/x/sys/unix"
)

// fileMode is the mode of a file the helper creates: 0640, or 0750 when the original was
// executable by its owner (artisan, scripts). Never writable by the group, never readable by others.
func fileMode(orig uint32) uint32 {
	if orig&0o100 != 0 {
		return 0o750
	}
	return 0o640
}

// zipWriter adds trees to a ZIP stream: folders and regular files only (symlinks, special and
// protected files are skipped and counted), within the entry and byte limits.
type zipWriter struct {
	zw      *zip.Writer
	l       Limits
	entries int
	bytes   int64
	skipped int
}

func (z *zipWriter) add(dirfd int, name, rel string) error {
	if strings.HasPrefix(name, tmpPrefix) {
		return nil
	}
	if Protected(name) {
		z.skipped++
		return nil
	}
	st, err := lstatAt(dirfd, name)
	if err != nil {
		return mapErr(err, rel)
	}
	z.entries++
	if z.entries > z.l.Entries {
		return errf(CodeState, "more than %d files and folders: too many for one archive", z.l.Entries)
	}
	mod := time.Unix(st.Mtim.Sec, 0)
	switch kind(st.Mode) {
	case "dir":
		h := &zip.FileHeader{Name: rel + "/", Modified: mod}
		h.SetMode(os.ModeDir | 0o750)
		if _, err := z.zw.CreateHeader(h); err != nil {
			return err
		}
		fd, err := openat2(dirfd, name, unix.O_RDONLY|unix.O_DIRECTORY, 0)
		if err != nil {
			return mapErr(err, rel)
		}
		defer func() { _ = unix.Close(fd) }()
		names, err := listNames(fd)
		if err != nil {
			return mapErr(err, rel)
		}
		for _, n := range names {
			if err := z.add(fd, n, rel+"/"+n); err != nil {
				return err
			}
		}
		return nil
	case "file":
		z.bytes += st.Size
		if z.bytes > z.l.CopyBytes {
			return errf(CodeState, "the selection holds more than %s: too much for one archive", human(z.l.CopyBytes))
		}
		fd, err := openat2(dirfd, name, unix.O_RDONLY|unix.O_NOFOLLOW|unix.O_NONBLOCK, 0)
		if err != nil {
			return mapErr(err, rel)
		}
		f := os.NewFile(uintptr(fd), rel)
		defer func() { _ = f.Close() }()
		h := &zip.FileHeader{Name: rel, Method: zip.Deflate, Modified: mod}
		h.SetMode(os.FileMode(fileMode(st.Mode)))
		w, err := z.zw.CreateHeader(h)
		if err != nil {
			return err
		}
		if _, err := io.Copy(w, io.LimitReader(f, st.Size)); err != nil {
			return mapErr(err, rel)
		}
		return nil
	default:
		z.skipped++
		return nil
	}
}

// archive writes a ZIP of the selection to a new file of the area.
func (r *root) archive(paths []string, to string, l Limits) (any, error) {
	list, err := items(paths)
	if err != nil {
		return nil, err
	}
	out, err := CleanPath(to)
	if err != nil {
		return nil, err
	}
	if len(out) == 0 || !strings.HasSuffix(strings.ToLower(out[len(out)-1]), ".zip") {
		return nil, errf(CodeInvalid, "the archive name must end in .zip")
	}
	if p, bad := protectedPath(out); bad {
		return nil, errProtected(p)
	}
	odir, oname, err := r.parent(out)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(odir) }()
	if _, err := lstatAt(odir, oname); err == nil {
		return nil, errf(CodeConflict, "%s already exists", join(out))
	}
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
	if err := needSpace(odir, s.bytes, l); err != nil {
		return nil, err
	}
	tmp := tmpName()
	fd, err := unix.Openat(odir, tmp, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0o640)
	if err != nil {
		return nil, mapErr(err, join(out))
	}
	f := os.NewFile(uintptr(fd), tmp)
	z := &zipWriter{zw: zip.NewWriter(f), l: l}
	for _, parts := range list {
		dir, name, derr := r.parent(parts)
		if derr != nil {
			err = derr
			break
		}
		err = z.add(dir, name, name)
		_ = unix.Close(dir)
		if err != nil {
			break
		}
	}
	if err == nil {
		err = z.zw.Close()
	}
	if err == nil {
		err = f.Sync()
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		err = unix.Renameat2(odir, tmp, odir, oname, unix.RENAME_NOREPLACE)
	}
	if err != nil {
		_ = unix.Unlinkat(odir, tmp, 0)
		return nil, mapErr(err, join(out))
	}
	st, _ := lstatAt(odir, oname)
	return map[string]any{"path": join(out), "size": st.Size, "entries": z.entries, "skipped": z.skipped}, nil
}

// download streams a file, or a folder as a ZIP, to out.
func (r *root) download(parts []string, out io.Writer, l Limits) error {
	if p, bad := protectedPath(parts); bad {
		return errProtected(p)
	}
	var st unix.Stat_t
	if len(parts) == 0 {
		if err := unix.Fstat(r.fd, &st); err != nil {
			return mapErr(err, r.area)
		}
	} else {
		dir, name, err := r.parent(parts)
		if err != nil {
			return err
		}
		st, err = lstatAt(dir, name)
		_ = unix.Close(dir)
		if err != nil {
			return mapErr(err, join(parts))
		}
	}
	switch kind(st.Mode) {
	case "file":
		f, _, err := r.openRegular(parts)
		if err != nil {
			return err
		}
		defer func() { _ = f.Close() }()
		_, err = io.Copy(out, f)
		return err
	case "dir":
		z := &zipWriter{zw: zip.NewWriter(out), l: l}
		fd, err := r.dir(parts)
		if err != nil {
			return err
		}
		defer func() { _ = unix.Close(fd) }()
		names, err := listNames(fd)
		if err != nil {
			return mapErr(err, join(parts))
		}
		for _, n := range names {
			if err := z.add(fd, n, n); err != nil {
				return err
			}
		}
		return z.zw.Close()
	default:
		return errf(CodeInvalid, "%s is a symbolic link or a special file: it cannot be downloaded", join(parts))
	}
}

// docrootNames are folder names that hold a website's public files: never stripped as a wrapper.
var docrootNames = map[string]bool{"public": true, "web": true, "www": true, "htdocs": true, "html": true, "public_html": true}

// zipEntry is one validated member of an archive being extracted.
type zipEntry struct {
	f     *zip.File
	parts []string
	dir   bool
}

// Junk that is never extracted (macOS and Windows metadata).
func junk(parts []string) bool {
	for _, p := range parts {
		if p == "__MACOSX" {
			return true
		}
	}
	n := parts[len(parts)-1]
	return n == ".DS_Store" || n == "Thumbs.db" || n == "desktop.ini" || strings.HasPrefix(n, "._")
}

// planExtract validates every member before anything is written: no absolute path, no "..",
// only folders and regular files (symlinks and special files are skipped), protected files
// skipped, sizes and counts within the limits, and no member expanding suspiciously (zip bomb).
func planExtract(zr *zip.Reader, stripRoot bool, l Limits) (plan []zipEntry, skipped []string, total int64, err error) {
	skipped = []string{} // an empty list, never null, in the result
	if len(zr.File) > l.Entries {
		return nil, nil, 0, errf(CodeState, "the archive holds %d entries: more than the %d allowed", len(zr.File), l.Entries)
	}
	seen := map[string]bool{}
	for _, f := range zr.File {
		name := strings.ReplaceAll(f.Name, "\\", "/")
		if strings.HasPrefix(name, "/") {
			return nil, nil, 0, errf(CodeInvalid, "the archive is unsafe: %q is an absolute path", f.Name)
		}
		var parts []string
		for _, c := range strings.Split(name, "/") {
			switch c {
			case "", ".":
				continue
			case "..":
				return nil, nil, 0, errf(CodeInvalid, "the archive is unsafe: %q goes outside the folder", f.Name)
			}
			parts = append(parts, c)
		}
		if len(parts) == 0 {
			continue
		}
		if len(parts) > maxDepth {
			return nil, nil, 0, errf(CodeInvalid, "the archive is unsafe: %q is too deep", f.Name)
		}
		for _, c := range parts {
			if err := CheckName(c); err != nil {
				return nil, nil, 0, errf(CodeInvalid, "the archive holds an invalid name %q", f.Name)
			}
		}
		if junk(parts) {
			continue
		}
		mode := f.Mode()
		isDir := mode.IsDir() || strings.HasSuffix(name, "/")
		if !isDir && !mode.IsRegular() {
			skipped = append(skipped, join(parts)+" (symbolic link or special file)")
			continue
		}
		if p, bad := protectedPath(parts); bad {
			skipped = append(skipped, join(parts)+" (protected: "+p+")")
			continue
		}
		key := join(parts)
		if seen[key] && !isDir {
			return nil, nil, 0, errf(CodeInvalid, "the archive holds %q twice", key)
		}
		seen[key] = true
		if !isDir {
			size := int64(f.UncompressedSize64)
			if size < 0 || f.UncompressedSize64 > uint64(l.ExtractBytes) {
				return nil, nil, 0, errf(CodeState, "%s would expand beyond the limit of %s", key, human(l.ExtractBytes))
			}
			if c := int64(f.CompressedSize64); size > 10<<20 && (c == 0 || size/max(c, 1) > 1000) {
				return nil, nil, 0, errf(CodeInvalid, "the archive is unsafe: %s expands more than 1000 times (a zip bomb)", key)
			}
			total += size
			if total > l.ExtractBytes {
				return nil, nil, 0, errf(CodeState, "the archive expands to more than %s", human(l.ExtractBytes))
			}
		}
		plan = append(plan, zipEntry{f: f, parts: parts, dir: isDir})
	}
	if stripRoot && len(plan) > 0 {
		top := plan[0].parts[0]
		// A lone public/ (or web/, www/…) is the document root itself, not a wrapper folder.
		strip := !docrootNames[strings.ToLower(top)]
		for _, e := range plan {
			if e.parts[0] != top || (len(e.parts) == 1 && !e.dir) {
				strip = false
				break
			}
		}
		if strip {
			kept := plan[:0]
			for _, e := range plan {
				if len(e.parts) > 1 {
					e.parts = e.parts[1:]
					kept = append(kept, e)
				}
			}
			plan = kept
		}
	}
	return plan, skipped, total, nil
}

// extract unpacks a ZIP of the area into a folder of the area. Into a new folder it is all or
// nothing: everything goes to a temporary folder renamed into place at the end. Into an existing
// folder, a file that already exists is a conflict (checked before writing) unless overwrite is
// set; on failure the files created so far are removed.
func (r *root) extract(parts []string, req *Request) (any, error) {
	l := req.Limits
	f, st, err := r.openRegular(parts)
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	zr, err := zip.NewReader(f, st.Size)
	if errors.Is(err, zip.ErrInsecurePath) {
		return nil, errf(CodeInvalid, "the archive is unsafe: it holds absolute or parent paths")
	}
	if err != nil {
		return nil, errf(CodeInvalid, "%s is not a valid ZIP archive", join(parts))
	}
	plan, skipped, total, err := planExtract(zr, req.StripRoot, l)
	if err != nil {
		return nil, err
	}
	dest, err := CleanPath(req.To)
	if err != nil {
		return nil, err
	}
	if p, bad := protectedPath(dest); bad {
		return nil, errProtected(p)
	}
	x := &extractor{l: l, overwrite: req.Overwrite}
	var dfd int
	staged := ""
	var pdir int
	destExists := true
	if len(dest) > 0 {
		var name string
		pdir, name, err = func() (int, string, error) {
			if req.Parents {
				fd, err := r.ensureDir(dest[:len(dest)-1])
				return fd, dest[len(dest)-1], err
			}
			return r.parent(dest)
		}()
		if err != nil {
			return nil, err
		}
		defer func() { _ = unix.Close(pdir) }()
		if _, err := lstatAt(pdir, name); errors.Is(err, unix.ENOENT) {
			destExists = false
			staged = tmpName()
			if err := unix.Mkdirat(pdir, staged, 0o750); err != nil {
				return nil, mapErr(err, join(dest))
			}
			dfd, err = openat2(pdir, staged, unix.O_RDONLY|unix.O_DIRECTORY, 0)
			if err != nil {
				_ = removeAt(pdir, staged)
				return nil, mapErr(err, join(dest))
			}
		}
	}
	if destExists {
		if dfd, err = r.dir(dest); err != nil {
			return nil, err
		}
	}
	defer func() { _ = unix.Close(dfd) }()
	if err := needSpace(dfd, total, l); err != nil {
		if staged != "" {
			_ = removeAt(pdir, staged)
		}
		return nil, err
	}
	if destExists && !req.Overwrite {
		var clash []string
		for _, e := range plan {
			if e.dir {
				continue
			}
			if fd, err := openat2(dfd, join(e.parts), unix.O_PATH|unix.O_NOFOLLOW, 0); err == nil {
				_ = unix.Close(fd)
				clash = append(clash, join(e.parts))
			} else if errors.Is(err, unix.ELOOP) || errors.Is(err, unix.EXDEV) {
				clash = append(clash, join(e.parts))
			}
			if len(clash) == 5 {
				break
			}
		}
		if len(clash) > 0 {
			return nil, errf(CodeConflict, "these files already exist: %s; extract into a new folder or choose to replace them", strings.Join(clash, ", "))
		}
	}
	err = x.run(dfd, plan)
	if err != nil {
		if staged != "" {
			_ = removeAt(pdir, staged)
		} else {
			x.rollback(dfd)
		}
		return nil, err
	}
	if staged != "" {
		if err := unix.Renameat2(pdir, staged, pdir, dest[len(dest)-1], unix.RENAME_NOREPLACE); err != nil {
			_ = removeAt(pdir, staged)
			return nil, mapErr(err, join(dest))
		}
	}
	return map[string]any{"to": join(dest), "files": x.files, "folders": x.dirs, "bytes": x.written, "skipped": skipped}, nil
}

type extractor struct {
	l         Limits
	overwrite bool
	files     int
	dirs      int
	written   int64
	created   [][]string // files and folders created, for a rollback
	dirCache  map[string]int
}

func (x *extractor) dirFor(dfd int, parts []string) (int, error) {
	if len(parts) == 0 {
		return dfd, nil
	}
	if x.dirCache == nil {
		x.dirCache = map[string]int{}
	}
	key := join(parts)
	if fd, ok := x.dirCache[key]; ok {
		return fd, nil
	}
	parent, err := x.dirFor(dfd, parts[:len(parts)-1])
	if err != nil {
		return -1, err
	}
	name := parts[len(parts)-1]
	fd, err := openat2(parent, name, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if errors.Is(err, unix.ENOENT) {
		if err := unix.Mkdirat(parent, name, 0o750); err != nil && !errors.Is(err, unix.EEXIST) {
			return -1, mapErr(err, key)
		}
		x.dirs++
		x.created = append(x.created, parts)
		fd, err = openat2(parent, name, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	}
	if err != nil {
		return -1, mapErr(err, key)
	}
	x.dirCache[key] = fd
	return fd, nil
}

func (x *extractor) run(dfd int, plan []zipEntry) error {
	defer func() {
		for _, fd := range x.dirCache {
			_ = unix.Close(fd)
		}
		x.dirCache = nil
	}()
	for _, e := range plan {
		if e.dir {
			if _, err := x.dirFor(dfd, e.parts); err != nil {
				return err
			}
			continue
		}
		dir, err := x.dirFor(dfd, e.parts[:len(e.parts)-1])
		if err != nil {
			return err
		}
		if err := x.file(dir, e); err != nil {
			return err
		}
	}
	return nil
}

func (x *extractor) file(dir int, e zipEntry) error {
	name := e.parts[len(e.parts)-1]
	declared := int64(e.f.UncompressedSize64)
	rc, err := e.f.Open()
	if err != nil {
		return errf(CodeInvalid, "%s cannot be read from the archive", join(e.parts))
	}
	defer func() { _ = rc.Close() }()
	tmp := tmpName()
	fd, err := unix.Openat(dir, tmp, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, fileMode(uint32(e.f.Mode().Perm())))
	if err != nil {
		return mapErr(err, join(e.parts))
	}
	out := os.NewFile(uintptr(fd), tmp)
	// Never trust the declared size: read one byte more and refuse a member that is longer.
	n, err := io.Copy(out, io.LimitReader(rc, declared+1))
	if err == nil && n > declared {
		err = errf(CodeInvalid, "the archive is unsafe: %s is larger than it declares", join(e.parts))
	}
	if errors.Is(err, zip.ErrChecksum) || errors.Is(err, zip.ErrFormat) {
		err = errf(CodeInvalid, "the archive is damaged at %s", join(e.parts))
	}
	x.written += n
	if err == nil && x.written > x.l.ExtractBytes {
		err = errf(CodeState, "the archive expands to more than %s", human(x.l.ExtractBytes))
	}
	if cerr := out.Close(); err == nil {
		err = cerr
	}
	if err == nil {
		if x.overwrite {
			if st, serr := lstatAt(dir, name); serr == nil && kind(st.Mode) != "file" {
				err = errf(CodeConflict, "%s exists and is not a file", join(e.parts))
			} else {
				if serr != nil {
					x.created = append(x.created, e.parts)
				}
				err = unix.Renameat(dir, tmp, dir, name)
			}
		} else {
			err = unix.Renameat2(dir, tmp, dir, name, unix.RENAME_NOREPLACE)
			if err == nil {
				x.created = append(x.created, e.parts)
			}
		}
	}
	if err != nil {
		_ = unix.Unlinkat(dir, tmp, 0)
		return mapErr(err, join(e.parts))
	}
	x.files++
	return nil
}

// rollback removes what an interrupted extraction created in an existing folder (newest
// first). Files it replaced (overwrite) keep their new content.
func (x *extractor) rollback(dfd int) {
	for i := len(x.created) - 1; i >= 0; i-- {
		parts := x.created[i]
		dir := dfd
		if len(parts) > 1 {
			fd, err := openat2(dfd, join(parts[:len(parts)-1]), unix.O_RDONLY|unix.O_DIRECTORY, 0)
			if err != nil {
				continue
			}
			dir = fd
		}
		name := parts[len(parts)-1]
		if err := unix.Unlinkat(dir, name, 0); err != nil {
			_ = unix.Unlinkat(dir, name, unix.AT_REMOVEDIR)
		}
		if dir != dfd {
			_ = unix.Close(dir)
		}
	}
}
