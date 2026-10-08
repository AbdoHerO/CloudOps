package workers

import (
	"strings"
	"testing"
)

var shop = App{Slug: "shop", PHPVersion: "8.3", Dir: "/srv/cloudops/apps/shop"}

func TestUnitRunsAsTheApplicationUserWithLimits(t *testing.T) {
	unit, err := RenderUnit(shop, []string{"high", "default"})
	if err != nil {
		t.Fatal(err)
	}
	u := string(unit)
	for _, want := range []string{
		"User=co-shop\n", "Group=co-shop\n", "WorkingDirectory=/srv/cloudops/apps/shop/current\n",
		"ExecStart=/usr/bin/php8.3 /srv/cloudops/apps/shop/current/artisan queue:work --queue=high,default ",
		"--timeout=300 ", "TimeoutStopSec=330\n", "KillSignal=SIGTERM\n", "NoNewPrivileges=yes\n",
		"ProtectSystem=strict\n", "ReadWritePaths=/srv/cloudops/apps/shop\n", "MemoryMax=512M\n", "Restart=always\n",
	} {
		if !strings.Contains(u, want) {
			t.Errorf("unit lacks %q", want)
		}
	}
	if strings.Contains(u, "User=root") {
		t.Fatal("a worker must never run as root")
	}
	if d, _ := RenderUnit(shop, nil); !strings.Contains(string(d), "--queue=default ") {
		t.Fatal("the default queue is 'default'")
	}
}

func TestInvalidInputIsRefused(t *testing.T) {
	for _, q := range []string{"Default", "a b", "x;rm -rf /", strings.Repeat("q", 40), ""} {
		if _, err := RenderUnit(shop, []string{q}); err == nil {
			t.Errorf("queue %q accepted", q)
		}
	}
	for _, a := range []App{
		{Slug: "Shop", PHPVersion: "8.3", Dir: "/srv/cloudops/apps/Shop"},
		{Slug: "shop", PHPVersion: "8.3; id", Dir: "/srv/cloudops/apps/shop"},
		{Slug: "shop", PHPVersion: "8.3", Dir: "/etc"},
	} {
		if _, err := RenderUnit(a, nil); err == nil {
			t.Errorf("%+v accepted", a)
		}
		if _, err := RenderCron(a); err == nil {
			t.Errorf("%+v accepted for cron", a)
		}
	}
}

func TestCronEntryRunsTheSchedulerAsTheApplicationUser(t *testing.T) {
	entry, err := RenderCron(shop)
	if err != nil {
		t.Fatal(err)
	}
	line := ""
	for _, l := range strings.Split(string(entry), "\n") {
		if strings.HasPrefix(l, "* * * * * ") {
			line = l
		}
	}
	want := "* * * * * co-shop cd /srv/cloudops/apps/shop/current && /usr/bin/php8.3 artisan schedule:run --no-interaction >> /srv/cloudops/apps/shop/logs/scheduler.log 2>&1"
	if line != want {
		t.Fatalf("cron line\n got %q\nwant %q", line, want)
	}
}

func TestNames(t *testing.T) {
	if TemplateName("shop") != "cloudops-shop-worker@.service" || UnitName("shop", 2) != "cloudops-shop-worker@2.service" {
		t.Fatal("unit names")
	}
	if (Manager{}).CronPath("shop") != "/etc/cron.d/cloudops-shop" {
		t.Fatal("cron path")
	}
}
