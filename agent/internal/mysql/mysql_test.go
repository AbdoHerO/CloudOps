package mysql

import (
	"context"
	"errors"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// recorder answers mysql invocations from a script and keeps what was sent.
type recorder struct {
	stdin   []string
	args    [][]string
	answers []system.Result
}

func (r *recorder) Run(_ context.Context, c system.Cmd) (system.Result, error) {
	r.stdin = append(r.stdin, string(c.Stdin))
	r.args = append(r.args, c.Args)
	if len(r.answers) == 0 {
		return system.Result{}, nil
	}
	a := r.answers[0]
	r.answers = r.answers[1:]
	return a, nil
}

func ok(out string) system.Result { return system.Result{Stdout: []byte(out)} }
func mysqlErr(code string) system.Result {
	return system.Result{ExitCode: 1, Stderr: []byte("ERROR " + code + " (HY000) at line 2: something quoting 'SECRETPASSWORD'")}
}

func TestCreateSendsThePasswordOnStdinAndEscapesTheGrant(t *testing.T) {
	r := &recorder{answers: []system.Result{ok("0\t0\t0\t0\n"), ok("")}}
	pw := "AbCdEfGhIjKlMnOpQrStUvWxYz012345"
	if err := (Admin{Runner: r}).Create(context.Background(), "co_test_laravel", pw); err != nil {
		t.Fatal(err)
	}
	for _, args := range r.args {
		if strings.Contains(strings.Join(args, " "), pw) {
			t.Fatal("the password appeared in the client's arguments")
		}
		if args[0] != "--no-defaults" {
			t.Fatal("--no-defaults must come first")
		}
	}
	sql := r.stdin[1]
	for _, want := range []string{"CREATE DATABASE `co_test_laravel`", "CREATE USER 'co_test_laravel'@'localhost'", "BY '" + pw + "'", "ON `co\\_test\\_laravel`.* TO 'co_test_laravel'@'localhost'"} {
		if !strings.Contains(sql, want) {
			t.Errorf("missing %q in:\n%s", want, sql)
		}
	}
}

func TestCreateNeverAdopts(t *testing.T) {
	for _, existing := range []string{"1\t0\t0\t0", "0\t1\t0\t0"} {
		r := &recorder{answers: []system.Result{ok(existing)}}
		err := (Admin{Runner: r}).Create(context.Background(), "co_shop", "AbCdEfGhIjKlMnOpQrStUvWxYz012345")
		if !errors.Is(err, ErrExists) || len(r.stdin) != 1 {
			t.Fatalf("%s: err %v after %d statements", existing, err, len(r.stdin))
		}
	}
}

func TestCreateUndoesAPartialCreation(t *testing.T) {
	r := &recorder{answers: []system.Result{ok("0\t0\t0\t0"), mysqlErr("1227"), ok("")}}
	err := (Admin{Runner: r}).Create(context.Background(), "co_shop", "AbCdEfGhIjKlMnOpQrStUvWxYz012345")
	if !errors.Is(err, ErrDenied) || len(r.stdin) != 3 || !strings.Contains(r.stdin[2], "DROP DATABASE IF EXISTS `co_shop`") {
		t.Fatalf("err %v, statements %q", err, r.stdin)
	}
	if strings.Contains(err.Error(), "SECRETPASSWORD") {
		t.Fatal("a MySQL message leaked into the error")
	}
}

func TestNamesOutsideTheNamespaceAreRefused(t *testing.T) {
	r := &recorder{}
	a := Admin{Runner: r}
	for _, name := range []string{"cloudops_panel", "mysql", "co_x'; DROP DATABASE mysql; --", "co_", "co_Shop", "root"} {
		if _, err := a.Inspect(context.Background(), name); err == nil {
			t.Errorf("%q accepted", name)
		}
		if a.Drop(context.Background(), name) == nil || a.SetPassword(context.Background(), name, "AbCdEfGhIjKlMnOpQrStUvWxYz012345") == nil {
			t.Errorf("%q accepted", name)
		}
	}
	if len(r.stdin) != 0 {
		t.Fatalf("statements were sent: %q", r.stdin)
	}
}

func TestPasswords(t *testing.T) {
	seen := map[string]bool{}
	for i := 0; i < 50; i++ {
		p, err := NewPassword()
		if err != nil || checkPassword(p) != nil || len(p) != 32 || seen[p] {
			t.Fatalf("bad password %q: %v", p, err)
		}
		seen[p] = true
	}
	if checkPassword("short") == nil || checkPassword(strings.Repeat("a", 30)+"'") == nil {
		t.Fatal("unsafe password accepted")
	}
}

func TestInspectAndDrop(t *testing.T) {
	r := &recorder{answers: []system.Result{ok("1\t1\t3\t49152\n")}}
	st, err := (Admin{Runner: r}).Inspect(context.Background(), "co_shop")
	if err != nil || !st.DatabaseExists || !st.UserExists || st.Tables != 3 || st.SizeBytes != 49152 {
		t.Fatalf("%+v %v", st, err)
	}
	if !strings.Contains(r.stdin[0], "information_schema_stats_expiry = 0") {
		t.Fatal("sizes would be read from a stale cache")
	}
	r = &recorder{answers: []system.Result{ok("0\t0\t0\t0")}}
	if err := (Admin{Runner: r}).Drop(context.Background(), "co_shop"); !errors.Is(err, ErrNotFound) {
		t.Fatalf("drop of nothing: %v", err)
	}
}
