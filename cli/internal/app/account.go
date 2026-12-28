package app

import (
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"runtime"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/cli/internal/api"
	"github.com/ScriptElite/cpx/cli/internal/config"
	. "github.com/ScriptElite/cpx/cli/internal/i18n"
	"github.com/ScriptElite/cpx/cli/internal/version"
)

// me 是 GET /me 的结果：密钥或令牌所代表的身份。
type me struct {
	Kind     string `json:"kind"`
	Name     string `json:"name"`
	Email    string `json:"email"`
	Account  string `json:"account"`
	Role     string `json:"role"`
	RoleName string `json:"role_name"`
	Customer string `json:"customer"`
	App      string `json:"app"`
	Key      *struct {
		Name      string `json:"name"`
		Kind      string `json:"kind"`
		Scope     string `json:"scope"`
		ExpiresAt string `json:"expires_at"`
	} `json:"key"`
	Server struct {
		Hostname string `json:"hostname"`
		Version  string `json:"version"`
	} `json:"server"`
}

// me 每次运行只向面板查询一次。
func (c *Ctx) me() (*me, error) {
	if c.who != nil {
		return c.who, nil
	}
	client, err := c.Client()
	if err != nil {
		return nil, err
	}
	resp, err := client.Get(c, "/me", nil)
	if err != nil {
		return nil, err
	}
	var m me
	if err := resp.Decode(&m); err != nil {
		return nil, err
	}
	c.who = &m
	return &m, nil
}

const (
	panelConfig = "/etc/cpx/panel.json"
	panelDir    = "/opt/cpx/current/panel"
	defaultPort = "8443"
)

func accountCommands() []*Command {
	return []*Command{
		{
			Name: "login", Group: T("Account"), Args: T("[panel-address]"), MaxArgs: 1,
			Short: T("Signs in to a panel"),
			Long: T("Signs in to a Cpx panel. An approval page opens in the browser; when you approve it, a key is created for this computer and listed under Account security.\n\n" +
				"For CI or scripts, pass an API key with --token, or a token from an application's Access and API section. On the server itself as root, --local signs in without a browser."),
			Examples: []string{
				"cpx login panel.example.com:8443",
				"cpx login https://panel.example.com:8443 --token sfx_…",
				"sudo cpx login --local",
			},
			Flags: func(f *Flags) {
				f.Bool("local", "", T("On the server as root, without a browser"))
				f.String("email", "", T("email"), T("--local: the administrator the key acts as (default: the first full administrator)"))
				f.Bool("read-only", "", T("--local: a key that can only read"))
				f.String("fingerprint", "", "sha256", T("The expected SHA-256 fingerprint of the panel's certificate"))
				f.Bool("no-browser", "", T("Does not open the browser; only prints the link"))
			},
			Run: login,
		},
		{
			Name: "setup-url", Group: T("Account"),
			Short: T("Prints a new panel's setup link"),
			Long: T("Creates a one-time setup link for a panel that has no administrator yet. Whoever opens it creates the first administrator account and continues to the setup wizard. The link is valid for 24 hours; a newer one replaces it.\n\n" +
				"install.sh writes the first link at the end of installation. Runs on the server itself as root."),
			Examples: []string{"sudo cpx setup-url"},
			Run:      setupURL,
		},
		{
			Name: "reset-password", Group: T("Account"), Args: T("<email>"), MinArgs: 1, MaxArgs: 1,
			Short: T("Prints a password reset link for an account"),
			Long: T("Creates a one-time password reset link for an administrator, customer or team member account. Whoever opens it sets a new password; two-step verification is still asked at sign-in. The link is valid for 60 minutes; a newer one replaces it.\n\n" +
				"Use it when the panel cannot send mail or the message did not arrive. Runs on the server itself as root."),
			Examples: []string{"sudo cpx reset-password jane@example.com"},
			Run:      resetPassword,
		},
		{
			Name: "change-email", Group: T("Account"), Args: T("<old-email> <new-email>"), MinArgs: 2, MaxArgs: 2,
			Short: T("Changes an account's email address at once"),
			Long: T("Changes the sign-in address of an administrator, customer or team member account without waiting for a verification link. Notification recipients, the Let's Encrypt contact address and the customer record move to the new address too; a pending address change is cancelled.\n\n" +
				"Use it when the verification email sent to the new address did not arrive. Runs on the server itself as root."),
			Examples: []string{"sudo cpx change-email jane@example.com jane@example.com"},
			Run:      changeEmail,
		},
		{
			Name: "logout", Group: T("Account"),
			Short: T("Signs out of the profile and closes its key on the panel"),
			Run:   logout,
		},
		{
			Name: "profile", Aliases: []string{"profiles"}, Group: T("Account"),
			Short: T("Lists the panels you are signed in to and switches between them"),
			Subs: []*Command{
				{Name: "list", Aliases: []string{"ls"}, Short: T("Lists the profiles"), Run: profileList},
				{Name: "use", Args: T("<name>"), MinArgs: 1, MaxArgs: 1, Short: T("Changes the default profile"), Run: profileUse, Complete: completeProfiles},
				{Name: "remove", Aliases: []string{"rm"}, Args: T("<name>"), MinArgs: 1, MaxArgs: 1, Short: T("Deletes the profile and closes its key on the panel"), Complete: completeProfiles, Run: func(c *Ctx) error {
					c.global.values["profile"] = []string{c.Args[0]}
					return logout(c)
				}},
			},
		},
		{Name: "whoami", Group: T("Account"), Short: T("Shows who you are signed in as, and on which panel"), Run: whoami},
		{Name: "status", Group: T("Account"), Short: T("Shows the server's state and what needs attention"), Run: status},
		{
			Name: "fingerprint", Group: T("Account"), Args: T("[panel-address]"), MaxArgs: 1,
			Short: T("Prints the fingerprint of the panel's certificate"),
			Long:  T("Prints the SHA-256 fingerprint of the certificate the panel shows. Run it on the server without an address and compare it with what your computer shows at the first sign-in."),
			Run:   fingerprint,
		},
	}
}

