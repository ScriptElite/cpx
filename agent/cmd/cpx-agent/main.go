// cpx-agent 命令是 Cpx 的特权部分。
//
// 它由 systemd 以 root 身份运行，代表面板执行服务器操作（Web 服务器、
// PHP-FPM、DNS、邮件、证书、系统用户）。
// 面板从不以 root 身份运行；它通过本地 Unix 套接字，使用 JSON-RPC 2.0
// 与该代理通信。
package main

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"os"
	"os/signal"
	"os/user"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/backup"
	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/component"
	"github.com/ScriptElite/cpx/agent/internal/cron"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/dns"
	"github.com/ScriptElite/cpx/agent/internal/edge"
	"github.com/ScriptElite/cpx/agent/internal/files"
	"github.com/ScriptElite/cpx/agent/internal/firewall"
	"github.com/ScriptElite/cpx/agent/internal/ftp"
	"github.com/ScriptElite/cpx/agent/internal/geoblock"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/logrotate"
	"github.com/ScriptElite/cpx/agent/internal/mail"
	"github.com/ScriptElite/cpx/agent/internal/monitor"
	"github.com/ScriptElite/cpx/agent/internal/php"
	"github.com/ScriptElite/cpx/agent/internal/quota"
	"github.com/ScriptElite/cpx/agent/internal/rpc"
	"github.com/ScriptElite/cpx/agent/internal/security"
	"github.com/ScriptElite/cpx/agent/internal/service"
	"github.com/ScriptElite/cpx/agent/internal/site"
	"github.com/ScriptElite/cpx/agent/internal/stats"
	"github.com/ScriptElite/cpx/agent/internal/system"
	"github.com/ScriptElite/cpx/agent/internal/terminal"
	"github.com/ScriptElite/cpx/agent/internal/update"
	"github.com/ScriptElite/cpx/agent/internal/version"
	"github.com/ScriptElite/cpx/agent/internal/visits"
)

const defaultSocket = "/run/cpx-agent/agent.sock"

