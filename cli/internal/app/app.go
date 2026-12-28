// 包 app 是 cpx 的命令树：解析、帮助、输出以及各命令本身。
package app

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/url"
	"os"
	"os/exec"
	"os/signal"
	"runtime"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/cli/internal/api"
	"github.com/ScriptElite/cpx/cli/internal/config"
	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

// Env 是命令行从电脑获取的一切，便于测试提供自己的实现。
type Env struct {
	Stdin          io.Reader
	Stdout, Stderr io.Writer
	Getenv         func(string) string
	// Interactive 在终端前有人时（标准输入与标准错误都是终端）为 true：
	// 只有此时 cpx 才会提问。
	Interactive bool
	// Color 在标准输出是支持颜色的终端时为 true。
	Color       bool
	OpenBrowser func(url string) error
	// Command 运行一个程序并返回其标准输出（cpx
	// login --local）。
	Command  func(ctx context.Context, name string, args ...string) ([]byte, error)
	Geteuid  func() int
	Hostname func() (string, error)
	ReadFile func(string) ([]byte, error)
	// Interval 缩放轮询之间的等待时间（测试中会调短）。
	Interval time.Duration
}

// System 是真实的电脑。
func System() *Env {
	return &Env{
		Stdin:       os.Stdin,
		Stdout:      os.Stdout,
		Stderr:      os.Stderr,
		Getenv:      os.Getenv,
		Interactive: isTerminal(os.Stdin) && isTerminal(os.Stderr),
		Color:       isTerminal(os.Stdout) && os.Getenv("NO_COLOR") == "" && os.Getenv("TERM") != "dumb",
		OpenBrowser: openBrowser,
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			cmd := exec.CommandContext(ctx, name, args...)
			cmd.Stderr = os.Stderr
			return cmd.Output()
		},
		Geteuid:  os.Geteuid,
		Hostname: os.Hostname,
		ReadFile: os.ReadFile,
		Interval: time.Second,
	}
}

// isTerminal 判断是否为字符设备且不是 /dev/null（CI 常把
// /dev/null 作为命令的输入）。
func isTerminal(f *os.File) bool {
	st, err := f.Stat()
	if err != nil || st.Mode()&os.ModeCharDevice == 0 {
		return false
	}
	null, err := os.Stat(os.DevNull)
	return err != nil || !os.SameFile(st, null)
}

func openBrowser(u string) error {
	switch runtime.GOOS {
	case "darwin":
		return exec.Command("open", u).Start()
	case "linux":
		if os.Getenv("DISPLAY") == "" && os.Getenv("WAYLAND_DISPLAY") == "" {
			return errors.New("no display")
		}
		return exec.Command("xdg-open", u).Start()
	}
	return errors.New("unsupported")
}

// usageError 是命令本身的用法错误（退出码 2）。
type usageError struct{ msg string }

func (e *usageError) Error() string { return e.msg }

func usageErr(msg string) error { return &usageError{msg} }

// exitCode 以指定退出码结束运行且不输出消息（命令已说明原因，
// 或要透传远程命令的退出码）。
type exitCode int

func (e exitCode) Error() string { return "exit " + strconv.Itoa(int(e)) }

func globalFlags() *Flags {
	f := newFlags()
	f.String("profile", "", T("name"), T("The profile to use (default: the last signed in; CPX_PROFILE)"))
	f.Bool("json", "", T("Prints the output as JSON"))
	f.String("lang", "", "en", T("Language (English)"))
	f.String("url", "", T("address"), T("Panel address (CPX_URL)"))
	f.String("token", "", T("key"), T("API key or application token (CPX_TOKEN)"))
	f.Bool("yes", "y", T("Does it without asking"))
	f.Bool("no-color", "", T("Output without colors (NO_COLOR)"))
	f.Bool("help", "h", T("Shows the help"))
	return f
}

