package backup

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/hostname"
)

// 备份副本发送到的远程存储。面板保存这些目标及其凭据（已加密），并在每次
// 调用时发送要使用的那一个，因此 agent 不保存其中任何一个。

// TargetSpec 表示一个远程存储。
type TargetSpec struct {
	// Type 为 "s3"、"cos"、"qiniu"、"upyun"、"r2"、"sftp" 或 "ftp"。
	Type string `json:"type"`
	// Prefix 是备份所在的文件夹，例如 "cpx/srv-sh-01"。
	Prefix string `json:"prefix"`

	// S3：Endpoint 是主机名（或 URL），例如 s3.eu-central-1.amazonaws.com；
	// 为空表示 Region 中的 AWS。
	Endpoint  string `json:"endpoint,omitempty"`
	Region    string `json:"region,omitempty"`
	Bucket    string `json:"bucket,omitempty"`
	AccessKey string `json:"access_key,omitempty"`
	SecretKey string `json:"secret_key,omitempty"`
	// PathStyle 将 bucket 放入路径中（MinIO 及大多数自建存储），
	// 而不是放在主机名中。
	PathStyle bool `json:"path_style,omitempty"`

	// SFTP：服务器使用 agent 自身的 SSH 密钥登录。
	Host string `json:"host,omitempty"`
	Port int    `json:"port,omitempty"`
	User string `json:"user,omitempty"`
	// HostKey 是服务器密钥（"ssh-ed25519 AAAA..."），在首次测试时获取，
	// 此后每次连接都会校验。
	HostKey string `json:"host_key,omitempty"`

	// FTP：密码登录、被动数据连接和显式 TLS。
	Password string `json:"password,omitempty"`
	Passive  bool   `json:"passive,omitempty"`
	TLS      bool   `json:"tls,omitempty"`
}

// Object 是目标上的一个文件。
type Object struct {
	Name string `json:"name"`
	Size int64  `json:"size"`
}

// Target 以相对于其前缀的名称存储文件。
type Target interface {
	// Put 将本地文件以 name 为名上传。
	Put(ctx context.Context, name, file string) error
	// Get 将 name 下载到 w。
	Get(ctx context.Context, name string, w io.Writer) error
	// Delete 删除 name；文件不存在不算错误。
	Delete(ctx context.Context, name string) error
	// List 递归返回名称以 dir + "/" 开头的文件（dir 为空时返回所有文件）。
	List(ctx context.Context, dir string) ([]Object, error)
}

