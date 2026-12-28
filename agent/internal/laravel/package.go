package laravel

import (
	"archive/tar"
	"archive/zip"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path"
	"regexp"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/i18n"
)

// 可自我更新的应用（通过自带的后台管理面板、使用打包了依赖的发布包更新）
// 只需从这样的发布包安装一次。Cpx 之后不再部署它们：它们自己的更新器
// 会重命名应用目录，因此它们位于站点的普通目录中，
// 没有 releases、符号链接或 .git 目录。

// PackageSpec 从发布包把应用安装到站点的空目录中。
type PackageSpec struct {
	App
	// Run 指定安装过程写入的日志名称；随后的安装命令
	// （laravel.setup）会追加到同一日志。
	Run string `json:"run"`
	// URL 是 zip 文件地址，必须使用 HTTPS。
	URL string `json:"url"`
	// Headers 随下载一起发送：Authorization（私有 GitHub 发布包）
	// 和 Accept。重定向到其他主机时会丢弃 Authorization。
	Headers map[string]string `json:"headers"`
	// SHA256 是 zip 的校验值，提供时会进行校验。
	SHA256 string `json:"sha256"`
	// Env 非空时会写入 .env（叠加在 .env.example 之上）；
	// 否则由应用自带的安装器写入 .env。
	Env map[string]string `json:"env"`
	// Files 会写入应用目录，例如安装器读取的许可证文件。
	Files []PackageFile `json:"files"`
	// VersionFile 在解包后读取（默认 VERSION）。
	VersionFile string `json:"version_file"`
	// Replace 会先删除此前失败安装留在目录中的内容；
	// 否则该目录必须为空。
	Replace bool `json:"replace"`
}

// PackageFile 是写入应用的一个文件，权限 0600。
type PackageFile struct {
	Path    string `json:"path"`
	Content []byte `json:"content"`
}

// PackageResult 是已安装的内容。
type PackageResult struct {
	Version string `json:"version"`
	SHA256  string `json:"sha256"`
	Bytes   int64  `json:"bytes"`
	Files   int    `json:"files"`
	Millis  int64  `json:"ms"`
}

// SetupSpec 依次运行应用的一次性安装命令，直到某个命令失败。
type SetupSpec struct {
	App
	Run      string         `json:"run"`
	Commands []SetupCommand `json:"commands"`
	// Redact 是日志中显示为 •••••• 的值（例如命令携带的密码）。
	Redact []string `json:"redact"`
}

// SetupCommand 是一条命令：tool 与 RunSpec 中相同，外加其参数。
type SetupCommand struct {
	Tool string   `json:"tool"`
	Args []string `json:"args"`
}

// SetupResult 指出哪条命令失败：全部成功时为 -1。
type SetupResult struct {
	Failed   int   `json:"failed"`
	ExitCode int   `json:"exit_code"`
	Millis   int64 `json:"ms"`
}

// VersionSpec 指定应用存放版本号的文件的名称。
type VersionSpec struct {
	App
	File string `json:"file"`
}

const (
	maxPackage     = 512 << 20
	maxPackageFile = 256 << 10
	maxCommands    = 20
	redacted       = "••••••"
)

var sha256Re = regexp.MustCompile(`^[0-9a-f]{64}$`)

func (s PackageSpec) validate() error {
	if err := s.App.validate(); err != nil {
		return err
	}
	if err := validateID("run", s.Run); err != nil {
		return err
	}
	u, err := url.Parse(s.URL)
	if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil || len(s.URL) > 2048 {
		return invalid("url must be an https:// address of the package")
	}
	for k, v := range s.Headers {
		if k != "Authorization" && k != "Accept" {
			return invalid("only the Authorization and Accept headers may be sent")
		}
		if strings.ContainsAny(v, "\r\n") || len(v) > 4096 {
			return invalid("header %s is not valid", k)
		}
	}
	if s.SHA256 != "" && !sha256Re.MatchString(s.SHA256) {
		return invalid("sha256 must be 64 lowercase hexadecimal characters")
	}
	for k := range s.Env {
		if !envKeyRe.MatchString(k) {
			return invalid("env key %q is not a valid name", k)
		}
	}
	if len(s.Files) > 10 {
		return invalid("at most 10 files may be written")
	}
	for _, f := range s.Files {
		if err := validInside(f.Path); err != nil {
			return err
		}
		if len(f.Content) > maxPackageFile {
			return invalid("file %s must be smaller than 256 KB", f.Path)
		}
	}
	if s.VersionFile != "" {
		if err := validInside(s.VersionFile); err != nil {
			return err
		}
	}
	return nil
}

