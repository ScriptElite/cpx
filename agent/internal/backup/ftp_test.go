package backup

import (
	"bufio"
	"bytes"
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/textproto"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

const (
	testFTPRoot     = "/home/backup"
	testFTPUser     = "backup@example.com"
	testFTPPassword = "top secret"
)

// fakeFTP 是一个小型的内存 FTP 服务器。它使用真实的控制套接字和数据套接字，
// 包括主动传输和显式 TLS。
type fakeFTP struct {
	t         *testing.T
	listener  net.Listener
	tlsConfig *tls.Config
	stall     bool
	started   chan struct{}
	startOnce sync.Once

	mu       sync.Mutex
	files    map[string][]byte
	dirs     map[string]bool
	conns    map[net.Conn]struct{}
	commands []string
	closing  bool
	wg       sync.WaitGroup
}

func newFakeFTP(t *testing.T, tlsConfig *tls.Config) *fakeFTP {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	f := &fakeFTP{
		t:         t,
		listener:  listener,
		tlsConfig: tlsConfig,
		started:   make(chan struct{}),
		files:     map[string][]byte{},
		dirs:      map[string]bool{"/": true, "/home": true, testFTPRoot: true},
		conns:     map[net.Conn]struct{}{},
	}
	f.wg.Add(1)
	go f.accept()
	t.Cleanup(f.close)
	return f
}

func (f *fakeFTP) accept() {
	defer f.wg.Done()
	for {
		conn, err := f.listener.Accept()
		if err != nil {
			return
		}
		f.mu.Lock()
		if f.closing {
			f.mu.Unlock()
			_ = conn.Close()
			return
		}
		f.conns[conn] = struct{}{}
		f.mu.Unlock()
		f.wg.Add(1)
		go func() {
			defer f.wg.Done()
			defer func() {
				f.mu.Lock()
				delete(f.conns, conn)
				f.mu.Unlock()
				_ = conn.Close()
			}()
			session := &fakeFTPSession{server: f, conn: conn}
			session.resetIO()
			if err := session.serve(); err != nil && !f.isClosing() && !errors.Is(err, net.ErrClosed) && !errors.Is(err, io.EOF) {
				f.t.Errorf("local FTP session: %v", err)
			}
		}()
	}
}

func (f *fakeFTP) isClosing() bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.closing
}

func (f *fakeFTP) close() {
	f.mu.Lock()
	if f.closing {
		f.mu.Unlock()
		return
	}
	f.closing = true
	_ = f.listener.Close()
	for conn := range f.conns {
		_ = conn.Close()
	}
	f.mu.Unlock()
	f.wg.Wait()
}

func (f *fakeFTP) port(t *testing.T) int {
	t.Helper()
	_, port, err := net.SplitHostPort(f.listener.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	n, err := strconv.Atoi(port)
	if err != nil {
		t.Fatal(err)
	}
	return n
}

func (f *fakeFTP) addFile(name string, data []byte) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.files[path.Join(testFTPRoot, name)] = data
	for dir := path.Dir(path.Join(testFTPRoot, name)); dir != testFTPRoot && dir != "/" && dir != "."; dir = path.Dir(dir) {
		f.dirs[dir] = true
	}
}

func (f *fakeFTP) commandNames() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	return append([]string(nil), f.commands...)
}

type fakeFTPSession struct {
	server  *fakeFTP
	conn    net.Conn
	reader  *textproto.Reader
	writer  *bufio.Writer
	passive *net.TCPListener
	active  string
	dataTLS bool
	rename  string
}

func (s *fakeFTPSession) resetIO() {
	s.reader = textproto.NewReader(bufio.NewReader(s.conn))
	s.writer = bufio.NewWriter(s.conn)
}

func (s *fakeFTPSession) reply(code int, format string, args ...any) error {
	if _, err := fmt.Fprintf(s.writer, "%d %s\r\n", code, fmt.Sprintf(format, args...)); err != nil {
		return err
	}
	return s.writer.Flush()
}

func (s *fakeFTPSession) record(command string) {
	s.server.mu.Lock()
	s.server.commands = append(s.server.commands, command)
	s.server.mu.Unlock()
}

