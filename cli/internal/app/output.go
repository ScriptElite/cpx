package app

import (
	"bufio"
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"math"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/ScriptElite/cpx/cli/internal/api"
	. "github.com/ScriptElite/cpx/cli/internal/i18n"
)

func (c *Ctx) paint(code, s string) string {
	if !c.color || s == "" {
		return s
	}
	return "\033[" + code + "m" + s + "\033[0m"
}

func (c *Ctx) bold(s string) string   { return c.paint("1", s) }
func (c *Ctx) dim(s string) string    { return c.paint("2", s) }
func (c *Ctx) green(s string) string  { return c.paint("32", s) }
func (c *Ctx) red(s string) string    { return c.paint("31", s) }
func (c *Ctx) yellow(s string) string { return c.paint("33", s) }

// printf 写入标准输出。
func (c *Ctx) printf(format string, a ...any) { fmt.Fprintf(c.env.Stdout, format, a...) }

// println 向标准输出写入一行。
func (c *Ctx) println(a ...any) { fmt.Fprintln(c.env.Stdout, a...) }

// note 向标准错误写入一行提示，使标准输出只保留结果。
func (c *Ctx) note(format string, a ...any) {
	fmt.Fprintf(c.env.Stderr, format+"\n", a...)
}

func (c *Ctx) errorf(format string, a ...any) {
	fmt.Fprintf(c.env.Stderr, "%s %s\n", c.red("cpx:"), fmt.Sprintf(format, a...))
}

// done 表示已做出一项更改："✓ 消息"，或在 JSON 模式下输出应答。
func (c *Ctx) done(resp *api.Response, message string) error {
	if c.json {
		if resp == nil || len(bytes.TrimSpace(resp.Body)) == 0 {
			return c.printJSON(json.RawMessage(`{"ok":true}`))
		}
		return c.printJSON(resp.Data())
	}
	if message == "" && resp != nil {
		message = resp.Message()
	}
	if message != "" {
		c.println(c.green("✓") + " " + message)
	}
	return nil
}

// printJSON 以缩进形式写入原始 JSON。
func (c *Ctx) printJSON(raw json.RawMessage) error {
	var buf bytes.Buffer
	if err := json.Indent(&buf, raw, "", "  "); err != nil {
		_, err := c.env.Stdout.Write(raw)
		return err
	}
	buf.WriteByte('\n')
	_, err := buf.WriteTo(c.env.Stdout)
	return err
}

// show 在 --json 模式下以 JSON 打印应答，否则用解码后的值调用 render。
func show[T any](c *Ctx, resp *api.Response, render func(v T) error) error {
	if c.json {
		return c.printJSON(resp.Data())
	}
	var v T
	if err := resp.Decode(&v); err != nil {
		return err
	}
	return render(v)
}

// table 在标题下对齐写出各行。标题会被转为大写。
func (c *Ctx) table(headings []string, rows [][]string) {
	if len(rows) == 0 {
		return
	}
	h := make([]string, len(headings))
	for i, s := range headings {
		h[i] = strings.ToUpper(s)
	}
	// 计算宽度时不包含颜色（否则 tabwriter 会算错）。
	widths := make([]int, len(h))
	for _, r := range append([][]string{h}, rows...) {
		for i, cell := range r {
			if i < len(widths) {
				widths[i] = max(widths[i], textWidth(cell))
			}
		}
	}
	line := func(cells []string, paint func(string) string) {
		var b strings.Builder
		for i, cell := range cells {
			if i == len(cells)-1 {
				b.WriteString(paint(cell))
				break
			}
			b.WriteString(paint(cell) + strings.Repeat(" ", widths[i]-textWidth(cell)+2))
		}
		c.println(b.String())
	}
	line(h, c.dim)
	for _, r := range rows {
		line(r, func(s string) string { return s })
	}
}

// textWidth 是 s 在终端中占用的列数，不含颜色。
func textWidth(s string) int {
	return utf8.RuneCountInString(ansi.ReplaceAllString(s, ""))
}

var ansi = regexp.MustCompile("\x1b\\[[0-9;]*m")

// pairs 对齐写出“标签: 值”行。
func (c *Ctx) pairs(rows [][2]string) {
	width := 0
	for _, r := range rows {
		width = max(width, utf8.RuneCountInString(r[0]))
	}
	for _, r := range rows {
		if r[1] == "" {
			continue
		}
		pad := strings.Repeat(" ", width-utf8.RuneCountInString(r[0]))
		c.printf("%s%s  %s\n", c.dim(r[0]+":"), pad, r[1])
	}
}

