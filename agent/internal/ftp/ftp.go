// Package ftp 管理站点的 SFTP 账户。
//
// 账户由服务器自身的 OpenSSH 守护进程提供，仅 SFTP：无
// shell、无转发，每个账户被锁定（chroot）在其站点的
// 一个文件夹中。账户是一个系统用户，具有站点用户的 UID 和组
// （因此它上传的内容属于站点，如同 PHP 写入的一样），
// 是 cpx-sftp 组的成员，没有 home，shell 为
// /usr/sbin/nologin。OpenSSH 匹配该组：
//
//	/etc/ssh/sshd_config.d/50-cpx-sftp.conf   Match Group cpx-sftp：ChrootDirectory、ForceCommand internal-sftp
//	/var/lib/cpx/sftp/<account>/              chroot，root 0755（OpenSSH 要求 root 所有）
//	/var/lib/cpx/sftp/<account>/<folder>/     账户在站点中文件夹的 bind mount
//	/etc/systemd/system/<escaped>.mount          该 bind mount，因此重启后会恢复
//	/etc/cpx/ftp/accounts.json                账户及其文件夹，root 0600
//
// 切勿递归删除 /var/lib/cpx/sftp：每个 chroot 下都挂载着
// 某个站点的文件夹。账户会通过 Delete 逐个删除，
// 它先卸载，并且只删除空文件夹。
//
// 被锁定的账户（客户被暂停、已删除但等待撤销）保留
// 其密码但无法登录：其密码被锁定且账户
// 被禁用，这也拒绝密钥。
//
// 当面板开启时，同一份 drop-in 会授予站点自身用户 SSH 访问权
// （siteuser.go）：SFTP 锁定在其 home 副本中，或一个 shell。
package ftp

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// Group 是 OpenSSH 锁定为 SFTP 的组。
	Group = "cpx-sftp"
	// JailRoot 为每个账户保存一个 chroot。
	JailRoot = "/var/lib/cpx/sftp"
	// ConfigFile 是 OpenSSH 的 drop-in 文件。
	ConfigFile = "/etc/ssh/sshd_config.d/50-cpx-sftp.conf"
	stateDir   = "/etc/cpx/ftp"
	stateFile  = stateDir + "/accounts.json"
	unitDir    = "/etc/systemd/system"
	// comment 标记 Cpx 创建的账户。
	comment = "Cpx SFTP"
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个有效请求在服务器上失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) {
		return err
	}
	return &OperationError{err}
}

var (
	nameRe = regexp.MustCompile(`^[a-z][a-z0-9_-]{1,31}$`)
	// safePathRe 表示可在挂载单元中不加引号的内容。
	safePathRe = regexp.MustCompile(`^/?[A-Za-z0-9._/-]+$`)
)

// AccountSpec 是面板期望的账户。
type AccountSpec struct {
	Name   string `json:"name"`
	User   string `json:"user"`
	Domain string `json:"domain"`
	// Dir 是账户被锁定在站点内的文件夹（"" 表示
	// 整个站点文件夹 /home/<user>/web/<domain>）。
	Dir string `json:"dir"`
	// Password 在给出时设置；否则保留当前的密码。
	Password string `json:"password,omitempty"`
	Locked   bool   `json:"locked"`
}

// account 是状态文件保存的内容。
type account struct {
	User   string `json:"user"`
	Domain string `json:"domain"`
	Dir    string `json:"dir"`
	Mount  string `json:"mount"`
	Locked bool   `json:"locked"`
}

// Result 是已应用的账户。
type Result struct {
	Name string `json:"name"`
	// Folder 是账户登录后看到的文件夹。
	Folder  string `json:"folder"`
	Created bool   `json:"created"`
	Port    int    `json:"port"`
}

// Status 描述本服务器上的 SFTP。
type Status struct {
	// Installed 为真表示 OpenSSH 服务器已安装。
	Installed bool `json:"installed"`
	// Ready 为真表示 Cpx 的配置已就位。
	Ready    bool `json:"ready"`
	Port     int  `json:"port"`
	Accounts int  `json:"accounts"`
}

// Manager 应用账户。
type Manager struct {
	h  host.Host
	mu sync.Mutex
}

// NewManager 返回一个管理器。
func NewManager(h host.Host) *Manager { return &Manager{h: h} }

func (m *Manager) exists(abs string) bool {
	_, err := os.Stat(m.h.Path(abs))
	return err == nil
}

