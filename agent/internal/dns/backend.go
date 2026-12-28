package dns

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Zone 是 DNS 服务器所持有的一个区域。
type Zone struct {
	Name   string // 绝对名称，带结尾点。
	Serial int64
	RRSets []RRSet
	// Kind 是 Native（不发 NOTIFY）、Master（向从服务器发 NOTIFY）
	// 或 Producer（目录区域）。
	Kind string
	// Catalog 是列出此区域的目录区域（如有）。
	Catalog    string
	NSEC3Param string
	SOAEdit    string
	// DNSSEC 为真表示该区域有活动密钥。
	DNSSEC bool
}

// ZoneOptions 是区域除记录之外的设置；nil 字段保持
// 原样。
type ZoneOptions struct {
	Kind       *string
	Catalog    *string
	NSEC3Param *string
	SOAEdit    *string
}

// Key 是区域的 DNSSEC 签名密钥。
type Key struct {
	ID        int
	Active    bool
	Published bool
	Flags     int
	Algorithm string
	// DNSKEY 是记录内容："257 3 13 <public key>"。
	DNSKEY string
	// DS 是给父区域的 DS 记录内容，每个摘要一条。
	DS []string
}

// Change 替换（Records 非空）或删除（Delete）一个记录集。
type Change struct {
	RRSet
	Delete bool
}

// Backend 是 DNS 服务器的区域存储。每次调用都是原子的：被拒绝的
// 更改会让区域保持原样。
type Backend interface {
	// Version 返回服务器版本；服务器宕机时会失败。
	Version(ctx context.Context) (string, error)
	// Zone 返回区域，不存在时返回 nil。
	Zone(ctx context.Context, name string) (*Zone, error)
	// CreateZone 添加一个带给定记录集的区域。
	CreateZone(ctx context.Context, name string, sets []RRSet) error
	// PatchZone 将更改应用到现有区域。
	PatchZone(ctx context.Context, name string, changes []Change) error
	// DeleteZone 删除区域；区域不存在不算错误。
	DeleteZone(ctx context.Context, name string) error
	// Zones 列出所有区域，不含记录。
	Zones(ctx context.Context) ([]Zone, error)
	// SetZoneOptions 更改区域的 kind、catalog 或 DNSSEC 设置。
	SetZoneOptions(ctx context.Context, name string, o ZoneOptions) error
	// Keys 列出区域的 DNSSEC 密钥。
	Keys(ctx context.Context, zone string) ([]Key, error)
	// PrivateKey 以 PowerDNS 的格式返回密钥的私有部分。
	PrivateKey(ctx context.Context, zone string, id int) (string, error)
	// AddKey 添加一个活动的组合签名密钥：给定的私钥，
	// 为空时则新建 ECDSA P-256 密钥。
	AddKey(ctx context.Context, zone, private string) (Key, error)
	// SetKeyActive 打开或关闭密钥的签名与发布。
	SetKeyActive(ctx context.Context, zone string, id int, active bool) error
	// Rectify 使区域的 DNSSEC 排序数据保持最新。
	Rectify(ctx context.Context, zone string) error
	// Notify 告知区域的从服务器该区域已更改。
	Notify(ctx context.Context, zone string) error
	// FlushCache 丢弃该区域的缓存应答。
	FlushCache(ctx context.Context, zone string) error
}

// APIConfig 说明如何访问 PowerDNS HTTP API。
type APIConfig struct {
	URL string // http://127.0.0.1:8081
	Key string
}

// API 通过 HTTP API 与 PowerDNS Authoritative 通信。
type API struct {
	cfg    APIConfig
	client *http.Client
}

// NewAPI 返回一个按 cfg 描述的 API 客户端。
func NewAPI(cfg APIConfig) *API {
	return &API{cfg: cfg, client: &http.Client{Timeout: 15 * time.Second}}
}

type apiRecord struct {
	Content  string `json:"content"`
	Disabled bool   `json:"disabled"`
}

type apiRRSet struct {
	Name       string      `json:"name"`
	Type       string      `json:"type"`
	TTL        int         `json:"ttl,omitempty"`
	ChangeType string      `json:"changetype,omitempty"`
	Records    []apiRecord `json:"records"`
}

