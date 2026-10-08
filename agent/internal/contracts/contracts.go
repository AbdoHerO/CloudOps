// Package contracts embeds the repository's contracts/ directory and validates requests,
// parameters and results against it.
//
// contracts/ at the repository root is the single source of truth. data/ is an exact copy,
// enforced by TestEmbeddedCopyMatchesRepository; refresh it with
//
//	go test ./internal/contracts -run TestEmbeddedCopyMatchesRepository -update
package contracts

import (
	"bytes"
	"embed"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"path"
	"sort"
	"strings"

	"github.com/santhosh-tekuri/jsonschema/v6"
)

//go:embed data
var dataFS embed.FS

// BaseURL is the $id prefix shared by every schema file.
const BaseURL = "https://contracts.cloudops.internal/v1/"

// Status values of a catalogue entry.
const (
	StatusImplemented = "implemented"
	StatusPlanned     = "planned"
)

// Operation is one catalogue entry.
type Operation struct {
	Name           string   `json:"name"`
	Summary        string   `json:"summary"`
	Phase          int      `json:"phase"`
	Status         string   `json:"status"`
	Mutating       bool     `json:"mutating"`
	Roles          []string `json:"roles"`
	TimeoutSeconds int      `json:"timeout_seconds"`
	SecretParams   []string `json:"secret_params"`
	Idempotency    string   `json:"idempotency"`
}

// HasRole reports whether role may call the operation.
func (o Operation) HasRole(role string) bool {
	for _, r := range o.Roles {
		if r == role {
			return true
		}
	}
	return false
}

// Catalogue is catalogue.json.
type Catalogue struct {
	Version      int               `json:"version"`
	Description  string            `json:"description"`
	Roles        map[string]string `json:"roles"`
	NeverOffered []string          `json:"never_offered"`
	Operations   []Operation       `json:"operations"`
}

// Ownership is ownership.json.
type Ownership struct {
	Version int    `json:"version"`
	Rule    string `json:"rule"`
	Owned   struct {
		PathPrefixes []string          `json:"path_prefixes"`
		ExactPaths   []string          `json:"exact_paths"`
		PathPatterns []string          `json:"path_patterns"`
		Names        map[string]string `json:"names"`
	} `json:"owned"`
	Denied struct {
		PathPrefixes      []string                   `json:"path_prefixes"`
		Exceptions        []string                   `json:"exceptions"`
		CloudForgeMarkers map[string]json.RawMessage `json:"cloudforge_markers"`
	} `json:"denied"`
}

// Set is a loaded, compiled set of contracts.
type Set struct {
	Catalogue Catalogue
	Ownership Ownership

	ops      map[string]Operation
	request  *jsonschema.Schema
	response *jsonschema.Schema
	params   map[string]*jsonschema.Schema
	results  map[string]*jsonschema.Schema
}

// Load returns the embedded contracts.
func Load() (*Set, error) {
	sub, err := fs.Sub(dataFS, "data")
	if err != nil {
		return nil, err
	}
	return LoadFS(sub)
}

// LoadFS loads contracts from a directory laid out like contracts/.
func LoadFS(fsys fs.FS) (*Set, error) {
	s := &Set{
		ops:     map[string]Operation{},
		params:  map[string]*jsonschema.Schema{},
		results: map[string]*jsonschema.Schema{},
	}
	if err := decodeStrict(fsys, "catalogue.json", &s.Catalogue); err != nil {
		return nil, err
	}
	if err := decodeStrict(fsys, "ownership.json", &s.Ownership); err != nil {
		return nil, err
	}

	c := jsonschema.NewCompiler()
	c.DefaultDraft(jsonschema.Draft2020)
	c.AssertFormat()
	names, err := fs.Glob(fsys, "schemas/*.schema.json")
	if err != nil {
		return nil, err
	}
	if len(names) == 0 {
		return nil, errors.New("contracts: no schema files")
	}
	for _, name := range names {
		b, err := fs.ReadFile(fsys, name)
		if err != nil {
			return nil, err
		}
		doc, err := jsonschema.UnmarshalJSON(bytes.NewReader(b))
		if err != nil {
			return nil, fmt.Errorf("contracts: %s: %w", name, err)
		}
		if err := c.AddResource(BaseURL+path.Base(name), doc); err != nil {
			return nil, fmt.Errorf("contracts: %s: %w", name, err)
		}
	}
	if s.request, err = c.Compile(BaseURL + "envelope.schema.json#/$defs/request"); err != nil {
		return nil, fmt.Errorf("contracts: request envelope: %w", err)
	}
	if s.response, err = c.Compile(BaseURL + "envelope.schema.json#/$defs/response"); err != nil {
		return nil, fmt.Errorf("contracts: response envelope: %w", err)
	}
	for _, op := range s.Catalogue.Operations {
		if _, dup := s.ops[op.Name]; dup {
			return nil, fmt.Errorf("contracts: duplicate operation %q", op.Name)
		}
		s.ops[op.Name] = op
		if s.params[op.Name], err = c.Compile(BaseURL + "operations.schema.json#/$defs/" + op.Name + ".params"); err != nil {
			return nil, fmt.Errorf("contracts: %s.params: %w", op.Name, err)
		}
		if s.results[op.Name], err = c.Compile(BaseURL + "operations.schema.json#/$defs/" + op.Name + ".result"); err != nil {
			return nil, fmt.Errorf("contracts: %s.result: %w", op.Name, err)
		}
	}
	return s, nil
}

