package app

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/ScriptElite/cpx/cli/internal/api"
	"github.com/ScriptElite/cpx/cli/internal/config"
)

// panel 是一个假的 Cpx 面板：按 "METHOD /path" 注册的处理函数，
// 以及收到的每个请求。
type panel struct {
	t        *testing.T
	mu       sync.Mutex
	handlers map[string]http.HandlerFunc
	requests []*recorded
}

type recorded struct {
	Method, Path, Query, Auth, Lang, Agent string
	Body                                   map[string]any
}

func newPanel(t *testing.T) *panel {
	return &panel{t: t, handlers: map[string]http.HandlerFunc{}}
}

func (p *panel) on(route string, h http.HandlerFunc) { p.handlers[route] = h }

// json 以 status 和 v 作出应答。
func reply(status int, v any) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(status)
		_ = json.NewEncoder(w).Encode(v)
	}
}

func (p *panel) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	rec := &recorded{Method: r.Method, Path: r.URL.Path, Query: r.URL.RawQuery, Auth: r.Header.Get("Authorization"), Lang: r.Header.Get("Accept-Language"), Agent: r.Header.Get("User-Agent")}
	data, _ := io.ReadAll(r.Body)
	_ = json.Unmarshal(data, &rec.Body)
	p.mu.Lock()
	p.requests = append(p.requests, rec)
	h := p.handlers[r.Method+" "+r.URL.Path]
	p.mu.Unlock()
	if h == nil {
		reply(404, map[string]string{"message": "no route " + r.Method + " " + r.URL.Path})(w, r)
		return
	}
	h(w, r)
}

func (p *panel) last(method, path string) *recorded {
	p.mu.Lock()
	defer p.mu.Unlock()
	for i := len(p.requests) - 1; i >= 0; i-- {
		if p.requests[i].Method == method && p.requests[i].Path == path {
			return p.requests[i]
		}
	}
	p.t.Fatalf("no %s %s", method, path)
	return nil
}

type result struct {
	out, err string
	code     int
}

// run 使用 vars 作为环境运行 cpx。
func run(t *testing.T, vars map[string]string, stdin string, args ...string) result {
	t.Helper()
	var out, errOut bytes.Buffer
	if _, ok := vars["CPX_CONFIG"]; !ok {
		t.Fatal("CPX_CONFIG not set")
	}
	env := &Env{
		Stdin:    strings.NewReader(stdin),
		Stdout:   &out,
		Stderr:   &errOut,
		Getenv:   func(k string) string { return vars[k] },
		Geteuid:  func() int { return 1000 },
		Hostname: func() (string, error) { return "laptop", nil },
		ReadFile: os.ReadFile,
		Interval: time.Millisecond,
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			return nil, os.ErrPermission
		},
	}
	if vars["interactive"] == "1" {
		env.Interactive = true
	}
	if vars["browser"] != "" {
		env.OpenBrowser = func(u string) error {
			vars["opened"] = u
			return nil
		}
	}
	code := Main(args, env)
	return result{out.String(), errOut.String(), code}
}

func vars(t *testing.T) map[string]string {
	return map[string]string{"CPX_CONFIG": filepath.Join(t.TempDir(), "config.json"), "LANG": "en_US.UTF-8"}
}

var adminMe = map[string]any{"data": map[string]any{
	"kind": "key", "name": "李明", "email": "liming@example.com", "account": "admin", "role": "full", "role_name": "Full administrator",
	"key":    map[string]any{"name": "Command line: laptop · Linux", "kind": "cli", "scope": "write", "expires_at": "2027-10-20T10:00:00+03:00"},
	"server": map[string]any{"hostname": "web1", "version": "1.4.0"},
}}

func signedIn(t *testing.T, p *panel) (map[string]string, *httptest.Server) {
	t.Helper()
	srv := httptest.NewServer(p)
	t.Cleanup(srv.Close)
	p.on("GET /api/v1/me", reply(200, adminMe))
	v := vars(t)
	if r := run(t, v, "", "login", srv.URL, "--token", "sfx_panel_abc"); r.code != 0 {
		t.Fatalf("login: %d %s %s", r.code, r.out, r.err)
	}
	return v, srv
}

