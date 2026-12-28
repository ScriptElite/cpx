package component

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"text/template"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// 使用 Redis 的每个应用都会有自己的实例：每个站点一个
// Redis 服务器，以站点用户身份在 127.0.0.1 上运行，并带
// 密码。应用之间从不共享键，FLUSHDB 只会清空各自的
// 数据，实时监控会把该实例的 CPU 和内存计入
// 该站点（单元 cpx-redis-<domain>）。

// RedisSpec 是站点的 Redis 实例。
type RedisSpec struct {
	Domain   string `json:"domain"`
	User     string `json:"user"`
	Port     int    `json:"port"`
	Password string `json:"password"`
	// MaxMemoryMB 限制内存中保留的数据量；达到上限时写入会失败
	// （不会淘汰任何数据，因此排队的任务永不丢失）。
	MaxMemoryMB int `json:"max_memory_mb"`
}

// RedisResult 描述已应用的实例。
type RedisResult struct {
	Unit    string `json:"unit"`
	Port    int    `json:"port"`
	Changed bool   `json:"changed"`
}

var redisPasswordRe = regexp.MustCompile(`^[A-Za-z0-9]{16,128}$`)

// DefaultRedisMemory 是未指定时实例的内存上限。
const DefaultRedisMemory = 128

func redisUnit(domain string) string     { return "cpx-redis-" + domain + ".service" }
func redisConf(domain string) string     { return redisDir + "/" + domain + ".conf" }
func redisData(domain string) string     { return "/var/lib/cpx/redis/" + domain }
func redisUnitFile(domain string) string { return "/etc/systemd/system/" + redisUnit(domain) }

var redisConfTmpl = template.Must(template.New("redis").Parse(`# {{.Marker}}. Manual changes are overwritten.
# Redis for {{.Domain}} (user {{.User}}).
bind 127.0.0.1
port {{.Port}}
protected-mode yes
requirepass "{{.Password}}"
daemonize no
supervised no
logfile ""
dir {{.Data}}
dbfilename dump.rdb
save 300 10
save 60 10000
appendonly no
maxmemory {{.MaxMemoryMB}}mb
maxmemory-policy noeviction
databases 16
`))

var redisUnitTmpl = template.Must(template.New("unit").Parse(`# {{.Marker}}. Manual changes are overwritten.
[Unit]
Description=Redis for {{.Domain}} (Cpx)
After=network.target

[Service]
User={{.User}}
Group={{.User}}
ExecStart=/usr/bin/redis-server {{.Conf}}
Restart=on-failure
RestartSec=2
UMask=0077
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=full
ProtectHome=yes
ReadWritePaths={{.Data}}

[Install]
WantedBy=multi-user.target
`))

// ApplyRedis 创建或更新站点的 Redis 实例并启动它。
// Redis 不接受的变化会被回滚。
func (m *Manager) ApplyRedis(ctx context.Context, spec RedisSpec) (res RedisResult, err error) {
	if err := site.ValidateDomain(spec.Domain); err != nil {
		return res, err
	}
	if err := site.ValidateUser(spec.User); err != nil {
		return res, err
	}
	if spec.Port < 1024 || spec.Port > 65535 {
		return res, invalid("port must be between 1024 and 65535")
	}
	if !redisPasswordRe.MatchString(spec.Password) {
		return res, invalid("password must be 16-128 letters and digits")
	}
	if spec.MaxMemoryMB == 0 {
		spec.MaxMemoryMB = DefaultRedisMemory
	}
	if spec.MaxMemoryMB < 16 || spec.MaxMemoryMB > 8192 {
		return res, invalid("max_memory_mb must be between 16 and 8192")
	}
	if !m.comps["redis"].isInstalled(m) {
		return res, invalid("%s", i18n.T(ctx, "Redis is not installed; install it from Software first"))
	}
	u, err := m.h.LookupUser(spec.User)
	if err != nil {
		return res, invalid("user %q does not exist", spec.User)
	}
	if other := m.redisOnPort(spec.Port); other != "" && other != spec.Domain {
		return res, invalid("port %d is used by the Redis of %s", spec.Port, other)
	}

	m.rmu.Lock()
	defer m.rmu.Unlock()
	t := txn.New(m.h)
	defer func() {
		if err != nil {
			bg := context.WithoutCancel(ctx)
			_ = t.Rollback(bg)
			_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
			if m.exists(redisUnitFile(spec.Domain)) {
				_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"restart", redisUnit(spec.Domain)}})
			} else {
				_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"stop", redisUnit(spec.Domain)}})
			}
			err = opError(err)
		}
	}()
	data := map[string]any{
		"Marker": txn.Marker, "Domain": spec.Domain, "User": spec.User, "Port": spec.Port,
		"Password": spec.Password, "MaxMemoryMB": spec.MaxMemoryMB, "Data": redisData(spec.Domain), "Conf": redisConf(spec.Domain),
	}
	for _, d := range []string{"/var/lib/cpx", "/var/lib/cpx/redis"} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return res, err
		}
	}
	if err := t.RootDir(redisData(spec.Domain), 0o700, u.UID, u.GID); err != nil {
		return res, err
	}
	oldConf, _ := os.ReadFile(m.h.Path(redisConf(spec.Domain)))
	oldUnit, _ := os.ReadFile(m.h.Path(redisUnitFile(spec.Domain)))
	newConf, newUnit := render(redisConfTmpl, data), render(redisUnitTmpl, data)
	// 只有内存限制发生变化（优化）：运行中的实例
	// 会立即采用，无需重启。
	live := oldConf != nil && string(oldConf) != string(newConf) && string(oldUnit) == string(newUnit) &&
		redisMaxMemoryRe.ReplaceAllString(string(oldConf), "") == redisMaxMemoryRe.ReplaceAllString(string(newConf), "")
	if err := t.WriteFileMode(redisConf(spec.Domain), newConf, 0o640, 0, u.GID); err != nil {
		return res, err
	}
	if err := t.WriteFile(redisUnitFile(spec.Domain), newUnit); err != nil {
		return res, err
	}
	res = RedisResult{Unit: redisUnit(spec.Domain), Port: spec.Port, Changed: t.Changed}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}}); err != nil {
		return res, err
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"enable", redisUnit(spec.Domain)}}); err != nil {
		return res, err
	}
	verb := "start"
	if t.Changed && !(live && m.setRedisMemory(ctx, spec)) {
		verb = "restart"
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, redisUnit(spec.Domain)}}); err != nil {
		return res, fmt.Errorf("%s did not start (see journalctl -u %s): %w", redisUnit(spec.Domain), redisUnit(spec.Domain), err)
	}
	if err := m.pingRedis(ctx, spec.Port, spec.Password); err != nil {
		return res, err
	}
	return res, nil
}

