// Package backup 负责整机备份和按站点备份，将它们保存在本地
// 磁盘和远程存储（兼容 S3、SFTP 或 FTP）上，并支持整份或部分恢复。
//
// 一次备份是在同一时间点取得的一组归档：每个站点一个（站点的文件、数据库、
// 邮件、证书、Laravel 数据库以及面板对该站点的描述），对于整机备份，还有
// 面板本身的一个归档（其数据库、设置以及 agent 的状态），因此可以据此重建
// 一台服务器。
//
// 服务器上的目录结构：
//
//	/var/lib/cpx/backups/sets/<key>/<name>.tar   每个站点（"example.com"）或 "panel" 一个归档，所有者为 root，权限 0600
//	/var/lib/cpx/backups/sets/<key>/backup.json  该集合包含的内容
//	/var/lib/cpx/backups/state/<domain>.<part>.snar 上次计划备份的 GNU tar 快照，用于增量备份
//	/var/lib/cpx/backups/runs/<run>.log          备份或恢复的进度
//	/var/lib/cpx/backups/uploads/<id>.part       正从面板上传的归档
//	/var/lib/cpx/backups/import/                 手工复制到服务器用于导入的归档
//	/var/lib/cpx/backup-work/<random>/           备份期间单个账户的临时空间，其上层目录权限 0711
//	/etc/cpx/backups/ssh/id_ed25519              agent 登录 SFTP 目标所用的密钥
//
// 在目标存储上，同一集合位于 <prefix>/<key>/<name>.tar（加密时为 ".tar.enc"）
// 以及 <prefix>/<key>/backup.json。
//
// 站点归档（未压缩的 tar）内部：
//
//	manifest.json                  归档包含的内容
//	site.json                      面板对站点的描述（设置、DNS 区域、邮箱、数据库）
//	files.tar.gz                   /home/<user>/web/<domain>，由站点账户创建
//	home.tar.gz                    该账户的其他文件（不含 web/ 和 tmp/），由该账户创建
//	databases/<server>-<name>.sql.gz  数据库转储
//	database-users.json            站点数据库用户的密码哈希
//	mail.tar.gz                    /var/vmail/<domain>，由 vmail 创建
//	certificates.json              站点的证书和密钥
//	laravel-<n>.tar                Cpx 不管理的数据库的 Laravel 应用备份（M6 格式）
//
// 文件和邮件可以增量备份：即 GNU tar 的 listed-incremental 归档，其中保存
// 自该链上一次备份以来发生变化的内容。恢复时按顺序解包该链的归档即可。
//
// 客户的文件始终由其自身账户读写（通过管道调用 tar），绝不使用 root，因此
// 客户放置的符号链接无法让 root 读取或覆盖其主目录之外的任何内容。
package backup

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// Dir 保存 Cpx 的所有备份。
	Dir        = "/var/lib/cpx/backups"
	setsDir    = Dir + "/sets"
	stateDir   = Dir + "/state"
	runsDir    = Dir + "/runs"
	uploadsDir = Dir + "/uploads"
	// ImportDir 是从中导入复制到服务器的归档所在目录。
	ImportDir = Dir + "/import"
	workRoot  = "/var/lib/cpx/backup-work"
	keyDir    = "/etc/cpx/backups/ssh"
	keyFile   = keyDir + "/id_ed25519"
	vmailDir  = "/var/vmail"
	vmailUser = "vmail"

	// opTimeout 限制单次备份或恢复的时长。
	opTimeout = 12 * time.Hour
	chunkSize = 4 << 20
	runKeep   = 90 * 24 * time.Hour
)

// ValidationError 表示一个按给定参数永远无法成功的请求。
type ValidationError struct{ msg string }

func (e *ValidationError) Error() string { return e.msg }

func invalid(format string, a ...any) error { return &ValidationError{fmt.Sprintf(format, a...)} }

// OperationError 表示一个合法请求在服务器上执行失败。
type OperationError struct{ Err error }

func (e *OperationError) Error() string { return e.Err.Error() }
func (e *OperationError) Unwrap() error { return e.Err }

// ErrBusy 在另一个备份或恢复正在运行时返回。
var ErrBusy = errors.New("another backup or restore is running")

func opError(err error) error {
	var v *ValidationError
	var o *OperationError
	if err == nil || errors.As(err, &v) || errors.As(err, &o) || errors.Is(err, ErrBusy) {
		return err
	}
	return &OperationError{err}
}

