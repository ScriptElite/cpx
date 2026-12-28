package backup

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"sort"
	"strings"
	"syscall"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/cert"
	"github.com/ScriptElite/cpx/agent/internal/database"
	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/i18n"
	"github.com/ScriptElite/cpx/agent/internal/laravel"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// SiteRef 指定一个站点及其所属账户。
type SiteRef struct {
	Domain string `json:"domain"`
	User   string `json:"user"`
}

func (s SiteRef) validate() error {
	if err := site.ValidateDomain(s.Domain); err != nil {
		return invalid("%s", err.Error())
	}
	if err := site.ValidateUser(s.User); err != nil {
		return invalid("%s", err.Error())
	}
	return nil
}

func (s SiteRef) home() string   { return "/home/" + s.User }
func (s SiteRef) webDir() string { return s.home() + "/web/" + s.Domain }

// DatabaseRef 指定一个数据库。
type DatabaseRef struct {
	Server string `json:"server"`
	Name   string `json:"name"`
}

// LaravelSpec 是一个 Laravel 应用，其数据库随应用自身的备份一起备份
//（Cpx 不管理该数据库，或该数据库为 SQLite）。
type LaravelSpec struct {
	laravel.App
}

// ItemSpec 是备份中的一个归档：一个站点，或面板。
type ItemSpec struct {
	// Name 是站点的域名，或 "panel"。
	Name string   `json:"name"`
	Site *SiteRef `json:"site,omitempty"`
	// Home 额外包含账户在 web/ 之外的文件（每个账户一次）。
	Home          bool               `json:"home,omitempty"`
	Databases     []DatabaseRef      `json:"databases,omitempty"`
	DatabaseUsers []database.UserRef `json:"database_users,omitempty"`
	Mail          bool               `json:"mail,omitempty"`
	Certificates  []string           `json:"certificates,omitempty"`
	Laravel       []LaravelSpec      `json:"laravel,omitempty"`
	// Meta 是面板对站点的描述，以 site.json 形式保存。
	Meta json.RawMessage `json:"meta,omitempty"`
	// Uploads 是面板先前上传的文件（backup.upload.write），按成员名索引：
	// panel.sql.gz 和 panel.env。
	Uploads map[string]string `json:"uploads,omitempty"`
}

// CreateSpec 描述一次备份的请求。
type CreateSpec struct {
	Key string `json:"key"`
	Run string `json:"run"`
	// Scope 为 "server" 或 "site"。
	Scope string `json:"scope"`
	// Server 是本服务器的名称，供别处导入时记录。
	Server string `json:"server"`
	// Incremental 表示文件和邮件仅包含自该链上一次备份以来发生变化的内容；
	// Chain 表示将本次备份作为该链的最新备份（计划备份会，手动备份不会）。
	Incremental bool       `json:"incremental"`
	Chain       bool       `json:"chain"`
	Base        string     `json:"base"`
	Items       []ItemSpec `json:"items"`
	// Target 设置后会得到一份副本；KeepLocal 同时保留本地副本。
	Target    *TargetSpec `json:"target,omitempty"`
	KeepLocal bool        `json:"keep_local"`
	// Passphrase 用于加密发送到目标的副本。
	Passphrase string `json:"passphrase,omitempty"`
	// Exclude 是不纳入站点文件的 tar 匹配模式。
	Exclude []string `json:"exclude,omitempty"`
}

// ItemResult 描述已创建的归档。
type ItemResult struct {
	Name  string           `json:"name"`
	Size  int64            `json:"size"`
	Parts map[string]int64 `json:"parts"`
	// Skipped 是请求了但未创建的部分，附原因。
	Skipped map[string]string `json:"skipped"`
	// Incremental 列出仅包含变化内容的部分。
	Incremental []string `json:"incremental"`
	// Warnings 不会导致归档失败（例如读取时文件发生变化）。
	Warnings []string `json:"warnings"`
	Error    string   `json:"error,omitempty"`
}

// CreateResult 描述已完成的备份。
type CreateResult struct {
	Key         string       `json:"key"`
	Items       []ItemResult `json:"items"`
	Size        int64        `json:"size"`
	Local       bool         `json:"local"`
	Remote      bool         `json:"remote"`
	Encrypted   bool         `json:"encrypted"`
	RemoteError string       `json:"remote_error,omitempty"`
	Seconds     int          `json:"seconds"`
}

