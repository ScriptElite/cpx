package app

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/cli/internal/api"
	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

func appFlag(f *Flags) {
	f.String("app", "a", T("domain"), T("Laravel application (CPX_APP; not needed with a token)"))
}

// app 是 Laravel 命令操作的应用：-a、CPX_APP、令牌自带的应用，
// 或用户唯一可访问的应用。
func (c *Ctx) app() (string, error) {
	if a := c.first("app", "CPX_APP"); a != "" {
		return strings.ToLower(a), nil
	}
	if _, err := c.Client(); err != nil {
		return "", err
	}
	if c.profile != nil && c.profile.App != "" && c.first("token", "CPX_TOKEN") == "" {
		return c.profile.App, nil
	}
	who, err := c.me()
	if err != nil {
		return "", err
	}
	if who.Kind == "token" {
		return who.App, nil
	}
	resp, err := c.get("/apps", nil)
	if err != nil {
		return "", err
	}
	var apps []struct {
		Domain string `json:"domain"`
	}
	_ = resp.Decode(&apps)
	switch len(apps) {
	case 0:
		return "", fmt.Errorf("%s", T("There is no Laravel application you can reach."))
	case 1:
		return apps[0].Domain, nil
	}
	var names []string
	for _, a := range apps {
		names = append(names, a.Domain)
	}
	return "", usageErr(T("Which application? Choose one with -a: %s", strings.Join(names, ", ")))
}

func (c *Ctx) appPath(rest string) (string, error) {
	a, err := c.app()
	if err != nil {
		return "", err
	}
	return "/apps/" + esc(a) + rest, nil
}

func completeApps(c *Ctx) []string {
	resp, err := c.get("/apps", nil)
	if err != nil {
		return nil
	}
	var apps []struct {
		Domain string `json:"domain"`
	}
	_ = resp.Decode(&apps)
	var out []string
	for _, a := range apps {
		out = append(out, a.Domain)
	}
	return out
}

