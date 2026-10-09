package remote

import (
	"bytes"
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"
)

// A new recovery key is proven through the bucket before the panel switches to it: the test
// object is encrypted to the new public key, read back and decrypted with the new private key.
func TestConnectionTestWithANewKeyEncryptsAndDecryptsThroughTheBucket(t *testing.T) {
	ctx := context.Background()
	f, c := setup(t)
	f.Put("unrelated/keep.txt", []byte("not ours"))
	identity, recipient, err := NewKey()
	if err != nil {
		t.Fatal(err)
	}
	res, err := TestWithKey(ctx, c, recipient, identity)
	if err != nil {
		t.Fatalf("TestWithKey: %v", err)
	}
	names := []string{}
	for _, s := range res.Steps {
		if !s.OK {
			t.Fatalf("step %s failed", s.Name)
		}
		names = append(names, s.Name)
	}
	if want := []string{"upload", "download_and_verify", "decrypt", "list", "delete"}; !equal(names, want) || res.Bytes != 64<<10 {
		t.Fatalf("steps %v, bytes %d; want %v", names, res.Bytes, want)
	}
	if got := f.Keys(); len(got) != 1 || got[0] != "unrelated/keep.txt" {
		t.Fatalf("objects after the test: %v", got)
	}

	// a private key that does not match the public one: refused as a key error, nothing left
	other, _, _ := NewKey()
	if _, err := TestWithKey(ctx, c, recipient, other); !errors.Is(err, ErrKey) {
		t.Fatalf("a mismatched key: %v, want ErrKey", err)
	}
	if got := f.Keys(); len(got) != 1 {
		t.Fatalf("a failed key test left objects: %v", got)
	}
	for _, bad := range [][2]string{{"age1notakey", identity}, {recipient, "AGE-SECRET-KEY-1NOTAKEY"}} {
		if _, err := TestWithKey(ctx, c, bad[0], bad[1]); !errors.Is(err, ErrKey) {
			t.Fatalf("TestWithKey(%q, …) = %v, want ErrKey", bad[0], err)
		}
	}
}

// After a new recovery key replaces the old one, the copies made before stay readable with the
// old key and the copies made after with the new one; each says which key it needs.
func TestCopiesMadeBeforeAndAfterANewKeyEachOpenWithTheirOwnKey(t *testing.T) {
	ctx := context.Background()
	_, c := setup(t)
	oldIdentity, oldRecipient, _ := NewKey()
	newIdentity, newRecipient, _ := NewKey()

	before := backupDir(t)
	if _, err := Upload(ctx, c, oldRecipient, before, t.TempDir()); err != nil {
		t.Fatalf("upload with the old key: %v", err)
	}
	after := backupDir(t)
	after.ID = "20261010T120000Z"
	if err := os.WriteFile(filepath.Join(after.Dir, "db.sql.gz"), []byte("rows written after the new key"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := Upload(ctx, c, newRecipient, after, t.TempDir()); err != nil {
		t.Fatalf("upload with the new key: %v", err)
	}

	list, _, err := List(ctx, c, "shop")
	if err != nil || len(list) != 2 {
		t.Fatalf("List = %+v, %v", list, err)
	}
	needs := map[string]string{}
	for _, o := range list {
		needs[o.ID] = o.Recipient
	}
	if needs[before.ID] != oldRecipient || needs[after.ID] != newRecipient {
		t.Fatalf("the listing does not say which key opens each copy: %v", needs)
	}

	for _, tc := range []struct {
		src            Source
		right, wrong   string
		rightKey, desc string
	}{
		{before, oldIdentity, newIdentity, "old", "the copy made before the new key"},
		{after, newIdentity, oldIdentity, "new", "the copy made after the new key"},
	} {
		if _, err := Verify(ctx, c, tc.wrong, "shop", tc.src.ID); !errors.Is(err, ErrKey) {
			t.Fatalf("%s opened with the other key: %v", tc.desc, err)
		}
		if _, err := Verify(ctx, c, tc.right, "shop", tc.src.ID); err != nil {
			t.Fatalf("%s does not verify with the %s key: %v", tc.desc, tc.rightKey, err)
		}
		if _, err := Fetch(ctx, c, tc.wrong, "shop", tc.src.ID, filepath.Join(t.TempDir(), "x")); !errors.Is(err, ErrKey) {
			t.Fatalf("%s fetched with the other key: %v", tc.desc, err)
		}
		dest := filepath.Join(t.TempDir(), tc.src.ID)
		if _, err := Fetch(ctx, c, tc.right, "shop", tc.src.ID, dest); err != nil {
			t.Fatalf("%s cannot be brought back with the %s key: %v", tc.desc, tc.rightKey, err)
		}
		for _, name := range Parts {
			a, _ := os.ReadFile(filepath.Join(tc.src.Dir, name))
			b, _ := os.ReadFile(filepath.Join(dest, name))
			if !bytes.Equal(a, b) {
				t.Fatalf("%s: %s differs after it was brought back", tc.desc, name)
			}
		}
	}
}

func equal(a, b []string) bool {
	if len(a) != len(b) {
		return false
	}
	for i := range a {
		if a[i] != b[i] {
			return false
		}
	}
	return true
}
