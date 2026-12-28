// Package terminal 提供 SSH 终端：在面板中、在浏览器里运行站点用户的
// shell。
//
// 面板通过 RPC（terminal.open）请求会话并获得一张票据：一个只能使用
// 一次的随机令牌，须在 TicketTTL 内、从打开面板时的地址使用。随后
// 浏览器向 cpx-web 的 /terminal/socket 建立 WebSocket，Nginx 将其
// 转交到本包自己的 Unix 套接字（Socket）。令牌用于选定会话，agent 以
// 该用户身份、在站点目录中、于新的伪终端上启动其登录 shell。不会以
// root 运行任何东西，也不经过 sshd。
//
// 只有拥有 shell 的账户（SSH 访问权限为 "SFTP and shell"，属于组
// cpx-shell）才能获得会话。浏览器离开、无输入达到空闲上限、达到时间
// 上限、面板关闭或 shell 退出时，会话结束。输入内容不会被记录；
// 会话的开始与结束会写入日志（journal）并保留供面板查看。
package terminal

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

const (
	// Socket 是 cpx-web 的 /terminal/socket 转交到的位置。
	Socket = "/run/cpx-agent/terminal.sock"
	// Path 是浏览器在面板端口上打开的地址。
	Path = "/terminal/socket"

	// TicketTTL 是票据等待浏览器的时长。
	TicketTTL = 60 * time.Second
	// DefaultIdle 和 DefaultMax 是面板未发送限制时使用的上限。
	DefaultIdle = 15 * time.Minute
	DefaultMax  = 2 * time.Hour
	// DefaultSessions 限制服务器上同时打开的会话数。
	DefaultSessions = 5
	// keepEnded 是 List 仍会显示的已结束会话数量。
	keepEnded = 50

	// groupShell 是拥有 shell 的站点用户所属的组（包 ftp）。
	groupShell = "cpx-shell"
)

// ErrLimit 在已打开 MaxSessions 个会话时拒绝新会话。
var ErrLimit = errors.New("too many terminal sessions are open")

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个在服务器上执行失败的合法请求。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// OpenSpec 用于请求一个会话。
type OpenSpec struct {
	// User 是站点的系统账户；Dir 是 shell 启动所在
	// 的目录（站点目录），位于该用户的主目录内。
	User string `json:"user"`
	Dir  string `json:"dir"`
	// Site、Actor 和 IP 用于日志和 List 中描述会话：
	// 站点域名、谁打开了它以及从哪里打开。若给出了 IP，
	// 票据只能从该地址使用。
	Site  string `json:"site"`
	Actor string `json:"actor"`
	IP    string `json:"ip"`
	// IdleMinutes 和 MaxMinutes 会覆盖 DefaultIdle 和 DefaultMax。
	IdleMinutes int `json:"idle_minutes"`
	MaxMinutes  int `json:"max_minutes"`
}

// Ticket 让浏览器连接一次。
type Ticket struct {
	ID      string    `json:"id"`
	Token   string    `json:"token"`
	Path    string    `json:"path"`
	Expires time.Time `json:"expires"`
	Idle    int       `json:"idle_seconds"`
	Max     int       `json:"max_seconds"`
}

// Session 是 List 所展示的会话。
type Session struct {
	ID      string     `json:"id"`
	User    string     `json:"user"`
	Site    string     `json:"site"`
	Actor   string     `json:"actor"`
	IP      string     `json:"ip"`
	State   string     `json:"state"` // waiting、open、ended
	Created time.Time  `json:"created"`
	Started *time.Time `json:"started,omitempty"`
	Ended   *time.Time `json:"ended,omitempty"`
	// Reason 说明结束原因：left、idle、limit、closed、exited、
	// expired、failed、stopped。
	Reason string `json:"reason,omitempty"`
}

type session struct {
	Session
	token     string
	dir       string
	idle, max time.Duration
	stop      chan string // 来自 Close 的原因
	once      sync.Once
}