// validInside 接受应用目录内的相对路径。
func validInside(p string) error {
	if p == "" || len(p) > 200 || strings.HasPrefix(p, "/") || strings.ContainsAny(p, "\\\x00\r\n") || path.Clean(p) != p || p == "." || strings.HasPrefix(p, "../") || p == ".." {
		return invalid("path %q must be a relative path inside the application", p)
	}
	return nil
}

func (s SetupSpec) validate() error {
	if err := s.App.validate(); err != nil {
		return err
	}
	if err := validateID("run", s.Run); err != nil {
		return err
	}
	if len(s.Commands) == 0 || len(s.Commands) > maxCommands {
		return invalid("between 1 and %d commands are allowed", maxCommands)
	}
	for _, c := range s.Commands {
		if _, _, err := argv(s.Target, c.Tool, c.Args); err != nil {
			return err
		}
		if len(c.Args) > 64 {
			return invalid("at most 64 arguments are allowed")
		}
		for _, a := range c.Args {
			if len(a) > 4096 || strings.ContainsRune(a, 0) {
				return invalid("arguments must be shorter than 4096 bytes")
			}
		}
	}
	return nil
}

// InstallPackage 下载发布包、校验它，并以站点账户身份解包到
// 应用目录（该目录必须为空）。失败时会删除已解包的内容。
func (m *Manager) InstallPackage(ctx context.Context, spec PackageSpec) (res PackageResult, err error) {
	if err := spec.validate(); err != nil {
		return PackageResult{}, err
	}
	if spec.VersionFile == "" {
		spec.VersionFile = "VERSION"
	}
	if !m.isDir(siteDir(spec.Target)) {
		return PackageResult{}, invalid("site %s does not exist", spec.Domain)
	}
	dir := spec.dir()
	if entries, err := os.ReadDir(m.h.Path(dir)); err == nil && len(entries) > 0 && !spec.Replace {
		return PackageResult{}, invalid("%s is not empty", spec.Path)
	}
	unlock := m.lock(spec.Domain)
	defer unlock()

	log, err := m.openRun(spec.Domain, spec.Run)
	if err != nil {
		return PackageResult{}, &OperationError{err}
	}
	defer log.Close()
	ctx, cancel := context.WithTimeout(ctx, deployTimeout)
	defer cancel()
	start := time.Now()
	step := func(format string, a ...any) {
		fmt.Fprintf(log, "▸ "+i18n.Translate(ctx, format)+"\n", a...)
	}
	unpacked := false
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", err)
			if unpacked {
				fmt.Fprintln(log, "↺ "+i18n.T(ctx, "Removing the unpacked files"))
				_, _ = m.userRun(context.WithoutCancel(ctx), spec.Target, "/", "rm", "-rf", "--one-file-system", dir)
			}
			err = &OperationError{err}
		}
	}()

	// PHP 命令行、其扩展和 Composer，与部署时一致。
	if err := m.ensureTools(ctx, log, spec.PHPVersion, false); err != nil {
		return PackageResult{}, err
	}
	if spec.Replace && m.exists(dir) {
		step("Removing what the earlier attempt left: %s/", spec.Path)
		if _, err := m.userRun(ctx, spec.Target, "/", "rm", "-rf", "--one-file-system", dir); err != nil {
			return PackageResult{}, fmt.Errorf("removing %s failed", dir)
		}
	}
	u, _ := url.Parse(spec.URL)
	step("Downloading the package: %s", u.Host+u.Path)
	data, err := m.Fetch(ctx, spec.URL, spec.Headers, maxPackage)
	if err != nil {
		return PackageResult{}, err
	}
	sum := sha256.Sum256(data)
	res.SHA256, res.Bytes = hex.EncodeToString(sum[:]), int64(len(data))
	if spec.SHA256 != "" && res.SHA256 != spec.SHA256 {
		return PackageResult{}, fmt.Errorf("the package's SHA-256 is %s, expected %s", res.SHA256, spec.SHA256)
	}
	if spec.SHA256 != "" {
		step("%s downloaded, SHA-256 verified", humanBytes(res.Bytes))
	} else {
		step("%s downloaded (SHA-256 %s)", humanBytes(res.Bytes), res.SHA256[:12])
	}

	archive, files, err := zipToTar(data)
	if err != nil {
		return PackageResult{}, err
	}
	data = nil
	res.Files = files
	step("Unpacking: %d files → %s/", files, spec.Path)
	if _, err := m.userRun(ctx, spec.Target, "/", "mkdir", "-p", dir); err != nil {
		return PackageResult{}, fmt.Errorf("mkdir %s failed", dir)
	}
	unpacked = true
	c := m.cmd(spec.Target, dir, nil, "tar", "-x", "-f", "-", "-C", dir, "--no-same-owner")
	c.Stdin = archive
	if out, err := m.h.Run(ctx, c); err != nil {
		return PackageResult{}, fmt.Errorf("unpacking failed: %s", strings.TrimSpace(out))
	}
	if !m.exists(dir + "/artisan") {
		return PackageResult{}, errors.New("the package has no artisan file at its top: it is not a Laravel application")
	}
	if m.exists(dir + "/.git") {
		return PackageResult{}, errors.New("the package contains a .git directory")
	}

	if len(spec.Env) > 0 {
		content := ""
		if m.exists(dir + "/.env.example") {
			content = m.envContent(ctx, spec.Target, dir+"/.env.example")
			step(".env created from .env.example")
		}
		if err := m.writeFile(ctx, spec.Target, dir+"/.env", []byte(setEnv(content, spec.Env)), "600"); err != nil {
			return PackageResult{}, err
		}
	}
	for _, f := range spec.Files {
		abs := dir + "/" + f.Path
		if _, err := m.userRun(ctx, spec.Target, "/", "mkdir", "-p", dirOf(abs)); err != nil {
			return PackageResult{}, fmt.Errorf("mkdir %s failed", dirOf(abs))
		}
		if err := m.writeFile(ctx, spec.Target, abs, f.Content, "600"); err != nil {
			return PackageResult{}, err
		}
		step("File written: %s", f.Path)
	}
	res.Version = m.readVersion(ctx, spec.App, spec.VersionFile)
	res.Millis = time.Since(start).Milliseconds()
	if res.Version != "" {
		step("Version %s unpacked", res.Version)
	}
	return res, nil
}

