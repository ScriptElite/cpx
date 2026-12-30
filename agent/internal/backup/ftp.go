package backup

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"io"
	"math/big"
	"net"
	"os"
	"path"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/mickael-kerjean/goftp"
)

// ftpTarget 在密码认证的 FTP 服务器上存储文件。每个操作使用自己的连接，
// 并对控制通道和数据 I/O 设置时限。显式 TLS 保护凭据和文件数据。
type ftpTarget struct {
	spec      TargetSpec
	tlsConfig *tls.Config // 由本地服务器测试替换
}

const (
	ftpTimeout     = 6 * time.Hour
	ftpDialTimeout = 30 * time.Second
)

func (f *ftpTarget) port() int {
	if f.spec.Port == 0 {
		return 21
	}
	return f.spec.Port
}

// ftpActiveCertificate 返回主动保护数据连接使 agent 成为 TLS 服务器时
// 所需的短期证书。
func ftpActiveCertificate() (tls.Certificate, error) {
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return tls.Certificate{}, err
	}
	serial, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 128))
	if err != nil {
		return tls.Certificate{}, err
	}
	now := time.Now()
	template := &x509.Certificate{
		SerialNumber:          serial,
		NotBefore:             now.Add(-time.Minute),
		NotAfter:              now.Add(24 * time.Hour),
		KeyUsage:              x509.KeyUsageDigitalSignature,
		ExtKeyUsage:           []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
		BasicConstraintsValid: true,
	}
	der, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		return tls.Certificate{}, err
	}
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}, nil
}

// run 建立连接并登录，然后在登录目录内执行一个操作。
func (f *ftpTarget) run(ctx context.Context, action func(*goftp.Client, string) error) (err error) {
	ctx, cancel := context.WithTimeout(ctx, ftpTimeout)
	defer cancel()
	defer func() {
		if ctx.Err() != nil {
			err = ctx.Err()
		}
	}()

	config := goftp.Config{
		User:               f.spec.User,
		Password:           f.spec.Password,
		ConnectionsPerHost: 1,
		Timeout:            ftpDialTimeout,
		ActiveTransfers:    !f.spec.Passive,
		IPv6Lookup:         true,
	}
	if f.spec.TLS {
		config.TLSConfig = f.tlsConfig
		if config.TLSConfig == nil {
			config.TLSConfig = &tls.Config{ServerName: f.spec.Host, MinVersion: tls.VersionTLS12}
		}
		if !f.spec.Passive {
			certificate, certErr := ftpActiveCertificate()
			if certErr != nil {
				return fmt.Errorf("preparing active FTPS: %w", certErr)
			}
			config.TLSConfig = config.TLSConfig.Clone()
			config.TLSConfig.Certificates = []tls.Certificate{certificate}
		}
	}
	address := net.JoinHostPort(f.spec.Host, strconv.Itoa(f.port()))
	conn, err := goftp.DialConfig(config, address)
	if err != nil {
		return fmt.Errorf("connecting to FTP server: %w", err)
	}
	defer conn.Close()
	done := make(chan struct{})
	defer close(done)
	go func() {
		select {
		case <-ctx.Done():
			// 关闭客户端会中断挂起的控制通道和数据 I/O。
			_ = conn.Close()
		case <-done:
		}
	}()

	root, err := conn.Getwd()
	if err != nil {
		return fmt.Errorf("connecting to FTP server: %w", err)
	}
	if !path.IsAbs(root) || strings.ContainsAny(root, "\r\n") {
		return errors.New("the FTP server did not report a safe absolute login directory")
	}
	// goftp 的 Close 偶尔无法打断挂起的数据传输（要等到 30 秒的
	// I/O 时限），所以取消时不等待 action 返回。
	actionErr := make(chan error, 1)
	go func() { actionErr <- action(conn, path.Clean(root)) }()
	select {
	case err := <-actionErr:
		return err
	case <-ctx.Done():
		return ctx.Err()
	}
}

func ftpAbs(root, name string) string {
	if name == "" {
		return root
	}
	return path.Join(root, name)
}

