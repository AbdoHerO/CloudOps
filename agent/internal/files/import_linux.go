//go:build linux

package files

import (
	"encoding/json"
	"io"
	"os"
	"regexp"
	"strings"

	"golang.org/x/sys/unix"
)

// publishLimit: an uploaded website may hold vendor/ or node_modules/ (many small files).
const publishLimit = 300000

// publish copies the source area into a new release folder (<app>/releases/<id>), for the
// deployment of an upload website. It is internal: the deploy engine runs it, the catalogue
// never offers it. Same rules as a copy: folders and regular files only, symlinks, special and
// protected files left out (the release gets the shared .env and storage afterwards).
func publish(req *Request) (any, error) {
	if !releaseRe.MatchString(req.To) {
		return nil, errf(CodeInvalid, "invalid release %q", req.To)
	}
	src, exists, err := openArea(req.AppsRoot, req.Slug, AreaSource, false)
	if err != nil {
		return nil, err
	}
	if !exists {
		return nil, errf(CodeState, "the website has no uploaded files yet: upload them on its Files page")
	}
	defer src.close()
	app, err := openApp(req.AppsRoot, req.Slug)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(app) }()
	rels, err := openat2(app, "releases", unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		return nil, mapErr(err, "releases")
	}
	defer func() { _ = unix.Close(rels) }()
	names, err := listNames(src.fd)
	if err != nil {
		return nil, mapErr(err, "source")
	}
	var s walkStats
	for _, n := range names {
		if err := scan(src.fd, n, n, &s, publishLimit); err != nil {
			return nil, err
		}
	}
	if s.entries == 0 {
		return nil, errf(CodeState, "the website's source folder is empty: upload its files first")
	}
	if err := needSpace(rels, s.bytes, req.Limits); err != nil {
		return nil, err
	}
	id := strings.TrimPrefix(req.To, "releases/")
	if err := unix.Mkdirat(rels, id, 0o750); err != nil {
		return nil, mapErr(err, req.To)
	}
	dst, err := openat2(rels, id, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		_ = removeAt(rels, id)
		return nil, mapErr(err, req.To)
	}
	defer func() { _ = unix.Close(dst) }()
	var c copier
	for _, n := range names {
		if strings.HasPrefix(n, tmpPrefix) {
			continue
		}
		if err := c.tree(src.fd, n, dst, n); err != nil {
			_ = removeAt(rels, id)
			return nil, err
		}
	}
	return map[string]any{"release": req.To, "files": c.files, "skipped": c.skipped}, nil
}

// Detection is what an uploaded website looks like: its kind, where its public files are, and
// what it needs. It only reads names and two small text files (composer.json, .env.example).
type Detection struct {
	Type           string   `json:"type"`          // laravel, php, static or unknown
	DocumentRoot   string   `json:"document_root"` // public or .
	Root           string   `json:"root"`          // the folder holding the website ("" for the folder asked)
	PHP            string   `json:"php"`           // composer.json's PHP constraint, if any
	Framework      string   `json:"framework"`     // laravel/framework constraint, if any
	Composer       bool     `json:"composer"`
	PackageJSON    bool     `json:"package_json"`
	EnvExample     bool     `json:"env_example"`
	Database       bool     `json:"database"` // .env.example uses MySQL (or a Laravel website)
	ExposedSecrets []string `json:"exposed_secrets"`
	Notes          []string `json:"notes"`
}

var dbConnectionRe = regexp.MustCompile(`(?m)^DB_CONNECTION=(mysql|mariadb)\s*$`)

// detect looks at a folder of an area (after an extraction, before the first deployment).
func (r *root) detect(parts []string) (any, error) {
	fd, err := r.dir(parts)
	if err != nil {
		return nil, err
	}
	defer func() { _ = unix.Close(fd) }()
	d := Detection{Type: "unknown", DocumentRoot: ".", ExposedSecrets: []string{}, Notes: []string{}}
	names, err := listNames(fd)
	if err != nil {
		return nil, mapErr(err, join(parts))
	}
	// A ZIP made of one top folder (project-main/): look inside it.
	var kept []string
	for _, n := range names {
		if n != "__MACOSX" && n != ".DS_Store" && !strings.HasPrefix(n, tmpPrefix) {
			kept = append(kept, n)
		}
	}
	// A lone public/ (or web/, www/…) is a document root, not a wrapper folder.
	docroots := map[string]bool{"public": true, "web": true, "www": true, "htdocs": true, "html": true, "public_html": true}
	if len(kept) == 1 && !docroots[strings.ToLower(kept[0])] {
		if st, err := lstatAt(fd, kept[0]); err == nil && kind(st.Mode) == "dir" {
			inner, err := openat2(fd, kept[0], unix.O_RDONLY|unix.O_DIRECTORY, 0)
			if err == nil {
				defer func() { _ = unix.Close(inner) }()
				fd, d.Root = inner, kept[0]
			}
		}
	}
	isFile := func(rel string) bool {
		f, err := openat2(fd, rel, unix.O_PATH, 0)
		if err != nil {
			return false
		}
		defer func() { _ = unix.Close(f) }()
		var st unix.Stat_t
		return unix.Fstat(f, &st) == nil && kind(st.Mode) == "file"
	}
	readSmall := func(rel string) []byte {
		f, err := openat2(fd, rel, unix.O_RDONLY|unix.O_NONBLOCK, 0)
		if err != nil {
			return nil
		}
		file := os.NewFile(uintptr(f), rel)
		defer func() { _ = file.Close() }()
		b, _ := io.ReadAll(io.LimitReader(file, 1<<20))
		return b
	}
	d.Composer, d.PackageJSON, d.EnvExample = isFile("composer.json"), isFile("package.json"), isFile(".env.example")
	if d.Composer {
		var c struct {
			Require map[string]string `json:"require"`
		}
		if json.Unmarshal(readSmall("composer.json"), &c) == nil {
			d.PHP, d.Framework = c.Require["php"], c.Require["laravel/framework"]
		}
	}
	switch {
	case isFile("artisan") && d.Framework != "" && isFile("public/index.php"):
		d.Type, d.DocumentRoot = "laravel", "public"
	case isFile("public/index.php"):
		d.Type, d.DocumentRoot = "php", "public"
	case isFile("index.php"):
		d.Type = "php"
	case isFile("public/index.html"):
		d.Type, d.DocumentRoot = "static", "public"
	case isFile("index.html"):
		d.Type = "static"
	}
	if d.Type == "laravel" || (d.EnvExample && dbConnectionRe.Match(readSmall(".env.example"))) {
		d.Database = true
	}
	if isFile("artisan") && d.Type != "laravel" {
		d.Notes = append(d.Notes, "artisan is present but composer.json does not require laravel/framework or public/index.php is missing")
	}
	if d.Type == "php" && d.DocumentRoot == "." && d.Composer {
		d.Notes = append(d.Notes, "the website is served from its top folder: composer.json and vendor/ are reachable unless the website blocks them; a public/ folder is safer")
	}
	for _, n := range []string{".env", "auth.json"} {
		if isFile(n) {
			d.ExposedSecrets = append(d.ExposedSecrets, n)
		}
	}
	return d, nil
}
