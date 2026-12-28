package site

import (
	"context"
	"errors"
	"fmt"
	"regexp"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

var maxChildrenRe = regexp.MustCompile(`(?m)^pm\.max_children = \d+$`)

// SetMaxChildren 修改站点池可运行的 PHP-FPM 工作进程数，
// 不触碰站点的其他任何内容；n = 0 恢复站点自己的数值
//（其 PHP 设置，或 DefaultMaxChildren）。临时限制借此立即生效。
// 之后的 Apply 调用会沿用 MaxChildren 返回的值。
func (m *Manager) SetMaxChildren(ctx context.Context, domain string, n int) (err error) {
	if err := ValidateDomain(domain); err != nil {
		return err
	}
	if n < 0 || n > 1000 {
		return invalid("PHP workers must be between 1 and 1000")
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	versions, err := m.PHPVersions()
	if err != nil {
		return &OperationError{err}
	}
	for _, v := range versions {
		pool := fpmPool(v, domain)
		t := txn.New(m.h)
		old, err := t.ReadManaged(pool)
		if err != nil {
			return &OperationError{err}
		}
		if old == nil {
			continue
		}
		conf, err := setWorkers(old, n)
		if err != nil {
			return &OperationError{fmt.Errorf("%s: %w", pool, err)}
		}
		if err := t.WriteFile(pool, conf); err != nil {
			return &OperationError{err}
		}
		if !t.Changed {
			return nil
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "php-fpm" + v, Args: []string{"-t"}}); err != nil {
			return &OperationError{errors.Join(fmt.Errorf("PHP-FPM %s rejected the configuration: %w", v, err), t.Rollback(context.WithoutCancel(ctx)))}
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}}); err != nil {
			rbErr := t.Rollback(context.WithoutCancel(ctx))
			_, _ = m.h.Run(context.WithoutCancel(ctx), host.Command{Name: "systemctl", Args: []string{"reload", "php" + v + "-fpm"}})
			return &OperationError{errors.Join(fmt.Errorf("reloading php%s-fpm failed: %w", v, err), rbErr)}
		}
		return nil
	}
	return invalid("site %s has no PHP-FPM pool", domain)
}