func ftpRel(root, name string) (string, bool) {
	if root == "/" {
		if !strings.HasPrefix(name, "/") {
			return "", false
		}
		return strings.TrimPrefix(name, "/"), true
	}
	if name == root {
		return "", true
	}
	rel, ok := strings.CutPrefix(name, strings.TrimSuffix(root, "/")+"/")
	return rel, ok
}

func ftpMissing(err error) bool {
	var protocolErr goftp.Error
	return errors.As(err, &protocolErr) && protocolErr.Code() == 550
}

func (f *ftpTarget) Put(ctx context.Context, name, file string) error {
	if err := validName(name); err != nil {
		return err
	}
	local, err := os.Open(file)
	if err != nil {
		return err
	}
	defer local.Close()
	return f.run(ctx, func(conn *goftp.Client, root string) error {
		remote := ftpAbs(root, name)
		relDir, ok := ftpRel(root, path.Dir(remote))
		if !ok {
			return errors.New("the FTP destination is outside the login directory")
		}
		if relDir != "" && relDir != "." {
			parts := strings.Split(relDir, "/")
			for i := range parts {
				// 已存在的目录是预期情况；真正创建失败时，下面的上传
				// 会以服务器自身的应答报错。
				_, _ = conn.Mkdir(ftpAbs(root, strings.Join(parts[:i+1], "/")))
			}
		}
		temporary := remote + ".part"
		if err := conn.Store(temporary, local); err != nil {
			_ = conn.Delete(temporary)
			return err
		}
		if err := conn.Delete(remote); err != nil && !ftpMissing(err) {
			return err
		}
		return conn.Rename(temporary, remote)
	})
}

func (f *ftpTarget) Get(ctx context.Context, name string, w io.Writer) error {
	if err := validName(name); err != nil {
		return err
	}
	return f.run(ctx, func(conn *goftp.Client, root string) error {
		err := conn.Retrieve(ftpAbs(root, name), w)
		if ftpMissing(err) {
			return fmt.Errorf("%s is not on the target", name)
		}
		return err
	})
}

func (f *ftpTarget) Delete(ctx context.Context, name string) error {
	if err := validName(name); err != nil {
		return err
	}
	return f.run(ctx, func(conn *goftp.Client, root string) error {
		remote := ftpAbs(root, name)
		if err := conn.Delete(remote); err != nil && !ftpMissing(err) {
			return err
		}
		stop := root
		if f.spec.Prefix != "" {
			stop = ftpAbs(root, f.spec.Prefix)
		}
		for dir := path.Dir(remote); dir != stop && dir != root && dir != "/" && dir != "."; dir = path.Dir(dir) {
			if _, ok := ftpRel(root, dir); !ok {
				break
			}
			// 非空目录会保留，目标的前缀目录也同样保留。
			_ = conn.Rmdir(dir)
		}
		return nil
	})
}

func (f *ftpTarget) List(ctx context.Context, dir string) ([]Object, error) {
	if dir != "" {
		if err := validName(dir); err != nil {
			return nil, err
		}
	}
	var out []Object
	err := f.run(ctx, func(conn *goftp.Client, root string) error {
		level := []string{ftpAbs(root, dir)}
		for depth := 0; depth < 6 && len(level) > 0; depth++ {
			var next []string
			for _, current := range level {
				entries, err := conn.ReadDir(current)
				if ftpMissing(err) {
					continue
				}
				if err != nil {
					return err
				}
				for _, entry := range entries {
					name := entry.Name()
					// 只接受来自服务器的单个简单路径段。符号链接绝不会
					// 被跟随到登录根目录之外。
					if name == "." || name == ".." || path.Base(name) != name || validName(name) != nil || entry.Mode()&os.ModeSymlink != 0 {
						continue
					}
					remote := path.Join(current, name)
					switch {
					case entry.IsDir():
						next = append(next, remote)
					case entry.Mode().IsRegular():
						if strings.HasSuffix(name, ".part") {
							continue
						}
						rel, ok := ftpRel(root, remote)
						if !ok || rel == "" {
							continue
						}
						out = append(out, Object{Name: rel, Size: entry.Size()})
					}
				}
			}
			level = next
		}
		return nil
	})
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, err
}
