package laravel

import (
	"context"
	"fmt"
	"io"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/i18n"
)

// 复制到另一个站点的 WordPress（历史遗留文本中的“复制站点”）仍在其数据库中
// 保留旧地址：在选项、文章内容、菜单以及插件的序列化设置中。
// WP-CLI 的 search-replace 会重写它们，包括序列化数据。

// WPMoveSpec 说明复制的安装如何适配其新站点。
type WPMoveSpec struct {
	App
	// Replace 是旧主机名和新主机名（"www.example.com"、
	// "staging.example.com"）；在安装的每个表中，//old 会变成 //new，
	// 包括明文和 JSON 转义形式。
	Replace [][2]string `json:"replace"`
	// Public 设置 blog_public："0" 请求搜索引擎不要收录，"1" 允许收录，
	// "" 保持复制时的值。
	Public string `json:"public"`
}

// WPMove 为复制的安装按新站点重写内容。输出写入 log。
// 按 WordPress 的要求，guid 列保持不动。
func (m *Manager) WPMove(ctx context.Context, spec WPMoveSpec, log io.Writer) error {
	if err := m.validateWP(spec.App); err != nil {
		return err
	}
	if spec.Public != "" && spec.Public != "0" && spec.Public != "1" {
		return invalid("public must be 0, 1 or empty")
	}
	if err := m.ensureWPCLI(ctx, log); err != nil {
		return fmt.Errorf("WP-CLI could not be downloaded: %w", err)
	}
	run := func(args ...string) error {
		fmt.Fprintf(log, "$ wp %s\n", strings.Join(quoteArgs(args), " "))
		c := m.wpCmd(spec.App, log, true, args...)
		if _, err := m.h.Run(ctx, c); err != nil {
			return fmt.Errorf("wp %s failed with exit code %d", args[0], host0(err))
		}
		return nil
	}
	for _, r := range spec.Replace {
		if r[0] == "" || r[0] == r[1] {
			continue
		}
		for _, sep := range []string{"//", `\/\/`} {
			if err := run("search-replace", sep+r[0], sep+r[1], "--all-tables-with-prefix", "--skip-columns=guid", "--report-changed-only"); err != nil {
				return err
			}
		}
	}
	if spec.Public != "" {
		if err := run("option", "update", "blog_public", spec.Public); err != nil {
			return err
		}
	}
	// 与源站共享的持久对象缓存（Redis、Memcached）
	// 会让副本拿到源站缓存的选项。
	if m.exists(spec.dir() + "/wp-content/object-cache.php") {
		for _, k := range []string{"WP_CACHE_KEY_SALT", "WP_REDIS_PREFIX"} {
			if err := run("config", "set", k, spec.Domain+":"); err != nil {
				return err
			}
		}
		fmt.Fprintln(log, "  "+i18n.T(ctx, "Gave the object cache a prefix of this site"))
	}
	if err := run("cache", "flush"); err != nil {
		fmt.Fprintln(log, "  "+i18n.T(ctx, "The cache could not be flushed; it renews itself"))
	}
	return nil
}

// WPOption 读取安装的一个选项，未设置时返回 ""。
func (m *Manager) WPOption(ctx context.Context, a App, name string) (string, error) {
	if err := m.validateWP(a); err != nil {
		return "", err
	}
	if !wpSlugRe.MatchString(name) {
		return "", invalid("option %q is not valid", name)
	}
	if err := m.ensureWPCLI(ctx, nil); err != nil {
		return "", err
	}
	out, err := m.wp(ctx, a, true, "option", "get", name)
	if err != nil {
		return "", nil
	}
	return strings.TrimSpace(out), nil
}
