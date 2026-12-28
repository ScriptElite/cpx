package app

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/url"
	"sort"
	"strconv"
	"strings"

	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

// --- 邮件 --------------------------------------------------------------

func mailCommands() *Command {
	passwordFlag := func(f *Flags) {
		f.Bool("password-stdin", "", T("Reads the password from standard input (without it the panel makes a strong one and shows it once)"))
	}
	return &Command{
		Name: "mail", Group: T("Hosting"),
		Short: T("Mail domains, mailboxes and forwarders"),
		Subs: []*Command{
			{Name: "domains", Short: T("Lists the domains with mail on"), Run: mailDomains},
			{Name: "enable", Args: T("<domain>"), MinArgs: 1, MaxArgs: 1, Short: T("Turns on mail for a domain (the DNS records are written for you)"), Complete: completeSites, Run: mailEnable},
			{Name: "list", Aliases: []string{"ls"}, Args: T("<domain>"), MinArgs: 1, MaxArgs: 1, Short: T("Lists the mailboxes and forwarders"), Complete: completeMailDomains, Run: mailList},
			{
				Name: "create", Aliases: []string{"add"}, Args: T("<address>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Creates a mailbox"),
				Flags: func(f *Flags) {
					passwordFlag(f)
					f.String("quota", "", "MB", T("Quota in MB (default: the server's; 0 is unlimited)"))
				},
				Examples: []string{"cpx mail create orders@example.com", "printf '%s' \"$PASSWORD\" | cpx mail create info@example.com --password-stdin"},
				Run:      mailCreate,
			},
			{
				Name: "password", Args: T("<address>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Changes a mailbox's password"),
				Flags: passwordFlag,
				Run:   mailPassword,
			},
			{Name: "quota", Args: T("<address> <MB>"), MinArgs: 2, MaxArgs: 2, Short: T("Changes a mailbox's quota (0 is unlimited)"), Run: mailQuota},
			{Name: "delete", Aliases: []string{"rm"}, Args: T("<address>"), MinArgs: 1, MaxArgs: 1, Short: T("Deletes a mailbox"), Run: mailDelete},
			{
				Name: "forward", Args: T("<address> <target>…"), MinArgs: 2, MaxArgs: -1,
				Short:    T("Forwards an address to other addresses (*@domain: catch-all)"),
				Examples: []string{"cpx mail forward sales@example.com alex@example.com jane@gmail.com", "cpx mail forward '*@example.com' info@example.com"},
				Run:      mailForward,
			},
			{Name: "unforward", Args: T("<address>"), MinArgs: 1, MaxArgs: 1, Short: T("Deletes a forwarder"), Run: mailUnforward},
		},
	}
}

func completeMailDomains(c *Ctx, n int) []string {
	if n > 0 {
		return nil
	}
	resp, err := c.get("/mail/domains", nil)
	if err != nil {
		return nil
	}
	var list []struct {
		Name string `json:"name"`
	}
	_ = resp.Decode(&list)
	var out []string
	for _, d := range list {
		out = append(out, d.Name)
	}
	return out
}

// address 拆分 info@example.com。
func address(s string) (string, string, error) {
	local, domain, ok := strings.Cut(strings.ToLower(strings.TrimSpace(s)), "@")
	if !ok || local == "" || domain == "" {
		return "", "", usageErr(T("%s is not an email address.", s))
	}
	return local, domain, nil
}

func mailDomains(c *Ctx) error {
	resp, err := c.get("/mail/domains", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []struct {
		Name       string `json:"name"`
		Status     string `json:"status"`
		Mailboxes  int    `json:"mailboxes"`
		Forwarders int    `json:"forwarders"`
		LastError  string `json:"last_error"`
	}) error {
		if len(list) == 0 {
			c.empty(T("Mail is not on for any domain. To turn it on: cpx mail enable <domain>"))
			return nil
		}
		var rows [][]string
		for _, d := range list {
			rows = append(rows, []string{d.Name, c.status(d.Status), strconv.Itoa(d.Mailboxes), strconv.Itoa(d.Forwarders)})
		}
		c.table([]string{T("Domain"), T("State"), T("Mailbox"), T("Forwarder")}, rows)
		return nil
	})
}

func mailEnable(c *Ctx) error {
	resp, err := c.send(http.MethodPost, "/mail/domains", map[string]string{"name": c.Args[0]})
	if err != nil {
		return err
	}
	return c.done(resp, T("Turning on mail for %s; the MX, SPF, DKIM and DMARC records are being written.", c.Args[0]))
}

