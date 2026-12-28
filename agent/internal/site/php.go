package site

import (
	"fmt"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// PHPSpec 保存站点自己的 PHP 设置（面板中的“PHP 与 Web 服务器”页面）。
// 零值表示服务器的默认设置：站点 PHP 版本的 php.ini，以及按需（ondemand）
// 模式、DefaultMaxChildren 个工作进程的进程池。
type PHPSpec struct {
	// Values 是站点代码仍可通过 ini_set 修改的 php.ini 设置
	//（php_value）。
	Values map[string]string `json:"values,omitempty"`
	// AdminValues 是代码无法修改的 php.ini 设置（php_admin_value），
	// 例如主机套餐的内存上限。
	AdminValues map[string]string `json:"admin_values,omitempty"`
	// DisableFunctions 会为该站点禁用，并叠加在 php.ini 的
	// disable_functions 之上（PHP-FPM 只会向该列表追加）。
	DisableFunctions []string `json:"disable_functions,omitempty"`

	// PM 是进程管理器："ondemand"（默认：有请求时启动工作进程，空闲时
	// 停止）、"dynamic" 或 "static"。
	PM          string `json:"pm,omitempty"`
	MaxChildren int    `json:"max_children,omitempty"`
	// MaxRequests 让工作进程在处理这么多请求后重启（0：500）。
	MaxRequests int `json:"max_requests,omitempty"`
	// RequestTimeout 以秒为单位结束运行过久的请求（0：除 PHP 的
	// max_execution_time 外无额外限制）。
	RequestTimeout int `json:"request_timeout,omitempty"`
	// BodyMB 设置后，允许 Nginx 为该站点接受这么大的请求体
	//（对应其 post_max_size）；其他站点使用服务器的限制。
	BodyMB int `json:"body_mb,omitempty"`
}

// 进程管理器。
const (
	PMOndemand = "ondemand"
	PMDynamic  = "dynamic"
	PMStatic   = "static"
)

// reservedINI 是 Cpx 为每个池设置、用于隔离站点的配置；
// 站点无法修改它们。
var reservedINI = map[string]bool{
	"open_basedir": true, "upload_tmp_dir": true, "sys_temp_dir": true, "session.save_path": true,
	"error_log": true, "log_errors": true, "disable_functions": true, "disable_classes": true,
	"extension": true, "zend_extension": true, "extension_dir": true, "doc_root": true, "user_dir": true,
}

var (
	iniKeyRe   = regexp.MustCompile(`^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$`)
	iniValueRe = regexp.MustCompile(`^[A-Za-z0-9_.,:/ +*@~=%-]*$`)
	funcRe     = regexp.MustCompile(`^[a-z_][a-z0-9_]*$`)
)

const maxPHPValues = 50

func (p *PHPSpec) validate() error {
	if p == nil {
		return nil
	}
	if len(p.Values)+len(p.AdminValues) > maxPHPValues {
		return invalid("at most %d PHP settings are allowed", maxPHPValues)
	}
	for _, values := range []map[string]string{p.Values, p.AdminValues} {
		for k, v := range values {
			if len(k) > 64 || !iniKeyRe.MatchString(k) {
				return invalid("PHP setting %q is not a valid php.ini name", k)
			}
			if reservedINI[k] {
				return invalid("PHP setting %s is set by Cpx and cannot be changed", k)
			}
			if len(v) > 200 || !iniValueRe.MatchString(v) {
				return invalid("value of %s may contain letters, digits, spaces and . , : / + * @ ~ = %% _ - only", k)
			}
		}
	}
	for k := range p.Values {
		if _, ok := p.AdminValues[k]; ok {
			return invalid("PHP setting %s is given twice", k)
		}
	}
	if len(p.DisableFunctions) > 100 {
		return invalid("at most 100 disabled functions are allowed")
	}
	for _, f := range p.DisableFunctions {
		if len(f) > 64 || !funcRe.MatchString(f) {
			return invalid("%q is not a PHP function name", f)
		}
	}
	switch p.PM {
	case "", PMOndemand, PMDynamic, PMStatic:
	default:
		return invalid("pm must be ondemand, dynamic or static")
	}
	switch {
	case p.MaxChildren < 0 || p.MaxChildren > 1000:
		return invalid("max_children must be between 1 and 1000")
	case p.MaxRequests < 0 || p.MaxRequests > 1000000:
		return invalid("max_requests must be between 0 and 1000000")
	case p.RequestTimeout < 0 || p.RequestTimeout > 86400:
		return invalid("request_timeout must be between 0 and 86400 seconds")
	case p.BodyMB < 0 || p.BodyMB > 102400:
		return invalid("body_mb must be between 0 and 102400")
	}
	return nil
}

// pool 是 PHP-FPM 池模板所需的站点 PHP 设置。
type pool struct {
	PM             string
	Base           int // 无临时限制时的 max_children
	StartServers   int
	MinSpare       int
	MaxSpare       int
	MaxRequests    int
	RequestTimeout int
	Values         []iniLine
	AdminValues    []iniLine
	Disable        string
	BodyMB         int
}

type iniLine struct{ Key, Value string }

func sortedINI(m map[string]string) []iniLine {
	out := make([]iniLine, 0, len(m))
	for k, v := range m {
		out = append(out, iniLine{k, v})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Key < out[j].Key })
	return out
}