func (s *fakeFTPSession) serve() error {
	if err := s.reply(220, "local FTP ready"); err != nil {
		return err
	}
	defer func() {
		if s.passive != nil {
			_ = s.passive.Close()
		}
	}()
	for {
		line, err := s.reader.ReadLine()
		if err != nil {
			return err
		}
		command, argument, _ := strings.Cut(line, " ")
		command = strings.ToUpper(command)
		s.record(command)
		switch command {
		case "USER":
			if argument != testFTPUser {
				if err := s.reply(530, "unknown user"); err != nil {
					return err
				}
				continue
			}
			if err := s.reply(331, "password required"); err != nil {
				return err
			}
		case "PASS":
			if argument != testFTPPassword {
				if err := s.reply(530, "login incorrect"); err != nil {
					return err
				}
				continue
			}
			if err := s.reply(230, "logged in"); err != nil {
				return err
			}
		case "AUTH":
			if s.server.tlsConfig == nil {
				if err := s.reply(502, "TLS unavailable"); err != nil {
					return err
				}
				continue
			}
			if strings.ToUpper(argument) != "TLS" {
				if err := s.reply(504, "unsupported authentication"); err != nil {
					return err
				}
				continue
			}
			if err := s.reply(234, "starting TLS"); err != nil {
				return err
			}
			_ = s.conn.SetDeadline(time.Now().Add(5 * time.Second))
			tlsConn := tls.Server(s.conn, s.server.tlsConfig)
			if err := tlsConn.Handshake(); err != nil {
				return err
			}
			_ = s.conn.SetDeadline(time.Time{})
			s.conn = tlsConn
			s.resetIO()
		case "PBSZ":
			if err := s.reply(200, "PBSZ 0"); err != nil {
				return err
			}
		case "PROT":
			s.dataTLS = strings.ToUpper(argument) == "P"
			if err := s.reply(200, "data protection set"); err != nil {
				return err
			}
		case "FEAT":
			if _, err := fmt.Fprint(s.writer, "211-Features\r\n UTF8\r\n MLST type*;size*;modify*;\r\n SIZE\r\n REST STREAM\r\n211 End\r\n"); err != nil {
				return err
			}
			if err := s.writer.Flush(); err != nil {
				return err
			}
		case "PWD":
			if err := s.reply(257, "%q is the login directory", testFTPRoot); err != nil {
				return err
			}
		case "TYPE":
			if err := s.reply(200, "type set"); err != nil {
				return err
			}
		case "SIZE":
			s.server.mu.Lock()
			data, ok := s.server.files[path.Clean(argument)]
			s.server.mu.Unlock()
			if !ok {
				if err := s.reply(550, "file unavailable"); err != nil {
					return err
				}
			} else if err := s.reply(213, "%d", len(data)); err != nil {
				return err
			}
		case "REST":
			if err := s.reply(350, "restart position set"); err != nil {
				return err
			}
		case "EPSV":
			if s.passive != nil {
				_ = s.passive.Close()
			}
			listener, err := net.ListenTCP("tcp", &net.TCPAddr{IP: net.ParseIP("127.0.0.1")})
			if err != nil {
				return err
			}
			s.passive = listener
			s.active = ""
			if err := s.reply(229, "Entering Extended Passive Mode (|||%d|)", listener.Addr().(*net.TCPAddr).Port); err != nil {
				return err
			}
		case "PORT":
			parts := strings.Split(argument, ",")
			if len(parts) != 6 {
				if err := s.reply(501, "bad PORT"); err != nil {
					return err
				}
				continue
			}
			values := make([]int, 6)
			valid := true
			for i := range parts {
				values[i], err = strconv.Atoi(parts[i])
				if err != nil || values[i] < 0 || values[i] > 255 {
					valid = false
					break
				}
			}
			if !valid {
				if err := s.reply(501, "bad PORT"); err != nil {
					return err
				}
				continue
			}
			ip := net.IPv4(byte(values[0]), byte(values[1]), byte(values[2]), byte(values[3]))
			if !ip.IsLoopback() {
				if err := s.reply(501, "only loopback is accepted"); err != nil {
					return err
				}
				continue
			}
			s.active = net.JoinHostPort(ip.String(), strconv.Itoa(values[4]*256+values[5]))
			if s.passive != nil {
				_ = s.passive.Close()
				s.passive = nil
			}
			if err := s.reply(200, "PORT accepted"); err != nil {
				return err
			}
		case "STOR":
			if err := s.reply(150, "opening data connection"); err != nil {
				return err
			}
			dataConn, err := s.openData()
			if err != nil {
				return err
			}
			data, readErr := io.ReadAll(dataConn)
			_ = dataConn.Close()
			if readErr != nil {
				return readErr
			}
			s.server.mu.Lock()
			s.server.files[path.Clean(argument)] = data
			s.server.mu.Unlock()
			if err := s.reply(226, "upload complete"); err != nil {
				return err
			}
		case "RETR":
			s.server.mu.Lock()
			data, ok := s.server.files[path.Clean(argument)]
			s.server.mu.Unlock()
			if !ok {
				s.closePassive()
				if err := s.reply(550, "file unavailable"); err != nil {
					return err
				}
				continue
			}
			if err := s.reply(150, "opening data connection"); err != nil {
				return err
			}
			dataConn, err := s.openData()
			if err != nil {
				return err
			}
			if s.server.stall {
				s.server.startOnce.Do(func() { close(s.server.started) })
				_, _ = dataConn.Read(make([]byte, 1))
				_ = dataConn.Close()
				return nil
			}
			_, writeErr := dataConn.Write(data)
			_ = dataConn.Close()
			if writeErr != nil {
				return writeErr
			}
			if err := s.reply(226, "download complete"); err != nil {
				return err
			}
		case "MLSD":
			name := path.Clean(argument)
			s.server.mu.Lock()
			exists := s.server.dirs[name]
			s.server.mu.Unlock()
			if !exists {
				s.closePassive()
				if err := s.reply(550, "directory unavailable"); err != nil {
					return err
				}
				continue
			}
			if err := s.reply(150, "opening data connection"); err != nil {
				return err
			}
			dataConn, err := s.openData()
			if err != nil {
				return err
			}
			_, writeErr := io.WriteString(dataConn, s.listing(name))
			_ = dataConn.Close()
			if writeErr != nil {
				return writeErr
			}
			if err := s.reply(226, "list complete"); err != nil {
				return err
			}
		case "MKD":
			name := path.Clean(argument)
			s.server.mu.Lock()
			exists := s.server.dirs[name]
			if !exists {
				s.server.dirs[name] = true
			}
			s.server.mu.Unlock()
			if exists {
				if err := s.reply(550, "directory exists"); err != nil {
					return err
				}
			} else if err := s.reply(257, "%q created", name); err != nil {
				return err
			}
		case "DELE":
			name := path.Clean(argument)
			s.server.mu.Lock()
			_, exists := s.server.files[name]
			delete(s.server.files, name)
			s.server.mu.Unlock()
			if !exists {
				if err := s.reply(550, "file unavailable"); err != nil {
					return err
				}
			} else if err := s.reply(250, "file deleted"); err != nil {
				return err
			}
		case "RNFR":
			name := path.Clean(argument)
			s.server.mu.Lock()
			_, exists := s.server.files[name]
			s.server.mu.Unlock()
			if !exists {
				if err := s.reply(550, "file unavailable"); err != nil {
					return err
				}
				continue
			}
			s.rename = name
			if err := s.reply(350, "rename pending"); err != nil {
				return err
			}
		case "RNTO":
			if s.rename == "" {
				if err := s.reply(503, "RNFR required"); err != nil {
					return err
				}
				continue
			}
			s.server.mu.Lock()
			s.server.files[path.Clean(argument)] = s.server.files[s.rename]
			delete(s.server.files, s.rename)
			s.server.mu.Unlock()
			s.rename = ""
			if err := s.reply(250, "renamed"); err != nil {
				return err
			}
		case "RMD":
			name := path.Clean(argument)
			s.server.mu.Lock()
			empty := s.server.dirs[name]
			for file := range s.server.files {
				if strings.HasPrefix(file, strings.TrimSuffix(name, "/")+"/") {
					empty = false
				}
			}
			for dir := range s.server.dirs {
				if dir != name && strings.HasPrefix(dir, strings.TrimSuffix(name, "/")+"/") {
					empty = false
				}
			}
			if empty {
				delete(s.server.dirs, name)
			}
			s.server.mu.Unlock()
			if !empty {
				if err := s.reply(550, "directory not empty"); err != nil {
					return err
				}
			} else if err := s.reply(250, "directory removed"); err != nil {
				return err
			}
		case "QUIT":
			return s.reply(221, "goodbye")
		default:
			if err := s.reply(502, "command not implemented"); err != nil {
				return err
			}
		}
	}
}

