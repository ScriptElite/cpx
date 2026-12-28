package mail

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// mail.setup 可在 https://<hostname>/ 提供的网页邮箱应用。
const (
	Roundcube  = "roundcube"
	SnappyMail = "snappymail"
)

// SnappyMailRelease 是 Cpx 安装的 SnappyMail 版本。Ubuntu 没有对应的
// 软件包，因此 agent 从 GitHub 下载该版本并用这里的校验和进行校验；
// 更新的版本会随 Cpx 更新一并提供。
var SnappyMailRelease = struct{ Version, SHA256 string }{
	Version: "2.38.2",
	SHA256:  "71f1d8a9065cc9cf7ddd064f5c47cc7b255cb70e6a56713647fc73d4b79e33ec",
}

const (
	snappyMailURL = "https://github.com/the-djmaze/snappymail/releases/download/v%[1]s/snappymail-%[1]s.tar.gz"
	// snappyMailDir 把每个已安装版本放在各自独立的目录中，属主为 root。
	snappyMailDir = "/opt/cpx/snappymail"
	// snappyMailData 是 SnappyMail 的数据目录：每个邮箱的设置、联系人和
	// 缓存。
	snappyMailData    = webmailDir + "/snappymail"
	snappyMailPrivate = snappyMailData + "/_data_/_default_"
	snappyMailSSO     = webmailDir + "/snappymail-sso.php"
)