// Manager 保存会话。零值不可用；请使用
// NewManager。
type Manager struct {
	h host.Host
	// Demo 改为运行 agent 自身用户的 shell（试运行 agent），在
	// 模拟的主目录中，以便截图和测试拥有真实的终端。
	Demo bool
	Log  *slog.Logger
	// MaxSessions 限制同时处于等待或打开状态的会话数。
	MaxSessions int
	now         func() time.Time

	mu       sync.Mutex
	sessions map[string]*session
	wg       sync.WaitGroup
	// socket 和 group 来自 Listen，供 ownSocket 使用。
	socket, group string
	owned         bool
}

func NewManager(h host.Host) *Manager {
	return &Manager{h: h, MaxSessions: DefaultSessions, now: time.Now, sessions: map[string]*session{}, Log: slog.New(slog.NewTextHandler(io.Discard, nil))}
}

var userName = regexp.MustCompile(`^[a-z_][a-z0-9_-]{0,31}$`)

func randomHex(n int) string {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		panic(err)
	}
	return hex.EncodeToString(b)
}

func minutes(n int, def time.Duration, lo, hi int) (time.Duration, error) {
	if n == 0 {
		return def, nil
	}
	if n < lo || n > hi {
		return 0, invalid("limit must be between %d and %d minutes", lo, hi)
	}
	return time.Duration(n) * time.Minute, nil
}

// shellAccount 检查 name 是否为拥有 shell 的站点用户，
// 并返回它。
func (m *Manager) shellAccount(name string) (host.User, error) {
	if !userName.MatchString(name) {
		return host.User{}, invalid("invalid user name %q", name)
	}
	u, err := m.h.LookupUser(name)
	if err != nil {
		return host.User{}, invalid("user %s does not exist", name)
	}
	if u.UID < 1000 || u.UID == 65534 {
		return host.User{}, invalid("user %s is not a site user", name)
	}
	if !m.inGroup(name, groupShell) {
		return host.User{}, invalid("user %s has no shell access (SSH access is not \"SFTP and shell\")", name)
	}
	if base := filepath.Base(u.Shell); u.Shell == "" || base == "nologin" || base == "false" {
		return host.User{}, invalid("user %s has no shell access", name)
	}
	return u, nil
}

// inGroup 读取 /etc/group：主机所见的账户数据库。
func (m *Manager) inGroup(name, group string) bool {
	data, err := os.ReadFile(m.h.Path("/etc/group"))
	if err != nil {
		return false
	}
	for _, line := range strings.Split(string(data), "\n") {
		f := strings.Split(line, ":")
		if len(f) == 4 && f[0] == group {
			return slices.Contains(strings.Split(f[3], ","), name)
		}
	}
	return false
}

// ownSocketLocked 把套接字交给 Web 服务器所属的组。该账户
// 只能在 agent 启动后创建（新服务器上的 panel.setup），
// 因此每次 Open 都会重试，直到成功。
func (m *Manager) ownSocketLocked() {
	if m.owned || m.socket == "" || m.group == "" {
		return
	}
	g, err := user.LookupGroup(m.group)
	if err != nil {
		return
	}
	gid, _ := strconv.Atoi(g.Gid)
	if err := os.Chown(m.socket, 0, gid); err != nil {
		m.Log.Error("terminal socket", "err", err)
		return
	}
	m.owned = true
}