var (
	keyRe   = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`)
	nameRe  = regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{0,252}$`)
	excluRe = regexp.MustCompile(`^[^\x00-\x1f'"\\]{1,200}$`)
)

func validateKey(kind, k string) error {
	if !keyRe.MatchString(k) {
		return invalid("%s %q must be 1-64 letters, digits, - or _", kind, k)
	}
	return nil
}

// validateName 校验归档名称：一个域名或 "panel"。
func validateName(n string) error {
	if !nameRe.MatchString(n) || strings.Contains(n, "..") {
		return invalid("archive name %q is not valid", n)
	}
	return nil
}

// CertInstaller 从备份中安装证书。
type CertInstaller func(ctx context.Context, spec cert.InstallSpec) error

// Manager 执行和恢复备份。同一时间只运行一个备份或恢复。
type Manager struct {
	h       host.Host
	db      *database.Manager
	laravel *laravel.Manager
	// InstallCert 将备份中的证书重新安装回去。
	InstallCert CertInstaller
	sim         bool
	slot        chan struct{}
	// systemd 表示临时 scope（资源权重）是否可用。
	systemd bool
	// newTarget 打开一个远程目标；试运行会将其保存在本地磁盘上。
	newTarget func(TargetSpec) (Target, error)
	// dialPlesk 登录 Plesk 服务器并返回其主机密钥；试运行会连接到一个
	// 虚构的主机。
	dialPlesk func(context.Context, PleskConn) (remote, string, error)
	// now 即 time.Now，在测试中被替换。
	now func() time.Time

	// Sites 负责站点改名（site.rename）；StopRedis 在改名时停止站点的
	// Redis 并返回待移动的数据目录。
	Sites interface {
		Rename(context.Context, site.RenameSpec) (site.RenameResult, error)
	}
	StopRedis func(ctx context.Context, from, to string) ([][2]string, error)
}

// NewManager 在 h 上返回一个 Manager。
func NewManager(h host.Host, db *database.Manager, l *laravel.Manager) *Manager {
	_, sim := h.(*host.Simulator)
	m := &Manager{h: h, db: db, laravel: l, sim: sim, slot: make(chan struct{}, 1), now: time.Now}
	if !sim {
		_, err := os.Stat("/run/systemd/system")
		m.systemd = err == nil
	}
	m.newTarget = m.openTarget
	m.dialPlesk = m.dialSSH
	if sim {
		m.dialPlesk = dialDemoPlesk
	}
	db.SetWrap(m.slow)
	return m
}

func (m *Manager) openTarget(t TargetSpec) (Target, error) {
	if err := t.validate(); err != nil {
		return nil, err
	}
	if m.sim {
		root := t.Bucket
		if t.Type == "sftp" || t.Type == "ftp" {
			root = t.Host
		}
		return dirTarget{dir: m.h.Path("/var/lib/cpx-sim/remote/" + t.Type + "/" + root)}, nil
	}
	switch t.Type {
	case "s3", "cos", "qiniu", "upyun", "r2":
		return newS3(t, nil)
	case "sftp":
		if err := os.MkdirAll(m.h.Path(workRoot+"/sftp"), 0o700); err != nil {
			return nil, err
		}
		return &sftpTarget{h: m.h, spec: t, keyFile: m.h.Path(keyFile), tmpDir: m.h.Path(workRoot + "/sftp")}, nil
	case "ftp":
		return &ftpTarget{spec: t}, nil
	default:
		return nil, invalid("unsupported target type %q", t.Type)
	}
}

// target 打开 t 并应用其前缀。
func (m *Manager) target(t TargetSpec) (Target, error) {
	tg, err := m.newTarget(t)
	if err != nil {
		return nil, err
	}
	return prefixed{t: tg, prefix: t.Prefix}, nil
}

// acquire 等待备份名额。
func (m *Manager) acquire(ctx context.Context) (func(), error) {
	select {
	case m.slot <- struct{}{}:
		return func() { <-m.slot }, nil
	case <-ctx.Done():
		return nil, ErrBusy
	}
}

// Busy 报告当前是否有备份或恢复正在运行。
func (m *Manager) Busy() bool { return len(m.slot) > 0 }