type mailbox struct {
	Address   string   `json:"address"`
	Name      string   `json:"name"`
	QuotaMB   int      `json:"quota_mb"`
	Usage     float64  `json:"usage_bytes"`
	ForwardTo []string `json:"forward_to"`
	Password  string   `json:"password"`
}

func mailList(c *Ctx) error {
	resp, err := c.get("/mail/domains/"+esc(c.Args[0]), nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(d struct {
		Name       string    `json:"name"`
		Status     string    `json:"status"`
		Mailboxes  []mailbox `json:"mailboxes"`
		Forwarders []struct {
			Address string   `json:"address"`
			To      []string `json:"to"`
		} `json:"forwarders"`
	}) error {
		if len(d.Mailboxes)+len(d.Forwarders) == 0 {
			c.empty(T("%s has no mailboxes or forwarders.", d.Name))
			return nil
		}
		var rows [][]string
		for _, m := range d.Mailboxes {
			quota := T("unlimited")
			if m.QuotaMB > 0 {
				quota = bytesText(float64(m.QuotaMB) * 1024 * 1024)
			}
			rows = append(rows, []string{m.Address, T("Mailbox"), bytesText(m.Usage) + " / " + quota})
		}
		for _, f := range d.Forwarders {
			rows = append(rows, []string{f.Address, T("Forwarder"), "→ " + strings.Join(f.To, ", ")})
		}
		c.table([]string{T("Address"), T("Type"), T("Detail")}, rows)
		return nil
	})
}

// shownOnce 打印面板生成的密码：该密码不会被保存到任何地方。
func (c *Ctx) shownOnce(label, secret string) {
	if secret == "" {
		return
	}
	c.println()
	c.printf("  %s %s\n", c.dim(label), c.bold(secret))
	c.println("  " + c.dim(T("This password is shown only now; the panel does not keep it.")))
}

func mailCreate(c *Ctx) error {
	local, domain, err := address(c.Args[0])
	if err != nil {
		return err
	}
	body := map[string]any{"name": local}
	if c.Bool("password-stdin") {
		pw, err := readSecret(c.env.Stdin)
		if err != nil {
			return err
		}
		body["password"] = pw
	}
	if c.Has("quota") {
		q, err := c.Int("quota", 0)
		if err != nil {
			return err
		}
		body["quota_mb"] = q
	}
	resp, err := c.send(http.MethodPost, "/mail/domains/"+esc(domain)+"/mailboxes", body)
	if err != nil {
		return err
	}
	if c.json {
		return c.printJSON(resp.Data())
	}
	var m mailbox
	_ = resp.Decode(&m)
	_ = c.done(nil, T("%s created.", m.Address))
	c.shownOnce(T("Password:"), m.Password)
	return nil
}

func mailPassword(c *Ctx) error {
	local, domain, err := address(c.Args[0])
	if err != nil {
		return err
	}
	body := map[string]any{"generate": true}
	if c.Bool("password-stdin") {
		pw, err := readSecret(c.env.Stdin)
		if err != nil {
			return err
		}
		body = map[string]any{"password": pw}
	}
	resp, err := c.send(http.MethodPatch, "/mail/domains/"+esc(domain)+"/mailboxes/"+esc(local), body)
	if err != nil {
		return err
	}
	if c.json {
		return c.printJSON(resp.Data())
	}
	var m mailbox
	_ = resp.Decode(&m)
	_ = c.done(nil, T("The password of %s changed; the new one works at once.", m.Address))
	c.shownOnce(T("New password:"), m.Password)
	return nil
}

func mailQuota(c *Ctx) error {
	local, domain, err := address(c.Args[0])
	if err != nil {
		return err
	}
	q, err := strconv.Atoi(c.Args[1])
	if err != nil || q < 0 {
		return usageErr(T("Write the quota in MB, for example 2048."))
	}
	resp, err := c.send(http.MethodPatch, "/mail/domains/"+esc(domain)+"/mailboxes/"+esc(local), map[string]int{"quota_mb": q})
	if err != nil {
		return err
	}
	return c.done(resp, T("%s quota updated.", c.Args[0]))
}

func mailDelete(c *Ctx) error {
	local, domain, err := address(c.Args[0])
	if err != nil {
		return err
	}
	if err := c.confirm(T("Delete %s and all the mail in it?", c.Args[0])); err != nil {
		return err
	}
	resp, err := c.send(http.MethodDelete, "/mail/domains/"+esc(domain)+"/mailboxes/"+esc(local), nil)
	if err != nil {
		return err
	}
	return c.done(resp, T("%s deleted; its mail is deleted in 10 minutes.", c.Args[0]))
}

