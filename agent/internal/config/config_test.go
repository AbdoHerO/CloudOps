package config

import "testing"

func TestDefaultsAreValid(t *testing.T) {
	if err := Defaults().Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestParse(t *testing.T) {
	good := `{"panel_user":"cloudops","php_versions":["8.3"]}`
	if _, err := Parse([]byte(good)); err != nil {
		t.Fatal(err)
	}
	bad := map[string]string{
		"unknown field":   `{"panel_usr":"cloudops"}`,
		"root as panel":   `{"panel_user":"root"}`,
		"relative socket": `{"socket_path":"run/agent.sock"}`,
		"dirty path":      `{"audit_log":"/var/log/cloudops/../x.log"}`,
		"bad php":         `{"php_versions":["8.3; rm -rf /"]}`,
		"no php":          `{"php_versions":[]}`,
		"huge request":    `{"max_request_bytes":99999999}`,
		"negative apps":   `{"max_applications":-1}`,
		"huge workers":    `{"max_workers":100000}`,
		"not json":        `panel_user=cloudops`,
	}
	for name, doc := range bad {
		if _, err := Parse([]byte(doc)); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}