func TestLoginWithATokenKeepsAProfile(t *testing.T) {
	p := newPanel(t)
	v, srv := signedIn(t, p)
	cfg, err := config.Load(v["CPX_CONFIG"])
	if err != nil {
		t.Fatal(err)
	}
	name, prof := cfg.Get("")
	if name != "127.0.0.1" || prof.Token != "sfx_panel_abc" || prof.Account != "admin" || prof.URL != srv.URL {
		t.Fatalf("profile %s %+v", name, prof)
	}
	if st, _ := os.Stat(v["CPX_CONFIG"]); st.Mode().Perm() != 0o600 {
		t.Fatalf("config mode %v", st.Mode().Perm())
	}
	me := p.last("GET", "/api/v1/me")
	if me.Auth != "Bearer sfx_panel_abc" || me.Lang != "en" || !strings.HasPrefix(me.Agent, "cpx/") {
		t.Fatalf("headers %+v", me)
	}

	r := run(t, v, "", "whoami")
	if r.code != 0 || !strings.Contains(r.out, "李明 <liming@example.com>") || !strings.Contains(r.out, "Cpx 1.4.0") {
		t.Fatalf("whoami: %+v", r)
	}
	r = run(t, v, "", "whoami", "--lang", "en")
	if p.last("GET", "/api/v1/me").Lang != "en" || !strings.Contains(r.out, "Account") {
		t.Fatalf("english whoami: %+v", r)
	}
}

func TestLoginThroughTheBrowser(t *testing.T) {
	p := newPanel(t)
	srv := httptest.NewServer(p)
	defer srv.Close()
	asked := 0
	p.on("POST /api/v1/cli/login", reply(201, map[string]any{"code": "ABCD-EFGH", "device": "secret", "url": srv.URL + "/cli/approve?code=ABCD-EFGH", "interval": 1, "expires_in": 600}))
	p.on("POST /api/v1/cli/login/token", func(w http.ResponseWriter, r *http.Request) {
		asked++
		if asked < 3 {
			reply(202, map[string]string{"status": "pending"})(w, r)
			return
		}
		reply(200, map[string]string{"status": "approved", "key": "sfx_panel_new"})(w, r)
	})
	p.on("GET /api/v1/me", reply(200, adminMe))
	v := vars(t)
	v["browser"] = "1"
	r := run(t, v, "", "login", srv.URL, "--profile", "web1")
	if r.code != 0 {
		t.Fatalf("%+v", r)
	}
	if v["opened"] != srv.URL+"/cli/approve?code=ABCD-EFGH" || !strings.Contains(r.err, "ABCD-EFGH") {
		t.Fatalf("browser %q, stderr %s", v["opened"], r.err)
	}
	if got := p.last("POST", "/api/v1/cli/login").Body["client"]; got != "laptop · "+map[string]string{"linux": "Linux", "darwin": "macOS"}[runtime.GOOS] {
		t.Fatalf("client %v", got)
	}
	if p.last("POST", "/api/v1/cli/login/token").Body["device"] != "secret" || asked != 3 {
		t.Fatalf("collected after %d", asked)
	}
	cfg, _ := config.Load(v["CPX_CONFIG"])
	if cfg.Current != "web1" || cfg.Profiles["web1"].Token != "sfx_panel_new" {
		t.Fatalf("%+v", cfg)
	}
	if !strings.Contains(r.out, "Signed in to") {
		t.Fatalf("out %s", r.out)
	}
}

func TestARefusedSignInSaysWhy(t *testing.T) {
	p := newPanel(t)
	srv := httptest.NewServer(p)
	defer srv.Close()
	p.on("POST /api/v1/cli/login", reply(201, map[string]any{"code": "ABCD-EFGH", "device": "d", "url": srv.URL, "interval": 1}))
	p.on("POST /api/v1/cli/login/token", reply(403, map[string]string{"status": "denied", "message": "The sign-in was refused in the browser."}))
	v := vars(t)
	r := run(t, v, "", "login", srv.URL, "--no-browser")
	if r.code != 1 || !strings.Contains(r.err, "The sign-in was refused in the browser.") {
		t.Fatalf("%+v", r)
	}
	if _, err := os.Stat(v["CPX_CONFIG"]); err == nil {
		t.Fatal("a refused sign-in saved a profile")
	}
}

func TestASelfSignedPanelIsPinnedByItsFingerprint(t *testing.T) {
	p := newPanel(t)
	p.on("GET /api/v1/me", reply(200, adminMe))
	p.on("GET /api/v1/sites", reply(200, map[string]any{"data": []any{}}))
	srv := httptest.NewTLSServer(p)
	defer srv.Close()
	fp := api.Fingerprint(srv.Certificate())
	v := vars(t)

	// 未询问：没有终端，因此必须提供指纹。
	r := run(t, v, "", "login", srv.URL, "--token", "sfx_panel_abc")
	if r.code != 2 || !strings.Contains(r.err, api.Format(fp)) || !strings.Contains(r.err, "--fingerprint "+fp) {
		t.Fatalf("%+v", r)
	}
	r = run(t, v, "", "login", srv.URL, "--token", "sfx_panel_abc", "--fingerprint", strings.Repeat("ab", 32))
	if r.code != 1 || !strings.Contains(r.err, "not the expected one") {
		t.Fatalf("%+v", r)
	}
	// 在终端中询问。
	v["interactive"] = "1"
	r = run(t, v, "y\n", "login", srv.URL, "--token", "sfx_panel_abc")
	if r.code != 0 {
		t.Fatalf("%+v", r)
	}
	cfg, _ := config.Load(v["CPX_CONFIG"])
	if _, prof := cfg.Get(""); prof.Fingerprint != fp {
		t.Fatalf("pinned %q, want %q", prof.Fingerprint, fp)
	}
	if r := run(t, v, "", "sites", "list"); r.code != 0 {
		t.Fatalf("%+v", r)
	}

	// 与固定的证书不同的证书会被拒绝。
	cfg.Profiles[cfg.Current].Fingerprint = strings.Repeat("cd", 32)
	_ = cfg.Save()
	r = run(t, v, "", "sites", "list")
	if r.code != 1 || !strings.Contains(r.err, "certificate changed") {
		t.Fatalf("%+v", r)
	}
}