func mailForward(c *Ctx) error {
	local, domain, err := address(c.Args[0])
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodPut, "/mail/domains/"+esc(domain)+"/forwarders/"+esc(local), map[string]any{"to": c.Args[1:]})
	if err != nil {
		return err
	}
	return c.done(resp, T("%s → %s", c.Args[0], strings.Join(c.Args[1:], ", ")))
}

func mailUnforward(c *Ctx) error {
	local, domain, err := address(c.Args[0])
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodDelete, "/mail/domains/"+esc(domain)+"/forwarders/"+esc(local), nil)
	if err != nil {
		return err
	}
	return c.done(resp, T("The forwarder %s deleted.", c.Args[0]))
}

// --- 数据库 ------------------------------------------------------------

func dbCommands() *Command {
	return &Command{
		Name: "db", Aliases: []string{"databases", "database"}, Group: T("Hosting"),
		Short: T("The sites' databases"),
		Subs: []*Command{
			{
				Name: "list", Aliases: []string{"ls"}, Short: T("Lists the databases"),
				Flags: func(f *Flags) { f.String("site", "", T("site"), T("Only this site's databases")) },
				Run:   dbList,
			},
			{
				Name: "create", Aliases: []string{"add"}, Args: T("<site> <name>"), MinArgs: 2, MaxArgs: 2,
				Short: T("Creates a database and its user"),
				Long:  T("Creates a database and a user with the same name. The site's prefix (shop_) is added to the names; without a password the panel makes a strong one and shows it once with the connection details."),
				Flags: func(f *Flags) {
					f.String("user", "", T("name"), T("The user's name (default: the database's)"))
					f.Bool("no-user", "", T("Makes no user"))
					f.Bool("password-stdin", "", T("Reads the user's password from standard input"))
					f.String("access", "", "all|read", T("The user's access (default: all)"))
					f.String("server", "", "mysql|postgresql", T("Database server (default: the first one installed)"))
				},
				Examples: []string{"cpx db create store.example.com shop"},
				Complete: completeSites,
				Run:      dbCreate,
			},
			{
				Name: "delete", Aliases: []string{"rm"}, Args: T("<name>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Deletes a database (backs it up first)"),
				Flags: func(f *Flags) { f.Bool("no-backup", "", T("Takes no backup before deleting")) },
				Run:   dbDelete,
			},
		},
	}
}

func dbList(c *Ctx) error {
	q := url.Values{}
	if s := c.String("site"); s != "" {
		q.Set("site", s)
	}
	resp, err := c.get("/databases", q)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []struct {
		Name   string  `json:"name"`
		Server string  `json:"server"`
		Site   string  `json:"site"`
		Size   float64 `json:"size_bytes"`
		Tables *int    `json:"tables"`
		Users  []struct {
			Name string `json:"name"`
		} `json:"users"`
	}) error {
		if len(list) == 0 {
			c.empty(T("No databases. To create one: cpx db create <site> <name>"))
			return nil
		}
		var rows [][]string
		for _, d := range list {
			var users []string
			for _, u := range d.Users {
				users = append(users, u.Name)
			}
			rows = append(rows, []string{d.Name, d.Server, orDash(d.Site), bytesText(d.Size), orDash(strings.Join(users, ", "))})
		}
		c.table([]string{T("Database"), T("Server"), T("Site"), T("Size"), T("Users")}, rows)
		return nil
	})
}

func dbCreate(c *Ctx) error {
	body := map[string]any{"site": c.Args[0], "name": c.Args[1]}
	if c.Bool("no-user") {
		body["user"] = ""
	} else if u := c.String("user"); u != "" {
		body["user"] = u
	}
	if c.Bool("password-stdin") {
		pw, err := readSecret(c.env.Stdin)
		if err != nil {
			return err
		}
		body["password"] = pw
	}
	for _, k := range []string{"access", "server"} {
		if v := c.String(k); v != "" {
			body[k] = v
		}
	}
	resp, err := c.send(http.MethodPost, "/databases", body)
	if err != nil {
		return err
	}
	if c.json {
		return c.printJSON(resp.Data())
	}
	var d struct {
		Name       string            `json:"name"`
		Connection map[string]string `json:"connection"`
	}
	_ = resp.Decode(&d)
	_ = c.done(nil, T("Database %s created.", d.Name))
	if len(d.Connection) > 0 {
		c.println()
		order := []string{"driver", "host", "port", "database", "username", "password"}
		env := map[string]string{"driver": "DB_CONNECTION", "host": "DB_HOST", "port": "DB_PORT", "database": "DB_DATABASE", "username": "DB_USERNAME", "password": "DB_PASSWORD"}
		for _, k := range order {
			c.printf("  %s=%s\n", env[k], d.Connection[k])
		}
		c.println("  " + c.dim(T("This password is shown only now; the panel does not keep it.")))
	}
	return nil
}

