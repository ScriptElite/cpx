package mail

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/txn"
)

// DKIM 描述一个域的签名密钥。
type DKIM struct {
	Selector string `json:"selector"`
	// Name 是该 TXT 记录在区域内的名称。
	Name string `json:"name"`
	// Record 是 TXT 记录的内容。
	Record string `json:"record"`
}

// DomainResult 描述一个已应用的域。
type DomainResult struct {
	Domain  string `json:"domain"`
	Changed bool   `json:"changed"`
	DKIM    DKIM   `json:"dkim"`
}

// ApplyDomain 按给定内容保存一个邮件域，并让各项服务随之调整：
// 新邮箱可以登录并收信，被移除的邮箱停止服务（其邮件会保留到
// mail.mailbox.purge），转发和自动回复随之变更。首次应用时会创建 DKIM 密钥。
func (m *Manager) ApplyDomain(ctx context.Context, spec DomainSpec) (res DomainResult, err error) {
	if err := spec.normalize(); err != nil {
		return DomainResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if _, err := m.loadServer(); err != nil {
		return DomainResult{}, err
	}

	t := txn.New(m.h)
	defer m.finish(ctx, t, &err)

	rspamd, err := m.h.LookupUser("_rspamd")
	if err != nil {
		return DomainResult{}, opError(fmt.Errorf("_rspamd account: %w", err))
	}
	key, err := os.ReadFile(m.h.Path(dkimKey(spec.Domain)))
	if errors.Is(err, os.ErrNotExist) {
		if key, err = newDKIMKey(); err == nil {
			err = t.WriteOwned(dkimKey(spec.Domain), key, 0o640, 0, rspamd.GID)
		}
	}
	if err != nil {
		return DomainResult{}, err
	}
	record, err := dkimRecord(key)
	if err != nil {
		return DomainResult{}, err
	}
	res = DomainResult{Domain: spec.Domain, DKIM: DKIM{Selector: DKIMSelector, Name: DKIMSelector + "._domainkey", Record: record}}

	data, err := json.MarshalIndent(spec, "", "  ")
	if err != nil {
		return DomainResult{}, err
	}
	if err := t.WriteOwned(domainFile(spec.Domain), data, 0o600, 0, 0); err != nil {
		return DomainResult{}, err
	}
	if err := m.rebuild(ctx, t); err != nil {
		return DomainResult{}, err
	}
	res.Changed = t.Changed
	return res, nil
}

// DeleteResult 描述一个已移除的域或邮箱。
type DeleteResult struct {
	Deleted bool `json:"deleted"`
	// FilesRemoved 表示已存储的邮件被删除时为 true。
	FilesRemoved bool `json:"files_removed"`
}

// DeleteDomain 停止为一个邮件域提供服务。除非设置了 removeFiles，否则
// 其邮件和 DKIM 密钥都会保留，以便重新开启邮件时两者仍在。
// 删除不存在的域也会成功，因此面板可以重试。
func (m *Manager) DeleteDomain(ctx context.Context, domain string, removeFiles bool) (res DeleteResult, err error) {
	if err := validateDomain(domain); err != nil {
		return DeleteResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if _, err := m.loadServer(); err != nil {
		return DeleteResult{}, err
	}

	t := txn.New(m.h)
	defer m.finish(ctx, t, &err)

	if m.exists(domainFile(domain)) {
		p := m.h.Path(domainFile(domain))
		old, err := os.ReadFile(p)
		if err != nil {
			return DeleteResult{}, err
		}
		if err := os.Remove(p); err != nil {
			return DeleteResult{}, err
		}
		t.Changed = true
		t.OnUndo(func(context.Context) error { return os.WriteFile(p, old, 0o600) })
		res.Deleted = true
		if err := m.rebuild(ctx, t); err != nil {
			return DeleteResult{}, err
		}
	}
	if removeFiles {
		// 下面的操作都无法撤销，因此要在服务停止使用该域之后执行。
		if err := m.removeMail(ctx, VmailDir+"/"+domain); err != nil {
			return DeleteResult{}, err
		}
		if err := os.Remove(m.h.Path(dkimKey(domain))); err != nil && !errors.Is(err, os.ErrNotExist) {
			return DeleteResult{}, err
		}
		res.FilesRemoved = true
	}
	return res, nil
}

// PurgeMailbox 删除域中已不存在的邮箱所存储的邮件。仍然存在的邮箱
// 不受影响。
func (m *Manager) PurgeMailbox(ctx context.Context, domain, name string) (DeleteResult, error) {
	if err := validateDomain(domain); err != nil {
		return DeleteResult{}, err
	}
	if err := validateLocal(name); err != nil {
		return DeleteResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	d, err := m.loadDomain(domain)
	if err != nil {
		return DeleteResult{}, opError(err)
	}
	if d != nil && d.mailbox(name) != nil {
		return DeleteResult{}, nil
	}
	dir := VmailDir + "/" + domain + "/" + name
	if !m.exists(dir) {
		return DeleteResult{}, nil
	}
	if err := m.removeMail(ctx, dir); err != nil {
		return DeleteResult{}, opError(err)
	}
	return DeleteResult{Deleted: true, FilesRemoved: true}, nil
}

// removeMail 以 vmail 账户身份删除 VmailDir 下的一个目录。
func (m *Manager) removeMail(ctx context.Context, dir string) error {
	if !strings.HasPrefix(dir, VmailDir+"/") || strings.Contains(dir, "..") {
		return fmt.Errorf("refusing to remove %s", dir)
	}
	if !m.exists(dir) {
		return nil
	}
	_, err := m.h.Run(ctx, host.AsUser(VmailUser, host.Command{Name: "rm", Args: []string{"-rf", "--one-file-system", dir}}))
	return err
}

// Usage 是某个域每个邮箱占用的空间，单位为字节。
type Usage struct {
	Domain    string           `json:"domain"`
	Mailboxes map[string]int64 `json:"mailboxes"`
}

// Usage 汇总 domain 下每个邮箱已存储邮件的占用大小。
func (m *Manager) Usage(domain string) (Usage, error) {
	if err := validateDomain(domain); err != nil {
		return Usage{}, err
	}
	d, err := m.loadDomain(domain)
	if err != nil {
		return Usage{}, opError(err)
	}
	out := Usage{Domain: domain, Mailboxes: map[string]int64{}}
	if d == nil {
		return out, nil
	}
	for _, b := range d.Mailboxes {
		var size int64
		root := m.h.Path(VmailDir + "/" + domain + "/" + b.Name + "/Maildir")
		_ = filepath.WalkDir(root, func(_ string, e fs.DirEntry, err error) error {
			if err != nil || e.IsDir() {
				return nil
			}
			// Dovecot 自己的索引和缓存文件不算邮件。
			if strings.HasPrefix(e.Name(), "dovecot") {
				return nil
			}
			if fi, err := e.Info(); err == nil && fi.Mode().IsRegular() {
				size += fi.Size()
			}
			return nil
		})
		out.Mailboxes[b.Name] = size
	}
	return out, nil
}

// finish 在出错时回滚事务，并让服务恢复到旧文件。
func (m *Manager) finish(ctx context.Context, t *txn.Tx, err *error) {
	if *err == nil {
		return
	}
	bg := context.WithoutCancel(ctx)
	if rbErr := t.Rollback(bg); rbErr != nil {
		*err = fmt.Errorf("%w (rollback also failed: %v)", *err, rbErr)
	}
	for _, u := range []string{"postfix", "rspamd", "dovecot"} {
		_, _ = m.h.Run(bg, host.Command{Name: "systemctl", Args: []string{"reload", u}})
	}
	*err = opError(*err)
}

// rebuild 根据已存储的域重写各映射，并重载发生变化的部分。
func (m *Manager) rebuild(ctx context.Context, t *txn.Tx) error {
	dovecot, err := m.h.LookupUser("dovecot")
	if err != nil {
		return fmt.Errorf("dovecot account: %w", err)
	}
	domains, err := m.loadDomains()
	if err != nil {
		return err
	}
	built, err := m.allMaps(domains)
	if err != nil {
		return err
	}
	changed, err := m.writeMaps(t, built, dovecot.GID)
	if err != nil {
		return err
	}
	if changed["sieve"] {
		paths := make([]string, 0, len(built.sieve))
		for p := range built.sieve {
			paths = append(paths, p)
		}
		sort.Strings(paths)
		for _, p := range paths {
			if err := m.compileSieve(ctx, p); err != nil {
				return err
			}
		}
	}
	if changed["postfix"] {
		if _, err := m.h.Run(ctx, host.Command{Name: "postfix", Args: []string{"check"}}); err != nil {
			return fmt.Errorf("postfix rejected the maps: %w", err)
		}
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "postfix"}}); err != nil {
			return err
		}
	}
	if changed["rspamd"] {
		if _, err := m.h.Run(ctx, host.Command{Name: "rspamadm", Args: []string{"configtest"}}); err != nil {
			return fmt.Errorf("rspamd rejected the DKIM settings: %w", err)
		}
		if err := m.reloadRspamd(ctx); err != nil {
			return err
		}
	}
	if changed["dovecot"] {
		// Dovecot 自己会发现 users 文件的变化，但不会在同一秒内发现，
		// 并且其缓存会把旧密码保留一小时。reload 不会断开已打开的连接。
		if _, err := m.h.Run(ctx, host.Command{Name: "systemctl", Args: []string{"reload", "dovecot"}}); err != nil {
			return err
		}
	}
	return nil
}