func decodeStrict(fsys fs.FS, name string, v any) error {
	b, err := fs.ReadFile(fsys, name)
	if err != nil {
		return err
	}
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return fmt.Errorf("contracts: %s: %w", name, err)
	}
	return nil
}

// Operation returns the catalogue entry for name.
func (s *Set) Operation(name string) (Operation, bool) {
	op, ok := s.ops[name]
	return op, ok
}

// Operations returns every catalogue entry, sorted by name.
func (s *Set) Operations() []Operation {
	out := make([]Operation, 0, len(s.ops))
	for _, op := range s.ops {
		out = append(out, op)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out
}

// NeverOffered reports whether name matches a never_offered pattern ("x.*" matches x and x.anything).
func (s *Set) NeverOffered(name string) bool {
	for _, p := range s.Catalogue.NeverOffered {
		if prefix, ok := strings.CutSuffix(p, ".*"); ok {
			if name == prefix || strings.HasPrefix(name, prefix+".") {
				return true
			}
		} else if name == p {
			return true
		}
	}
	return false
}

// DecodeInstance parses JSON the way the validator expects (numbers as json.Number).
func DecodeInstance(raw []byte) (any, error) {
	return jsonschema.UnmarshalJSON(bytes.NewReader(raw))
}

// ValidateRequestEnvelope validates a decoded request.
func (s *Set) ValidateRequestEnvelope(inst any) error { return summarize(s.request.Validate(inst)) }

// ValidateResponseEnvelope validates a decoded response.
func (s *Set) ValidateResponseEnvelope(inst any) error { return summarize(s.response.Validate(inst)) }

// ValidateParams validates decoded parameters of op.
func (s *Set) ValidateParams(op string, inst any) error {
	sch, ok := s.params[op]
	if !ok {
		return fmt.Errorf("no schema for %s", op)
	}
	return summarize(sch.Validate(inst))
}

// ValidateResult validates a decoded result of op.
func (s *Set) ValidateResult(op string, inst any) error {
	sch, ok := s.results[op]
	if !ok {
		return fmt.Errorf("no schema for %s", op)
	}
	return summarize(sch.Validate(inst))
}

// summarize turns a schema validation error into a short message that names locations and
// keywords only. Instance values are never included, so a rejected secret is never echoed.
func summarize(err error) error {
	if err == nil {
		return nil
	}
	var ve *jsonschema.ValidationError
	if !errors.As(err, &ve) {
		return errors.New("validation failed")
	}
	var parts []string
	seen := map[string]bool{}
	var walk func(e *jsonschema.ValidationError)
	walk = func(e *jsonschema.ValidationError) {
		if len(e.Causes) == 0 {
			loc := "/" + strings.Join(e.InstanceLocation, "/")
			kw := e.ErrorKind.KeywordPath()
			keyword := "schema"
			if len(kw) > 0 {
				keyword = kw[len(kw)-1]
			}
			item := loc + " (" + keyword + ")"
			if !seen[item] {
				seen[item] = true
				parts = append(parts, item)
			}
			return
		}
		for _, c := range e.Causes {
			walk(c)
		}
	}
	walk(ve)
	sort.Strings(parts)
	if len(parts) > 8 {
		parts = append(parts[:8], "…")
	}
	return &Error{Fields: parts}
}

// Error is a value-free validation error.
type Error struct {
	Fields []string
}

func (e *Error) Error() string { return "invalid at " + strings.Join(e.Fields, ", ") }
