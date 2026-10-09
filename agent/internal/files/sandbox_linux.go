//go:build linux

package files

import (
	"crypto/rand"
	"encoding/hex"
	"errors"
	"os"
	"regexp"
	"strings"
	"sync/atomic"

	"golang.org/x/sys/unix"
)

// resolveFlags confine every lookup to the area: no "..", no absolute path, no symlink (not even
// the last component), no /proc magic link, no other filesystem mounted below.
const resolveFlags = unix.RESOLVE_BENEATH | unix.RESOLVE_NO_SYMLINKS | unix.RESOLVE_NO_MAGICLINKS | unix.RESOLVE_NO_XDEV

var releaseRe = regexp.MustCompile(`^releases/[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)

// root is an open area: every path of a request is resolved from fd and never leaves it.
type root struct {
	fd   int
	area string
}

func (r *root) close() { _ = unix.Close(r.fd) }

// openApp opens <appsRoot>/<slug> and checks it belongs to the current (application) user.
func openApp(appsRoot, slug string) (int, error) {
	fd, err := unix.Open(appsRoot+"/"+slug, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		switch {
		case errors.Is(err, unix.ENOENT):
			return -1, errf(CodeNotFound, "the website's folder does not exist")
		case errors.Is(err, unix.ELOOP), errors.Is(err, unix.ENOTDIR):
			return -1, errf(CodeDenied, "the website's folder is not a real folder")
		}
		return -1, mapErr(err, "the website's folder")
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil || st.Uid != uint32(os.Geteuid()) {
		_ = unix.Close(fd)
		return -1, errf(CodeDenied, "the folder does not belong to this website's user")
	}
	return fd, nil
}

// openArea opens an area of the application. create makes the source area when it does not
// exist yet (the first upload of a website). exists is false for a missing source area.
func openArea(appsRoot, slug, area string, create bool) (r *root, exists bool, err error) {
	app, err := openApp(appsRoot, slug)
	if err != nil {
		return nil, false, err
	}
	defer func() { _ = unix.Close(app) }()
	var rel string
	switch area {
	case AreaSource:
		rel = "source"
	case AreaStorage:
		rel = "shared/storage"
	case AreaLogs:
		rel = "logs"
	case AreaLive:
		target, err := readlinkat(app, "current")
		if err != nil || !releaseRe.MatchString(target) {
			return nil, false, errf(CodeNotFound, "the website has no live version yet")
		}
		rel = target
	default:
		return nil, false, errf(CodeInvalid, "unknown area %q", area)
	}
	fd, err := openat2(app, rel, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC, 0)
	if errors.Is(err, unix.ENOENT) && area == AreaSource {
		if !create {
			return nil, false, nil
		}
		if err := unix.Mkdirat(app, "source", 0o750); err != nil && !errors.Is(err, unix.EEXIST) {
			return nil, false, mapErr(err, "the source folder")
		}
		fd, err = openat2(app, rel, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_CLOEXEC, 0)
	}
	if err != nil {
		return nil, false, mapErr(err, "the "+area+" area")
	}
	return &root{fd: fd, area: area}, true, nil
}

// noOpenat2 is set once openat2 answers ENOSYS. The agent's systemd unit (RestrictSUIDSGID=yes)
// blocks openat2 altogether, since systemd cannot inspect its flags, and the helper inherits
// that filter; it then resolves with walk, which enforces the same rules.
var noOpenat2 atomic.Bool

// openat2 resolves rel beneath dirfd with resolveFlags, retrying the rare EAGAIN the kernel
// returns when a rename races with the lookup, or with walk where openat2 is unavailable.
func openat2(dirfd int, rel string, flags int, mode uint32) (int, error) {
	if noOpenat2.Load() {
		return walk(dirfd, rel, flags, mode)
	}
	how := unix.OpenHow{Flags: uint64(flags) | unix.O_CLOEXEC, Mode: uint64(mode), Resolve: resolveFlags}
	if flags&unix.O_CREAT == 0 {
		how.Mode = 0
	}
	for i := 0; ; i++ {
		fd, err := unix.Openat2(dirfd, rel, &how)
		switch {
		case errors.Is(err, unix.EAGAIN) && i < 5:
			continue
		case errors.Is(err, unix.ENOSYS):
			noOpenat2.Store(true)
			return walk(dirfd, rel, flags, mode)
		}
		return fd, err
	}
}

// walk resolves rel one component at a time from dirfd, as openat2 with resolveFlags would:
// every component is opened relative to the previous one with O_NOFOLLOW (a symlink anywhere,
// the last component included, fails with ELOOP), ".." and absolute paths are refused, and
// every step must stay on dirfd's filesystem (EXDEV otherwise).
func walk(dirfd int, rel string, flags int, mode uint32) (int, error) {
	if rel == "" || strings.HasPrefix(rel, "/") {
		return -1, unix.EXDEV
	}
	parts := strings.Split(rel, "/")
	for _, p := range parts {
		if p == "" || p == "." || p == ".." {
			return -1, unix.EXDEV
		}
	}
	var st unix.Stat_t
	if err := unix.Fstat(dirfd, &st); err != nil {
		return -1, err
	}
	dev := st.Dev
	cur := dirfd
	release := func() {
		if cur != dirfd {
			_ = unix.Close(cur)
		}
	}
	for _, p := range parts[:len(parts)-1] {
		next, err := unix.Openat(cur, p, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
		if err != nil {
			if errors.Is(err, unix.ENOTDIR) {
				// O_DIRECTORY|O_NOFOLLOW on a symlink: the same refusal as openat2 gives
				if s, lerr := lstatAt(cur, p); lerr == nil && kind(s.Mode) == "link" {
					err = unix.ELOOP
				}
			}
			release()
			return -1, err
		}
		release()
		cur = next
		if err := unix.Fstat(cur, &st); err != nil || st.Dev != dev {
			release()
			return -1, unix.EXDEV
		}
	}
	last := parts[len(parts)-1]
	fd, err := unix.Openat(cur, last, flags|unix.O_NOFOLLOW|unix.O_CLOEXEC, mode)
	if errors.Is(err, unix.ENOTDIR) {
		if s, lerr := lstatAt(cur, last); lerr == nil && kind(s.Mode) == "link" {
			err = unix.ELOOP // O_DIRECTORY|O_NOFOLLOW on a symlink: refused as a symlink
		}
	}
	if err == nil && flags&unix.O_PATH != 0 {
		// O_PATH|O_NOFOLLOW opens a symlink itself instead of failing: refuse it like openat2.
		if err = unix.Fstat(fd, &st); err == nil && kind(st.Mode) == "link" {
			_ = unix.Close(fd)
			fd, err = -1, unix.ELOOP
		}
	}
	if err == nil {
		if err = unix.Fstat(fd, &st); err == nil && st.Dev != dev {
			_ = unix.Close(fd)
			fd, err = -1, unix.EXDEV
		}
	}
	release()
	return fd, err
}

// dir opens a folder of the area ("" is the area itself). The caller closes it.
func (r *root) dir(parts []string) (int, error) {
	if len(parts) == 0 {
		return unix.Dup(r.fd)
	}
	fd, err := openat2(r.fd, join(parts), unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		return -1, mapErr(err, join(parts))
	}
	return fd, nil
}

// parent opens the folder holding parts and returns it with the last name.
func (r *root) parent(parts []string) (int, string, error) {
	if len(parts) == 0 {
		return -1, "", errf(CodeInvalid, "this needs a file or folder, not the whole area")
	}
	fd, err := r.dir(parts[:len(parts)-1])
	return fd, parts[len(parts)-1], err
}

// ensureDir opens a folder, creating each missing level (0750).
func (r *root) ensureDir(parts []string) (int, error) {
	cur, err := unix.Dup(r.fd)
	if err != nil {
		return -1, err
	}
	for i, c := range parts {
		next, err := openat2(cur, c, unix.O_RDONLY|unix.O_DIRECTORY, 0)
		if errors.Is(err, unix.ENOENT) {
			if err := unix.Mkdirat(cur, c, 0o750); err != nil && !errors.Is(err, unix.EEXIST) {
				_ = unix.Close(cur)
				return -1, mapErr(err, join(parts[:i+1]))
			}
			next, err = openat2(cur, c, unix.O_RDONLY|unix.O_DIRECTORY, 0)
		}
		_ = unix.Close(cur)
		if err != nil {
			return -1, mapErr(err, join(parts[:i+1]))
		}
		cur = next
	}
	return cur, nil
}

func readlinkat(dirfd int, name string) (string, error) {
	buf := make([]byte, 1024)
	n, err := unix.Readlinkat(dirfd, name, buf)
	if err != nil {
		return "", err
	}
	return string(buf[:n]), nil
}

// lstatAt stats name in dirfd without following a symlink.
func lstatAt(dirfd int, name string) (unix.Stat_t, error) {
	var st unix.Stat_t
	err := unix.Fstatat(dirfd, name, &st, unix.AT_SYMLINK_NOFOLLOW)
	return st, err
}

func kind(mode uint32) string {
	switch mode & unix.S_IFMT {
	case unix.S_IFDIR:
		return "dir"
	case unix.S_IFREG:
		return "file"
	case unix.S_IFLNK:
		return "link"
	default:
		return "other"
	}
}

// freeBytes is the space available to the current user on fd's filesystem.
func freeBytes(fd int) int64 {
	var st unix.Statfs_t
	if err := unix.Fstatfs(fd, &st); err != nil {
		return -1
	}
	return int64(st.Bavail) * int64(st.Bsize)
}

// needSpace refuses an operation that would leave less than the reserve free.
func needSpace(fd int, bytes int64, l Limits) error {
	if free := freeBytes(fd); free >= 0 && free-bytes < l.ReserveBytes {
		return errf(CodeState, "not enough free disk space: %s needed, %s available (%s always kept free)",
			human(bytes), human(max(free, 0)), human(l.ReserveBytes))
	}
	return nil
}

func tmpName() string {
	b := make([]byte, 8)
	_, _ = rand.Read(b)
	return tmpPrefix + hex.EncodeToString(b) + ".tmp"
}

// mapErr turns a system error into a refusal that names what was involved.
func mapErr(err error, what string) error {
	if err == nil {
		return nil
	}
	var fe *Error
	if errors.As(err, &fe) {
		return fe
	}
	var errno unix.Errno
	if !errors.As(err, &errno) {
		return errf(CodeFailed, "%s: %v", what, err)
	}
	switch errno {
	case unix.ENOENT:
		return errf(CodeNotFound, "%s does not exist", what)
	case unix.EEXIST, unix.ENOTEMPTY:
		return errf(CodeConflict, "%s already exists", what)
	case unix.ELOOP, unix.EXDEV:
		return errf(CodeDenied, "%s is or goes through a symbolic link or another disk: the File Manager does not follow those", what)
	case unix.ENOTDIR:
		return errf(CodeInvalid, "%s is not a folder", what)
	case unix.EISDIR:
		return errf(CodeInvalid, "%s is a folder", what)
	case unix.EACCES, unix.EPERM:
		return errf(CodeDenied, "%s: permission denied", what)
	case unix.ENOSPC, unix.EDQUOT:
		return errf(CodeState, "the disk is full")
	case unix.ENAMETOOLONG:
		return errf(CodeInvalid, "%s: the name is too long", what)
	case unix.EINVAL:
		return errf(CodeInvalid, "%s: not possible (a folder cannot be moved into itself)", what)
	case unix.ENOSYS:
		return ErrUnsupported
	default:
		return errf(CodeFailed, "%s: %s", what, strings.ToLower(errno.Error()))
	}
}

func human(b int64) string {
	switch {
	case b >= 1<<30:
		return trimZero(float64(b)/(1<<30)) + " GiB"
	case b >= 1<<20:
		return trimZero(float64(b)/(1<<20)) + " MiB"
	case b >= 1<<10:
		return trimZero(float64(b)/(1<<10)) + " KiB"
	default:
		return itoa(b) + " B"
	}
}