func laravelCommands() []*Command {
	group := "Laravel"
	waitFlags := func(f *Flags) {
		f.Bool("wait", "", T("Shows the output until it ends; exits non-zero when it fails"))
		f.String("timeout", "", T("duration"), T("The longest wait for --wait (default: 60m)"))
	}
	tool := func(name, short string) *Command {
		return &Command{
			Name: name, Group: group, Args: T("<command>…"), MaxArgs: -1, Passthrough: true,
			Short: short,
			Long:  T("Runs %s in the application's folder as the site's user and shows its output; the exit code is the command's. cpx's options (-a) come before the command.", name),
			Flags: appFlag,
			Run:   func(c *Ctx) error { return runTool(c, name) },
		}
	}
	return []*Command{
		{Name: "apps", Group: group, Short: T("Lists the Laravel applications you can reach"), Run: appsList},
		{
			Name: "deploy", Group: group,
			Short: T("Deploys the application"),
			Long:  T("Deploys the application from its repository: the new release is installed under releases/ and goes live once it passes the health check; if it fails, the previous release stays live."),
			Flags: func(f *Flags) {
				appFlag(f)
				f.String("ref", "", T("branch|tag|commit"), T("The branch, tag or commit to deploy (default: the application's branch)"))
				f.Bool("no-migrate", "", T("Does not run migrations in this deploy"))
				f.Bool("no-frontend", "", T("Does not build the front end (npm run build) in this deploy"))
				waitFlags(f)
			},
			Examples: []string{
				"cpx deploy -a api.example.com --wait",
				"CPX_URL=https://panel.example.com:8443 CPX_TOKEN=sfx_… cpx deploy --ref \"$GITHUB_SHA\" --wait",
			},
			Run: deploy,
		},
		{
			Name: "deployments", Group: group, Short: T("Lists the latest deployments"),
			Flags: func(f *Flags) {
				appFlag(f)
				f.String("limit", "n", T("number"), T("How many deployments (default: 10)"))
			},
			Run: deploymentsList,
		},
		{
			Name: "rollback", Group: group, Short: T("Goes back to the previous release"),
			Flags: func(f *Flags) {
				appFlag(f)
				f.String("to", "", T("no"), T("The number of the deployment to go back to (default: the one before)"))
				waitFlags(f)
			},
			Run: rollback,
		},
		{
			Name: "preview", Aliases: []string{"previews"}, Group: group, Short: T("Preview environments (<branch>.domain)"),
			Subs: []*Command{
				{Name: "create", Args: T("<branch>"), MinArgs: 1, MaxArgs: 1, Short: T("Opens a preview environment for a branch"), Flags: appFlag, Run: previewCreate},
				{Name: "delete", Aliases: []string{"rm"}, Args: T("<name>"), MinArgs: 1, MaxArgs: 1, Short: T("Removes a preview environment"), Flags: appFlag, Run: previewDelete},
			},
		},
		{
			Name: "env", Group: group, Short: T("The application's .env file"),
			Long: T("Shows and changes the application's .env file. On save, config:cache is refreshed and the workers restart; the panel keeps every version."),
			Flags: func(f *Flags) {
				appFlag(f)
				f.Bool("reveal", "", T("Shows passwords and keys unmasked"))
			},
			Run: envList,
			Subs: []*Command{
				{Name: "list", Aliases: []string{"ls"}, Short: T("Lists the keys and their values (secrets masked)"), Flags: func(f *Flags) { appFlag(f); f.Bool("reveal", "", T("Shows passwords and keys unmasked")) }, Run: envList},
				{Name: "get", Args: T("<KEY>"), MinArgs: 1, MaxArgs: 1, Short: T("Prints one value as it is"), Flags: appFlag, Run: envGet},
				{Name: "set", Args: T("<KEY=value>…"), MinArgs: 1, MaxArgs: -1, Short: T("Changes or adds values"), Flags: appFlag, Examples: []string{"cpx env set APP_DEBUG=false MAIL_FROM_NAME=\"Cargo\""}, Run: envSet},
				{Name: "unset", Args: T("<KEY>…"), MinArgs: 1, MaxArgs: -1, Short: T("Deletes keys"), Flags: appFlag, Run: envUnset},
				{
					Name: "pull", Short: T("Downloads the .env file"),
					Flags: func(f *Flags) {
						appFlag(f)
						f.String("output", "o", T("file"), T("The file to write (default: standard output)"))
					},
					Run: envPull,
				},
				{Name: "push", Args: T("<file>"), MinArgs: 1, MaxArgs: 1, Short: T("Replaces the whole .env file"), Flags: appFlag, Run: envPush},
			},
		},
		tool("artisan", T("Runs an Artisan command")),
		tool("composer", T("Runs a Composer command")),
		tool("npm", T("Runs an npm command")),
		{
			Name: "queues", Aliases: []string{"queue"}, Group: group, Short: T("Queue workers and waiting jobs"),
			Flags: appFlag,
			Run:   queuesStatus,
			Subs: []*Command{
				{Name: "status", Short: T("Shows the workers and the waiting jobs"), Flags: appFlag, Run: queuesStatus},
				{Name: "failed", Short: T("Lists the failed jobs"), Flags: appFlag, Run: queuesFailed},
				{Name: "retry", Args: T("[job-id]"), MaxArgs: 1, Short: T("Queues one failed job, or all of them, again"), Flags: appFlag, Run: queuesRetry},
				{Name: "restart", Short: T("Restarts the workers"), Flags: appFlag, Run: queuesRestart},
			},
		},
		{
			Name: "maintenance", Aliases: []string{"down"}, Group: group, Short: T("Maintenance mode"),
			Flags: appFlag,
			Run:   maintenanceStatus,
			Subs: []*Command{
				{Name: "status", Short: T("Shows whether the application is in maintenance mode"), Flags: appFlag, Run: maintenanceStatus},
				{
					Name: "on", Short: T("Turns maintenance mode on"),
					Flags: func(f *Flags) {
						appFlag(f)
						f.String("mode", "", "cpx|custom|app", T("Cpx's page (default), your own HTML or php artisan down"))
						f.Strings("allow", "", "ip", T("An IP or network that still sees the site (more than once)"))
						f.String("secret", "", T("path"), T("The secret path that bypasses maintenance (default: random)"))
						f.String("retry", "", T("seconds"), T("The Retry-After header"))
						f.String("html-file", "", T("file"), T("HTML file for --mode custom"))
					},
					Run: maintenanceOn,
				},
				{Name: "off", Short: T("Turns maintenance mode off"), Flags: appFlag, Run: maintenanceOff},
			},
		},
		{
			Name: "logs", Group: group, Short: T("The application's logs (storage/logs)"),
			Flags: func(f *Flags) {
				appFlag(f)
				f.String("level", "", T("level"), T("This level and above: debug, info, warning, error, critical"))
				f.String("file", "", T("file"), T("Log file (default: the newest)"))
				f.String("search", "", T("text"), T("Those containing this text"))
				f.String("lines", "n", T("number"), T("How many entries (default: 50)"))
				f.Bool("follow", "f", T("Prints new entries as they come"))
				f.Bool("detail", "", T("Also prints error details (stack traces)"))
			},
			Examples: []string{"cpx logs -a api.example.com --level error -n 20", "cpx logs -f"},
			Run:      logs,
		},
	}
}

