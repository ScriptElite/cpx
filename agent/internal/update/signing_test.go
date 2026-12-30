package update

import (
	"crypto/ed25519"
	"encoding/base64"
	"os"
	"path/filepath"
	"testing"
)

func TestVerifySumsSignature(t *testing.T) {
	pub, priv, err := ed25519.GenerateKey(nil)
	if err != nil {
		t.Fatal(err)
	}
	old := signingPublicKeys
	signingPublicKeys = []string{base64.StdEncoding.EncodeToString(pub)}
	defer func() { signingPublicKeys = old }()

	dir := t.TempDir()
	sums := filepath.Join(dir, "SHA256SUMS")
	sig := filepath.Join(dir, "SHA256SUMS.sig")
	content := []byte("abc  cpx-0.2.6-linux-amd64.tar.gz\n")
	if err := os.WriteFile(sums, content, 0o600); err != nil {
		t.Fatal(err)
	}
	encoded := base64.StdEncoding.EncodeToString(ed25519.Sign(priv, content))
	if err := os.WriteFile(sig, []byte(encoded+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := verifySumsSignature(sums, sig); err != nil {
		t.Fatalf("valid signature rejected: %v", err)
	}
	// 篡改一个字节必须被拒绝。
	if err := os.WriteFile(sums, append(content, 'x'), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := verifySumsSignature(sums, sig); err == nil {
		t.Fatal("tampered sums accepted")
	}
}

func TestVersionAtLeast(t *testing.T) {
	for v, want := range map[string]bool{
		"0.2.5": false, "0.2.6": true, "0.3.0": true,
		"1.0.0": true, "0.2.6-beta.1": true,
	} {
		if got := versionAtLeast(v, signatureRequiredFrom); got != want {
			t.Errorf("versionAtLeast(%q) = %v, want %v", v, got, want)
		}
	}
}
