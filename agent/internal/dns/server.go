package dns

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"text/template"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/tuning"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// instance 是 PowerDNS 虚拟实例名；systemd 以
	// pdns@cpx 运行它，且它只读取 /etc/powerdns/pdns-cpx.conf，因此
	// 发行版的 pdns.conf 和 pdns.d/ 永远不会被触碰。
	instance   = "cpx"
	unit       = "pdns@" + instance
	configPath = "/etc/powerdns/pdns-cpx.conf"
	pdnsBinary = "/usr/sbin/pdns_server"
	lmdbModule = "/usr/lib/*/pdns/liblmdbbackend.so"
	apiAddress = "127.0.0.1"
	apiPort    = "8081"

	resolvConf     = "/etc/resolv.conf"
	resolvedDropIn = "/etc/systemd/resolved.conf.d/cpx-dns.conf"
	resolvedUplink = "/run/systemd/resolve/resolv.conf"
)

// Packages 是 Setup 安装的 Ubuntu 软件包。
var Packages = []string{"pdns-server", "pdns-backend-lmdb"}

var configTmpl = template.Must(template.New("pdns").Parse(`# {{.Marker}}. Manual changes are overwritten.
# PowerDNS Authoritative instance for Cpx (pdns@cpx.service).
launch=lmdb
lmdb-filename=/var/lib/powerdns/cpx.lmdb
lmdb-sync-mode=sync

local-address={{.Listen}}
local-port=53

# Zones are changed only through the API, which listens on loopback.
api=yes
api-key={{.APIKey}}
webserver=yes
webserver-address={{.APIAddress}}
webserver-port={{.APIPort}}
webserver-allow-from=127.0.0.1,::1

# Secondary name servers are set on the panel's Server DNS settings page;
# caching and query logging on its Services page.
{{- range .Tuning}}
{{index . 0}}={{index . 1}}
{{- end}}
version-string=anonymous
security-poll-suffix=
`))

var resolvedTmpl = []byte(`# ` + txn.Marker + `. Manual changes are overwritten.
# PowerDNS answers on port 53 for the whole server, so the local stub
# resolver on 127.0.0.53:53 is turned off. systemd-resolved still resolves
# for this host through /run/systemd/resolve/resolv.conf.
[Resolve]
DNSStubListener=no
`)

// Status 描述 DNS 服务器。
type Status struct {
	Installed  bool   `json:"installed"`
	Configured bool   `json:"configured"`
	Running    bool   `json:"running"`
	Version    string `json:"version,omitempty"`
	Error      string `json:"error,omitempty"`
}

// Status 报告 PowerDNS 是否已安装、已设置并正在应答。
func (m *Manager) Status(ctx context.Context) Status {
	st := Status{Installed: m.packagesInstalled()}
	b, err := m.backend()
	if errors.Is(err, ErrNotSetUp) {
		return st
	}
	if err != nil {
		st.Error = err.Error()
		return st
	}
	st.Configured = true
	ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	v, err := b.Version(ctx)
	if err != nil {
		st.Error = err.Error()
		return st
	}
	st.Running, st.Version = true, v
	return st
}

// SetupResult 描述 Setup 所做的操作。
type SetupResult struct {
	Installed bool   `json:"installed"`
	Changed   bool   `json:"changed"`
	Version   string `json:"version"`
}

// Setup 在缺失时安装 PowerDNS，写入 Cpx 实例的
// 配置并启动它。再次运行会修复已停止或
// 已更改的服务器。如果 PowerDNS 无法随更改启动，
// 配置更改会回滚；已安装的软件包保留。
func (m *Manager) Setup(ctx context.Context) (res SetupResult, err error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	t := txn.New(m.h)
	resolvedChanged := false
	defer func() {
		if err == nil {
			return
		}
		bg := context.WithoutCancel(ctx)
		if rbErr := t.Rollback(bg); rbErr != nil {
			err = fmt.Errorf("%w (rollback also failed: %v)", err, rbErr)
		}
		if resolvedChanged {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", "systemd-resolved"}})
		}
		if _, statErr := os.Stat(m.h.Path(configPath)); statErr == nil {
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", unit}})
		}
		var v *ValidationError
		if !errors.As(err, &v) {
			err = &OperationError{err}
		}
	}()

	if !m.packagesInstalled() {
		if err := m.install(ctx); err != nil {
			return SetupResult{}, err
		}
		res.Installed = true
	}
	pdns, err := m.h.LookupUser("pdns")
	if err != nil {
		return SetupResult{}, fmt.Errorf("pdns account: %w", err)
	}

	// 自带实例（bind 后端、空）会占用 53 端口。
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", "pdns.service"}})

	// 从 systemd-resolved 的 stub 监听器释放 53 端口。
	if target, err := os.Readlink(m.h.Path(resolvConf)); err == nil && strings.HasSuffix(target, "stub-resolv.conf") {
		// 没有 stub 时，本服务器通过 resolved 自身所用的服务器
		// 查询名称。若未列出任何服务器，每次查询都会落到
		// PowerDNS，而它只应答自己的区域。
		if !hasNameserver(m.h.Path(resolvedUplink)) {
			return SetupResult{}, fmt.Errorf("systemd-resolved lists no upstream DNS server in %s; turning off its local resolver would leave this server unable to look up other names. Add a DNS server to the network configuration (for example nameservers in netplan) and try again", resolvedUplink)
		}
		if err := t.RootDir(filepath.Dir(resolvedDropIn), 0o755, 0, 0); err != nil {
			return SetupResult{}, err
		}
		if err := t.WriteFile(resolvedDropIn, resolvedTmpl); err != nil {
			return SetupResult{}, err
		}
		if err := t.ReplaceSymlink(resolvedUplink, resolvConf); err != nil {
			return SetupResult{}, err
		}
		resolvedChanged = true
	}

	key, err := m.apiKey()
	if err != nil {
		return SetupResult{}, err
	}
	listen := "0.0.0.0"
	if m.hasIPv6() {
		listen += ", ::"
	}
	var conf bytes.Buffer
	if err := configTmpl.Execute(&conf, map[string]any{
		"Marker": txn.Marker, "Listen": listen, "APIKey": key, "APIAddress": apiAddress, "APIPort": apiPort,
		"Tuning": tuning.PowerDNSLines(tuning.Load(m.h).PowerDNS),
	}); err != nil {
		return SetupResult{}, err
	}
	if err := t.WriteFileMode(configPath, conf.Bytes(), 0o640, 0, pdns.GID); err != nil {
		return SetupResult{}, err
	}
	res.Changed = t.Changed || res.Installed

	b := m.newBackend(APIConfig{URL: "http://" + apiAddress + ":" + apiPort, Key: key})
	if !t.Changed {
		// 没有要更改的内容；只需确保服务器已启动。
		if v, err := b.Version(ctx); err == nil {
			res.Version = v
			return res, nil
		}
		res.Changed = true
	}

	if _, err := m.h.Run(ctx, host.Command{Name: pdnsBinary, Args: []string{"--config-name=" + instance, "--config=check"}}); err != nil {
		return SetupResult{}, fmt.Errorf("PowerDNS rejected the configuration: %w", err)
	}
	if resolvedChanged {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"restart", "systemd-resolved"}}); err != nil {
			return SetupResult{}, err
		}
		// Go 程序（包括本 agent）仅通过修改时间察觉
		// resolv.conf 的变化。resolved 会在同一瞬间写入 stub 和
		// uplink 文件，因此 Go 程序会继续
		// 询问 127.0.0.53，而 PowerDNS 现在会拒绝其他名称。
		now := time.Now()
		_ = os.Chtimes(m.h.Path(resolvedUplink), now, now)
	}
	for _, args := range [][]string{{"enable", unit}, {"restart", unit}} {
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: args}); err != nil {
			return SetupResult{}, err
		}
	}
	v, err := m.waitForAPI(ctx, b)
	if err != nil {
		return SetupResult{}, err
	}
	res.Version = v
	return res, nil
}