// clientName 是审批页面和“账户安全”中显示的这台电脑的名称。
func (c *Ctx) clientName() string {
	host, _ := c.env.Hostname()
	if host == "" {
		host = "cpx"
	}
	osName := map[string]string{"darwin": "macOS", "linux": "Linux"}[runtime.GOOS]
	if osName == "" {
		osName = runtime.GOOS
	}
	return host + " · " + osName
}

func login(c *Ctx) error {
	if c.Bool("local") {
		return loginLocal(c)
	}
	raw := c.first("url", "CPX_URL")
	if len(c.Args) > 0 {
		raw = c.Args[0]
	}
	if raw == "" {
		return usageErr(T("Write the panel's address: cpx login panel.example.com:8443"))
	}
	u, err := api.NormalizeURL(raw)
	if err != nil {
		return usageErr(T("%s is not a panel address.", raw))
	}
	u, fp, err := c.trust(u, "", c.String("fingerprint"))
	if err != nil {
		return err
	}
	token := c.first("token", "CPX_TOKEN")
	if token == "" {
		if token, err = c.approveInBrowser(u, fp); err != nil {
			return err
		}
	}
	return c.signIn(&config.Profile{URL: u.String(), Token: token, Fingerprint: fp})
}

// trust 检查面板的证书。电脑信任的证书无需处理；其他证书（面板自签的，
// 即 Let's Encrypt 之前）在用户接受后按其指纹固定。未写端口时，
// 会在尝试 443 之后尝试面板自己的 8443。
func (c *Ctx) trust(u *url.URL, connect, want string) (*url.URL, string, error) {
	if u.Scheme == "http" {
		return u, "", nil
	}
	chain, err := api.Certificate(c, u, connect)
	if err != nil && u.Port() == "" && connect == "" {
		alt := *u
		alt.Host = net.JoinHostPort(u.Hostname(), defaultPort)
		if chain2, err2 := api.Certificate(c, &alt, ""); err2 == nil {
			u, chain, err = &alt, chain2, nil
		}
	}
	if err != nil {
		return nil, "", fmt.Errorf("%s", T("Could not connect to %s: %s", api.HostPort(u), err))
	}
	if api.Verify(chain, u.Hostname()) == nil {
		return u, "", nil
	}
	fp := api.Fingerprint(chain[0])
	if want != "" {
		if api.Normalize(want) != fp {
			return nil, "", fmt.Errorf("%s", T("The panel's certificate fingerprint is not the expected one.\n  Expected: %s\n  Got:      %s\nNot connected.", api.Format(want), api.Format(fp)))
		}
		return u, fp, nil
	}
	cert := chain[0]
	c.note("%s", T("Your computer does not know this panel's certificate; most likely the panel's own one, before Let's Encrypt."))
	c.note("  %s %s", c.dim(T("Name:")), cert.Subject.CommonName)
	c.note("  %s %s", c.dim(T("Valid until:")), cert.NotAfter.Local().Format("2006-01-02"))
	c.note("  %s %s", c.dim("SHA-256:"), api.Format(fp))
	c.note("%s", T("On the server, cpx fingerprint should show the same value."))
	if !c.env.Interactive {
		return nil, "", usageErr(T("Once you have checked it, give the fingerprint: --fingerprint %s", fp))
	}
	if err := c.confirm(T("Trust this certificate?")); err != nil {
		return nil, "", err
	}
	return u, fp, nil
}

