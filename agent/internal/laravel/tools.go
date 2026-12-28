package laravel

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// Laravel 在服务器上所需的工具。PHP 扩展和 Git 来自 Ubuntu 的软件包；
// Composer 和 Node.js 从其发布方下载，并核对公布的 SHA-256 校验和，
// 因为发行版中的版本对当前 Laravel 版本来说太旧。

const (
	composerURL = "https://getcomposer.org/download/latest-stable/composer.phar"
	// nodeLine 是尚未安装任何 Node.js 时，为前端构建安装的发布线。
	nodeLine = "24"
	nodeDist = "https://nodejs.org/dist/"
)

// phpPackages 是 Laravel 及其常用驱动所需的 PHP 软件包。
func phpPackages(v string) []string {
	var out []string
	for _, ext := range []string{"cli", "mbstring", "xml", "curl", "zip", "intl", "bcmath", "sqlite3", "mysql", "pgsql", "gd"} {
		out = append(out, "php"+v+"-"+ext)
	}
	return out
}

// ToolsStatus 说明为 Laravel 应用安装了哪些工具。
type ToolsStatus struct {
	PHPVersion string   `json:"php_version"`
	PHP        bool     `json:"php"`
	Missing    []string `json:"missing"`
	Composer   bool     `json:"composer"`
	Git        bool     `json:"git"`
	Node       string   `json:"node"`
}

// Tools 报告为 PHP 版本 v 安装了哪些工具。
func (m *Manager) Tools(ctx context.Context, v string) (ToolsStatus, error) {
	if err := (Target{Domain: "example.com", User: "x", PHPVersion: v}).validatePHP(); err != nil {
		return ToolsStatus{}, err
	}
	st := ToolsStatus{PHPVersion: v, PHP: m.phpInstalled(v), Missing: []string{}}
	for _, p := range append(phpPackages(v), "git", "unzip") {
		if !m.packageInstalled(ctx, p) {
			st.Missing = append(st.Missing, p)
		}
	}
	st.Composer = m.exists(composerPhar())
	st.Git = m.exists("/usr/bin/git")
	if target, err := os.Readlink(m.h.Path(toolsDir + "/node/current")); err == nil {
		st.Node = filepath.Base(target)
	}
	return st, nil
}

func (m *Manager) packageInstalled(ctx context.Context, pkg string) bool {
	out, err := m.h.Run(ctx, host.Command{Name: "dpkg-query", Args: []string{"-W", "-f=${db:Status-Status}", pkg}})
	return err == nil && strings.TrimSpace(out) == "installed"
}

// ensureTools 安装部署 PHP 版本 v 所需但缺失的组件。
func (m *Manager) ensureTools(ctx context.Context, w io.Writer, v string, node bool) error {
	st, err := m.Tools(ctx, v)
	if err != nil {
		return err
	}
	if len(st.Missing) > 0 {
		fmt.Fprintln(w, "▸ "+i18n.T(ctx, "Installing required packages: %s", strings.Join(st.Missing, " ")))
		env := []string{"DEBIAN_FRONTEND=noninteractive"}
		inst := host.Command{Name: "apt-get", Args: append([]string{"install", "-y", "-q", "--no-install-recommends"}, st.Missing...), Env: env}
		if _, err := m.h.Run(ctx, inst); err != nil {
			// 全新服务器上的软件包列表可能已过期。
			if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: env}); err != nil {
				return fmt.Errorf("apt-get update failed: %w", err)
			}
			if _, err := m.h.Run(ctx, inst); err != nil {
				return fmt.Errorf("installing %s failed: %w", strings.Join(st.Missing, " "), err)
			}
		}
		// 重新加载时 PHP-FPM 会加载新的扩展。
		_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}})
	}
	if !m.phpInstalled(v) {
		return fmt.Errorf("the PHP %s command line is still missing", v)
	}
	if !st.Composer {
		fmt.Fprintln(w, "▸ "+i18n.T(ctx, "Downloading Composer (getcomposer.org)"))
		if err := m.InstallComposer(ctx); err != nil {
			return err
		}
	}
	if node && st.Node == "" {
		fmt.Fprintln(w, "▸ "+i18n.T(ctx, "Downloading Node.js (nodejs.org, v%s.x)", nodeLine))
		version, err := m.InstallNode(ctx, nodeLine)
		if err != nil {
			return err
		}
		fmt.Fprintln(w, "  "+i18n.T(ctx, "Node.js %s installed", version))
	}
	return m.writeShims(v)
}

// writeShims 将版本 v 的 php 和 composer 放入部署 PATH，
// 使钩子和软件包脚本调用站点的 PHP 版本。
func (m *Manager) writeShims(v string) error {
	dir := shimDir(v)
	t := txn.New(m.h)
	for _, d := range []string{toolsDir, toolsDir + "/php", toolsDir + "/php/" + v, dir} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return err
		}
	}
	if err := t.ReplaceSymlink(phpBin(v), dir+"/php"); err != nil {
		return err
	}
	script := "#!/bin/sh\n# " + txn.Marker + ". Manual changes are overwritten.\nexec " + phpBin(v) + " " + composerPhar() + " \"$@\"\n"
	return t.WriteOwned(dir+"/composer", []byte(script), 0o755, 0, 0)
}