// install 安装 PowerDNS 软件包，第一次尝试失败时
// 刷新一次软件包列表。
func (m *Manager) install(ctx context.Context) error {
	env := []string{"DEBIAN_FRONTEND=noninteractive"}
	inst := host.Command{Name: "apt-get", Args: append([]string{"install", "-y", "-q", "--no-install-recommends"}, Packages...), Env: env}
	if _, err := m.h.Run(ctx, inst); err == nil {
		return nil
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"update", "-q"}, Env: env}); err != nil {
		return fmt.Errorf("installing PowerDNS: %w", err)
	}
	if _, err := m.h.Run(ctx, inst); err != nil {
		return fmt.Errorf("installing PowerDNS: %w", err)
	}
	return nil
}

func (m *Manager) packagesInstalled() bool {
	if _, err := os.Stat(m.h.Path(pdnsBinary)); err != nil {
		return false
	}
	found, _ := filepath.Glob(m.h.Path(lmdbModule))
	return len(found) > 0
}

// waitForAPI 轮询 PowerDNS，直到它应答或 apiWait 过去。
func (m *Manager) waitForAPI(ctx context.Context, b Backend) (string, error) {
	deadline := time.Now().Add(m.apiWait)
	for {
		c, cancel := context.WithTimeout(ctx, 2*time.Second)
		v, err := b.Version(c)
		cancel()
		if err == nil {
			return v, nil
		}
		if time.Now().After(deadline) {
			return "", fmt.Errorf("PowerDNS did not start (see journalctl -u %s): %w", unit, err)
		}
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(300 * time.Millisecond):
		}
	}
}

// apiKey 从当前配置返回密钥，或返回一个新密钥。
func (m *Manager) apiKey() (string, error) {
	if cfg, err := m.readConfig(); err == nil && cfg.Key != "" {
		return cfg.Key, nil
	}
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

// readConfig 从实例配置读取 API 地址和密钥。
func (m *Manager) readConfig() (APIConfig, error) {
	data, err := os.ReadFile(m.h.Path(configPath))
	if errors.Is(err, os.ErrNotExist) {
		return APIConfig{}, ErrNotSetUp
	}
	if err != nil {
		return APIConfig{}, err
	}
	addr, port, key := apiAddress, apiPort, ""
	s := bufio.NewScanner(bytes.NewReader(data))
	for s.Scan() {
		k, v, ok := strings.Cut(s.Text(), "=")
		if !ok {
			continue
		}
		switch strings.TrimSpace(k) {
		case "api-key":
			key = strings.TrimSpace(v)
		case "webserver-address":
			addr = strings.TrimSpace(v)
		case "webserver-port":
			port = strings.TrimSpace(v)
		}
	}
	return APIConfig{URL: "http://" + addr + ":" + port, Key: key}, nil
}

// hasIPv6 报告内核是否有 IPv6；在没有它时要求监听 ::
// PowerDNS 会拒绝启动。
func (m *Manager) hasIPv6() bool {
	_, err := os.Stat(m.h.Path("/proc/net/if_inet6"))
	return err == nil
}

// hasNameserver 报告 path 处的 resolv.conf 文件是否列出了
// 名称服务器。
func hasNameserver(path string) bool {
	f, err := os.Open(path)
	if err != nil {
		return false
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		if fields := strings.Fields(sc.Text()); len(fields) >= 2 && fields[0] == "nameserver" {
			return true
		}
	}
	return false
}
