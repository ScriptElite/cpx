package database

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"hash/fnv"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
)

// simEngine 在演练中替代数据库服务器：数据库和用户保存在
// 主机根目录下的 JSON 文件中，大小为编造值（但保持稳定），
// 以便面板有内容可展示。
type simEngine struct {
	h      host.Host
	server string
}

type simData struct {
	Databases []string            `json:"databases"`
	Users     map[string][]string `json:"users"`
	Sessions  []string            `json:"sessions"`
	// ReadOnly 在升级期间阻止客户写入时设置。
	ReadOnly bool `json:"read_only,omitempty"`
	// Rows 覆盖数据库各表被编造的行数。
	Rows map[string]map[string]int64 `json:"rows,omitempty"`
	// Extensions 列出各数据库中已创建的扩展；InUse
	// （"<database>/<extension>"）是列所依赖的扩展。
	Extensions map[string][]string `json:"extensions,omitempty"`
	InUse      []string            `json:"in_use,omitempty"`
}

func (e *simEngine) file() string {
	return e.h.Path("/var/lib/cpx-sim/databases-" + e.server + ".json")
}

func (e *simEngine) load() (*simData, error) {
	d := &simData{Users: map[string][]string{}}
	data, err := os.ReadFile(e.file())
	if errors.Is(err, os.ErrNotExist) {
		return d, nil
	}
	if err != nil {
		return nil, err
	}
	err = json.Unmarshal(data, d)
	if d.Users == nil {
		d.Users = map[string][]string{}
	}
	return d, err
}

func (e *simEngine) save(d *simData) error {
	if err := os.MkdirAll(filepath.Dir(e.file()), 0o755); err != nil {
		return err
	}
	data, _ := json.MarshalIndent(d, "", "  ")
	return os.WriteFile(e.file(), data, 0o600)
}

func (e *simEngine) version(context.Context) (string, error) {
	if e.server == PostgreSQL {
		m := &Manager{h: e.h}
		if v := m.pgMainVersion(); v != "16" && v != "" {
			return v + ".1", nil
		}
		return "16.10", nil
	}
	// MySQL 和 MariaDB 运行其软件源的主版本（Ubuntu 自带的
	// 则没有软件源版本）。
	if _, err := os.Stat(e.h.Path(products[MariaDB].marker)); err == nil {
		if b, err := os.ReadFile(e.h.Path("/etc/apt/sources.list.d/cpx-mariadb.sources")); err == nil {
			if m := simMariaDBRe.FindSubmatch(b); m != nil {
				return string(m[1]) + ".3-MariaDB-ubu2404", nil
			}
		}
		return "10.11.13-MariaDB-0ubuntu0.24.04.1", nil
	}
	if b, err := os.ReadFile(e.h.Path("/etc/apt/sources.list.d/cpx-mysql.sources")); err == nil {
		if m := simMySQLRe.FindSubmatch(b); m != nil {
			return string(m[1]) + ".6", nil
		}
	}
	return "8.0.46", nil
}

var (
	simMariaDBRe = regexp.MustCompile(`mariadb-server/([0-9.]+)/repo`)
	simMySQLRe   = regexp.MustCompile(`Components: mysql-([0-9.]+)-lts`)
)

// SimVersion 是演练中数据库服务器的软件包版本，
// 若为模拟器初始版本则返回 ""。
func SimVersion(h host.Host, product string) string {
	e := &simEngine{h: h, server: MySQL}
	v, _ := e.version(context.Background())
	switch {
	case product == MySQL && v != "8.0.46":
		return v + "-1ubuntu24.04"
	case product == MariaDB && !strings.HasPrefix(v, "10.11."):
		return "1:" + strings.TrimSuffix(v, "-MariaDB-ubu2404") + "+maria~ubu2404"
	}
	return ""
}

func (e *simEngine) rowCounts(_ context.Context, db string) (map[string]int64, error) {
	d, err := e.load()
	if err != nil {
		return nil, err
	}
	if !slices.Contains(d.Databases, db) {
		return nil, fmt.Errorf("database %s does not exist", db)
	}
	if rows, ok := d.Rows[db]; ok {
		return rows, nil
	}
	n := simSize(db) >> 20
	return map[string]int64{"users": n % 997, "orders": n * 7 % 4999}, nil
}

