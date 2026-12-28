package security

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/component"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// 站点的 WAF 模式。
const (
	ModeServer = ""       // 跟随服务器模式（软件管理 / 安全 > WAF）
	ModeOff    = "off"    // ModSecurity 不检查该站点
	ModeDetect = "detect" // 记录攻击，但不拒绝任何请求
	ModeBlock  = "block"  // 以 403 拒绝攻击
)

// MaxExclusions 是一个站点可拥有的规则排除数量上限。
const MaxExclusions = 100

// WAFSpec 是站点完整的 WAF 设置。
type WAFSpec struct {
	Domain     string      `json:"domain"`
	Mode       string      `json:"mode"`
	Exclusions []Exclusion `json:"exclusions"`
}

// Exclusion 为站点关闭某条规则，可全局或仅在某个路径下。
type Exclusion struct {
	RuleID int    `json:"rule_id"`
	Path   string `json:"path"`
}

// WAFResult 表示服务器是否发生变更。
type WAFResult struct {
	Domain  string `json:"domain"`
	Changed bool   `json:"changed"`
}

var pathRe = regexp.MustCompile(`^/[A-Za-z0-9._~/%@+-]{0,200}$`)

func validPath(p string) bool {
	return pathRe.MatchString(p) && !strings.Contains(p, "/../") && !strings.HasSuffix(p, "/..") && !strings.Contains(p, "//")
}

func (s WAFSpec) validate() error {
	switch s.Mode {
	case ModeServer, ModeOff, ModeDetect, ModeBlock:
	default:
		return invalid("mode must be empty, off, detect or block")
	}
	if len(s.Exclusions) > MaxExclusions {
		return invalid("a site may have at most %d rule exclusions", MaxExclusions)
	}
	for _, e := range s.Exclusions {
		if e.RuleID < 1 || e.RuleID > 99999999 {
			return invalid("rule id %d is not valid", e.RuleID)
		}
		if e.Path != "" && !validPath(e.Path) {
			return invalid("path %q is not valid; it starts with / and holds letters, digits and ._~/%%@+-", e.Path)
		}
	}
	return nil
}