// Open 检查账户，并为新会话返回一张票据。
func (m *Manager) Open(_ context.Context, spec OpenSpec) (Ticket, error) {
	u, err := m.shellAccount(spec.User)
	if err != nil {
		return Ticket{}, err
	}
	dir := filepath.Clean("/" + spec.Dir)
	if spec.Dir == "" {
		dir = u.Home
	}
	if dir != u.Home && !strings.HasPrefix(dir, strings.TrimSuffix(u.Home, "/")+"/") {
		return Ticket{}, invalid("folder %s is outside the home of %s", dir, u.Name)
	}
	if spec.IP != "" {
		if _, err := netip.ParseAddr(spec.IP); err != nil {
			return Ticket{}, invalid("invalid IP address %q", spec.IP)
		}
	}
	idle, err := minutes(spec.IdleMinutes, DefaultIdle, 1, 240)
	if err != nil {
		return Ticket{}, err
	}
	max, err := minutes(spec.MaxMinutes, DefaultMax, 5, 720)
	if err != nil {
		return Ticket{}, err
	}

	m.mu.Lock()
	defer m.mu.Unlock()
	m.ownSocketLocked()
	m.sweepLocked()
	active := 0
	for _, s := range m.sessions {
		if s.State != "ended" {
			active++
		}
	}
	if m.MaxSessions > 0 && active >= m.MaxSessions {
		return Ticket{}, ErrLimit
	}
	now := m.now()
	s := &session{
		Session: Session{ID: randomHex(8), User: u.Name, Site: limit(spec.Site, 253), Actor: limit(spec.Actor, 120), IP: spec.IP, State: "waiting", Created: now},
		token:   randomHex(32),
		dir:     dir,
		idle:    idle,
		max:     max,
		stop:    make(chan string, 1),
	}
	m.sessions[s.ID] = s
	return Ticket{ID: s.ID, Token: s.token, Path: Path, Expires: now.Add(TicketTTL), Idle: int(idle / time.Second), Max: int(max / time.Second)}, nil
}

func limit(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}

// sweepLocked 结束浏览器从未使用的票据，并遗忘最旧的
// 已结束会话。
func (m *Manager) sweepLocked() {
	now := m.now()
	var ended []*session
	for _, s := range m.sessions {
		if s.State == "waiting" && now.Sub(s.Created) > TicketTTL {
			m.endLocked(s, "expired")
		}
		if s.State == "ended" {
			ended = append(ended, s)
		}
	}
	if len(ended) > keepEnded {
		sort.Slice(ended, func(i, j int) bool { return ended[i].Ended.Before(*ended[j].Ended) })
		for _, s := range ended[:len(ended)-keepEnded] {
			delete(m.sessions, s.ID)
		}
	}
}

func (m *Manager) endLocked(s *session, reason string) {
	if s.State == "ended" {
		return
	}
	now := m.now()
	s.State, s.Ended, s.Reason, s.token = "ended", &now, reason, ""
}

// List 返回会话，最新的在前。
func (m *Manager) List(context.Context) []Session {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.sweepLocked()
	out := make([]Session, 0, len(m.sessions))
	for _, s := range m.sessions {
		out = append(out, s.Session)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Created.After(out[j].Created) })
	return out
}

// Get 返回一个会话。
func (m *Manager) Get(_ context.Context, id string) (Session, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.sweepLocked()
	s, ok := m.sessions[id]
	if !ok {
		return Session{}, invalid("no terminal session %q", id)
	}
	return s.Session, nil
}

// Close 结束一个会话；打开中的 shell 会收到 SIGHUP。关闭已结束或
// 未知的会话不算错误。
func (m *Manager) Close(_ context.Context, id string) (Session, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, ok := m.sessions[id]
	if !ok {
		return Session{}, nil
	}
	switch s.State {
	case "waiting":
		m.endLocked(s, "closed")
	case "open":
		select {
		case s.stop <- "closed":
		default:
		}
	}
	return s.Session, nil
}

// CloseUser 结束某个账户的所有会话，例如在其 shell 访问权限
// 被收回或站点被删除时。
func (m *Manager) CloseUser(ctx context.Context, name string) {
	m.mu.Lock()
	var ids []string
	for _, s := range m.sessions {
		if s.User == name && s.State != "ended" {
			ids = append(ids, s.ID)
		}
	}
	m.mu.Unlock()
	for _, id := range ids {
		_, _ = m.Close(ctx, id)
	}
}