func (e *simEngine) maintenance(_ context.Context, on bool) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	d.ReadOnly = on && e.server == MySQL
	return e.save(d)
}

func (e *simEngine) createDatabase(_ context.Context, name string) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	if !slices.Contains(d.Databases, name) {
		d.Databases = append(d.Databases, name)
	}
	return e.save(d)
}

func (e *simEngine) dropDatabase(_ context.Context, name string) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	d.Databases = slices.DeleteFunc(d.Databases, func(n string) bool { return n == name })
	return e.save(d)
}

func (e *simEngine) dump(_ context.Context, name string, w io.Writer, _ func(host.Command) host.Command) error {
	_, err := fmt.Fprintf(w, "-- Cpx dry run: dump of %s\n", name)
	return err
}

func (e *simEngine) applyUser(_ context.Context, name, password string, hosts []string, grants []Grant, _ *userState) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	if _, ok := d.Users[name]; !ok && password == "" {
		return invalid("a password is required for the new user %s", name)
	}
	for _, g := range grants {
		if !slices.Contains(d.Databases, g.Database) {
			return invalid("database %s does not exist", g.Database)
		}
	}
	d.Users[name] = append([]string{}, hosts...)
	return e.save(d)
}

func (e *simEngine) dropUser(_ context.Context, name string, _ userState) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	delete(d.Users, name)
	return e.save(d)
}

// simSize 为数据库编造 1 到 3200 MB 之间的大小。
func simSize(name string) int64 {
	f := fnv.New32a()
	_, _ = f.Write([]byte(name))
	return int64(1+f.Sum32()%3200) << 20
}

func (e *simEngine) list(context.Context) (Listing, error) {
	d, err := e.load()
	if err != nil {
		return Listing{}, err
	}
	l := Listing{Databases: []DatabaseInfo{}, Users: []UserInfo{}}
	for _, n := range d.Databases {
		l.Databases = append(l.Databases, DatabaseInfo{Name: n, Size: simSize(n), Tables: int(simSize(n)>>20) % 60})
	}
	for n, hosts := range d.Users {
		l.Users = append(l.Users, UserInfo{Name: n, Hosts: hosts})
	}
	sort.Slice(l.Users, func(i, j int) bool { return l.Users[i].Name < l.Users[j].Name })
	return l, nil
}

func (e *simEngine) createSession(_ context.Context, user, _, database string, _ time.Time) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	if !slices.Contains(d.Databases, database) {
		return invalid("database %s does not exist", database)
	}
	d.Sessions = append(d.Sessions, user)
	return e.save(d)
}

func (e *simEngine) dropSession(_ context.Context, user, _ string) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	d.Sessions = slices.DeleteFunc(d.Sessions, func(n string) bool { return n == user })
	return e.save(d)
}

func (e *simEngine) hasDatabase(_ context.Context, db string) (bool, error) {
	d, err := e.load()
	return err == nil && slices.Contains(d.Databases, db), err
}

func (e *simEngine) extensions(_ context.Context, db string) (map[string]string, error) {
	d, err := e.load()
	if err != nil {
		return nil, err
	}
	exts := map[string]string{"plpgsql": "1.0"}
	for _, name := range d.Extensions[db] {
		exts[name] = simExtensionVersion
	}
	return exts, nil
}

// simExtensionVersion 是模拟扩展创建时使用的版本。
const simExtensionVersion = "0.8.1"

func (e *simEngine) createExtension(_ context.Context, db, name string) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	if d.Extensions == nil {
		d.Extensions = map[string][]string{}
	}
	if !slices.Contains(d.Extensions[db], name) {
		d.Extensions[db] = append(d.Extensions[db], name)
	}
	return e.save(d)
}

// 当数据库出现在 InUse 中时，dropExtension 会拒绝操作。
func (e *simEngine) dropExtension(_ context.Context, db, name string) error {
	d, err := e.load()
	if err != nil {
		return err
	}
	if slices.Contains(d.InUse, db+"/"+name) {
		return errInUse
	}
	if d.Extensions == nil {
		return nil
	}
	d.Extensions[db] = slices.DeleteFunc(d.Extensions[db], func(n string) bool { return n == name })
	return e.save(d)
}