// poolData 填充模板中的池部分。limit 是临时的
// 工作进程上限（0：无）。
func poolData(d *tmplData, p *PHPSpec, limit int) {
	if p == nil {
		p = &PHPSpec{}
	}
	pl := pool{PM: p.PM, Base: p.MaxChildren, MaxRequests: p.MaxRequests, RequestTimeout: p.RequestTimeout, BodyMB: p.BodyMB}
	if pl.PM == "" {
		pl.PM = PMOndemand
	}
	if pl.Base == 0 {
		pl.Base = DefaultMaxChildren
	}
	if pl.MaxRequests == 0 {
		pl.MaxRequests = 500
	}
	d.MaxChildren = pl.Base
	if limit > 0 {
		d.MaxChildren = limit
	}
	pl.StartServers, pl.MinSpare, pl.MaxSpare = spares(d.MaxChildren)
	pl.Values = sortedINI(p.Values)
	pl.AdminValues = sortedINI(p.AdminValues)
	pl.Disable = strings.Join(p.DisableFunctions, ",")
	d.Pool = pl
}

// spares 是在最多 n 个工作进程时，动态进程管理器的启动、
// 最小和最大空闲工作进程数。
func spares(n int) (start, lo, hi int) {
	lo = max(1, n/4)
	hi = max(lo, n/2)
	return lo, lo, hi
}

var (
	baseRe     = regexp.MustCompile(`(?m)^; cpx-max-children = (\d+)$`)
	pmRe       = regexp.MustCompile(`(?m)^pm = (\w+)$`)
	startRe    = regexp.MustCompile(`(?m)^pm\.start_servers = \d+$`)
	minSpareRe = regexp.MustCompile(`(?m)^pm\.min_spare_servers = \d+$`)
	maxSpareRe = regexp.MustCompile(`(?m)^pm\.max_spare_servers = \d+$`)
)

// setWorkers 把池的工作进程数改写为 n；n = 0 时
// 恢复站点自己的数值。
func setWorkers(conf []byte, n int) ([]byte, error) {
	if !maxChildrenRe.Match(conf) {
		return nil, fmt.Errorf("no pm.max_children line")
	}
	if n == 0 {
		n = DefaultMaxChildren
		if m := baseRe.FindSubmatch(conf); m != nil {
			n, _ = strconv.Atoi(string(m[1]))
		}
	}
	conf = maxChildrenRe.ReplaceAll(conf, fmt.Appendf(nil, "pm.max_children = %d", n))
	if m := pmRe.FindSubmatch(conf); m != nil && string(m[1]) == PMDynamic {
		start, lo, hi := spares(n)
		conf = startRe.ReplaceAll(conf, fmt.Appendf(nil, "pm.start_servers = %d", start))
		conf = minSpareRe.ReplaceAll(conf, fmt.Appendf(nil, "pm.min_spare_servers = %d", lo))
		conf = maxSpareRe.ReplaceAll(conf, fmt.Appendf(nil, "pm.max_spare_servers = %d", hi))
	}
	return conf, nil
}