func dbDelete(c *Ctx) error {
	if err := c.confirm(T("Delete the database %s?", c.Args[0])); err != nil {
		return err
	}
	path := "/databases/" + esc(c.Args[0])
	if c.Bool("no-backup") {
		path += "?backup=0"
	}
	resp, err := c.send(http.MethodDelete, path, nil)
	if err != nil {
		return err
	}
	if c.Bool("no-backup") {
		return c.done(resp, T("%s deleted.", c.Args[0]))
	}
	return c.done(resp, T("%s deleted; a copy is in the backups.", c.Args[0]))
}

// --- 备份 --------------------------------------------------------------

type backup struct {
	ID          int     `json:"id"`
	Scope       string  `json:"scope"`
	Type        string  `json:"type"`
	Trigger     string  `json:"trigger"`
	Status      string  `json:"status"`
	Destination string  `json:"destination"`
	Encrypted   bool    `json:"encrypted"`
	Size        float64 `json:"size"`
	Error       string  `json:"error"`
	CreatedAt   string  `json:"created_at"`
	FinishedAt  string  `json:"finished_at"`
	Done        bool    `json:"done"`
	Items       []struct {
		Name       string   `json:"name"`
		Status     string   `json:"status"`
		Size       float64  `json:"size"`
		Parts      string   `json:"parts"`
		Restorable []string `json:"restorable"`
		Error      string   `json:"error"`
	} `json:"items"`
}

func backupCommands() *Command {
	return &Command{
		Name: "backups", Aliases: []string{"backup"}, Group: T("Hosting"),
		Short: T("Backups and restores"),
		Subs: []*Command{
			{
				Name: "list", Aliases: []string{"ls"}, Short: T("Lists the backups, newest first"),
				Flags: func(f *Flags) {
					f.String("site", "", T("site"), T("Only the backups with this site"))
					f.String("limit", "n", T("number"), T("At most how many backups (default: 20)"))
				},
				Run: backupsList,
			},
			{Name: "show", Args: T("<no>"), MinArgs: 1, MaxArgs: 1, Short: T("Shows what is in a backup"), Run: backupsShow},
			{
				Name: "create", Args: T("[site]"), MaxArgs: 1,
				Short:    T("Takes a backup now: of a site or (administrators) of the whole server"),
				Flags:    func(f *Flags) { f.Bool("wait", "", T("Waits until the backup ends")) },
				Complete: completeSites,
				Run:      backupsCreate,
			},
			{
				Name: "restore", Args: T("<no> <site>"), MinArgs: 2, MaxArgs: 2,
				Short: T("Restores a site from a backup"),
				Long:  T("Restores a site from a backup. The site as it is now is backed up first, so the restore can be undone too."),
				Flags: func(f *Flags) {
					f.Strings("only", "", T("part"), T("Only these: files, databases, mail, dns, certificates (comma separated)"))
					f.Bool("no-safety", "", T("Takes no safety backup first"))
					f.Bool("wait", "", T("Waits until the restore ends"))
				},
				Examples: []string{"cpx backups restore 42 store.example.com --only files,databases --wait"},
				Run:      backupsRestore,
			},
		},
	}
}

func backupsList(c *Ctx) error {
	q := url.Values{}
	if s := c.String("site"); s != "" {
		q.Set("site", s)
	}
	n, err := c.Int("limit", 20)
	if err != nil {
		return err
	}
	q.Set("limit", strconv.Itoa(n))
	resp, err := c.get("/backups", q)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []backup) error {
		if len(list) == 0 {
			c.empty(T("No backups. To take one: cpx backups create <site>"))
			return nil
		}
		var rows [][]string
		for _, b := range list {
			var names []string
			for _, i := range b.Items {
				names = append(names, i.Name)
			}
			what := strings.Join(names, ", ")
			if b.Scope == "server" {
				what = T("Whole server (%d)", len(b.Items))
			}
			rows = append(rows, []string{strconv.Itoa(b.ID), when(b.CreatedAt), what, c.status(b.Status), bytesText(b.Size), b.Destination})
		}
		c.table([]string{T("No"), T("Date"), T("Contents"), T("State"), T("Size"), T("Target")}, rows)
		return nil
	})
}