func (m *Manager) load() (map[string]account, error) {
	out := map[string]account{}
	data, err := os.ReadFile(m.h.Path(stateFile))
	if errors.Is(err, os.ErrNotExist) {
		return out, nil
	}
	if err != nil {
		return nil, err
	}
	return out, json.Unmarshal(data, &out)
}

func (m *Manager) save(t *txn.Tx, state map[string]account) error {
	if err := t.RootDir(stateDir, 0o700, 0, 0); err != nil {
		return err
	}
	data, err := json.MarshalIndent(state, "", "  ")
	if err != nil {
		return err
	}
	return t.WriteOwned(stateFile, append(data, '\n'), 0o600, 0, 0)
}

// Status 报告此处的 SFTP 账户是否可以工作。
func (m *Manager) Status(ctx context.Context) Status {
	m.mu.Lock()
	defer m.mu.Unlock()
	state, _ := m.load()
	return Status{
		Installed: m.exists("/usr/sbin/sshd"),
		Ready:     m.exists(ConfigFile),
		Port:      m.port(ctx),
		Accounts:  len(state),
	}
}

// port 是 OpenSSH 监听的第一个端口。
func (m *Manager) port(ctx context.Context) int {
	if _, ok := m.h.(*host.Simulator); ok || !m.exists("/usr/sbin/sshd") {
		return 22
	}
	_ = os.MkdirAll(m.h.Path("/run/sshd"), 0o755)
	out, err := m.h.Run(ctx, host.Command{Name: "sshd", Args: []string{"-T"}})
	if err != nil {
		return 22
	}
	for _, line := range strings.Split(out, "\n") {
		if f := strings.Fields(line); len(f) == 2 && f[0] == "port" {
			if p, err := strconv.Atoi(f[1]); err == nil {
				return p
			}
		}
	}
	return 22
}

const sshdConfig = `# ` + txn.Marker + `: SFTP-only accounts of sites, each locked in its own folder.
Match Group ` + Group + `
    ChrootDirectory ` + JailRoot + `/%u
    ForceCommand internal-sftp -u 0022
    PasswordAuthentication yes
    KbdInteractiveAuthentication no
    PubkeyAuthentication no
    AuthorizedKeysFile none
    AllowTcpForwarding no
    AllowAgentForwarding no
    AllowStreamLocalForwarding no
    PermitTunnel no
    PermitTTY no
    PermitUserRC no
    X11Forwarding no

# SSH access of site users (Sites > SSH access): SFTP only, locked in a
# copy of the user's home. Keys come from the panel, never from ~/.ssh.
Match Group ` + GroupSFTP + `
    ChrootDirectory ` + UserJailRoot + `/%u
    ForceCommand internal-sftp -u 0022
    AuthorizedKeysFile ` + KeysDir + `/%u
    PubkeyAuthentication yes
    PasswordAuthentication yes
    KbdInteractiveAuthentication no
    AllowTcpForwarding no
    AllowAgentForwarding no
    AllowStreamLocalForwarding no
    PermitTunnel no
    PermitTTY no
    PermitUserRC no
    X11Forwarding no

# Site users the administrator gave a shell: their own home, no chroot.
# Local forwarding stays for tunnels to the site's database.
Match Group ` + GroupShell + `
    AuthorizedKeysFile ` + KeysDir + `/%u
    PubkeyAuthentication yes
    PasswordAuthentication yes
    KbdInteractiveAuthentication no
    AllowTcpForwarding local
    AllowAgentForwarding no
    AllowStreamLocalForwarding no
    PermitTunnel no
    PermitUserRC no
    X11Forwarding no
`

// setup 在缺失时安装 OpenSSH，并将 Cpx 的配置
// 就位。它是幂等的。
func (m *Manager) setup(ctx context.Context, t *txn.Tx) error {
	if !m.exists("/usr/sbin/sshd") {
		env := []string{"DEBIAN_FRONTEND=noninteractive"}
		if _, err := m.h.Run(ctx, host.Command{Name: "apt-get", Args: []string{"install", "-y", "-q", "--no-install-recommends", "openssh-server"}, Env: env}); err != nil {
			return fmt.Errorf("installing the OpenSSH server: %w", err)
		}
	}
	group, err := os.ReadFile(m.h.Path("/etc/group"))
	if err != nil {
		return err
	}
	for _, g := range []string{Group, GroupSFTP, GroupShell} {
		if !strings.Contains("\n"+string(group), "\n"+g+":") {
			if _, err := m.h.Run(ctx, host.Command{Name: "groupadd", Args: []string{"--system", g}}); err != nil {
				return err
			}
		}
	}
	for _, d := range []string{JailRoot, UserJailRoot} {
		if err := t.RootDir(d, 0o755, 0, 0); err != nil {
			return err
		}
	}
	current, _ := os.ReadFile(m.h.Path(ConfigFile))
	if string(current) == sshdConfig {
		return nil
	}
	if err := t.RootDir("/etc/ssh/sshd_config.d", 0o755, 0, 0); err != nil {
		return err
	}
	if err := t.WriteFileMode(ConfigFile, []byte(sshdConfig), 0o644, 0, 0); err != nil {
		return err
	}
	t.OnUndo(func(ctx context.Context) error { return m.reloadSSH(ctx) })
	_ = os.MkdirAll(m.h.Path("/run/sshd"), 0o755)
	if _, err := m.h.Run(ctx, host.Command{Name: "sshd", Args: []string{"-t"}}); err != nil {
		return fmt.Errorf("OpenSSH refused the configuration: %w", err)
	}
	return m.reloadSSH(ctx)
}