var (
	prefixRe  = regexp.MustCompile(`^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$`)
	bucketRe  = regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$`)
	regionRe  = regexp.MustCompile(`^[a-z0-9-]{1,32}$`)
	sshUserRe = regexp.MustCompile(`^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$`)
	keyIDRe   = regexp.MustCompile(`^[\x21-\x7e]{1,256}$`)
)

func (t TargetSpec) validate() error {
	if t.Prefix != "" && (!prefixRe.MatchString(t.Prefix) || len(t.Prefix) > 200 || strings.Contains("/"+t.Prefix+"/", "/../") || strings.Contains("/"+t.Prefix+"/", "/./")) {
		return invalid("the folder may only contain letters, digits, '.', '_', '-' and '/'")
	}
	switch t.Type {
	case "s3", "cos", "qiniu", "upyun", "r2":
		if !bucketRe.MatchString(t.Bucket) {
			return invalid("bucket %q is not a valid bucket name", t.Bucket)
		}
		if t.Region != "" && !regionRe.MatchString(t.Region) {
			return invalid("region %q is not valid", t.Region)
		}
		if !keyIDRe.MatchString(t.AccessKey) || !keyIDRe.MatchString(t.SecretKey) {
			return invalid("an access key and a secret key are required")
		}
		if t.Endpoint != "" {
			if _, err := t.endpointURL(); err != nil {
				return err
			}
		}
	case "sftp":
		if err := validHost(t.Host); err != nil {
			return err
		}
		if t.Port < 0 || t.Port > 65535 {
			return invalid("port must be between 1 and 65535")
		}
		if !sshUserRe.MatchString(t.User) {
			return invalid("user name %q is not valid", t.User)
		}
		if t.HostKey != "" {
			if _, err := parseHostKey(t.HostKey); err != nil {
				return invalid("the server's host key is not valid: %s", err)
			}
		}
	case "ftp":
		if err := validHost(t.Host); err != nil {
			return err
		}
		if t.Port < 0 || t.Port > 65535 {
			return invalid("port must be between 1 and 65535")
		}
		if t.User == "" || len(t.User) > 255 || strings.ContainsAny(t.User, "\r\n") {
			return invalid("an FTP user name without line breaks is required")
		}
		if t.Password == "" || len(t.Password) > 1024 || strings.ContainsAny(t.Password, "\r\n") {
			return invalid("an FTP password without line breaks is required")
		}
	default:
		return invalid("target type must be s3, cos, qiniu, upyun, r2, sftp or ftp")
	}
	return nil
}

// validHost 接受主机名或 IP 地址。
func validHost(h string) error {
	if net.ParseIP(h) != nil {
		return nil
	}
	if err := hostname.Validate(h); err != nil && h != "localhost" {
		return invalid("server %q is not a host name or IP address", h)
	}
	return nil
}

// endpointURL 将 S3 endpoint 表示为 URL：除非写成 http://，否则为 https。
func (t TargetSpec) endpointURL() (*url.URL, error) {
	ep := t.Endpoint
	if ep == "" {
		region := t.Region
		if region == "" {
			region = "us-east-1"
		}
		ep = "s3." + region + ".amazonaws.com"
	}
	if !strings.Contains(ep, "://") {
		ep = "https://" + ep
	}
	u, err := url.Parse(ep)
	if err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" || (u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.User != nil {
		return nil, invalid("endpoint %q must be a host name such as s3.eu-central-1.amazonaws.com", t.Endpoint)
	}
	if err := validHost(u.Hostname()); err != nil {
		return nil, err
	}
	u.Path = ""
	return u, nil
}

// address 生成用于日志的目标描述。
func (t TargetSpec) address() string {
	if t.Type == "sftp" || t.Type == "ftp" {
		return t.User + "@" + t.Host + ":" + t.Prefix
	}
	return t.Bucket + "/" + t.Prefix
}

// join 将 name 放到目标的前缀之下。
func (t TargetSpec) join(name string) string {
	if t.Prefix == "" {
		return name
	}
	return t.Prefix + "/" + name
}

// validName 校验相对于前缀的名称：字符集相同，且不含 "." 或 ".." 段。
func validName(name string) error {
	if !prefixRe.MatchString(name) || strings.Contains("/"+name+"/", "/../") || strings.Contains("/"+name+"/", "/./") {
		return fmt.Errorf("invalid name %q", name)
	}
	return nil
}

// dirTarget 将文件保存在本地目录中。试运行会为每个远程目标使用它，
// 因此可以在没有存储的情况下试用面板。
type dirTarget struct {
	dir string
}

func (d dirTarget) path(name string) (string, error) {
	if err := validName(name); err != nil {
		return "", err
	}
	return filepath.Join(d.dir, filepath.FromSlash(name)), nil
}

func (d dirTarget) Put(_ context.Context, name, file string) error {
	p, err := d.path(name)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
		return err
	}
	src, err := os.Open(file)
	if err != nil {
		return err
	}
	defer src.Close()
	dst, err := os.OpenFile(p+".part", os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	if _, err := io.Copy(dst, src); err != nil {
		dst.Close()
		return err
	}
	if err := dst.Close(); err != nil {
		return err
	}
	return os.Rename(p+".part", p)
}

func (d dirTarget) Get(_ context.Context, name string, w io.Writer) error {
	p, err := d.path(name)
	if err != nil {
		return err
	}
	f, err := os.Open(p)
	if errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("%s is not on the target", name)
	}
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = io.Copy(w, f)
	return err
}

func (d dirTarget) Delete(_ context.Context, name string) error {
	p, err := d.path(name)
	if err != nil {
		return err
	}
	if err := os.Remove(p); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	// 不要留下空的备份目录。
	for dir := filepath.Dir(p); dir != d.dir && strings.HasPrefix(dir, d.dir); dir = filepath.Dir(dir) {
		if os.Remove(dir) != nil {
			break
		}
	}
	return nil
}

func (d dirTarget) List(_ context.Context, dir string) ([]Object, error) {
	root := d.dir
	if dir != "" {
		p, err := d.path(dir)
		if err != nil {
			return nil, err
		}
		root = p
	}
	var out []Object
	err := filepath.WalkDir(root, func(p string, e os.DirEntry, err error) error {
		if err != nil {
			if errors.Is(err, os.ErrNotExist) {
				return nil
			}
			return err
		}
		if e.IsDir() || strings.HasSuffix(p, ".part") {
			return nil
		}
		fi, err := e.Info()
		if err != nil {
			return err
		}
		rel, _ := filepath.Rel(d.dir, p)
		out = append(out, Object{Name: filepath.ToSlash(rel), Size: fi.Size()})
		return nil
	})
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, err
}

// prefixed 以相对于 TargetSpec 前缀的名称列出和命名文件。
type prefixed struct {
	t      Target
	prefix string
}

func (p prefixed) name(n string) string {
	if p.prefix == "" {
		return n
	}
	return p.prefix + "/" + n
}

func (p prefixed) Put(ctx context.Context, name, file string) error {
	return p.t.Put(ctx, p.name(name), file)
}

func (p prefixed) Get(ctx context.Context, name string, w io.Writer) error {
	return p.t.Get(ctx, p.name(name), w)
}

func (p prefixed) Delete(ctx context.Context, name string) error {
	return p.t.Delete(ctx, p.name(name))
}

func (p prefixed) List(ctx context.Context, dir string) ([]Object, error) {
	full := p.prefix
	if dir != "" {
		full = p.name(dir)
	}
	objs, err := p.t.List(ctx, full)
	if err != nil {
		return nil, err
	}
	out := objs[:0]
	for _, o := range objs {
		if p.prefix != "" {
			rest, ok := strings.CutPrefix(o.Name, p.prefix+"/")
			if !ok {
				continue
			}
			o.Name = rest
		}
		out = append(out, o)
	}
	return out, nil
}
