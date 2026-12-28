package monitor

import (
	"bufio"
	"bytes"
	"context"
	"os"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/site"
)

// clockTicks 是 USER_HZ，即 /proc 中 CPU 时间的单位。Ubuntu 发布的
// 所有架构上它都是 100。
const clockTicks = 100

// raw 是机器的一次采样，尚未归因到各站点。
type raw struct {
	uptime    float64 // 自启动以来的秒数
	cpuBusy   uint64  // 自启动以来所有 CPU 用于工作的 jiffies
	cpuTotal  uint64  // 自启动以来的全部 jiffies
	cpus      int
	memTotal  uint64
	memAvail  uint64
	load      [3]float64
	netRx     uint64 // 自启动以来除回环外所有接口接收的字节数
	netTx     uint64
	procs     []proc
	pools     map[string]poolStatus // 按站点
	db        []dbConn
	dbServers []string            // 有应答的数据库服务器
	access    map[string][]string // 新增的访问日志行，按站点
	mailLog   []string
	authLog   []string
}

// proc 是从 /proc 读取的一个进程。
type proc struct {
	PID   int
	UID   int
	Cmd   string // 命令行，参数以空格分隔
	Unit  string // 所在的 systemd unit 或 scope，例如 nginx.service
	CPU   uint64 // 用户态 + 内核态时间，单位为时钟滴答
	Start uint64 // 启动时间，启动后的时钟滴答数
	Mem   uint64 // 常驻匿名内存（堆、栈），字节
	IO    uint64 // 从存储读取和写入的字节数
}

// poolStatus 是 PHP-FPM 进程池的状态页。
type poolStatus struct {
	Active     int `json:"active processes"`
	Idle       int `json:"idle processes"`
	Total      int `json:"total processes"`
	Queue      int `json:"listen queue"`
	MaxReached int `json:"max children reached"`
	Accepted   int `json:"accepted conn"`
	SlowReqs   int `json:"slow requests"`
	// 自进程池启动以来：
	MaxActive      int    `json:"max active processes"`
	MaxQueue       int    `json:"max listen queue"`
	StartTime      int64  `json:"start time"`
	ProcessManager string `json:"process manager"`
}

// dbConn 是与数据库服务器的一条连接。
type dbConn struct {
	Server  string // mysql 或 postgresql
	User    string
	DB      string
	Active  bool // 正在执行查询
	Seconds int  // 当前查询已运行的时间
}

// sampler 负责采样；可以是真实机器的，也可以是 dry run 的。
type sampler interface {
	sample(ctx context.Context, sites []siteInfo) raw
}

// systemSampler 读取 /proc、PHP-FPM 状态 socket、日志以及数据库服务器的
// 进程列表。
type systemSampler struct {
	h     host.Host
	fpm   func(ctx context.Context, socket string) (poolStatus, error)
	tails map[string]*tail
}

func newSystemSampler(h host.Host) *systemSampler {
	return &systemSampler{h: h, fpm: func(ctx context.Context, socket string) (poolStatus, error) {
		return fetchPoolStatus(ctx, h.Path(socket))
	}, tails: map[string]*tail{}}
}

const (
	mailLog = "/var/log/mail.log"
	authLog = "/var/log/auth.log"
)

func (s *systemSampler) sample(ctx context.Context, sites []siteInfo) raw {
	r := raw{pools: map[string]poolStatus{}, access: map[string][]string{}}
	s.readStat(&r)
	r.procs = readProcs(s.h)

	var wg sync.WaitGroup
	var mu sync.Mutex
	sem := make(chan struct{}, 16)
	for _, si := range sites {
		if si.StatusSocket == "" {
			continue
		}
		wg.Add(1)
		go func(si siteInfo) {
			defer wg.Done()
			sem <- struct{}{}
			defer func() { <-sem }()
			cctx, cancel := context.WithTimeout(ctx, 700*time.Millisecond)
			defer cancel()
			st, err := s.fpm(cctx, si.StatusSocket)
			if err != nil {
				return
			}
			mu.Lock()
			r.pools[si.Domain] = st
			mu.Unlock()
		}(si)
	}

	seen := map[string]bool{}
	for _, si := range sites {
		file := site.AccessLog(si.Domain)
		seen[file] = true
		r.access[si.Domain] = s.tail(file)
	}
	for _, f := range []string{mailLog, authLog} {
		seen[f] = true
	}
	r.mailLog = s.tail(mailLog)
	r.authLog = s.tail(authLog)
	for f := range s.tails {
		if !seen[f] {
			delete(s.tails, f)
		}
	}
	r.db, r.dbServers = readDatabases(ctx, s.h)
	wg.Wait()
	return r
}