func appsList(c *Ctx) error {
	resp, err := c.get("/apps", nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []struct {
		Domain     string `json:"domain"`
		Status     string `json:"status"`
		Role       string `json:"role"`
		PreviewOf  string `json:"preview_of"`
		Repository string `json:"repository"`
		Branch     string `json:"branch"`
		Release    string `json:"release"`
		Last       *struct {
			Number     int    `json:"number"`
			Status     string `json:"status"`
			FinishedAt string `json:"finished_at"`
		} `json:"last_deploy"`
	}) error {
		if len(list) == 0 {
			c.empty(T("There is no Laravel application you can reach."))
			return nil
		}
		var rows [][]string
		for _, a := range list {
			last := "—"
			if a.Last != nil {
				last = fmt.Sprintf("#%d %s %s", a.Last.Number, c.status(a.Last.Status), when(a.Last.FinishedAt))
			}
			name := a.Domain
			if a.PreviewOf != "" {
				name += " " + c.dim(T("(preview)"))
			}
			rows = append(rows, []string{name, c.status(a.Status), orDash(a.Repository), orDash(a.Branch), last})
		}
		c.table([]string{T("Application"), T("State"), T("Repository"), T("Branch"), T("Last deploy")}, rows)
		return nil
	})
}

type deployment struct {
	Number      int    `json:"deployment"`
	Kind        string `json:"kind"`
	Status      string `json:"status"`
	Ref         string `json:"ref"`
	Commit      string `json:"commit"`
	Message     string `json:"message"`
	Error       string `json:"error"`
	StartedAt   string `json:"started_at"`
	FinishedAt  string `json:"finished_at"`
	TriggeredBy string `json:"triggered_by"`
	Run         string `json:"run"`
	Live        bool   `json:"live"`
	Done        bool   `json:"done"`
	URL         string `json:"url"`
}

func deploy(c *Ctx) error {
	path, err := c.appPath("")
	if err != nil {
		return err
	}
	body := map[string]any{}
	if r := c.String("ref"); r != "" {
		body["ref"] = r
	}
	if c.Bool("no-migrate") {
		body["migrate"] = false
	}
	if c.Bool("no-frontend") {
		body["frontend"] = false
	}
	resp, err := c.send(http.MethodPost, path+"/deploy", body)
	if err != nil {
		return err
	}
	return c.followDeployment(resp, path)
}