func (c *Ctx) printBackup(b backup) {
	c.pairs([][2]string{
		{T("Backup"), strconv.Itoa(b.ID)},
		{T("State"), c.status(b.Status)},
		{T("Date"), when(b.CreatedAt)},
		{T("Target"), b.Destination},
		{T("Size"), bytesText(b.Size)},
		{T("Error"), c.red(b.Error)},
	})
	if len(b.Items) == 0 {
		return
	}
	c.println()
	var rows [][]string
	for _, i := range b.Items {
		rows = append(rows, []string{i.Name, c.status(i.Status), bytesText(i.Size), orDash(strings.Join(i.Restorable, ", "))})
	}
	c.table([]string{T("Name"), T("State"), T("Size"), T("Restorable")}, rows)
}

func backupsShow(c *Ctx) error {
	if _, err := strconv.Atoi(c.Args[0]); err != nil {
		return usageErr(T("Write the backup's number; the numbers: cpx backups list"))
	}
	resp, err := c.get("/backups/"+c.Args[0], nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(b backup) error {
		c.printBackup(b)
		return nil
	})
}

func backupsCreate(c *Ctx) error {
	body := map[string]any{}
	if len(c.Args) > 0 {
		body["site"] = c.Args[0]
	}
	resp, err := c.send(http.MethodPost, "/backups", body)
	if err != nil {
		return err
	}
	var b backup
	_ = resp.Decode(&b)
	if !c.Bool("wait") {
		return c.done(resp, T("Taking backup %d; its state: cpx backups show %d", b.ID, b.ID))
	}
	if err := c.waitUntil(3*c.env.Interval, T("Taking backup %d…", b.ID), func() (bool, error) {
		if resp, err = c.get("/backups/"+strconv.Itoa(b.ID), nil); err != nil {
			return false, err
		}
		_ = resp.Decode(&b)
		return b.Done, nil
	}); err != nil {
		return err
	}
	if b.Status == "failed" {
		c.errorf("%s", T("Backup %d failed: %s", b.ID, orDash(b.Error)))
		return exitCode(1)
	}
	return c.done(resp, T("Backup %d is ready (%s).", b.ID, bytesText(b.Size)))
}

func backupsRestore(c *Ctx) error {
	if _, err := strconv.Atoi(c.Args[0]); err != nil {
		return usageErr(T("Write the backup's number; the numbers: cpx backups list"))
	}
	body := map[string]any{"site": c.Args[1]}
	if only := c.Strings("only"); len(only) > 0 {
		body["parts"] = only
	}
	if c.Bool("no-safety") {
		body["safety"] = false
	}
	if err := c.confirm(T("Restore %s from backup %s? What is in the backup replaces what is on the site now.", c.Args[1], c.Args[0])); err != nil {
		return err
	}
	resp, err := c.send(http.MethodPost, "/backups/"+c.Args[0]+"/restore", body)
	if err != nil {
		return err
	}
	var r struct {
		ID     int    `json:"id"`
		Status string `json:"status"`
		Error  string `json:"error"`
		Done   bool   `json:"done"`
	}
	_ = resp.Decode(&r)
	if !c.Bool("wait") {
		return c.done(resp, T("Restoring %s.", c.Args[1]))
	}
	if err := c.waitUntil(3*c.env.Interval, T("Restoring %s…", c.Args[1]), func() (bool, error) {
		if resp, err = c.get("/restores/"+strconv.Itoa(r.ID), nil); err != nil {
			return false, err
		}
		_ = resp.Decode(&r)
		return r.Done, nil
	}); err != nil {
		return err
	}
	if r.Status == "failed" {
		c.errorf("%s", T("The restore failed: %s", orDash(r.Error)))
		return exitCode(1)
	}
	return c.done(resp, T("%s restored.", c.Args[1]))
}

// --- 服务 --------------------------------------------------------------

type service struct {
	Unit      string  `json:"unit"`
	Name      string  `json:"name"`
	Group     string  `json:"group"`
	State     string  `json:"state"`
	SubState  string  `json:"sub_state"`
	Enabled   string  `json:"enabled"`
	Since     string  `json:"since"`
	PID       int     `json:"pid"`
	Restarts  int     `json:"restarts"`
	Memory    float64 `json:"memory"`
	Protected string  `json:"protected"`
	Affects   string  `json:"affects"`
}

// startsAtBoot 是系统 enabled 状态面向用户的表示。
func startsAtBoot(state string) string {
	switch state {
	case "enabled", "enabled-runtime", "static", "alias":
		return yesNo(true)
	case "disabled", "masked", "masked-runtime":
		return yesNo(false)
	}
	return state
}