// approveInBrowser 是浏览器登录：面板显示代码，用户批准后收取密钥。
func (c *Ctx) approveInBrowser(u *url.URL, fp string) (string, error) {
	client, err := api.New(api.Options{URL: u.String(), Fingerprint: fp, Lang: Locale()})
	if err != nil {
		return "", err
	}
	resp, err := client.Do(c, http.MethodPost, "/cli/login", nil, map[string]string{"client": c.clientName()})
	if err != nil {
		return "", err
	}
	var start struct {
		Code      string `json:"code"`
		Device    string `json:"device"`
		URL       string `json:"url"`
		Interval  int    `json:"interval"`
		ExpiresIn int    `json:"expires_in"`
	}
	if err := json.Unmarshal(resp.Body, &start); err != nil {
		return "", err
	}
	c.note("%s\n\n  %s\n\n  %s %s\n", T("Open this page in the browser and approve the code:"), c.bold(start.URL), c.dim(T("Code:")), c.bold(start.Code))
	if !c.Bool("no-browser") && c.env.OpenBrowser != nil {
		_ = c.env.OpenBrowser(start.URL)
	}
	c.note("%s", c.dim(T("Waiting for approval… (Ctrl+C to give up)")))
	interval := time.Duration(max(start.Interval, 1)) * c.env.Interval
	for {
		if err := c.sleep(interval); err != nil {
			return "", err
		}
		resp, err := client.Do(c, http.MethodPost, "/cli/login/token", nil, map[string]string{"device": start.Device})
		var apiErr *api.Error
		if errors.As(err, &apiErr) && apiErr.Status == http.StatusTooManyRequests {
			interval += c.env.Interval
			continue
		}
		if err != nil {
			return "", err
		}
		if resp.Status == http.StatusAccepted {
			continue
		}
		var got struct {
			Key string `json:"key"`
		}
		if err := json.Unmarshal(resp.Body, &got); err != nil || got.Key == "" {
			return "", fmt.Errorf("%s", T("The panel's answer could not be read."))
		}
		return got.Key, nil
	}
}

