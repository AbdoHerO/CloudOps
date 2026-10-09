package ops

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"regexp"
	"runtime"
	"slices"
	"strconv"
	"strings"

	"github.com/AbdoHerO/CloudOps/agent/internal/apps"
	"github.com/AbdoHerO/CloudOps/agent/internal/deploy"
	"github.com/AbdoHerO/CloudOps/agent/internal/nginx"
	"github.com/AbdoHerO/CloudOps/agent/internal/node"
	"github.com/AbdoHerO/CloudOps/agent/internal/phpfpm"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// lockAppAndRegistry takes the registry lock (application changes are serialised, so two
// applications can never take the same hostname at once) and the application's deployment lock.
func (d *Deps) lockAppAndRegistry(slug string) (func(), *protocol.Error) {
	if !d.appMu.TryLock() {
		return nil, fail(protocol.CodeBusy, "another application change is in progress")
	}
	unlock, perr := d.lockApp(slug)
	if perr != nil {
		d.appMu.Unlock()
		return nil, perr
	}
	return func() { unlock(); d.appMu.Unlock() }, nil
}

// appHostnamesSet replaces the hostnames of an application (the first is the primary). Every new
// hostname is checked against every server_name on the host; the site is rewritten through
// nginx -t, and on a failed test the previous site keeps being served.
func (d *Deps) appHostnamesSet(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug      string   `json:"slug"`
		Hostnames []string `json:"hostnames"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if len(p.Hostnames) == 0 || len(p.Hostnames) > 10 {
		return nil, fail(protocol.CodeInvalidParams, "an application has 1 to 10 hostnames")
	}
	for i, h := range p.Hostnames {
		if !apps.HostnameRe.MatchString(h) || slices.Index(p.Hostnames, h) != i {
			return nil, fail(protocol.CodeInvalidParams, "invalid or repeated hostname")
		}
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	unlock, perr := d.lockAppAndRegistry(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()

	var added []string
	for _, h := range p.Hostnames {
		if !slices.Contains(a.Hostnames, h) {
			added = append(added, h)
		}
	}
	if perr := d.checkHostnames(ctx, added, a.Slug); perr != nil {
		return nil, perr
	}
	next := a
	next.Hostnames = p.Hostnames
	// A hostname under a managed domain is HTTPS at once: the certificate covering it is used, or
	// issued first (one that cannot be issued stays on HTTP; the daily run retries).
	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	var results []tlsResult
	next.TLS, results = d.coverHostnames(ctx, p.Hostnames, certsInUse(list))
	d.recordTLS(callerName(call), results, false)
	if len(next.TLS) > 0 {
		if err := d.prepareHTTPS(ctx); err != nil {
			return nil, fail(protocol.CodeOperationFailed, "the HTTPS prerequisites could not be written; the previous hostnames are still served")
		}
	}
	site, err := nginx.RenderSite(d.siteParams(next))
	if err != nil {
		return nil, fail(protocol.CodeInvalidParams, "the site could not be rendered for these hostnames")
	}
	if err := d.Nginx.ApplySite(ctx, a.Slug, site); err != nil {
		if errors.Is(err, nginx.ErrTestFailed) {
			return nil, fail(protocol.CodeOperationFailed, "nginx rejected the configuration; the previous hostnames are still served")
		}
		return nil, fail(protocol.CodeOperationFailed, "the site could not be updated; the previous hostnames are still served")
	}
	if err := d.Apps.Put(next); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the site is updated but the application record could not be written")
	}
	if pruned := d.pruneHostCerts(); len(pruned) > 0 {
		d.recordTLS(callerName(call), pruned, false)
	}
	// APP_URL follows a new primary hostname (only when it still names the old one).
	if a.Type == "laravel" && a.Hostnames[0] != p.Hostnames[0] {
		if env, exists, err := d.readEnv(a.Slug); err == nil && exists {
			re := regexp.MustCompile(`(?m)^APP_URL=(https?)://` + regexp.QuoteMeta(a.Hostnames[0]) + `/?$`)
			if m := re.FindStringSubmatch(env); m != nil {
				_, _ = d.writeEnv(ctx, next, re.ReplaceAllString(env, "APP_URL="+m[1]+"://"+p.Hostnames[0]))
			}
		}
	}
	d.writeManifest()
	d.reconcileParked(ctx)
	return map[string]any{"application": next}, nil
}