// InstallComposer 将最新稳定版 Composer 下载到 /opt/cpx/composer，
// 并核对其公布的 SHA-256 校验和。
func (m *Manager) InstallComposer(ctx context.Context) error {
	data := []byte("<?php // simulated composer.phar\n")
	if !m.sim {
		var err error
		data, err = m.Download(ctx, composerURL)
		if err != nil {
			return err
		}
		sum, err := m.Download(ctx, composerURL+".sha256")
		if err != nil {
			return err
		}
		if err := verify(data, firstField(string(sum))); err != nil {
			return fmt.Errorf("composer.phar: %w", err)
		}
	}
	t := txn.New(m.h)
	for _, d := range []string{toolsDir, toolsDir + "/composer"} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return err
		}
	}
	return t.WriteOwned(composerPhar(), data, 0o755, 0, 0)
}

// InstallNode 为本机下载某条发布线（"24"）的最新 Node.js，存入
// /opt/cpx/node/<version>，并替换该发布线的旧版本。构建使用
// /opt/cpx/node/current；当其原本未指向任何版本时，会指向它（见 pickNode）。
func (m *Manager) InstallNode(ctx context.Context, major string) (string, error) {
	if !nodeMajorRe.MatchString(major) {
		return "", invalid("node line %q must be a major version such as 24", major)
	}
	arch := map[string]string{"amd64": "x64", "arm64": "arm64"}[runtime.GOARCH]
	if arch == "" {
		return "", fmt.Errorf("no Node.js build for %s", runtime.GOARCH)
	}
	t := txn.New(m.h)
	for _, d := range []string{toolsDir, toolsDir + "/node"} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return "", err
		}
	}
	if m.sim {
		version := simNode[major]
		if version == "" {
			version = "v" + major + ".0.0"
		}
		dir := toolsDir + "/node/" + version
		if err := os.MkdirAll(m.h.Path(dir+"/bin"), 0o755); err != nil {
			return "", err
		}
		return version, m.finishNode(t, major, version)
	}
	line := "latest-v" + major + ".x"
	sums, err := m.Download(ctx, nodeDist+line+"/SHASUMS256.txt")
	if err != nil {
		return "", err
	}
	var name, sum string
	for _, line := range strings.Split(string(sums), "\n") {
		f := strings.Fields(line)
		if len(f) == 2 && strings.HasPrefix(f[1], "node-v") && strings.HasSuffix(f[1], "-linux-"+arch+".tar.gz") {
			sum, name = f[0], f[1]
		}
	}
	if name == "" {
		return "", fmt.Errorf("no linux-%s build listed in %sSHASUMS256.txt", arch, nodeDist+line+"/")
	}
	version := strings.TrimSuffix(strings.TrimPrefix(name, "node-"), "-linux-"+arch+".tar.gz")
	data, err := m.Download(ctx, nodeDist+line+"/"+name)
	if err != nil {
		return "", err
	}
	if err := verify(data, sum); err != nil {
		return "", fmt.Errorf("%s: %w", name, err)
	}
	dir := m.h.Path(toolsDir + "/node/" + version)
	tmp := dir + ".cpx-new"
	_ = os.RemoveAll(tmp)
	if err := extractTarGz(data, tmp); err != nil {
		os.RemoveAll(tmp)
		return "", fmt.Errorf("extracting %s: %w", name, err)
	}
	_ = os.RemoveAll(dir)
	if err := os.Rename(tmp, dir); err != nil {
		return "", err
	}
	return version, m.finishNode(t, major, version)
}

func verify(data []byte, want string) error {
	got := sha256.Sum256(data)
	if want == "" || !strings.EqualFold(hex.EncodeToString(got[:]), want) {
		return errors.New("SHA-256 checksum does not match the published one")
	}
	return nil
}

func firstField(s string) string {
	f := strings.Fields(s)
	if len(f) == 0 {
		return ""
	}
	return f[0]
}

// extractTarGz 将 Node.js 压缩包解压到 dir，去掉顶层目录。
// 会落在 dir 之外的条目将被拒绝。
func extractTarGz(data []byte, dir string) error {
	gz, err := gzip.NewReader(bytes.NewReader(data))
	if err != nil {
		return err
	}
	tr := tar.NewReader(gz)
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return nil
		}
		if err != nil {
			return err
		}
		_, rel, ok := strings.Cut(hdr.Name, "/")
		if !ok || rel == "" {
			continue
		}
		target := filepath.Join(dir, rel)
		if !strings.HasPrefix(target, dir+string(os.PathSeparator)) {
			return fmt.Errorf("unsafe path %q", hdr.Name)
		}
		if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
			return err
		}
		switch hdr.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, 0o755); err != nil {
				return err
			}
		case tar.TypeSymlink:
			if filepath.IsAbs(hdr.Linkname) {
				return fmt.Errorf("unsafe link %q", hdr.Name)
			}
			if err := os.Symlink(hdr.Linkname, target); err != nil {
				return err
			}
		case tar.TypeReg:
			f, err := os.OpenFile(target, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, os.FileMode(hdr.Mode).Perm()&0o755)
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
		}
	}
}

// download 通过 HTTPS 获取 url，最大 256 MB。
func download(ctx context.Context, url string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Minute)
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
	data, err := io.ReadAll(io.LimitReader(resp.Body, 256<<20))
	if err != nil {
		return nil, fmt.Errorf("downloading %s: %w", url, err)
	}
	return data, nil
}
