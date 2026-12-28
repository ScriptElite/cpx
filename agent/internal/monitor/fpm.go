package monitor

import (
	"bufio"
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"time"
)

// StatusPath 是该进程池的 pm.status_path（参见 site 包）。
const StatusPath = "/cpx-fpm-status"

// FastCGI 记录类型（FastCGI 1.0 规范）。
const (
	fcgiBeginRequest = 1
	fcgiEndRequest   = 3
	fcgiParams       = 4
	fcgiStdin        = 5
	fcgiStdout       = 6
	fcgiStderr       = 7
	fcgiResponder    = 1
)

// fetchPoolStatus 向 PHP-FPM 状态 socket 请求 JSON 状态页。
func fetchPoolStatus(ctx context.Context, socket string) (poolStatus, error) {
	body, err := FastCGI(ctx, socket, StatusPath, "json")
	if err != nil {
		return poolStatus{}, err
	}
	var st poolStatus
	if err := json.Unmarshal(body, &st); err != nil {
		return poolStatus{}, errors.New("PHP-FPM did not return a status page")
	}
	return st, nil
}

// PoolStatus 是 PHP-FPM 进程池的状态页。计数器从进程池启动时开始
// （StartTime，Unix 秒）。
type PoolStatus = poolStatus

// FetchPoolStatus 从进程池的状态 socket 读取其状态页。
func FetchPoolStatus(ctx context.Context, socket string) (PoolStatus, error) {
	return fetchPoolStatus(ctx, socket)
}

// FastCGI 在 PHP-FPM socket 上为 script 执行一次 GET 请求，只实现
// 所需的 FastCGI 协议，并返回响应正文（不含 CGI 头）。
func FastCGI(ctx context.Context, socket, script, query string) ([]byte, error) {
	var d net.Dialer
	conn, err := d.DialContext(ctx, "unix", socket)
	if err != nil {
		return nil, err
	}
	defer conn.Close()
	deadline, ok := ctx.Deadline()
	if !ok {
		deadline = time.Now().Add(time.Second)
	}
	_ = conn.SetDeadline(deadline)

	uri := script
	if query != "" {
		uri += "?" + query
	}
	var req bytes.Buffer
	writeRecord(&req, fcgiBeginRequest, []byte{0, fcgiResponder, 0, 0, 0, 0, 0, 0})
	var params bytes.Buffer
	for _, kv := range [][2]string{
		{"GATEWAY_INTERFACE", "CGI/1.1"},
		{"REQUEST_METHOD", "GET"},
		{"SCRIPT_NAME", script},
		{"SCRIPT_FILENAME", script},
		{"REQUEST_URI", uri},
		{"QUERY_STRING", query},
		{"SERVER_PROTOCOL", "HTTP/1.1"},
	} {
		writeParam(&params, kv[0], kv[1])
	}
	writeRecord(&req, fcgiParams, params.Bytes())
	writeRecord(&req, fcgiParams, nil)
	writeRecord(&req, fcgiStdin, nil)
	if _, err := conn.Write(req.Bytes()); err != nil {
		return nil, err
	}

	r := bufio.NewReader(conn)
	var out bytes.Buffer
	for {
		var h [8]byte
		if _, err := io.ReadFull(r, h[:]); err != nil {
			return nil, fmt.Errorf("reading FastCGI response: %w", err)
		}
		n := int(binary.BigEndian.Uint16(h[4:6]))
		pad := int(h[6])
		body := make([]byte, n+pad)
		if _, err := io.ReadFull(r, body); err != nil {
			return nil, err
		}
		switch h[1] {
		case fcgiStdout:
			if out.Len()+n > 4<<20 {
				return nil, errors.New("FastCGI response too large")
			}
			out.Write(body[:n])
		case fcgiEndRequest:
			return responseBody(out.Bytes()), nil
		}
	}
}

func writeRecord(w *bytes.Buffer, typ byte, content []byte) {
	h := [8]byte{1, typ, 0, 1}
	binary.BigEndian.PutUint16(h[4:6], uint16(len(content)))
	w.Write(h[:])
	w.Write(content)
}

func writeParam(w *bytes.Buffer, k, v string) {
	for _, n := range []int{len(k), len(v)} {
		if n < 128 {
			w.WriteByte(byte(n))
		} else {
			var b [4]byte
			binary.BigEndian.PutUint32(b[:], uint32(n)|1<<31)
			w.Write(b[:])
		}
	}
	w.WriteString(k)
	w.WriteString(v)
}

// responseBody 去掉 CGI 响应的头部。
func responseBody(b []byte) []byte {
	if i := bytes.Index(b, []byte("\r\n\r\n")); i >= 0 {
		return b[i+4:]
	} else if i := bytes.Index(b, []byte("\n\n")); i >= 0 {
		return b[i+2:]
	}
	return b
}
