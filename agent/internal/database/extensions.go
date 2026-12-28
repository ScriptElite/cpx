package database

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"

	"github.com/ScriptElite/cpx/agent/internal/i18n"
)

// 客户可在其数据库中启用的 PostgreSQL 扩展。
//
// 这里列出的扩展并非 "trusted"：只有超级用户才能创建它们，
// 因此数据库的所有者无法自己运行 CREATE EXTENSION。面板要求时
// 由代理以 postgres 身份创建；之后数据库的用户就像使用其他类型一样
// 使用它们（Laravel 的 ensureVectorExtensionExists 运行的
// CREATE EXTENSION IF NOT EXISTS 只会确认它已存在）。这些软件包随
// 服务器一同安装，因此大版本升级后在新版本中也能找到它们。

// pgExtension 表示 Cpx 提供的扩展及其随附的软件包。
type pgExtension struct {
	name string
	// pkg 是 PostgreSQL 大版本 v 对应的软件包。
	pkg func(v string) string
}

var pgExtensions = []pgExtension{
	{name: "vector", pkg: func(v string) string { return "postgresql-" + v + "-pgvector" }},
}

func findExtension(name string) (pgExtension, bool) {
	for _, x := range pgExtensions {
		if x.name == name {
			return x, true
		}
	}
	return pgExtension{}, false
}

// controlFile 是扩展在 PostgreSQL v 中的控制文件，由其
// 软件包安装。
func controlFile(v, name string) string {
	return "/usr/share/postgresql/" + v + "/extension/" + name + ".control"
}

var defaultVersionRe = regexp.MustCompile(`(?m)^\s*default_version\s*=\s*'([^']+)'`)

// packagedVersion 是扩展已安装软件包的版本，
// 未安装时返回 ""。
func (m *Manager) packagedVersion(v, name string) string {
	b, err := os.ReadFile(m.h.Path(controlFile(v, name)))
	if err != nil {
		return ""
	}
	if s := defaultVersionRe.FindSubmatch(b); s != nil {
		return string(s[1])
	}
	return "?"
}

// ensureExtensionPackages 安装 PostgreSQL v 所缺失的、
// 已提供扩展的软件包。失败只会记录日志：服务器没有它们也能工作，
// 启用某个扩展时会再次安装它。
func (m *Manager) ensureExtensionPackages(ctx context.Context, v string, log io.Writer) {
	var pkgs []string
	for _, x := range pgExtensions {
		if !m.exists(controlFile(v, x.name)) {
			pkgs = append(pkgs, x.pkg(v))
		}
	}
	if len(pkgs) == 0 {
		return
	}
	if err := installPackages(ctx, m.h, pkgs, "", log); err != nil {
		fmt.Fprintln(log, "! "+i18n.T(ctx, "The extension packages could not be installed (%s); turning the extension on tries again: %s", strings.Join(pkgs, " "), lastLine(err.Error())))
	}
}

// errInUse 表示有对象依赖扩展时 dropExtension 的拒绝。
var errInUse = errors.New("objects depend on the extension")

// pgExtensionEngine 是引擎中管理扩展的部分
// （仅 PostgreSQL）。
type pgExtensionEngine interface {
	// extensions 将 db 中已创建的扩展映射到其版本。
	extensions(ctx context.Context, db string) (map[string]string, error)
	createExtension(ctx context.Context, db, name string) error
	// 有对象依赖时，dropExtension 会拒绝（errInUse）。
	dropExtension(ctx context.Context, db, name string) error
	hasDatabase(ctx context.Context, db string) (bool, error)
}

// ExtensionRef 指定客户数据库的扩展。
type ExtensionRef struct {
	Server   string `json:"server"`
	Database string `json:"database"`
}

// ExtensionSpec 在数据库中启用或禁用某个扩展。
type ExtensionSpec struct {
	Server   string `json:"server"`
	Database string `json:"database"`
	Name     string `json:"name"`
	Enabled  bool   `json:"enabled"`
}