func TestCIUsesTheEnvironmentWithoutAProfile(t *testing.T) {
	p := newPanel(t)
	srv := httptest.NewServer(p)
	defer srv.Close()
	p.on("GET /api/v1/me", reply(200, map[string]any{"data": map[string]any{"kind": "token", "name": "GitHub Actions", "account": "token", "role": "deploy", "role_name": "Deployment", "app": "api.example.com"}}))
	p.on("POST /api/v1/apps/api.example.com/deploy", reply(202, map[string]any{"message": "Deployment queued.", "deployment": 7, "status": "queued", "run": "deploy-7"}))
	v := vars(t)
	v["CPX_URL"], v["CPX_TOKEN"], v["LANG"] = srv.URL, "sfx_tok", "C.UTF-8"
	r := run(t, v, "", "deploy", "--ref", "v1.2.0", "--no-migrate")
	if r.code != 0 || !strings.Contains(r.out, "Deployment 7") {
		t.Fatalf("%+v", r)
	}
	d := p.last("POST", "/api/v1/apps/api.example.com/deploy")
	if d.Auth != "Bearer sfx_tok" || d.Body["ref"] != "v1.2.0" || d.Body["migrate"] != false || d.Lang != "en" {
		t.Fatalf("%+v", d)
	}
}

func deployPanel(t *testing.T, final string) (*panel, map[string]string) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("POST /api/v1/apps/api.example.com/deploy", reply(202, map[string]any{"deployment": 8, "status": "queued", "run": "deploy-8"}))
	polls := 0
	p.on("GET /api/v1/apps/api.example.com/deployments/8", func(w http.ResponseWriter, r *http.Request) {
		polls++
		status, done := "running", false
		if polls >= 2 {
			status, done = final, true
		}
		reply(200, map[string]any{"deployment": 8, "status": status, "done": done, "commit": "abcdef123456", "error": "Health check returned 500", "run": "deploy-8"})(w, r)
	})
	log := "$ git fetch\n$ composer install\n$ php artisan migrate --force\n"
	p.on("GET /api/v1/apps/api.example.com/runs/deploy-8", func(w http.ResponseWriter, r *http.Request) {
		offset, _ := strconv.Atoi(r.URL.Query().Get("offset"))
		end := min(offset+12, len(log))
		reply(200, map[string]any{"data": map[string]any{"data": log[offset:end], "offset": end, "more": end < len(log), "done": polls >= 2}})(w, r)
	})
	return p, v
}

func TestDeployWaitStreamsTheLogAndFailsWithTheDeploy(t *testing.T) {
	_, v := deployPanel(t, "succeeded")
	r := run(t, v, "", "deploy", "-a", "api.example.com", "--wait")
	if r.code != 0 || !strings.Contains(r.out, "$ composer install\n$ php artisan migrate --force\n") || !strings.Contains(r.out, "Deployment 8 is live · abcdef1") {
		t.Fatalf("%+v", r)
	}
	_, v = deployPanel(t, "rolled_back")
	r = run(t, v, "", "deploy", "-a", "api.example.com", "--wait")
	if r.code != 1 || !strings.Contains(r.err, "the previous release is live: Health check returned 500") {
		t.Fatalf("%+v", r)
	}
}

func TestArtisanPassesItsArgumentsAndExitCode(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("POST /api/v1/apps/api.example.com/commands", reply(202, map[string]any{"data": map[string]any{"id": 3, "run": "cmd-3", "status": "queued", "done": false}}))
	p.on("GET /api/v1/apps/api.example.com/commands/3", reply(200, map[string]any{"data": map[string]any{"id": 3, "run": "cmd-3", "status": "failed", "exit_code": 3, "done": true}}))
	p.on("GET /api/v1/apps/api.example.com/runs/cmd-3", reply(200, map[string]any{"data": map[string]any{"data": "", "offset": 0, "more": false, "done": true}}))
	r := run(t, v, "", "artisan", "-a", "api.example.com", "db:seed", "--class", "User Seeder", "--force")
	if r.code != 3 {
		t.Fatalf("%+v", r)
	}
	body := p.last("POST", "/api/v1/apps/api.example.com/commands").Body
	if body["tool"] != "artisan" || body["command"] != "db:seed --class 'User Seeder' --force" {
		t.Fatalf("%v", body)
	}
}