type apiZone struct {
	Name        string     `json:"name"`
	Kind        string     `json:"kind,omitempty"`
	Serial      int64      `json:"serial,omitempty"`
	SOAEditAPI  string     `json:"soa_edit_api,omitempty"`
	APIRectify  bool       `json:"api_rectify,omitempty"`
	Nameservers []string   `json:"nameservers"`
	RRSets      []apiRRSet `json:"rrsets"`
	// 只读：区域列表和区域应答额外携带的内容。
	Catalog    string `json:"catalog,omitempty"`
	NSEC3Param string `json:"nsec3param,omitempty"`
	SOAEdit    string `json:"soa_edit,omitempty"`
	DNSSEC     bool   `json:"dnssec,omitempty"`
}

type apiKey struct {
	ID         int      `json:"id,omitempty"`
	KeyType    string   `json:"keytype,omitempty"`
	Active     bool     `json:"active"`
	Published  bool     `json:"published"`
	Flags      int      `json:"flags,omitempty"`
	Algorithm  string   `json:"algorithm,omitempty"`
	DNSKEY     string   `json:"dnskey,omitempty"`
	DS         []string `json:"ds,omitempty"`
	PrivateKey string   `json:"privatekey,omitempty"`
}

func (k apiKey) key() Key {
	return Key{ID: k.ID, Active: k.Active, Published: k.Published, Flags: k.Flags, Algorithm: k.Algorithm, DNSKEY: k.DNSKEY, DS: k.DS}
}

// apiError 是 PowerDNS 返回的非 2xx 应答。
type apiError struct {
	Status  int
	Message string
}

func (e *apiError) Error() string {
	return fmt.Sprintf("PowerDNS answered %d: %s", e.Status, e.Message)
}

func (a *API) do(ctx context.Context, method, path string, body any, out any) error {
	var r io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return err
		}
		r = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, a.cfg.URL+"/api/v1/servers/localhost"+path, r)
	if err != nil {
		return err
	}
	req.Header.Set("X-API-Key", a.cfg.Key)
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := a.client.Do(req)
	if err != nil {
		return fmt.Errorf("PowerDNS API unreachable: %w", err)
	}
	defer resp.Body.Close()
	data, err := io.ReadAll(io.LimitReader(resp.Body, 16<<20))
	if err != nil {
		return err
	}
	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		var e struct {
			Error string `json:"error"`
		}
		msg := strings.TrimSpace(string(data))
		if json.Unmarshal(data, &e) == nil && e.Error != "" {
			msg = e.Error
		}
		return &apiError{Status: resp.StatusCode, Message: msg}
	}
	if out != nil && len(data) > 0 {
		return json.Unmarshal(data, out)
	}
	return nil
}

func zonePath(name string) string { return "/zones/" + url.PathEscape(name) }

// Version 实现 Backend。
func (a *API) Version(ctx context.Context) (string, error) {
	var s struct {
		Version string `json:"version"`
	}
	if err := a.do(ctx, http.MethodGet, "", nil, &s); err != nil {
		return "", err
	}
	return s.Version, nil
}

// Zone 实现 Backend。
func (a *API) Zone(ctx context.Context, name string) (*Zone, error) {
	var z apiZone
	err := a.do(ctx, http.MethodGet, zonePath(name), nil, &z)
	var ae *apiError
	if errors.As(err, &ae) && (ae.Status == http.StatusNotFound || ae.Status == http.StatusUnprocessableEntity && strings.Contains(ae.Message, "Could not find")) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	out := &Zone{Name: z.Name, Serial: z.Serial, Kind: z.Kind, Catalog: z.Catalog, NSEC3Param: z.NSEC3Param, SOAEdit: z.SOAEdit, DNSSEC: z.DNSSEC}
	for _, s := range z.RRSets {
		set := RRSet{Name: s.Name, Type: s.Type, TTL: s.TTL}
		for _, r := range s.Records {
			if !r.Disabled {
				set.Records = append(set.Records, r.Content)
			}
		}
		if len(set.Records) > 0 {
			out.RRSets = append(out.RRSets, set)
		}
	}
	return out, nil
}

func toAPI(s RRSet, changeType string) apiRRSet {
	out := apiRRSet{Name: s.Name, Type: s.Type, TTL: s.TTL, ChangeType: changeType, Records: []apiRecord{}}
	for _, c := range s.Records {
		out.Records = append(out.Records, apiRecord{Content: c})
	}
	return out
}