var snappyVersionRe = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+$`)

func snappyMailRoot(version string) string { return snappyMailDir + "/" + version }

// webmailApp 是已存储配置所提供服务的应用。
func (s *server) webmailApp() string {
	if s.WebmailApp == "" {
		return Roundcube
	}
	return s.WebmailApp
}

// ensureSnappyMail 在缺少 SnappyMailRelease 时安装它。与软件包一样，
// 已下载的版本在失败时也会保留。
func (m *Manager) ensureSnappyMail(ctx context.Context) (string, error) {
	version := SnappyMailRelease.Version
	root := snappyMailRoot(version)
	if m.exists(root + "/snappymail/v/" + version + "/include.php") {
		return version, nil
	}
	if err := os.MkdirAll(m.h.Path(snappyMailDir), 0o755); err != nil {
		return "", err
	}
	dir := m.h.Path(root)
	tmp := dir + ".cpx-new"
	_ = os.RemoveAll(tmp)
	if err := m.fetchSnappyMail(ctx, version, tmp); err != nil {
		_ = os.RemoveAll(tmp)
		return "", err
	}
	if !m.existsIn(tmp, "snappymail/v/"+version+"/include.php") {
		_ = os.RemoveAll(tmp)
		return "", fmt.Errorf("SnappyMail %s: snappymail/v/%s/include.php is not in the release", version, version)
	}
	_ = os.RemoveAll(dir)
	if err := os.Rename(tmp, dir); err != nil {
		return "", err
	}
	return version, nil
}

// fetchSnappyMail 下载一个版本，校验它并解包到 dir。模拟主机会得到
// Cpx 所查找的那些文件。
func (m *Manager) fetchSnappyMail(ctx context.Context, version, dir string) error {
	if m.sim {
		for name, body := range map[string]string{
			"index.php": "<?php define('APP_VERSION', '" + version + "');\n",
			"snappymail/v/" + version + "/include.php": "<?php\n",
		} {
			if err := os.MkdirAll(filepath.Dir(filepath.Join(dir, name)), 0o755); err != nil {
				return err
			}
			if err := os.WriteFile(filepath.Join(dir, name), []byte(body), 0o644); err != nil {
				return err
			}
		}
		return nil
	}
	url := fmt.Sprintf(snappyMailURL, version)
	data, err := m.Download(ctx, url)
	if err != nil {
		return fmt.Errorf("SnappyMail could not be downloaded: %w", err)
	}
	if sum := sha256.Sum256(data); !strings.EqualFold(hex.EncodeToString(sum[:]), SnappyMailRelease.SHA256) {
		return fmt.Errorf("SnappyMail %s: the download does not match its SHA-256 checksum", version)
	}
	if err := extractRelease(data, dir); err != nil {
		return fmt.Errorf("extracting SnappyMail %s: %w", version, err)
	}
	return nil
}

func (m *Manager) existsIn(dir, rel string) bool {
	_, err := os.Stat(filepath.Join(dir, rel))
	return err == nil
}

// pruneSnappyMail 删除已安装的版本，但保留 keep 中列出的版本（正在使用
// 的版本及其前一个版本，用于回滚）。
func (m *Manager) pruneSnappyMail(keep ...string) {
	entries, _ := os.ReadDir(m.h.Path(snappyMailDir))
	for _, e := range entries {
		if e.IsDir() && snappyVersionRe.MatchString(e.Name()) && !slices.Contains(keep, e.Name()) {
			_ = os.RemoveAll(m.h.Path(snappyMailDir + "/" + e.Name()))
		}
	}
}

// writeSnappyMail 写入 SnappyMail 的设置：发行包之外的数据目录、每个
// 地址登录所用的邮件服务器、一键登录以及 PHP-FPM 进程池。
func (m *Manager) writeSnappyMail(ctx context.Context, t *txn.Tx, s *server, data tmplData) error {
	acct, err := m.ensureAccount(ctx, WebmailUser, webmailDir, "Cpx webmail")
	if err != nil {
		return err
	}
	for _, d := range []struct {
		path     string
		mode     os.FileMode
		uid, gid int
	}{
		{webmailDir, 0o755, 0, 0},
		{webmailData, 0o700, acct.UID, acct.GID},
		{webmailData + "/temp", 0o700, acct.UID, acct.GID},
		{webmailSSO, 0o700, acct.UID, acct.GID},
		{snappyMailData, 0o700, acct.UID, acct.GID},
		{snappyMailData + "/_data_", 0o700, acct.UID, acct.GID},
		{snappyMailPrivate, 0o700, acct.UID, acct.GID},
		{snappyMailPrivate + "/configs", 0o700, acct.UID, acct.GID},
		{snappyMailPrivate + "/domains", 0o700, acct.UID, acct.GID},
		{"/var/log/cpx", 0o755, 0, 0},
		{webmailLogs, 0o750, acct.UID, acct.GID},
	} {
		if err := t.RootDir(d.path, d.mode, d.uid, d.gid); err != nil {
			return err
		}
	}
	// 由 root 写入设置；SnappyMail 只读取它们，并且其管理面板已关闭。
	files := map[string][]byte{
		snappyMailPrivate + "/configs/application.ini": render(snappyMailConfigTmpl, data),
		// 每个地址都登录到这个服务器（"default" 是 SnappyMail 的通配域）。
		snappyMailPrivate + "/domains/default.json": snappyMailDomain(),
		// 已存在的 "disabled" 列表会阻止 SnappyMail 添加其示例域
		// （gmail.com 等）。
		snappyMailPrivate + "/domains/disabled": nil,
		snappyMailSSO:                           render(snappyMailSSOTmpl, data),
	}
	paths := make([]string, 0, len(files))
	for p := range files {
		paths = append(paths, p)
	}
	sort.Strings(paths)
	for _, p := range paths {
		write := t.WriteFileMode
		if !strings.HasSuffix(p, ".ini") && !strings.HasSuffix(p, ".php") {
			// JSON（以及空文件）无法携带标记行。
			write = t.WriteOwned
		}
		if err := write(p, files[p], 0o640, 0, acct.GID); err != nil {
			return err
		}
	}
	// SnappyMail 会读取其 index.php 旁边的 include.php。
	if err := t.WriteFile(data.WebmailRoot+"/include.php", render(snappyMailIncludeTmpl, data)); err != nil {
		return err
	}
	return t.WriteFile(webmailPool(s.PHPVersion), render(webmailPoolTmpl, data))
}

// snappyMailDomain 描述 SnappyMail 连接邮件服务器的方式。Dovecot 2.4
// 即使从 localhost 登录也拒绝明文，因此 IMAP 使用隐式 TLS，ManageSieve
// 使用 STARTTLS，回环上的 submission 使用 STARTTLS（其证书写的是服务器
// 名称，而不是 127.0.0.1）。
func snappyMailDomain() []byte {
	tls := map[string]any{
		"verify_peer": false, "verify_peer_name": false, "allow_self_signed": true,
		"SNI_enabled": true, "disable_compression": true, "security_level": 1,
	}
	sasl := []string{"PLAIN", "LOGIN"}
	domain := map[string]any{
		"IMAP": map[string]any{
			"host": "localhost", "port": 993, "type": 1, "timeout": 300, "shortLogin": false, "lowerLogin": true,
			"sasl": sasl, "ssl": tls, "disabled_capabilities": []string{"METADATA", "OBJECTID", "PREVIEW", "STATUS=SIZE"},
			"use_expunge_all_on_delete": false, "fast_simple_search": true, "force_select": false,
			"message_all_headers": false, "message_list_limit": 10000, "search_filter": "",
		},
		"SMTP": map[string]any{
			"host": "127.0.0.1", "port": 587, "type": 2, "timeout": 60, "shortLogin": false, "lowerLogin": true,
			"sasl": sasl, "ssl": tls, "useAuth": true, "setSender": false, "usePhpMail": false,
		},
		"Sieve": map[string]any{
			"host": "localhost", "port": 4190, "type": 1, "timeout": 10, "shortLogin": false, "lowerLogin": true,
			"sasl": sasl, "ssl": tls, "enabled": true,
		},
		"whiteList": "",
	}
	out, _ := json.MarshalIndent(domain, "", "    ")
	return append(out, '\n')
}

// extractRelease 把 SnappyMail 发行包解包到 dir：属主为 root，仅包含
// 普通文件和目录，且不会写到 dir 之外。
func extractRelease(data []byte, dir string) error {
	gz, err := gzip.NewReader(bytes.NewReader(data))
	if err != nil {
		return err
	}
	tr := tar.NewReader(gz)
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return err
	}
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return err
		}
		name := strings.TrimPrefix(hdr.Name, "./")
		if name == "" {
			continue
		}
		target := filepath.Join(dir, name)
		if !strings.HasPrefix(target, dir+string(os.PathSeparator)) {
			return fmt.Errorf("unsafe path %q", hdr.Name)
		}
		switch hdr.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, 0o755); err != nil {
				return err
			}
		case tar.TypeReg:
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			f, err := os.OpenFile(target, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o644)
			if err != nil {
				return err
			}
			if _, err := io.Copy(f, tr); err != nil {
				f.Close()
				return err
			}
			if err := f.Close(); err != nil {
				return err
			}
		default:
			return fmt.Errorf("unexpected entry %q in the release", hdr.Name)
		}
	}
}

// download 通过 HTTPS 抓取 url，最多 64 MB。
func download(ctx context.Context, url string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Minute)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "cpx-agent")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return nil, fmt.Errorf("downloading %s: %w", url, err)
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("downloading %s: HTTP %d", url, resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, 64<<20))
	if err != nil {
		return nil, fmt.Errorf("downloading %s: %w", url, err)
	}
	return data, nil
}
