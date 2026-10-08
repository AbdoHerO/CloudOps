// Package ownership decides whether CloudOps owns a resource (contracts/ownership.json).
//
// The rule: every resource has exactly one owner. CloudOps writes a path only if it matches an
// owned prefix, exact path or pattern AND matches no denied prefix (apart from the listed
// exceptions). Anything else is refused, whatever the caller asks for.
package ownership

import (
	"errors"
	"fmt"
	"path/filepath"
	"regexp"
	"strings"

	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
)

// Reasons for a refusal.
const (
	ReasonInvalid  = "invalid"   // not a clean absolute path
	ReasonDenied   = "denied"    // owned by CloudForge, the OS or another product
	ReasonNotOwned = "not_owned" // not in CloudOps' namespace
)

// Error is a refusal. It is mapped to the denied_resource protocol error.
type Error struct {
	Resource string
	Reason   string
}

func (e *Error) Error() string {
	return fmt.Sprintf("ownership: %s is %s", e.Resource, strings.ReplaceAll(e.Reason, "_", " "))
}

// IsRefusal reports whether err is an ownership refusal.
func IsRefusal(err error) bool {
	var oe *Error
	return errors.As(err, &oe)
}

// Checker applies an ownership document.
type Checker struct {
	ownedPrefixes  []string
	ownedExact     map[string]bool
	ownedPatterns  []*regexp.Regexp
	deniedPrefixes []string
	exceptions     map[string]bool
	names          map[string]*regexp.Regexp
}

// New compiles an ownership document.
func New(o contracts.Ownership) (*Checker, error) {
	c := &Checker{
		ownedPrefixes:  append([]string(nil), o.Owned.PathPrefixes...),
		ownedExact:     map[string]bool{},
		deniedPrefixes: append([]string(nil), o.Denied.PathPrefixes...),
		exceptions:     map[string]bool{},
		names:          map[string]*regexp.Regexp{},
	}
	for _, p := range o.Owned.ExactPaths {
		c.ownedExact[p] = true
	}
	for _, p := range o.Denied.Exceptions {
		c.exceptions[p] = true
	}
	for _, p := range o.Owned.PathPatterns {
		re, err := regexp.Compile(p)
		if err != nil {
			return nil, err
		}
		c.ownedPatterns = append(c.ownedPatterns, re)
	}
	for kind, p := range o.Owned.Names {
		re, err := regexp.Compile(p)
		if err != nil {
			return nil, err
		}
		c.names[kind] = re
	}
	if len(c.ownedPrefixes) == 0 || len(c.deniedPrefixes) == 0 {
		return nil, errors.New("ownership: empty owned or denied list")
	}
	return c, nil
}

// CheckPath reports whether CloudOps may create, modify or delete the path p (lexically).
func (c *Checker) CheckPath(p string) error {
	if p == "" || !strings.HasPrefix(p, "/") || filepath.ToSlash(filepath.Clean(p)) != p || strings.Contains(p, "\x00") {
		return &Error{Resource: p, Reason: ReasonInvalid}
	}
	if !c.exceptions[p] {
		for _, d := range c.deniedPrefixes {
			if matchesPrefix(p, d) {
				return &Error{Resource: p, Reason: ReasonDenied}
			}
		}
	}
	if c.ownedExact[p] {
		return nil
	}
	for _, o := range c.ownedPrefixes {
		// An owned root itself (e.g. /srv/cloudops) is not writable as a whole: only what is inside.
		if strings.HasPrefix(p, o) && len(p) > len(o) {
			return nil
		}
	}
	for _, re := range c.ownedPatterns {
		if re.MatchString(p) {
			return nil
		}
	}
	return &Error{Resource: p, Reason: ReasonNotOwned}
}

// matchesPrefix: "/etc/nginx/" covers /etc/nginx and everything below it; "/etc/sudoers"
// (no trailing slash) covers every path starting with that string (/etc/sudoers.d/x too).
func matchesPrefix(p, prefix string) bool {
	if strings.HasSuffix(prefix, "/") {
		return p+"/" == prefix || strings.HasPrefix(p, prefix)
	}
	return strings.HasPrefix(p, prefix)
}

// CheckName reports whether a named resource of the given kind (linux_user, systemd_unit,
// mysql_database, mysql_user, nginx_site_file) is in CloudOps' namespace.
func (c *Checker) CheckName(kind, name string) error {
	re, ok := c.names[kind]
	if !ok {
		return &Error{Resource: kind + " " + name, Reason: ReasonInvalid}
	}
	if !re.MatchString(name) {
		return &Error{Resource: kind + " " + name, Reason: ReasonNotOwned}
	}
	return nil
}