// Setup 以站点账户身份在应用目录中依次运行这些命令，
// 并追加到运行日志，遇到第一个失败的命令即停止。
func (m *Manager) Setup(ctx context.Context, spec SetupSpec) (SetupResult, error) {
	if err := spec.validate(); err != nil {
		return SetupResult{}, err
	}
	if err := m.requireApp(spec.App); err != nil {
		return SetupResult{}, err
	}
	for _, c := range spec.Commands {
		if c.Tool == "composer" && !m.exists(composerPhar()) {
			return SetupResult{}, invalid("Composer is not installed yet; deploy the application once")
		}
	}
	if err := m.writeShims(spec.PHPVersion); err != nil {
		return SetupResult{}, &OperationError{err}
	}
	unlock := m.lock(spec.Domain)
	defer unlock()
	f, err := m.openRun(spec.Domain, spec.Run)
	if err != nil {
		return SetupResult{}, &OperationError{err}
	}
	defer f.Close()
	log := &redactor{w: f, secrets: spec.Redact}
	start := time.Now()
	res := SetupResult{Failed: -1}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Running the setup steps"))
	for i, c := range spec.Commands {
		name, args, _ := argv(spec.Target, c.Tool, c.Args)
		fmt.Fprintf(log, "$ %s %s\n", display(c.Tool), strings.Join(quoteArgs(c.Args), " "))
		cctx, cancel := context.WithTimeout(ctx, runTimeout)
		_, err := m.h.Run(cctx, m.cmd(spec.Target, spec.dir(), log, name, args...))
		timedOut := errors.Is(cctx.Err(), context.DeadlineExceeded)
		cancel()
		if code := host0(err); code != 0 || timedOut {
			if timedOut {
				fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "The %d minute limit was reached; the command was stopped.", int(runTimeout.Minutes())))
			} else {
				fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Exit code %d", code))
			}
			res.Failed, res.ExitCode = i, code
			break
		}
	}
	res.Millis = time.Since(start).Milliseconds()
	if res.Failed < 0 {
		fmt.Fprintf(log, "✓ %s\n", i18n.T(ctx, "The setup steps are done. Total %s.", humanDuration(ctx, time.Since(start))))
	}
	return res, nil
}