// Manifest 对应 manifest.json。
type Manifest struct {
	Version     int              `json:"version"`
	Kind        string           `json:"kind"`
	Name        string           `json:"name"`
	Key         string           `json:"key"`
	Server      string           `json:"server"`
	Created     time.Time        `json:"created"`
	User        string           `json:"user,omitempty"`
	Base        string           `json:"base,omitempty"`
	Parts       map[string]int64 `json:"parts"`
	Incremental []string         `json:"incremental,omitempty"`
	Databases   []DatabaseRef    `json:"databases,omitempty"`
	Laravel     []string         `json:"laravel,omitempty"`
}

// Descriptor 对应 backup.json：描述一个备份集合包含的内容。
type Descriptor struct {
	Version     int          `json:"version"`
	Key         string       `json:"key"`
	Server      string       `json:"server"`
	Scope       string       `json:"scope"`
	Created     time.Time    `json:"created"`
	Incremental bool         `json:"incremental"`
	Base        string       `json:"base,omitempty"`
	Encrypted   bool         `json:"encrypted"`
	Items       []ItemResult `json:"items"`
}

// 站点归档或面板归档可能包含的成员。
var memberRe = []string{"manifest.json", "site.json", "files.tar.gz", "home.tar.gz", "database-users.json", "mail.tar.gz", "certificates.json", "panel.sql.gz", "panel.env", "etc-cpx.tar.gz"}

func knownMember(name string) bool {
	if slices.Contains(memberRe, name) {
		return true
	}
	if rest, ok := strings.CutPrefix(name, "databases/"); ok {
		srv, db, ok := strings.Cut(strings.TrimSuffix(rest, ".sql.gz"), "-")
		return ok && strings.HasSuffix(rest, ".sql.gz") && (srv == database.MySQL || srv == database.PostgreSQL) && database.ValidateDatabaseName(db) == nil
	}
	if rest, ok := strings.CutPrefix(name, "laravel-"); ok {
		return strings.HasSuffix(rest, ".tar") && len(rest) <= 8
	}
	return false
}

func dumpMember(server, name string) string { return "databases/" + server + "-" + name + ".sql.gz" }

func (s *CreateSpec) validate() error {
	if err := validateKey("backup", s.Key); err != nil {
		return err
	}
	if s.Run != "" {
		if err := validateKey("run", s.Run); err != nil {
			return err
		}
	}
	if s.Scope != "server" && s.Scope != "site" {
		return invalid("scope must be server or site")
	}
	if s.Base != "" {
		if err := validateKey("base", s.Base); err != nil {
			return err
		}
	}
	if len(s.Items) == 0 {
		return invalid("there is nothing to back up")
	}
	seen := map[string]bool{}
	for _, it := range s.Items {
		if err := it.validate(); err != nil {
			return err
		}
		if seen[it.Name] {
			return invalid("%s is listed twice", it.Name)
		}
		seen[it.Name] = true
	}
	if s.Target != nil {
		if err := s.Target.validate(); err != nil {
			return err
		}
	}
	if len(s.Passphrase) > 0 && len(s.Passphrase) < 12 {
		return invalid("the encryption passphrase must be at least 12 characters")
	}
	for _, e := range s.Exclude {
		if !excluRe.MatchString(e) || strings.HasPrefix(e, "-") {
			return invalid("exclude pattern %q is not valid", e)
		}
	}
	return nil
}