func main() {
	socket := flag.String("socket", defaultSocket, "path of the Unix socket to listen on")
	showVersion := flag.Bool("version", false, "print version and exit")
	dryRun := flag.Bool("dry-run", false, "simulate server changes: keep files under -root and only log commands")
	root := flag.String("root", "", "with -dry-run, the directory that stands in for / (default: a new temporary directory)")
	webUser := flag.String("web-user", "www-data", "account the web server runs as")
	acmeDir := flag.String("acme-directory", cert.LetsEncrypt, "ACME directory URL certificates are requested from")
	acmeCA := flag.String("acme-ca", "", "PEM file with extra root certificates to trust for the ACME server (for test servers such as Pebble)")
	socketGroup := flag.String("socket-group", "", "group that may connect to the socket (the panel's account, cpx, on installed servers)")
	updateRun := flag.String("update-run", "", "perform a started update or rollback (the agent starts this itself)")
	flag.Usage = func() {
		fmt.Fprintf(flag.CommandLine.Output(), "Usage:\n  cpx-agent [flags]                  run the agent\n  cpx-agent [-socket S] call METHOD [JSON]   call a method of the running agent\n  cpx-agent cron-exec [--manual] DOMAIN ID   run a site's scheduled task (cron starts it)\n\nFlags:\n")
		flag.PrintDefaults()
	}
	flag.Parse()

	if *showVersion {
		fmt.Println(version.Version)
		return
	}
	if flag.Arg(0) == "files-helper" {
		// 由代理自身以站点用户的身份启动（files 包）。
		os.Exit(files.Serve(os.Stdin, os.Stdout))
	}
	if flag.Arg(0) == "cron-exec" {
		// 由 cron 启动，或由代理为手动运行而启动，以站点用户的
		// 身份运行（cron 包）。
		os.Exit(cron.Exec(flag.Args()[1:]))
	}
	if flag.Arg(0) == "call" {
		os.Exit(call(*socket, flag.Args()[1:]))
	}

	log := slog.New(slog.NewJSONHandler(os.Stderr, nil))
	if *updateRun != "" {
		os.Exit(runUpdate(*socket, *updateRun, log))
	}
	h, err := newHost(*dryRun, *root, log)
	if err != nil {
		log.Error("agent stopped", "err", err)
		os.Exit(2)
	}
	svc := services{sites: site.NewManager(h, *webUser), dns: dns.NewManager(h), dryRun: *dryRun}
	var issuer cert.Issuer = &cert.Simulated{}
	if *dryRun {
		svc.dns = dns.NewSimulatedManager(h, dns.NewMemory())
	} else {
		client, err := acmeHTTPClient(*acmeCA)
		if err != nil {
			log.Error("agent stopped", "err", err)
			os.Exit(2)
		}
		issuer = &cert.ACME{H: h, DirectoryURL: *acmeDir, HTTPClient: client}
	}
	svc.certs = cert.NewManager(h, svc.dns, issuer)
	svc.mail = mail.NewManager(h, *webUser)
	svc.mail.Addresses = ownAddresses
	svc.certs.AddConsumer(svc.mail)
	svc.laravel = laravel.NewManager(h)
	if *dryRun {
		svc.monitor = monitor.NewDemo(h, svc.sites, log)
	} else {
		svc.monitor = monitor.New(h, svc.sites, log)
	}
	svc.sites.MaxChildren = svc.monitor.PHPWorkers
	if *dryRun {
		svc.databases = database.NewSimulated(h)
	} else {
		svc.databases = database.NewManager(h)
	}
	svc.monitor.DatabaseSites = svc.databases.Sites
	svc.visits = visits.NewManager(h)
	svc.stats = stats.New()
	svc.stats.MailDomains = mailDomains(h)
	svc.statsFile = h.Path(statsState)
	if err := svc.stats.Load(svc.statsFile); err != nil {
		log.Error("loading uncollected statistics", "err", err)
	}
	if *dryRun {
		svc.stats.SetGeo(stats.DemoGeo())
	} else {
		svc.geoFile = h.Path(stats.GeoFile)
	}
	svc.monitor.Stats = svc.stats
	svc.certs.PanelChanged = svc.databases.PanelCertificateChanged
	svc.php = php.NewManager(h)
	svc.components = component.NewManager(h, svc.sites, svc.databases, svc.laravel)
	svc.components.PHP = svc.php
	svc.services = service.NewManager(h)
	svc.services.Usage = func() map[string]service.Usage {
		out := map[string]service.Usage{}
		for _, u := range svc.monitor.Snapshot(monitor.SnapshotSpec{Window: 10}).Services {
			out[strings.TrimSuffix(u.Unit, ".service")] = service.Usage{CPU: u.CPU, Memory: u.Memory}
		}
		return out
	}
	if !*dryRun {
		svc.services.SelfRestart = func(ctx context.Context) error {
			// 在 systemd 重启代理之前先发出应答。
			_, err := h.Run(ctx, host.Command{Name: "systemd-run", Args: []string{"--on-active=2", "--collect", "--unit=cpx-agent-restart-" + strconv.FormatInt(time.Now().Unix(), 10), "systemctl", "restart", "cpx-agent.service"}})
			return err
		}
	}
	if !*dryRun {
		svc.components.Addresses = ownAddressStrings
	}
	svc.backups = backup.NewManager(h, svc.databases, svc.laravel)
	svc.backups.InstallCert = func(ctx context.Context, spec cert.InstallSpec) error {
		_, err := svc.certs.Install(ctx, spec)
		return err
	}
	svc.backups.Sites = svc.sites
	svc.backups.StopRedis = svc.components.StopRedisForRename
	exe, err := os.Executable()
	if err != nil {
		log.Error("agent stopped", "err", err)
		os.Exit(2)
	}
	svc.files = files.NewManager(h, exe)
	svc.ftp = ftp.NewManager(h)
	svc.cron = cron.NewManager(h)
	svc.cron.Demo = *dryRun
	svc.system = system.NewManager(h)
	svc.logs = logrotate.NewManager(h)
	svc.quotas = quota.NewManager(h)
	svc.terminal = terminal.NewManager(h)
	svc.terminal.Demo = *dryRun
	svc.terminal.Log = log
	svc.log = log
	svc.security = security.NewManager(h, svc.files)
	svc.security.WebUser = *webUser
	svc.laravel.Snippet = svc.security.WriteSnippet
	svc.components.SSHPorts = svc.security.ManagedSSHPorts
	svc.firewall = firewall.NewManager(h)
	if !*dryRun {
		svc.firewall.Protected = ownAddresses
	}
	svc.edge = edge.NewManager(h, svc.firewall)
	svc.firewall.Changed = func(ctx context.Context) {
		if err := svc.edge.Sync(ctx); err != nil {
			log.Error("writing blocked addresses for Nginx", "err", err)
		}
	}
	// 被封锁的国家：Nginx 在站点层面拒绝它们；在 "server" 作用域下，
	// 防火墙也会丢弃它们的新连接。
	// 服务器自身的地址始终放行。
	svc.geoblock = geoblock.NewManager(h, svc.firewall)
	svc.geoblock.Geo = svc.stats.Geo
	started := time.Now()
	svc.geoblock.Updated = func() time.Time {
		if svc.geoFile == "" {
			return started // 演练模式的表是内置的
		}
		fi, err := os.Stat(svc.geoFile)
		if err != nil {
			return time.Time{}
		}
		return fi.ModTime()
	}
	svc.geoblock.Own = func() []string {
		if *dryRun {
			own, _ := addresses(true)
			return append(own["ipv4"], own["ipv6"]...)
		}
		return ownAddressStrings()
	}
	// 更新的表会随之更新被封锁国家的地址范围。启动之后，
	// 它也会再次填充防火墙的集合：
	// 代理开始监听后不久会从磁盘读取该表。
	svc.stats.OnGeo = func() { syncCountries(context.Background(), svc) }
	svc.updates = update.NewManager(h, version.Version, runtime.GOARCH)
	svc.updates.WebPort = svc.databases.WebPort
	svc.updates.Web = func(ctx context.Context) (any, error) { return svc.databases.SetupPanelWeb(ctx) }
	svc.updates.DefaultSite = svc.sites.EnsureDefaultSite
	svc.updates.Mail = svc.mail.Refresh
	if *dryRun {
		// 本次运行留在当前进程中执行，该进程不会被重启。
		svc.updates.ApplyPanel = func(ctx context.Context) error {
			_, err := svc.updates.Setup(ctx)
			return err
		}
	} else {
		svc.updates.Spawn = spawnUpdate(h, *socket)
	}
	if err := run(*socket, *socketGroup, svc, log); err != nil {
		log.Error("agent stopped", "err", err)
		os.Exit(1)
	}
}