func (c *Ctx) followDeployment(resp *api.Response, path string) error {
	var d deployment
	_ = resp.Decode(&d)
	if !c.Bool("wait") {
		if c.json {
			return c.printJSON(resp.Body)
		}
		return c.done(nil, T("Deployment %d is queued. To follow it: cpx deployments", d.Number))
	}
	if !c.json {
		c.note("%s", c.dim(T("Deployment %d started (Ctrl+C stops following it, not the deploy).", d.Number)))
	}
	if err := c.followRun(path, d.Run, func() (bool, error) {
		r, err := c.get(path+"/deployments/"+strconv.Itoa(d.Number), nil)
		if err != nil {
			return false, err
		}
		resp = r
		_ = r.Decode(&d)
		return d.Done, nil
	}); err != nil {
		return err
	}
	if c.json {
		_ = c.printJSON(resp.Body)
	}
	switch d.Status {
	case "succeeded":
		if !c.json {
			commit := d.Commit
			if len(commit) > 7 {
				commit = commit[:7]
			}
			c.println(c.green("✓") + " " + T("Deployment %d is live%s.", d.Number, map[bool]string{true: " · " + commit, false: ""}[commit != ""]))
		}
		return nil
	case "unhealthy":
		c.errorf("%s", T("Deployment %d is live but failed its health check: %s", d.Number, orDash(d.Error)))
	case "rolled_back":
		c.errorf("%s", T("Deployment %d failed its health check; the previous release is live: %s", d.Number, orDash(d.Error)))
	default:
		c.errorf("%s", T("Deployment %d failed: %s", d.Number, orDash(d.Error)))
	}
	return exitCode(1)
}

// followRun 实时写出部署或命令的输出，直到 finished 表示已结束。
// 输出写到标准输出；使用 --json 时写到标准错误，以便标准输出只包含
// 一个 JSON 文档。
func (c *Ctx) followRun(path, run string, finished func() (bool, error)) error {
	timeout := 60 * time.Minute
	if t := c.String("timeout"); t != "" {
		d, err := time.ParseDuration(t)
		if err != nil {
			return usageErr(T("--timeout needs a duration, for example 30m."))
		}
		timeout = d
	}
	deadline := time.Now().Add(timeout)
	out := c.env.Stdout
	if c.json {
		out = c.env.Stderr
	}
	offset := 0
	// read 写出新增内容，并说明是否还有更多内容在等待。
	read := func() (bool, error) {
		if run == "" {
			return false, nil
		}
		resp, err := c.get(path+"/runs/"+esc(run), url.Values{"offset": {strconv.Itoa(offset)}})
		var apiErr *api.Error
		if errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound {
			return false, nil
		}
		if err != nil {
			return false, err
		}
		var chunk struct {
			Data   string `json:"data"`
			Offset int    `json:"offset"`
			More   bool   `json:"more"`
		}
		_ = resp.Decode(&chunk)
		fmt.Fprint(out, chunk.Data)
		if chunk.Offset <= offset {
			return false, nil
		}
		offset = chunk.Offset
		return chunk.More, nil
	}
	for {
		more, err := read()
		if err != nil {
			return err
		}
		if more {
			continue
		}
		ended, err := finished()
		if err != nil {
			return err
		}
		if ended {
			for more, err = read(); more && err == nil; more, err = read() {
			}
			return err
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("%s", T("Not finished within %s; the work goes on on the server.", timeout))
		}
		if err := c.sleep(2 * c.env.Interval); err != nil {
			c.note("%s", T("You stopped following; the work goes on on the server."))
			return err
		}
	}
}