// The gitUrl and healthPath patterns of contracts/schemas/common.schema.json, checked again here.
var (
	gitURLRe = regexp.MustCompile(`^(https://[A-Za-z0-9.-]+(:[0-9]{1,5})?/[A-Za-z0-9._~/-]+|git@[A-Za-z0-9.-]+:[A-Za-z0-9._~/-]+)$`)
	healthRe = regexp.MustCompile(`^/[A-Za-z0-9._~/-]{0,199}$`)
)

// appUpdate changes the repository, the branch or the health path of an application, the
// public folder and single-page fallback of a static website, or the memory limit of a Next.js
// website. The deploy key stays the same; the next deployment uses the new source. A new public
// folder or fallback applies at once (the site is rewritten through nginx -t); a new memory limit
// restarts the Next.js process without downtime.
func (d *Deps) appUpdate(ctx context.Context, call Call) (any, *protocol.Error) {
	var p struct {
		Slug         string           `json:"slug"`
		Repository   *apps.Repository `json:"repository"`
		HealthPath   *string          `json:"health_path"`
		DocumentRoot *string          `json:"document_root"`
		SPAFallback  *bool            `json:"spa_fallback"`
		MemoryMB     *int             `json:"memory_mb"`
	}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	a, perr := d.getApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	if p.Repository != nil {
		u, b := p.Repository.URL, p.Repository.Branch
		if !gitURLRe.MatchString(u) || len(u) > 300 || strings.Contains(u, "..") || !refRe.MatchString(b) || strings.Contains(b, "..") {
			return nil, fail(protocol.CodeInvalidParams, "the repository must be https://host/path or git@host:path (no credentials), with a valid branch")
		}
	}
	if p.HealthPath != nil && (!healthRe.MatchString(*p.HealthPath) || strings.Contains(*p.HealthPath, "..")) {
		return nil, fail(protocol.CodeInvalidParams, "invalid health path")
	}
	if (p.DocumentRoot != nil || p.SPAFallback != nil) && a.Type != apps.TypeStatic {
		return nil, fail(protocol.CodeInvalidParams, "the public folder and the single-page fallback can be changed for static websites")
	}
	if p.DocumentRoot != nil && !slices.Contains(apps.DocumentRoots, *p.DocumentRoot) {
		return nil, fail(protocol.CodeInvalidParams, "invalid public folder")
	}
	if p.MemoryMB != nil && (a.Type != apps.TypeNextJS || a.Runtime == nil || !slices.Contains(node.MemoryChoices, *p.MemoryMB)) {
		return nil, fail(protocol.CodeInvalidParams, "the memory limit (256, 512, 1024 or 2048 MB) is for Next.js websites")
	}
	unlock, perr := d.lockApp(p.Slug)
	if perr != nil {
		return nil, perr
	}
	defer unlock()
	if p.Repository != nil {
		// Giving an upload website a repository makes it a Git website from the next deployment.
		a.Repository, a.Source = p.Repository, ""
	}
	if p.HealthPath != nil {
		a.HealthPath = *p.HealthPath
	}
	siteChanged := false
	if p.DocumentRoot != nil && *p.DocumentRoot != a.DocumentRoot {
		a.DocumentRoot, siteChanged = *p.DocumentRoot, true
	}
	if p.SPAFallback != nil && *p.SPAFallback != a.SPAFallback {
		a.SPAFallback, siteChanged = *p.SPAFallback, true
	}
	if siteChanged {
		site, err := nginx.RenderSite(d.siteParams(a))
		if err != nil {
			return nil, fail(protocol.CodeOperationFailed, "the site could not be rendered")
		}
		if err := d.Nginx.ApplySite(ctx, a.Slug, site); err != nil {
			if perr := refusal(err); perr != nil {
				return nil, perr
			}
			return nil, fail(protocol.CodeOperationFailed, "nginx refused the new site; the previous one stays")
		}
	}
	memoryChanged := p.MemoryMB != nil && *p.MemoryMB != a.Runtime.MemoryMB
	if memoryChanged {
		rt := *a.Runtime
		rt.MemoryMB = *p.MemoryMB
		a.Runtime = &rt
		if _, err := d.Node.EnsureUnits(ctx, d.nodeApp(a)); err != nil {
			return nil, fail(protocol.CodeOperationFailed, "the process units could not be rewritten")
		}
	}
	if err := d.Apps.Put(a); err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application record could not be written")
	}
	if memoryChanged && running(a) {
		if _, err := d.restartRuntime(ctx, a); err != nil {
			return nil, fail(protocol.CodeOperationFailed, "the new memory limit is saved, but the restart failed (the running process keeps serving): "+err.Error())
		}
		a, _ = d.Apps.Get(p.Slug)
	}
	d.writeManifest()
	return map[string]any{"application": a}, nil
}