func (s *fakeFTPSession) closePassive() {
	if s.passive != nil {
		_ = s.passive.Close()
		s.passive = nil
	}
}

func (s *fakeFTPSession) openData() (net.Conn, error) {
	var conn net.Conn
	var err error
	active := s.active != ""
	if active {
		conn, err = net.DialTimeout("tcp", s.active, 5*time.Second)
		s.active = ""
	} else if s.passive != nil {
		listener := s.passive
		s.passive = nil
		defer listener.Close()
		_ = listener.SetDeadline(time.Now().Add(5 * time.Second))
		conn, err = listener.Accept()
	} else {
		return nil, errors.New("no FTP data mode selected")
	}
	if err != nil {
		return nil, err
	}
	s.server.mu.Lock()
	s.server.conns[conn] = struct{}{}
	s.server.mu.Unlock()
	if s.dataTLS {
		_ = conn.SetDeadline(time.Now().Add(5 * time.Second))
		if active {
			// agent 为主动 FTPS 使用一次性证书。在本测试中，本地服务器
			// 是它唯一的对端。
			conn = tls.Client(conn, &tls.Config{InsecureSkipVerify: true, MinVersion: tls.VersionTLS12}) //nolint:gosec
		} else {
			conn = tls.Server(conn, s.server.tlsConfig)
		}
		if err := conn.(*tls.Conn).Handshake(); err != nil {
			_ = conn.Close()
			return nil, err
		}
		_ = conn.SetDeadline(time.Time{})
	}
	return conn, nil
}

