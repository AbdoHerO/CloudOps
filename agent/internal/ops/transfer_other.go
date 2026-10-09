//go:build !linux

package ops

import (
	"errors"
	"io"
)

// TransferDir needs Linux; the agent only runs there.
type TransferDir struct{ Dir string }

var errNoTransfer = errors.New("transfers need Linux")

func (TransferDir) Open(uint32, string) (io.ReadCloser, int64, error) { return nil, 0, errNoTransfer }

func (TransferDir) Create(uint32, uint32, string) (io.Writer, func(bool) (any, error), error) {
	return nil, nil, errNoTransfer
}