// Version 读取应用保存在文件中的版本号。
func (m *Manager) Version(ctx context.Context, spec VersionSpec) (map[string]string, error) {
	if err := spec.App.validate(); err != nil {
		return nil, err
	}
	if spec.File == "" {
		spec.File = "VERSION"
	}
	if err := validInside(spec.File); err != nil {
		return nil, err
	}
	return map[string]string{"version": m.readVersion(ctx, spec.App, spec.File)}, nil
}

var versionRe = regexp.MustCompile(`^v?[0-9A-Za-z][0-9A-Za-z.+_-]{0,39}$`)

func (m *Manager) readVersion(ctx context.Context, a App, file string) string {
	abs := a.dir() + "/" + file
	if !m.exists(abs) {
		return ""
	}
	b, err := m.readFile(ctx, a.Target, abs, 256)
	if err != nil {
		return ""
	}
	v := strings.TrimSpace(string(b))
	if !versionRe.MatchString(v) {
		return ""
	}
	return v
}

// redactor 在写入 w 时替换掉所有密钥。
type redactor struct {
	w       io.Writer
	secrets []string
}

func (r *redactor) Write(p []byte) (int, error) {
	out := p
	for _, s := range r.secrets {
		if len(s) >= 4 && bytes.Contains(out, []byte(s)) {
			out = bytes.ReplaceAll(out, []byte(s), []byte(redacted))
		}
	}
	if _, err := r.w.Write(out); err != nil {
		return 0, err
	}
	return len(p), nil
}