// reloadSSH 让正在运行的 OpenSSH 读取其配置；已停止
//（由套接字激活）的实例会在启动时读取。
func (m *Manager) reloadSSH(ctx context.Context) error {
	_, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"try-reload-or-restart", "ssh.service"}})
	return err
}

// unitName 是 systemd 为某个路径的挂载单元所起的名称
//（systemd-escape --path --suffix=mount）。
func unitName(p string) string {
	p = strings.Trim(path.Clean(p), "/")
	var b strings.Builder
	for i := 0; i < len(p); i++ {
		c := p[i]
		switch {
		case c == '/':
			b.WriteByte('-')
		case c == '.' && i == 0:
			fmt.Fprintf(&b, `\x%02x`, c)
		case c >= 'a' && c <= 'z', c >= 'A' && c <= 'Z', c >= '0' && c <= '9', c == ':', c == '_', c == '.':
			b.WriteByte(c)
		default:
			fmt.Fprintf(&b, `\x%02x`, c)
		}
	}
	return b.String() + ".mount"
}

func mountUnit(name, what, where string) string {
	return fmt.Sprintf(`# %s
[Unit]
Description=Cpx SFTP folder of %s
RequiresMountsFor=%s
After=local-fs.target

[Mount]
What=%s
Where=%s
Type=none
Options=bind,nosuid,nodev

[Install]
WantedBy=multi-user.target
`, txn.Marker, name, what, what, where)
}

// Apply 创建或更新账户。
func (m *Manager) Apply(ctx context.Context, spec AccountSpec) (Result, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	res, err := m.apply(ctx, spec)
	return res, opError(err)
}

func (m *Manager) validate(spec AccountSpec) error {
	if !nameRe.MatchString(spec.Name) {
		return invalid("account %q must start with a letter and contain only a-z, 0-9, _ or - (2-32)", spec.Name)
	}
	if err := site.ValidateUser(spec.Name); err != nil {
		return invalid("%s", err.Error())
	}
	if spec.Name == spec.User {
		return invalid("the account cannot be named like the site's own user")
	}
	if err := site.ValidateUser(spec.User); err != nil {
		return invalid("%s", err.Error())
	}
	if err := site.ValidateDomain(spec.Domain); err != nil {
		return invalid("%s", err.Error())
	}
	if spec.Dir != "" {
		if err := site.ValidateRelPath(spec.Dir); err != nil {
			return invalid("%s", err.Error())
		}
	}
	if strings.ContainsAny(spec.Password, "\n\r:") || len(spec.Password) > 128 {
		return invalid("the password may not contain line breaks or colons")
	}
	return nil
}