// acmeHTTPClient 返回用于 ACME 服务器的 HTTP 客户端，
// 在系统根证书之外额外信任 caFile 中的根证书。
func acmeHTTPClient(caFile string) (*http.Client, error) {
	client := &http.Client{Timeout: 30 * time.Second}
	if caFile == "" {
		return client, nil
	}
	pool, err := x509.SystemCertPool()
	if err != nil {
		pool = x509.NewCertPool()
	}
	data, err := os.ReadFile(caFile)
	if err != nil {
		return nil, err
	}
	if !pool.AppendCertsFromPEM(data) {
		return nil, fmt.Errorf("%s holds no PEM certificate", caFile)
	}
	tr := http.DefaultTransport.(*http.Transport).Clone()
	tr.TLSClientConfig = &tls.Config{RootCAs: pool, MinVersion: tls.VersionTLS12}
	client.Transport = tr
	return client, nil
}

// newHost 返回真实系统；在演练模式下返回模拟器。
func newHost(dryRun bool, root string, log *slog.Logger) (host.Host, error) {
	if !dryRun {
		if root != "" {
			return nil, errors.New("-root only works together with -dry-run")
		}
		return host.System{}, nil
	}
	if root == "" {
		dir, err := os.MkdirTemp("", "cpx-dry-run-")
		if err != nil {
			return nil, err
		}
		root = dir
	}
	sim, err := host.NewSimulator(root, "8.3", "8.4", "8.5")
	if err != nil {
		return nil, err
	}
	// Nginx 和这些 PHP 版本视为已安装（软件管理）。
	bins := []string{"/usr/sbin/nginx"}
	for _, v := range []string{"8.3", "8.4", "8.5"} {
		bins = append(bins, "/usr/sbin/php-fpm"+v, "/usr/bin/php"+v)
	}
	for _, bin := range bins {
		if _, err := os.Stat(sim.Path(bin)); errors.Is(err, os.ErrNotExist) {
			if err := os.MkdirAll(filepath.Dir(sim.Path(bin)), 0o755); err != nil {
				return nil, err
			}
			if err := os.WriteFile(sim.Path(bin), nil, 0o755); err != nil {
				return nil, err
			}
		}
	}
	if err := php.SeedSimulator(sim, "8.3", "8.4", "8.5"); err != nil {
		return nil, err
	}
	log.Warn("dry run: no real server changes are made", "root", root)
	return sim, nil
}