func (it ItemSpec) validate() error {
	if it.Name == "panel" {
		if it.Site != nil {
			return invalid("the panel archive has no site")
		}
		for member, id := range it.Uploads {
			if member != "panel.sql.gz" && member != "panel.env" {
				return invalid("upload %q is not part of a panel backup", member)
			}
			if err := validateKey("upload", id); err != nil {
				return err
			}
		}
		return nil
	}
	if it.Site == nil {
		return invalid("%s: a site archive needs its site", it.Name)
	}
	if err := it.Site.validate(); err != nil {
		return err
	}
	if it.Name != it.Site.Domain {
		return invalid("archive %s must be named after its site", it.Name)
	}
	if len(it.Uploads) > 0 {
		return invalid("uploads belong to the panel archive")
	}
	for _, d := range it.Databases {
		if err := (database.DatabaseSpec{Server: d.Server, Name: d.Name}).Validate(); err != nil {
			return err
		}
	}
	for _, u := range it.DatabaseUsers {
		if u.Server != database.MySQL && u.Server != database.PostgreSQL {
			return invalid("database server must be mysql or postgresql")
		}
		if err := database.ValidateUserName(u.Name); err != nil {
			return err
		}
	}
	for _, c := range it.Certificates {
		if err := cert.ValidateName(c); err != nil {
			return err
		}
	}
	for _, l := range it.Laravel {
		if l.Domain != it.Site.Domain || l.User != it.Site.User {
			return invalid("the Laravel application must be the site's")
		}
	}
	if len(it.Meta) > 4<<20 {
		return invalid("the site description is too big")
	}
	return nil
}

// Create 创建备份并发送到目标。
func (m *Manager) Create(ctx context.Context, spec CreateSpec) (res CreateResult, err error) {
	if err := spec.validate(); err != nil {
		return CreateResult{}, err
	}
	release, err := m.acquire(ctx)
	if err != nil {
		return CreateResult{}, err
	}
	defer release()
	ctx, cancel := context.WithTimeout(ctx, opTimeout)
	defer cancel()
	started := m.now()
	log, closeLog := m.logger(spec.Run)
	defer closeLog()
	defer func() {
		if err != nil {
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Backup failed: %s", err))
			err = opError(err)
		}
	}()
	if err := m.dirs(); err != nil {
		return CreateResult{}, err
	}
	dir := m.h.Path(setDir(spec.Key))
	if err := os.Mkdir(dir, 0o700); err != nil {
		if errors.Is(err, os.ErrExist) {
			return CreateResult{}, invalid("backup %s exists already", spec.Key)
		}
		return CreateResult{}, err
	}
	kind := i18n.T(ctx, map[bool]string{true: "incremental", false: "full"}[spec.Incremental])
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Backup started (%s, %d archives) · %s", kind, len(spec.Items), started.Format("2006-01-02 15:04")))

	res = CreateResult{Key: spec.Key, Local: true}
	failed := 0
	for _, it := range spec.Items {
		if ctx.Err() != nil {
			return CreateResult{}, errors.New("the backup took too long and was stopped")
		}
		ir := m.item(ctx, spec, it, log)
		if ir.Error != "" {
			failed++
			fmt.Fprintf(log, "✗ %s: %s\n", it.Name, ir.Error)
		} else {
			fmt.Fprintf(log, "✓ %s: %s\n", it.Name, humanSize(ir.Size))
		}
		res.Size += ir.Size
		res.Items = append(res.Items, ir)
	}
	if failed == len(spec.Items) {
		_ = os.RemoveAll(dir)
		return CreateResult{}, fmt.Errorf("no archive could be taken: %s", res.Items[0].Error)
	}
	desc := Descriptor{Version: 1, Key: spec.Key, Server: spec.Server, Scope: spec.Scope, Created: started.UTC(), Incremental: spec.Incremental, Base: spec.Base, Items: res.Items}
	if spec.Target != nil {
		res.Encrypted = spec.Passphrase != ""
		desc.Encrypted = res.Encrypted
		if err := m.upload(ctx, spec, desc, log); err != nil {
			res.RemoteError = err.Error()
			fmt.Fprintf(log, "✗ %s\n", i18n.T(ctx, "Could not send to the remote destination, the local copy was kept: %s", err))
		} else {
			res.Remote = true
		}
	}
	if err := writeJSON(filepath.Join(dir, "backup.json"), desc); err != nil {
		return CreateResult{}, err
	}
	if res.Remote && !spec.KeepLocal {
		_ = os.RemoveAll(dir)
		res.Local = false
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Local copy deleted (the backup is at the remote destination)"))
	}
	res.Seconds = int(m.now().Sub(started).Seconds())
	fmt.Fprintf(log, "✓ %s\n", i18n.T(ctx, "Backup finished: %s, %s", humanSize(res.Size), (time.Duration(res.Seconds)*time.Second).String()))
	return res, nil
}