// ApplyWAF 写入站点的 WAF 设置。跟随服务器设置且没有
// 任何排除项的站点不产生文件。
func (m *Manager) ApplyWAF(ctx context.Context, spec WAFSpec) (WAFResult, error) {
	if err := spec.validate(); err != nil {
		return WAFResult{}, err
	}
	if err := m.checkSite(spec.Domain); err != nil {
		return WAFResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	conf, rules := renderWAF(spec)
	if conf != nil && !m.wafInstalled() {
		return WAFResult{}, ErrWAFNotInstalled
	}
	changed, err := m.writeSnippets(ctx, spec.Domain, []snippet{{Name: "waf.conf", Data: conf}, {Name: "waf.rules", Data: rules}}, nil)
	return WAFResult{Domain: spec.Domain, Changed: changed}, err
}

var modeNames = map[string]string{ModeOff: "Off", ModeDetect: "Monitor only", ModeBlock: "Block", ModeServer: "server setting"}

func renderWAF(s WAFSpec) (conf, rules []byte) {
	if s.Mode == ModeOff {
		return []byte(header("WAF of "+s.Domain+": Off") + "modsecurity off;\n"), nil
	}
	if s.Mode == ModeServer && len(s.Exclusions) == 0 {
		return nil, nil
	}
	dir := site.ExtraDir(s.Domain)
	conf = []byte(header("WAF of "+s.Domain+": "+modeNames[s.Mode]) + "modsecurity on;\nmodsecurity_rules_file " + dir + "/waf.rules;\n")
	var b strings.Builder
	b.WriteString(header("ModSecurity rules of " + s.Domain + ", merged with the server's."))
	switch s.Mode {
	case ModeDetect:
		b.WriteString("SecRuleEngine DetectionOnly\n")
	case ModeBlock:
		b.WriteString("SecRuleEngine On\n")
	}
	ex := append([]Exclusion{}, s.Exclusions...)
	sort.SliceStable(ex, func(i, j int) bool {
		if ex[i].RuleID != ex[j].RuleID {
			return ex[i].RuleID < ex[j].RuleID
		}
		return ex[i].Path < ex[j].Path
	})
	// Phase 1 在核心规则集的请求规则之前运行，因此被排除的
	// 规则不会看到该请求。
	for i, e := range ex {
		id := 10001 + i
		if e.Path == "" {
			fmt.Fprintf(&b, "SecAction \"id:%d,phase:1,pass,nolog,ctl:ruleRemoveById=%d\"\n", id, e.RuleID)
		} else {
			fmt.Fprintf(&b, "SecRule REQUEST_FILENAME \"@beginsWith %s\" \"id:%d,phase:1,pass,nolog,ctl:ruleRemoveById=%d\"\n", e.Path, id, e.RuleID)
		}
	}
	return conf, []byte(b.String())
}

// --- 被拦截请求的日志 ---------------------------------------------------

// EventsSpec 用于过滤日志。
type EventsSpec struct {
	// Hosts 只保留发往这些主机名（站点及其别名）的请求；
	// 为空则保留全部。
	Hosts []string  `json:"hosts"`
	Since time.Time `json:"since"`
	IP    string    `json:"ip"`
	Limit int       `json:"limit"`
}

// Event 是一条规则匹配到的一次请求。
type Event struct {
	ID      string    `json:"id"`
	Time    time.Time `json:"time"`
	IP      string    `json:"ip"`
	Host    string    `json:"host"`
	Method  string    `json:"method"`
	URI     string    `json:"uri"`
	Status  int       `json:"status"`
	Blocked bool      `json:"blocked"`
	// Score 是 CRS 入站异常分数（当它超过阈值时）。
	Score int       `json:"score"`
	Rules []RuleHit `json:"rules"`
	Agent string    `json:"user_agent,omitempty"`
}

// RuleHit 是一条匹配到的规则。
type RuleHit struct {
	ID       int    `json:"id"`
	Message  string `json:"message"`
	Severity int    `json:"severity"`
	Data     string `json:"data,omitempty"`
}

// Events 是 WAF 状态以及最新的匹配事件。
type Events struct {
	Installed bool    `json:"installed"`
	Events    []Event `json:"events"`
}

// 仅累加分数的 CRS 规则：显示为分数，而不作为命中项。
var scoringRules = map[int]bool{949110: true, 959100: true, 980130: true, 980140: true, 980170: true}

// maxRead 是读取日志末尾的字节数。
const maxRead = 16 << 20

// WAFEvents 返回 WAF 记录的最新请求，最新的在前。
func (m *Manager) WAFEvents(spec EventsSpec) (Events, error) {
	res := Events{Installed: m.wafInstalled(), Events: []Event{}}
	limit := spec.Limit
	if limit <= 0 || limit > 500 {
		limit = 100
	}
	hosts := map[string]bool{}
	for _, h := range spec.Hosts {
		hosts[strings.ToLower(h)] = true
	}
	var data []byte
	for _, name := range []string{component.ModSecurityLog + ".1", component.ModSecurityLog} {
		b, err := tail(m.h.Path(name), maxRead)
		if err != nil {
			continue
		}
		data = append(data, b...)
	}
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 64<<10), 4<<20)
	var all []Event
	for sc.Scan() {
		e, ok := parseEvent(sc.Bytes())
		if !ok {
			continue
		}
		if len(hosts) > 0 && !hosts[e.Host] {
			continue
		}
		if !spec.Since.IsZero() && !e.Time.After(spec.Since) {
			continue
		}
		if spec.IP != "" && e.IP != spec.IP {
			continue
		}
		all = append(all, e)
	}
	for i := len(all) - 1; i >= 0 && len(res.Events) < limit; i-- {
		res.Events = append(res.Events, all[i])
	}
	return res, nil
}