func run(socket, group string, svc services, log *slog.Logger) error {
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if err := os.MkdirAll(filepath.Dir(socket), 0o750); err != nil {
		return err
	}
	if err := os.Remove(socket); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	ln, err := net.Listen("unix", socket)
	if err != nil {
		return err
	}
	// 仅所有者与面板所属用户组可以连接。
	if err := os.Chmod(socket, 0o660); err != nil {
		ln.Close()
		return err
	}
	if group != "" {
		g, err := user.LookupGroup(group)
		if err != nil {
			ln.Close()
			return err
		}
		gid, _ := strconv.Atoi(g.Gid)
		if err := os.Chown(socket, 0, gid); err != nil {
			ln.Close()
			return err
		}
	}

	srv := rpc.NewServer(log)
	registerMethods(srv, svc)

	// IP 封锁与端口过滤在重启后恢复；监控在代理运行期间运行。
	if err := svc.firewall.Restore(ctx); err != nil {
		log.Error("restoring IP blocks", "err", err)
	}
	if err := svc.firewall.RestoreRules(ctx); err != nil {
		log.Error("restoring the port filter", "err", err)
	}
	// 被封锁国家随国家表（OnGeo）恢复；演练模式已内置该表。
	syncCountries(ctx, svc)
	// Crontab 行中包含代理路径，而更新会改变该路径。
	if err := svc.cron.Reconcile(ctx); err != nil {
		log.Error("restoring scheduled tasks", "err", err)
	}
	// 由旧版本代理配置的版本只有 PHP-FPM 的默认配置。
	if err := svc.php.SyncCLI(ctx); err != nil {
		log.Error("copying PHP defaults to the command line", "err", err)
	}
	// 轮转规则会立即重建：旧版本代理配置的站点没有这些规则。
	go svc.logs.Run(ctx, log)
	// 位于 Cloudflare 之后的访客：在 Nginx 中记录其真实地址，
	// 已过期的封锁会从 deny 行中移除。
	go svc.edge.Run(ctx, func(err error) { log.Error("writing Cloudflare and block settings for Nginx", "err", err) })
	// SSH 终端：cpx-web 将浏览器的 WebSocket 转发到该套接字，
	// 与代理自身的套接字并列。
	go func() {
		sock := filepath.Join(filepath.Dir(socket), filepath.Base(terminal.Socket))
		if err := svc.terminal.Listen(ctx, sock, database.WebUser); err != nil {
			log.Error("terminal socket stopped", "err", err)
		}
	}()
	go svc.monitor.Run(ctx)
	go svc.databases.Run(ctx)
	if svc.geoFile != "" {
		go stats.KeepGeo(ctx, svc.stats, svc.geoFile, stats.RegistryFiles, log)
	}

	log.Info("agent listening", "socket", socket, "version", version.Version)
	err = srv.Serve(ctx, ln)
	// 面板尚未收集的计数在重启后仍会保留。
	if serr := svc.stats.Save(svc.statsFile); serr != nil {
		log.Error("saving uncollected statistics", "err", serr)
	}
	return err
}

// statsState 保存代理停止期间尚未收集的统计数据。
const statsState = "/var/lib/cpx/stats/state.gob"

// mailDomains 列出服务器的邮件域名（mail 包为每个域名保留一个
// 状态文件），最多每 30 秒重新读取一次。
func mailDomains(h host.Host) func() map[string]bool {
	var (
		mu   sync.Mutex
		at   time.Time
		last map[string]bool
	)
	return func() map[string]bool {
		mu.Lock()
		defer mu.Unlock()
		if last != nil && time.Since(at) < 30*time.Second {
			return last
		}
		last, at = map[string]bool{}, time.Now()
		files, _ := filepath.Glob(h.Path("/etc/cpx/mail/domains/*.json"))
		for _, f := range files {
			last[strings.TrimSuffix(filepath.Base(f), ".json")] = true
		}
		return last
	}
}

// ownAddressStrings 是服务器地址的文本形式，供 Fail2ban 使用。
func ownAddressStrings() []string {
	var out []string
	for _, a := range ownAddresses() {
		if !a.IsLoopback() && !a.IsLinkLocalUnicast() {
			out = append(out, a.String())
		}
	}
	return out
}

// ownAddresses 是本服务器的所有地址，这些地址绝不能被封禁。
func ownAddresses() []netip.Addr {
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		return nil
	}
	var out []netip.Addr
	for _, a := range addrs {
		if n, ok := a.(*net.IPNet); ok {
			if ip, ok := netip.AddrFromSlice(n.IP); ok {
				out = append(out, ip.Unmap())
			}
		}
	}
	return out
}
