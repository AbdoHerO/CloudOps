// Package s3fake is a small path-style S3 endpoint for tests (never imported by the agent): the
// few calls the remote package makes, an access key check like R2's, and every object kept so a
// test can look at what was written and deleted.
package s3fake

import (
	"bytes"
	"crypto/md5"
	"encoding/base64"
	"encoding/hex"
	"encoding/xml"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"sort"
	"strings"
	"sync"
	"time"
)

// Object is one stored object.
type Object struct {
	Data []byte
	Meta http.Header
	Mod  time.Time
}

// Fake is the endpoint.
type Fake struct {
	mu      sync.Mutex
	KeyID   string
	Bucket  string
	objects map[string]Object
	Server  *httptest.Server
}

// New starts a fake for one bucket that accepts only keyID.
func New(bucket, keyID string) *Fake {
	f := &Fake{KeyID: keyID, Bucket: bucket, objects: map[string]Object{}}
	f.Server = httptest.NewServer(f)
	return f
}

// Close stops it.
func (f *Fake) Close() { f.Server.Close() }

// Put stores an object directly.
func (f *Fake) Put(key string, data []byte) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.objects[key] = Object{Data: data, Mod: time.Now()}
}

// Get returns a stored object.
func (f *Fake) Get(key string) (Object, bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	o, ok := f.objects[key]
	return o, ok
}

// Keys lists the stored keys, sorted.
func (f *Fake) Keys() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	out := []string{}
	for k := range f.objects {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

func (f *Fake) fail(w http.ResponseWriter, status int, code string) {
	w.Header().Set("Content-Type", "application/xml")
	w.WriteHeader(status)
	_, _ = fmt.Fprintf(w, `<?xml version="1.0" encoding="UTF-8"?><Error><Code>%s</Code><Message>provider text that must not be passed on</Message></Error>`, code)
}

func (f *Fake) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if !strings.Contains(r.Header.Get("Authorization"), "Credential="+f.KeyID+"/") {
		f.fail(w, http.StatusForbidden, "InvalidAccessKeyId")
		return
	}
	bucket, key, _ := strings.Cut(strings.TrimPrefix(r.URL.Path, "/"), "/")
	if bucket != f.Bucket {
		f.fail(w, http.StatusNotFound, "NoSuchBucket")
		return
	}
	switch {
	case key == "" && r.Method == http.MethodGet && r.URL.Query().Get("list-type") == "2":
		f.list(w, r)
	case r.Method == http.MethodPut:
		body, _ := io.ReadAll(r.Body)
		if strings.Contains(r.Header.Get("Content-Encoding"), "aws-chunked") {
			body = unchunk(body) // minio signs each chunk over plain HTTP (HTTPS sends the body as is)
		}
		if want := r.Header.Get("Content-Md5"); want != "" {
			sum := md5.Sum(body)
			if want != base64.StdEncoding.EncodeToString(sum[:]) {
				f.fail(w, http.StatusBadRequest, "BadDigest")
				return
			}
		}
		meta := http.Header{}
		for k, v := range r.Header {
			if strings.HasPrefix(strings.ToLower(k), "x-amz-meta-") {
				meta[k] = v
			}
		}
		f.objects[key] = Object{Data: body, Meta: meta, Mod: time.Now()}
		sum := md5.Sum(body)
		w.Header().Set("ETag", `"`+hex.EncodeToString(sum[:])+`"`)
		w.WriteHeader(http.StatusOK)
	case r.Method == http.MethodHead || r.Method == http.MethodGet:
		o, ok := f.objects[key]
		if !ok {
			f.fail(w, http.StatusNotFound, "NoSuchKey")
			return
		}
		sum := md5.Sum(o.Data)
		for k, v := range o.Meta {
			w.Header()[k] = v
		}
		w.Header().Set("ETag", `"`+hex.EncodeToString(sum[:])+`"`)
		w.Header().Set("Last-Modified", o.Mod.UTC().Format(http.TimeFormat))
		w.Header().Set("Content-Length", fmt.Sprint(len(o.Data)))
		w.Header().Set("Content-Type", "application/octet-stream")
		w.WriteHeader(http.StatusOK)
		if r.Method == http.MethodGet {
			_, _ = w.Write(o.Data)
		}
	case r.Method == http.MethodDelete:
		delete(f.objects, key)
		w.WriteHeader(http.StatusNoContent)
	default:
		f.fail(w, http.StatusNotImplemented, "NotImplemented")
	}
}

func (f *Fake) list(w http.ResponseWriter, r *http.Request) {
	prefix := r.URL.Query().Get("prefix")
	type content struct {
		Key          string
		LastModified string
		ETag         string
		Size         int64
		StorageClass string
	}
	var res struct {
		XMLName     xml.Name `xml:"ListBucketResult"`
		Name        string
		Prefix      string
		KeyCount    int
		MaxKeys     int
		IsTruncated bool
		Contents    []content
	}
	res.Name, res.Prefix, res.MaxKeys = f.Bucket, prefix, 1000
	keys := []string{}
	for k := range f.objects {
		if strings.HasPrefix(k, prefix) {
			keys = append(keys, k)
		}
	}
	sort.Strings(keys)
	for _, k := range keys {
		o := f.objects[k]
		res.Contents = append(res.Contents, content{Key: k, LastModified: o.Mod.UTC().Format("2006-01-02T15:04:05.000Z"), ETag: `"x"`, Size: int64(len(o.Data)), StorageClass: "STANDARD"})
	}
	res.KeyCount = len(res.Contents)
	w.Header().Set("Content-Type", "application/xml")
	_ = xml.NewEncoder(w).Encode(res)
}

// unchunk decodes an aws-chunked body: "<hex size>;chunk-signature=..." CRLF, data, CRLF, until
// a chunk of size 0.
func unchunk(b []byte) []byte {
	crlf := []byte("\r\n")
	var out []byte
	for len(b) > 0 {
		line, rest, ok := bytes.Cut(b, crlf)
		if !ok {
			break
		}
		sizeHex, _, _ := bytes.Cut(line, []byte(";"))
		var n int
		_, _ = fmt.Sscanf(string(sizeHex), "%x", &n)
		if n == 0 || len(rest) < n {
			break
		}
		out = append(out, rest[:n]...)
		b = bytes.TrimPrefix(rest[n:], crlf)
	}
	return out
}