// serviceState 是单元状态面向用户的表示：运行中、已停止、故障。
func (c *Ctx) serviceState(s service) string {
	labels := map[string]string{
		"active":       T("Active"),
		"inactive":     T("Stopped"),
		"failed":       T("Error"),
		"activating":   T("Starting"),
		"deactivating": T("Stopping"),
		"reloading":    T("Reloading"),
	}
	text, ok := labels[s.State]
	if !ok {
		text = s.State
	}
	if s.State == "active" && s.SubState == "running" {
		text = T("Running")
	}
	return c.toneOf(s.State, text)
}

func serviceCommands() *Command {
	act := func(action string) func(c *Ctx) error {
		return func(c *Ctx) error { return servicesAct(c, action) }
	}
	return &Command{
		Name: "services", Aliases: []string{"service"}, Group: T("Server"),
		Short: T("The server's services (administrators)"),
		Subs: []*Command{
			{Name: "list", Aliases: []string{"ls"}, Short: T("Lists the services"), Run: servicesList},
			{Name: "status", Aliases: []string{"show"}, Args: T("<service>"), MinArgs: 1, MaxArgs: 1, Short: T("Shows a service's state"), Complete: completeServices, Run: servicesShow},
			{Name: "start", Args: T("<service>"), MinArgs: 1, MaxArgs: 1, Short: T("Starts the service"), Complete: completeServices, Run: act("start")},
			{Name: "stop", Args: T("<service>"), MinArgs: 1, MaxArgs: 1, Short: T("Stops the service"), Complete: completeServices, Run: act("stop")},
			{Name: "restart", Args: T("<service>"), MinArgs: 1, MaxArgs: 1, Short: T("Tests the configuration and restarts the service"), Complete: completeServices, Run: act("restart")},
			{
				Name: "logs", Args: T("<service>"), MinArgs: 1, MaxArgs: 1, Short: T("The last lines of the service's log"),
				Flags:    func(f *Flags) { f.String("lines", "n", T("number"), T("How many lines (default: 50)")) },
				Complete: completeServices,
				Run:      servicesLogs,
			},
		},
	}
}

func completeServices(c *Ctx, n int) []string {
	if n > 0 {
		return nil
	}
	resp, err := c.get("/services", nil)
	if err != nil {
		return nil
	}
	var list []service
	_ = resp.Decode(&list)
	var out []string
	for _, s := range list {
		out = append(out, s.Unit)
	}
	return out
}

func servicesList(c *Ctx) error {
	resp, err := c.get("/services", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []service) error {
		sort.SliceStable(list, func(i, j int) bool { return list[i].Group < list[j].Group })
		var rows [][]string
		for _, s := range list {
			rows = append(rows, []string{s.Unit, s.Name, c.serviceState(s), bytesText(s.Memory), when(s.Since)})
		}
		c.table([]string{T("Service"), T("Name"), T("State"), T("Memory"), T("Started")}, rows)
		return nil
	})
}

func servicesShow(c *Ctx) error {
	resp, err := c.get("/services/"+esc(c.Args[0]), nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(s service) error {
		c.pairs([][2]string{
			{T("Service"), c.bold(s.Name) + " (" + s.Unit + ")"},
			{T("State"), c.serviceState(s)},
			{T("Starts at boot"), startsAtBoot(s.Enabled)},
			{T("Started"), when(s.Since)},
			{"PID", strconv.Itoa(s.PID)},
			{T("Restarts"), strconv.Itoa(s.Restarts)},
			{T("Memory"), bytesText(s.Memory)},
			{T("Affects"), s.Affects},
			{T("Protected"), s.Protected},
		})
		return nil
	})
}

func servicesAct(c *Ctx, action string) error {
	if action == "stop" {
		if err := c.confirm(T("Stop %s? Sites and services that depend on it will not work.", c.Args[0])); err != nil {
			return err
		}
	}
	resp, err := c.send(http.MethodPost, "/services/"+esc(c.Args[0])+"/"+action, nil)
	if err != nil {
		return err
	}
	var out struct {
		Warning string `json:"warning"`
	}
	_ = json.Unmarshal(resp.Body, &out)
	var s service
	_ = resp.Decode(&s)
	if c.json {
		return c.printJSON(resp.Body)
	}
	if out.Warning != "" {
		c.errorf("%s", out.Warning)
		return exitCode(1)
	}
	msg := map[string]string{"start": T("%s started.", s.Name), "stop": T("%s stopped.", s.Name), "restart": T("%s restarted.", s.Name)}[action]
	return c.done(nil, msg)
}