func TestEnvMasksSecretsAndSetsKeys(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("GET /api/v1/apps", reply(200, map[string]any{"data": []any{map[string]any{"domain": "api.example.com"}}}))
	p.on("GET /api/v1/apps/api.example.com/env", reply(200, map[string]any{"data": map[string]any{"exists": true, "values": map[string]string{"APP_NAME": "Cargo", "DB_PASSWORD": "secret"}, "content": "APP_NAME=Cargo\nDB_PASSWORD=secret\n", "missing": []string{}}}))
	p.on("PATCH /api/v1/apps/api.example.com/env", reply(200, map[string]any{"message": ".env saved.", "data": map[string]any{"changed": true, "summary": "1 changed"}}))
	r := run(t, v, "", "env")
	if r.code != 0 || !strings.Contains(r.out, "APP_NAME=Cargo") || strings.Contains(r.out, "secret") {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "", "env", "get", "db_password"); r.out != "secret\n" {
		t.Fatalf("%+v", r)
	}
	r = run(t, v, "", "env", "set", "APP_DEBUG=false", "mail_from=a=b")
	if r.code != 0 || !strings.Contains(r.out, ".env saved.") {
		t.Fatalf("%+v", r)
	}
	set := p.last("PATCH", "/api/v1/apps/api.example.com/env").Body["set"].(map[string]any)
	if set["APP_DEBUG"] != "false" || set["MAIL_FROM"] != "a=b" {
		t.Fatalf("%v", set)
	}
	if r := run(t, v, "", "env", "set", "NOVALUE"); r.code != 2 {
		t.Fatalf("%+v", r)
	}
}

func TestListsAreTablesOrTheJSONAsItCame(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	sites := map[string]any{"data": []any{
		map[string]any{"domain": "store.example.com", "status": "active", "php_version": "8.4", "https": true, "disk_bytes": 1288490188, "customer": map[string]any{"name": "咖啡工坊"}, "extra": "kept"},
	}}
	p.on("GET /api/v1/sites", reply(200, sites))
	r := run(t, v, "", "sites", "list")
	if r.code != 0 || !strings.Contains(r.out, "store.example.com") || !strings.Contains(r.out, "Active") || !strings.Contains(r.out, "1.2 GB") || !strings.Contains(r.out, "SITE") {
		t.Fatalf("%+v", r)
	}
	r = run(t, v, "", "sites", "--json", "ls")
	var got []map[string]any
	if err := json.Unmarshal([]byte(r.out), &got); err != nil || got[0]["extra"] != "kept" {
		t.Fatalf("%v %+v", err, r)
	}
}

func TestAServiceShowsWhatStoppingItWouldAffect(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("GET /api/v1/services/nginx", reply(200, map[string]any{"data": map[string]any{
		"unit": "nginx", "name": "Nginx", "state": "active", "sub_state": "running", "enabled": "enabled", "affects": "All sites (2 sites) stop answering.",
	}}))
	r := run(t, v, "", "services", "status", "nginx")
	for _, want := range []string{"Running", "Starts at boot:  yes", "All sites (2 sites) stop answering."} {
		if r.code != 0 || !strings.Contains(r.out, want) {
			t.Fatalf("no %q in %+v", want, r)
		}
	}
}

func TestColoredCellsStayAligned(t *testing.T) {
	var out bytes.Buffer
	c := &Ctx{env: &Env{Stdout: &out}, color: true}
	c.table([]string{"Site", "State"}, [][]string{{"a.com", c.green("Active")}, {"long-name.com", "x"}})
	lines := strings.Split(strings.TrimSpace(ansi.ReplaceAllString(out.String(), "")), "\n")
	if len(lines) != 3 || strings.Index(lines[1], "Active") != strings.Index(lines[2], "x") {
		t.Fatalf("%q", lines)
	}
}

func TestPanelRefusalsAreShownAsTheySaid(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("POST /api/v1/sites", reply(422, map[string]any{"message": "This domain already belongs to a site.", "errors": map[string][]string{"domain": {"This domain already belongs to a site."}}}))
	r := run(t, v, "", "sites", "create", "example.com")
	if r.code != 1 || r.err != "cpx: This domain already belongs to a site.\n" {
		t.Fatalf("%+v", r)
	}
	p.on("GET /api/v1/sites", reply(401, map[string]any{"message": "This API key was revoked."}))
	r = run(t, v, "", "sites", "list")
	if r.code != 1 || !strings.Contains(r.err, "Sign in again: cpx login http://127.0.0.1") {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "", "sites", "list", "--unknown"); r.code != 2 || !strings.Contains(r.err, "Unknown option: --unknown") {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "", "sites", "show"); r.code != 2 {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "", "none"); r.code != 2 || !strings.Contains(r.err, "Unknown command: none") {
		t.Fatalf("%+v", r)
	}
}