func tail(path string, n int64) ([]byte, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return nil, err
	}
	start := int64(0)
	if st.Size() > n {
		start = st.Size() - n
	}
	if _, err := f.Seek(start, io.SeekStart); err != nil {
		return nil, err
	}
	b, err := io.ReadAll(io.LimitReader(f, n))
	if err != nil {
		return nil, err
	}
	if start > 0 {
		// 丢弃不完整的第一行。
		if i := bytes.IndexByte(b, '\n'); i >= 0 {
			b = b[i+1:]
		}
	}
	if len(b) > 0 && b[len(b)-1] != '\n' {
		b = append(b, '\n')
	}
	return b, nil
}

type auditLine struct {
	Transaction struct {
		ClientIP  string `json:"client_ip"`
		TimeStamp string `json:"time_stamp"`
		UniqueID  string `json:"unique_id"`
		Request   struct {
			Method  string            `json:"method"`
			URI     string            `json:"uri"`
			Headers map[string]string `json:"headers"`
		} `json:"request"`
		Response struct {
			HTTPCode int `json:"http_code"`
		} `json:"response"`
		Producer struct {
			Engine string `json:"secrules_engine"`
		} `json:"producer"`
		Messages []struct {
			Message string `json:"message"`
			Details struct {
				RuleID   string `json:"ruleId"`
				Severity string `json:"severity"`
				Data     string `json:"data"`
			} `json:"details"`
		} `json:"messages"`
	} `json:"transaction"`
}

var scoreRe = regexp.MustCompile(`Total Score: (\d+)`)

func parseEvent(line []byte) (Event, bool) {
	var a auditLine
	if len(line) == 0 || line[0] != '{' || json.Unmarshal(line, &a) != nil {
		return Event{}, false
	}
	tx := a.Transaction
	if len(tx.Messages) == 0 {
		return Event{}, false // 未涉及任何规则的 4xx/5xx 响应
	}
	t, err := time.ParseInLocation("Mon Jan _2 15:04:05 2006", tx.TimeStamp, time.Local)
	if err != nil {
		return Event{}, false
	}
	host := ""
	for k, v := range tx.Request.Headers {
		if strings.EqualFold(k, "host") {
			host = strings.ToLower(v)
		}
	}
	if h, _, ok := strings.Cut(host, ":"); ok && !strings.HasPrefix(host, "[") {
		host = h
	}
	e := Event{
		ID: tx.UniqueID, Time: t.UTC(), IP: tx.ClientIP, Host: host,
		Method: clip(tx.Request.Method, 16), URI: clip(tx.Request.URI, 500),
		Status: tx.Response.HTTPCode, Rules: []RuleHit{},
	}
	for k, v := range tx.Request.Headers {
		if strings.EqualFold(k, "user-agent") {
			e.Agent = clip(v, 200)
		}
	}
	anomaly := false
	for _, msg := range tx.Messages {
		id, _ := strconv.Atoi(msg.Details.RuleID)
		if scoringRules[id] {
			anomaly = anomaly || id == 949110 || id == 959100
			if m := scoreRe.FindStringSubmatch(msg.Message); m != nil {
				if n, _ := strconv.Atoi(m[1]); n > e.Score {
					e.Score = n
				}
			}
			continue
		}
		sev, _ := strconv.Atoi(msg.Details.Severity)
		e.Rules = append(e.Rules, RuleHit{ID: id, Message: clip(msg.Message, 200), Severity: sev, Data: clip(msg.Details.Data, 200)})
	}
	e.Blocked = tx.Producer.Engine == "Enabled" && (anomaly || e.Status == 403)
	return e, true
}

func clip(s string, n int) string {
	s = strings.ToValidUTF8(s, "?")
	if len(s) <= n {
		return s
	}
	cut := n
	for cut > 0 && (s[cut]&0xC0) == 0x80 {
		cut--
	}
	return s[:cut] + "…"
}