func writeJSON(file string, v any) error {
	b, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(file, b, 0o600)
}

// item 创建一个归档。错误会记录在结果中，因此整机备份中的其他归档仍会
// 继续创建。
func (m *Manager) item(ctx context.Context, spec CreateSpec, it ItemSpec, log io.Writer) ItemResult {
	ir := ItemResult{Name: it.Name, Parts: map[string]int64{}, Skipped: map[string]string{}, Incremental: []string{}, Warnings: []string{}}
	tmp := m.h.Path(setDir(spec.Key) + "/." + it.Name + ".parts")
	_ = os.RemoveAll(tmp)
	if err := os.MkdirAll(tmp+"/databases", 0o700); err != nil {
		ir.Error = err.Error()
		return ir
	}
	defer os.RemoveAll(tmp)
	man := Manifest{Version: 1, Name: it.Name, Key: spec.Key, Server: spec.Server, Created: m.now().UTC(), Base: spec.Base, Parts: ir.Parts}
	var pending []func() error
	var err error
	if it.Name == "panel" {
		man.Kind = "panel"
		fmt.Fprintln(log, "▸ "+i18n.T(ctx, "Panel configuration"))
		err = m.panelParts(ctx, it, tmp, &ir)
	} else {
		man.Kind = "site"
		man.User = it.Site.User
		fmt.Fprintf(log, "▸ %s\n", it.Name)
		pending, err = m.siteParts(ctx, spec, it, tmp, &ir, &man, log)
	}
	if err != nil {
		ir.Error = err.Error()
		return ir
	}
	man.Incremental = ir.Incremental
	if err := writeJSON(filepath.Join(tmp, "manifest.json"), man); err != nil {
		ir.Error = err.Error()
		return ir
	}
	out := m.h.Path(archivePath(spec.Key, it.Name))
	if err := packDir(out+".part", tmp); err != nil {
		os.Remove(out + ".part")
		ir.Error = err.Error()
		return ir
	}
	if err := os.Rename(out+".part", out); err != nil {
		ir.Error = err.Error()
		return ir
	}
	if fi, err := os.Stat(out); err == nil {
		ir.Size = fi.Size()
	}
	// 只有归档安全写入后，链条才会推进。
	for _, f := range pending {
		if err := f(); err != nil {
			ir.Warnings = append(ir.Warnings, "the incremental state was not saved: "+err.Error())
		}
	}
	return ir
}