// slow 以最低的 CPU 和磁盘优先级运行命令，并在独立的 systemd scope 中
// 使用较小的 CPU 和 I/O 份额，因此备份永远不会让它所读取的站点因
// 资源不足而受影响。
func (m *Manager) slow(c host.Command) host.Command {
	args := []string{"-n", "19", "ionice", "-c", "3", c.Name}
	args = append(args, c.Args...)
	out := host.Command{Name: "nice", Args: args, Stdin: c.Stdin, Env: c.Env, Stream: c.Stream, Stdout: c.Stdout, Input: c.Input}
	if m.systemd {
		out.Args = append([]string{"--scope", "--quiet", "--collect", "-p", "CPUWeight=20", "-p", "IOWeight=20", "--", "nice"}, out.Args...)
		out.Name = "systemd-run"
	}
	return out
}

// dirs 创建备份目录，仅 root 可用。
func (m *Manager) dirs() error {
	t := txn.New(m.h)
	for _, d := range []struct {
		path string
		mode os.FileMode
	}{
		{"/var/lib/cpx", 0o755}, {Dir, 0o700}, {setsDir, 0o700}, {stateDir, 0o700}, {runsDir, 0o700}, {uploadsDir, 0o700}, {ImportDir, 0o700},
		{workRoot, 0o711},
	} {
		if err := t.RootDir(d.path, d.mode, 0, 0); err != nil {
			return err
		}
	}
	return nil
}

func (m *Manager) exists(abs string) bool {
	_, err := os.Lstat(m.h.Path(abs))
	return err == nil
}

func setDir(key string) string            { return setsDir + "/" + key }
func archivePath(key, name string) string { return setDir(key) + "/" + name + ".tar" }

// randomHex 将 n 个随机字节以十六进制形式返回。
func randomHex(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// logger 将进度追加到运行日志，或将其丢弃。
func (m *Manager) logger(run string) (io.Writer, func()) {
	if run == "" || validateKey("run", run) != nil {
		return io.Discard, func() {}
	}
	if err := m.dirs(); err != nil {
		return io.Discard, func() {}
	}
	m.pruneRuns()
	f, err := os.OpenFile(m.h.Path(runsDir+"/"+run+".log"), os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
	if err != nil {
		return io.Discard, func() {}
	}
	return f, func() { f.Close() }
}

func (m *Manager) pruneRuns() {
	entries, err := os.ReadDir(m.h.Path(runsDir))
	if err != nil {
		return
	}
	for _, e := range entries {
		if fi, err := e.Info(); err == nil && m.now().Sub(fi.ModTime()) > runKeep {
			_ = os.Remove(filepath.Join(m.h.Path(runsDir), e.Name()))
		}
	}
}

// RunChunk 是运行日志的一部分。
type RunChunk struct {
	Data   string `json:"data"`
	Offset int64  `json:"offset"`
	Size   int64  `json:"size"`
}

// ReadRun 从 offset 起返回至多 256 KB 的运行日志。
func (m *Manager) ReadRun(run string, offset int64) (RunChunk, error) {
	if err := validateKey("run", run); err != nil {
		return RunChunk{}, err
	}
	f, err := os.Open(m.h.Path(runsDir + "/" + run + ".log"))
	if errors.Is(err, os.ErrNotExist) {
		return RunChunk{}, nil
	}
	if err != nil {
		return RunChunk{}, opError(err)
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return RunChunk{}, opError(err)
	}
	if offset < 0 || offset > fi.Size() {
		offset = 0
	}
	buf := make([]byte, 256<<10)
	n, err := f.ReadAt(buf, offset)
	if err != nil && !errors.Is(err, io.EOF) {
		return RunChunk{}, opError(err)
	}
	return RunChunk{Data: string(buf[:n]), Offset: offset + int64(n), Size: fi.Size()}, nil
}

func humanSize(n int64) string {
	switch {
	case n >= 1<<30:
		return fmt.Sprintf("%.1f GB", float64(n)/(1<<30))
	case n >= 1<<20:
		return fmt.Sprintf("%.1f MB", float64(n)/(1<<20))
	case n >= 1<<10:
		return fmt.Sprintf("%.0f KB", float64(n)/(1<<10))
	}
	return fmt.Sprintf("%d B", n)
}

func firstLine(s string) string {
	s = strings.TrimSpace(s)
	if i := strings.IndexByte(s, '\n'); i >= 0 {
		s = s[:i]
	}
	if len(s) > 300 {
		s = s[:300] + "…"
	}
	return s
}