func (m *Manager) apply(ctx context.Context, spec AccountSpec) (res Result, err error) {
	if err := m.validate(spec); err != nil {
		return Result{}, err
	}
	state, err := m.load()
	if err != nil {
		return Result{}, err
	}
	owner, err := m.h.LookupUser(spec.User)
	if err != nil {
		return Result{}, invalid("site user %s: %v", spec.User, err)
	}
	if owner.UID == 0 || filepath.Clean(owner.Home) != "/home/"+spec.User {
		return Result{}, invalid("%s is not a site user", spec.User)
	}
	siteDir := "/home/" + spec.User + "/web/" + spec.Domain
	if !m.exists(siteDir) {
		return Result{}, invalid("the site folder %s is missing", siteDir)
	}

	existing, err := m.h.LookupUser(spec.Name)
	created := false
	switch {
	case errors.Is(err, host.ErrUserNotFound):
		if spec.Password == "" {
			return Result{}, invalid("a new account needs a password")
		}
		created = true
	case err != nil:
		return Result{}, err
	case !strings.HasPrefix(existing.Comment, comment):
		return Result{}, invalid("the name %s is taken by another system account", spec.Name)
	case existing.UID != owner.UID:
		return Result{}, invalid("account %s belongs to another site user", spec.Name)
	}

	t := txn.New(m.h)
	defer func() {
		if err != nil {
			_ = t.Rollback(context.WithoutCancel(ctx))
		}
	}()
	if err := m.setup(ctx, t); err != nil {
		return Result{}, err
	}

	// 文件夹：缺失时以站点用户创建，并且必须保持在
	// 站点内（不能有指向站外的符号链接）。
	target := siteDir
	if spec.Dir != "" {
		target = siteDir + "/" + spec.Dir
		if err := t.UserDirs(ctx, spec.User, "0755", target); err != nil {
			return Result{}, err
		}
	}
	realSite, err := filepath.EvalSymlinks(m.h.Path(siteDir))
	if err != nil {
		return Result{}, err
	}
	realTarget, err := filepath.EvalSymlinks(m.h.Path(target))
	if err != nil {
		return Result{}, err
	}
	if realTarget != realSite && !strings.HasPrefix(realTarget, realSite+"/") {
		return Result{}, invalid("%s leads outside the site folder", spec.Dir)
	}
	if !safePathRe.MatchString(strings.TrimPrefix(realTarget, m.h.Path("/"))) {
		return Result{}, invalid("%s resolves to a folder name the mount cannot use", spec.Dir)
	}
	if fi, err := os.Stat(realTarget); err != nil || !fi.IsDir() {
		return Result{}, invalid("%s is not a folder", spec.Dir)
	}
	what := target
	if _, sim := m.h.(*host.Simulator); !sim {
		what = realTarget
	}

	if created {
		args := []string{"--non-unique", "--uid", strconv.Itoa(owner.UID), "--gid", strconv.Itoa(owner.GID),
			"--groups", Group, "--no-create-home", "--home-dir", "/", "--shell", "/usr/sbin/nologin",
			"--comment", comment + " " + spec.Domain, spec.Name}
		if _, err := m.h.Run(ctx, host.Command{Name: "useradd", Args: args}); err != nil {
			return Result{}, err
		}
		t.OnUndo(func(ctx context.Context) error {
			_, err := m.h.Run(ctx, host.Command{Name: "userdel", Args: []string{"-f", spec.Name}})
			return err
		})
	}

	// chroot 及其唯一文件夹。
	folder := path.Base(target)
	jail := JailRoot + "/" + spec.Name
	where := jail + "/" + folder
	for _, d := range []string{jail, where} {
		if err := m.rootDir(t, d); err != nil {
			return Result{}, err
		}
	}
	prev, had := state[spec.Name]
	if had && prev.Mount != "" && prev.Mount != where {
		if err := m.unmount(ctx, prev.Mount); err != nil {
			return Result{}, err
		}
	}
	unit := unitName(where)
	content := mountUnit(spec.Name, what, where)
	current, _ := os.ReadFile(m.h.Path(unitDir + "/" + unit))
	if string(current) != content || !had {
		if err := t.WriteFileMode(unitDir+"/"+unit, []byte(content), 0o644, 0, 0); err != nil {
			return Result{}, err
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}}); err != nil {
			return Result{}, err
		}
		verb := "start"
		if len(current) > 0 {
			verb = "restart"
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"enable", unit}}); err != nil {
			return Result{}, err
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{verb, unit}}); err != nil {
			return Result{}, err
		}
		t.OnUndo(func(ctx context.Context) error { return m.unmount(ctx, where) })
	}

	if spec.Password != "" {
		if _, err := m.h.Run(ctx, host.Command{Name: "chpasswd", Stdin: []byte(spec.Name + ":" + spec.Password + "\n")}); err != nil {
			return Result{}, errors.New("setting the password failed")
		}
	}
	if err := m.lock(ctx, spec.Name, spec.Locked); err != nil {
		return Result{}, err
	}

	state[spec.Name] = account{User: spec.User, Domain: spec.Domain, Dir: spec.Dir, Mount: where, Locked: spec.Locked}
	if err := m.save(t, state); err != nil {
		return Result{}, err
	}
	return Result{Name: spec.Name, Folder: "/" + folder, Created: created, Port: m.port(ctx)}, nil
}

