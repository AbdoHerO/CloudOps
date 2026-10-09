// Package remote copies backups off the server, to Cloudflare R2 through its S3-compatible API
// (D-23). The credentials are the owner's, entered and kept in the panel (encrypted at rest);
// the panel passes them with each call as secret parameters, so the agent never stores them and
// always uses the active configuration. Nothing here logs, returns or puts them in an error.
//
// A backup is encrypted on the server before it leaves, with age (X25519): the agent needs only
// the public recipient to encrypt, and the private identity (the owner's recovery key) to read a
// backup back. Every remote backup is two objects under the configured prefix:
//
//	<prefix>backups/<slug>/<id>.tar.age   the backup directory as a tar, encrypted
//	<prefix>backups/<slug>/<id>.json      its metadata and checksums, written last
//
// A backup is complete only when its metadata exists and matches the data. Only keys of exactly
// this form (or the connection test's) are ever written or deleted: nothing else in the bucket.
package remote

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"filippo.io/age"
	"github.com/minio/minio-go/v7"
	"github.com/minio/minio-go/v7/pkg/credentials"
)

// Format is the version of the remote layout and metadata.
const Format = 1

// Parts are the only files a backup directory holds, in this order.
var Parts = []string{"manifest.json", "db.sql.gz", "shared.tar.gz", "source.tar.gz"}

// Errors. None carries a credential or a storage provider's message.
var (
	ErrConfig      = errors.New("the remote storage settings are not valid")
	ErrAuth        = errors.New("the storage refused the credentials (check the Access Key ID, the secret and the token's bucket permission)")
	ErrBucket      = errors.New("the bucket does not exist or the token does not reach it")
	ErrUnreachable = errors.New("the storage could not be reached")
	ErrAccount     = errors.New("the R2 endpoint refused the connection: check the Account ID (or the endpoint)")
	ErrIntegrity   = errors.New("the remote copy does not match its checksums")
	ErrNotFound    = errors.New("no such backup in the remote storage")
	ErrKey         = errors.New("the backup encryption key does not open this backup")
	ErrFailed      = errors.New("the remote storage request failed")
	ErrExists      = errors.New("this backup is already on the server")
)