func deploymentsList(c *Ctx) error {
	path, err := c.appPath("/deployments")
	if err != nil {
		return err
	}
	n, err := c.Int("limit", 10)
	if err != nil {
		return err
	}
	resp, err := c.get(path, url.Values{"limit": {strconv.Itoa(n)}})
	if err != nil {
		return err
	}
	return show(c, resp, func(list []deployment) error {
		if len(list) == 0 {
			c.empty(T("No deployments yet."))
			return nil
		}
		var rows [][]string
		for _, d := range list {
			commit := d.Commit
			if len(commit) > 7 {
				commit = commit[:7]
			}
			number := "#" + strconv.Itoa(d.Number)
			if d.Live {
				number += " " + c.green("●")
			}
			rows = append(rows, []string{number, c.status(d.Status), orDash(d.Ref), orDash(commit), when(d.StartedAt), orDash(d.TriggeredBy)})
		}
		c.table([]string{T("No"), T("State"), T("Ref"), "COMMIT", T("Started"), T("By")}, rows)
		return nil
	})
}

func rollback(c *Ctx) error {
	path, err := c.appPath("")
	if err != nil {
		return err
	}
	body := map[string]any{}
	if c.Has("to") {
		n, err := c.Int("to", 0)
		if err != nil {
			return err
		}
		body["to"] = n
	}
	if err := c.confirm(T("Go back to the previous release?")); err != nil {
		return err
	}
	resp, err := c.send(http.MethodPost, path+"/rollback", body)
	if err != nil {
		return err
	}
	return c.followDeployment(resp, path)
}

func previewCreate(c *Ctx) error {
	path, err := c.appPath("/previews")
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodPost, path, map[string]string{"branch": c.Args[0]})
	if err != nil {
		return err
	}
	var p struct {
		URL string `json:"url"`
	}
	_ = json.Unmarshal(resp.Body, &p)
	return c.done(resp, T("Setting up the preview environment: %s", p.URL))
}

func previewDelete(c *Ctx) error {
	path, err := c.appPath("/previews/" + esc(c.Args[0]))
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodDelete, path, nil)
	if err != nil {
		return err
	}
	return c.done(resp, "")
}

// --- .env --------------------------------------------------------------

type envFile struct {
	Exists  bool              `json:"exists"`
	Values  map[string]string `json:"values"`
	Content string            `json:"content"`
	Missing []string          `json:"missing"`
}

func (c *Ctx) env_() (*envFile, *api.Response, error) {
	path, err := c.appPath("/env")
	if err != nil {
		return nil, nil, err
	}
	resp, err := c.get(path, nil)
	if err != nil {
		return nil, nil, err
	}
	var e envFile
	if err := resp.Decode(&e); err != nil {
		return nil, nil, err
	}
	return &e, resp, nil
}

func secret(key string) bool {
	for _, w := range []string{"PASSWORD", "SECRET", "KEY", "TOKEN", "PASS", "PRIVATE", "DSN"} {
		if strings.Contains(key, w) {
			return true
		}
	}
	return false
}

func envList(c *Ctx) error {
	e, resp, err := c.env_()
	if err != nil {
		return err
	}
	if c.json {
		return c.printJSON(resp.Data())
	}
	if !e.Exists {
		c.empty(T("The application has no .env file."))
		return nil
	}
	keys := make([]string, 0, len(e.Values))
	for k := range e.Values {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		v := e.Values[k]
		if secret(k) && v != "" && !c.Bool("reveal") {
			v = c.dim("••••••")
		}
		c.printf("%s=%s\n", k, v)
	}
	if len(e.Missing) > 0 {
		c.note("%s", c.yellow(T("In .env.example but not here: %s", strings.Join(e.Missing, ", "))))
	}
	return nil
}

func envGet(c *Ctx) error {
	e, _, err := c.env_()
	if err != nil {
		return err
	}
	v, ok := e.Values[strings.ToUpper(c.Args[0])]
	if !ok {
		c.errorf("%s", T("%s is not in .env.", strings.ToUpper(c.Args[0])))
		return exitCode(1)
	}
	if c.json {
		return c.printJSON(mustJSON(map[string]string{strings.ToUpper(c.Args[0]): v}))
	}
	c.println(v)
	return nil
}