func TestDeletingWithoutATerminalNeedsYes(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("DELETE /api/v1/sites/example.com", reply(202, map[string]any{"message": "Deleting example.com."}))
	if r := run(t, v, "", "sites", "delete", "example.com"); r.code != 2 || !strings.Contains(r.err, "--yes") {
		t.Fatalf("%+v", r)
	}
	v["interactive"] = "1"
	if r := run(t, v, "wrong.com\n", "sites", "delete", "example.com"); r.code != 1 {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "example.com\n", "sites", "delete", "example.com", "--keep-dns"); r.code != 0 {
		t.Fatalf("%+v", r)
	}
	if q := p.last("DELETE", "/api/v1/sites/example.com").Query; q != "keep_dns=1" {
		t.Fatalf("query %q", q)
	}
	if r := run(t, v, "example.com\n", "sites", "delete", "example.com", "--keep-dns", "--no-backup"); r.code != 0 {
		t.Fatalf("%+v", r)
	}
	if q := p.last("DELETE", "/api/v1/sites/example.com").Query; q != "backup=0&keep_dns=1" {
		t.Fatalf("query %q", q)
	}
}

func TestAMailboxPasswordIsShownOnce(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("POST /api/v1/mail/domains/example.com/mailboxes", reply(201, map[string]any{"data": map[string]any{"address": "info@example.com", "name": "info", "password": "Gk7-pQ2x-W9mR"}}))
	r := run(t, v, "", "mail", "create", "info@example.com", "--quota", "2048")
	if r.code != 0 || !strings.Contains(r.out, "Gk7-pQ2x-W9mR") {
		t.Fatalf("%+v", r)
	}
	if b := p.last("POST", "/api/v1/mail/domains/example.com/mailboxes").Body; b["name"] != "info" || b["quota_mb"] != float64(2048) || b["password"] != nil {
		t.Fatalf("%v", b)
	}
	r = run(t, v, "my-own-password-123\n", "mail", "create", "sales@example.com", "--password-stdin")
	if b := p.last("POST", "/api/v1/mail/domains/example.com/mailboxes").Body; b["password"] != "my-own-password-123" {
		t.Fatalf("%v %+v", b, r)
	}
}

func TestCompletionListsCommandsFlagsAndSites(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("GET /api/v1/sites", reply(200, map[string]any{"data": []any{map[string]any{"domain": "store.example.com"}}}))
	words := func(args ...string) []string {
		r := run(t, v, "", append([]string{"__complete", "--"}, args...)...)
		return strings.Fields(r.out)
	}
	if got := words("si"); !contains(got, "sites") || contains(got, "__complete") {
		t.Fatalf("%v", got)
	}
	if got := words("sites", ""); !contains(got, "create") || !contains(got, "list") {
		t.Fatalf("%v", got)
	}
	if got := words("sites", "show", ""); !contains(got, "store.example.com") {
		t.Fatalf("%v", got)
	}
	if got := words("deploy", "--"); !contains(got, "--wait") || !contains(got, "--json") {
		t.Fatalf("%v", got)
	}
	for _, sh := range []string{"bash", "zsh", "fish"} {
		if r := run(t, v, "", "completion", sh); r.code != 0 || !strings.Contains(r.out, "__complete --") {
			t.Fatalf("%s: %+v", sh, r)
		}
	}
}

func TestLogoutClosesTheKey(t *testing.T) {
	p := newPanel(t)
	v, _ := signedIn(t, p)
	p.on("DELETE /api/v1/me", func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(204) })
	r := run(t, v, "", "logout")
	if r.code != 0 || !strings.Contains(r.out, "the key is closed on the panel") {
		t.Fatalf("%+v", r)
	}
	cfg, _ := config.Load(v["CPX_CONFIG"])
	if len(cfg.Profiles) != 0 {
		t.Fatalf("%+v", cfg)
	}
	if r := run(t, v, "", "sites", "list"); r.code != 1 || !strings.Contains(r.err, "cpx login") {
		t.Fatalf("%+v", r)
	}
}

func TestHelpIsInEnglish(t *testing.T) {
	v := vars(t)
	r := run(t, v, "", "--help")
	if r.code != 0 || !strings.Contains(r.out, "Usage:") || !strings.Contains(r.out, "Hosting:") || strings.Contains(r.out, "__complete") {
		t.Fatalf("%+v", r)
	}
	r = run(t, v, "", "deploy", "--help", "--lang", "en")
	if r.code != 0 || !strings.Contains(r.out, "Usage: cpx deploy") || !strings.Contains(r.out, "--no-migrate") {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "", "sites"); r.code != 0 || !strings.Contains(r.out, "create") {
		t.Fatalf("%+v", r)
	}
	if r := run(t, v, "", "help", "env", "set"); r.code != 0 || !strings.Contains(r.out, "cpx env set") {
		t.Fatalf("%+v", r)
	}
}

