package laravel

import (
	"context"
	"strings"
)

// 站点重命名到另一个域名（site.rename）后会保留其应用；
// agent 以原域名保存的内容会随之迁移。

// StopForRename 停止并移除名为 domain 的站点的队列 worker、调度器和进程。
// 之后面板会在站点的新名称下重新应用它们（若重命名失败则在旧名称下）。
func (m *Manager) StopForRename(ctx context.Context, domain string) error {
	unlock := m.lock(domain)
	defer unlock()
	if err := m.removeUnits(ctx, domain); err != nil {
		return &OperationError{err}
	}
	return nil
}

// RenamePaths 是站点的运行记录、日志、备份、Git 状态和 WordPress 还原点，
// 以 [旧, 新] 对的形式表示。
func RenamePaths(from, to string) [][2]string {
	var out [][2]string
	for _, dir := range []string{stateDir, logDir, backupDir, gitStateDir, wpStateDir} {
		out = append(out, [2]string{dir + "/" + from, dir + "/" + to})
	}
	return out
}

// Artisan 以站点用户身份，在应用目录 dir（绝对路径）中运行 php artisan 并传入 args。
func (m *Manager) Artisan(ctx context.Context, t Target, dir string, args ...string) (string, error) {
	if err := m.requirePHP(t.PHPVersion); err != nil {
		return "", err
	}
	out, err := m.userRun(ctx, t, dir, phpBin(t.PHPVersion), append([]string{"artisan"}, args...)...)
	return strings.TrimSpace(out), err
}
