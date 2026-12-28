package stats

import (
	"bufio"
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"math/big"
	"math/bits"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"
)

// 国家数据来自五个区域互联网注册管理机构的公开 "delegated" 文件：
// 每个地址段被分配给了哪个国家。没有任何第三方服务会看到访客；这些文件
// 每月下载一次，并在本地查询。注册国不一定是访客实际所在的国家
// （云服务商），但对于 "我的访客来自哪里" 而言已经足够准确。
var RegistryFiles = []string{
	"https://ftp.ripe.net/pub/stats/ripencc/delegated-ripencc-extended-latest",
	"https://ftp.arin.net/pub/stats/arin/delegated-arin-extended-latest",
	"https://ftp.apnic.net/stats/apnic/delegated-apnic-extended-latest",
	"https://ftp.lacnic.net/pub/stats/lacnic/delegated-lacnic-extended-latest",
	"https://ftp.afrinic.net/pub/stats/afrinic/delegated-afrinic-extended-latest",
}

// GeoFile 是构建好的国家表的存放位置。
const GeoFile = "/var/lib/cpx/stats/countries.bin"

// GeoMaxAge 是国家表在重新下载之前允许的最大年龄。
const GeoMaxAge = 30 * 24 * time.Hour

const geoMagic = "SFXGEO1\n"

type range4 struct {
	start, end uint32
	cc         [2]byte
}

type range6 struct {
	start, end uint64 // 高 64 位；注册机构不会分配更小的段
	cc         [2]byte
}

// Geo 把地址映射到两位的国家代码。
type Geo struct {
	v4 []range4
	v6 []range6
}

// Country 返回地址注册所在国家的 ISO 3166 代码；未知时返回 ""（私有、
// 保留，或不在表中）。
func (g *Geo) Country(ip string) string {
	if g == nil {
		return ""
	}
	a, err := netip.ParseAddr(ip)
	if err != nil {
		return ""
	}
	a = a.Unmap()
	if a.Is4() {
		b := a.As4()
		n := binary.BigEndian.Uint32(b[:])
		i := sort.Search(len(g.v4), func(i int) bool { return g.v4[i].end >= n })
		if i < len(g.v4) && g.v4[i].start <= n {
			return string(g.v4[i].cc[:])
		}
		return ""
	}
	b := a.As16()
	n := binary.BigEndian.Uint64(b[:8])
	i := sort.Search(len(g.v6), func(i int) bool { return g.v6[i].end >= n })
	if i < len(g.v6) && g.v6[i].start <= n {
		return string(g.v6[i].cc[:])
	}
	return ""
}

// Size 是表中包含的地址段数量。
func (g *Geo) Size() int {
	if g == nil {
		return 0
	}
	return len(g.v4) + len(g.v6)
}

// Blocks 是表中属于某个国家的地址段数量。
func (g *Geo) Blocks(code string) int {
	if g == nil || len(code) != 2 {
		return 0
	}
	cc := [2]byte{upper(code[0]), upper(code[1])}
	n := 0
	for _, r := range g.v4 {
		if r.cc == cc {
			n++
		}
	}
	for _, r := range g.v6 {
		if r.cc == cc {
			n++
		}
	}
	return n
}

// Prefixes 返回注册在指定国家（ISO 代码，大小写均可）中的全部地址，以
// 升序前缀表示：先合并相邻的地址段，再用恰好覆盖每一段的最少前缀写出。
// 防火墙规则集和 Nginx 的 geo 配置块都可以直接使用该结果。
func (g *Geo) Prefixes(codes []string) (v4, v6 []netip.Prefix) {
	if g == nil {
		return nil, nil
	}
	want := map[[2]byte]bool{}
	for _, c := range codes {
		if len(c) == 2 {
			want[[2]byte{upper(c[0]), upper(c[1])}] = true
		}
	}
	if len(want) == 0 {
		return nil, nil
	}
	addr4 := func(n uint64) netip.Addr {
		var b [4]byte
		binary.BigEndian.PutUint32(b[:], uint32(n))
		return netip.AddrFrom4(b)
	}
	addr6 := func(n uint64) netip.Addr {
		var b [16]byte
		binary.BigEndian.PutUint64(b[:8], n)
		return netip.AddrFrom16(b)
	}
	// 各地址段有序且从不重叠，因此两个目标段相邻当且仅当它们之间没有
	// 任何其他地址段。
	var start, end uint64
	open := false
	for _, r := range g.v4 {
		if !want[r.cc] {
			continue
		}
		if open && uint64(r.start) == end+1 {
			end = uint64(r.end)
			continue
		}
		if open {
			v4 = appendRange(v4, start, end, 32, addr4)
		}
		start, end, open = uint64(r.start), uint64(r.end), true
	}
	if open {
		v4 = appendRange(v4, start, end, 32, addr4)
	}
	open = false
	for _, r := range g.v6 {
		if !want[r.cc] {
			continue
		}
		if open && end != ^uint64(0) && r.start == end+1 {
			end = r.end
			continue
		}
		if open {
			v6 = appendRange(v6, start, end, 64, addr6)
		}
		start, end, open = r.start, r.end, true
	}
	if open {
		v6 = appendRange(v6, start, end, 64, addr6)
	}
	return v4, v6
}