// siteParts 将站点的各部分写入 tmp。它返回归档写入后需要执行的操作
//（保存增量状态）。
func (m *Manager) siteParts(ctx context.Context, spec CreateSpec, it ItemSpec, tmp string, ir *ItemResult, man *Manifest, log io.Writer) ([]func() error, error) {
	s := *it.Site
	var pending []func() error
	if len(it.Meta) > 0 {
		if !json.Valid(it.Meta) {
			return nil, invalid("the site description is not JSON")
		}
		if err := os.WriteFile(filepath.Join(tmp, "site.json"), it.Meta, 0o600); err != nil {
			return nil, err
		}
	}
	// 账户已不存在的站点（迁移中途停止、删除在账户被移除后中断）没有
	// 任何人有权读取的文件；它的其他内容仍会备份。
	account, err := m.h.LookupUser(s.User)
	noAccount := errors.Is(err, host.ErrUserNotFound)
	if err != nil && !noAccount {
		return nil, fmt.Errorf("account %s: %w", s.User, err)
	}

	// 文件。
	switch {
	case noAccount:
		ir.Skipped["files"] = i18n.T(ctx, "the system account (%s) is not on the server", s.User)
		fmt.Fprintf(log, "  ⚠ %s\n", i18n.T(ctx, "The system account (%s) is not on the server; no files were backed up", s.User))
	case !m.isDir(s.webDir()):
		ir.Skipped["files"] = "site directory missing"
	default:
		excludes := make([]string, 0, len(spec.Exclude))
		for _, e := range spec.Exclude {
			excludes = append(excludes, "--exclude="+e)
		}
		fmt.Fprintln(log, "  "+i18n.T(ctx, "Archiving files"))
		commit, incr, warns, err := m.tarAs(ctx, account, "files", s.Domain, spec, s.webDir(), excludes, filepath.Join(tmp, "files.tar.gz"))
		if err != nil {
			return nil, fmt.Errorf("files: %w", err)
		}
		if incr {
			ir.Incremental = append(ir.Incremental, "files")
		}
		ir.Warnings = append(ir.Warnings, warns...)
		for _, w := range warns {
			fmt.Fprintf(log, "  ⚠ %s\n", w)
		}
		if commit != nil {
			pending = append(pending, commit)
		}
		ir.Parts["files"] = fileSize(filepath.Join(tmp, "files.tar.gz"))
	}
	if it.Home && !noAccount {
		fmt.Fprintln(log, "  "+i18n.T(ctx, "Archiving the account's other files"))
		_, _, warns, err := m.tarAs(ctx, account, "", s.Domain, CreateSpec{}, s.home(),
			[]string{"--exclude=./web", "--exclude=./tmp", "--exclude=./.cache"}, filepath.Join(tmp, "home.tar.gz"))
		if err != nil {
			return nil, fmt.Errorf("home: %w", err)
		}
		ir.Warnings = append(ir.Warnings, warns...)
		for _, w := range warns {
			fmt.Fprintf(log, "  ⚠ %s\n", w)
		}
		ir.Parts["home"] = fileSize(filepath.Join(tmp, "home.tar.gz"))
	}

	// 数据库。
	for _, d := range it.Databases {
		fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "Database dump: %s", d.Name))
		if err := m.dumpDatabase(ctx, d, filepath.Join(tmp, dumpMember(d.Server, d.Name))); err != nil {
			if errors.Is(err, database.ErrNotInstalled) {
				ir.Skipped["database:"+d.Name] = i18n.T(ctx, "the database server is not installed")
				continue
			}
			return nil, fmt.Errorf("database %s: %w", d.Name, err)
		}
		man.Databases = append(man.Databases, d)
		ir.Parts["databases"] += fileSize(filepath.Join(tmp, dumpMember(d.Server, d.Name)))
	}
	if len(it.DatabaseUsers) > 0 {
		users, err := m.db.ExportUsers(ctx, it.DatabaseUsers)
		if err != nil {
			return nil, fmt.Errorf("database users: %w", err)
		}
		if err := writeJSON(filepath.Join(tmp, "database-users.json"), users); err != nil {
			return nil, err
		}
	}

	// 邮件。
	if it.Mail {
		dir := vmailDir + "/" + s.Domain
		vmail, err := m.h.LookupUser(vmailUser)
		switch {
		case err != nil || !m.isDir(dir):
			ir.Skipped["mail"] = i18n.T(ctx, "no mail is stored for this domain")
		default:
			fmt.Fprintln(log, "  "+i18n.T(ctx, "Archiving mailboxes"))
			commit, incr, warns, err := m.tarAs(ctx, vmail, "mail", s.Domain, spec, dir, nil, filepath.Join(tmp, "mail.tar.gz"))
			if err != nil {
				return nil, fmt.Errorf("mail: %w", err)
			}
			if incr {
				ir.Incremental = append(ir.Incremental, "mail")
			}
			ir.Warnings = append(ir.Warnings, warns...)
			for _, w := range warns {
				fmt.Fprintf(log, "  ⚠ %s\n", w)
			}
			if commit != nil {
				pending = append(pending, commit)
			}
			ir.Parts["mail"] = fileSize(filepath.Join(tmp, "mail.tar.gz"))
		}
	}

	// 证书。
	if len(it.Certificates) > 0 {
		var certs []certFile
		for _, name := range it.Certificates {
			full, key := cert.Files(name)
			c, err1 := os.ReadFile(m.h.Path(full))
			k, err2 := os.ReadFile(m.h.Path(key))
			if err1 != nil || err2 != nil {
				ir.Skipped["certificate:"+name] = "the certificate is not on the server"
				continue
			}
			certs = append(certs, certFile{Name: name, Certificate: string(c), PrivateKey: string(k)})
		}
		if len(certs) > 0 {
			if err := writeJSON(filepath.Join(tmp, "certificates.json"), certs); err != nil {
				return nil, err
			}
			ir.Parts["certificates"] = fileSize(filepath.Join(tmp, "certificates.json"))
		}
	}

	// Cpx 不管理的 Laravel 数据库。
	for i, app := range it.Laravel {
		id := "site-" + spec.Key
		if len(id) > 60 {
			id = id[:60]
		}
		fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "Laravel database backup (%s)", app.Path))
		r, err := m.laravel.Backup(ctx, laravel.BackupSpec{App: app.App, ID: id, Parts: []string{"database"}})
		if err != nil {
			ir.Skipped["laravel"] = err.Error()
			continue
		}
		member := fmt.Sprintf("laravel-%d.tar", i)
		if err := os.Rename(m.h.Path(laravel.BackupFile(app.Domain, id)), filepath.Join(tmp, member)); err != nil {
			return nil, err
		}
		man.Laravel = append(man.Laravel, app.Path)
		ir.Parts["laravel"] += r.Size
	}
	return pending, nil
}

