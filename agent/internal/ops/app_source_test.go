package ops

import (
	"context"
	"testing"

	"github.com/AbdoHerO/CloudOps/agent/internal/config"
	"github.com/AbdoHerO/CloudOps/agent/internal/protocol"
)

// An upload website has no repository, a Git website must name one; both are refused before
// anything is created.
func TestAppCreateSourceRules(t *testing.T) {
	d := &Deps{Config: config.Defaults()}
	for name, params := range map[string]string{
		"git without repository":     `{"slug":"shop","type":"php","php_version":"8.3","hostnames":["shop.example.com"]}`,
		"upload with a repository":   `{"slug":"shop","type":"php","php_version":"8.3","hostnames":["shop.example.com"],"source":"upload","repository":{"url":"https://github.com/a/b.git","branch":"main"}}`,
		"unknown source":             `{"slug":"shop","type":"php","php_version":"8.3","hostnames":["shop.example.com"],"source":"ftp"}`,
		"git with an invalid branch": `{"slug":"shop","type":"php","php_version":"8.3","hostnames":["shop.example.com"],"repository":{"url":"https://github.com/a/b.git","branch":"../x"}}`,
	} {
		_, perr := d.appCreate(context.Background(), Call{Params: []byte(params)})
		if perr == nil || perr.Code != protocol.CodeInvalidParams {
			t.Errorf("%s: %v, want invalid_params", name, perr)
		}
	}
}