func (s *fakeFTPSession) listing(dir string) string {
	s.server.mu.Lock()
	defer s.server.mu.Unlock()
	var lines []string
	for name := range s.server.dirs {
		if name != dir && path.Dir(name) == dir {
			lines = append(lines, "type=dir;size=0;modify=20261119000000; "+path.Base(name))
		}
	}
	for name, data := range s.server.files {
		if path.Dir(name) == dir {
			lines = append(lines, fmt.Sprintf("type=file;size=%d;modify=20261119000000; %s", len(data), path.Base(name)))
		}
	}
	sort.Strings(lines)
	if len(lines) == 0 {
		return ""
	}
	return strings.Join(lines, "\r\n") + "\r\n"
}

func testFTPCertificates(t *testing.T) (server, client *tls.Config) {
	t.Helper()
	httpServer := httptest.NewTLSServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	server = &tls.Config{Certificates: httpServer.TLS.Certificates, MinVersion: tls.VersionTLS12}
	client = httpServer.Client().Transport.(*http.Transport).TLSClientConfig.Clone()
	client.ServerName = "127.0.0.1"
	client.MinVersion = tls.VersionTLS12
	httpServer.Close()
	return server, client
}

func testFTPTarget(t *testing.T, server *fakeFTP, passive, useTLS bool, clientTLS *tls.Config) *ftpTarget {
	t.Helper()
	spec := TargetSpec{Type: "ftp", Host: "127.0.0.1", Port: server.port(t), User: testFTPUser, Password: testFTPPassword, Passive: passive, TLS: useTLS}
	if err := spec.validate(); err != nil {
		t.Fatal(err)
	}
	target := &ftpTarget{spec: spec}
	if useTLS {
		target.tlsConfig = clientTLS
	}
	return target
}

