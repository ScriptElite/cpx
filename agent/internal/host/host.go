// Package host 是 Cpx 的配置逻辑与其所更改的机器之间的
// 边界。
//
// 所有接触系统的东西（文件、命令、用户账户）都
// 经过 Host。生产环境使用 System，它作用于真实机器。
// 测试和试运行使用 Simulator，它将所有文件保存在一个临时
// 目录下并伪造命令，因此无需 root、Nginx 或 PHP-FPM
// 即可演练配置。
package host

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
)

// ErrUserNotFound 由 LookupUser 在账户不存在时返回。
var ErrUserNotFound = errors.New("user not found")

// Command 是要运行的程序，可带标准输入和额外的
// 环境变量（NAME=value）。
type Command struct {
	Name  string
	Args  []string
	Stdin []byte
	Env   []string
	// Stream 若设置，会在命令运行时接收其输出（用于
	// 实时部署日志）。Run 仍会返回输出的末尾。
	Stream io.Writer
	// Stdout 若设置，会单独接收标准输出（归档或
	// 数据库转储）；此时 Run 返回标准错误。
	Stdout io.Writer
	// Input 若设置，会代替 Stdin 作为标准输入，用于
	// 太大而无法放入内存的数据。
	Input io.Reader
}

// String 为日志和错误消息渲染命令。
func (c Command) String() string {
	return strings.TrimSpace(c.Name + " " + strings.Join(c.Args, " "))
}

// AsUser 包装一条命令，使其以 user 的权限运行。
// 客户 home 目录内的任何内容都以此方式更改，因此客户
// 放置的符号链接永远无法重定向 root 写入。
func AsUser(user string, c Command) Command {
	return Command{
		Name:   "runuser",
		Args:   append([]string{"-u", user, "--", c.Name}, c.Args...),
		Stdin:  c.Stdin,
		Stream: c.Stream,
		Stdout: c.Stdout,
		Input:  c.Input,
	}
}

// Process 是用 Start 启动且持续运行的命令。
type Process interface {
	// Write 向命令的标准输入发送数据。
	Write(p []byte) (int, error)
	// Wait 等待命令退出。
	Wait() error
	// Kill 停止命令。
	Kill() error
}

// Starter 是一个可以启动持续运行命令的 Host，将
// 其输出写入文件，同时由调用方提供输入（Tinker）。
type Starter interface {
	Start(c Command, output io.Writer) (Process, error)
}

// User 是系统账户数据库中的一个条目。
type User struct {
	Name    string
	UID     int
	GID     int
	Comment string
	Home    string
	Shell   string
}

// Host 执行系统更改。
type Host interface {
	// Path 将绝对系统路径映射为磁盘上要打开的路径。
	Path(abs string) string
	// Run 执行一条命令并返回其合并输出。
	Run(ctx context.Context, c Command) (string, error)
	// Chown 更改所有权，不跟随符号链接。
	Chown(abs string, uid, gid int) error
	// LookupUser 从 passwd 数据库读取账户。
	LookupUser(name string) (User, error)
}

// lookupPasswd 从 passwd(5) 格式文件中读取 name。
func lookupPasswd(file, name string) (User, error) {
	f, err := os.Open(file)
	if err != nil {
		return User{}, err
	}
	defer f.Close()

	s := bufio.NewScanner(f)
	for s.Scan() {
		fields := strings.Split(s.Text(), ":")
		if len(fields) != 7 || fields[0] != name {
			continue
		}
		uid, err1 := strconv.Atoi(fields[2])
		gid, err2 := strconv.Atoi(fields[3])
		if err1 != nil || err2 != nil {
			return User{}, fmt.Errorf("malformed passwd entry for %q", name)
		}
		return User{
			Name:    fields[0],
			UID:     uid,
			GID:     gid,
			Comment: fields[4],
			Home:    fields[5],
			Shell:   fields[6],
		}, nil
	}
	if err := s.Err(); err != nil {
		return User{}, err
	}
	return User{}, ErrUserNotFound
}

// LookupGroup 返回 h 的 group(5) 文件中某个组的 ID。
func LookupGroup(h Host, name string) (int, error) {
	data, err := os.ReadFile(h.Path("/etc/group"))
	if err != nil {
		return 0, err
	}
	for _, line := range strings.Split(string(data), "\n") {
		fields := strings.Split(line, ":")
		if len(fields) == 4 && fields[0] == name {
			gid, err := strconv.Atoi(fields[2])
			if err != nil {
				return 0, fmt.Errorf("malformed group entry for %q", name)
			}
			return gid, nil
		}
	}
	return 0, fmt.Errorf("group %s not found", name)
}

// commandError 用输出末尾格式化失败的命令。
func commandError(c Command, out string, err error) error {
	out = strings.TrimSpace(out)
	if len(out) > 2000 {
		out = "..." + out[len(out)-2000:]
	}
	if out == "" {
		return fmt.Errorf("%s: %w", c, err)
	}
	return fmt.Errorf("%s: %w: %s", c, err, out)
}

// joinRoot 将 abs 放到 root 下。abs 必须是绝对路径。
func joinRoot(root, abs string) string {
	if root == "" {
		return filepath.Clean(abs)
	}
	return filepath.Join(root, filepath.Clean("/"+abs))
}

// ExitCode 返回失败命令的退出状态：无错误时为 0，
// 命令完全未运行时为 -1。
func ExitCode(err error) int {
	if err == nil {
		return 0
	}
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		return ee.ExitCode()
	}
	var se *ExitStatus
	if errors.As(err, &se) {
		return se.Code
	}
	return -1
}