// CreateZone 实现 Backend。区域以 native 启动（不发 NOTIFY），PowerDNS
// 在每次 API 更改时提升 SOA serial（SOA-EDIT-API DEFAULT），
// 并在每次更改时保持已签名区域的排序数据正确（API-RECTIFY）。
func (a *API) CreateZone(ctx context.Context, name string, sets []RRSet) error {
	z := apiZone{Name: name, Kind: "Native", SOAEditAPI: "DEFAULT", APIRectify: true, Nameservers: []string{}}
	for _, s := range sets {
		z.RRSets = append(z.RRSets, toAPI(s, ""))
	}
	return a.do(ctx, http.MethodPost, "/zones", z, nil)
}

// PatchZone 实现 Backend。
func (a *API) PatchZone(ctx context.Context, name string, changes []Change) error {
	body := struct {
		RRSets []apiRRSet `json:"rrsets"`
	}{}
	for _, c := range changes {
		if c.Delete {
			body.RRSets = append(body.RRSets, apiRRSet{Name: c.Name, Type: c.Type, ChangeType: "DELETE", Records: []apiRecord{}})
		} else {
			body.RRSets = append(body.RRSets, toAPI(c.RRSet, "REPLACE"))
		}
	}
	return a.do(ctx, http.MethodPatch, zonePath(name), body, nil)
}

// DeleteZone 实现 Backend。
func (a *API) DeleteZone(ctx context.Context, name string) error {
	err := a.do(ctx, http.MethodDelete, zonePath(name), nil, nil)
	var ae *apiError
	if errors.As(err, &ae) && (ae.Status == http.StatusNotFound || ae.Status == http.StatusUnprocessableEntity) {
		return nil
	}
	return err
}

// Zones 实现 Backend。
func (a *API) Zones(ctx context.Context) ([]Zone, error) {
	var list []apiZone
	if err := a.do(ctx, http.MethodGet, "/zones", nil, &list); err != nil {
		return nil, err
	}
	out := make([]Zone, 0, len(list))
	for _, z := range list {
		out = append(out, Zone{Name: z.Name, Serial: z.Serial, Kind: z.Kind, Catalog: z.Catalog, DNSSEC: z.DNSSEC})
	}
	return out, nil
}

// SetZoneOptions 实现 Backend。
func (a *API) SetZoneOptions(ctx context.Context, name string, o ZoneOptions) error {
	body := map[string]any{}
	for k, v := range map[string]*string{"kind": o.Kind, "catalog": o.Catalog, "nsec3param": o.NSEC3Param, "soa_edit": o.SOAEdit} {
		if v != nil {
			body[k] = *v
		}
	}
	if len(body) == 0 {
		return nil
	}
	if o.NSEC3Param != nil {
		body["api_rectify"] = true
	}
	return a.do(ctx, http.MethodPut, zonePath(name), body, nil)
}

// Keys 实现 Backend。
func (a *API) Keys(ctx context.Context, zone string) ([]Key, error) {
	var list []apiKey
	if err := a.do(ctx, http.MethodGet, zonePath(zone)+"/cryptokeys", nil, &list); err != nil {
		return nil, err
	}
	out := make([]Key, 0, len(list))
	for _, k := range list {
		out = append(out, k.key())
	}
	sort.Slice(out, func(i, j int) bool { return out[i].ID < out[j].ID })
	return out, nil
}

// PrivateKey 实现 Backend。
func (a *API) PrivateKey(ctx context.Context, zone string, id int) (string, error) {
	var k apiKey
	if err := a.do(ctx, http.MethodGet, zonePath(zone)+"/cryptokeys/"+strconv.Itoa(id), nil, &k); err != nil {
		return "", err
	}
	return k.PrivateKey, nil
}

// AddKey 实现 Backend。
func (a *API) AddKey(ctx context.Context, zone, private string) (Key, error) {
	req := apiKey{KeyType: "csk", Active: true, Published: true}
	if private == "" {
		req.Algorithm = "ECDSAP256SHA256"
	} else {
		req.PrivateKey = private
	}
	var k apiKey
	if err := a.do(ctx, http.MethodPost, zonePath(zone)+"/cryptokeys", req, &k); err != nil {
		return Key{}, err
	}
	return k.key(), nil
}

// SetKeyActive 实现 Backend。
func (a *API) SetKeyActive(ctx context.Context, zone string, id int, active bool) error {
	return a.do(ctx, http.MethodPut, zonePath(zone)+"/cryptokeys/"+strconv.Itoa(id), apiKey{Active: active, Published: active}, nil)
}