// empty 表示列表为空（写到标准错误，因此 `| wc -l` 为 0）。
func (c *Ctx) empty(message string) { c.note("%s", c.dim(message)) }

// toneOf 按状态含义着色：正常、等待或失败。
func (c *Ctx) toneOf(state, text string) string {
	switch state {
	case "active", "running", "succeeded", "issued", "approved", "done", "ok", "success", "enabled", "valid":
		return c.green(text)
	case "failed", "error", "danger", "unhealthy", "rolled_back", "suspended", "expired", "inactive", "dead":
		return c.red(text)
	case "provisioning", "queued", "pending", "syncing", "issuing", "waiting_dns", "deleting", "installing", "removing", "warning", "activating", "reloading", "deactivating":
		return c.yellow(text)
	}
	return text
}

// status 是面向用户的状态名称，带颜色。
func (c *Ctx) status(state string) string {
	labels := map[string]string{
		"active":       T("Active"),
		"provisioning": T("Setting up"),
		"failed":       T("Error"),
		"deleting":     T("Deleting"),
		"syncing":      T("Applying"),
		"waiting_dns":  T("Waiting for DNS"),
		"issuing":      T("Issuing"),
		"installing":   T("Installing"),
		"removing":     T("Removing"),
		"queued":       T("Queued"),
		"running":      T("Running"),
		"succeeded":    T("Succeeded"),
		"rolled_back":  T("Rolled back"),
		"unhealthy":    T("Unhealthy"),
		"inactive":     T("Stopped"),
		"finished":     T("Finished"),
		"done":         T("Finished"),
		"deleted":      T("Deleted"),
		"partial":      T("Partly"),
	}
	text, ok := labels[state]
	if !ok {
		text = state
	}
	return c.toneOf(state, text)
}

// yesNo 返回 "yes" 或 "no"。
func yesNo(b bool) string {
	if b {
		return T("yes")
	}
	return T("no")
}

// orDash 返回 s，s 为空时返回 "—"。
func orDash(s string) string {
	if strings.TrimSpace(s) == "" {
		return "—"
	}
	return s
}

// when 按本机时区写出 ISO 时间。
func when(iso string) string {
	if iso == "" {
		return "—"
	}
	t, err := time.Parse(time.RFC3339, iso)
	if err != nil {
		return iso
	}
	return t.Local().Format("2006-01-02 15:04")
}

// bytesText 写出大小：1.2 GB。
func bytesText(n float64) string {
	if n <= 0 {
		return "—"
	}
	units := []string{"B", "KB", "MB", "GB", "TB"}
	i := 0
	for n >= 1024 && i < len(units)-1 {
		n /= 1024
		i++
	}
	s := strconv.FormatFloat(math.Round(n*10)/10, 'f', -1, 64)
	if i == 0 {
		s = strconv.FormatFloat(n, 'f', 0, 64)
	}
	return s + " " + units[i]
}

// confirm 询问一个是非问题；--yes 会直接作答。没有终端时无法询问，
// 因此命令会停止。
func (c *Ctx) confirm(question string) error {
	if c.yes {
		return nil
	}
	if !c.env.Interactive {
		return usageErr(T("%s There is no terminal to ask; add --yes when you are sure.", question))
	}
	fmt.Fprintf(c.env.Stderr, "%s %s ", question, T("[y/N]"))
	answer, _ := bufio.NewReader(c.env.Stdin).ReadString('\n')
	answer = strings.ToLower(strings.TrimSpace(answer))
	if answer == "yes" || answer == "y" {
		return nil
	}
	return exitCode(1)
}

// confirmTyped 要求用户输入 word（删除站点前输入域名），与面板一致。
func (c *Ctx) confirmTyped(question, word string) error {
	if c.yes {
		return nil
	}
	if !c.env.Interactive {
		return usageErr(T("%s There is no terminal to ask; add --yes when you are sure.", question))
	}
	fmt.Fprintf(c.env.Stderr, "%s\n%s ", question, T("Type %s to confirm:", c.bold(word)))
	answer, _ := bufio.NewReader(c.env.Stdin).ReadString('\n')
	if strings.TrimSpace(answer) != word {
		c.note("%s", T("Cancelled."))
		return exitCode(1)
	}
	return nil
}

// readSecret 从标准输入读取密码（--password-stdin）。
func readSecret(r io.Reader) (string, error) {
	data, err := io.ReadAll(io.LimitReader(r, 4096))
	if err != nil {
		return "", err
	}
	s := strings.TrimRight(string(data), "\r\n")
	if s == "" {
		return "", usageErr(T("No password could be read from standard input."))
	}
	return s, nil
}