// signIn 用 /me 校验密钥，并将其保存为配置文件。
func (c *Ctx) signIn(p *config.Profile) error {
	client, err := api.New(api.Options{URL: p.URL, Token: p.Token, Fingerprint: p.Fingerprint, Connect: p.Connect, Lang: Locale()})
	if err != nil {
		return err
	}
	c.client = client
	who, err := c.me()
	if err != nil {
		return err
	}
	p.Kind, p.Name, p.Email, p.Account, p.App = who.Kind, who.Name, who.Email, who.Account, who.App
	cfg, err := c.config()
	if err != nil {
		return err
	}
	name := c.String("profile")
	if name == "" {
		name = client.URL().Hostname()
		if who.Kind == "token" && who.App != "" {
			name = who.App
		}
	}
	cfg.Put(name, p)
	if err := cfg.Save(); err != nil {
		return err
	}
	if c.json {
		return c.printJSON(mustJSON(map[string]any{"profile": name, "url": p.URL, "kind": who.Kind, "name": who.Name, "email": who.Email, "account": who.Account, "app": who.App}))
	}
	host := client.URL().Host
	if who.Kind == "token" {
		c.println(c.green("✓") + " " + T("Connected to %s with the token of %s (%s).", host, who.App, who.RoleName))
	} else {
		c.println(c.green("✓") + " " + T("Signed in to %s as %s (%s).", host, who.Name, who.RoleName))
	}
	if len(cfg.Profiles) > 1 {
		c.println(c.dim(T("Profile: %s · for the others: cpx profile list", name)))
	}
	return nil
}

func mustJSON(v any) json.RawMessage {
	data, _ := json.Marshal(v)
	return data
}

// loginLocal 在服务器上以 root 登录：由面板自己生成密钥
// （cpx:cli-key），并通过回环地址访问面板。
func loginLocal(c *Ctx) error {
	if c.env.Geteuid() != 0 {
		return fmt.Errorf("%s", T("cpx login --local runs on the server itself as root: sudo cpx login --local"))
	}
	host, _ := c.env.Hostname()
	args := []string{"cpx:cli-key", "--client", host + " (root)"}
	if e := c.String("email"); e != "" {
		args = append(args, "--email", e)
	}
	if c.Bool("read-only") {
		args = append(args, "--read-only")
	}
	out, err := localArtisan(c, args...)
	if err != nil {
		return fmt.Errorf("%s", T("The panel could not make a key: %s", err))
	}
	var key struct {
		Key     string `json:"key"`
		URL     string `json:"url"`
		Connect string `json:"connect"`
	}
	if err := json.Unmarshal(lastLine(out), &key); err != nil || key.Key == "" {
		return fmt.Errorf("%s", T("The panel's answer could not be read."))
	}
	u, err := api.NormalizeURL(key.URL)
	if err != nil {
		return err
	}
	// 这里就是服务器本机：面板在回环地址上出示的任何证书都是它自己的。
	chain, err := api.Certificate(c, u, key.Connect)
	if err != nil {
		return fmt.Errorf("%s", T("Could not connect to %s: %s", key.Connect, err))
	}
	fp := ""
	if api.Verify(chain, u.Hostname()) != nil {
		fp = api.Fingerprint(chain[0])
	}
	return c.signIn(&config.Profile{URL: u.String(), Token: key.Key, Fingerprint: fp, Connect: key.Connect})
}

// localArtisan 在本服务器上以面板自身的用户运行面板的一个 artisan 命令，
// 并返回其输出。
func localArtisan(c *Ctx, args ...string) ([]byte, error) {
	raw, err := c.env.ReadFile(panelConfig)
	if err != nil {
		return nil, fmt.Errorf("%s", T("%s could not be read; Cpx does not seem to be installed on this server.", panelConfig))
	}
	var panel struct {
		PHP string `json:"php"`
	}
	if err := json.Unmarshal(raw, &panel); err != nil || panel.PHP == "" {
		return nil, fmt.Errorf("%s", T("%s could not be read.", panelConfig))
	}
	return c.env.Command(c, "runuser", append([]string{"-u", "cpx", "--", "env", "-C", panelDir, "php" + panel.PHP, "artisan"}, args...)...)
}