func TestShellQuote(t *testing.T) {
	cases := map[string][]string{
		"migrate --force":             {"migrate", "--force"},
		"tinker --execute 'echo 1;'":  {"tinker", "--execute", "echo 1;"},
		`about ''`:                    {"about", ""},
		`x 'it'\''s'`:                 {"x", "it's"},
		"route:list --path=api/v1/*x": nil,
	}
	for want, args := range cases {
		if args == nil {
			continue
		}
		if got := shellQuote(args); got != want {
			t.Errorf("shellQuote(%q) = %s, want %s", args, got, want)
		}
	}
}

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}

func TestSetupURLAsksThePanelForANewLink(t *testing.T) {
	dir := t.TempDir()
	cfg := filepath.Join(dir, "panel.json")
	os.WriteFile(cfg, []byte(`{"php":"8.5"}`), 0o644)
	var out, errOut bytes.Buffer
	var ran []string
	answer := `{"url":"https://203.0.113.10:8443/install/abc","urls":["https://203.0.113.10:8443/install/abc","https://srv1.example.com:8443/install/abc"],"expires_at":"2026-10-21T19:00:00+00:00"}`
	env := &Env{
		Stdout: &out, Stderr: &errOut, Stdin: strings.NewReader(""),
		Getenv: func(k string) string {
			return map[string]string{"CPX_CONFIG": filepath.Join(dir, "c.json"), "LANG": "en_US.UTF-8"}[k]
		},
		Geteuid:  func() int { return 0 },
		Hostname: func() (string, error) { return "srv1", nil },
		ReadFile: func(p string) ([]byte, error) {
			if p == panelConfig {
				return os.ReadFile(cfg)
			}
			return os.ReadFile(p)
		},
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			ran = append([]string{name}, args...)
			return []byte(answer + "\n"), nil
		},
	}
	if code := Main([]string{"setup-url"}, env); code != 0 {
		t.Fatalf("setup-url: %d %s", code, errOut.String())
	}
	if got := strings.Join(ran, " "); got != "runuser -u cpx -- env -C /opt/cpx/current/panel php8.5 artisan cpx:setup-url --json" {
		t.Errorf("ran %q", got)
	}
	if !strings.Contains(out.String(), "https://203.0.113.10:8443/install/abc\nhttps://srv1.example.com:8443/install/abc\n") {
		t.Errorf("stdout %q", out.String())
	}

	// 已有管理员的面板会说明这一点。
	answer = `{"error":"This panel already has an administrator."}`
	out.Reset()
	errOut.Reset()
	if code := Main([]string{"setup-url"}, env); code == 0 || !strings.Contains(errOut.String(), "already has an administrator") {
		t.Errorf("with an administrator: %d %q", code, errOut.String())
	}

	env.Geteuid = func() int { return 1000 }
	if code := Main([]string{"setup-url"}, env); code == 0 {
		t.Error("ran without root")
	}
}

func TestResetPasswordPrintsTheLink(t *testing.T) {
	dir := t.TempDir()
	cfg := filepath.Join(dir, "panel.json")
	os.WriteFile(cfg, []byte(`{"php":"8.5"}`), 0o644)
	var out, errOut bytes.Buffer
	var ran []string
	answer := `{"email":"jane@example.com","url":"https://203.0.113.10:8443/reset-password/abc?email=jane%40example.com","urls":["https://203.0.113.10:8443/reset-password/abc?email=jane%40example.com"],"expires_at":"2026-10-28T13:00:00+00:00"}`
	env := &Env{
		Stdout: &out, Stderr: &errOut, Stdin: strings.NewReader(""),
		Getenv: func(k string) string {
			return map[string]string{"CPX_CONFIG": filepath.Join(dir, "c.json"), "LANG": "en_US.UTF-8"}[k]
		},
		Geteuid:  func() int { return 0 },
		Hostname: func() (string, error) { return "srv1", nil },
		ReadFile: func(p string) ([]byte, error) {
			if p == panelConfig {
				return os.ReadFile(cfg)
			}
			return os.ReadFile(p)
		},
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			ran = append([]string{name}, args...)
			return []byte(answer + "\n"), nil
		},
	}
	if code := Main([]string{"reset-password", "jane@example.com"}, env); code != 0 {
		t.Fatalf("reset-password: %d %s", code, errOut.String())
	}
	// 地址放在 "--" 之后，因此 artisan 不会把它当作选项读取。
	if got := strings.Join(ran, " "); got != "runuser -u cpx -- env -C /opt/cpx/current/panel php8.5 artisan cpx:reset-link --json -- jane@example.com" {
		t.Errorf("ran %q", got)
	}
	if !strings.Contains(out.String(), "https://203.0.113.10:8443/reset-password/abc?email=jane%40example.com\n") {
		t.Errorf("stdout %q", out.String())
	}

	answer = `{"error":"There is no account with nobody@example.com."}`
	errOut.Reset()
	if code := Main([]string{"reset-password", "nobody@example.com"}, env); code == 0 || !strings.Contains(errOut.String(), "no account") {
		t.Errorf("unknown address: %d %q", code, errOut.String())
	}

	if code := Main([]string{"reset-password"}, env); code == 0 {
		t.Error("ran without an address")
	}
	env.Geteuid = func() int { return 1000 }
	if code := Main([]string{"reset-password", "jane@example.com"}, env); code == 0 {
		t.Error("ran without root")
	}
}