// Rectify 实现 Backend。
func (a *API) Rectify(ctx context.Context, zone string) error {
	return a.do(ctx, http.MethodPut, zonePath(zone)+"/rectify", nil, nil)
}

// Notify 实现 Backend。
func (a *API) Notify(ctx context.Context, zone string) error {
	return a.do(ctx, http.MethodPut, zonePath(zone)+"/notify", nil, nil)
}

// FlushCache 实现 Backend。
func (a *API) FlushCache(ctx context.Context, zone string) error {
	return a.do(ctx, http.MethodPut, "/cache/flush?domain="+url.QueryEscape(zone), nil, nil)
}

// Memory 是用于测试和试运行的内存 Backend。与带 SOA-EDIT-API 的 PowerDNS
// 一样，它在每次更改时提升 serial。
type Memory struct {
	// Fail 若设置，会在每次更改之前被调用。
	Fail func(op, zone string) error

	mu    sync.Mutex
	zones map[string]*Zone
	keys  map[string][]memKey
	// Notified 统计每个区域已发送的 NOTIFY 次数。
	Notified map[string]int
	lastKey  int
}

type memKey struct {
	Key
	private string
}

// NewMemory 返回一个空的 Memory 后端。
func NewMemory() *Memory {
	return &Memory{zones: map[string]*Zone{}, keys: map[string][]memKey{}, Notified: map[string]int{}}
}

// Version 实现 Backend。
func (m *Memory) Version(context.Context) (string, error) { return "simulated", nil }

// ZoneNames 列出所持有的区域名称。
func (m *Memory) ZoneNames() []string {
	m.mu.Lock()
	defer m.mu.Unlock()
	var out []string
	for n := range m.zones {
		out = append(out, n)
	}
	sort.Strings(out)
	return out
}

// Zone 实现 Backend。
func (m *Memory) Zone(_ context.Context, name string) (*Zone, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	z := m.zones[name]
	if z == nil {
		return nil, nil
	}
	c := *z
	c.RRSets = nil
	c.DNSSEC = m.signed(name)
	for _, s := range z.RRSets {
		s.Records = append([]string(nil), s.Records...)
		c.RRSets = append(c.RRSets, s)
	}
	return &c, nil
}

// CreateZone 实现 Backend。
func (m *Memory) CreateZone(_ context.Context, name string, sets []RRSet) error {
	if err := m.fail("create", name); err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.zones[name] != nil {
		return &apiError{Status: http.StatusConflict, Message: "Domain '" + name + "' already exists"}
	}
	z := &Zone{Name: name, Serial: 2026010101, Kind: "Native"}
	z.RRSets = append(z.RRSets, sets...)
	m.setSerial(z)
	m.zones[name] = z
	return nil
}

// PatchZone 实现 Backend。
func (m *Memory) PatchZone(_ context.Context, name string, changes []Change) error {
	if err := m.fail("patch", name); err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	z := m.zones[name]
	if z == nil {
		return &apiError{Status: http.StatusNotFound, Message: "Not Found"}
	}
	for _, c := range changes {
		kept := z.RRSets[:0]
		for _, s := range z.RRSets {
			if s.key() != c.key() {
				kept = append(kept, s)
			}
		}
		z.RRSets = kept
		if !c.Delete {
			z.RRSets = append(z.RRSets, c.RRSet)
		}
	}
	z.Serial++
	m.setSerial(z)
	return nil
}

// DeleteZone 实现 Backend。
func (m *Memory) DeleteZone(_ context.Context, name string) error {
	if err := m.fail("delete", name); err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	delete(m.zones, name)
	delete(m.keys, name)
	return nil
}

