package mysql

import (
	"context"
	"errors"
	"fmt"
	"io"
	"time"

	"github.com/AbdoHerO/CloudOps/agent/internal/system"
)

// Dumper is mysqldump.
const Dumper = "/usr/bin/mysqldump"

// Dump writes a consistent SQL dump of one application database to w. The dump has no CREATE
// DATABASE or USE statement, so it can be imported into the database of the same name only.
// Stored routines and events are not included (an application database has no use for them).
func (a Admin) Dump(ctx context.Context, name string, w io.Writer) error {
	if err := checkName(name); err != nil {
		return err
	}
	res, err := a.Runner.Run(ctx, system.Cmd{
		Path: Dumper,
		Args: []string{"--no-defaults", "--protocol=socket", "--socket=" + Socket, "--user=" + AdminUser,
			"--single-transaction", "--quick", "--triggers", "--no-tablespaces", "--hex-blob",
			"--set-gtid-purged=OFF", "--default-character-set=utf8mb4", "--", name},
		Env:          []string{"PATH=/usr/bin:/bin", "LC_ALL=C"},
		StdoutWriter: w,
		Timeout:      25 * time.Minute,
	})
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return classify(string(res.Stderr))
	}
	return nil
}

// Recreate empties an application database by dropping and creating it again. The user's
// privileges are kept (MySQL stores database-level grants by name).
func (a Admin) Recreate(ctx context.Context, name string) error {
	if err := checkName(name); err != nil {
		return err
	}
	st, err := a.Inspect(ctx, name)
	if err != nil {
		return err
	}
	if !st.DatabaseExists {
		return ErrNotFound
	}
	_, err = a.run(ctx, fmt.Sprintf("DROP DATABASE `%[1]s`;\nCREATE DATABASE `%[1]s` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;\n", name))
	return err
}

// Import runs the SQL read from r in the application database.
func (a Admin) Import(ctx context.Context, name string, r io.Reader) error {
	if err := checkName(name); err != nil {
		return err
	}
	if r == nil {
		return errors.New("mysql: nothing to import")
	}
	res, err := a.Runner.Run(ctx, system.Cmd{
		Path: Client,
		Args: []string{"--no-defaults", "--protocol=socket", "--socket=" + Socket, "--user=" + AdminUser,
			"--batch", "--default-character-set=utf8mb4", "--database=" + name},
		Env:         []string{"PATH=/usr/bin:/bin", "LC_ALL=C"},
		StdinReader: r,
		Timeout:     25 * time.Minute,
	})
	if err != nil {
		return err
	}
	if res.ExitCode != 0 {
		return classify(string(res.Stderr))
	}
	return nil
}
