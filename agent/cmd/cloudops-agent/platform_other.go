//go:build !linux

package main

import "errors"

func platformCheck() error {
	return errors.New("serve is supported on Linux only")
}

func machine() string { return "unknown" }

func lookupUID(_ uint32) (string, error) { return "", errors.New("unsupported") }
