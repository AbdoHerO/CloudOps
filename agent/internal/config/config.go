// Package config loads the agent configuration, /etc/cloudops/agent.json (root, 0600).
package config

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path"
	"regexp"
	"strings"
)

// DefaultPath is where the installer writes the configuration.
const DefaultPath = "/etc/cloudops/agent.json"

// Config is the agent configuration. It holds no secret in V1.
type Config struct {
	SocketPath         string   `json:"socket_path"`
	SocketGroup        string   `json:"socket_group"`
	PanelUser          string   `json:"panel_user"`
	AuditLog           string   `json:"audit_log"`
	StateDir           string   `json:"state_dir"`
	AppsRoot           string   `json:"apps_root"`
	MaxRequestBytes    int      `json:"max_request_bytes"`
	ReadTimeoutSeconds int      `json:"read_timeout_seconds"`
	MaxConnections     int      `json:"max_connections"`
	PHPVersions        []string `json:"php_versions"`
	// DeployMinFreeMB: a deployment is refused below this much free disk space (default 2048).
	DeployMinFreeMB int `json:"deploy_min_free_mb,omitempty"`
	// MaxApplications and MaxWorkers: what this server is sized for (defaults 20 and 12).
	MaxApplications int `json:"max_applications,omitempty"`
	MaxWorkers      int `json:"max_workers,omitempty"`
	// TLSValidityDays is the lifetime asked of Cloudflare's Origin CA (one of 7, 30, 90, 365,
	// 730, 1095, 5475; default 365); TLSRenewBeforeDays how early a certificate is renewed
	// (default 30).
	TLSValidityDays    int `json:"tls_validity_days,omitempty"`
	TLSRenewBeforeDays int `json:"tls_renew_before_days,omitempty"`
	// RootAllowed lets uid 0 call operations with the "root" role (owner CLI). Default true.
	RootAllowed *bool `json:"root_allowed,omitempty"`
	// TransferDir is where the panel hands File Manager uploads to the agent and receives
	// downloads: a folder private to the panel user (0700). Default
	// /srv/cloudops/panel/shared/transfer.
	TransferDir string `json:"transfer_dir,omitempty"`
	// FilesMaxUploadMB and FilesMaxExtractMB bound one uploaded file and what one archive may
	// expand to (defaults 1024 and 2048).
	FilesMaxUploadMB  int `json:"files_max_upload_mb,omitempty"`
	FilesMaxExtractMB int `json:"files_max_extract_mb,omitempty"`
}

// Defaults returns the production defaults.
func Defaults() Config {
	t := true
	return Config{
		SocketPath:         "/run/cloudops/agent.sock",
		SocketGroup:        "cloudops",
		PanelUser:          "cloudops",
		AuditLog:           "/var/log/cloudops/agent-audit.log",
		StateDir:           "/var/lib/cloudops",
		AppsRoot:           "/srv/cloudops/apps",
		MaxRequestBytes:    256 * 1024,
		ReadTimeoutSeconds: 10,
		MaxConnections:     16,
		PHPVersions:        []string{"8.3"},
		RootAllowed:        &t,
		TransferDir:        "/srv/cloudops/panel/shared/transfer",
	}
}

var (
	nameRe       = regexp.MustCompile(`^[a-z_][a-z0-9_-]{0,31}$`)
	phpVersionRe = regexp.MustCompile(`^[0-9]\.[0-9]$`)
)

// Load reads path, applies defaults for missing fields and validates the result. Unknown
// fields are an error, so a typo cannot silently fall back to a default.
func Load(path string) (Config, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return Config{}, err
	}
	return Parse(b)
}

// Parse decodes and validates a configuration document.
func Parse(b []byte) (Config, error) {
	c := Defaults()
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&c); err != nil {
		return Config{}, fmt.Errorf("config: %w", err)
	}
	return c, c.Validate()
}

// Validate checks the configuration.
func (c Config) Validate() error {
	var errs []string
	for name, p := range map[string]string{"socket_path": c.SocketPath, "audit_log": c.AuditLog, "state_dir": c.StateDir, "apps_root": c.AppsRoot, "transfer_dir": c.TransferDir} {
		if !path.IsAbs(p) || path.Clean(p) != p {
			errs = append(errs, name+" must be a clean absolute path")
		}
	}
	if !nameRe.MatchString(c.SocketGroup) {
		errs = append(errs, "socket_group is not a valid group name")
	}
	if !nameRe.MatchString(c.PanelUser) || c.PanelUser == "root" {
		errs = append(errs, "panel_user is not a valid unprivileged user name")
	}
	if c.MaxRequestBytes < 1024 || c.MaxRequestBytes > 4<<20 {
		errs = append(errs, "max_request_bytes must be between 1 KiB and 4 MiB")
	}
	if c.ReadTimeoutSeconds < 1 || c.ReadTimeoutSeconds > 120 {
		errs = append(errs, "read_timeout_seconds must be between 1 and 120")
	}
	switch c.TLSValidityDays {
	case 0, 7, 30, 90, 365, 730, 1095, 5475:
	default:
		errs = append(errs, "tls_validity_days must be one of 7, 30, 90, 365, 730, 1095, 5475")
	}
	validity, before := c.TLSValidityDays, c.TLSRenewBeforeDays
	if validity == 0 {
		validity = 365
	}
	if before == 0 {
		before = 30
	}
	if c.TLSRenewBeforeDays < 0 || before >= validity {
		errs = append(errs, "tls_renew_before_days must be positive and shorter than the certificate lifetime")
	}
	if c.MaxApplications < 0 || c.MaxApplications > 500 {
		errs = append(errs, "max_applications must be between 0 (default) and 500")
	}
	if c.MaxWorkers < 0 || c.MaxWorkers > 200 {
		errs = append(errs, "max_workers must be between 0 (default) and 200")
	}
	if c.DeployMinFreeMB < 0 || c.DeployMinFreeMB > 1<<30 {
		errs = append(errs, "deploy_min_free_mb must be between 0 and 1073741824")
	}
	if c.FilesMaxUploadMB < 0 || c.FilesMaxUploadMB > 65536 || c.FilesMaxExtractMB < 0 || c.FilesMaxExtractMB > 65536 {
		errs = append(errs, "files_max_upload_mb and files_max_extract_mb must be between 0 (default) and 65536")
	}
	if c.MaxConnections < 1 || c.MaxConnections > 256 {
		errs = append(errs, "max_connections must be between 1 and 256")
	}
	if len(c.PHPVersions) == 0 {
		errs = append(errs, "php_versions must not be empty")
	}
	for _, v := range c.PHPVersions {
		if !phpVersionRe.MatchString(v) {
			errs = append(errs, "php_versions entry "+v+" is invalid")
		}
	}
	if len(errs) > 0 {
		return errors.New("config: " + strings.Join(errs, "; "))
	}
	return nil
}

// RootIsAllowed reports whether uid 0 may call root-role operations.
func (c Config) RootIsAllowed() bool { return c.RootAllowed == nil || *c.RootAllowed }