var redisMaxMemoryRe = regexp.MustCompile(`(?m)^maxmemory \d+mb$`)

// setRedisMemory 设置运行中实例的内存限制；当它
// 无响应时返回 false（此时调用方改为重启它）。
func (m *Manager) setRedisMemory(ctx context.Context, spec RedisSpec) bool {
	if m.sim {
		return true
	}
	out, err := m.h.Run(ctx, host.Command{Name: "redis-cli", Args: []string{"-h", "127.0.0.1", "-p", fmt.Sprint(spec.Port), "--no-auth-warning", "CONFIG", "SET", "maxmemory", fmt.Sprintf("%dmb", spec.MaxMemoryMB)},
		Env: []string{"REDISCLI_AUTH=" + spec.Password}})
	return err == nil && strings.TrimSpace(out) == "OK"
}

// pingRedis 等待实例有响应。
func (m *Manager) pingRedis(ctx context.Context, port int, password string) error {
	if m.sim {
		return nil
	}
	var err error
	for i := 0; i < 20; i++ {
		var out string
		out, err = m.h.Run(ctx, host.Command{Name: "redis-cli", Args: []string{"-h", "127.0.0.1", "-p", fmt.Sprint(port), "--no-auth-warning", "ping"}, Env: []string{"REDISCLI_AUTH=" + password}})
		if err == nil && strings.TrimSpace(out) == "PONG" {
			return nil
		}
		if err == nil {
			err = fmt.Errorf("redis answered %q", strings.TrimSpace(out))
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(500 * time.Millisecond):
		}
	}
	return fmt.Errorf("redis on port %d does not answer: %w", port, err)
}

// RemoveRedis 停止站点的实例，并连同数据一起删除。
func (m *Manager) RemoveRedis(ctx context.Context, domain string) (bool, error) {
	if err := site.ValidateDomain(domain); err != nil {
		return false, err
	}
	m.rmu.Lock()
	defer m.rmu.Unlock()
	if !m.exists(redisUnitFile(domain)) && !m.exists(redisConf(domain)) {
		return false, nil
	}
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", redisUnit(domain)}})
	t := txn.New(m.h)
	if err := t.RemoveFile(redisUnitFile(domain)); err != nil {
		return false, opError(err)
	}
	if err := t.RemoveFile(redisConf(domain)); err != nil {
		return false, opError(err)
	}
	if err := os.RemoveAll(m.h.Path(redisData(domain))); err != nil {
		return false, opError(err)
	}
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
	return true, nil
}

// redisInstances 列出拥有 Redis 实例的站点。
func (m *Manager) redisInstances() []string {
	files, _ := filepath.Glob(m.h.Path("/etc/systemd/system/cpx-redis-*.service"))
	var out []string
	for _, f := range files {
		out = append(out, strings.TrimSuffix(strings.TrimPrefix(filepath.Base(f), "cpx-redis-"), ".service"))
	}
	sort.Strings(out)
	return out
}

// redisOnPort 返回实例监听 port 的站点。
func (m *Manager) redisOnPort(port int) string {
	want := fmt.Sprintf("\nport %d\n", port)
	for _, d := range m.redisInstances() {
		data, err := os.ReadFile(m.h.Path(redisConf(d)))
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if strings.Contains(string(data), want) {
			return d
		}
	}
	return ""
}

func render(t *template.Template, data any) []byte {
	var b strings.Builder
	if err := t.Execute(&b, data); err != nil {
		panic(err)
	}
	return []byte(b.String())
}

// StopRedisForRename 停止名为 from 的站点的 Redis 实例，
// 并移除其单元和配置，但保留数据。它返回
// 随站点一起移动的数据目录；面板会在站点新名称下
// 重新启动该实例（redis.apply，使用相同端口和密码）。
func (m *Manager) StopRedisForRename(ctx context.Context, from, to string) ([][2]string, error) {
	m.rmu.Lock()
	defer m.rmu.Unlock()
	if !m.exists(redisUnitFile(from)) && !m.exists(redisConf(from)) {
		return [][2]string{{redisData(from), redisData(to)}}, nil
	}
	// Redis 在停止时会把数据写入磁盘（save 已开启）。
	if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", redisUnit(from)}}); err != nil {
		return nil, opError(err)
	}
	t := txn.New(m.h)
	if err := t.RemoveFile(redisUnitFile(from)); err != nil {
		return nil, opError(err)
	}
	if err := t.RemoveFile(redisConf(from)); err != nil {
		return nil, opError(err)
	}
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
	return [][2]string{{redisData(from), redisData(to)}}, nil
}