// zipToTar 把发布 zip 转换为站点账户可解包的 tar 流。
// 绝对路径、".."、链接和特殊文件都会被拒绝。
// 若 zip 中所有条目都位于同一个顶层目录下（GitHub 的源码归档），
// 则去掉该目录。
func zipToTar(data []byte) ([]byte, int, error) {
	zr, err := zip.NewReader(bytes.NewReader(data), int64(len(data)))
	if err != nil {
		return nil, 0, errors.New("the package is not a zip file")
	}
	prefix := commonTop(zr.File)
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	var total int64
	files := 0
	for _, f := range zr.File {
		name := strings.TrimPrefix(f.Name, prefix)
		if name == "" || name == "/" {
			continue
		}
		clean := path.Clean(strings.TrimSuffix(name, "/"))
		if strings.HasPrefix(name, "/") || strings.Contains(name, "\\") || clean == ".." || strings.HasPrefix(clean, "../") || clean == "." {
			return nil, 0, fmt.Errorf("the package has an unsafe path: %s", f.Name)
		}
		mode := f.Mode()
		switch {
		case mode.IsDir():
			if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: clean + "/", Mode: 0o755, ModTime: f.Modified}); err != nil {
				return nil, 0, err
			}
		case mode.IsRegular():
			total += int64(f.UncompressedSize64)
			if total > 2*maxPackage {
				return nil, 0, errors.New("the package unpacks to more than 1 GB")
			}
			perm := int64(0o644)
			if mode.Perm()&0o111 != 0 {
				perm = 0o755
			}
			if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: clean, Mode: perm, Size: int64(f.UncompressedSize64), ModTime: f.Modified}); err != nil {
				return nil, 0, err
			}
			rc, err := f.Open()
			if err != nil {
				return nil, 0, fmt.Errorf("reading %s from the package: %w", f.Name, err)
			}
			n, err := io.Copy(tw, io.LimitReader(rc, int64(f.UncompressedSize64)+1))
			rc.Close()
			if err != nil || n != int64(f.UncompressedSize64) {
				return nil, 0, fmt.Errorf("reading %s from the package failed", f.Name)
			}
			files++
		default:
			return nil, 0, fmt.Errorf("the package contains a link or special file: %s", f.Name)
		}
	}
	if err := tw.Close(); err != nil {
		return nil, 0, err
	}
	if files == 0 {
		return nil, 0, errors.New("the package is empty")
	}
	return buf.Bytes(), files, nil
}

// commonTop 是所有条目共有的那个顶层目录（"app-1.2.3/"）；
// 若文件位于顶层或分散在多个目录下，则返回 ""。
func commonTop(files []*zip.File) string {
	top := ""
	for _, f := range files {
		i := strings.IndexByte(f.Name, '/')
		if i <= 0 {
			return ""
		}
		if top == "" {
			top = f.Name[:i+1]
		} else if f.Name[:i+1] != top {
			return ""
		}
	}
	return top
}

// fetch 使用给定请求头下载 url，最多 max 字节。当重定向离开原主机时，
// Go 会丢弃 Authorization（GitHub 从另一台主机发送发布资源）。
func fetch(ctx context.Context, rawURL string, headers map[string]string, max int64) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 15*time.Minute)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, rawURL, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "cpx-agent")
	for k, v := range headers {
		req.Header.Set(k, v)
	}
	client := &http.Client{CheckRedirect: func(r *http.Request, via []*http.Request) error {
		if len(via) >= 5 {
			return errors.New("too many redirects")
		}
		if r.URL.Scheme != "https" {
			return errors.New("redirected to a non-https address")
		}
		return nil
	}}
	resp, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("downloading the package: %w", err)
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("downloading the package: HTTP %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, max+1))
	if err != nil {
		return nil, fmt.Errorf("downloading the package: %w", err)
	}
	if int64(len(data)) > max {
		return nil, fmt.Errorf("the package is larger than %s", humanBytes(max))
	}
	return data, nil
}

func humanBytes(n int64) string {
	switch {
	case n >= 1<<30:
		return fmt.Sprintf("%.1f GB", float64(n)/(1<<30))
	case n >= 1<<20:
		return fmt.Sprintf("%.1f MB", float64(n)/(1<<20))
	case n >= 1<<10:
		return fmt.Sprintf("%.1f KB", float64(n)/(1<<10))
	}
	return fmt.Sprintf("%d B", n)
}

// demoPackage 是模拟器下载的发布包。
func demoPackage() []byte {
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	for name, body := range map[string]string{
		"demo-1.0.0/artisan":          "#!/usr/bin/env php\n<?php\n",
		"demo-1.0.0/VERSION":          "1.0.0\n",
		"demo-1.0.0/.env.example":     "APP_NAME=Demo\nAPP_ENV=production\nAPP_KEY=\n",
		"demo-1.0.0/public/index.php": "<?php\n",
	} {
		w, _ := zw.Create(name)
		_, _ = io.WriteString(w, body)
	}
	_ = zw.Close()
	return buf.Bytes()
}
