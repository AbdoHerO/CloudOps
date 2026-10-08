// Package mysql manages CloudOps application databases as cloudops_admin, the account that only
// the root OS user (the agent) can log in to (auth_socket, no password; scripts/setup-mysql.sh).
// cloudops_admin holds privileges on `co\_%` databases only and cannot change any other account.
//
// SQL is sent to the mysql client on stdin, never in its arguments, so a generated password never
// appears in a process list. Names are validated against the CloudOps namespace before they are
// put in a statement; passwords are generated here from [A-Za-z0-9] only.
package mysql

import (
	"context"
	"crypto/rand"
	"errors"
	"fmt"
	"math/big"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Client, socket and account.
const (
	Client    = "/usr/bin/mysql"
	Socket    = "/run/mysqld/mysqld.sock"
	AdminUser = "cloudops_admin"
)

// NameRe is the CloudOps namespace for application databases and users (contracts/ownership.json).
var NameRe = regexp.MustCompile(`^co_[a-z][a-z0-9_]{1,24}[a-z0-9]$`)

// Errors without any detail from MySQL (its messages can quote statements).
var (
	ErrExists   = errors.New("mysql: the database or its user already exists")
	ErrNotFound = errors.New("mysql: no such database")
	ErrDenied   = errors.New("mysql: access denied for cloudops_admin")
)

var errorCodeRe = regexp.MustCompile(`ERROR (\d{4})`)

// Admin runs statements as cloudops_admin.
type Admin struct {
	Runner system.Runner
}

// Status of one application database.
type Status struct {
	DatabaseExists bool
	UserExists     bool
	Tables         int
	SizeBytes      int64
}

func (a Admin) run(ctx context.Context, sql string) (string, error) {
	res, err := a.Runner.Run(ctx, system.Cmd{
		Path: Client,
		Args: []string{"--no-defaults", "--protocol=socket", "--socket=" + Socket, "--user=" + AdminUser,
			"--batch", "--skip-column-names", "--raw"},
		Env:     []string{"PATH=/usr/bin:/bin", "LC_ALL=C"},
		Stdin:   []byte(sql),
		Timeout: 45 * time.Second,
	})
	if err != nil {
		return "", err
	}
	if res.ExitCode != 0 {
		return "", classify(string(res.Stderr))
	}
	return string(res.Stdout), nil
}

func classify(stderr string) error {
	m := errorCodeRe.FindStringSubmatch(stderr)
	if m == nil {
		return errors.New("mysql: the client failed")
	}
	switch m[1] {
	case "1007", "1396":
		return ErrExists
	case "1008", "1049":
		return ErrNotFound
	case "1044", "1045", "1142", "1227", "1698":
		return ErrDenied
	}
	return fmt.Errorf("mysql: error %s", m[1])
}

func checkName(name string) error {
	if !NameRe.MatchString(name) {
		return errors.New("mysql: name outside the CloudOps namespace")
	}
	return nil
}

// grantName escapes the GRANT wildcards: in `co_shop`.* the underscore would match any character.
func grantName(name string) string { return strings.ReplaceAll(name, "_", `\_`) }

// Inspect reports whether the database and the user exist, with the table count and size.
func (a Admin) Inspect(ctx context.Context, name string) (Status, error) {
	if err := checkName(name); err != nil {
		return Status{}, err
	}
	out, err := a.run(ctx, fmt.Sprintf(
		"SET SESSION information_schema_stats_expiry = 0;\n"+
			"SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '%[1]s'), "+
			"(SELECT COUNT(*) FROM mysql.user WHERE User = '%[1]s' AND Host = 'localhost'), "+
			"(SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '%[1]s'), "+
			"(SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '%[1]s');\n", name))
	if err != nil {
		return Status{}, err
	}
	f := strings.Fields(out)
	if len(f) != 4 {
		return Status{}, errors.New("mysql: unexpected answer")
	}
	n := make([]int64, 4)
	for i, s := range f {
		if n[i], err = strconv.ParseInt(s, 10, 64); err != nil {
			return Status{}, errors.New("mysql: unexpected answer")
		}
	}
	return Status{DatabaseExists: n[0] > 0, UserExists: n[1] > 0, Tables: int(n[2]), SizeBytes: n[3]}, nil
}

// Create makes the database and its user, with privileges on that database only. An existing
// database or user is never adopted (ErrExists). On failure, what this call created is removed.
func (a Admin) Create(ctx context.Context, name, password string) error {
	if err := checkName(name); err != nil {
		return err
	}
	if err := checkPassword(password); err != nil {
		return err
	}
	st, err := a.Inspect(ctx, name)
	if err != nil {
		return err
	}
	if st.DatabaseExists || st.UserExists {
		return ErrExists
	}
	_, err = a.run(ctx, fmt.Sprintf(
		"CREATE DATABASE `%[1]s` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;\n"+
			"CREATE USER '%[1]s'@'localhost' IDENTIFIED WITH caching_sha2_password BY '%[2]s';\n"+
			"GRANT ALL PRIVILEGES ON `%[3]s`.* TO '%[1]s'@'localhost';\n", name, password, grantName(name)))
	if err != nil {
		_, _ = a.run(ctx, fmt.Sprintf("DROP USER IF EXISTS '%[1]s'@'localhost';\nDROP DATABASE IF EXISTS `%[1]s`;\n", name))
		return err
	}
	return nil
}

// SetPassword replaces the user's password.
func (a Admin) SetPassword(ctx context.Context, name, password string) error {
	if err := checkName(name); err != nil {
		return err
	}
	if err := checkPassword(password); err != nil {
		return err
	}
	_, err := a.run(ctx, fmt.Sprintf("ALTER USER '%s'@'localhost' IDENTIFIED WITH caching_sha2_password BY '%s';\n", name, password))
	if errors.Is(err, ErrExists) { // 1396 on ALTER USER means the user does not exist
		return ErrNotFound
	}
	return err
}

// Drop removes the database and its user (ErrNotFound when neither exists).
func (a Admin) Drop(ctx context.Context, name string) error {
	if err := checkName(name); err != nil {
		return err
	}
	st, err := a.Inspect(ctx, name)
	if err != nil {
		return err
	}
	if !st.DatabaseExists && !st.UserExists {
		return ErrNotFound
	}
	_, err = a.run(ctx, fmt.Sprintf("DROP DATABASE IF EXISTS `%[1]s`;\nDROP USER IF EXISTS '%[1]s'@'localhost';\n", name))
	return err
}

const passwordAlphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789"

// NewPassword returns 32 random characters from [A-Za-z0-9] (190 bits).
func NewPassword() (string, error) {
	b := make([]byte, 32)
	max := big.NewInt(int64(len(passwordAlphabet)))
	for i := range b {
		n, err := rand.Int(rand.Reader, max)
		if err != nil {
			return "", err
		}
		b[i] = passwordAlphabet[n.Int64()]
	}
	return string(b), nil
}

var passwordRe = regexp.MustCompile(`^[A-Za-z0-9]{24,64}$`)

func checkPassword(p string) error {
	if !passwordRe.MatchString(p) {
		return errors.New("mysql: password must be 24-64 characters from [A-Za-z0-9]")
	}
	return nil
}
