package ops

import (
	"errors"
	"strings"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/mysql"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

func TestSetEnvReplacesInPlaceAndAppendsTheRest(t *testing.T) {
	in := "APP_NAME=shop\n# DB_HOST=commented stays\nDB_CONNECTION=sqlite\nDB_DATABASE=/srv/x.sqlite\nDB_CONNECTION=duplicate\nAPP_KEY=base64:abc\n"
	out := setEnv(in, dbEnv("co_shop", "Pw0123456789012345678901234567AB"))
	for _, want := range []string{
		"APP_NAME=shop\n", "# DB_HOST=commented stays\n", "DB_CONNECTION=mysql\n", "DB_DATABASE=co_shop\n",
		"APP_KEY=base64:abc\n", "DB_SOCKET=/run/mysqld/mysqld.sock\n", "DB_PASSWORD=Pw0123456789012345678901234567AB\n",
	} {
		if !strings.Contains(out, want) {
			t.Errorf("missing %q in:\n%s", want, out)
		}
	}
	if strings.Count(out, "DB_CONNECTION=") != 1 || strings.Contains(out, "sqlite\n") && strings.Contains(out, "DB_CONNECTION=sqlite") {
		t.Errorf("old or duplicate value kept:\n%s", out)
	}
	if strings.Index(out, "DB_CONNECTION=mysql") > strings.Index(out, "APP_KEY=") {
		t.Error("an existing key must be replaced in place")
	}
	if !strings.HasSuffix(out, "\n") || strings.Contains(out, "\n\n\n") {
		t.Errorf("layout: %q", out)
	}
}

func TestSetEnvOnEmptyContent(t *testing.T) {
	if got := setEnv("", [][2]string{{"DB_PASSWORD", ""}}); got != "# Database (CloudOps db.create)\nDB_PASSWORD=\n" {
		t.Fatalf("%q", got)
	}
}

func TestMySQLErrorsAreSecretFree(t *testing.T) {
	cases := map[error]string{
		mysql.ErrExists:              protocol.CodeDeniedResource,
		mysql.ErrNotFound:            protocol.CodeNotFound,
		mysql.ErrDenied:              protocol.CodePreconditionFailed,
		errors.New("something else"): protocol.CodeOperationFailed,
	}
	for err, code := range cases {
		if got := mysqlError(err); got.Code != code || strings.Contains(got.Message, "something else") {
			t.Errorf("%v -> %+v", err, got)
		}
	}
}