// appendRange 把 start..end 这一段写成前缀：每一步取起始于 start 且不
// 越过 end 的最大地址块。width 是数字的位数（IPv4 为 32，IPv6 的高 64
// 位为 64）。
func appendRange(out []netip.Prefix, start, end uint64, width int, addr func(uint64) netip.Addr) []netip.Prefix {
	for {
		k := bits.TrailingZeros64(start) // 全为零时取 64
		if k > width {
			k = width
		}
		last := lastOf(start, k)
		for k > 0 && last > end {
			k--
			last = lastOf(start, k)
		}
		out = append(out, netip.PrefixFrom(addr(start), width-k))
		if last >= end {
			return out
		}
		start = last + 1
	}
}

// lastOf 是起始于 start（为 2^k 的倍数）的 2^k 个数字的最后一个。
func lastOf(start uint64, k int) uint64 {
	if k >= 64 {
		return ^uint64(0)
	}
	return start + (uint64(1)<<k - 1)
}

// ParseRegistry 把一个 delegated 文件中的地址段加入 g；BuildGeo 之后会
// 对它们排序。不是已分配或已指派地址段的行（头部、汇总、空闲空间）会
// 被跳过。
func (g *Geo) ParseRegistry(r io.Reader) error {
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	for sc.Scan() {
		line := sc.Text()
		if line == "" || line[0] == '#' {
			continue
		}
		f := strings.Split(line, "|")
		if len(f) < 7 || len(f[1]) != 2 || f[1] == "ZZ" {
			continue
		}
		if f[6] != "allocated" && f[6] != "assigned" {
			continue
		}
		cc := [2]byte{upper(f[1][0]), upper(f[1][1])}
		switch f[2] {
		case "ipv4":
			a, err := netip.ParseAddr(f[3])
			n, err2 := strconv.ParseUint(f[4], 10, 64)
			if err != nil || err2 != nil || !a.Is4() || n == 0 {
				continue
			}
			b := a.As4()
			start := uint64(binary.BigEndian.Uint32(b[:]))
			end := start + n - 1
			if end > 0xffffffff {
				continue
			}
			g.v4 = append(g.v4, range4{uint32(start), uint32(end), cc})
		case "ipv6":
			a, err := netip.ParseAddr(f[3])
			bits, err2 := strconv.Atoi(f[4])
			if err != nil || err2 != nil || !a.Is6() || bits < 1 || bits > 64 {
				continue
			}
			b := a.As16()
			start := binary.BigEndian.Uint64(b[:8])
			span := new(big.Int).Lsh(big.NewInt(1), uint(64-bits))
			end := new(big.Int).Add(new(big.Int).SetUint64(start), span)
			end.Sub(end, big.NewInt(1))
			if !end.IsUint64() {
				continue
			}
			g.v6 = append(g.v6, range6{start, end.Uint64(), cc})
		}
	}
	return sc.Err()
}

func upper(b byte) byte {
	if b >= 'a' && b <= 'z' {
		return b - 32
	}
	return b
}

// BuildGeo 根据 delegated 文件构建国家表。
func BuildGeo(files ...io.Reader) (*Geo, error) {
	g := &Geo{}
	for _, f := range files {
		if err := g.ParseRegistry(f); err != nil {
			return nil, err
		}
	}
	g.sort()
	return g, nil
}

// sort 对地址段排序并丢弃被更早地址段包含的段，使查询可以进行二分
// 查找。
func (g *Geo) sort() {
	sort.Slice(g.v4, func(i, j int) bool { return g.v4[i].start < g.v4[j].start })
	sort.Slice(g.v6, func(i, j int) bool { return g.v6[i].start < g.v6[j].start })
	v4 := g.v4[:0]
	for _, r := range g.v4 {
		if len(v4) > 0 && r.start <= v4[len(v4)-1].end {
			continue
		}
		v4 = append(v4, r)
	}
	g.v4 = v4
	v6 := g.v6[:0]
	for _, r := range g.v6 {
		if len(v6) > 0 && r.start <= v6[len(v6)-1].end {
			continue
		}
		v6 = append(v6, r)
	}
	g.v6 = v6
}

// MarshalBinary 按文件格式写出国家表：一行魔数、各地址段数量，然后是
// 固定大小的记录。
func (g *Geo) MarshalBinary() ([]byte, error) {
	var b bytes.Buffer
	b.WriteString(geoMagic)
	_ = binary.Write(&b, binary.BigEndian, uint32(len(g.v4)))
	_ = binary.Write(&b, binary.BigEndian, uint32(len(g.v6)))
	for _, r := range g.v4 {
		_ = binary.Write(&b, binary.BigEndian, r.start)
		_ = binary.Write(&b, binary.BigEndian, r.end)
		b.Write(r.cc[:])
	}
	for _, r := range g.v6 {
		_ = binary.Write(&b, binary.BigEndian, r.start)
		_ = binary.Write(&b, binary.BigEndian, r.end)
		b.Write(r.cc[:])
	}
	return b.Bytes(), nil
}