// Listen 在 socket 上服务浏览器的连接，直到 ctx 结束；
// 组 group（Web 服务器的组）可以连接。
func (m *Manager) Listen(ctx context.Context, socket, group string) error {
	if err := os.MkdirAll(filepath.Dir(socket), 0o755); err != nil {
		return err
	}
	if err := os.Remove(socket); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	ln, err := net.Listen("unix", socket)
	if err != nil {
		return err
	}
	if err := os.Chmod(socket, 0o660); err != nil {
		ln.Close()
		return err
	}
	m.mu.Lock()
	m.socket, m.group = socket, group
	m.ownSocketLocked()
	m.mu.Unlock()
	srv := &http.Server{Handler: m, ReadHeaderTimeout: 10 * time.Second}
	go func() {
		<-ctx.Done()
		srv.Close()
		m.stopAll("stopped")
	}()
	err = srv.Serve(ln)
	if errors.Is(err, http.ErrServerClosed) {
		err = nil
	}
	m.wg.Wait()
	return err
}

func (m *Manager) stopAll(reason string) {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, s := range m.sessions {
		switch s.State {
		case "waiting":
			m.endLocked(s, reason)
		case "open":
			select {
			case s.stop <- reason:
			default:
			}
		}
	}
}

// claim 取出令牌所属的会话，且只取一次。
func (m *Manager) claim(token, ip string) (*session, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.sweepLocked()
	if len(token) != 64 {
		return nil, errors.New("invalid token")
	}
	for _, s := range m.sessions {
		if s.State != "waiting" || s.token == "" || !constantEqual(s.token, token) {
			continue
		}
		if s.IP != "" && ip != "" && !sameIP(s.IP, ip) {
			m.endLocked(s, "failed")
			return nil, errors.New("ticket used from another address")
		}
		now := m.now()
		s.State, s.Started, s.token = "open", &now, ""
		return s, nil
	}
	return nil, errors.New("unknown or used ticket")
}

func constantEqual(a, b string) bool {
	if len(a) != len(b) {
		return false
	}
	var v byte
	for i := 0; i < len(a); i++ {
		v |= a[i] ^ b[i]
	}
	return v == 0
}

func sameIP(a, b string) bool {
	x, err1 := netip.ParseAddr(a)
	y, err2 := netip.ParseAddr(b)
	return err1 == nil && err2 == nil && x.Unmap() == y.Unmap()
}

// control 是来自浏览器的文本消息。
type control struct {
	Type string `json:"t"`
	Cols int    `json:"cols"`
	Rows int    `json:"rows"`
}

// ServeHTTP 接收浏览器的 WebSocket。
func (m *Manager) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.URL.Path != Path {
		http.NotFound(w, r)
		return
	}
	if !sameOrigin(r) {
		http.Error(w, "forbidden", http.StatusForbidden)
		return
	}
	if !isUpgrade(r) {
		http.Error(w, "websocket expected", http.StatusBadRequest)
		return
	}
	s, err := m.claim(r.URL.Query().Get("token"), r.Header.Get("X-Real-IP"))
	if err != nil {
		m.Log.Warn("terminal refused", "err", err, "ip", r.Header.Get("X-Real-IP"))
		http.Error(w, "forbidden", http.StatusForbidden)
		return
	}
	cols, _ := strconv.Atoi(r.URL.Query().Get("cols"))
	rows, _ := strconv.Atoi(r.URL.Query().Get("rows"))
	conn, err := upgrade(w, r)
	if err != nil {
		m.finish(s, "failed")
		return
	}
	m.wg.Add(1)
	defer m.wg.Done()
	m.run(s, conn, clampSize(cols, 80, 20, 500), clampSize(rows, 24, 5, 200))
}

func clampSize(n, def, lo, hi int) int {
	if n == 0 {
		return def
	}
	return min(max(n, lo), hi)
}

func (m *Manager) finish(s *session, reason string) {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.endLocked(s, reason)
}

func sendJSON(c *wsConn, v any) {
	b, _ := json.Marshal(v)
	_ = c.write(opText, b)
}