// changes 在清除 t.Changed 的情况下运行 write，并报告它是否改动了内容。
func changes(t *txn.Tx, write func() error) (bool, error) {
	before := t.Changed
	t.Changed = false
	err := write()
	changed := t.Changed
	t.Changed = changed || before
	return changed, err
}

// writeMaps 写入各映射，并报告哪些服务的文件发生了变化：
// "postfix"、"dovecot"、"rspamd" 和 "sieve"。
func (m *Manager) writeMaps(t *txn.Tx, built maps, dovecotGID int) (map[string]bool, error) {
	out := map[string]bool{}
	var err error
	if out["postfix"], err = changes(t, func() error {
		for _, name := range []string{"domains", "mailboxes", "aliases", "senders", "suspended"} {
			if err := t.WriteFile(postfixMaps+"/"+name, built.postfix[name]); err != nil {
				return err
			}
		}
		return m.writeSenderMaps(t, built.senders)
	}); err != nil {
		return nil, err
	}
	if out["dovecot"], err = changes(t, func() error {
		return t.WriteFileMode(dovecotUsers, built.users, 0o640, 0, dovecotGID)
	}); err != nil {
		return nil, err
	}
	if out["rspamd"], err = changes(t, func() error {
		return t.WriteFile(rspamdLocal+"/dkim_signing.conf", built.dkim)
	}); err != nil {
		return nil, err
	}
	if out["sieve"], err = changes(t, func() error { return m.writeSieve(t, built.sieve) }); err != nil {
		return nil, err
	}
	out["dovecot"] = out["dovecot"] || out["sieve"]
	return out, nil
}

// writeSieve 写入自动回复脚本，并删除不再被任何邮箱使用的脚本及其
// 编译后的副本。
func (m *Manager) writeSieve(t *txn.Tx, scripts map[string][]byte) error {
	for path, script := range scripts {
		if err := t.RootDir(filepath.Dir(path), 0o755, 0, 0); err != nil {
			return err
		}
		if err := t.WriteFile(path, script); err != nil {
			return err
		}
	}
	root := m.h.Path(sieveDir)
	return filepath.WalkDir(root, func(p string, e fs.DirEntry, err error) error {
		if err != nil || e.IsDir() {
			return nil
		}
		abs := sieveDir + strings.TrimPrefix(p, root)
		script := abs
		if base, ok := strings.CutSuffix(abs, ".svbin"); ok {
			script = base + ".sieve"
		}
		if script == spamSieve || script == noopSieve || scripts[script] != nil {
			return nil
		}
		if strings.HasSuffix(abs, ".svbin") {
			return os.Remove(p)
		}
		if strings.HasSuffix(abs, ".sieve") {
			return t.RemoveFile(abs)
		}
		return nil
	})
}