func servicesLogs(c *Ctx) error {
	n, err := c.Int("lines", 50)
	if err != nil {
		return err
	}
	resp, err := c.get("/services/"+esc(c.Args[0])+"/logs", url.Values{"lines": {strconv.Itoa(n)}})
	if err != nil {
		return err
	}
	return show(c, resp, func(l struct {
		Lines []string `json:"lines"`
	}) error {
		for _, line := range l.Lines {
			c.println(line)
		}
		return nil
	})
}

// --- 客户 --------------------------------------------------------------

type customer struct {
	ID       int    `json:"id"`
	Name     string `json:"name"`
	Company  string `json:"company"`
	Email    string `json:"email"`
	Username string `json:"username"`
	Package  *struct {
		Name string `json:"name"`
	} `json:"package"`
	Suspended bool     `json:"suspended"`
	Reason    string   `json:"suspend_reason"`
	Sites     []string `json:"sites"`
	Usage     map[string]struct {
		Text string `json:"text"`
	} `json:"usage"`
}

func customerCommands() *Command {
	return &Command{
		Name: "customers", Aliases: []string{"customer"}, Group: T("Server"),
		Short: T("Customers and their packages (administrators)"),
		Subs: []*Command{
			{Name: "list", Aliases: []string{"ls"}, Short: T("Lists the customers"), Run: customersList},
			{Name: "show", Args: T("<no>"), MinArgs: 1, MaxArgs: 1, Short: T("The customer's sites and package usage"), Run: customersShow},
			{
				Name: "suspend", Args: T("<no>"), MinArgs: 1, MaxArgs: 1, Short: T("Suspends the customer (sites answer 503, mail is held)"),
				Flags: func(f *Flags) { f.String("reason", "", T("text"), T("The reason the customer sees")) },
				Run:   func(c *Ctx) error { return customersSuspend(c, true) },
			},
			{Name: "unsuspend", Args: T("<no>"), MinArgs: 1, MaxArgs: 1, Short: T("Lifts the suspension"), Run: func(c *Ctx) error { return customersSuspend(c, false) }},
			{Name: "packages", Short: T("Lists the packages"), Run: packagesList},
		},
	}
}

func customersList(c *Ctx) error {
	resp, err := c.get("/customers", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []customer) error {
		if len(list) == 0 {
			c.empty(T("No customers yet."))
			return nil
		}
		var rows [][]string
		for _, m := range list {
			pkg := ""
			if m.Package != nil {
				pkg = m.Package.Name
			}
			state := c.green(T("Active"))
			if m.Suspended {
				state = c.red(T("Suspended"))
			}
			name := m.Name
			if m.Company != "" {
				name = m.Company + " · " + m.Name
			}
			rows = append(rows, []string{strconv.Itoa(m.ID), name, m.Email, pkg, state})
		}
		c.table([]string{T("No"), T("Customer"), T("Email"), T("Package"), T("State")}, rows)
		return nil
	})
}

func customersShow(c *Ctx) error {
	resp, err := c.get("/customers/"+esc(c.Args[0]), nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(m customer) error {
		pkg := ""
		if m.Package != nil {
			pkg = m.Package.Name
		}
		rows := [][2]string{{T("Customer"), c.bold(m.Name)}, {T("Company"), m.Company}, {T("Email"), m.Email}, {T("Username"), m.Username}, {T("Package"), pkg}, {T("Sites"), strings.Join(m.Sites, ", ")}}
		if m.Suspended {
			rows = append(rows, [2]string{T("State"), c.red(T("Suspended")) + " " + m.Reason})
		}
		keys := make([]string, 0, len(m.Usage))
		for k := range m.Usage {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		for _, k := range keys {
			rows = append(rows, [2]string{k, m.Usage[k].Text})
		}
		c.pairs(rows)
		return nil
	})
}

func customersSuspend(c *Ctx, suspend bool) error {
	action := "unsuspend"
	var body any
	if suspend {
		if err := c.confirm(T("Suspend customer %s? Their sites close to visitors.", c.Args[0])); err != nil {
			return err
		}
		action = "suspend"
		body = map[string]string{"reason": c.String("reason")}
	}
	resp, err := c.send(http.MethodPost, "/customers/"+esc(c.Args[0])+"/"+action, body)
	if err != nil {
		return err
	}
	var m customer
	_ = resp.Decode(&m)
	if suspend {
		return c.done(resp, T("%s is suspended.", m.Name))
	}
	return c.done(resp, T("%s is active again.", m.Name))
}

func packagesList(c *Ctx) error {
	resp, err := c.get("/packages", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []struct {
		ID        int    `json:"id"`
		Name      string `json:"name"`
		Default   bool   `json:"default"`
		Customers int    `json:"customers"`
	}) error {
		var rows [][]string
		for _, p := range list {
			name := p.Name
			if p.Default {
				name += " " + c.dim(T("(default)"))
			}
			rows = append(rows, []string{strconv.Itoa(p.ID), name, fmt.Sprint(p.Customers)})
		}
		c.table([]string{T("No"), T("Package"), T("Customer")}, rows)
		return nil
	})
}