var (
	// R2's S3 endpoints: https://<account id>.r2.cloudflarestorage.com, or a jurisdiction's.
	endpointRe = regexp.MustCompile(`^[0-9a-f]{32}\.(?:(?:eu|fedramp)\.)?r2\.cloudflarestorage\.com$`)
	bucketRe   = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$`)
	regionRe   = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,30}[a-z0-9]$`)
	prefixRe   = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,62}(/[a-z0-9][a-z0-9._-]{0,62}){0,3}/$`)
	keyIDRe    = regexp.MustCompile(`^[A-Za-z0-9]{16,128}$`)
	secretRe   = regexp.MustCompile(`^[A-Za-z0-9/+=_-]{16,128}$`)
	slugRe     = regexp.MustCompile(`^[a-z][a-z0-9-]{1,24}[a-z0-9]$`)
	idRe       = regexp.MustCompile(`^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$`)
	sha256Re   = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

// TestingAllowLoopback lets unit tests point a Config at a local fake (http://127.0.0.1:port).
// Production code never sets it: the endpoint must be Cloudflare R2's.
var TestingAllowLoopback = false

// Config is the active remote storage, as the panel holds it.
type Config struct {
	Endpoint        string `json:"endpoint"`
	Bucket          string `json:"bucket"`
	Region          string `json:"region"`
	Prefix          string `json:"prefix"`
	AccessKeyID     string `json:"access_key_id"`
	SecretAccessKey string `json:"secret_access_key"`
}

// Validate checks every field without sending anything.
func (c Config) Validate() error {
	u, err := url.Parse(c.Endpoint)
	if err != nil || u.User != nil || u.RawQuery != "" || u.Fragment != "" || (u.Path != "" && u.Path != "/") {
		return ErrConfig
	}
	host := u.Hostname()
	switch {
	case u.Scheme == "https" && u.Port() == "" && endpointRe.MatchString(host):
	case TestingAllowLoopback && u.Scheme == "http" && host == "127.0.0.1":
	default:
		return ErrConfig
	}
	if !bucketRe.MatchString(c.Bucket) || !regionRe.MatchString(c.Region) || !prefixRe.MatchString(c.Prefix) ||
		strings.Contains(c.Prefix, "..") || !keyIDRe.MatchString(c.AccessKeyID) || !secretRe.MatchString(c.SecretAccessKey) {
		return ErrConfig
	}
	return nil
}

func (c Config) client() (*minio.Client, error) {
	if err := c.Validate(); err != nil {
		return nil, err
	}
	u, _ := url.Parse(c.Endpoint)
	transport := &http.Transport{
		Proxy: nil, TLSHandshakeTimeout: 15 * time.Second, ResponseHeaderTimeout: 60 * time.Second,
		IdleConnTimeout: 60 * time.Second, MaxIdleConnsPerHost: 4,
	}
	cl, err := minio.New(u.Host, &minio.Options{
		Creds: credentials.NewStaticV4(c.AccessKeyID, c.SecretAccessKey, ""), Secure: u.Scheme == "https",
		Region: c.Region, BucketLookup: minio.BucketLookupPath, Transport: transport, MaxRetries: 5,
	})
	if err != nil {
		return nil, ErrConfig
	}
	return cl, nil
}

// Key names.
func (c Config) dataKey(slug, id string) string {
	return c.Prefix + "backups/" + slug + "/" + id + ".tar.age"
}
func (c Config) metaKey(slug, id string) string {
	return c.Prefix + "backups/" + slug + "/" + id + ".json"
}
func (c Config) testPrefix() string { return c.Prefix + ".connection-test/" }

// classify turns a storage error into one of the package errors; the provider's text is dropped.
func classify(err error) error {
	if err == nil {
		return nil
	}
	if errors.Is(err, ErrIntegrity) || errors.Is(err, ErrKey) || errors.Is(err, ErrNotFound) || errors.Is(err, ErrConfig) {
		return err
	}
	resp := minio.ToErrorResponse(err)
	switch resp.Code {
	case "AccessDenied", "InvalidAccessKeyId", "SignatureDoesNotMatch", "Unauthorized", "InvalidToken", "ExpiredToken":
		return ErrAuth
	case "NoSuchBucket", "InvalidBucketName":
		return ErrBucket
	case "NoSuchKey", "NotFound":
		return ErrNotFound
	}
	switch resp.StatusCode {
	case http.StatusUnauthorized, http.StatusForbidden:
		return ErrAuth
	case http.StatusNotFound:
		return ErrNotFound
	}
	if resp.StatusCode == 0 {
		// Cloudflare refuses the TLS handshake for an account id it does not know (Go reports
		// a received alert as a "remote error"; QUIC as a tls.AlertError).
		var op *net.OpError
		var alert tls.AlertError
		if (errors.As(err, &op) && op.Op == "remote error") || errors.As(err, &alert) {
			return ErrAccount
		}
		return ErrUnreachable
	}
	return ErrFailed
}

// Step is one stage of a connection test.
type Step struct {
	Name       string `json:"name"`
	OK         bool   `json:"ok"`
	DurationMS int64  `json:"duration_ms"`
}

// TestResult is what a connection test did.
type TestResult struct {
	Steps      []Step `json:"steps"`
	Bytes      int64  `json:"bytes"`
	DurationMS int64  `json:"duration_ms"`
}

// Test proves the configuration with real, scoped requests: it writes a random test object under
// the prefix's connection-test folder, reads it back and compares its SHA-256, finds it in a
// listing, deletes it and checks it is gone. Nothing else in the bucket is touched.
func Test(ctx context.Context, c Config) (TestResult, error) {
	return test(ctx, c, nil, nil)
}

// TestWithKey is Test with a backup encryption key as well (a new recovery key, before it
// replaces the current one): the test object is encrypted to recipient before it is written, and
// once read back it is decrypted with identity and compared with what was encrypted.
func TestWithKey(ctx context.Context, c Config, recipient, identity string) (TestResult, error) {
	rcpt, err := age.ParseX25519Recipient(recipient)
	if err != nil {
		return TestResult{}, ErrKey
	}
	ident, err := age.ParseX25519Identity(strings.TrimSpace(identity))
	if err != nil {
		return TestResult{}, ErrKey
	}
	return test(ctx, c, rcpt, ident)
}

func test(ctx context.Context, c Config, rcpt *age.X25519Recipient, ident *age.X25519Identity) (TestResult, error) {
	cl, err := c.client()
	if err != nil {
		return TestResult{}, err
	}
	start := time.Now()
	res := TestResult{Steps: []Step{}}
	step := func(name string, f func() error) error {
		t := time.Now()
		err := f()
		res.Steps = append(res.Steps, Step{Name: name, OK: err == nil, DurationMS: time.Since(t).Milliseconds()})
		return err
	}
	plain := make([]byte, 64<<10)
	_, _ = rand.Read(plain)
	body := plain
	if rcpt != nil {
		var enc bytes.Buffer
		w, err := age.Encrypt(&enc, rcpt)
		if err != nil {
			return res, ErrKey
		}
		if _, err := w.Write(plain); err != nil || w.Close() != nil {
			return res, ErrFailed
		}
		body = enc.Bytes()
	}
	sum := sha256.Sum256(body)
	key := fmt.Sprintf("%s%d-%s.bin", c.testPrefix(), time.Now().Unix(), hex.EncodeToString(sum[:4]))
	res.Bytes = int64(len(plain))
	written := false
	defer func() { // never leave the test object behind
		if written {
			_ = cl.RemoveObject(context.WithoutCancel(ctx), c.Bucket, key, minio.RemoveObjectOptions{})
		}
	}()
	if err := step("upload", func() error {
		_, err := cl.PutObject(ctx, c.Bucket, key, bytes.NewReader(body), int64(len(body)),
			minio.PutObjectOptions{ContentType: "application/octet-stream", SendContentMd5: true})
		return err
	}); err != nil {
		return res, classify(err)
	}
	written = true
	var got bytes.Buffer
	if err := step("download_and_verify", func() error {
		obj, err := cl.GetObject(ctx, c.Bucket, key, minio.GetObjectOptions{})
		if err != nil {
			return err
		}
		defer func() { _ = obj.Close() }()
		h := sha256.New()
		if _, err := io.Copy(io.MultiWriter(h, &got), io.LimitReader(obj, int64(len(body))+1)); err != nil {
			return err
		}
		if !bytes.Equal(h.Sum(nil), sum[:]) {
			return ErrIntegrity
		}
		return nil
	}); err != nil {
		return res, classify(err)
	}
	if ident != nil {
		if err := step("decrypt", func() error {
			dec, err := age.Decrypt(&got, ident)
			if err != nil {
				return ErrKey
			}
			h := sha256.New()
			if _, err := io.Copy(h, io.LimitReader(dec, int64(len(plain))+1)); err != nil {
				return ErrKey
			}
			want := sha256.Sum256(plain)
			if !bytes.Equal(h.Sum(nil), want[:]) {
				return ErrIntegrity
			}
			return nil
		}); err != nil {
			return res, classify(err)
		}
	}
	if err := step("list", func() error {
		for o := range cl.ListObjects(ctx, c.Bucket, minio.ListObjectsOptions{Prefix: c.testPrefix(), Recursive: true, MaxKeys: 100}) {
			if o.Err != nil {
				return o.Err
			}
			if o.Key == key {
				return nil
			}
		}
		return ErrIntegrity
	}); err != nil {
		return res, classify(err)
	}
	if err := step("delete", func() error {
		if err := cl.RemoveObject(ctx, c.Bucket, key, minio.RemoveObjectOptions{}); err != nil {
			return err
		}
		written = false
		if _, err := cl.StatObject(ctx, c.Bucket, key, minio.StatObjectOptions{}); classify(err) != ErrNotFound {
			return ErrIntegrity // still there
		}
		return nil
	}); err != nil {
		return res, classify(err)
	}
	res.DurationMS = time.Since(start).Milliseconds()
	return res, nil
}

// PartInfo is one file of a backup, as recorded in the metadata.
type PartInfo struct {
	File   string `json:"file"`
	Size   int64  `json:"size"`
	SHA256 string `json:"sha256"`
}

// Meta describes one remote backup.
type Meta struct {
	Format       int        `json:"format"`
	Slug         string     `json:"slug"`
	ID           string     `json:"id"`
	CreatedAt    string     `json:"created_at"`
	UploadedAt   string     `json:"uploaded_at"`
	SizeBytes    int64      `json:"size_bytes"`   // the encrypted object
	SHA256       string     `json:"sha256"`       // of the encrypted object
	PlainBytes   int64      `json:"plain_bytes"`  // the tar before encryption
	PlainSHA256  string     `json:"plain_sha256"` // of the tar before encryption
	Recipient    string     `json:"recipient"`    // the public key it is encrypted to
	Database     bool       `json:"database"`
	Files        bool       `json:"files"`
	Label        string     `json:"label,omitempty"`
	AgentVersion string     `json:"agent_version"`
	Parts        []PartInfo `json:"parts"`
}

// Object is a remote backup as the contracts describe it.
type Object struct {
	Slug       string `json:"slug"`
	ID         string `json:"id"`
	CreatedAt  string `json:"created_at"`
	UploadedAt string `json:"uploaded_at"`
	SizeBytes  int64  `json:"size_bytes"`
	SHA256     string `json:"sha256"`
	Database   bool   `json:"database"`
	Files      bool   `json:"files"`
	Label      string `json:"label,omitempty"`
	Complete   bool   `json:"complete"`
	Key        string `json:"key"`
	Recipient  string `json:"recipient"` // the public key it is encrypted to: which recovery key opens it
}

func (m Meta) object(key string, complete bool) Object {
	return Object{Slug: m.Slug, ID: m.ID, CreatedAt: m.CreatedAt, UploadedAt: m.UploadedAt, SizeBytes: m.SizeBytes, SHA256: m.SHA256,
		Database: m.Database, Files: m.Files, Label: m.Label, Complete: complete, Key: key, Recipient: m.Recipient}
}

// Source is a finished local backup to upload.
type Source struct {
	Slug, ID, Dir, CreatedAt, Label, AgentVersion string
	Database, Files                               bool
}

type hashWriter struct {
	w io.Writer
	h interface {
		io.Writer
		Sum([]byte) []byte
	}
	n int64
}

func (hw *hashWriter) Write(p []byte) (int, error) {
	n, err := hw.w.Write(p)
	_, _ = hw.h.Write(p[:n])
	hw.n += int64(n)
	return n, err
}

// Upload encrypts the backup directory to recipient and copies it to the storage: the data
// first, checked by its size, then the metadata. tmpDir holds the encrypted file meanwhile
// (root-only); it is removed afterwards.
func Upload(ctx context.Context, c Config, recipient string, src Source, tmpDir string) (Object, error) {
	if !slugRe.MatchString(src.Slug) || !idRe.MatchString(src.ID) {
		return Object{}, ErrConfig
	}
	rcpt, err := age.ParseX25519Recipient(recipient)
	if err != nil {
		return Object{}, ErrKey
	}
	cl, err := c.client()
	if err != nil {
		return Object{}, err
	}
	tmp, err := os.CreateTemp(tmpDir, ".remote-"+src.ID+"-*.tar.age")
	if err != nil {
		return Object{}, err
	}
	defer func() { _ = tmp.Close(); _ = os.Remove(tmp.Name()) }()
	if err := tmp.Chmod(0o600); err != nil {
		return Object{}, err
	}
	cipher := &hashWriter{w: tmp, h: sha256.New()}
	enc, err := age.Encrypt(cipher, rcpt)
	if err != nil {
		return Object{}, err
	}
	plain := &hashWriter{w: enc, h: sha256.New()}
	tw := tar.NewWriter(plain)
	parts := []PartInfo{}
	for _, name := range Parts {
		path := filepath.Join(src.Dir, name)
		fi, err := os.Lstat(path)
		if errors.Is(err, os.ErrNotExist) && name != "manifest.json" {
			continue
		}
		if err != nil || !fi.Mode().IsRegular() {
			return Object{}, fmt.Errorf("remote: %s is not a regular file of the backup", name)
		}
		f, err := os.Open(path)
		if err != nil {
			return Object{}, err
		}
		h := sha256.New()
		if err := tw.WriteHeader(&tar.Header{Name: name, Mode: 0o600, Size: fi.Size(), ModTime: fi.ModTime().UTC(), Typeflag: tar.TypeReg, Format: tar.FormatPAX}); err != nil {
			_ = f.Close()
			return Object{}, err
		}
		n, err := io.Copy(io.MultiWriter(tw, h), f)
		_ = f.Close()
		if err != nil || n != fi.Size() {
			return Object{}, fmt.Errorf("remote: %s changed while it was read", name)
		}
		parts = append(parts, PartInfo{File: name, Size: n, SHA256: hex.EncodeToString(h.Sum(nil))})
	}
	if err := tw.Close(); err != nil {
		return Object{}, err
	}
	if err := enc.Close(); err != nil {
		return Object{}, err
	}
	if err := tmp.Sync(); err != nil {
		return Object{}, err
	}
	meta := Meta{Format: Format, Slug: src.Slug, ID: src.ID, CreatedAt: src.CreatedAt, SizeBytes: cipher.n,
		SHA256: hex.EncodeToString(cipher.h.Sum(nil)), PlainBytes: plain.n, PlainSHA256: hex.EncodeToString(plain.h.Sum(nil)),
		Recipient: recipient, Database: src.Database, Files: src.Files, Label: src.Label, AgentVersion: src.AgentVersion, Parts: parts}

	if _, err := tmp.Seek(0, io.SeekStart); err != nil {
		return Object{}, err
	}
	if _, err := cl.PutObject(ctx, c.Bucket, c.dataKey(src.Slug, src.ID), tmp, meta.SizeBytes, minio.PutObjectOptions{
		ContentType: "application/octet-stream", SendContentMd5: true, PartSize: 64 << 20,
		UserMetadata: map[string]string{"cloudops-format": fmt.Sprint(Format), "cloudops-sha256": meta.SHA256},
	}); err != nil {
		return Object{}, classify(err)
	}
	st, err := cl.StatObject(ctx, c.Bucket, c.dataKey(src.Slug, src.ID), minio.StatObjectOptions{})
	if err != nil {
		return Object{}, classify(err)
	}
	if st.Size != meta.SizeBytes {
		_ = cl.RemoveObject(ctx, c.Bucket, c.dataKey(src.Slug, src.ID), minio.RemoveObjectOptions{})
		return Object{}, ErrIntegrity // an incomplete copy is never recorded
	}
	meta.UploadedAt = time.Now().UTC().Format(time.RFC3339)
	b, _ := json.MarshalIndent(meta, "", "  ")
	if _, err := cl.PutObject(ctx, c.Bucket, c.metaKey(src.Slug, src.ID), bytes.NewReader(b), int64(len(b)),
		minio.PutObjectOptions{ContentType: "application/json", SendContentMd5: true}); err != nil {
		return Object{}, classify(err)
	}
	return meta.object(c.dataKey(src.Slug, src.ID), true), nil
}

// Usage is what lies under the prefix.
type Usage struct {
	Objects int64 `json:"objects"`
	Bytes   int64 `json:"bytes"`
}

// MaxListed bounds one listing.
const MaxListed = 5000

// List returns the remote backups (of one website, or all) and what the prefix holds. A data
// object without its metadata is reported incomplete; metadata that does not parse is skipped.
func List(ctx context.Context, c Config, slug string) ([]Object, Usage, error) {
	if slug != "" && !slugRe.MatchString(slug) {
		return nil, Usage{}, ErrConfig
	}
	cl, err := c.client()
	if err != nil {
		return nil, Usage{}, err
	}
	usage := Usage{}
	data := map[string]int64{}
	metas := []string{}
	n := 0
	for o := range cl.ListObjects(ctx, c.Bucket, minio.ListObjectsOptions{Prefix: c.Prefix, Recursive: true}) {
		if o.Err != nil {
			return nil, Usage{}, classify(o.Err)
		}
		if n++; n > MaxListed {
			break
		}
		usage.Objects++
		usage.Bytes += o.Size
		s, id, kind, ok := c.parseKey(o.Key)
		if !ok || (slug != "" && s != slug) {
			continue
		}
		if kind == "data" {
			data[s+"/"+id] = o.Size
		} else {
			metas = append(metas, s+"/"+id)
		}
	}
	out := []Object{}
	seen := map[string]bool{}
	for _, k := range metas {
		s, id, _ := strings.Cut(k, "/")
		m, err := readMeta(ctx, cl, c, s, id)
		if err != nil {
			continue
		}
		size, ok := data[k]
		out = append(out, m.object(c.dataKey(s, id), ok && size == m.SizeBytes))
		seen[k] = true
	}
	for k, size := range data {
		if seen[k] {
			continue
		}
		s, id, _ := strings.Cut(k, "/")
		out = append(out, Object{Slug: s, ID: id, SizeBytes: size, Complete: false, Key: c.dataKey(s, id)})
	}
	slices.SortFunc(out, func(a, b Object) int {
		if c := strings.Compare(a.Slug, b.Slug); c != 0 {
			return c
		}
		return strings.Compare(b.ID, a.ID) // newest first
	})
	return out, usage, nil
}

// parseKey recognises the two object names of a backup under the prefix.
func (c Config) parseKey(key string) (slug, id, kind string, ok bool) {
	rest, found := strings.CutPrefix(key, c.Prefix+"backups/")
	if !found {
		return "", "", "", false
	}
	s, file, found := strings.Cut(rest, "/")
	if !found || !slugRe.MatchString(s) {
		return "", "", "", false
	}
	if id, ok := strings.CutSuffix(file, ".tar.age"); ok && idRe.MatchString(id) {
		return s, id, "data", true
	}
	if id, ok := strings.CutSuffix(file, ".json"); ok && idRe.MatchString(id) {
		return s, id, "meta", true
	}
	return "", "", "", false
}

func readMeta(ctx context.Context, cl *minio.Client, c Config, slug, id string) (Meta, error) {
	obj, err := cl.GetObject(ctx, c.Bucket, c.metaKey(slug, id), minio.GetObjectOptions{})
	if err != nil {
		return Meta{}, classify(err)
	}
	defer func() { _ = obj.Close() }()
	b, err := io.ReadAll(io.LimitReader(obj, 1<<20))
	if err != nil {
		return Meta{}, classify(err)
	}
	var m Meta
	if json.Unmarshal(b, &m) != nil || m.Format != Format || m.Slug != slug || m.ID != id || !sha256Re.MatchString(m.SHA256) {
		return Meta{}, ErrIntegrity
	}
	for _, p := range m.Parts {
		if !slices.Contains(Parts, p.File) || !sha256Re.MatchString(p.SHA256) {
			return Meta{}, ErrIntegrity
		}
	}
	return m, nil
}

// open streams a remote backup's parts, decrypted and checked: each part's SHA-256 against the
// metadata, and the encrypted object's SHA-256 as a whole. sink receives every part.
func open(ctx context.Context, c Config, identity, slug, id string, sink func(name string, size int64, r io.Reader) error) (Meta, error) {
	if !slugRe.MatchString(slug) || !idRe.MatchString(id) {
		return Meta{}, ErrConfig
	}
	ident, err := age.ParseX25519Identity(identity)
	if err != nil {
		return Meta{}, ErrKey
	}
	cl, err := c.client()
	if err != nil {
		return Meta{}, err
	}
	m, err := readMeta(ctx, cl, c, slug, id)
	if err != nil {
		return Meta{}, err
	}
	obj, err := cl.GetObject(ctx, c.Bucket, c.dataKey(slug, id), minio.GetObjectOptions{})
	if err != nil {
		return Meta{}, classify(err)
	}
	defer func() { _ = obj.Close() }()
	cipher := sha256.New()
	counted := &countReader{r: io.TeeReader(io.LimitReader(obj, m.SizeBytes+1), cipher)}
	dec, err := age.Decrypt(counted, ident)
	if err != nil {
		if classify(err) == ErrNotFound {
			return Meta{}, ErrNotFound
		}
		return Meta{}, ErrKey
	}
	want := map[string]PartInfo{}
	for _, p := range m.Parts {
		want[p.File] = p
	}
	got := map[string]bool{}
	tr := tar.NewReader(dec)
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return Meta{}, ErrIntegrity
		}
		p, ok := want[hdr.Name]
		if !ok || got[hdr.Name] || hdr.Typeflag != tar.TypeReg || hdr.Size != p.Size {
			return Meta{}, ErrIntegrity
		}
		got[hdr.Name] = true
		h := sha256.New()
		if err := sink(hdr.Name, hdr.Size, io.TeeReader(io.LimitReader(tr, hdr.Size), h)); err != nil {
			return Meta{}, err
		}
		if hex.EncodeToString(h.Sum(nil)) != p.SHA256 {
			return Meta{}, ErrIntegrity
		}
	}
	if len(got) != len(want) {
		return Meta{}, ErrIntegrity
	}
	if _, err := io.Copy(io.Discard, dec); err != nil {
		return Meta{}, ErrIntegrity
	}
	if _, err := io.Copy(io.Discard, counted); err != nil {
		return Meta{}, classify(err)
	}
	if counted.n != m.SizeBytes || hex.EncodeToString(cipher.Sum(nil)) != m.SHA256 {
		return Meta{}, ErrIntegrity
	}
	return m, nil
}

type countReader struct {
	r io.Reader
	n int64
}

func (c *countReader) Read(p []byte) (int, error) {
	n, err := c.r.Read(p)
	c.n += int64(n)
	return n, err
}

// Verify downloads a remote backup, decrypts it and checks every checksum, without writing
// anything: the restore test that never touches production data.
func Verify(ctx context.Context, c Config, identity, slug, id string) (Object, error) {
	m, err := open(ctx, c, identity, slug, id, func(_ string, _ int64, r io.Reader) error {
		_, err := io.Copy(io.Discard, r)
		return err
	})
	if err != nil {
		return Object{}, err
	}
	return m.object(c.dataKey(slug, id), true), nil
}

// Fetch downloads and checks a remote backup into dir (which must not exist yet; created 0700),
// one file per part (0600). On any failure dir is removed.
func Fetch(ctx context.Context, c Config, identity, slug, id, dir string) (Object, error) {
	if _, err := os.Lstat(dir); err == nil {
		return Object{}, ErrExists
	}
	if err := os.Mkdir(dir, 0o700); err != nil {
		return Object{}, err
	}
	ok := false
	defer func() {
		if !ok {
			_ = os.RemoveAll(dir)
		}
	}()
	m, err := open(ctx, c, identity, slug, id, func(name string, _ int64, r io.Reader) error {
		f, err := os.OpenFile(filepath.Join(dir, name), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if err != nil {
			return err
		}
		if _, err := io.Copy(f, r); err != nil {
			_ = f.Close()
			return err
		}
		return f.Close()
	})
	if err != nil {
		return Object{}, err
	}
	ok = true
	return m.object(c.dataKey(slug, id), true), nil
}

// Delete removes one remote backup: exactly its data and metadata objects.
func Delete(ctx context.Context, c Config, slug, id string) error {
	if !slugRe.MatchString(slug) || !idRe.MatchString(id) {
		return ErrConfig
	}
	cl, err := c.client()
	if err != nil {
		return err
	}
	// The metadata first: from then on the backup no longer counts as complete.
	for _, key := range []string{c.metaKey(slug, id), c.dataKey(slug, id)} {
		if err := cl.RemoveObject(ctx, c.Bucket, key, minio.RemoveObjectOptions{}); err != nil {
			return classify(err)
		}
	}
	return nil
}

// NewKey makes a new backup encryption key (an age X25519 identity) and its public recipient.
func NewKey() (identity, recipient string, err error) {
	id, err := age.GenerateX25519Identity()
	if err != nil {
		return "", "", err
	}
	return id.String(), id.Recipient().String(), nil
}

// RecipientOf checks an identity (a recovery key typed back) and returns its recipient.
func RecipientOf(identity string) (string, error) {
	id, err := age.ParseX25519Identity(strings.TrimSpace(identity))
	if err != nil {
		return "", ErrKey
	}
	return id.Recipient().String(), nil
}