// setupURL 打印一次性的初始化链接：进入尚无管理员的面板的入口
// （install.sh 会打印第一个链接）。
func setupURL(c *Ctx) error {
	if c.env.Geteuid() != 0 {
		return fmt.Errorf("%s", T("cpx setup-url runs on the server itself as root: sudo cpx setup-url"))
	}
	out, err := localArtisan(c, "cpx:setup-url", "--json")
	var link struct {
		URL       string   `json:"url"`
		URLs      []string `json:"urls"`
		ExpiresAt string   `json:"expires_at"`
		Error     string   `json:"error"`
	}
	if jerr := json.Unmarshal(lastLine(out), &link); jerr != nil {
		if err != nil {
			return fmt.Errorf("%s", T("The panel could not make a setup link: %s", err))
		}
		return fmt.Errorf("%s", T("The panel's answer could not be read."))
	}
	if link.Error != "" {
		return fmt.Errorf("%s", link.Error)
	}
	if c.json {
		return c.printJSON(lastLine(out))
	}
	until := link.ExpiresAt
	if t, err := time.Parse(time.RFC3339, link.ExpiresAt); err == nil {
		until = t.Local().Format("2006-01-02 15:04")
	}
	c.note("%s", T("Setup link: works once, until %s. The previous link no longer works.", until))
	for _, u := range link.URLs {
		c.println(u)
	}
	return nil
}

// resetPassword 为账户打印一次性的密码重置链接：当面板无法发送邮件时
// 的找回入口。
func resetPassword(c *Ctx) error {
	if c.env.Geteuid() != 0 {
		return fmt.Errorf("%s", T("cpx reset-password runs on the server itself as root: sudo cpx reset-password <email>"))
	}
	out, err := localArtisan(c, "cpx:reset-link", "--json", "--", c.Args[0])
	var link struct {
		Email     string   `json:"email"`
		URLs      []string `json:"urls"`
		ExpiresAt string   `json:"expires_at"`
		Error     string   `json:"error"`
	}
	if jerr := json.Unmarshal(lastLine(out), &link); jerr != nil {
		if err != nil {
			return fmt.Errorf("%s", T("The panel could not make a reset link: %s", err))
		}
		return fmt.Errorf("%s", T("The panel's answer could not be read."))
	}
	if link.Error != "" {
		return fmt.Errorf("%s", link.Error)
	}
	if c.json {
		return c.printJSON(lastLine(out))
	}
	until := link.ExpiresAt
	if t, err := time.Parse(time.RFC3339, link.ExpiresAt); err == nil {
		until = t.Local().Format("2006-01-02 15:04")
	}
	c.note("%s", T("Password reset link for %s: works once, until %s. The previous link no longer works.", link.Email, until))
	for _, u := range link.URLs {
		c.println(u)
	}
	return nil
}

// changeEmail 立即将账户迁移到新的登录地址：确认链接无法送达时
// 的处理方式。
func changeEmail(c *Ctx) error {
	if c.env.Geteuid() != 0 {
		return fmt.Errorf("%s", T("cpx change-email runs on the server itself as root: sudo cpx change-email <old-email> <new-email>"))
	}
	out, err := localArtisan(c, "cpx:change-email", "--json", "--", c.Args[0], c.Args[1])
	var res struct {
		Old   string `json:"old"`
		Email string `json:"email"`
		Error string `json:"error"`
	}
	if jerr := json.Unmarshal(lastLine(out), &res); jerr != nil {
		if err != nil {
			return fmt.Errorf("%s", T("The panel could not change the email address: %s", err))
		}
		return fmt.Errorf("%s", T("The panel's answer could not be read."))
	}
	if res.Error != "" {
		return fmt.Errorf("%s", res.Error)
	}
	if c.json {
		return c.printJSON(lastLine(out))
	}
	c.note("%s", T("The email address changed from %s to %s. Sign in with it.", res.Old, res.Email))
	return nil
}

func lastLine(out []byte) []byte {
	lines := strings.Split(strings.TrimSpace(string(out)), "\n")
	return []byte(lines[len(lines)-1])
}

