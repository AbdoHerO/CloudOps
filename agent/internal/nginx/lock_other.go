//go:build !linux

package nginx

// lock is a no-op outside Linux (development and unit tests only).
func lock(string) (func(), error) { return func() {}, nil }