func (s *systemSampler) tail(file string) []string {
	t := s.tails[file]
	if t == nil {
		t = &tail{file: s.h.Path(file)}
		s.tails[file] = t
	}
	return t.read()
}

func (s *systemSampler) readStat(r *raw) {
	if b, err := os.ReadFile(s.h.Path("/proc/uptime")); err == nil {
		f := strings.Fields(string(b))
		if len(f) > 0 {
			r.uptime, _ = strconv.ParseFloat(f[0], 64)
		}
	}
	if b, err := os.ReadFile(s.h.Path("/proc/stat")); err == nil {
		for _, line := range strings.Split(string(b), "\n") {
			f := strings.Fields(line)
			if len(f) < 5 {
				continue
			}
			if f[0] == "cpu" {
				for i, v := range f[1:] {
					n, _ := strconv.ParseUint(v, 10, 64)
					r.cpuTotal += n
					// 空闲和 IO 等待
					if i != 3 && i != 4 {
						r.cpuBusy += n
					}
				}
			} else if strings.HasPrefix(f[0], "cpu") {
				r.cpus++
			}
		}
	}
	if b, err := os.ReadFile(s.h.Path("/proc/meminfo")); err == nil {
		for _, line := range strings.Split(string(b), "\n") {
			f := strings.Fields(line)
			if len(f) < 2 {
				continue
			}
			n, _ := strconv.ParseUint(f[1], 10, 64)
			switch f[0] {
			case "MemTotal:":
				r.memTotal = n * 1024
			case "MemAvailable:":
				r.memAvail = n * 1024
			}
		}
	}
	r.netRx, r.netTx = readNetDev(s.h.Path("/proc/net/dev"))
	if b, err := os.ReadFile(s.h.Path("/proc/loadavg")); err == nil {
		f := strings.Fields(string(b))
		for i := 0; i < 3 && i < len(f); i++ {
			r.load[i], _ = strconv.ParseFloat(f[i], 64)
		}
	}
}

// readNetDev 汇总除回环外每个网络接口接收和发送的字节数。
func readNetDev(file string) (rx, tx uint64) {
	b, err := os.ReadFile(file)
	if err != nil {
		return 0, 0
	}
	for _, line := range strings.Split(string(b), "\n") {
		name, rest, ok := strings.Cut(line, ":")
		if !ok || strings.TrimSpace(name) == "lo" {
			continue
		}
		f := strings.Fields(rest)
		if len(f) < 9 {
			continue
		}
		r, err1 := strconv.ParseUint(f[0], 10, 64)
		t, err2 := strconv.ParseUint(f[8], 10, 64)
		if err1 == nil && err2 == nil {
			rx += r
			tx += t
		}
	}
	return rx, tx
}

// readProcs 读取所有用户态进程。内核线程（没有命令行）会被跳过。
func readProcs(h host.Host) []proc {
	dir := h.Path("/proc")
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil
	}
	procs := make([]proc, 0, len(entries))
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil || pid <= 0 {
			continue
		}
		p, ok := readProc(dir+"/"+e.Name(), pid)
		if ok {
			procs = append(procs, p)
		}
	}
	return procs
}

func readProc(dir string, pid int) (proc, bool) {
	cmdline, err := os.ReadFile(dir + "/cmdline")
	if err != nil || len(cmdline) == 0 {
		return proc{}, false
	}
	stat, err := os.ReadFile(dir + "/stat")
	if err != nil {
		return proc{}, false
	}
	p := proc{PID: pid, Cmd: strings.TrimSpace(string(bytes.ReplaceAll(cmdline, []byte{0}, []byte{' '})))}
	if len(p.Cmd) > 200 {
		p.Cmd = p.Cmd[:200]
	}
	// 命令名可能包含空格和括号；最后一个 ")" 之后的字段是固定的。
	i := bytes.LastIndexByte(stat, ')')
	if i < 0 {
		return proc{}, false
	}
	f := strings.Fields(string(stat[i+1:]))
	// f[0] 是字段 3（state）；utime 是字段 14，stime 是 15，starttime 是 22。
	if len(f) < 20 {
		return proc{}, false
	}
	ut, _ := strconv.ParseUint(f[11], 10, 64)
	st, _ := strconv.ParseUint(f[12], 10, 64)
	p.CPU = ut + st
	p.Start, _ = strconv.ParseUint(f[19], 10, 64)

	if b, err := os.ReadFile(dir + "/status"); err == nil {
		sc := bufio.NewScanner(bytes.NewReader(b))
		for sc.Scan() {
			line := sc.Text()
			switch {
			case strings.HasPrefix(line, "Uid:"):
				if fs := strings.Fields(line); len(fs) > 1 {
					p.UID, _ = strconv.Atoi(fs[1])
				}
			case strings.HasPrefix(line, "RssAnon:"):
				if fs := strings.Fields(line); len(fs) > 1 {
					kb, _ := strconv.ParseUint(fs[1], 10, 64)
					p.Mem = kb * 1024
				}
			}
		}
	}
	if b, err := os.ReadFile(dir + "/io"); err == nil {
		for _, line := range strings.Split(string(b), "\n") {
			k, v, ok := strings.Cut(line, ": ")
			if !ok || (k != "read_bytes" && k != "write_bytes") {
				continue
			}
			n, _ := strconv.ParseUint(strings.TrimSpace(v), 10, 64)
			p.IO += n
		}
	}
	if b, err := os.ReadFile(dir + "/cgroup"); err == nil {
		p.Unit = unitOf(string(b))
	}
	return p, true
}

