package database

import (
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"os"
	"slices"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/hostname"
)

// DatabaseSpec 指定一个数据库。
type DatabaseSpec struct {
	Server string `json:"server"`
	Name   string `json:"name"`
	// Site 是使用该数据库的站点域名，用于实时监控。
	Site string `json:"site"`
}

func (s DatabaseSpec) validate() error {
	if err := validateServer(s.Server); err != nil {
		return err
	}
	if s.Site != "" {
		if err := hostname.Validate(s.Site); err != nil {
			return invalid("%s", err.Error())
		}
	}
	return ValidateDatabaseName(s.Name)
}

// engineFor 返回已安装服务器的引擎。
func (m *Manager) engineFor(server string) (engine, error) {
	if err := validateServer(server); err != nil {
		return nil, err
	}
	if _, ok := m.installedProduct(server); !ok {
		return nil, ErrNotInstalled
	}
	if m.Upgrading() == server {
		return nil, ErrUpgrading
	}
	return m.engines[server], nil
}

// CreateDatabase 创建空数据库（UTF-8）。创建已存在的数据库
// 不会产生任何变化。
func (m *Manager) CreateDatabase(ctx context.Context, spec DatabaseSpec) (map[string]bool, error) {
	if err := spec.validate(); err != nil {
		return nil, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e, err := m.engineFor(spec.Server)
	if err != nil {
		return nil, err
	}
	if err := e.createDatabase(ctx, spec.Name); err != nil {
		return nil, opError(err)
	}
	st, err := m.loadState()
	if err != nil {
		return nil, opError(err)
	}
	st.Databases[key(spec.Server, spec.Name)] = spec.Site
	return map[string]bool{"created": true}, opError(m.saveState(st))
}

// DeleteSpec 删除一个数据库。
type DeleteSpec struct {
	Server string `json:"server"`
	Name   string `json:"name"`
	// Backup 会先在 BackupDir 中保留一份压缩转储。
	Backup bool `json:"backup"`
}

// DeleteResult 说明转储存放的位置。
type DeleteResult struct {
	Deleted bool   `json:"deleted"`
	Backup  string `json:"backup,omitempty"`
	Size    int64  `json:"backup_size,omitempty"`
}

// DeleteDatabase 删除数据库，如有要求会先进行转储；如果
// 转储失败则不删除任何内容。用户的其它授权保持不变。
func (m *Manager) DeleteDatabase(ctx context.Context, spec DeleteSpec) (DeleteResult, error) {
	if err := (DatabaseSpec{Server: spec.Server, Name: spec.Name}).validate(); err != nil {
		return DeleteResult{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e, err := m.engineFor(spec.Server)
	if err != nil {
		return DeleteResult{}, err
	}
	st, err := m.loadState()
	if err != nil {
		return DeleteResult{}, opError(err)
	}
	var res DeleteResult
	if spec.Backup {
		if res.Backup, res.Size, err = m.backup(ctx, e, spec.Server, spec.Name, ""); err != nil {
			return DeleteResult{}, opError(fmt.Errorf("the backup before deleting failed, nothing was deleted: %w", err))
		}
	}
	// 它上面的管理器会话会先行结束。
	st.Sessions = slices.DeleteFunc(st.Sessions, func(s session) bool {
		if s.Server == spec.Server && s.Database == spec.Name {
			_ = e.dropSession(ctx, s.User, s.Database)
			return true
		}
		return false
	})
	if err := e.dropDatabase(ctx, spec.Name); err != nil {
		return DeleteResult{}, opError(err)
	}
	delete(st.Databases, key(spec.Server, spec.Name))
	var errs []error
	for _, k := range sortedKeys(st.Users) {
		u := st.Users[k]
		server, name, _ := strings.Cut(k, "/")
		if server != spec.Server || !slices.Contains(grantsOn(u.Grants), spec.Name) {
			continue
		}
		prev := u
		u.Grants = slices.DeleteFunc(slices.Clone(u.Grants), func(g Grant) bool { return g.Database == spec.Name })
		if err := e.applyUser(ctx, name, "", u.Hosts, u.Grants, &prev); err != nil {
			errs = append(errs, err)
			continue
		}
		st.Users[k] = u
	}
	if err := m.saveState(st); err != nil {
		errs = append(errs, err)
	}
	res.Deleted = true
	return res, opError(errors.Join(errs...))
}

// backup 将数据库转储到 BackupDir 中新的 gzip 文件；suffix 用于区分
// 同一秒内对同一数据库的两次转储。
func (m *Manager) backup(ctx context.Context, e engine, server, name, suffix string) (string, int64, error) {
	if err := os.MkdirAll(m.h.Path(BackupDir), 0o700); err != nil {
		return "", 0, err
	}
	if suffix != "" {
		suffix = "-" + suffix
	}
	path := fmt.Sprintf("%s/%s-%s-%s%s.sql.gz", BackupDir, server, name, m.now().UTC().Format("20060102-150405"), suffix)
	f, err := os.OpenFile(m.h.Path(path), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return "", 0, err
	}
	zw := gzip.NewWriter(f)
	err = e.dump(ctx, name, zw, m.wrapped)
	if cerr := zw.Close(); err == nil {
		err = cerr
	}
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		_ = os.Remove(m.h.Path(path))
		return "", 0, err
	}
	fi, err := os.Stat(m.h.Path(path))
	if err != nil {
		return "", 0, err
	}
	return path, fi.Size(), nil
}

// UserSpec 是面板所保存的用户。
type UserSpec struct {
	Server string `json:"server"`
	Name   string `json:"name"`
	// 密码非空时会被设置；新用户需要提供密码。
	Password string `json:"password"`
	// Hosts 是用户可连接的其他机器（本服务器
	// 始终允许连接）。
	Hosts  []string `json:"hosts"`
	Grants []Grant  `json:"grants"`
}

func (s *UserSpec) validate() error {
	if err := validateServer(s.Server); err != nil {
		return err
	}
	if err := ValidateUserName(s.Name); err != nil {
		return err
	}
	if s.Password != "" {
		if err := validatePassword(s.Password); err != nil {
			return err
		}
	}
	if len(s.Hosts) > 20 {
		return invalid("at most 20 remote hosts per user")
	}
	var hosts []string
	for _, h := range s.Hosts {
		if err := ValidateHost(h); err != nil {
			return err
		}
		if !slices.Contains(hosts, h) {
			hosts = append(hosts, h)
		}
	}
	s.Hosts = hosts
	seen := map[string]bool{}
	for _, g := range s.Grants {
		if err := ValidateDatabaseName(g.Database); err != nil {
			return err
		}
		if _, ok := mysqlPrivileges[g.Access]; !ok {
			return invalid("access must be all, readwrite or readonly")
		}
		if seen[g.Database] {
			return invalid("database %s is granted twice", g.Database)
		}
		seen[g.Database] = true
	}
	if s.Grants == nil {
		s.Grants = []Grant{}
	}
	return nil
}

// ApplyUser 创建或修改用户，使其与 spec 一致。
func (m *Manager) ApplyUser(ctx context.Context, spec UserSpec) (map[string]bool, error) {
	if err := spec.validate(); err != nil {
		return nil, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e, err := m.engineFor(spec.Server)
	if err != nil {
		return nil, err
	}
	st, err := m.loadState()
	if err != nil {
		return nil, opError(err)
	}
	k := key(spec.Server, spec.Name)
	var prev *userState
	if u, ok := st.Users[k]; ok {
		prev = &u
	}
	if err := e.applyUser(ctx, spec.Name, spec.Password, spec.Hosts, spec.Grants, prev); err != nil {
		return nil, opError(err)
	}
	hostsBefore := st.remoteHosts(spec.Server)
	st.Users[k] = userState{Hosts: spec.Hosts, Grants: spec.Grants}
	if err := m.saveState(st); err != nil {
		return nil, opError(err)
	}
	if !slices.Equal(hostsBefore, st.remoteHosts(spec.Server)) {
		if err := m.applyNetwork(ctx, spec.Server, st); err != nil {
			return nil, opError(err)
		}
	}
	return map[string]bool{"applied": true}, nil
}

// UserRef 指定一个用户。
type UserRef struct {
	Server string `json:"server"`
	Name   string `json:"name"`
}

// DeleteUser 删除用户；用户不存在也没关系。
func (m *Manager) DeleteUser(ctx context.Context, ref UserRef) (map[string]bool, error) {
	if err := validateServer(ref.Server); err != nil {
		return nil, err
	}
	if err := ValidateUserName(ref.Name); err != nil {
		return nil, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e, err := m.engineFor(ref.Server)
	if err != nil {
		return nil, err
	}
	st, err := m.loadState()
	if err != nil {
		return nil, opError(err)
	}
	k := key(ref.Server, ref.Name)
	if err := e.dropUser(ctx, ref.Name, st.Users[k]); err != nil {
		return nil, opError(err)
	}
	hostsBefore := st.remoteHosts(ref.Server)
	delete(st.Users, k)
	if err := m.saveState(st); err != nil {
		return nil, opError(err)
	}
	if !slices.Equal(hostsBefore, st.remoteHosts(ref.Server)) {
		if err := m.applyNetwork(ctx, ref.Server, st); err != nil {
			return nil, opError(err)
		}
	}
	return map[string]bool{"deleted": true}, nil
}

// List 返回 server 上的客户数据库（含大小）和用户。
func (m *Manager) List(ctx context.Context, server string) (Listing, error) {
	e, err := m.engineFor(server)
	if err != nil {
		return Listing{}, err
	}
	l, err := e.list(ctx)
	return l, opError(err)
}

// Validate 校验数据库的服务器和名称。
func (s DatabaseSpec) Validate() error { return s.validate() }