func TestChangeEmailChangesItOnTheServer(t *testing.T) {
	dir := t.TempDir()
	cfg := filepath.Join(dir, "panel.json")
	os.WriteFile(cfg, []byte(`{"php":"8.5"}`), 0o644)
	var out, errOut bytes.Buffer
	var ran []string
	answer := `{"old":"alex@calltach.app","email":"alex@calltech.app"}`
	env := &Env{
		Stdout: &out, Stderr: &errOut, Stdin: strings.NewReader(""),
		Getenv: func(k string) string {
			return map[string]string{"CPX_CONFIG": filepath.Join(dir, "c.json"), "LANG": "en_US.UTF-8"}[k]
		},
		Geteuid:  func() int { return 0 },
		Hostname: func() (string, error) { return "srv1", nil },
		ReadFile: func(p string) ([]byte, error) {
			if p == panelConfig {
				return os.ReadFile(cfg)
			}
			return os.ReadFile(p)
		},
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			ran = append([]string{name}, args...)
			return []byte(answer + "\n"), nil
		},
	}
	if code := Main([]string{"change-email", "alex@calltach.app", "alex@calltech.app"}, env); code != 0 {
		t.Fatalf("change-email: %d %s", code, errOut.String())
	}
	// 地址放在 "--" 之后，因此 artisan 不会把它们当作选项读取。
	if got := strings.Join(ran, " "); got != "runuser -u cpx -- env -C /opt/cpx/current/panel php8.5 artisan cpx:change-email --json -- alex@calltach.app alex@calltech.app" {
		t.Errorf("ran %q", got)
	}
	if !strings.Contains(out.String()+errOut.String(), "alex@calltech.app") {
		t.Errorf("output %q %q", out.String(), errOut.String())
	}

	answer = `{"error":"A panel account with this email address already exists."}`
	errOut.Reset()
	if code := Main([]string{"change-email", "a@example.com", "b@example.com"}, env); code == 0 || !strings.Contains(errOut.String(), "already exists") {
		t.Errorf("taken address: %d %q", code, errOut.String())
	}
	if code := Main([]string{"change-email", "a@example.com"}, env); code == 0 {
		t.Error("ran with one address")
	}
	env.Geteuid = func() int { return 1000 }
	if code := Main([]string{"change-email", "a@example.com", "b@example.com"}, env); code == 0 {
		t.Error("ran without root")
	}
}