// run 在 WebSocket 与新 shell 之间转发数据，直到其中一方结束。
func (m *Manager) run(s *session, conn *wsConn, cols, rows int) {
	reason := "failed"
	defer func() {
		m.finish(s, reason)
		var dur time.Duration
		if s.Started != nil {
			dur = m.now().Sub(*s.Started).Round(time.Second)
		}
		m.Log.Info("terminal closed", "id", s.ID, "user", s.User, "site", s.Site, "actor", s.Actor, "ip", s.IP, "reason", reason, "duration", dur.String())
	}()

	master, cmd, err := m.start(s, cols, rows)
	if err != nil {
		m.Log.Error("terminal shell did not start", "id", s.ID, "user", s.User, "err", err)
		sendJSON(conn, map[string]string{"t": "exit", "reason": "failed"})
		conn.close(1011, "shell did not start")
		return
	}
	m.Log.Info("terminal opened", "id", s.ID, "user", s.User, "site", s.Site, "actor", s.Actor, "ip", s.IP)
	sendJSON(conn, map[string]any{"t": "ready", "id": s.ID, "user": s.User, "idle": int(s.idle / time.Second), "max": int(s.max / time.Second)})

	done := make(chan string, 3)
	var lastInput syncTime
	lastInput.set(m.now())

	// shell → 浏览器。
	go func() {
		buf := make([]byte, 32<<10)
		for {
			n, err := master.Read(buf)
			if n > 0 {
				if werr := conn.write(opBinary, buf[:n]); werr != nil {
					done <- "left"
					return
				}
			}
			if err != nil {
				// EIO：占用该终端的所有进程都已消失。
				done <- "exited"
				return
			}
		}
	}()
	// 浏览器 → shell。
	go func() {
		for {
			op, data, err := conn.readMessage()
			if err != nil {
				done <- "left"
				return
			}
			if op == opBinary {
				lastInput.set(m.now())
				if _, err := master.Write(data); err != nil {
					done <- "exited"
					return
				}
				continue
			}
			var c control
			if json.Unmarshal(data, &c) != nil {
				continue
			}
			switch c.Type {
			case "resize":
				if c.Cols > 0 && c.Rows > 0 {
					_ = resize(master, clampSize(c.Cols, 80, 20, 500), clampSize(c.Rows, 24, 5, 200))
				}
			case "ping":
				lastInput.set(m.now())
			}
		}
	}()

	tick := time.NewTicker(time.Second)
	defer tick.Stop()
	pings := 0
	warned := false
loop:
	for {
		select {
		case reason = <-done:
			break loop
		case reason = <-s.stop:
			break loop
		case <-tick.C:
			now := m.now()
			if now.Sub(*s.Started) >= s.max {
				reason = "limit"
				break loop
			}
			idleFor := now.Sub(lastInput.get())
			if idleFor >= s.idle {
				reason = "idle"
				break loop
			}
			// 空闲上限前一分钟，页面会给出提示。
			if left := s.idle - idleFor; left <= time.Minute && !warned {
				warned = true
				sendJSON(conn, map[string]any{"t": "idle", "seconds": int(left / time.Second)})
			} else if left > time.Minute {
				warned = false
			}
			// 防止 Nginx 和代理断开空闲连接。
			if pings++; pings%25 == 0 {
				_ = conn.write(opPing, nil)
			}
		}
	}
	m.Log.Debug("terminal ending", "id", s.ID, "reason", reason)
	// 会话在浏览器得知之前就已结束，因此面板查看
	// 会话（terminal.get）时就能看到原因。
	m.finish(s, reason)
	if reason != "left" {
		sendJSON(conn, map[string]string{"t": "exit", "reason": reason})
	}
	conn.close(1000, reason)
	stopShell(cmd)
	master.Close()
}

// stopShell 像关闭的 SSH 连接那样挂断 shell 会话，
// 然后杀掉剩余部分。
func stopShell(cmd *exec.Cmd) {
	if cmd.Process == nil {
		return
	}
	pgid := cmd.Process.Pid
	_ = syscall.Kill(-pgid, syscall.SIGHUP)
	_ = syscall.Kill(-pgid, syscall.SIGCONT)
	exited := make(chan struct{})
	go func() {
		_ = cmd.Wait()
		close(exited)
	}()
	select {
	case <-exited:
	case <-time.After(3 * time.Second):
		_ = syscall.Kill(-pgid, syscall.SIGKILL)
		<-exited
	}
}

type syncTime struct {
	mu sync.Mutex
	t  time.Time
}