// Extension 表示某个已提供扩展在单个数据库中的状态。
type Extension struct {
	Name    string `json:"name"`
	Enabled bool   `json:"enabled"`
	// Version 是启用时在数据库中创建的版本。
	Version string `json:"version,omitempty"`
	// Available 是已安装软件包的版本，未安装软件包时
	// 为 ""（启用时会安装它）。
	Available string `json:"available,omitempty"`
}

func (r ExtensionRef) validate() error {
	if err := validateServer(r.Server); err != nil {
		return err
	}
	if r.Server != PostgreSQL {
		return invalid("extensions are offered on PostgreSQL only")
	}
	return ValidateDatabaseName(r.Database)
}

// extensionEngine 校验请求并返回 PostgreSQL 引擎
// 及其大版本；调用方需持有 m.mu。
func (m *Manager) extensionEngine(ctx context.Context, ref ExtensionRef) (pgExtensionEngine, string, error) {
	if err := ref.validate(); err != nil {
		return nil, "", err
	}
	e, err := m.engineFor(ref.Server)
	if err != nil {
		return nil, "", err
	}
	x, ok := e.(pgExtensionEngine)
	if !ok {
		return nil, "", invalid("extensions are offered on PostgreSQL only")
	}
	found, err := x.hasDatabase(ctx, ref.Database)
	if err != nil {
		return nil, "", opError(err)
	}
	if !found {
		return nil, "", invalid("database %q does not exist", ref.Database)
	}
	return x, m.pgMainVersion(), nil
}

// Extensions 列出已提供的扩展及其在数据库中的状态。
func (m *Manager) Extensions(ctx context.Context, ref ExtensionRef) ([]Extension, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	e, v, err := m.extensionEngine(ctx, ref)
	if err != nil {
		return nil, err
	}
	created, err := e.extensions(ctx, ref.Database)
	if err != nil {
		return nil, opError(err)
	}
	out := make([]Extension, 0, len(pgExtensions))
	for _, x := range pgExtensions {
		ver, on := created[x.name]
		out = append(out, Extension{Name: x.name, Enabled: on, Version: ver, Available: m.packagedVersion(v, x.name)})
	}
	return out, nil
}

// SetExtension 在数据库中创建已提供的扩展（缺少时安装其
// 软件包）或删除它。若仍有表在使用则拒绝删除；
// 不会随之删除任何东西。
func (m *Manager) SetExtension(ctx context.Context, spec ExtensionSpec) (Extension, error) {
	x, ok := findExtension(spec.Name)
	if !ok {
		names := make([]string, len(pgExtensions))
		for i, x := range pgExtensions {
			names[i] = x.name
		}
		return Extension{}, invalid("extension %q is not offered (offered: %s)", spec.Name, strings.Join(names, ", "))
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	ref := ExtensionRef{Server: spec.Server, Database: spec.Database}
	e, v, err := m.extensionEngine(ctx, ref)
	if err != nil {
		return Extension{}, err
	}
	if spec.Enabled {
		if !m.exists(controlFile(v, x.name)) {
			if err := installPackages(ctx, m.h, []string{x.pkg(v)}, "", nil); err != nil {
				return Extension{}, opError(err)
			}
		}
		err = e.createExtension(ctx, spec.Database, x.name)
	} else {
		err = e.dropExtension(ctx, spec.Database, x.name)
	}
	if err != nil {
		if errors.Is(err, errInUse) {
			return Extension{}, invalid("%s is used by columns or indexes in %s; remove them first", x.name, spec.Database)
		}
		return Extension{}, opError(err)
	}
	created, err := e.extensions(ctx, spec.Database)
	if err != nil {
		return Extension{}, opError(err)
	}
	ver, on := created[x.name]
	return Extension{Name: x.name, Enabled: on, Version: ver, Available: m.packagedVersion(v, x.name)}, nil
}

// ExtensionPackages 列出客户 PostgreSQL 所使用的、已提供扩展的
// 已安装软件包，其更新也会升级这些包。
func (m *Manager) ExtensionPackages() []string {
	v := m.pgMainVersion()
	var pkgs []string
	for _, x := range pgExtensions {
		if v != "" && m.exists(controlFile(v, x.name)) {
			pkgs = append(pkgs, x.pkg(v))
		}
	}
	return pkgs
}