func logout(c *Ctx) error {
	cfg, err := c.config()
	if err != nil {
		return err
	}
	name, p := cfg.Get(c.first("profile", "CPX_PROFILE"))
	if p == nil {
		return fmt.Errorf("%s", T("There is no profile to sign out of."))
	}
	closed := false
	if client, err := api.New(api.Options{URL: p.URL, Token: p.Token, Fingerprint: p.Fingerprint, Connect: p.Connect, Lang: Locale(), Timeout: 15 * time.Second}); err == nil {
		if resp, err := client.Do(c, http.MethodDelete, "/me", nil, nil); err == nil {
			closed = resp.Status == http.StatusNoContent
		}
	}
	cfg.Remove(name)
	if err := cfg.Save(); err != nil {
		return err
	}
	if closed {
		return c.done(nil, T("Signed out of the %s profile; the key is closed on the panel.", name))
	}
	return c.done(nil, T("Signed out of the %s profile.", name))
}

func profileList(c *Ctx) error {
	cfg, err := c.config()
	if err != nil {
		return err
	}
	current, _ := cfg.Get("")
	if c.json {
		var out []map[string]any
		for _, n := range cfg.Names() {
			p := cfg.Profiles[n]
			out = append(out, map[string]any{"name": n, "current": n == current, "url": p.URL, "kind": p.Kind, "account": p.Account, "user": p.Name, "email": p.Email, "app": p.App})
		}
		if out == nil {
			out = []map[string]any{}
		}
		return c.printJSON(mustJSON(out))
	}
	if len(cfg.Profiles) == 0 {
		c.empty(T("Not signed in yet. First: cpx login <panel-address>"))
		return nil
	}
	var rows [][]string
	for _, n := range cfg.Names() {
		p := cfg.Profiles[n]
		mark := " "
		if n == current {
			mark = c.green("*")
		}
		who := p.Name
		if p.Email != "" {
			who += " <" + p.Email + ">"
		}
		if p.Kind == "token" {
			who = T("%s token", p.App)
		}
		rows = append(rows, []string{mark + " " + n, p.URL, who})
	}
	c.table([]string{T("Profile"), T("Panel"), T("Account")}, rows)
	return nil
}

func profileUse(c *Ctx) error {
	cfg, err := c.config()
	if err != nil {
		return err
	}
	if cfg.Profiles[c.Args[0]] == nil {
		return fmt.Errorf("%s", T("There is no profile called %s; profiles: cpx profile list", c.Args[0]))
	}
	cfg.Current = c.Args[0]
	if err := cfg.Save(); err != nil {
		return err
	}
	return c.done(nil, T("The default profile is now %s.", c.Args[0]))
}

func completeProfiles(c *Ctx, n int) []string {
	cfg, err := c.config()
	if err != nil || n > 0 {
		return nil
	}
	return cfg.Names()
}

func whoami(c *Ctx) error {
	who, err := c.me()
	if err != nil {
		return err
	}
	if c.json {
		resp, _ := c.client.Get(c, "/me", nil)
		return c.printJSON(resp.Data())
	}
	rows := [][2]string{}
	if who.Kind == "token" {
		rows = append(rows, [2]string{T("Token"), who.Name}, [2]string{T("Application"), who.App}, [2]string{T("Access"), who.RoleName})
	} else {
		person := who.Name
		if who.Email != "" {
			person += " <" + who.Email + ">"
		}
		rows = append(rows, [2]string{T("Account"), person}, [2]string{T("Role"), who.RoleName}, [2]string{T("Customer"), who.Customer})
		if who.Key != nil {
			scope := T("read and write")
			if who.Key.Scope == "read" {
				scope = T("read only")
			}
			rows = append(rows, [2]string{T("Key"), who.Key.Name + " · " + scope}, [2]string{T("Expires"), when(who.Key.ExpiresAt)})
		}
	}
	server := c.client.URL().Host
	if who.Server.Version != "" {
		server += " · Cpx " + who.Server.Version
	}
	rows = append(rows, [2]string{T("Panel"), server}, [2]string{T("Profile"), c.profileName})
	c.pairs(rows)
	return nil
}