func (c *Ctx) patchEnv(body map[string]any) error {
	path, err := c.appPath("/env")
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodPatch, path, body)
	if err != nil {
		return err
	}
	if c.json {
		return c.printJSON(resp.Body)
	}
	var d struct {
		Summary string `json:"summary"`
	}
	_ = resp.Decode(&d)
	msg := resp.Message()
	if d.Summary != "" {
		msg += " " + c.dim("("+d.Summary+")")
	}
	return c.done(nil, msg)
}

func envSet(c *Ctx) error {
	set := map[string]string{}
	for _, a := range c.Args {
		k, v, ok := strings.Cut(a, "=")
		if !ok || k == "" {
			return usageErr(T("%s is not in KEY=value form.", a))
		}
		set[strings.ToUpper(k)] = v
	}
	return c.patchEnv(map[string]any{"set": set})
}

func envUnset(c *Ctx) error {
	keys := make([]string, len(c.Args))
	for i, k := range c.Args {
		keys[i] = strings.ToUpper(k)
	}
	return c.patchEnv(map[string]any{"unset": keys})
}

func envPull(c *Ctx) error {
	e, _, err := c.env_()
	if err != nil {
		return err
	}
	if out := c.String("output"); out != "" {
		if err := os.WriteFile(out, []byte(e.Content), 0o600); err != nil {
			return err
		}
		return c.done(nil, T(".env written to %s.", out))
	}
	fmt.Fprint(c.env.Stdout, e.Content)
	return nil
}

func envPush(c *Ctx) error {
	content, err := c.env.ReadFile(c.Args[0])
	if err != nil {
		return err
	}
	path, err := c.appPath("/env")
	if err != nil {
		return err
	}
	if err := c.confirm(T("Replace the application's .env with %s?", c.Args[0])); err != nil {
		return err
	}
	resp, err := c.send(http.MethodPut, path, map[string]string{"content": string(content)})
	if err != nil {
		return err
	}
	return c.done(resp, "")
}

// --- 命令 --------------------------------------------------------------

// shellQuote 按面板命令行的读取方式拼接参数。
func shellQuote(args []string) string {
	out := make([]string, len(args))
	for i, a := range args {
		if a != "" && !strings.ContainsAny(a, " \t\n'\"\\$`;&|<>()*?[]{}~#!") {
			out[i] = a
			continue
		}
		out[i] = "'" + strings.ReplaceAll(a, "'", `'\''`) + "'"
	}
	return strings.Join(out, " ")
}

func runTool(c *Ctx, tool string) error {
	path, err := c.appPath("")
	if err != nil {
		return err
	}
	args := c.Args
	if len(args) == 0 {
		if tool != "artisan" {
			return usageErr(T("Write the command to run, for example: cpx %s install", tool))
		}
		args = []string{"list"}
	}
	resp, err := c.send(http.MethodPost, path+"/commands", map[string]string{"tool": tool, "command": shellQuote(args)})
	if err != nil {
		return err
	}
	var cmd struct {
		ID       int    `json:"id"`
		Run      string `json:"run"`
		Status   string `json:"status"`
		ExitCode *int   `json:"exit_code"`
		Error    string `json:"error"`
		Done     bool   `json:"done"`
	}
	_ = resp.Decode(&cmd)
	if err := c.followRun(path, cmd.Run, func() (bool, error) {
		r, err := c.get(path+"/commands/"+strconv.Itoa(cmd.ID), nil)
		if err != nil {
			return false, err
		}
		resp = r
		_ = r.Decode(&cmd)
		return cmd.Done, nil
	}); err != nil {
		return err
	}
	if c.json {
		_ = c.printJSON(resp.Data())
	}
	if cmd.Error != "" {
		c.errorf("%s", cmd.Error)
	}
	if cmd.ExitCode != nil && *cmd.ExitCode != 0 {
		return exitCode(*cmd.ExitCode)
	}
	if cmd.ExitCode == nil && cmd.Status == "failed" {
		return exitCode(1)
	}
	return nil
}

