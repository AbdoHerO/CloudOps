//go:build !linux

package files

import "io"

// The helper needs Linux (openat2); the agent only runs there.
func run(_ *Request, _ io.Reader, _ io.Writer) (any, error) { return nil, ErrUnsupported }
