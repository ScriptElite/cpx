// Package tuning 保存面板“服务”页面修改的服务器级服务设置
// （Nginx 和 Apache 的限制、数据库服务器的连接与缓冲区、
// Postfix 的邮件大小、PowerDNS 的缓存、查询日志和区域传送）。
// 它们保存在同一个文件中，以便写入这些服务配置的各个包
// （site、mail、dns、component、service）保持一致。
//
//	/etc/cpx/services.json                 设置
//	/etc/nginx/conf.d/cpx-tuning.conf      Nginx 的 http 级限制
//	/etc/apache2/conf-available/cpx.conf   Apache 的服务器级设置
package tuning

import (
	"bytes"
	"encoding/json"
	"fmt"
	"net/netip"
	"os"
	"regexp"
	"strconv"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

const (
	// File 保存设置。
	File = "/etc/cpx/services.json"
	// NginxConf 保存每个站点都会继承的 http 级 Nginx 设置。
	NginxConf = "/etc/nginx/conf.d/cpx-tuning.conf"
	// ApacheConf 保存 Cpx 的服务器级 Apache 设置。Apache 会
	// （通过 conf-enabled）在模块自身的文件之后读取它，因此其中的
	// MPM 限制会覆盖 mpm_event.conf。
	ApacheConf = "/etc/apache2/conf-available/cpx.conf"
)

// Settings 是面板可修改的服务设置。
type Settings struct {
	Nginx    Nginx    `json:"nginx"`
	Database Database `json:"database"`
	Postfix  Postfix  `json:"postfix"`
	Apache   Apache   `json:"apache"`
	PowerDNS PowerDNS `json:"powerdns"`
}

// Nginx 设置。
type Nginx struct {
	// WorkerProcesses 为 "auto"（每个 CPU 核心一个）或数字。
	WorkerProcesses   string `json:"worker_processes"`
	WorkerConnections int    `json:"worker_connections"`
	// ClientMaxBodyMB 是请求体（上传）的最大值；若某站点的
	// PHP post_max_size 更大，它会使用自己的限制。
	ClientMaxBodyMB  int `json:"client_max_body_mb"`
	KeepaliveTimeout int `json:"keepalive_timeout"`
	// WorkerRlimitNofile 是单个 worker 可打开的文件数（含连接）；
	// 0 表示保留服务启动时的限制。
	WorkerRlimitNofile int `json:"worker_rlimit_nofile"`
}

// 客户使用的 MySQL 或 MariaDB 服务器的设置。MaxAllowedPacketMB 之后的
// 字段由面板的优化建议设置；0（以及 false）表示保留服务器自身的默认值。
type Database struct {
	MaxConnections     int `json:"max_connections"`
	BufferPoolMB       int `json:"innodb_buffer_pool_mb"`
	MaxAllowedPacketMB int `json:"max_allowed_packet_mb"`
	// TmpTableMB 同时用于 tmp_table_size 和 max_heap_table_size：
	// 内部临时表在不超过两者中较小值时保留在内存中。
	TmpTableMB     int `json:"tmp_table_mb"`
	TableOpenCache int `json:"table_open_cache"`
	// IOCapacity 对应 innodb_io_capacity；innodb_io_capacity_max
	// 会被设为其两倍。
	IOCapacity int `json:"innodb_io_capacity"`
	// SlowLog 会把慢于 LongQueryTime 秒的查询写入 SlowLogFile。
	SlowLog       bool `json:"slow_query_log"`
	LongQueryTime int  `json:"long_query_time"`
}

// SlowLogFile 是数据库服务器写入慢查询的位置；Ubuntu 的 MySQL 和
// MariaDB 软件包会在 /var/log/mysql 中轮转日志。
const SlowLogFile = "/var/log/mysql/mysql-slow.log"

// Postfix 设置。
type Postfix struct {
	MessageSizeMB int `json:"message_size_mb"`
}

// Apache 设置。Apache 运行在 Nginx 之后，Nginx 为每个转交的请求新建
// 连接，并最多等待应答 300 秒，因此没有 keep-alive 可调，更长的
// 超时也无济于事。
type Apache struct {
	// MaxRequestWorkers 是 Apache 同时处理的请求数。
	MaxRequestWorkers int `json:"max_request_workers"`
	// Timeout 是 Apache 等待慢请求的时长，单位为秒。
	Timeout int `json:"timeout"`
}

// PowerDNS 设置。
type PowerDNS struct {
	// CacheTTL 是应答在报文缓存中保留的时长，单位为秒；
	// 0 表示关闭缓存。
	CacheTTL int `json:"cache_ttl"`
	// NegativeTTL 是 "no such name" 应答的缓存时长。
	NegativeTTL int `json:"negquery_cache_ttl"`
	// LogQueries 把每次查询写入服务的日志。
	LogQueries bool `json:"log_queries"`
	// AXFRAllow 是允许传送区域的地址和网络（辅助名称服务器）；
	// 为空则拒绝所有传送。其中的地址还会在区域变更时收到通知（NOTIFY）。
	AXFRAllow []string `json:"axfr_allow"`
	// Catalog 是向辅助服务器列出所有区域的目录区域，在添加第一个
	// 辅助服务器时命名一次。
	Catalog string `json:"catalog,omitempty"`
}

// MaxAXFR 是允许传送区域的地址数量上限。
const MaxAXFR = 32

// ParseAXFRAllow 检查允许传送区域的地址，并以统一方式写出：
// 地址或 CIDR 形式的网络，每个只出现一次。
func ParseAXFRAllow(list []string) ([]string, error) {
	out := []string{}
	seen := map[string]bool{}
	for _, v := range list {
		v = strings.TrimSpace(v)
		if v == "" {
			continue
		}
		var norm string
		if strings.Contains(v, "/") {
			p, err := netip.ParsePrefix(v)
			if err != nil {
				return nil, fmt.Errorf("%q is not an IP address or network", v)
			}
			p = p.Masked()
			norm = p.String()
			if p.IsSingleIP() {
				norm = p.Addr().Unmap().String()
			}
		} else {
			a, err := netip.ParseAddr(v)
			if err != nil || a.Zone() != "" {
				return nil, fmt.Errorf("%q is not an IP address or network", v)
			}
			norm = a.Unmap().String()
		}
		if !seen[norm] {
			seen[norm] = true
			out = append(out, norm)
		}
	}
	if len(out) > MaxAXFR {
		return nil, fmt.Errorf("at most %d addresses may transfer zones", MaxAXFR)
	}
	return out, nil
}

// NotifyAddresses 是 p.AXFRAllow 中的单个地址：PowerDNS 会把每次变更
// 通知它们。网络无法接收通知；其中的服务器会在区域 SOA 刷新时间到时
// 看到变更。
func NotifyAddresses(p PowerDNS) []string {
	out := []string{}
	for _, a := range p.AXFRAllow {
		if !strings.Contains(a, "/") {
			out = append(out, a)
		}
	}
	return out
}

// Defaults 是尚未做任何修改时的设置：Nginx、Apache、PowerDNS 和数据库
// 服务器保留软件包的默认值，上传上限为 64 MB，邮件上限为 50 MB，
// 且不传送任何区域。
func Defaults() Settings {
	return Settings{
		Nginx:    Nginx{WorkerProcesses: "auto", WorkerConnections: 768, ClientMaxBodyMB: 64, KeepaliveTimeout: 65},
		Database: Database{MaxConnections: 151, BufferPoolMB: 128, MaxAllowedPacketMB: 64},
		Postfix:  Postfix{MessageSizeMB: 50},
		Apache:   Apache{MaxRequestWorkers: 150, Timeout: 300},
		PowerDNS: PowerDNS{CacheTTL: 20, NegativeTTL: 60, AXFRAllow: []string{}},
	}
}

// Load 读取设置；缺失的项使用默认值。
func Load(h host.Host) Settings {
	s := Defaults()
	if data, err := os.ReadFile(h.Path(File)); err == nil {
		_ = json.Unmarshal(data, &s)
	}
	d := Defaults()
	if s.Nginx.WorkerProcesses == "" {
		s.Nginx.WorkerProcesses = d.Nginx.WorkerProcesses
	}
	if s.Nginx.WorkerConnections <= 0 {
		s.Nginx.WorkerConnections = d.Nginx.WorkerConnections
	}
	if s.Nginx.ClientMaxBodyMB <= 0 {
		s.Nginx.ClientMaxBodyMB = d.Nginx.ClientMaxBodyMB
	}
	if s.Nginx.KeepaliveTimeout <= 0 {
		s.Nginx.KeepaliveTimeout = d.Nginx.KeepaliveTimeout
	}
	if s.Database.MaxConnections <= 0 {
		s.Database = d.Database
	}
	if s.Postfix.MessageSizeMB <= 0 {
		s.Postfix = d.Postfix
	}
	if s.Apache.MaxRequestWorkers <= 0 || s.Apache.Timeout <= 0 {
		s.Apache = d.Apache
	}
	if s.PowerDNS.CacheTTL < 0 || s.PowerDNS.NegativeTTL < 0 {
		s.PowerDNS = d.PowerDNS
	}
	if s.PowerDNS.AXFRAllow == nil {
		s.PowerDNS.AXFRAllow = []string{}
	}
	return s
}

// Save 在一个事务中写入设置。
func Save(t *txn.Tx, s Settings) error {
	if err := t.RootDir("/etc/cpx", 0o755, 0, 0); err != nil {
		return err
	}
	data, _ := json.MarshalIndent(s, "", "  ")
	return t.WriteOwned(File, append(data, '\n'), 0o644, 0, 0)
}

// WriteNginx 写入 http 级 Nginx 设置。
func WriteNginx(t *txn.Tx, n Nginx) error {
	if err := t.RootDir("/etc/nginx/conf.d", 0o755, 0, 0); err != nil {
		return err
	}
	return t.WriteFile(NginxConf, NginxContent(n))
}

// NginxContent 是 n 对应的 http 级配置。
func NginxContent(n Nginx) []byte {
	return fmt.Appendf(nil, `# %s. Change these on the panel's Services page.
# Every site inherits them; a site whose PHP accepts larger uploads sets
# its own client_max_body_size.
client_max_body_size %dm;
`, txn.Marker, n.ClientMaxBodyMB)
}

// apacheThreads 是每个 Apache 进程的线程数（mpm_event 的默认值），
// 显式写出以确保下面的 ServerLimit 始终正确。
const apacheThreads = 25

// ApacheServerLimit 是 Apache 进程数的上限：为 MaxRequestWorkers
// 留出两倍空间，因为正在完成平滑重载的进程会占用槽位，且绝不低于
// Apache 默认的 16。
func ApacheServerLimit(a Apache) int {
	return max(16, 2*((a.MaxRequestWorkers+apacheThreads-1)/apacheThreads))
}

// ApacheContent 是 a 对应的 Cpx 服务器级 Apache 配置。
func ApacheContent(a Apache) []byte {
	return fmt.Appendf(nil, `# %s. Manual changes are overwritten.
ServerName localhost
ServerTokens Prod
ServerSignature Off
TraceEnable Off

# Change these on the panel's Services page.
Timeout %d
<IfModule mpm_event_module>
    ThreadsPerChild %d
    ServerLimit %d
    MaxRequestWorkers %d
</IfModule>
`, txn.Marker, a.Timeout, apacheThreads, ApacheServerLimit(a), a.MaxRequestWorkers)
}

// PowerDNSLines 是 Cpx 的 PowerDNS 配置中由 p 决定的那些行，
// 按文件顺序以 [名称, 值] 给出。
func PowerDNSLines(p PowerDNS) [][2]string {
	disable, allow, primary := "yes", "", "no"
	if len(p.AXFRAllow) > 0 {
		disable, allow, primary = "no", strings.Join(p.AXFRAllow, ","), "yes"
	}
	logQueries, level := "no", "4"
	if p.LogQueries {
		// PowerDNS 在 notice 级别记录查询，比其默认级别高一级。
		logQueries, level = "yes", "5"
	}
	return [][2]string{
		{"disable-axfr", disable},
		{"allow-axfr-ips", allow},
		// 类型为 Primary 的区域会向这些地址及其 NS 主机发送 NOTIFY。
		{"primary", primary},
		{"also-notify", strings.Join(NotifyAddresses(p), ",")},
		{"cache-ttl", strconv.Itoa(p.CacheTTL)},
		{"negquery-cache-ttl", strconv.Itoa(p.NegativeTTL)},
		{"log-dns-queries", logQueries},
		{"loglevel", level},
	}
}

// legacyAXFR 是较早写入的配置在 disable-axfr 上方留下的注释。
var legacyAXFR = []byte("# No secondary servers in this version: refuse zone transfers.\n")

// SetPowerDNS 把 p 的行写入 PowerDNS 配置，替换已有的行，
// 并把其余行追加到末尾。
func SetPowerDNS(conf []byte, p PowerDNS) []byte {
	conf = bytes.Replace(conf, legacyAXFR, []byte("# Secondary name servers are set on the panel's Server DNS settings page;\n# caching and query logging on its Services page.\n"), 1)
	for _, l := range PowerDNSLines(p) {
		line := []byte(l[0] + "=" + l[1])
		re := regexp.MustCompile(`(?m)^[ \t]*` + regexp.QuoteMeta(l[0]) + `[ \t]*=.*$`)
		if re.Match(conf) {
			conf = re.ReplaceAllLiteral(conf, line)
			continue
		}
		if len(conf) > 0 && !bytes.HasSuffix(conf, []byte("\n")) {
			conf = append(conf, '\n')
		}
		conf = append(append(conf, line...), '\n')
	}
	return conf
}
