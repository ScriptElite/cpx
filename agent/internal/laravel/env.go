package laravel

import (
	"context"
	"regexp"
	"sort"
	"strings"
)

// .env 文件。面板以文本形式编辑它；agent 只在首次部署时填入
// 默认值，并在保存后缓存配置。

var envKeyRe = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]*$`)

const maxEnv = 256 << 10

// parseEnv 读取 KEY=VALUE 行，不做变量插值。
func parseEnv(content string) map[string]string {
	out := map[string]string{}
	for _, line := range strings.Split(content, "\n") {
		k, v, ok := envLine(line)
		if ok {
			out[k] = unquoteEnv(v)
		}
	}
	return out
}

func envLine(line string) (key, value string, ok bool) {
	line = strings.TrimSpace(line)
	line = strings.TrimPrefix(line, "export ")
	if line == "" || strings.HasPrefix(line, "#") {
		return "", "", false
	}
	k, v, ok := strings.Cut(line, "=")
	k = strings.TrimSpace(k)
	if !ok || !envKeyRe.MatchString(k) {
		return "", "", false
	}
	return k, strings.TrimSpace(v), true
}

func unquoteEnv(v string) string {
	if len(v) >= 2 && v[0] == '\'' {
		if i := strings.IndexByte(v[1:], '\''); i >= 0 {
			return v[1 : i+1]
		}
	}
	if len(v) >= 2 && v[0] == '"' {
		var b strings.Builder
		for i := 1; i < len(v); i++ {
			switch {
			case v[i] == '\\' && i+1 < len(v):
				i++
				if v[i] == 'n' {
					b.WriteByte('\n')
				} else {
					b.WriteByte(v[i])
				}
			case v[i] == '"':
				return b.String()
			default:
				b.WriteByte(v[i])
			}
		}
	}
	if i := strings.Index(v, " #"); i >= 0 {
		v = strings.TrimSpace(v[:i])
	}
	return v
}

// quoteEnv 写出一个值，使 phpdotenv 能原样读回。
func quoteEnv(v string) string {
	if v == "" || regexp.MustCompile(`^[A-Za-z0-9_./:@+,=-]+$`).MatchString(v) {
		return v
	}
	if !strings.Contains(v, "'") && !strings.Contains(v, "\n") {
		return "'" + v + "'"
	}
	return `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`, "\n", `\n`, "$", `\$`).Replace(v) + `"`
}

// setEnv 设置每个键：已存在的行就地修改，缺失的键追加到末尾。
func setEnv(content string, vals map[string]string) string {
	lines := strings.Split(strings.TrimRight(content, "\n"), "\n")
	if content == "" {
		lines = nil
	}
	done := map[string]bool{}
	for i, line := range lines {
		k, _, ok := envLine(line)
		if v, want := vals[k]; ok && want {
			lines[i] = k + "=" + quoteEnv(v)
			done[k] = true
		}
		// 类似 "# DB_HOST=127.0.0.1" 的注释掉的默认值会被启用。
		if !ok {
			trimmed := strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(line), "#"))
			if k, _, ok := envLine(trimmed); ok && !done[k] {
				if v, want := vals[k]; want {
					lines[i] = k + "=" + quoteEnv(v)
					done[k] = true
				}
			}
		}
	}
	var missing []string
	for k := range vals {
		if !done[k] {
			missing = append(missing, k)
		}
	}
	sort.Strings(missing)
	if len(missing) > 0 && len(lines) > 0 {
		lines = append(lines, "")
	}
	for _, k := range missing {
		lines = append(lines, k+"="+quoteEnv(vals[k]))
	}
	return strings.Join(lines, "\n") + "\n"
}

// EnvFiles 是应用的 .env 和 .env.example；缺失时为 nil。
type EnvFiles struct {
	Env     *string `json:"env"`
	Example *string `json:"example"`
}

// GetEnv 返回应用的 .env 和 .env.example。
func (m *Manager) GetEnv(ctx context.Context, a App) (EnvFiles, error) {
	if err := a.validate(); err != nil {
		return EnvFiles{}, err
	}
	var out EnvFiles
	for name, dst := range map[string]**string{".env": &out.Env, ".env.example": &out.Example} {
		p := a.dir() + "/" + name
		if !m.exists(p) {
			continue
		}
		b, err := m.readFile(ctx, a.Target, p, maxEnv)
		if err != nil {
			return EnvFiles{}, &OperationError{err}
		}
		s := string(b)
		*dst = &s
	}
	return out, nil
}

// EnvSpec 替换应用的 .env。
type EnvSpec struct {
	App
	Content string `json:"content"`
}

// EnvResult 说明保存 .env 之后发生了什么。
type EnvResult struct {
	// 当配置缓存被重建时，Cached 为 true。
	Cached bool   `json:"cached"`
	Output string `json:"output"`
	// Restarted 列出为读取新值而重启的队列 worker。
	Restarted bool `json:"restarted"`
}

// SetEnv 以站点账户身份写入 .env（权限 0600），
// 在应用使用配置缓存时重建它，并重启其队列 worker，
// 因为 worker 会把配置保存在内存中。
func (m *Manager) SetEnv(ctx context.Context, spec EnvSpec) (EnvResult, error) {
	if err := spec.App.validate(); err != nil {
		return EnvResult{}, err
	}
	if len(spec.Content) > maxEnv {
		return EnvResult{}, invalid(".env must be smaller than 256 KB")
	}
	if err := m.requireApp(spec.App); err != nil {
		return EnvResult{}, err
	}
	if spec.Path == CurrentPath {
		// 手工编辑留下的副本会在下次部署时丢失。
		if _, err := m.relinkEnv(ctx, spec.Target); err != nil {
			return EnvResult{}, err
		}
	}
	content := spec.Content
	if content != "" && !strings.HasSuffix(content, "\n") {
		content += "\n"
	}
	if err := m.writeFile(ctx, spec.Target, spec.dir()+"/.env", []byte(content), "600"); err != nil {
		return EnvResult{}, &OperationError{err}
	}
	var res EnvResult
	if m.exists(spec.dir() + "/bootstrap/cache/config.php") {
		out, err := m.userRun(ctx, spec.Target, spec.dir(), phpBin(spec.PHPVersion), "artisan", "config:cache")
		res.Output = strings.TrimSpace(out)
		if err != nil {
			return res, failed("the .env was saved, but php artisan config:cache failed: %s", firstLine(out))
		}
		res.Cached = true
	}
	res.Restarted = m.restartWorkers(ctx, spec.Domain) == nil
	return res, nil
}