// --- 队列 --------------------------------------------------------------

func queuesStatus(c *Ctx) error {
	path, err := c.appPath("/queues")
	if err != nil {
		return err
	}
	resp, err := c.get(path, nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(q struct {
		Failed  *int `json:"failed"`
		Workers []struct {
			Name      string   `json:"name"`
			Queues    []string `json:"queues"`
			Processes int      `json:"processes"`
			Running   int      `json:"running"`
		} `json:"workers"`
		Pending []struct {
			Connection string `json:"connection"`
			Queue      string `json:"queue"`
			Size       int    `json:"size"`
		} `json:"pending"`
		Error string `json:"error"`
	}) error {
		if len(q.Workers) == 0 {
			c.empty(T("This application has no queue workers; add them in the panel's Queues section."))
			return nil
		}
		var rows [][]string
		for _, w := range q.Workers {
			running := fmt.Sprintf("%d/%d", w.Running, w.Processes)
			if w.Running < w.Processes {
				running = c.red(running)
			} else {
				running = c.green(running)
			}
			rows = append(rows, []string{w.Name, strings.Join(w.Queues, ", "), running})
		}
		c.table([]string{T("Worker"), T("Queues"), T("Running")}, rows)
		c.println()
		for _, p := range q.Pending {
			c.printf("%s %d\n", c.dim(T("Waiting jobs (%s):", p.Queue)), p.Size)
		}
		if q.Failed != nil {
			failed := strconv.Itoa(*q.Failed)
			if *q.Failed > 0 {
				failed = c.red(failed) + c.dim("  cpx queues failed")
			}
			c.printf("%s %s\n", c.dim(T("Failed:")), failed)
		}
		if q.Error != "" {
			c.println(c.red(q.Error))
		}
		return nil
	})
}

func queuesFailed(c *Ctx) error {
	path, err := c.appPath("/queues/failed")
	if err != nil {
		return err
	}
	resp, err := c.get(path, nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(list []struct {
		ID       string `json:"id"`
		Queue    string `json:"queue"`
		Job      string `json:"job"`
		Error    string `json:"error"`
		FailedAt string `json:"failed_at"`
	}) error {
		if len(list) == 0 {
			c.empty(T("No failed jobs."))
			return nil
		}
		var rows [][]string
		for _, j := range list {
			msg := j.Error
			if len(msg) > 80 {
				msg = msg[:77] + "…"
			}
			rows = append(rows, []string{j.ID, j.Queue, j.Job, j.FailedAt, msg})
		}
		c.table([]string{T("No"), T("Queue"), T("Job"), T("Time"), T("Error")}, rows)
		return nil
	})
}

func queuesRetry(c *Ctx) error {
	path, err := c.appPath("/queues/retry")
	if err != nil {
		return err
	}
	body := map[string]string{}
	if len(c.Args) > 0 {
		body["id"] = c.Args[0]
	}
	resp, err := c.send(http.MethodPost, path, body)
	if err != nil {
		return err
	}
	return c.done(resp, "")
}

func queuesRestart(c *Ctx) error {
	path, err := c.appPath("/queues/restart")
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodPost, path, nil)
	if err != nil {
		return err
	}
	return c.done(resp, "")
}

// --- 维护模式 ----------------------------------------------------------

type maintenanceState struct {
	Down   bool     `json:"down"`
	Mode   string   `json:"mode"`
	Allow  []string `json:"allow"`
	Bypass string   `json:"bypass_url"`
}

func (c *Ctx) printMaintenance(m maintenanceState) {
	if !m.Down {
		c.println(c.green("●") + " " + T("The application is up."))
		return
	}
	c.println(c.yellow("●") + " " + T("The application is in maintenance mode (%s).", m.Mode))
	c.pairs([][2]string{{T("Allowed addresses"), strings.Join(m.Allow, ", ")}, {T("Bypass link"), m.Bypass}})
}