// LoadGeo 读取由 MarshalBinary 写出的国家表。
func LoadGeo(file string) (*Geo, error) {
	data, err := os.ReadFile(file)
	if err != nil {
		return nil, err
	}
	if !bytes.HasPrefix(data, []byte(geoMagic)) || len(data) < len(geoMagic)+8 {
		return nil, errors.New("not a country table")
	}
	p := data[len(geoMagic):]
	n4 := int(binary.BigEndian.Uint32(p))
	n6 := int(binary.BigEndian.Uint32(p[4:]))
	p = p[8:]
	if len(p) != n4*10+n6*18 {
		return nil, errors.New("country table is truncated")
	}
	g := &Geo{v4: make([]range4, n4), v6: make([]range6, n6)}
	for i := range g.v4 {
		g.v4[i] = range4{binary.BigEndian.Uint32(p), binary.BigEndian.Uint32(p[4:]), [2]byte{p[8], p[9]}}
		p = p[10:]
	}
	for i := range g.v6 {
		g.v6[i] = range6{binary.BigEndian.Uint64(p), binary.BigEndian.Uint64(p[8:]), [2]byte{p[16], p[17]}}
		p = p[18:]
	}
	return g, nil
}

// DownloadGeo 抓取 delegated 文件、构建国家表并以原子方式写入 file。
// 每个注册机构都必须应答：缺少某个大洲的表会悄悄把其访客显示为未知。
func DownloadGeo(ctx context.Context, client *http.Client, urls []string, file string) (*Geo, error) {
	if client == nil {
		client = &http.Client{Timeout: 5 * time.Minute}
	}
	g := &Geo{}
	for _, u := range urls {
		if err := fetchRegistry(ctx, client, u, g); err != nil {
			return nil, err
		}
	}
	if len(g.v4) == 0 {
		return nil, errors.New("the registries listed no addresses")
	}
	g.sort()
	data, _ := g.MarshalBinary()
	if err := os.MkdirAll(filepath.Dir(file), 0o755); err != nil {
		return nil, err
	}
	tmp := file + ".tmp"
	if err := os.WriteFile(tmp, data, 0o644); err != nil {
		return nil, err
	}
	if err := os.Rename(tmp, file); err != nil {
		return nil, err
	}
	return g, nil
}

func fetchRegistry(ctx context.Context, client *http.Client, url string, g *Geo) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return err
	}
	req.Header.Set("User-Agent", "cpx-agent")
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("%s: %s", url, resp.Status)
	}
	return g.ParseRegistry(resp.Body)
}

// KeepGeo 立即把国家表加载到 a 中，并在它缺失或超过 GeoMaxAge 时重新
// 下载，直到 ctx 结束。下载失败会在一天后重试；在首次成功之前，国家
// 会显示为未知。
func KeepGeo(ctx context.Context, a *Aggregator, file string, urls []string, log *slog.Logger) {
	if g, err := LoadGeo(file); err == nil {
		a.SetGeo(g)
	}
	for {
		fi, err := os.Stat(file)
		if err != nil || time.Since(fi.ModTime()) > GeoMaxAge || !a.HasGeo() {
			dctx, cancel := context.WithTimeout(ctx, 15*time.Minute)
			g, err := DownloadGeo(dctx, nil, urls, file)
			cancel()
			if err != nil {
				log.Warn("downloading the country table", "err", err)
			} else {
				a.SetGeo(g)
				log.Info("country table updated", "blocks", g.Size())
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(24 * time.Hour):
		}
	}
}

// demoRegistry 为 dry run 中虚构的访客提供国家。
const demoRegistry = `demo|TR|ipv4|88.224.0.0|1048576|20050419|allocated
demo|TR|ipv4|78.224.0.0|1048576|20050419|allocated
demo|DE|ipv4|5.1.0.0|65536|20120101|allocated
demo|NL|ipv4|37.0.0.0|65536|20120101|allocated
demo|US|ipv4|3.0.0.0|16777216|19880101|allocated
demo|GB|ipv4|2.24.0.0|524288|20100101|allocated
demo|AZ|ipv4|5.191.0.0|65536|20100101|allocated
demo|FR|ipv4|2.224.0.0|1048576|20100101|allocated
demo|RU|ipv4|45.155.205.0|256|20200101|allocated
demo|SC|ipv4|193.42.33.0|256|20200101|allocated
demo|VN|ipv4|103.153.79.0|256|20200101|allocated
`

// DemoGeo 是 dry run 使用的国家表。
func DemoGeo() *Geo {
	g, _ := BuildGeo(strings.NewReader(demoRegistry))
	return g
}
