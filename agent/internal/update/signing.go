package update

import (
	"crypto/ed25519"
	"encoding/base64"
	"errors"
	"fmt"
	"os"
	"strconv"
	"strings"
)

// SigAsset 是 SHA256SUMS 的 Ed25519 签名（原始 64 字节，base64 编码）。
const SigAsset = "SHA256SUMS.sig"

// signingPublicKey 是发布签名公钥（Ed25519 原始 32 字节，base64）。
// 私钥只存在于发布者的 GitHub Actions 受保护环境与离线备份中。
// 轮换：先随一个正常版本把新公钥加入此列表，再用新私钥签名，
// 旧公钥在下一个版本移除。
var signingPublicKeys = []string{
	"gN3wrQ+2w/jgkHW4BCDWu3FKULLv1uHJQgt523m50HA=",
}

// signatureRequiredFrom 是第一个必须带签名的版本；更早的版本
// 没有签名文件，仍按旧方式只校验 SHA-256。
const signatureRequiredFrom = "0.2.6"

func versionAtLeast(v, min string) bool {
	parse := func(s string) [3]int {
		var out [3]int
		s = strings.SplitN(s, "-", 2)[0]
		for i, part := range strings.Split(s, ".") {
			if i > 2 {
				break
			}
			out[i], _ = strconv.Atoi(part)
		}
		return out
	}
	a, b := parse(v), parse(min)
	for i := 0; i < 3; i++ {
		if a[i] != b[i] {
			return a[i] > b[i]
		}
	}
	return true
}

// verifySumsSignature 校验 SHA256SUMS 文件的签名。
func verifySumsSignature(sumsFile, sigFile string) error {
	sums, err := os.ReadFile(sumsFile)
	if err != nil {
		return err
	}
	encoded, err := os.ReadFile(sigFile)
	if err != nil {
		return err
	}
	sig, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(encoded)))
	if err != nil || len(sig) != ed25519.SignatureSize {
		return errors.New("the release signature is malformed")
	}
	for _, encodedKey := range signingPublicKeys {
		key, err := base64.StdEncoding.DecodeString(encodedKey)
		if err == nil && len(key) == ed25519.PublicKeySize &&
			ed25519.Verify(ed25519.PublicKey(key), sums, sig) {
			return nil
		}
	}
	return fmt.Errorf("%s signature does not verify; refusing to install", SumsAsset)
}