// MaskedValue stands for a secret value in app.env.read; app.env.write with preserve_masked
// keeps the current value of a KEY=*** line.
const MaskedValue = "***"

var envLineRe = regexp.MustCompile(`^([A-Z][A-Z0-9_]*)=(.*)$`)

// maskEnv hides the value of every secret-looking key (deploy.IsSecretKey). masked lists each
// masked key once.
func maskEnv(content string) (string, []string) {
	var out, masked []string
	for _, line := range strings.Split(content, "\n") {
		if m := envLineRe.FindStringSubmatch(line); m != nil && deploy.IsSecretKey(m[1]) && strings.Trim(m[2], `"' `) != "" {
			out = append(out, m[1]+"="+MaskedValue)
			if !slices.Contains(masked, m[1]) {
				masked = append(masked, m[1])
			}
			continue
		}
		out = append(out, line)
	}
	return strings.Join(out, "\n"), masked
}

// unmaskEnv puts the current value back for every KEY=*** line of content. A key defined more
// than once keeps each value in its place: the n-th KEY=*** gets the n-th current KEY.
func unmaskEnv(content, current string) (string, error) {
	values := map[string][]string{}
	for _, line := range strings.Split(current, "\n") {
		if m := envLineRe.FindStringSubmatch(line); m != nil {
			values[m[1]] = append(values[m[1]], m[2])
		}
	}
	seen := map[string]int{}
	lines := strings.Split(content, "\n")
	for i, line := range lines {
		m := envLineRe.FindStringSubmatch(line)
		if m == nil || m[2] != MaskedValue {
			continue
		}
		n := seen[m[1]]
		seen[m[1]]++
		if n >= len(values[m[1]]) {
			return "", fmt.Errorf("%s has no current value to keep", m[1])
		}
		lines[i] = m[1] + "=" + values[m[1]][n]
	}
	return strings.Join(lines, "\n"), nil
}

// appEnvRead returns shared/.env with every secret value masked: the panel can edit an .env
// without ever seeing a password, a key or a token.
func (d *Deps) appEnvRead(_ context.Context, call Call) (any, *protocol.Error) {
	var p slugParams
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	if _, perr := d.getApp(p.Slug); perr != nil {
		return nil, perr
	}
	env, exists, err := d.readEnv(p.Slug)
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "shared/.env could not be read safely")
	}
	content, masked := maskEnv(env)
	if masked == nil {
		masked = []string{}
	}
	return map[string]any{"exists": exists, "content": content, "masked_keys": masked}, nil
}

// --- capacity ------------------------------------------------------------------------------

// FPMMemoryPerChildMiB is the planning figure for one PHP-FPM child of a Laravel application.
const FPMMemoryPerChildMiB = 64

func (d *Deps) maxApplications() int {
	if d.Config.MaxApplications > 0 {
		return d.Config.MaxApplications
	}
	return 20
}

func (d *Deps) maxWorkers() int {
	if d.Config.MaxWorkers > 0 {
		return d.Config.MaxWorkers
	}
	return 12
}