func TestFirewallUnblockLetsAnAddressInAgain(t *testing.T) {
	dir := t.TempDir()
	cfg := filepath.Join(dir, "panel.json")
	os.WriteFile(cfg, []byte(`{"php":"8.5"}`), 0o644)
	var out, errOut bytes.Buffer
	var ran []string
	answer := `{"address":"203.0.113.77","removed":2,"lifted":["203.0.113.77","203.0.113.77 (Fail2ban: Panel login)"]}`
	env := &Env{
		Stdout: &out, Stderr: &errOut, Stdin: strings.NewReader(""),
		Getenv: func(k string) string {
			return map[string]string{"CPX_CONFIG": filepath.Join(dir, "c.json"), "LANG": "en_US.UTF-8"}[k]
		},
		Geteuid:  func() int { return 0 },
		Hostname: func() (string, error) { return "srv1", nil },
		ReadFile: func(p string) ([]byte, error) {
			if p == panelConfig {
				return os.ReadFile(cfg)
			}
			return os.ReadFile(p)
		},
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			ran = append([]string{name}, args...)
			return []byte(answer + "\n"), nil
		},
	}
	if code := Main([]string{"firewall", "unblock", "203.0.113.77"}, env); code != 0 {
		t.Fatalf("firewall unblock: %d %s", code, errOut.String())
	}
	// 地址放在 "--" 之后，因此 artisan 不会把它当作选项读取。
	if got := strings.Join(ran, " "); got != "runuser -u cpx -- env -C /opt/cpx/current/panel php8.5 artisan cpx:unblock --json -- 203.0.113.77" {
		t.Errorf("ran %q", got)
	}
	if got := out.String(); !strings.Contains(got, "203.0.113.77 is let in again") || !strings.Contains(got, "203.0.113.77 (Fail2ban: Panel login)\n") {
		t.Errorf("stdout %q", got)
	}

	// 没有任何记录拦截该地址：如实说明，不算失败。
	answer = `{"address":"203.0.113.77","removed":0,"lifted":[]}`
	out.Reset()
	if code := Main([]string{"firewall", "unblock", "203.0.113.77"}, env); code != 0 || !strings.Contains(out.String(), "203.0.113.77 is not blocked") {
		t.Errorf("not blocked: %d %q", code, out.String())
	}

	out.Reset()
	if code := Main([]string{"firewall", "unblock", "203.0.113.77", "--json"}, env); code != 0 || !strings.Contains(out.String(), `"removed": 0`) {
		t.Errorf("--json: %d %q", code, out.String())
	}

	answer = `{"error":"\"example.com\" is not an IP address."}`
	errOut.Reset()
	if code := Main([]string{"firewall", "unblock", "example.com"}, env); code == 0 || !strings.Contains(errOut.String(), "is not an IP address") {
		t.Errorf("not an address: %d %q", code, errOut.String())
	}

	if code := Main([]string{"firewall", "unblock"}, env); code == 0 {
		t.Error("ran without an address")
	}
	env.Geteuid = func() int { return 1000 }
	errOut.Reset()
	if code := Main([]string{"firewall", "unblock", "203.0.113.77"}, env); code == 0 || !strings.Contains(errOut.String(), "sudo cpx firewall unblock") {
		t.Errorf("ran without root: %d %q", code, errOut.String())
	}
}

func TestFirewallCountriesOff(t *testing.T) {
	dir := t.TempDir()
	cfg := filepath.Join(dir, "panel.json")
	os.WriteFile(cfg, []byte(`{"php":"8.5"}`), 0o644)
	var out, errOut bytes.Buffer
	var ran []string
	answer := `{"lifted":["CN","RU"],"names":["China","Russia"]}`
	env := &Env{
		Stdout: &out, Stderr: &errOut, Stdin: strings.NewReader(""),
		Getenv: func(k string) string {
			return map[string]string{"CPX_CONFIG": filepath.Join(dir, "c.json"), "LANG": "en_US.UTF-8"}[k]
		},
		Geteuid:  func() int { return 0 },
		Hostname: func() (string, error) { return "srv1", nil },
		ReadFile: func(p string) ([]byte, error) {
			if p == panelConfig {
				return os.ReadFile(cfg)
			}
			return os.ReadFile(p)
		},
		Command: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			ran = append([]string{name}, args...)
			return []byte(answer + "\n"), nil
		},
	}
	if code := Main([]string{"firewall", "countries", "off"}, env); code != 0 {
		t.Fatalf("firewall countries off: %d %s", code, errOut.String())
	}
	if got := strings.Join(ran, " "); got != "runuser -u cpx -- env -C /opt/cpx/current/panel php8.5 artisan cpx:countries-off --json" {
		t.Errorf("ran %q", got)
	}
	if got := out.String(); !strings.Contains(got, "Country blocks lifted (2): China, Russia") {
		t.Errorf("stdout %q", got)
	}

	// 没有任何国家被封锁：如实说明，不算失败。
	answer = `{"lifted":[],"names":[]}`
	out.Reset()
	if code := Main([]string{"firewall", "countries", "off"}, env); code != 0 || !strings.Contains(out.String(), "No country is blocked.") {
		t.Errorf("nothing blocked: %d %q", code, out.String())
	}

	out.Reset()
	if code := Main([]string{"firewall", "countries", "off", "--json"}, env); code != 0 || !strings.Contains(out.String(), `"lifted": []`) {
		t.Errorf("--json: %d %q", code, out.String())
	}

	answer = `{"error":"The server agent cannot be reached."}`
	errOut.Reset()
	if code := Main([]string{"firewall", "countries", "off"}, env); code == 0 || !strings.Contains(errOut.String(), "The server agent cannot be reached") {
		t.Errorf("agent away: %d %q", code, errOut.String())
	}

	if code := Main([]string{"firewall", "countries", "off", "RU"}, env); code == 0 {
		t.Error("ran with an argument it does not take")
	}
	env.Geteuid = func() int { return 1000 }
	errOut.Reset()
	if code := Main([]string{"firewall", "countries", "off"}, env); code == 0 || !strings.Contains(errOut.String(), "sudo cpx firewall countries off") {
		t.Errorf("ran without root: %d %q", code, errOut.String())
	}
}
