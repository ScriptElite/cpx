package backup

import (
	"bufio"
	"io"
	"strconv"
	"strings"
)

// zoneRR 是 BIND 区域文件中的一条资源记录。
type zoneRR struct {
	// Name 为绝对名称，小写，不带末尾的点。
	Name string
	TTL  int
	Type string
	// Data 是记录的各个字段；带引号的字符串已去掉引号。
	Data []string
}

// parseZone 读取 BIND 区域文件（cPanel 保存其区域所用的格式）：
// $ORIGIN 和 $TTL、省略 owner 表示沿用前一条记录、"@"、相对于 origin
// 的名称、用括号跨行拆分的记录、带引号的字符串以及 ; 注释。
// 无法解析的行会被跳过。
func parseZone(r io.Reader, origin string) []zoneRR {
	origin = strings.TrimSuffix(strings.ToLower(origin), ".")
	ttl := 14400
	var out []zoneRR
	prev := origin
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	var pending []string
	depth := 0
	startsBlank := false
	for sc.Scan() {
		line := sc.Text()
		toks, opens, closes := zoneTokens(line)
		if depth == 0 {
			startsBlank = line != "" && (line[0] == ' ' || line[0] == '\t')
			pending = toks
		} else {
			pending = append(pending, toks...)
		}
		depth += opens - closes
		if depth > 0 {
			continue
		}
		depth = 0
		toks = pending
		pending = nil
		if len(toks) == 0 {
			continue
		}
		switch strings.ToUpper(toks[0]) {
		case "$TTL":
			if len(toks) > 1 {
				if n, ok := zoneTTL(toks[1]); ok {
					ttl = n
				}
			}
			continue
		case "$ORIGIN":
			if len(toks) > 1 {
				origin = absName(toks[1], origin)
			}
			continue
		}
		if strings.HasPrefix(toks[0], "$") {
			continue
		}
		name := prev
		if !startsBlank {
			name = absName(toks[0], origin)
			toks = toks[1:]
		}
		prev = name
		rr := zoneRR{Name: name, TTL: ttl}
		// [ttl] [class] type，ttl 和 class 顺序可以互换。
		for len(toks) > 0 {
			t := strings.ToUpper(toks[0])
			if n, ok := zoneTTL(t); ok {
				rr.TTL = n
			} else if t == "IN" || t == "CH" || t == "HS" {
				// 类别
			} else {
				break
			}
			toks = toks[1:]
		}
		if len(toks) < 2 {
			continue
		}
		rr.Type = strings.ToUpper(toks[0])
		rr.Data = toks[1:]
		out = append(out, rr)
	}
	return out
}

// zoneTokens 将一行拆分为若干字段，去掉字符串的引号，丢弃注释，
// 并统计其中的括号数量。
func zoneTokens(line string) (toks []string, opens, closes int) {
	var b strings.Builder
	inQuote, quoted := false, false
	flush := func() {
		if b.Len() > 0 || quoted {
			toks = append(toks, b.String())
		}
		b.Reset()
		quoted = false
	}
	for i := 0; i < len(line); i++ {
		c := line[i]
		switch {
		case inQuote && c == '\\' && i+1 < len(line):
			i++
			b.WriteByte(line[i])
		case c == '"':
			inQuote = !inQuote
			quoted = true
		case inQuote:
			b.WriteByte(c)
		case c == ';':
			flush()
			return toks, opens, closes
		case c == '(':
			flush()
			opens++
		case c == ')':
			flush()
			closes++
		case c == ' ' || c == '\t' || c == '\r':
			flush()
		default:
			b.WriteByte(c)
		}
	}
	flush()
	return toks, opens, closes
}

// zoneTTL 解析 TTL：秒数，或 BIND 单位（1h、2d、1w30m）。
func zoneTTL(s string) (int, bool) {
	if s == "" || s[0] < '0' || s[0] > '9' {
		return 0, false
	}
	if n, err := strconv.Atoi(s); err == nil {
		return n, true
	}
	total, num := 0, 0
	for _, c := range strings.ToLower(s) {
		switch {
		case c >= '0' && c <= '9':
			num = num*10 + int(c-'0')
		case c == 's':
			total, num = total+num, 0
		case c == 'm':
			total, num = total+num*60, 0
		case c == 'h':
			total, num = total+num*3600, 0
		case c == 'd':
			total, num = total+num*86400, 0
		case c == 'w':
			total, num = total+num*604800, 0
		default:
			return 0, false
		}
	}
	return total + num, true
}

// absName 将区域文件名转换为绝对名称，并去掉末尾的点。
func absName(n, origin string) string {
	n = strings.ToLower(n)
	switch {
	case n == "@":
		return origin
	case strings.HasSuffix(n, "."):
		return strings.TrimSuffix(n, ".")
	case origin == "":
		return n
	}
	return n + "." + origin
}
