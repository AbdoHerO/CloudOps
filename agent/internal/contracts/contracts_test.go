package contracts

import (
	"bytes"
	"encoding/json"
	"flag"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"testing"
)

var update = flag.Bool("update", false, "refresh the embedded copy from the repository's contracts/")

// repoDir is the repository's contracts/ directory, relative to this package.
const repoDir = "../../../contracts"

// embeddedFiles are the files the agent embeds; examples/ and README.md are not needed at runtime.
func embeddedFiles(t *testing.T) []string {
	t.Helper()
	files := []string{"catalogue.json", "ownership.json"}
	schemas, err := filepath.Glob(filepath.Join(repoDir, "schemas", "*.schema.json"))
	if err != nil || len(schemas) == 0 {
		t.Fatalf("no schemas in %s: %v", repoDir, err)
	}
	for _, s := range schemas {
		files = append(files, "schemas/"+filepath.Base(s))
	}
	sort.Strings(files)
	return files
}

func TestEmbeddedCopyMatchesRepository(t *testing.T) {
	want := embeddedFiles(t)
	if *update {
		if err := os.RemoveAll("data"); err != nil {
			t.Fatal(err)
		}
		for _, f := range want {
			b, err := os.ReadFile(filepath.Join(repoDir, f))
			if err != nil {
				t.Fatal(err)
			}
			dst := filepath.Join("data", filepath.FromSlash(f))
			if err := os.MkdirAll(filepath.Dir(dst), 0o755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(dst, b, 0o644); err != nil {
				t.Fatal(err)
			}
		}
	}
	var got []string
	err := fs.WalkDir(dataFS, "data", func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if !d.IsDir() {
			got = append(got, strings.TrimPrefix(p, "data/"))
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	sort.Strings(got)
	if strings.Join(got, ",") != strings.Join(want, ",") {
		t.Fatalf("embedded files %v differ from repository files %v (run with -update)", got, want)
	}
	for _, f := range want {
		repo, err := os.ReadFile(filepath.Join(repoDir, f))
		if err != nil {
			t.Fatal(err)
		}
		emb, err := dataFS.ReadFile("data/" + f)
		if err != nil {
			t.Fatal(err)
		}
		if !bytes.Equal(repo, emb) {
			t.Errorf("%s: embedded copy differs from contracts/%s (run with -update)", f, f)
		}
	}
}

func loadRepo(t *testing.T) *Set {
	t.Helper()
	s, err := LoadFS(os.DirFS(repoDir))
	if err != nil {
		t.Fatalf("load contracts/: %v", err)
	}
	return s
}

func TestEmbeddedContractsLoad(t *testing.T) {
	if _, err := Load(); err != nil {
		t.Fatal(err)
	}
}

var opName = regexp.MustCompile(`^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*){1,3}$`)

func TestCatalogue(t *testing.T) {
	s := loadRepo(t)
	if len(s.Catalogue.Operations) == 0 {
		t.Fatal("empty catalogue")
	}
	for _, op := range s.Catalogue.Operations {
		if !opName.MatchString(op.Name) {
			t.Errorf("%s: malformed name", op.Name)
		}
		if s.NeverOffered(op.Name) {
			t.Errorf("%s: matches a never_offered pattern", op.Name)
		}
		if op.Status != StatusImplemented && op.Status != StatusPlanned {
			t.Errorf("%s: status %q", op.Name, op.Status)
		}
		if op.TimeoutSeconds < 1 || op.TimeoutSeconds > 3600 {
			t.Errorf("%s: timeout %d", op.Name, op.TimeoutSeconds)
		}
		if len(op.Roles) == 0 {
			t.Errorf("%s: no roles", op.Name)
		}
		for _, r := range op.Roles {
			if _, ok := s.Catalogue.Roles[r]; !ok {
				t.Errorf("%s: unknown role %q", op.Name, r)
			}
		}
		readOnlyName := strings.HasSuffix(op.Name, ".read") || strings.HasSuffix(op.Name, ".list") ||
			strings.HasSuffix(op.Name, ".status") || strings.HasSuffix(op.Name, ".check")
		if readOnlyName && op.Mutating {
			t.Errorf("%s: read-style name but mutating", op.Name)
		}
	}
}

func TestNeverOfferedMatching(t *testing.T) {
	s := loadRepo(t)
	for _, name := range []string{"shell.execute", "exec", "exec.run", "command.run", "run.command", "bash", "sudo",
		"docker.container.stop", "jenkins.job.create", "firewall.port.open", "apt.install", "nginx.conf.write",
		"systemd.unit.restart", "user.create", "sql.query", "file.write"} {
		if !s.NeverOffered(name) {
			t.Errorf("%s should be never_offered", name)
		}
	}
	for _, name := range []string{"app.create", "deploy.run", "system.prerequisites.read"} {
		if s.NeverOffered(name) {
			t.Errorf("%s should not be never_offered", name)
		}
	}
}

// Every <op>.params/<op>.result definition belongs to a catalogue operation, and every secret
// parameter is a real top-level parameter.
func TestSchemaDefinitionsMatchCatalogue(t *testing.T) {
	s := loadRepo(t)
	b, err := os.ReadFile(filepath.Join(repoDir, "schemas", "operations.schema.json"))
	if err != nil {
		t.Fatal(err)
	}
	var doc struct {
		Defs map[string]struct {
			Ref        string                     `json:"$ref"`
			Properties map[string]json.RawMessage `json:"properties"`
		} `json:"$defs"`
	}
	if err := json.Unmarshal(b, &doc); err != nil {
		t.Fatal(err)
	}
	for name := range doc.Defs {
		op, _, found := cut2(name)
		if !found {
			continue // helper definitions such as "empty" or "slugOnly"
		}
		if _, ok := s.Operation(op); !ok {
			t.Errorf("schema definition %q has no catalogue operation", name)
		}
	}
	for _, op := range s.Catalogue.Operations {
		def := doc.Defs[op.Name+".params"]
		props := def.Properties
		if def.Ref != "" {
			props = doc.Defs[strings.TrimPrefix(def.Ref, "#/$defs/")].Properties
		}
		for _, p := range op.SecretParams {
			if _, ok := props[p]; !ok {
				t.Errorf("%s: secret parameter %q is not a parameter", op.Name, p)
			}
		}
	}
}

func cut2(name string) (op, kind string, ok bool) {
	for _, k := range []string{".params", ".result"} {
		if strings.HasSuffix(name, k) {
			return strings.TrimSuffix(name, k), k, true
		}
	}
	return "", "", false
}

// Examples: request.valid.* must pass envelope and params; request.invalid-envelope.* must fail
// the envelope; request.invalid-params.* must pass the envelope and fail the params;
// response.valid.* must pass, response.invalid.* must fail.
func TestExamples(t *testing.T) {
	s := loadRepo(t)
	root := filepath.Join(repoDir, "examples")
	count := 0
	err := filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(p, ".json") {
			return err
		}
		count++
		dir := filepath.Base(filepath.Dir(p))
		file := filepath.Base(p)
		raw, err := os.ReadFile(p)
		if err != nil {
			return err
		}
		inst, err := DecodeInstance(raw)
		if err != nil {
			t.Errorf("%s/%s: not JSON: %v", dir, file, err)
			return nil
		}
		t.Run(dir+"/"+file, func(t *testing.T) { checkExample(t, s, dir, file, inst) })
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if count < 20 {
		t.Fatalf("only %d examples found", count)
	}
}

func checkExample(t *testing.T, s *Set, dir, file string, inst any) {
	m, _ := inst.(map[string]any)
	switch {
	case strings.HasPrefix(file, "request.valid"):
		if err := s.ValidateRequestEnvelope(inst); err != nil {
			t.Fatalf("envelope: %v", err)
		}
		if m["op"] != dir {
			t.Fatalf("op %v does not match directory %s", m["op"], dir)
		}
		if err := s.ValidateParams(dir, m["params"]); err != nil {
			t.Fatalf("params: %v", err)
		}
	case strings.HasPrefix(file, "request.invalid-envelope"):
		if err := s.ValidateRequestEnvelope(inst); err == nil {
			t.Fatal("envelope accepted, expected rejection")
		}
	case strings.HasPrefix(file, "request.invalid-params"):
		if err := s.ValidateRequestEnvelope(inst); err != nil {
			t.Fatalf("envelope: %v", err)
		}
		if err := s.ValidateParams(dir, m["params"]); err == nil {
			t.Fatal("params accepted, expected rejection")
		}
	case strings.HasPrefix(file, "response.valid"):
		if err := s.ValidateResponseEnvelope(inst); err != nil {
			t.Fatalf("response: %v", err)
		}
		if dir != "envelope" && m["ok"] == true {
			if err := s.ValidateResult(dir, m["result"]); err != nil {
				t.Fatalf("result: %v", err)
			}
		}
	case strings.HasPrefix(file, "response.invalid"):
		if err := s.ValidateResponseEnvelope(inst); err == nil {
			t.Fatal("response accepted, expected rejection")
		}
	default:
		t.Fatalf("example name must start with request.valid, request.invalid-envelope, request.invalid-params, response.valid or response.invalid")
	}
}

// A rejected value never appears in the error message.
func TestValidationErrorsCarryNoValues(t *testing.T) {
	s := loadRepo(t)
	secret := "S3cr3t-value-that-must-not-leak"
	inst, err := DecodeInstance([]byte(`{"slug":"` + secret + `","content":"x"}`))
	if err != nil {
		t.Fatal(err)
	}
	verr := s.ValidateParams("app.env.write", inst)
	if verr == nil {
		t.Fatal("expected rejection")
	}
	if strings.Contains(verr.Error(), secret) {
		t.Fatalf("error leaks the value: %v", verr)
	}
}

func TestOwnershipFile(t *testing.T) {
	s := loadRepo(t)
	o := s.Ownership
	for _, p := range o.Owned.PathPatterns {
		regexp.MustCompile(p)
	}
	for _, p := range o.Owned.Names {
		regexp.MustCompile(p)
	}
	for _, p := range append(append([]string{}, o.Owned.PathPrefixes...), o.Owned.ExactPaths...) {
		if !path.IsAbs(p) || path.Clean(p) != strings.TrimSuffix(p, "/") {
			t.Errorf("owned path %q is not clean and absolute", p)
		}
	}
	for _, owned := range o.Owned.PathPrefixes {
		for _, denied := range o.Denied.PathPrefixes {
			if strings.HasPrefix(owned, denied) {
				t.Errorf("owned prefix %q is inside denied prefix %q", owned, denied)
			}
		}
	}
	for _, e := range o.Denied.Exceptions {
		inDenied := false
		for _, d := range o.Denied.PathPrefixes {
			inDenied = inDenied || strings.HasPrefix(e, d)
		}
		if !inDenied {
			t.Errorf("exception %q is not inside a denied prefix", e)
		}
	}
}
