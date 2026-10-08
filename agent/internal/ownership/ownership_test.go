package ownership

import (
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/contracts"
)

func checker(t *testing.T) (*Checker, contracts.Ownership) {
	t.Helper()
	set, err := contracts.Load()
	if err != nil {
		t.Fatal(err)
	}
	c, err := New(set.Ownership)
	if err != nil {
		t.Fatal(err)
	}
	return c, set.Ownership
}

// One refusal test per deny-list entry: the entry itself and a path below it.
func TestEveryDeniedPrefixIsRefused(t *testing.T) {
	c, o := checker(t)
	if len(o.Denied.PathPrefixes) < 20 {
		t.Fatalf("deny list unexpectedly short: %d", len(o.Denied.PathPrefixes))
	}
	for _, d := range o.Denied.PathPrefixes {
		base := strings.TrimSuffix(d, "/")
		for _, p := range []string{base, base + "/cloudops-test"} {
			if c.exceptions[p] {
				continue
			}
			var oe *Error
			if err := c.CheckPath(p); !asErr(err, &oe) || oe.Reason != ReasonDenied {
				t.Errorf("%s (deny entry %s): got %v, expected a 'denied' refusal", p, d, err)
			}
		}
	}
}

func asErr(err error, target **Error) bool {
	e, ok := err.(*Error)
	if ok {
		*target = e
	}
	return ok
}

func TestCloudForgeAndInfrastructurePathsAreRefused(t *testing.T) {
	c, _ := checker(t)
	for _, p := range []string{
		"/etc/nginx/nginx.conf",
		"/etc/nginx/conf.d/cloudforge-app.example.com.conf",
		"/etc/nginx/sites-enabled/default",
		"/etc/nginx",
		"/opt/cloudforge/ansible/venv/bin/python",
		"/var/lib/cloudforge/nginx/backups/latest.tar.gz",
		"/etc/letsencrypt/live/example.com/privkey.pem",
		"/var/lib/docker/volumes/x/_data",
		"/etc/docker/daemon.json",
		"/run/docker.sock",
		"/var/lib/jenkins/secrets/initialAdminPassword",
		"/etc/systemd/system/jenkins.service.d/cloudforge.conf",
		"/etc/systemd/system/docker.service",
		"/etc/systemd/system/nginx.service.d/override.conf",
		"/etc/apt/sources.list.d/evil.list",
		"/etc/ssh/sshd_config",
		"/etc/sudoers",
		"/etc/sudoers.d/cloudops",
		"/etc/passwd",
		"/etc/shadow",
		"/etc/nftables.conf",
		"/etc/iptables/rules.v4",
		"/etc/mysql/debian.cnf",
		"/var/lib/mysql/mysql.ibd",
		"/etc/php/8.3/fpm/php.ini",
		"/root/.ssh/authorized_keys",
		"/home/ubuntu/.ssh/authorized_keys",
		"/usr/local/sbin/cloudops-agent",
		"/usr/bin/php",
		"/boot/grub/grub.cfg",
	} {
		if err := c.CheckPath(p); err == nil {
			t.Errorf("%s: allowed, expected refusal", p)
		}
	}
}

func TestOwnedPathsAreAllowed(t *testing.T) {
	c, _ := checker(t)
	for _, p := range []string{
		"/etc/nginx/conf.d/zz-cloudops.conf",
		"/etc/cloudops/nginx/sites/shop.conf",
		"/etc/cloudops/php/8.3/pool.d/shop.conf",
		"/srv/cloudops/apps/shop/shared/.env",
		"/var/lib/cloudops/manifest.json",
		"/var/log/cloudops/agent-audit.log",
		"/run/cloudops/php/8.3/shop.sock",
		"/etc/systemd/system/cloudops-php8.3-fpm.service",
		"/etc/systemd/system/cloudops-shop-worker@.service",
		"/etc/cron.d/cloudops-shop",
		"/etc/logrotate.d/cloudops-apps",
	} {
		if err := c.CheckPath(p); err != nil {
			t.Errorf("%s: refused: %v", p, err)
		}
	}
}

func TestNotOwnedAndInvalidPaths(t *testing.T) {
	c, _ := checker(t)
	cases := map[string]string{
		"/srv/cloudops":                       ReasonNotOwned, // an owned root as a whole
		"/srv/cloudopsx/apps":                 ReasonNotOwned,
		"/srv/other":                          ReasonNotOwned,
		"/etc/systemd/system/other.service":   ReasonNotOwned,
		"/etc/cron.d/backup":                  ReasonNotOwned,
		"/etc/nginx/conf.d/zz-cloudops2.conf": ReasonDenied,
		"/srv/cloudops/apps/../../etc/passwd": ReasonInvalid,
		"/srv/cloudops/apps/shop/":            ReasonInvalid,
		"relative/path":                       ReasonInvalid,
		"":                                    ReasonInvalid,
		"/srv/cloudops/apps/a\x00b":           ReasonInvalid,
	}
	for p, want := range cases {
		err := c.CheckPath(p)
		var oe *Error
		if err == nil || !asErr(err, &oe) || oe.Reason != want {
			t.Errorf("%q: got %v, want %s", p, err, want)
		}
	}
}

func TestNames(t *testing.T) {
	c, _ := checker(t)
	ok := map[string][]string{
		"linux_user":      {"cloudops", "co-shop", "co-test-laravel"},
		"systemd_unit":    {"cloudops-agent.service", "cloudops-php8.3-fpm.service", "cloudops-shop-worker@1.service"},
		"mysql_database":  {"co_shop", "co_test_laravel"},
		"mysql_user":      {"co_shop", "cloudops_admin", "cloudops_panel"},
		"nginx_site_file": {"/etc/cloudops/nginx/sites/shop.conf"},
	}
	bad := map[string][]string{
		"linux_user":      {"root", "www-data", "ubuntu", "jenkins", "co-", "co-../x", "mysql"},
		"systemd_unit":    {"nginx.service", "jenkins.service", "docker.service", "mysql.service", "php8.3-fpm.service"},
		"mysql_database":  {"mysql", "sys", "information_schema", "shop", "co_"},
		"mysql_user":      {"root", "debian-sys-maint", "mysql.sys", "co-shop"},
		"nginx_site_file": {"/etc/nginx/conf.d/cloudforge-x.conf", "/etc/cloudops/nginx/sites/../x.conf"},
		"unknown_kind":    {"x"},
	}
	for kind, names := range ok {
		for _, n := range names {
			if err := c.CheckName(kind, n); err != nil {
				t.Errorf("%s %s: refused: %v", kind, n, err)
			}
		}
	}
	for kind, names := range bad {
		for _, n := range names {
			if err := c.CheckName(kind, n); err == nil {
				t.Errorf("%s %s: allowed, expected refusal", kind, n)
			}
		}
	}
}
