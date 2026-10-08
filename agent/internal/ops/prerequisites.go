package ops

import (
	"bufio"
	"bytes"
	"context"
	"fmt"
	"regexp"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Check statuses (operations.schema.json system.prerequisites.read.result).
const (
	StatusOK      = "ok"
	StatusMissing = "missing"
	StatusFailed  = "failed"
	StatusInfo    = "info"
)

// Check is one prerequisite.
type Check struct {
	Name     string `json:"name"`
	Status   string `json:"status"`
	Required bool   `json:"required"`
	Detail   string `json:"detail"`
}

// OSInfo describes the host.
type OSInfo struct {
	ID        string `json:"id"`
	VersionID string `json:"version_id"`
	Arch      string `json:"arch"`
	Supported bool   `json:"supported"`
}

// PrerequisitesResult is the result of system.prerequisites.read.
type PrerequisitesResult struct {
	Ready        bool    `json:"ready"`
	AgentVersion string  `json:"agent_version"`
	OS           OSInfo  `json:"os"`
	Checks       []Check `json:"checks"`
}

// RequiredPHPModules are checked for every PHP version (names as printed by php -m).
var RequiredPHPModules = []string{
	"ctype", "curl", "dom", "fileinfo", "filter", "hash", "mbstring", "openssl", "pcre", "PDO",
	"pdo_mysql", "session", "tokenizer", "xml", "bcmath", "intl", "zip", "gd", "Zend OPcache", "pcntl",
}

var confDInclude = regexp.MustCompile(`(?m)^\s*include\s+/etc/nginx/conf\.d/\*\.conf\s*;`)

// prerequisites implements system.prerequisites.read. It is strictly read-only: it reads files,
// stats binaries and asks systemctl/ss for state. The only program it executes beyond those is
// `php -m`, run as the unprivileged user nobody.
func (d *Deps) prerequisites(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct{}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	var checks []Check
	add := func(name string, required bool, status, detail string) {
		if len(detail) > 500 {
			detail = detail[:500]
		}
		checks = append(checks, Check{Name: name, Status: status, Required: required, Detail: detail})
	}
	okIf := func(cond bool, missing string) string {
		if cond {
			return StatusOK
		}
		return missing
	}

	osInfo := d.osInfo()
	add("os.supported", true, okIf(osInfo.Supported, StatusFailed), osInfo.ID+" "+osInfo.VersionID+" "+osInfo.Arch)

	_, dockerBin := d.Host.Stat("/usr/bin/docker")
	_, dockerGroup := d.Host.LookupGroup("docker")
	add("docker.absent", true, okIf(dockerBin != nil && dockerGroup != nil, StatusFailed), "no docker binary and no docker group (a security property of this server)")

	d.binary(&checks, "nginx.binary", "/usr/sbin/nginx")
	add("nginx.active", true, okIf(d.unitActive(ctx, "nginx.service"), StatusFailed), "nginx.service (CloudForge-owned; read only)")
	conf, err := d.Host.ReadFile("/etc/nginx/nginx.conf")
	add("nginx.conf_d_included", true, okIf(err == nil && confDInclude.Match(conf), StatusFailed), "nginx.conf includes /etc/nginx/conf.d/*.conf")
	if _, err := d.Host.Stat("/etc/nginx/conf.d/zz-cloudops.conf"); err == nil {
		add("nginx.cloudops_include", false, StatusOK, "/etc/nginx/conf.d/zz-cloudops.conf present")
	} else {
		add("nginx.cloudops_include", false, StatusInfo, "not installed yet (installed with the first CloudOps site)")
	}

	for _, v := range d.Config.PHPVersions {
		d.binary(&checks, "php."+v+".cli", "/usr/bin/php"+v)
		d.binary(&checks, "php."+v+".fpm", "/usr/sbin/php-fpm"+v)
		status, detail := d.phpModules(ctx, v)
		add("php."+v+".modules", true, status, detail)
		enabled := d.unitState(ctx, "is-enabled", "php"+v+"-fpm.service")
		active := d.unitState(ctx, "is-active", "php"+v+"-fpm.service")
		st := StatusInfo
		if enabled == "disabled" && active != "active" {
			st = StatusOK
		}
		add("php."+v+".distro_fpm_unused", false, st, "distro php"+v+"-fpm.service: "+enabled+"/"+active+" (CloudOps runs its own masters)")
	}

	add("mysql.active", true, okIf(d.unitActive(ctx, "mysql.service"), StatusFailed), "mysql.service")
	loop, detail := d.mysqlLoopbackOnly(ctx)
	add("mysql.loopback_only", true, okIf(loop, StatusFailed), detail)

	d.executable(&checks, "composer", "/usr/local/bin/composer")
	d.binary(&checks, "node.binary", "/usr/bin/node")
	add("node.version", false, StatusInfo, "nodejs package "+d.packageVersion(ctx, "nodejs"))
	d.binary(&checks, "git", "/usr/bin/git")
	d.binary(&checks, "openssl", "/usr/bin/openssl")
	d.binary(&checks, "unzip", "/usr/bin/unzip")

	_, _, uerr := d.Host.LookupUser(d.Config.PanelUser)
	add("panel_user", true, okIf(uerr == nil, StatusMissing), "Linux user "+d.Config.PanelUser)
	_, gerr := d.Host.LookupGroup(d.Config.SocketGroup)
	add("socket_group", true, okIf(gerr == nil, StatusMissing), "group "+d.Config.SocketGroup)

	if free, err := system.FreeBytes(d.Config.AppsRoot); err == nil {
		floor := uint64(d.Config.DeployMinFreeMB) << 20
		if floor == 0 {
			floor = deploy.DefaultMinFree
		}
		add("disk.free", false, okIf(free >= floor, StatusFailed),
			fmt.Sprintf("%.1f GiB free for %s; deployments need at least %.1f GiB", float64(free)/(1<<30), d.Config.AppsRoot, float64(floor)/(1<<30)))
	} else {
		add("disk.free", false, StatusInfo, "free space under "+d.Config.AppsRoot+" unknown")
	}

	swaps, _ := d.Host.ReadFile("/proc/swaps")
	add("swap", false, okIf(bytes.Count(swaps, []byte("\n")) > 1, StatusInfo), "active swap devices: "+fmt.Sprint(max(bytes.Count(swaps, []byte("\n"))-1, 0)))
	if d.listening(ctx, "443") {
		add("port_443", false, StatusInfo, "something listens on 443")
	} else {
		add("port_443", false, StatusInfo, "not listening (opened through CloudForge in Phase 8)")
	}

	ready := true
	for _, c := range checks {
		if c.Required && c.Status != StatusOK {
			ready = false
		}
	}
	return PrerequisitesResult{Ready: ready, AgentVersion: d.Version, OS: osInfo, Checks: checks}, nil
}

func (d *Deps) osInfo() OSInfo {
	info := OSInfo{Arch: d.Host.Machine()}
	b, err := d.Host.ReadFile("/etc/os-release")
	if err == nil {
		s := bufio.NewScanner(bytes.NewReader(b))
		for s.Scan() {
			k, v, ok := strings.Cut(s.Text(), "=")
			if !ok {
				continue
			}
			v = strings.Trim(v, `"`)
			switch k {
			case "ID":
				info.ID = v
			case "VERSION_ID":
				info.VersionID = v
			}
		}
	}
	info.Supported = info.ID == "ubuntu" && info.VersionID == "24.04"
	return info
}

func (d *Deps) binary(checks *[]Check, name, path string) {
	if _, err := d.Host.Stat(path); err == nil {
		*checks = append(*checks, Check{Name: name, Status: StatusOK, Required: true, Detail: path})
		return
	}
	*checks = append(*checks, Check{Name: name, Status: StatusMissing, Required: true, Detail: path + " not found"})
}

func (d *Deps) executable(checks *[]Check, name, path string) {
	fi, err := d.Host.Stat(path)
	if err == nil && fi.Mode().IsRegular() && fi.Mode().Perm()&0o111 != 0 {
		*checks = append(*checks, Check{Name: name, Status: StatusOK, Required: true, Detail: path})
		return
	}
	*checks = append(*checks, Check{Name: name, Status: StatusMissing, Required: true, Detail: path + " not found or not executable"})
}

func (d *Deps) run(ctx context.Context, c system.Cmd) (system.Result, error) {
	if c.Timeout == 0 {
		c.Timeout = 10 * time.Second
	}
	return d.Runner.Run(ctx, c)
}

func (d *Deps) unitState(ctx context.Context, verb, unit string) string {
	res, err := d.run(ctx, system.Cmd{Path: "/usr/bin/systemctl", Args: []string{verb, unit}})
	if err != nil {
		return "unknown"
	}
	s := strings.TrimSpace(string(res.Stdout))
	if s == "" {
		return "unknown"
	}
	return s
}

func (d *Deps) unitActive(ctx context.Context, unit string) bool {
	return d.unitState(ctx, "is-active", unit) == "active"
}

func (d *Deps) packageVersion(ctx context.Context, pkg string) string {
	res, err := d.run(ctx, system.Cmd{Path: "/usr/bin/dpkg-query", Args: []string{"-W", "-f=${Version}", pkg}})
	if err != nil || res.ExitCode != 0 {
		return "not installed"
	}
	return strings.TrimSpace(string(res.Stdout))
}

func (d *Deps) phpModules(ctx context.Context, v string) (string, string) {
	uid, gid, err := d.Host.LookupUser("nobody")
	if err != nil {
		return StatusFailed, "cannot run php -m: user nobody not found"
	}
	res, err := d.run(ctx, system.Cmd{
		Path:       "/usr/bin/php" + v,
		Args:       []string{"-m"},
		Dir:        "/",
		Credential: &system.Credential{UID: uid, GID: gid},
	})
	if err != nil || res.ExitCode != 0 {
		return StatusFailed, "php" + v + " -m failed"
	}
	loaded := map[string]bool{}
	for _, line := range strings.Split(string(res.Stdout), "\n") {
		loaded[strings.TrimSpace(line)] = true
	}
	var missing []string
	for _, m := range RequiredPHPModules {
		if !loaded[m] {
			missing = append(missing, m)
		}
	}
	if len(missing) > 0 {
		return StatusMissing, "missing modules: " + strings.Join(missing, ", ")
	}
	return StatusOK, fmt.Sprintf("%d required modules loaded", len(RequiredPHPModules))
}

func (d *Deps) listeners(ctx context.Context, filter string) []string {
	res, err := d.run(ctx, system.Cmd{Path: "/usr/bin/ss", Args: []string{"-H", "-ltn", filter}})
	if err != nil {
		return nil
	}
	var addrs []string
	for _, line := range strings.Split(string(res.Stdout), "\n") {
		f := strings.Fields(line)
		if len(f) >= 4 {
			addrs = append(addrs, f[3])
		}
	}
	return addrs
}

func (d *Deps) listening(ctx context.Context, port string) bool {
	return len(d.listeners(ctx, "( sport = :"+port+" )")) > 0
}

func (d *Deps) mysqlLoopbackOnly(ctx context.Context) (bool, string) {
	addrs := d.listeners(ctx, "( sport = :3306 or sport = :33060 )")
	if len(addrs) == 0 {
		return false, "MySQL is not listening"
	}
	for _, a := range addrs {
		if !strings.HasPrefix(a, "127.") && !strings.HasPrefix(a, "[::1]:") {
			return false, "MySQL listens on " + a + " (not loopback)"
		}
	}
	return true, "MySQL listens on " + strings.Join(addrs, ", ")
}