// --- 防火墙 ------------------------------------------------------------

func firewallCommands() *Command {
	return &Command{
		Name: "firewall", Group: T("Server"),
		Short: T("IP blocks: lets an address that is kept out in again, lifts the country blocks"),
		Subs: []*Command{
			{
				Name:  "countries",
				Short: T("Country blocks"),
				Subs: []*Command{
					{
						Name:  "off",
						Short: T("Lifts every country block"),
						Long: T("Lifts the block on every country blocked in Security -> IP blocks -> Countries. The scope (web sites only or the whole server) is kept for the next block; individually blocked addresses and allowed addresses are not changed.\n\n" +
							"Use it when you cannot reach the panel or the sites because your own country is blocked. It runs on the server itself as root; if SSH is closed too, connect from your provider's console."),
						Examples: []string{"sudo cpx firewall countries off"},
						Run:      firewallCountriesOff,
					},
				},
			},
			{
				Name: "unblock", Args: T("<address>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Lifts every block that keeps an IP address out"),
				Long: T("Lifts every block that keeps the address out: the address's own block, a blocked range that contains it, and Fail2ban bans. The lifted blocks show in the panel under Security -> IP blocks -> History.\n\n" +
					"Use it when you cannot enter the panel because your own address is blocked. It runs on the server itself as root; if SSH is closed too, connect from your provider's console."),
				Examples: []string{"sudo cpx firewall unblock 203.0.113.77"},
				Run:      firewallUnblock,
			},
		},
	}
}

// firewallCountriesOff 解除所有国家封锁：为身处被封锁国家的管理员
// 提供的找回入口。
func firewallCountriesOff(c *Ctx) error {
	if c.env.Geteuid() != 0 {
		return fmt.Errorf("%s", T("cpx firewall countries off runs on the server itself as root: sudo cpx firewall countries off"))
	}
	out, err := localArtisan(c, "cpx:countries-off", "--json")
	var res struct {
		Lifted []string `json:"lifted"`
		Names  []string `json:"names"`
		Error  string   `json:"error"`
	}
	if jerr := json.Unmarshal(lastLine(out), &res); jerr != nil {
		if err != nil {
			return fmt.Errorf("%s", T("The panel could not lift the country blocks: %s", err))
		}
		return fmt.Errorf("%s", T("The panel's answer could not be read."))
	}
	if res.Error != "" {
		return fmt.Errorf("%s", res.Error)
	}
	if c.json {
		return c.printJSON(lastLine(out))
	}
	if len(res.Lifted) == 0 {
		c.println(T("No country is blocked."))
		return nil
	}
	names := res.Names
	if len(names) != len(res.Lifted) {
		names = res.Lifted
	}
	c.println(c.green("✓") + " " + T("Country blocks lifted (%d): %s", len(res.Lifted), strings.Join(names, ", ")))
	return nil
}

// firewallUnblock 解除所有拦截某个地址的封锁：为被防火墙挡在面板外的
// 管理员提供的找回入口。
func firewallUnblock(c *Ctx) error {
	if c.env.Geteuid() != 0 {
		return fmt.Errorf("%s", T("cpx firewall unblock runs on the server itself as root: sudo cpx firewall unblock <address>"))
	}
	out, err := localArtisan(c, "cpx:unblock", "--json", "--", c.Args[0])
	var res struct {
		Address string   `json:"address"`
		Lifted  []string `json:"lifted"`
		Error   string   `json:"error"`
	}
	if jerr := json.Unmarshal(lastLine(out), &res); jerr != nil {
		if err != nil {
			return fmt.Errorf("%s", T("The panel could not lift the block: %s", err))
		}
		return fmt.Errorf("%s", T("The panel's answer could not be read."))
	}
	if res.Error != "" {
		return fmt.Errorf("%s", res.Error)
	}
	if c.json {
		return c.printJSON(lastLine(out))
	}
	if len(res.Lifted) == 0 {
		c.println(T("%s is not blocked.", res.Address))
		return nil
	}
	c.println(c.green("✓") + " " + T("%s is let in again. Lifted:", res.Address))
	for _, l := range res.Lifted {
		c.println("  " + l)
	}
	return nil
}
