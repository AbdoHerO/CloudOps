// Package manifest writes /var/lib/cloudops/manifest.json (05-cloudforge-integration.md §7.2):
// a small, secret-free description of what CloudOps runs, readable by CloudForge or a person.
package manifest

import (
	"encoding/json"
	"path/filepath"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/fsx"
)

// Port is a port CloudOps needs reachable.
type Port struct {
	Port     int    `json:"port"`
	Protocol string `json:"protocol"`
}

// App is one application as listed in the manifest.
type App struct {
	Slug       string   `json:"slug"`
	Type       string   `json:"type"`
	Hostnames  []string `json:"hostnames"`
	PHPVersion string   `json:"phpVersion"`
	Status     string   `json:"status"`
}

// Manifest is the file content.
type Manifest struct {
	Format        int      `json:"format"`
	Product       string   `json:"product"`
	Version       string   `json:"version"`
	UpdatedAt     string   `json:"updatedAt"`
	Nginx         Nginx    `json:"nginx"`
	RequiredPorts []Port   `json:"requiredPorts"`
	PHPVersions   []string `json:"phpVersions"`
	Applications  []App    `json:"applications"`
	Panel         any      `json:"panel"`
}

// Nginx locates CloudOps' Nginx files.
type Nginx struct {
	IncludeFile string `json:"includeFile"`
	SitesDir    string `json:"sitesDir"`
}

// Write writes the manifest to stateDir/manifest.json, mode 0644.
func Write(f fsx.FS, stateDir, version string, phpVersions []string, apps []App) error {
	if apps == nil {
		apps = []App{}
	}
	m := Manifest{
		Format:        1,
		Product:       "CloudOps",
		Version:       version,
		UpdatedAt:     time.Now().UTC().Format(time.RFC3339),
		Nginx:         Nginx{IncludeFile: "/etc/nginx/conf.d/zz-cloudops.conf", SitesDir: "/etc/cloudops/nginx/sites"},
		RequiredPorts: []Port{{80, "tcp"}, {443, "tcp"}},
		PHPVersions:   phpVersions,
		Applications:  apps,
	}
	b, err := json.MarshalIndent(m, "", "  ")
	if err != nil {
		return err
	}
	return f.WriteFileAtomic(filepath.ToSlash(filepath.Join(stateDir, "manifest.json")), append(b, '\n'), 0o644, 0, 0)
}