// Main 运行命令行并返回其退出码。
func Main(args []string, env *Env) int {
	// "cpx help deploy" 即 "cpx deploy --help"。
	if len(args) > 0 && args[0] == "help" {
		args = append(append([]string{}, args[1:]...), "--help")
	}
	// -en / -zh 是 --lang 的短写法，在解析前展开。
	args = expandLangShortcuts(args)
	SetLocale(Detect(preScan(args, "lang"), env.Getenv, env.ReadFile))
	root := tree()
	root.link()

	cmd, rest := root, []string{}
	global := globalFlags()
	for i := 0; i < len(args); i++ {
		a := args[i]
		if strings.HasPrefix(a, "-") && a != "-" && a != "--" {
			rest = append(rest, a)
			name, short := strings.TrimLeft(a, "-"), !strings.HasPrefix(a, "--")
			fl := cmd.ownFlags().lookup(name, short)
			if fl == nil {
				fl = global.lookup(name, short)
			}
			if fl != nil && !fl.isBool && !strings.Contains(a, "=") && i+1 < len(args) {
				i++
				rest = append(rest, args[i])
			}
			continue
		}
		if sub := cmd.find(a); sub != nil && !cmd.Passthrough {
			cmd = sub
			continue
		}
		rest = append(rest, args[i:]...)
		break
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	c := &Ctx{Context: ctx, env: env, cmd: cmd, global: global, own: cmd.ownFlags()}
	positional, err := parse(rest, []*Flags{c.own, global}, cmd.Passthrough)
	c.Args = positional
	c.json = c.Bool("json")
	c.yes = c.Bool("yes")
	c.color = env.Color && !c.Bool("no-color") && env.Getenv("NO_COLOR") == ""
	if err == nil {
		err = c.check()
	}
	if err == nil {
		switch {
		case c.Bool("help"):
			fmt.Fprint(env.Stdout, cmd.help(c))
			return 0
		case cmd.Run == nil:
			if len(c.Args) > 0 {
				err = usageErr(T("Unknown command: %s", c.Args[0]))
				break
			}
			fmt.Fprint(env.Stdout, cmd.help(c))
			return 0
		default:
			err = cmd.Run(c)
		}
	}
	return c.fail(err)
}

// expandLangShortcuts 把语言短选项展开为 --lang=…：
// -en → --lang=en，-zh → --lang=zh。其余参数保持不变。
func expandLangShortcuts(args []string) []string {
	out := make([]string, 0, len(args))
	for _, a := range args {
		switch a {
		case "-en":
			out = append(out, "--lang=en")
		case "-zh":
			out = append(out, "--lang=zh")
		default:
			out = append(out, a)
		}
	}
	return out
}

// preScan 在正式解析前查找 --name value 或 --name=value。
func preScan(args []string, name string) string {
	for i, a := range args {
		if a == "--" {
			break
		}
		if a == "--"+name && i+1 < len(args) {
			return args[i+1]
		}
		if v, ok := strings.CutPrefix(a, "--"+name+"="); ok {
			return v
		}
	}
	return ""
}

func (c *Ctx) check() error {
	if l := c.String("lang"); l != "" && l != "en" && l != "zh" {
		return usageErr(T("Write en for --lang."))
	}
	if c.Bool("help") || c.cmd.Run == nil {
		return nil
	}
	if len(c.Args) < c.cmd.MinArgs || (c.cmd.MaxArgs >= 0 && len(c.Args) > c.cmd.MaxArgs) {
		if c.cmd.Args == "" {
			return usageErr(T("%s takes no arguments.", c.cmd.path()))
		}
		return usageErr(T("Usage: %s %s", c.cmd.path(), c.cmd.Args))
	}
	return nil
}

// fail 为用户写出 err 并返回退出码。
func (c *Ctx) fail(err error) int {
	if err == nil {
		return 0
	}
	var code exitCode
	if errors.As(err, &code) {
		return int(code)
	}
	var usage *usageError
	if errors.As(err, &usage) {
		c.errorf("%s", usage.msg)
		fmt.Fprintln(c.env.Stderr, T("For help: %s --help", c.cmd.path()))
		return 2
	}
	if errors.Is(err, context.Canceled) {
		c.errorf("%s", T("Stopped."))
		return 130
	}
	var apiErr *api.Error
	if errors.As(err, &apiErr) {
		c.errorf("%s", apiErr.Error())
		if apiErr.Status == 401 {
			fmt.Fprintln(c.env.Stderr, T("Sign in again: cpx login %s", c.urlHint()))
		}
		return 1
	}
	var pin *api.PinError
	if errors.As(err, &pin) {
		c.errorf("%s", T("The panel's certificate changed and is not the one you know (fingerprint %s). If you made this change, sign in again with cpx login; if not, do not connect.", api.Format(pin.Got)))
		return 1
	}
	if api.IsCertificateProblem(err) {
		c.errorf("%s", T("The panel's certificate could not be verified: %s", err))
		fmt.Fprintln(c.env.Stderr, T("If this is your first connection to the panel, sign in with cpx login; you confirm the fingerprint there."))
		return 1
	}
	var urlErr *url.Error
	var netErr net.Error
	if errors.As(err, &urlErr) || errors.As(err, &netErr) {
		c.errorf("%s", T("Could not reach the panel: %s", err))
		return 1
	}
	c.errorf("%s", err.Error())
	return 1
}

func (c *Ctx) urlHint() string {
	if c.profile != nil {
		return c.profile.URL
	}
	return T("<panel-address>")
}

// Ctx 是一次命令运行。
type Ctx struct {
	context.Context
	env    *Env
	cmd    *Command
	Args   []string
	own    *Flags
	global *Flags
	json   bool
	yes    bool
	color  bool

	cfg         *config.Config
	profileName string
	profile     *config.Profile
	client      *api.Client
	who         *me
}

func (c *Ctx) value(name string) ([]string, bool) {
	if v, ok := c.own.values[name]; ok {
		return v, true
	}
	v, ok := c.global.values[name]
	return v, ok
}

// Has 在给出了该参数时为 true。
func (c *Ctx) Has(name string) bool {
	_, ok := c.value(name)
	return ok
}

// Bool 返回参数的布尔值；未给出时为 false。
func (c *Ctx) Bool(name string) bool {
	v, ok := c.value(name)
	if !ok {
		return false
	}
	b, _ := strconv.ParseBool(v[len(v)-1])
	return b
}

// String 返回参数的取值，未给出时为 ""。
func (c *Ctx) String(name string) string {
	v, ok := c.value(name)
	if !ok {
		return ""
	}
	return v[len(v)-1]
}

// Strings 返回可重复参数的每个取值；逗号也会分隔取值。
func (c *Ctx) Strings(name string) []string {
	v, _ := c.value(name)
	var out []string
	for _, s := range v {
		for _, p := range strings.Split(s, ",") {
			if p = strings.TrimSpace(p); p != "" {
				out = append(out, p)
			}
		}
	}
	return out
}

// Int 返回参数的数值，未给出时为 def。
func (c *Ctx) Int(name string, def int) (int, error) {
	if !c.Has(name) {
		return def, nil
	}
	n, err := strconv.Atoi(c.String(name))
	if err != nil {
		return 0, usageErr(T("--%s needs a number.", name))
	}
	return n, nil
}

// Getenv 读取环境变量。
func (c *Ctx) Getenv(name string) string { return c.env.Getenv(name) }

// config 只加载一次配置文件。
func (c *Ctx) config() (*config.Config, error) {
	if c.cfg != nil {
		return c.cfg, nil
	}
	path, err := config.Path(c.env.Getenv)
	if err != nil {
		return nil, err
	}
	cfg, err := config.Load(path)
	if err != nil {
		return nil, err
	}
	c.cfg = cfg
	return cfg, nil
}

func (c *Ctx) first(flag, env string) string {
	if v := c.String(flag); v != "" {
		return v
	}
	return c.env.Getenv(env)
}

// Client 是本次运行要访问的面板：--url 和 --token（或用于 CI 的
// CPX_URL 和 CPX_TOKEN），否则使用配置文件。
func (c *Ctx) Client() (*api.Client, error) {
	if c.client != nil {
		return c.client, nil
	}
	opts := api.Options{Lang: Locale()}
	token, rawURL := c.first("token", "CPX_TOKEN"), c.first("url", "CPX_URL")
	profileName := c.first("profile", "CPX_PROFILE")
	if token == "" || rawURL == "" || profileName != "" {
		cfg, err := c.config()
		if err != nil {
			return nil, err
		}
		name, p := cfg.Get(profileName)
		if p == nil && token == "" {
			if profileName != "" {
				return nil, fmt.Errorf("%s", T("There is no profile called %s; profiles: cpx profile list", profileName))
			}
			return nil, fmt.Errorf("%s", T("Not signed in yet. First: cpx login <panel-address>"))
		}
		if p != nil {
			c.profileName, c.profile = name, p
			opts.URL, opts.Token, opts.Fingerprint, opts.Connect = p.URL, p.Token, p.Fingerprint, p.Connect
		}
	}
	if rawURL != "" {
		opts.URL = rawURL
		if c.profile == nil || c.profile.URL != rawURL {
			opts.Fingerprint, opts.Connect = "", ""
		}
	}
	if token != "" {
		opts.Token = token
	}
	if fp := c.env.Getenv("CPX_FINGERPRINT"); fp != "" {
		opts.Fingerprint = fp
	}
	if opts.URL == "" {
		return nil, fmt.Errorf("%s", T("No panel address: give it with --url or CPX_URL."))
	}
	client, err := api.New(opts)
	if err != nil {
		return nil, err
	}
	c.client = client
	return client, nil
}
