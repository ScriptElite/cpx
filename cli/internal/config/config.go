// 包 config 保存命令行已登录的面板：每个面板（或每个应用令牌）一个
// 配置文件，以及 --profile 未指定时使用哪一个。
//
// 文件位于 CPX_CONFIG，或用户配置目录（Linux 上为 ~/.config）中的
// cpx/config.json。文件中含有密钥，因此仅为所有者可写（0600）。
package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
)

// Profile 是一个已登录的面板。
type Profile struct {
	// URL 是面板地址，https://panel.example.com:8443。
	URL string `json:"url"`
	// Token 是命令行密钥（sfx_panel_…）或应用令牌（sfx_…）。
	Token string `json:"token"`
	// Fingerprint 固定面板证书的指纹（SHA-256，十六进制），用于电脑尚未信任
	// 该证书的情况，例如面板自签的第一张证书。
	Fingerprint string `json:"fingerprint,omitempty"`
	// Connect 是实际拨号的地址，而非 URL 中的地址（在服务器上：
	// 127.0.0.1:8443）。
	Connect string `json:"connect,omitempty"`
	// Kind 为 "key"（个人）或 "token"（单个应用）。
	Kind string `json:"kind,omitempty"`
	// Name 和 Email 是密钥所代表的个人。
	Name  string `json:"name,omitempty"`
	Email string `json:"email,omitempty"`
	// Account 为 admin、customer、member 或 token。
	Account string `json:"account,omitempty"`
	// App 是令牌所属的应用，或默认的 -a。
	App string `json:"app,omitempty"`
}

// Config 是整个文件。
type Config struct {
	Current  string              `json:"current,omitempty"`
	Profiles map[string]*Profile `json:"profiles"`

	path string
}

// Path 是文件所在位置。
func Path(getenv func(string) string) (string, error) {
	if p := getenv("CPX_CONFIG"); p != "" {
		return p, nil
	}
	dir := getenv("XDG_CONFIG_HOME")
	if dir == "" {
		d, err := os.UserConfigDir()
		if err != nil {
			return "", err
		}
		dir = d
	}
	return filepath.Join(dir, "cpx", "config.json"), nil
}

// Load 读取文件；文件不存在时即为空配置。
func Load(path string) (*Config, error) {
	c := &Config{Profiles: map[string]*Profile{}, path: path}
	data, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return c, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(data, c); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	if c.Profiles == nil {
		c.Profiles = map[string]*Profile{}
	}
	c.path = path
	return c, nil
}

// File 是加载配置时使用的路径。
func (c *Config) File() string { return c.path }

// Save 以原子方式写入文件，且仅所有者可读。
func (c *Config) Save() error {
	if err := os.MkdirAll(filepath.Dir(c.path), 0o700); err != nil {
		return err
	}
	data, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(filepath.Dir(c.path), ".config-*.json")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if err := tmp.Chmod(0o600); err != nil {
		tmp.Close()
		return err
	}
	if _, err := tmp.Write(append(data, '\n')); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), c.path)
}

// Names 按顺序列出配置文件名称。
func (c *Config) Names() []string {
	names := make([]string, 0, len(c.Profiles))
	for n := range c.Profiles {
		names = append(names, n)
	}
	sort.Strings(names)
	return names
}

// Get 返回名为 name 的配置文件，name 为 "" 时返回当前配置。
func (c *Config) Get(name string) (string, *Profile) {
	if name == "" {
		name = c.Current
		if name == "" && len(c.Profiles) == 1 {
			name = c.Names()[0]
		}
	}
	return name, c.Profiles[name]
}

// Put 将 p 保存为 name，并将其设为当前配置。
func (c *Config) Put(name string, p *Profile) {
	c.Profiles[name] = p
	c.Current = name
}

// Remove 删除 name；若删的是当前配置，则切换到另一个（如有）。
func (c *Config) Remove(name string) {
	delete(c.Profiles, name)
	if c.Current == name {
		c.Current = ""
		if names := c.Names(); len(names) > 0 {
			c.Current = names[0]
		}
	}
}