// checkCapacity refuses a new application beyond the configured number.
func (d *Deps) checkCapacity() *protocol.Error {
	list, err := d.Apps.List()
	if err != nil {
		return fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	if len(list) >= d.maxApplications() {
		return fail(protocol.CodePreconditionFailed, fmt.Sprintf("this server is configured for at most %d applications (max_applications)", d.maxApplications()))
	}
	return nil
}

// checkWorkerCapacity refuses more queue workers on the server than configured.
func (d *Deps) checkWorkerCapacity(slug string, count int) *protocol.Error {
	list, err := d.Apps.List()
	if err != nil {
		return fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	total := count
	for _, a := range list {
		if a.Slug != slug {
			total += a.Workers.Count
		}
	}
	if total > d.maxWorkers() {
		return fail(protocol.CodePreconditionFailed, fmt.Sprintf("this server is configured for at most %d queue workers in all (max_workers)", d.maxWorkers()))
	}
	return nil
}

func meminfo() map[string]uint64 {
	out := map[string]uint64{}
	b, err := os.ReadFile("/proc/meminfo")
	if err != nil {
		return out
	}
	s := bufio.NewScanner(bytes.NewReader(b))
	for s.Scan() {
		f := strings.Fields(s.Text())
		if len(f) >= 2 {
			if n, err := strconv.ParseUint(f[1], 10, 64); err == nil {
				out[strings.TrimSuffix(f[0], ":")] = n * 1024
			}
		}
	}
	return out
}

func load1() float64 {
	b, err := os.ReadFile("/proc/loadavg")
	if err != nil {
		return 0
	}
	f := strings.Fields(string(b))
	if len(f) == 0 {
		return 0
	}
	v, _ := strconv.ParseFloat(f[0], 64)
	return v
}

// systemCapacity reports how much this server is asked to carry and warns before it is too much.
// It never refuses on memory: the limits that are enforced are max_applications and max_workers.
func (d *Deps) systemCapacity(_ context.Context, call Call) (any, *protocol.Error) {
	var p struct{}
	if err := decode(call.Params, &p); err != nil {
		return nil, err
	}
	list, err := d.Apps.List()
	if err != nil {
		return nil, fail(protocol.CodeOperationFailed, "the application registry could not be read")
	}
	workers, databases, pools, nodeMiB := 0, 0, 0, 0
	for _, a := range list {
		workers += a.Workers.Count
		if a.Database != nil {
			databases++
		}
		if a.RunsPHP() {
			pools++
		}
		if a.Type == apps.TypeNextJS && a.Runtime != nil {
			nodeMiB += a.Runtime.MemoryMB
		}
	}
	children := pools * phpfpm.MaxChildrenPerPool
	mem := meminfo()
	diskTotal, diskFree, _ := system.DiskUsage(d.Config.AppsRoot)
	var warnings []string
	if t := mem["MemTotal"]; t > 0 && mem["MemAvailable"]*100/t < 15 {
		warnings = append(warnings, fmt.Sprintf("memory: only %d%% available", mem["MemAvailable"]*100/t))
	}
	if t := mem["SwapTotal"]; t > 0 && (t-mem["SwapFree"])*100/t > 50 {
		warnings = append(warnings, fmt.Sprintf("swap: %d%% in use", (t-mem["SwapFree"])*100/t))
	}
	if diskTotal > 0 && (diskFree < 10<<30 || diskFree*100/diskTotal < 10) {
		warnings = append(warnings, fmt.Sprintf("disk: %.1f GiB free under %s", float64(diskFree)/(1<<30), d.Config.AppsRoot))
	}
	if len(list)*100 >= d.maxApplications()*80 {
		warnings = append(warnings, fmt.Sprintf("applications: %d of %d allowed", len(list), d.maxApplications()))
	}
	if workers*100 >= d.maxWorkers()*80 && workers > 0 {
		warnings = append(warnings, fmt.Sprintf("queue workers: %d of %d allowed", workers, d.maxWorkers()))
	}
	if worst := uint64(children) * FPMMemoryPerChildMiB << 20; worst > phpfpm.MasterMemoryMax {
		warnings = append(warnings, fmt.Sprintf("PHP-FPM: at full load %d children could need %.1f GiB, above the %.0f GiB the PHP masters may use",
			children, float64(worst)/(1<<30), float64(phpfpm.MasterMemoryMax)/(1<<30)))
	}
	// Each Next.js website may use up to its memory limit (twice that for a few seconds while a
	// deployment or restart swaps its process).
	if t := mem["MemTotal"]; t > 0 && uint64(nodeMiB)<<20 > t/2 {
		warnings = append(warnings, fmt.Sprintf("Next.js: the websites' memory limits add up to %d MiB, more than half of this server's memory", nodeMiB))
	}
	warnings = append(warnings, d.tlsWarnings()...)
	if warnings == nil {
		warnings = []string{}
	}
	return map[string]any{
		"applications": map[string]any{"count": len(list), "limit": d.maxApplications()},
		"workers":      map[string]any{"count": workers, "limit": d.maxWorkers()},
		"databases":    databases,
		"php_fpm": map[string]any{"children_per_pool": phpfpm.MaxChildrenPerPool, "children_total": children,
			"memory_limit_bytes": phpfpm.MasterMemoryMax},
		"memory":   map[string]any{"total_bytes": mem["MemTotal"], "available_bytes": mem["MemAvailable"]},
		"swap":     map[string]any{"total_bytes": mem["SwapTotal"], "free_bytes": mem["SwapFree"]},
		"disk":     map[string]any{"total_bytes": diskTotal, "free_bytes": diskFree},
		"load1":    load1(),
		"cpus":     runtime.NumCPU(),
		"warnings": warnings,
	}, nil
}