func maintenanceStatus(c *Ctx) error {
	path, err := c.appPath("/maintenance")
	if err != nil {
		return err
	}
	resp, err := c.get(path, nil)
	if err != nil {
		return err
	}
	return show(c, resp, func(m maintenanceState) error {
		c.printMaintenance(m)
		return nil
	})
}

func maintenanceOn(c *Ctx) error {
	path, err := c.appPath("/maintenance")
	if err != nil {
		return err
	}
	body := map[string]any{"down": true}
	if m := c.String("mode"); m != "" {
		body["mode"] = m
	}
	if a := c.Strings("allow"); len(a) > 0 {
		body["allow"] = a
	}
	if s := c.String("secret"); s != "" {
		body["secret"] = s
	}
	if c.Has("retry") {
		n, err := c.Int("retry", 0)
		if err != nil {
			return err
		}
		body["retry"] = n
	}
	if f := c.String("html-file"); f != "" {
		html, err := c.env.ReadFile(f)
		if err != nil {
			return err
		}
		body["html"] = string(html)
		if _, ok := body["mode"]; !ok {
			body["mode"] = "custom"
		}
	}
	resp, err := c.send(http.MethodPost, path, body)
	if err != nil {
		return err
	}
	if c.json {
		return c.printJSON(resp.Data())
	}
	var m maintenanceState
	_ = resp.Decode(&m)
	c.printMaintenance(m)
	return nil
}

func maintenanceOff(c *Ctx) error {
	path, err := c.appPath("/maintenance")
	if err != nil {
		return err
	}
	resp, err := c.send(http.MethodPost, path, map[string]bool{"down": false})
	if err != nil {
		return err
	}
	return c.done(resp, "")
}

// --- 日志 --------------------------------------------------------------

type logEntry struct {
	At          string `json:"at"`
	Environment string `json:"environment"`
	Level       string `json:"level"`
	Message     string `json:"message"`
	Detail      string `json:"detail"`
}

func logs(c *Ctx) error {
	path, err := c.appPath("/logs")
	if err != nil {
		return err
	}
	n, err := c.Int("lines", 50)
	if err != nil {
		return err
	}
	q := url.Values{"limit": {strconv.Itoa(n)}}
	for _, k := range []string{"level", "file", "search"} {
		if v := c.String(k); v != "" {
			q.Set(k, v)
		}
	}
	seen := map[string]bool{}
	first := true
	for {
		resp, err := c.get(path, q)
		if err != nil {
			return err
		}
		var l struct {
			File    string     `json:"file"`
			Entries []logEntry `json:"entries"`
		}
		if err := resp.Decode(&l); err != nil {
			return err
		}
		if c.json && !c.Bool("follow") {
			return c.printJSON(resp.Data())
		}
		if first && len(l.Entries) == 0 && !c.Bool("follow") {
			c.empty(T("The log has no entries."))
			return nil
		}
		// 面板按从新到旧返回；屏幕上按从旧到新显示。
		for i := len(l.Entries) - 1; i >= 0; i-- {
			e := l.Entries[i]
			id := e.At + "\x00" + e.Level + "\x00" + e.Message
			if seen[id] {
				continue
			}
			seen[id] = true
			if c.json {
				data, _ := json.Marshal(e)
				c.println(string(data))
				continue
			}
			c.printf("%s %s %s\n", c.dim(e.At), c.logLevel(e.Level), e.Message)
			if c.Bool("detail") && e.Detail != "" {
				c.println(c.dim(e.Detail))
			}
		}
		first = false
		if !c.Bool("follow") {
			return nil
		}
		if err := c.sleep(3 * c.env.Interval); err != nil {
			return nil
		}
	}
}

func (c *Ctx) logLevel(level string) string {
	text := strings.ToUpper(level)
	switch level {
	case "emergency", "alert", "critical", "error":
		return c.red(text)
	case "warning":
		return c.yellow(text)
	}
	return c.dim(text)
}