type certFile struct {
	Name        string `json:"name"`
	Certificate string `json:"certificate"`
	PrivateKey  string `json:"private_key"`
}

// panelParts 写入面板归档：面板的数据库和设置（由面板上传）以及
// /etc/cpx 中 agent 的状态。
func (m *Manager) panelParts(ctx context.Context, it ItemSpec, tmp string, ir *ItemResult) error {
	members := make([]string, 0, len(it.Uploads))
	for member := range it.Uploads {
		members = append(members, member)
	}
	sort.Strings(members)
	for _, member := range members {
		src := m.h.Path(uploadsDir + "/" + it.Uploads[member] + ".part")
		if err := os.Rename(src, filepath.Join(tmp, member)); err != nil {
			return fmt.Errorf("%s was not uploaded: %w", member, err)
		}
		ir.Parts[map[string]string{"panel.sql.gz": "database", "panel.env": "settings"}[member]] = fileSize(filepath.Join(tmp, member))
	}
	if m.isDir("/etc/cpx") {
		f, err := os.OpenFile(filepath.Join(tmp, "etc-cpx.tar.gz"), os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
		if err != nil {
			return err
		}
		c := m.slow(host.Command{Name: "tar", Args: []string{"-czf", "-", "--exclude=./backups/known_hosts", "-C", "/etc/cpx", "."}, Stdout: f})
		_, err = m.h.Run(ctx, c)
		f.Close()
		if err != nil {
			return fmt.Errorf("archiving /etc/cpx: %w", err)
		}
		ir.Parts["agent"] = fileSize(filepath.Join(tmp, "etc-cpx.tar.gz"))
	}
	return nil
}

func fileSize(p string) int64 {
	fi, err := os.Stat(p)
	if err != nil {
		return 0
	}
	return fi.Size()
}

func (m *Manager) isDir(abs string) bool {
	fi, err := os.Lstat(m.h.Path(abs))
	return err == nil && fi.IsDir()
}

func (m *Manager) dumpDatabase(ctx context.Context, d DatabaseRef, file string) error {
	f, err := os.OpenFile(file, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	gz := gzip.NewWriter(f)
	if err := m.db.Dump(ctx, d.Server, d.Name, gz); err != nil {
		return err
	}
	if err := gz.Close(); err != nil {
		return err
	}
	return f.Close()
}

// tarAs 以 account 身份将 dir 归档到 file。给定 part 名称时，归档为
// listed-incremental 形式：若要求增量且链条上有已保存的状态则为增量归档，
// 否则为完整归档。返回的 commit 用于保存新状态（仅对链式备份）。warns 会
// 报告 tar 读取时发生变化的文件，以及账户无法读取的文件（例如 root 所有的
// 遗留文件）：tar 会跳过这些文件继续执行，二者都不会导致备份失败。
func (m *Manager) tarAs(ctx context.Context, account host.User, part, domain string, spec CreateSpec, dir string, excludes []string, file string) (commit func() error, incremental bool, warns []string, err error) {
	f, err := os.OpenFile(file, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return nil, false, nil, err
	}
	defer f.Close()
	args := []string{"-czf", "-", "--one-file-system", "--ignore-failed-read"}
	var work, snar, state string
	if part != "" {
		work, err = m.workDir(account)
		if err != nil {
			return nil, false, nil, err
		}
		defer m.removeWork(context.WithoutCancel(ctx), account, work)
		snar = work + "/" + part + ".snar"
		state = stateDir + "/" + domain + "." + part + ".snar"
		if spec.Incremental {
			if prev, err := os.ReadFile(m.h.Path(state)); err == nil {
				if err := os.WriteFile(m.h.Path(snar), prev, 0o600); err != nil {
					return nil, false, nil, err
				}
				if err := m.h.Chown(m.h.Path(snar), account.UID, account.GID); err != nil {
					return nil, false, nil, err
				}
				incremental = true
			}
		}
		if err := m.h.Chown(m.h.Path(work), account.UID, account.GID); err != nil {
			return nil, false, nil, err
		}
		args = append(args, "--listed-incremental="+snar)
	}
	args = append(append(args, excludes...), "-C", dir, ".")
	c := m.slow(host.AsUser(account.Name, host.Command{Name: "tar", Args: args, Stdout: f}))
	out, err := m.h.Run(ctx, c)
	if err != nil {
		if host.ExitCode(err) != 1 {
			return nil, false, nil, fmt.Errorf("tar failed: %s", firstLine(out))
		}
		warns = append(warns, i18n.T(ctx, "some files changed while being read: %s", firstLine(changed(out))))
	}
	if paths := unreadable(out); len(paths) > 0 {
		warns = append(warns, unreadableWarning(ctx, account.Name, paths))
	}
	if err := f.Close(); err != nil {
		return nil, false, nil, err
	}
	if part == "" || !spec.Chain {
		return nil, incremental, warns, nil
	}
	data, err := readOwned(m.h.Path(snar), account.UID, 256<<20)
	if err != nil {
		return nil, incremental, warns, err
	}
	return func() error {
		tmp := m.h.Path(state + ".tmp")
		if err := os.WriteFile(tmp, data, 0o600); err != nil {
			return err
		}
		return os.Rename(tmp, m.h.Path(state))
	}, incremental, warns, nil
}

// unreadable 返回 tar 在 --ignore-failed-read 下跳过的路径（相对于被归档的
// 目录），格式与它在
// "tar: ./a/b: Warning: Cannot open: Permission denied" 中给出的名称一致。
func unreadable(out string) []string {
	var paths []string
	for _, line := range strings.Split(out, "\n") {
		rest, ok := strings.CutPrefix(line, "tar: ")
		if !ok {
			continue
		}
		if i := strings.LastIndex(rest, ": Warning: Cannot "); i > 0 {
			paths = append(paths, rest[:i])
		}
	}
	return paths
}

// changed 返回 tar 的输出，并去掉 unreadable 读取的那些行。
func changed(out string) string {
	var lines []string
	for _, line := range strings.Split(out, "\n") {
		if !strings.Contains(line, ": Warning: Cannot ") {
			lines = append(lines, line)
		}
	}
	return strings.Join(lines, "\n")
}

// unreadableWarning 说明账户无法读取哪些文件，以及如何让下一次备份包含
// 它们。
func unreadableWarning(ctx context.Context, account string, paths []string) string {
	const shown = 3
	list := strings.Join(paths[:min(len(paths), shown)], ", ")
	if len(paths) > shown {
		list += " " + i18n.T(ctx, "and %d more", len(paths)-shown)
	}
	if len(paths) == 1 {
		return i18n.T(ctx, "user %s cannot read a file, so it was left out of the backup; make %s its owner or delete it: %s", account, account, list)
	}
	return i18n.T(ctx, "user %s cannot read %d files, so they were left out of the backup; make %s their owner or delete them: %s", account, len(paths), account, list)
}

// workDir 为 account 创建一个私有临时目录（在通过 Chown 移交前归 root 所有）。
func (m *Manager) workDir(account host.User) (string, error) {
	if err := m.dirs(); err != nil {
		return "", err
	}
	dir := workRoot + "/" + randomHex(12)
	if err := os.Mkdir(m.h.Path(dir), 0o700); err != nil {
		return "", err
	}
	return dir, nil
}

// removeWork 以其账户身份删除临时目录。
func (m *Manager) removeWork(ctx context.Context, account host.User, dir string) {
	_, _ = m.h.Run(ctx, host.AsUser(account.Name, host.Command{Name: "rm", Args: []string{"-rf", "--one-file-system", dir}}))
	_ = os.Remove(m.h.Path(dir))
}

// readOwned 读取账户写入的文件，拒绝符号链接、硬链接以及他人的文件。
func readOwned(path string, uid, limit int) ([]byte, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !fi.Mode().IsRegular() || (ok && (st.Nlink != 1 || (int(st.Uid) != uid && st.Uid != uint32(os.Getuid())))) {
		return nil, errors.New("the snapshot file was replaced")
	}
	if fi.Size() > int64(limit) {
		return nil, errors.New("the snapshot file is too big")
	}
	return io.ReadAll(io.LimitReader(f, int64(limit)))
}

// packDir 将 dir 中的文件（一层子目录）写入一个未压缩的 tar。
func packDir(out, dir string) error {
	var files []string
	err := filepath.WalkDir(dir, func(p string, e os.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if !e.Type().IsRegular() {
			return nil
		}
		rel, _ := filepath.Rel(dir, p)
		files = append(files, filepath.ToSlash(rel))
		return nil
	})
	if err != nil {
		return err
	}
	// manifest.json 放在最前，以便读取方立即找到它。
	sort.Slice(files, func(i, j int) bool {
		if (files[i] == "manifest.json") != (files[j] == "manifest.json") {
			return files[i] == "manifest.json"
		}
		return files[i] < files[j]
	})
	f, err := os.OpenFile(out, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	tw := tar.NewWriter(f)
	for _, name := range files {
		src, err := os.Open(filepath.Join(dir, filepath.FromSlash(name)))
		if err != nil {
			return err
		}
		fi, err := src.Stat()
		if err != nil {
			src.Close()
			return err
		}
		if err := tw.WriteHeader(&tar.Header{Name: name, Mode: 0o600, Size: fi.Size(), ModTime: fi.ModTime(), Typeflag: tar.TypeReg}); err != nil {
			src.Close()
			return err
		}
		_, err = io.Copy(tw, src)
		src.Close()
		if err != nil {
			return err
		}
	}
	if err := tw.Close(); err != nil {
		return err
	}
	return f.Close()
}

// upload 将集合的归档（提供了口令时加密）和 backup.json 发送到目标。
func (m *Manager) upload(ctx context.Context, spec CreateSpec, desc Descriptor, log io.Writer) error {
	t, err := m.target(*spec.Target)
	if err != nil {
		return err
	}
	fmt.Fprintf(log, "▸ %s\n", i18n.T(ctx, "Sending to the remote destination: %s%s", spec.Target.address(), map[bool]string{true: " " + i18n.T(ctx, "(encrypted with AES-256)"), false: ""}[spec.Passphrase != ""]))
	for _, it := range desc.Items {
		if it.Error != "" {
			continue
		}
		local := m.h.Path(archivePath(spec.Key, it.Name))
		name := spec.Key + "/" + it.Name + ".tar"
		send := local
		if spec.Passphrase != "" {
			send = local + ".enc"
			if err := encryptFile(local, send, spec.Passphrase); err != nil {
				return err
			}
			name += ".enc"
		}
		err := t.Put(ctx, name, send)
		if send != local {
			os.Remove(send)
		}
		if err != nil {
			return fmt.Errorf("%s: %w", it.Name, err)
		}
		fmt.Fprintf(log, "  %s\n", i18n.T(ctx, "%s sent", it.Name))
	}
	descFile := m.h.Path(setDir(spec.Key) + "/backup.json.upload")
	if err := writeJSON(descFile, desc); err != nil {
		return err
	}
	defer os.Remove(descFile)
	return t.Put(ctx, spec.Key+"/backup.json", descFile)
}

func encryptFile(src, dst, passphrase string) error {
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()
	out, err := os.OpenFile(dst, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	defer out.Close()
	w, err := newEncryptWriter(out, passphrase)
	if err != nil {
		return err
	}
	if _, err := io.Copy(w, in); err != nil {
		return err
	}
	if err := w.Close(); err != nil {
		return err
	}
	return out.Close()
}