// unitOf 返回 /proc/<pid>/cgroup 文件中的 systemd unit：统一层级中
// 命名某个 service 或 scope 的最后一段路径。
func unitOf(cgroup string) string {
	var unified, v1 string
	for _, line := range strings.Split(cgroup, "\n") {
		if rest, ok := strings.CutPrefix(line, "0::"); ok {
			unified = rest
		} else if _, rest, ok := strings.Cut(line, ":name=systemd:"); ok {
			// cgroup v1：systemd 命名的层级。
			v1 = rest
		}
	}
	if u := lastUnit(unified); u != "" {
		return u
	}
	return lastUnit(v1)
}

func lastUnit(path string) string {
	parts := strings.Split(path, "/")
	for i := len(parts) - 1; i >= 0; i-- {
		if strings.HasSuffix(parts[i], ".service") || strings.HasSuffix(parts[i], ".scope") {
			return parts[i]
		}
	}
	return ""
}

// tail 返回自上次读取以来日志文件新增的行。首次读取从文件末尾开始：
// 只统计新事件。被轮转或截断的文件会从其开头读取；被轮转的文件则在
// 读完旧文件的剩余部分之后读取。
type tail struct {
	file   string
	ino    uint64
	offset int64
	opened bool
	// 文件不存在时设置 missing：一旦它出现，就视为新文件并从其开头
	// 读取。
	missing bool
	part    []byte
}

// rotated 返回被跟踪文件在最后一次读取之后追加的内容（如果它现在叫
// <file>.1）。之前读取的不完整行只有在后续内容紧随其后时才保留。
func (t *tail) rotated() []byte {
	part := t.part
	t.part = nil
	f, err := os.Open(t.file + ".1")
	if err != nil {
		return nil
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || inode(fi) != t.ino || fi.Size() <= t.offset {
		return nil
	}
	start := max(t.offset, fi.Size()-maxRead)
	buf := make([]byte, fi.Size()-start)
	n, _ := f.ReadAt(buf, start)
	if start == t.offset {
		t.part = part
	}
	return buf[:n]
}

// maxRead 限制日志增长极快时每次采样的工作量。
const maxRead = 8 << 20

func (t *tail) read() []string {
	f, err := os.Open(t.file)
	if err != nil {
		t.opened, t.missing = false, true
		return nil
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil
	}
	ino := inode(fi)
	size := fi.Size()
	if !t.opened {
		t.opened = true
		if !t.missing {
			t.ino, t.offset, t.part = ino, size, nil
			return nil
		}
		if t.ino == 0 {
			t.ino, t.offset = ino, 0
		}
	}
	var rest []byte
	if ino != t.ino {
		// 自上次读取以来写入的行位于被重命名文件的末尾（logrotate
		// 会将其保持未压缩一天）。
		rest = t.rotated()
		t.ino, t.offset = ino, 0
	} else if size < t.offset {
		t.offset, t.part = 0, nil
	}
	if size == t.offset && len(rest) == 0 {
		return nil
	}
	if size-t.offset > maxRead {
		// 落后太多：跳到最近的 maxRead 字节。
		t.offset, t.part, rest = size-maxRead, nil, nil
	}
	buf := make([]byte, size-t.offset)
	n, _ := f.ReadAt(buf, t.offset)
	buf = buf[:n]
	t.offset += int64(n)
	data := append(append(t.part, rest...), buf...)
	last := bytes.LastIndexByte(data, '\n')
	if last < 0 {
		t.part = data
		return nil
	}
	t.part = append([]byte(nil), data[last+1:]...)
	return strings.Split(string(data[:last]), "\n")
}