func TestFTPTargetPutsGetsListsAndDeletes(t *testing.T) {
	serverTLS, clientTLS := testFTPCertificates(t)
	for _, test := range []struct {
		name    string
		passive bool
		tls     bool
	}{
		{name: "passive", passive: true},
		{name: "active", passive: false},
		{name: "passive TLS", passive: true, tls: true},
		{name: "active TLS", passive: false, tls: true},
	} {
		t.Run(test.name, func(t *testing.T) {
			server := newFakeFTP(t, serverTLS)
			target := testFTPTarget(t, server, test.passive, test.tls, clientTLS)
			dir := t.TempDir()
			file := filepath.Join(dir, "archive")
			if err := os.WriteFile(file, []byte("ftp-backup"), 0o600); err != nil {
				t.Fatal(err)
			}
			for _, name := range []string{"cpx/k1/a.tar", "cpx/k1/nested/b.tar"} {
				if err := target.Put(context.Background(), name, file); err != nil {
					t.Fatal(err)
				}
			}
			var got bytes.Buffer
			if err := target.Get(context.Background(), "cpx/k1/a.tar", &got); err != nil || got.String() != "ftp-backup" {
				t.Fatalf("get: %q %v", got.String(), err)
			}
			server.addFile("cpx/k1/incomplete.tar.part", []byte("partial"))
			objects, err := target.List(context.Background(), "cpx")
			if err != nil {
				t.Fatal(err)
			}
			want := []Object{{Name: "cpx/k1/a.tar", Size: 10}, {Name: "cpx/k1/nested/b.tar", Size: 10}}
			if len(objects) != len(want) {
				t.Fatalf("list: %+v", objects)
			}
			for i := range want {
				if objects[i] != want[i] {
					t.Fatalf("list: got %+v, want %+v", objects, want)
				}
			}
			if err := target.Delete(context.Background(), "cpx/k1/a.tar"); err != nil {
				t.Fatal(err)
			}
			if err := target.Get(context.Background(), "cpx/k1/a.tar", io.Discard); err == nil || !strings.Contains(err.Error(), "is not on the target") || strings.Contains(err.Error(), testFTPPassword) {
				t.Fatalf("get after delete: %v", err)
			}
			if err := target.Delete(context.Background(), "cpx/k1/nested/b.tar"); err != nil {
				t.Fatal(err)
			}
			if err := target.Delete(context.Background(), "cpx/k1/nested/b.tar"); err != nil {
				t.Fatal(err)
			}
			commands := server.commandNames()
			dataCommand := "PORT"
			if test.passive {
				dataCommand = "EPSV"
			}
			if !containsString(commands, dataCommand) {
				t.Fatalf("commands did not use %s: %v", dataCommand, commands)
			}
			if test.tls && !containsString(commands, "AUTH") {
				t.Fatalf("commands did not use AUTH TLS: %v", commands)
			}
		})
	}
}

func containsString(values []string, wanted string) bool {
	for _, value := range values {
		if value == wanted {
			return true
		}
	}
	return false
}

func TestFTPTargetCancellationClosesTransfers(t *testing.T) {
	server := newFakeFTP(t, nil)
	server.stall = true
	server.addFile("stalled.tar", []byte("content"))
	target := testFTPTarget(t, server, true, false, nil)
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- target.Get(ctx, "stalled.tar", io.Discard) }()
	select {
	case <-server.started:
		cancel()
	case <-time.After(5 * time.Second):
		t.Fatal("the download did not start")
	}
	select {
	case err := <-done:
		if !errors.Is(err, context.Canceled) {
			t.Fatalf("cancellation error: %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("cancellation did not close the FTP connections")
	}
}

func TestFTPRejectsUnsafeNames(t *testing.T) {
	target := &ftpTarget{}
	for _, name := range []string{"../escape", "/absolute", "a//b", "a/./b"} {
		if err := target.Put(context.Background(), name, "unused"); err == nil {
			t.Fatalf("Put accepted %q", name)
		}
		if err := target.Get(context.Background(), name, io.Discard); err == nil {
			t.Fatalf("Get accepted %q", name)
		}
		if err := target.Delete(context.Background(), name); err == nil {
			t.Fatalf("Delete accepted %q", name)
		}
		if _, err := target.List(context.Background(), name); err == nil {
			t.Fatalf("List accepted %q", name)
		}
	}
}