func (s *syncTime) set(t time.Time) { s.mu.Lock(); s.t = t; s.mu.Unlock() }
func (s *syncTime) get() time.Time  { s.mu.Lock(); defer s.mu.Unlock(); return s.t }

// start 在新的伪终端上运行登录 shell。
func (m *Manager) start(s *session, cols, rows int) (*os.File, *exec.Cmd, error) {
	u, err := m.shellAccount(s.User)
	if err != nil {
		return nil, nil, err
	}
	master, slave, err := openPTY()
	if err != nil {
		return nil, nil, &OperationError{err}
	}
	defer slave.Close()
	_ = resize(master, cols, rows)

	env := []string{"TERM=xterm-256color", "COLORTERM=truecolor", "LANG=C.UTF-8", "CPX_TERMINAL=1"}
	var cmd *exec.Cmd
	if m.Demo {
		// 试运行：由 agent 自身的账户扮演站点用户。
		home := m.h.Path(u.Home)
		dir := m.h.Path(s.dir)
		if st, err := os.Stat(dir); err != nil || !st.IsDir() {
			dir = home
		}
		if st, err := os.Stat(dir); err != nil || !st.IsDir() {
			dir = os.TempDir()
		}
		cmd = exec.Command("/bin/bash", "--noprofile", "--norc", "-i")
		cmd.Dir = dir
		cmd.Env = append(env, "HOME="+home, "USER="+u.Name, "LOGNAME="+u.Name, "SHELL=/bin/bash",
			"PATH=/usr/local/bin:/usr/bin:/bin", `PS1=\[\e[32m\]`+u.Name+`@cpx\[\e[0m\]:\[\e[34m\]\w\[\e[0m\]$ `)
		cmd.SysProcAttr = &syscall.SysProcAttr{Setsid: true, Setctty: true, Ctty: 0}
	} else {
		groups, err := supplementaryGroups(u.Name)
		if err != nil {
			master.Close()
			return nil, nil, &OperationError{err}
		}
		ttyGID := u.GID
		if g, err := user.LookupGroup("tty"); err == nil {
			ttyGID, _ = strconv.Atoi(g.Gid)
		}
		// 终端归该用户所有，与 sshd 的做法一致，以便 tty、
		// mesg 和 screen 正常工作。
		if err := slave.Chown(u.UID, ttyGID); err != nil {
			master.Close()
			return nil, nil, &OperationError{err}
		}
		_ = slave.Chmod(0o620)
		dir := s.dir
		if st, err := os.Stat(dir); err != nil || !st.IsDir() {
			dir = u.Home
		}
		// argv[0] 带前导短横线即为登录 shell：会执行 /etc/profile 和
		// 用户的 ~/.profile，与通过 SSH 时相同。
		cmd = exec.Command(u.Shell)
		cmd.Args = []string{"-" + filepath.Base(u.Shell)}
		cmd.Dir = dir
		cmd.Env = append(env, "HOME="+u.Home, "USER="+u.Name, "LOGNAME="+u.Name, "SHELL="+u.Shell,
			"PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/usr/games:/usr/local/games")
		cmd.SysProcAttr = &syscall.SysProcAttr{
			Setsid: true, Setctty: true, Ctty: 0,
			Credential: &syscall.Credential{Uid: uint32(u.UID), Gid: uint32(u.GID), Groups: groups},
		}
	}
	cmd.Stdin, cmd.Stdout, cmd.Stderr = slave, slave, slave
	if err := cmd.Start(); err != nil {
		master.Close()
		return nil, nil, &OperationError{err}
	}
	return master, cmd, nil
}

func supplementaryGroups(name string) ([]uint32, error) {
	u, err := user.Lookup(name)
	if err != nil {
		return nil, err
	}
	ids, err := u.GroupIds()
	if err != nil {
		return nil, err
	}
	out := make([]uint32, 0, len(ids))
	for _, id := range ids {
		n, err := strconv.ParseUint(id, 10, 32)
		if err == nil {
			out = append(out, uint32(n))
		}
	}
	return out, nil
}
