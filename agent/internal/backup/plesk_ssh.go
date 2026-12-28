package backup

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"strconv"
	"strings"
	"time"

	"golang.org/x/crypto/ssh"
)

// sshRemote 通过一条 SSH 连接在服务器上运行命令。非 root 用户将通过
// 免密码 sudo 执行这些命令。
type sshRemote struct {
	c    *ssh.Client
	sudo bool
	stop chan struct{}
}

// dialSSH 使用密码登录，或在没有密码时使用 agent 自身的密钥登录。
// 未提供 HostKey 时接受任意密钥（并将其返回）；提供了 HostKey 时只接受
// 该密钥。
func (m *Manager) dialSSH(ctx context.Context, c PleskConn) (remote, string, error) {
	var auth []ssh.AuthMethod
	if c.Password != "" {
		pw := c.Password
		auth = append(auth, ssh.Password(pw), ssh.KeyboardInteractive(func(_, _ string, qs []string, _ []bool) ([]string, error) {
			out := make([]string, len(qs))
			for i := range qs {
				out[i] = pw
			}
			return out, nil
		}))
	} else {
		if _, err := m.PublicKey(); err != nil {
			return nil, "", opError(err)
		}
		b, err := os.ReadFile(m.h.Path(keyFile))
		if err != nil {
			return nil, "", opError(err)
		}
		signer, err := ssh.ParsePrivateKey(b)
		if err != nil {
			return nil, "", opError(err)
		}
		auth = append(auth, ssh.PublicKeys(signer))
	}
	return dialSSH(ctx, c, auth)
}

var errHostKeyChanged = errors.New("the server's host key changed since it was first connected to; connect again if this is expected")

func dialSSH(ctx context.Context, c PleskConn, auth []ssh.AuthMethod) (remote, string, error) {
	var seen string
	cfg := &ssh.ClientConfig{
		User: c.User,
		Auth: auth,
		HostKeyCallback: func(_ string, _ net.Addr, key ssh.PublicKey) error {
			seen = strings.TrimSpace(string(ssh.MarshalAuthorizedKey(key)))
			if c.HostKey != "" {
				want, err := parseHostKey(c.HostKey)
				if err != nil || !bytes.Equal(want.Marshal(), key.Marshal()) {
					return errHostKeyChanged
				}
			}
			return nil
		},
		Timeout: 20 * time.Second,
	}
	if c.HostKey != "" {
		if k, err := parseHostKey(c.HostKey); err == nil {
			cfg.HostKeyAlgorithms = hostKeyAlgorithms(k.Type())
		}
	}
	addr := net.JoinHostPort(c.Host, strconv.Itoa(c.Port))
	d := net.Dialer{Timeout: 20 * time.Second}
	conn, err := d.DialContext(ctx, "tcp", addr)
	if err != nil {
		return nil, "", invalid("could not reach %s over SSH: %s", addr, shortNetError(err))
	}
	// 握手过程同样有超时限制。
	_ = conn.SetDeadline(time.Now().Add(30 * time.Second))
	cc, chans, reqs, err := ssh.NewClientConn(conn, addr, cfg)
	if err != nil {
		conn.Close()
		switch {
		case errors.Is(err, errHostKeyChanged):
			return nil, "", invalid("%s", errHostKeyChanged)
		case strings.Contains(err.Error(), "unable to authenticate"):
			if c.Password != "" {
				return nil, "", invalid("the server refused the user name or password")
			}
			return nil, "", invalid("the server refused Cpx's key: add it to the user's ~/.ssh/authorized_keys")
		}
		return nil, "", invalid("could not sign in to %s over SSH: %s", addr, shortNetError(err))
	}
	_ = conn.SetDeadline(time.Time{})
	r := &sshRemote{c: ssh.NewClient(cc, chans, reqs), stop: make(chan struct{})}
	go r.keepAlive()
	var uid bytes.Buffer
	if err := r.run(ctx, "id -u", &uid); err != nil {
		r.close()
		return nil, "", opError(fmt.Errorf("the server did not answer: %w", err))
	}
	if strings.TrimSpace(uid.String()) != "0" {
		if err := r.run(ctx, "sudo -n true", io.Discard); err != nil {
			r.close()
			return nil, "", invalid("%s is not root and cannot use sudo without a password; sign in as root", c.User)
		}
		r.sudo = true
	}
	return r, seen, nil
}

// hostKeyAlgorithms 返回向服务器请求类型为 t 的密钥时使用的算法。
func hostKeyAlgorithms(t string) []string {
	if t == ssh.KeyAlgoRSA {
		return []string{ssh.KeyAlgoRSASHA512, ssh.KeyAlgoRSASHA256, ssh.KeyAlgoRSA}
	}
	return []string{t}
}

func shortNetError(err error) string {
	s := err.Error()
	if i := strings.LastIndex(s, ": "); i >= 0 && i+2 < len(s) {
		return s[i+2:]
	}
	return s
}

func (r *sshRemote) keepAlive() {
	t := time.NewTicker(30 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-r.stop:
			return
		case <-t.C:
			if _, _, err := r.c.SendRequest("keepalive@openssh.com", true, nil); err != nil {
				return
			}
		}
	}
}

func (r *sshRemote) run(ctx context.Context, cmd string, w io.Writer) error {
	s, err := r.c.NewSession()
	if err != nil {
		return err
	}
	defer s.Close()
	if r.sudo {
		cmd = "sudo -n sh -c " + shellQuote(cmd)
	}
	var stderr tailBuffer
	s.Stdout = w
	s.Stderr = &stderr
	done := make(chan error, 1)
	go func() { done <- s.Run(cmd) }()
	select {
	case <-ctx.Done():
		_ = s.Signal(ssh.SIGKILL)
		s.Close()
		return ctx.Err()
	case err := <-done:
		if err != nil {
			if line := stderr.lastLine(); line != "" {
				return fmt.Errorf("%s (%w)", line, err)
			}
			return err
		}
		return nil
	}
}

func (r *sshRemote) close() {
	select {
	case <-r.stop:
	default:
		close(r.stop)
	}
	r.c.Close()
}

// tailBuffer 保留最后写入的 4 KiB 内容。
type tailBuffer struct{ b []byte }

func (t *tailBuffer) Write(p []byte) (int, error) {
	t.b = append(t.b, p...)
	if len(t.b) > 4096 {
		t.b = t.b[len(t.b)-4096:]
	}
	return len(p), nil
}

func (t *tailBuffer) lastLine() string {
	lines := strings.Split(strings.TrimSpace(string(t.b)), "\n")
	return strings.TrimSpace(lines[len(lines)-1])
}
