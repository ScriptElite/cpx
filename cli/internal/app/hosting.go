package app

import (
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/cli/internal/api"
	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

// get 和 send 是托管类命令使用的面板调用。
func (c *Ctx) get(path string, query url.Values) (*api.Response, error) {
	client, err := c.Client()
	if err != nil {
		return nil, err
	}
	return client.Get(c, path, query)
}

func (c *Ctx) send(method, path string, body any) (*api.Response, error) {
	client, err := c.Client()
	if err != nil {
		return nil, err
	}
	return client.Do(c, method, path, nil, body)
}

func esc(s string) string { return url.PathEscape(s) }

// waitUntil 每隔一段时间询问，直到 ready 返回就绪；Ctrl+C 只会停止
// 等待，不会停止服务器上的工作。
func (c *Ctx) waitUntil(every time.Duration, what string, ready func() (bool, error)) error {
	if !c.json {
		c.note("%s", c.dim(what))
	}
	for {
		ok, err := ready()
		if err != nil || ok {
			return err
		}
		if err := c.sleep(every); err != nil {
			c.note("%s", T("You stopped waiting; the work goes on on the server."))
			return err
		}
	}
}

// --- 站点 -------------------------------------------------------------

type site struct {
	Domain   string   `json:"domain"`
	Aliases  []string `json:"aliases"`
	Status   string   `json:"status"`
	PHP      string   `json:"php_version"`
	Web      string   `json:"web_server"`
	Account  string   `json:"account"`
	Customer *struct {
		Name string `json:"name"`
	} `json:"customer"`
	HTTPS         bool    `json:"https"`
	HTTPSRedirect bool    `json:"https_redirect"`
	CertExpires   string  `json:"certificate_expires_at"`
	Disk          float64 `json:"disk_bytes"`
	LastError     string  `json:"last_error"`
	CreatedAt     string  `json:"created_at"`
}

func siteCommands() *Command {
	return &Command{
		Name: "sites", Aliases: []string{"site"}, Group: T("Hosting"),
		Short: T("Lists, creates and deletes sites"),
		Subs: []*Command{
			{Name: "list", Aliases: []string{"ls"}, Short: T("Lists the sites"), Run: sitesList},
			{Name: "show", Args: T("<site>"), MinArgs: 1, MaxArgs: 1, Short: T("Shows a site's details"), Complete: completeSites, Run: sitesShow},
			{
				Name: "create", Aliases: []string{"add"}, Args: T("<domain>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Creates a new site"),
				Long:  T("Creates a new site: system user, web folder, web server configuration and DNS zone, as in the panel."),
				Flags: func(f *Flags) {
					f.String("php", "", T("version"), T("PHP version (default: the server's)"))
					f.Bool("www", "", T("The www. name opens too (default: yes; --no-www to turn it off)"))
					f.String("prefer", "", "bare|www|none", T("Preferred address: bare (without www, the default), www, or none (both open the site)"))
					f.String("customer", "", "id", T("The customer the site belongs to (administrators)"))
					f.String("account", "", T("name"), T("The system user's name (default: from the domain)"))
					f.Bool("wait", "", T("Waits until the site is ready"))
				},
				Examples: []string{"cpx sites create store.example.com --php 8.4 --wait"},
				Run:      sitesCreate,
			},
			{
				Name: "delete", Aliases: []string{"rm"}, Args: T("<site>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Deletes a site with its files, databases and mail"),
				Flags: func(f *Flags) {
					f.Bool("keep-dns", "", T("Keeps the DNS zone"))
					f.Bool("no-backup", "", T("Skips the backup taken before deleting (administrators only)"))
				},
				Complete: completeSites,
				Run:      sitesDelete,
			},
		},
	}
}

func completeSites(c *Ctx, n int) []string {
	if n > 0 {
		return nil
	}
	resp, err := c.get("/sites", nil)
	if err != nil {
		return nil
	}
	var sites []site
	if resp.Decode(&sites) != nil {
		return nil
	}
	var out []string
	for _, s := range sites {
		out = append(out, s.Domain)
	}
	return out
}

func sitesList(c *Ctx) error {
	resp, err := c.get("/sites", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(sites []site) error {
		if len(sites) == 0 {
			c.empty(T("No sites yet. To create one: cpx sites create <domain>"))
			return nil
		}
		var rows [][]string
		for _, s := range sites {
			https := c.dim("—")
			if s.HTTPS {
				https = c.green("HTTPS")
			}
			owner := ""
			if s.Customer != nil {
				owner = s.Customer.Name
			}
			rows = append(rows, []string{s.Domain, c.status(s.Status), "PHP " + s.PHP, https, orDash(owner), bytesText(s.Disk)})
		}
		c.table([]string{T("Site"), T("State"), "PHP", "SSL", T("Customer"), T("Disk")}, rows)
		return nil
	})
}

func sitesShow(c *Ctx) error {
	resp, err := c.get("/sites/"+esc(c.Args[0]), nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(s site) error {
		owner := ""
		if s.Customer != nil {
			owner = s.Customer.Name
		}
		https := T("none")
		if s.HTTPS {
			https = T("yes, until %s", when(s.CertExpires))
			if s.HTTPSRedirect {
				https += " · " + T("redirected from HTTP")
			}
		}
		c.pairs([][2]string{
			{T("Site"), c.bold(s.Domain)},
			{T("State"), c.status(s.Status)},
			{T("Additional domains"), strings.Join(s.Aliases, ", ")},
			{"PHP", s.PHP},
			{T("Web server"), s.Web},
			{T("System user"), s.Account},
			{T("Customer"), owner},
			{T("SSL"), https},
			{T("Disk"), bytesText(s.Disk)},
			{T("Created"), when(s.CreatedAt)},
			{T("Last error"), c.red(s.LastError)},
		})
		return nil
	})
}

func sitesCreate(c *Ctx) error {
	body := map[string]any{"domain": c.Args[0]}
	if v := c.String("php"); v != "" {
		body["php_version"] = v
	}
	if c.Has("www") {
		body["www"] = c.Bool("www")
	}
	if v := c.String("prefer"); v != "" {
		if v != "bare" && v != "www" && v != "none" {
			return usageErr(T("--prefer must be bare, www or none."))
		}
		body["preferred_host"] = v
	}
	if v := c.String("customer"); v != "" {
		id, err := strconv.Atoi(v)
		if err != nil {
			return usageErr(T("--customer needs the customer's number (cpx customers list)."))
		}
		body["customer_id"] = id
	}
	if v := c.String("account"); v != "" {
		body["account"] = v
	}
	resp, err := c.send(http.MethodPost, "/sites", body)
	if err != nil {
		return err
	}
	var s site
	_ = resp.Decode(&s)
	if !c.Bool("wait") {
		return c.done(resp, T("Creating %s; its state: cpx sites show %s", s.Domain, s.Domain))
	}
	if err := c.waitUntil(2*c.env.Interval, T("Setting up %s…", s.Domain), func() (bool, error) {
		if resp, err = c.get("/sites/"+esc(s.Domain), nil); err != nil {
			return false, err
		}
		_ = resp.Decode(&s)
		return s.Status != "provisioning", nil
	}); err != nil {
		return err
	}
	if s.Status != "active" {
		c.errorf("%s", T("%s could not be created: %s", s.Domain, orDash(s.LastError)))
		if c.json {
			_ = c.printJSON(resp.Data())
		}
		return exitCode(1)
	}
	return c.done(resp, T("%s is live.", s.Domain))
}

func sitesDelete(c *Ctx) error {
	domain := c.Args[0]
	if err := c.confirmTyped(T("The site %s will be deleted with its files, databases, mail and DNS zone.", domain), domain); err != nil {
		return err
	}
	query := url.Values{}
	if c.Bool("keep-dns") {
		query.Set("keep_dns", "1")
	}
	if c.Bool("no-backup") {
		query.Set("backup", "0")
	}
	path := "/sites/" + esc(domain)
	if len(query) > 0 {
		path += "?" + query.Encode()
	}
	resp, err := c.send(http.MethodDelete, path, nil)
	if err != nil {
		return err
	}
	return c.done(resp, T("Deleting %s.", domain))
}

// --- 域名 -------------------------------------------------------------

func domainCommands() *Command {
	return &Command{
		Name: "domains", Aliases: []string{"domain"}, Group: T("Hosting"),
		Short: T("Subdomains, additional domains and redirects"),
		Subs: []*Command{
			{Name: "list", Aliases: []string{"ls"}, Args: T("<site>"), MinArgs: 1, MaxArgs: 1, Short: T("Lists a site's other names"), Complete: completeSites, Run: domainsList},
			{
				Name: "add", Args: T("<site> <name>"), MinArgs: 2, MaxArgs: 2,
				Short: T("Adds a subdomain (blog) or an additional domain (example.net)"),
				Long:  T("Adds a name to a site. A name without a dot or under the site (blog, blog.example.com) is a subdomain with its own folder; another domain (example.net) is an additional domain that opens the same site. DNS and Let's Encrypt are set up for you."),
				Flags: func(f *Flags) {
					f.String("root", "", T("folder"), T("The subdomain's folder, relative to the site's (default: subdomains/<name>)"))
					f.Bool("dns", "", T("Creates a DNS zone for an additional domain (default: yes)"))
				},
				Examples: []string{"cpx domains add example.com blog", "cpx domains add example.com example.net --no-dns"},
				Complete: completeSites,
				Run:      domainsAdd,
			},
			{
				Name: "redirect", Args: T("<site> <source> <target>"), MinArgs: 3, MaxArgs: 3,
				Short: T("Redirects a path (/old) or a domain to another address"),
				Flags: func(f *Flags) {
					f.String("code", "", "301|302", T("Redirect code (default: 301)"))
					f.Bool("keep-path", "", T("Keeps the path in a domain redirect"))
					f.Bool("www", "", T("Adds the www. name to a domain redirect"))
					f.Bool("dns", "", T("Creates a DNS zone for the redirected domain (default: yes)"))
				},
				Examples: []string{"cpx domains redirect example.com /old https://example.com/new", "cpx domains redirect example.com oldname.com https://example.com --keep-path"},
				Complete: completeSites,
				Run:      domainsRedirect,
			},
			{Name: "remove", Aliases: []string{"rm"}, Args: T("<site> <name>"), MinArgs: 2, MaxArgs: 2, Short: T("Removes a subdomain, an additional domain or a redirect"), Complete: completeSites, Run: domainsRemove},
		},
	}
}

type siteNames struct {
	Site       string `json:"site"`
	Subdomains []struct {
		Name  string    `json:"name"`
		Root  string    `json:"root"`
		State nameState `json:"state"`
	} `json:"subdomains"`
	Aliases []struct {
		Name  string    `json:"name"`
		State nameState `json:"state"`
	} `json:"aliases"`
	Redirects []struct {
		Kind     string `json:"kind"`
		Source   string `json:"source"`
		WWW      bool   `json:"www"`
		Target   string `json:"target"`
		Code     int    `json:"code"`
		KeepPath bool   `json:"keep_path"`
	} `json:"redirects"`
}

type nameState struct {
	Text string `json:"text"`
	Tone string `json:"tone"`
	Hint string `json:"hint"`
}

func (c *Ctx) tone(t nameState) string {
	switch t.Tone {
	case "success", "ok":
		return c.green(t.Text)
	case "danger":
		return c.red(t.Text)
	case "warning":
		return c.yellow(t.Text)
	}
	return t.Text
}

func domainsList(c *Ctx) error {
	resp, err := c.get("/sites/"+esc(c.Args[0])+"/domains", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(n siteNames) error {
		if len(n.Subdomains)+len(n.Aliases)+len(n.Redirects) == 0 {
			c.empty(T("%s has no subdomains, additional domains or redirects.", n.Site))
			return nil
		}
		var rows [][]string
		for _, s := range n.Subdomains {
			rows = append(rows, []string{s.Name, T("Subdomain"), s.Root, c.tone(s.State)})
		}
		for _, a := range n.Aliases {
			rows = append(rows, []string{a.Name, T("Additional domain"), "→ " + n.Site, c.tone(a.State)})
		}
		for _, r := range n.Redirects {
			rows = append(rows, []string{r.Source, T("Redirect"), fmt.Sprintf("→ %s (%d)", r.Target, r.Code), ""})
		}
		c.table([]string{T("Name"), T("Type"), T("Target"), T("State")}, rows)
		return nil
	})
}

func domainsAdd(c *Ctx) error {
	site, name := c.Args[0], strings.ToLower(strings.TrimSpace(c.Args[1]))
	var resp *api.Response
	var err error
	if !strings.Contains(name, ".") || strings.HasSuffix(name, "."+site) {
		body := map[string]any{"name": name}
		if r := c.String("root"); r != "" {
			body["root"] = r
		}
		resp, err = c.send(http.MethodPost, "/sites/"+esc(site)+"/subdomains", body)
	} else {
		body := map[string]any{"name": name}
		if c.Has("dns") {
			body["dns"] = c.Bool("dns")
		}
		resp, err = c.send(http.MethodPost, "/sites/"+esc(site)+"/aliases", body)
	}
	if err != nil {
		return err
	}
	if !strings.Contains(name, ".") {
		name += "." + site
	}
	return c.done(resp, T("%s added; DNS and SSL are being set up.", name))
}

func domainsRedirect(c *Ctx) error {
	body := map[string]any{"source": c.Args[1], "target": c.Args[2]}
	if v := c.String("code"); v != "" {
		code, err := strconv.Atoi(v)
		if err != nil || (code != 301 && code != 302) {
			return usageErr(T("Write 301 or 302 for --code."))
		}
		body["code"] = code
	}
	for _, k := range []string{"keep-path", "www", "dns"} {
		if c.Has(k) {
			body[strings.ReplaceAll(k, "-", "_")] = c.Bool(k)
		}
	}
	resp, err := c.send(http.MethodPost, "/sites/"+esc(c.Args[0])+"/redirects", body)
	if err != nil {
		return err
	}
	return c.done(resp, T("Redirect %s → %s added.", c.Args[1], c.Args[2]))
}

func domainsRemove(c *Ctx) error {
	if err := c.confirm(T("Remove %s?", c.Args[1])); err != nil {
		return err
	}
	resp, err := c.send(http.MethodDelete, "/sites/"+esc(c.Args[0])+"/domains?name="+url.QueryEscape(c.Args[1]), nil)
	if err != nil {
		return err
	}
	return c.done(resp, T("%s removed.", c.Args[1]))
}

// --- DNS ---------------------------------------------------------------

func dnsCommands() *Command {
	return &Command{
		Name: "dns", Group: T("Hosting"),
		Short: T("DNS zones and records"),
		Subs: []*Command{
			{Name: "zones", Aliases: []string{"list", "ls"}, Short: T("Lists the DNS zones"), Run: dnsZones},
			{Name: "records", Aliases: []string{"show"}, Args: T("<zone>"), MinArgs: 1, MaxArgs: 1, Short: T("Lists a zone's records"), Complete: completeZones, Run: dnsRecords},
			{
				Name: "add", Args: T("<zone> <type> <name> <value>"), MinArgs: 4, MaxArgs: 4,
				Short: T("Adds a record (name: @ is the zone itself)"),
				Flags: func(f *Flags) {
					f.String("ttl", "", T("seconds"), T("The record's TTL (default: the zone's)"))
					f.String("priority", "", T("number"), T("MX and SRV priority (default: 10)"))
				},
				Examples: []string{"cpx dns add example.com A www 203.0.113.10", "cpx dns add example.com MX @ mail.example.com --priority 10", "cpx dns add example.com TXT @ \"v=spf1 mx -all\""},
				Complete: completeZones,
				Run:      dnsAdd,
			},
			{Name: "delete", Aliases: []string{"rm"}, Args: T("<zone> <record-no>"), MinArgs: 2, MaxArgs: 2, Short: T("Deletes a record (its number: cpx dns records)"), Complete: completeZones, Run: dnsDelete},
		},
	}
}

func completeZones(c *Ctx, n int) []string {
	if n > 0 {
		return nil
	}
	resp, err := c.get("/dns/zones", nil)
	if err != nil {
		return nil
	}
	var zones []struct {
		Name string `json:"name"`
	}
	_ = resp.Decode(&zones)
	var out []string
	for _, z := range zones {
		out = append(out, z.Name)
	}
	return out
}

func dnsZones(c *Ctx) error {
	resp, err := c.get("/dns/zones", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(zones []struct {
		Name    string `json:"name"`
		Status  string `json:"status"`
		Site    string `json:"site"`
		Records int    `json:"records"`
	}) error {
		if len(zones) == 0 {
			c.empty(T("No DNS zones."))
			return nil
		}
		var rows [][]string
		for _, z := range zones {
			rows = append(rows, []string{z.Name, c.status(z.Status), orDash(z.Site), strconv.Itoa(z.Records)})
		}
		c.table([]string{T("Zone"), T("State"), T("Site"), T("Records")}, rows)
		return nil
	})
}

type record struct {
	ID       int    `json:"id"`
	Name     string `json:"name"`
	Type     string `json:"type"`
	Content  string `json:"content"`
	Priority *int   `json:"priority"`
	TTL      int    `json:"ttl"`
}

func dnsRecords(c *Ctx) error {
	resp, err := c.get("/dns/zones/"+esc(c.Args[0]), nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(z struct {
		Name        string   `json:"name"`
		Status      string   `json:"status"`
		Nameservers []string `json:"nameservers"`
		LastError   string   `json:"last_error"`
		Records     []record `json:"records"`
	}) error {
		var rows [][]string
		for _, r := range z.Records {
			value := r.Content
			if r.Priority != nil {
				value = strconv.Itoa(*r.Priority) + " " + value
			}
			rows = append(rows, []string{strconv.Itoa(r.ID), r.Name, r.Type, value, strconv.Itoa(r.TTL)})
		}
		c.table([]string{T("No"), T("Name"), T("Type"), T("Value"), "TTL"}, rows)
		if len(z.Nameservers) > 0 {
			c.println()
			c.println(c.dim(T("Name servers: %s", strings.Join(z.Nameservers, ", "))))
		}
		if z.LastError != "" {
			c.println(c.red(z.LastError))
		}
		return nil
	})
}

func dnsAdd(c *Ctx) error {
	body := map[string]any{"type": strings.ToUpper(c.Args[1]), "name": c.Args[2], "content": c.Args[3]}
	for _, k := range []string{"ttl", "priority"} {
		if c.Has(k) {
			n, err := c.Int(k, 0)
			if err != nil {
				return err
			}
			body[k] = n
		}
	}
	resp, err := c.send(http.MethodPost, "/dns/zones/"+esc(c.Args[0])+"/records", body)
	if err != nil {
		return err
	}
	var r record
	_ = resp.Decode(&r)
	return c.done(resp, T("%s record added (no. %d).", r.Type, r.ID))
}

func dnsDelete(c *Ctx) error {
	if _, err := strconv.Atoi(c.Args[1]); err != nil {
		return usageErr(T("Write the record's number; the numbers: cpx dns records %s", c.Args[0]))
	}
	if err := c.confirm(T("Delete record %[2]s from the %[1]s zone?", c.Args[0], c.Args[1])); err != nil {
		return err
	}
	resp, err := c.send(http.MethodDelete, "/dns/zones/"+esc(c.Args[0])+"/records/"+c.Args[1], nil)
	if err != nil {
		return err
	}
	return c.done(resp, T("Record deleted."))
}

// --- SSL ---------------------------------------------------------------

type sslState struct {
	Site  string `json:"site"`
	State struct {
		Text string `json:"text"`
		Tone string `json:"tone"`
		Busy bool   `json:"busy"`
	} `json:"state"`
	HTTPSRedirect bool  `json:"https_redirect"`
	Certificate   *cert `json:"certificate"`
	Pending       *cert `json:"pending"`
}

type cert struct {
	Source    string   `json:"source"`
	Issuer    string   `json:"issuer"`
	Names     []string `json:"names"`
	Status    string   `json:"status"`
	NotAfter  string   `json:"not_after"`
	DaysLeft  *int     `json:"days_left"`
	AutoRenew bool     `json:"auto_renew"`
	Error     string   `json:"error"`
}

func sslCommands() *Command {
	return &Command{
		Name: "ssl", Group: T("Hosting"),
		Short: T("The sites' certificates and HTTPS"),
		Subs: []*Command{
			{Name: "list", Aliases: []string{"ls"}, Short: T("Lists the sites' certificates"), Run: sslList},
			{Name: "show", Args: T("<site>"), MinArgs: 1, MaxArgs: 1, Short: T("Shows a site's certificate"), Complete: completeSites, Run: sslShow},
			{
				Name: "issue", Args: T("<site>"), MinArgs: 1, MaxArgs: 1,
				Short: T("Gets a Let's Encrypt certificate"),
				Flags: func(f *Flags) {
					f.Bool("wildcard", "", T("For *.domain too (when DNS is on this server)"))
					f.Bool("only-domain", "", T("Without www. and the additional domains"))
					f.Bool("wait", "", T("Waits until the certificate is issued"))
				},
				Complete: completeSites,
				Run:      func(c *Ctx) error { return sslIssue(c, "") },
			},
			{
				Name: "renew", Args: T("<site>"), MinArgs: 1, MaxArgs: 1,
				Short:    T("Renews the certificate now"),
				Flags:    func(f *Flags) { f.Bool("wait", "", T("Waits until the certificate is renewed")) },
				Complete: completeSites,
				Run:      func(c *Ctx) error { return sslIssue(c, "/renew") },
			},
			{
				Name: "https", Args: T("<site> on|off"), MinArgs: 2, MaxArgs: 2,
				Short:    T("Turns redirecting HTTP requests to HTTPS on or off"),
				Complete: completeSites,
				Run:      sslHTTPS,
			},
		},
	}
}

func (c *Ctx) days(cr *cert) string {
	if cr == nil || cr.DaysLeft == nil {
		return "—"
	}
	text := T("%d days", *cr.DaysLeft)
	switch {
	case *cr.DaysLeft < 7:
		return c.red(text)
	case *cr.DaysLeft < 30:
		return c.yellow(text)
	}
	return text
}

func (c *Ctx) sslTone(s sslState) string {
	return c.tone(nameState{Text: s.State.Text, Tone: s.State.Tone})
}

func sslList(c *Ctx) error {
	resp, err := c.get("/certificates", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []sslState) error {
		if len(list) == 0 {
			c.empty(T("No sites yet."))
			return nil
		}
		var rows [][]string
		for _, s := range list {
			issuer, until := "—", "—"
			if s.Certificate != nil {
				issuer, until = s.Certificate.Issuer, when(s.Certificate.NotAfter)
			}
			rows = append(rows, []string{s.Site, c.sslTone(s), issuer, until, c.days(s.Certificate)})
		}
		c.table([]string{T("Site"), T("State"), T("Issuer"), T("Expires"), T("Left")}, rows)
		return nil
	})
}

