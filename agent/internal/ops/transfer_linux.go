//go:build linux

package ops

import (
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"

	"golang.org/x/sys/unix"
)

// TransferDir hands File Manager data between the panel and the agent through a folder that
// belongs to the panel user and nobody else (0700). An upload is a file the panel wrote there;
// a download is a file the agent creates there for the panel to stream. Every name is opened
// relative to the verified folder, without following symlinks, and must belong to the caller.
type TransferDir struct{ Dir string }

var transferRe = regexp.MustCompile(`^[a-f0-9]{32}$`)

func (t TransferDir) openDir(uid uint32) (int, error) {
	fd, err := unix.Open(t.Dir, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		if errors.Is(err, unix.ENOENT) {
			return -1, fmt.Errorf("%s: %w", t.Dir, os.ErrNotExist)
		}
		return -1, fmt.Errorf("%s: %w", t.Dir, err)
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil || st.Uid != uid || st.Mode&0o077 != 0 {
		_ = unix.Close(fd)
		return -1, errTransferDenied
	}
	return fd, nil
}

// Open opens an upload the caller wrote: a regular file, owned by the caller, with one link.
func (t TransferDir) Open(uid uint32, id string) (io.ReadCloser, int64, error) {
	if !transferRe.MatchString(id) {
		return nil, 0, errTransferDenied
	}
	dir, err := t.openDir(uid)
	if err != nil {
		return nil, 0, err
	}
	defer func() { _ = unix.Close(dir) }()
	fd, err := unix.Openat(dir, id, unix.O_RDONLY|unix.O_NOFOLLOW|unix.O_NONBLOCK|unix.O_CLOEXEC, 0)
	if err != nil {
		if errors.Is(err, unix.ENOENT) {
			return nil, 0, os.ErrNotExist
		}
		return nil, 0, errTransferDenied
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil || st.Mode&unix.S_IFMT != unix.S_IFREG || st.Uid != uid || st.Nlink != 1 {
		_ = unix.Close(fd)
		return nil, 0, errTransferDenied
	}
	return os.NewFile(uintptr(fd), id), st.Size, nil
}

// Create makes a new download file for the caller. Bytes go to <id>.part; finish(true) gives it
// to the caller and renames it to <id>, finish(false) removes it.
func (t TransferDir) Create(uid, gid uint32, id string) (io.Writer, func(ok bool) (any, error), error) {
	if !transferRe.MatchString(id) {
		return nil, nil, errTransferDenied
	}
	dir, err := t.openDir(uid)
	if err != nil {
		return nil, nil, err
	}
	if _, err := lstat(dir, id); err == nil {
		_ = unix.Close(dir)
		return nil, nil, os.ErrExist
	}
	part := id + ".part"
	fd, err := unix.Openat(dir, part, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0o600)
	if err != nil {
		_ = unix.Close(dir)
		if errors.Is(err, unix.EEXIST) {
			return nil, nil, os.ErrExist
		}
		return nil, nil, err
	}
	f := os.NewFile(uintptr(fd), part)
	w := &countingWriter{w: f}
	finish := func(ok bool) (any, error) {
		defer func() { _ = unix.Close(dir) }()
		var err error
		if ok {
			err = unix.Fchown(fd, int(uid), int(gid))
			if err == nil {
				err = f.Sync()
			}
		}
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if ok && err == nil {
			err = unix.Renameat2(dir, part, dir, id, unix.RENAME_NOREPLACE)
		}
		if !ok || err != nil {
			_ = unix.Unlinkat(dir, part, 0)
			return nil, err
		}
		return map[string]any{"transfer": id, "size": w.n}, nil
	}
	return w, finish, nil
}

func lstat(dir int, name string) (unix.Stat_t, error) {
	var st unix.Stat_t
	err := unix.Fstatat(dir, name, &st, unix.AT_SYMLINK_NOFOLLOW)
	return st, err
}

type countingWriter struct {
	w io.Writer
	n int64
}

func (c *countingWriter) Write(p []byte) (int, error) {
	n, err := c.w.Write(p)
	c.n += int64(n)
	return n, err
}