// Zones 实现 Backend。
func (m *Memory) Zones(context.Context) ([]Zone, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := []Zone{}
	for _, z := range m.zones {
		out = append(out, Zone{Name: z.Name, Serial: z.Serial, Kind: z.Kind, Catalog: z.Catalog, DNSSEC: m.signed(z.Name)})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, nil
}

// SetZoneOptions 实现 Backend。
func (m *Memory) SetZoneOptions(_ context.Context, name string, o ZoneOptions) error {
	if err := m.fail("options", name); err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	z := m.zones[name]
	if z == nil {
		return &apiError{Status: http.StatusNotFound, Message: "Not Found"}
	}
	if o.Kind != nil {
		z.Kind = *o.Kind
	}
	if o.Catalog != nil {
		if *o.Catalog != "" && (m.zones[*o.Catalog] == nil || m.zones[*o.Catalog].Kind != "Producer") {
			return &apiError{Status: http.StatusUnprocessableEntity, Message: "catalog zone does not exist"}
		}
		z.Catalog = *o.Catalog
	}
	if o.NSEC3Param != nil {
		z.NSEC3Param = *o.NSEC3Param
	}
	if o.SOAEdit != nil {
		z.SOAEdit = *o.SOAEdit
	}
	return nil
}

// Keys 实现 Backend。
func (m *Memory) Keys(_ context.Context, zone string) ([]Key, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.zones[zone] == nil {
		return nil, &apiError{Status: http.StatusNotFound, Message: "Not Found"}
	}
	out := []Key{}
	for _, k := range m.keys[zone] {
		out = append(out, k.Key)
	}
	return out, nil
}

// PrivateKey 实现 Backend。
func (m *Memory) PrivateKey(_ context.Context, zone string, id int) (string, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, k := range m.keys[zone] {
		if k.ID == id {
			return k.private, nil
		}
	}
	return "", &apiError{Status: http.StatusNotFound, Message: "Not Found"}
}

// AddKey 实现 Backend。其密钥是虚构的：公开部分
// 由私有文本派生，足以区分不同密钥。
func (m *Memory) AddKey(_ context.Context, zone, private string) (Key, error) {
	if err := m.fail("addkey", zone); err != nil {
		return Key{}, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.zones[zone] == nil {
		return Key{}, &apiError{Status: http.StatusNotFound, Message: "Not Found"}
	}
	if private == "" {
		b := make([]byte, 32)
		_, _ = rand.Read(b)
		private = "Private-key-format: v1.2\nAlgorithm: 13 (ECDSAP256SHA256)\nPrivateKey: " + base64.StdEncoding.EncodeToString(b) + "\n"
	} else if !strings.HasPrefix(private, "Private-key-format:") {
		return Key{}, &apiError{Status: http.StatusUnprocessableEntity, Message: "Key could not be parsed"}
	}
	sum := sha256.Sum256([]byte(strings.TrimSpace(private)))
	tag := int(sum[0])<<8 | int(sum[1])
	m.lastKey++
	k := Key{ID: m.lastKey, Active: true, Published: true, Flags: 257, Algorithm: "ECDSAP256SHA256",
		DNSKEY: "257 3 13 " + base64.StdEncoding.EncodeToString(sum[:]),
		DS:     []string{fmt.Sprintf("%d 13 1 %x", tag, sum[:20]), fmt.Sprintf("%d 13 2 %x", tag, sum), fmt.Sprintf("%d 13 4 %x%x", tag, sum, sum[:16])}}
	m.keys[zone] = append(m.keys[zone], memKey{Key: k, private: private})
	return k, nil
}

// SetKeyActive 实现 Backend。
func (m *Memory) SetKeyActive(_ context.Context, zone string, id int, active bool) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	for i, k := range m.keys[zone] {
		if k.ID == id {
			m.keys[zone][i].Active, m.keys[zone][i].Published = active, active
			return nil
		}
	}
	return &apiError{Status: http.StatusNotFound, Message: "Not Found"}
}

// Rectify 实现 Backend。
func (m *Memory) Rectify(context.Context, string) error { return nil }

// Notify 实现 Backend。
func (m *Memory) Notify(_ context.Context, zone string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	if z := m.zones[zone]; z == nil || z.Kind != "Master" && z.Kind != "Producer" {
		return &apiError{Status: http.StatusUnprocessableEntity, Message: "Domain is not a primary zone"}
	}
	m.Notified[zone]++
	return nil
}

// FlushCache 实现 Backend。
func (m *Memory) FlushCache(context.Context, string) error { return nil }

// signed 报告区域是否有活动密钥；调用时持有 m.mu。
func (m *Memory) signed(zone string) bool {
	for _, k := range m.keys[zone] {
		if k.Active {
			return true
		}
	}
	return false
}

func (m *Memory) fail(op, zone string) error {
	if m.Fail == nil {
		return nil
	}
	return m.Fail(op, zone)
}

// setSerial 将区域 serial 写入其 SOA 记录。
func (m *Memory) setSerial(z *Zone) {
	for i, s := range z.RRSets {
		if s.Type == "SOA" && len(s.Records) == 1 {
			z.RRSets[i].Records = []string{soaWithSerial(s.Records[0], z.Serial)}
		}
	}
}