// rootDir 创建一个 root 所有的 0755 文件夹。Undo 仅在其
// 为空时删除它（其中可能挂着站点文件夹）。
func (m *Manager) rootDir(t *txn.Tx, abs string) error {
	p := m.h.Path(abs)
	if fi, err := os.Lstat(p); err == nil {
		if !fi.IsDir() {
			return fmt.Errorf("%s exists and is not a folder", abs)
		}
		return nil
	}
	if err := os.Mkdir(p, 0o755); err != nil {
		return err
	}
	if err := m.h.Chown(p, 0, 0); err != nil {
		return err
	}
	t.OnUndo(func(context.Context) error { return os.Remove(p) })
	return nil
}

// lock 锁定或解锁账户的登录。锁定还会结束该
// 账户已打开的会话。
func (m *Manager) lock(ctx context.Context, name string, locked bool) error {
	if locked {
		if _, err := m.h.Run(ctx, host.Command{Name: "usermod", Args: []string{"--lock", "--expiredate", "1", name}}); err != nil {
			return err
		}
		m.endSessions(ctx, name)
		return nil
	}
	_, err := m.h.Run(ctx, host.Command{Name: "usermod", Args: []string{"--unlock", "--expiredate", "", name}})
	return err
}

// endSessions 停止该账户的 OpenSSH 会话。它们共享站点
// 用户的 UID，因此通过 OpenSSH 的进程标题（"sshd:
// name@notty"）来查找，绝不按 UID：那会连站点的 PHP 也一起停掉。
func (m *Manager) endSessions(ctx context.Context, name string) {
	_, _ = m.h.Run(ctx, host.Command{Name: "pkill", Args: []string{"-KILL", "-f", "^sshd(-session)?: " + name + "(@| |$)"}})
}

// unmount 停止并移除一个挂载单元和空的挂载点。
func (m *Manager) unmount(ctx context.Context, where string) error {
	unit := unitName(where)
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"disable", "--now", unit}})
	if _, sim := m.h.(*host.Simulator); !sim {
		// 在移除之前确保那里不再挂载任何内容。
		if out, _ := m.h.Run(ctx, host.Command{Name: "findmnt", Args: []string{"-n", "-o", "TARGET", "--mountpoint", where}}); strings.TrimSpace(out) != "" {
			if _, err := m.h.Run(ctx, host.Command{Name: "umount", Args: []string{where}}); err != nil {
				return fmt.Errorf("%s is still mounted: %w", where, err)
			}
		}
	}
	if err := os.Remove(m.h.Path(unitDir + "/" + unit)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	_, _ = m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"daemon-reload"}})
	// 用 os.Remove，绝不用 RemoveAll：如果仍有东西挂载，
	// 其内容就是站点的文件。
	if err := os.Remove(m.h.Path(where)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

// Delete 删除账户：其会话、挂载、chroot 和系统用户。
// 站点的文件保留。
func (m *Manager) Delete(ctx context.Context, name string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	return opError(m.delete(ctx, name))
}

func (m *Manager) delete(ctx context.Context, name string) error {
	if !nameRe.MatchString(name) {
		return invalid("account %q is not a valid name", name)
	}
	state, err := m.load()
	if err != nil {
		return err
	}
	acc, had := state[name]
	u, err := m.h.LookupUser(name)
	userExists := err == nil
	switch {
	case errors.Is(err, host.ErrUserNotFound):
	case err != nil:
		return err
	case !strings.HasPrefix(u.Comment, comment):
		return invalid("%s is not a Cpx SFTP account", name)
	default:
		_, _ = m.h.Run(ctx, host.Command{Name: "usermod", Args: []string{"--lock", "--expiredate", "1", name}})
		m.endSessions(ctx, name)
	}
	if had && acc.Mount != "" {
		if err := m.unmount(ctx, acc.Mount); err != nil {
			return err
		}
	}
	if err := os.Remove(m.h.Path(JailRoot + "/" + name)); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if userExists {
		if _, err := m.h.Run(ctx, host.Command{Name: "userdel", Args: []string{"-f", name}}); err != nil {
			return err
		}
	}
	if had {
		delete(state, name)
		t := txn.New(m.h)
		if err := m.save(t, state); err != nil {
			return err
		}
	}
	return nil
}

// Account 是 List 报告的账户。
type Account struct {
	Name   string `json:"name"`
	User   string `json:"user"`
	Domain string `json:"domain"`
	Dir    string `json:"dir"`
	Locked bool   `json:"locked"`
}

// List 返回本服务器上的账户。
func (m *Manager) List() ([]Account, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	state, err := m.load()
	if err != nil {
		return nil, err
	}
	out := []Account{}
	for name, a := range state {
		out = append(out, Account{Name: name, User: a.User, Domain: a.Domain, Dir: a.Dir, Locked: a.Locked})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, nil
}