func status(c *Ctx) error {
	who, err := c.me()
	if err != nil {
		return err
	}
	if who.Account != "admin" {
		return whoami(c)
	}
	resp, err := c.client.Get(c, "/server", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(s struct {
		Hostname string `json:"hostname"`
		Panel    string `json:"panel_hostname"`
		Port     int    `json:"panel_port"`
		Version  string `json:"version"`
		Timezone string `json:"timezone"`
		Sites    int    `json:"sites"`
		Clients  int    `json:"customers"`
		Problems []struct {
			Kind   string `json:"kind"`
			Title  string `json:"title"`
			Detail string `json:"detail"`
		} `json:"problems"`
	}) error {
		c.pairs([][2]string{
			{T("Server"), s.Hostname},
			{T("Panel"), panelAddress(s.Panel, s.Port)},
			{T("Version"), "Cpx " + s.Version},
			{T("Time zone"), s.Timezone},
			{T("Sites"), fmt.Sprint(s.Sites)},
			{T("Customers"), fmt.Sprint(s.Clients)},
		})
		c.println()
		if len(s.Problems) == 0 {
			c.println(c.green("✓") + " " + T("Nothing needs attention."))
			return nil
		}
		for _, p := range s.Problems {
			mark := c.yellow("!")
			if p.Kind == "danger" {
				mark = c.red("✗")
			}
			c.println(mark + " " + p.Title)
			if p.Detail != "" {
				c.println("  " + c.dim(p.Detail))
			}
		}
		return nil
	})
}

func fingerprint(c *Ctx) error {
	var u *url.URL
	connect := ""
	switch {
	case len(c.Args) > 0:
		var err error
		if u, err = api.NormalizeURL(c.Args[0]); err != nil {
			return usageErr(T("%s is not a panel address.", c.Args[0]))
		}
	default:
		// 在服务器上：以主机名访问回环地址上的面板。
		host := "localhost"
		if raw, err := c.env.ReadFile(panelConfig); err == nil {
			var panel struct {
				Hostname string `json:"hostname"`
			}
			if json.Unmarshal(raw, &panel) == nil && panel.Hostname != "" {
				host = panel.Hostname
			}
		}
		u = &url.URL{Scheme: "https", Host: net.JoinHostPort(host, defaultPort)}
		connect = net.JoinHostPort("127.0.0.1", defaultPort)
	}
	chain, err := api.Certificate(c, u, connect)
	if err != nil {
		return fmt.Errorf("%s", T("Could not connect to %s: %s", api.HostPort(u), err))
	}
	fp := api.Fingerprint(chain[0])
	if c.json {
		return c.printJSON(mustJSON(map[string]any{"host": u.Host, "sha256": fp, "subject": chain[0].Subject.CommonName, "not_after": chain[0].NotAfter.Format(time.RFC3339), "trusted": api.Verify(chain, u.Hostname()) == nil}))
	}
	c.println(api.Format(fp))
	return nil
}

func versionCommand() *Command {
	return &Command{
		Name: "version", Group: T("Other"), Short: T("Prints the version"),
		Run: func(c *Ctx) error {
			if c.json {
				return c.printJSON(mustJSON(map[string]string{"version": version.Version, "os": runtime.GOOS, "arch": runtime.GOARCH}))
			}
			c.printf("cpx %s (%s/%s)\n", version.Version, runtime.GOOS, runtime.GOARCH)
			return nil
		},
	}
}

// sleep 等待 d，或按 Ctrl+C 停止。
func (c *Ctx) sleep(d time.Duration) error {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-c.Done():
		return c.Err()
	case <-t.C:
		return nil
	}
}

// panelAddress 是 host:port，面板地址尚未设置时为 "—"。
func panelAddress(host string, port int) string {
	if strings.TrimSpace(host) == "" {
		return "—"
	}
	return fmt.Sprintf("%s:%d", host, port)
}