func sslShow(c *Ctx) error {
	resp, err := c.get("/sites/"+esc(c.Args[0])+"/ssl", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(s sslState) error {
		rows := [][2]string{{T("Site"), c.bold(s.Site)}, {T("State"), c.sslTone(s)}, {T("HTTPS redirect"), yesNo(s.HTTPSRedirect)}}
		if cr := s.Certificate; cr != nil {
			rows = append(rows,
				[2]string{T("Issuer"), cr.Issuer},
				[2]string{T("Names"), strings.Join(cr.Names, ", ")},
				[2]string{T("Expires"), when(cr.NotAfter) + " (" + c.days(cr) + ")"},
				[2]string{T("Renews by itself"), yesNo(cr.AutoRenew)},
				[2]string{T("Last error"), c.red(cr.Error)},
			)
		}
		if p := s.Pending; p != nil {
			rows = append(rows, [2]string{T("Pending certificate"), strings.Join(p.Names, ", ") + " · " + c.status(p.Status)}, [2]string{T("Error"), c.red(p.Error)})
		}
		c.pairs(rows)
		return nil
	})
}

func sslIssue(c *Ctx, renew string) error {
	body := map[string]any{}
	if renew == "" {
		body["wildcard"] = c.Bool("wildcard")
		body["only_domain"] = c.Bool("only-domain")
	}
	path := "/sites/" + esc(c.Args[0]) + "/ssl"
	resp, err := c.send(http.MethodPost, path+renew, body)
	if err != nil {
		return err
	}
	if !c.Bool("wait") {
		return c.done(resp, T("A certificate for %s is being requested. To follow it: cpx ssl show %s", c.Args[0], c.Args[0]))
	}
	var s sslState
	if err := c.waitUntil(3*c.env.Interval, T("Getting the certificate…"), func() (bool, error) {
		if resp, err = c.get(path, nil); err != nil {
			return false, err
		}
		_ = resp.Decode(&s)
		return !s.State.Busy, nil
	}); err != nil {
		return err
	}
	if s.Pending != nil && s.Pending.Error != "" {
		c.errorf("%s", s.Pending.Error)
		return exitCode(1)
	}
	if s.Certificate == nil || s.Certificate.Status != "active" {
		c.errorf("%s", s.State.Text)
		return exitCode(1)
	}
	return c.done(resp, T("The certificate for %s is ready: valid until %s.", s.Site, when(s.Certificate.NotAfter)))
}

func sslHTTPS(c *Ctx) error {
	on, err := onOff(c.Args[1])
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodPut, "/sites/"+esc(c.Args[0])+"/ssl/https", map[string]bool{"redirect": on})
	if err != nil {
		return err
	}
	if on {
		return c.done(resp, T("%s: HTTP requests are redirected to HTTPS.", c.Args[0]))
	}
	return c.done(resp, T("%s: the HTTP redirect is off.", c.Args[0]))
}

func onOff(s string) (bool, error) {
	switch strings.ToLower(s) {
	case "on", "true", "1", "yes":
		return true, nil
	case "off", "false", "0", "no":
		return false, nil
	}
	return false, usageErr(T("Write on or off."))
}
