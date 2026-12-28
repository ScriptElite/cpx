// Package rpc 在 Unix socket 上实现一个极简的 JSON-RPC 2.0 服务器。
//
// 每个连接承载以换行分隔的 JSON 请求和响应。面板（非特权的 PHP）是唯一
// 预期的客户端；访问由 socket 的文件模式和组所有权控制。
package rpc

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"net"
	"sync"

	"github.com/ScriptElite/cpx/agent/internal/i18n"
)

// 标准 JSON-RPC 2.0 错误码。
const (
	CodeParseError     = -32700
	CodeInvalidRequest = -32600
	CodeMethodNotFound = -32601
	CodeInvalidParams  = -32602
	CodeInternalError  = -32603

	// CodeOperationFailed 是 Cpx 的服务器错误：请求合法但服务器更改失败。
	// 消息说明原因。
	CodeOperationFailed = -32000
)

// maxRequestBytes 限制单行请求的大小：上传以几兆字节的 base64 块到达。
const maxRequestBytes = 16 << 20

// Request 是一个 JSON-RPC 2.0 请求。
type Request struct {
	JSONRPC string          `json:"jsonrpc"`
	ID      json.RawMessage `json:"id,omitempty"`
	Method  string          `json:"method"`
	Params  json.RawMessage `json:"params,omitempty"`
	// Locale 是 Cpx 的补充：该调用所针对的面板用户的语言，用于写给人的
	// 消息（见 i18n）。
	Locale string `json:"locale,omitempty"`
}

// Response 是一个 JSON-RPC 2.0 响应。
type Response struct {
	JSONRPC string          `json:"jsonrpc"`
	ID      json.RawMessage `json:"id"`
	Result  any             `json:"result,omitempty"`
	Error   *Error          `json:"error,omitempty"`
}

// Error 是一个 JSON-RPC 2.0 错误对象。
type Error struct {
	Code    int    `json:"code"`
	Message string `json:"message"`
}

func (e *Error) Error() string { return e.Message }

// HandlerFunc 处理一个方法调用。返回 *Error 会设置其错误码；
// 任何其他错误都作为内部错误报告。
type HandlerFunc func(ctx context.Context, params json.RawMessage) (any, error)

// Server 将 JSON-RPC 请求分发给已注册的处理函数。
type Server struct {
	mu       sync.RWMutex
	handlers map[string]HandlerFunc
	log      *slog.Logger
}

// NewServer 返回一个未注册任何方法的服务器。
func NewServer(log *slog.Logger) *Server {
	if log == nil {
		log = slog.Default()
	}
	return &Server{handlers: map[string]HandlerFunc{}, log: log}
}

// Handle 为 method 注册一个处理函数。
func (s *Server) Handle(method string, h HandlerFunc) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.handlers[method] = h
}

// Serve 接受连接，直到 ctx 被取消或监听器失败。
func (s *Server) Serve(ctx context.Context, ln net.Listener) error {
	go func() {
		<-ctx.Done()
		ln.Close()
	}()
	var wg sync.WaitGroup
	defer wg.Wait()
	for {
		conn, err := ln.Accept()
		if err != nil {
			if ctx.Err() != nil || errors.Is(err, net.ErrClosed) {
				return nil
			}
			return err
		}
		wg.Add(1)
		go func() {
			defer wg.Done()
			s.ServeConn(ctx, conn)
		}()
	}
}

// ServeConn 在一个连接上处理请求，直到它关闭。
func (s *Server) ServeConn(ctx context.Context, conn net.Conn) {
	defer conn.Close()
	go func() {
		<-ctx.Done()
		conn.Close()
	}()

	scanner := bufio.NewScanner(conn)
	scanner.Buffer(make([]byte, 0, 64*1024), maxRequestBytes)
	enc := json.NewEncoder(conn)

	for scanner.Scan() {
		resp, ok := s.dispatch(ctx, scanner.Bytes())
		if !ok {
			continue // 通知：不返回响应
		}
		if err := enc.Encode(resp); err != nil {
			s.log.Warn("write response", "err", err)
			return
		}
	}
	if err := scanner.Err(); err != nil {
		_ = enc.Encode(errorResponse(nil, CodeInvalidRequest, "request too large"))
	}
}

// dispatch 解码并运行一个请求。对通知而言 ok 为 false。
func (s *Server) dispatch(ctx context.Context, line []byte) (resp Response, ok bool) {
	var req Request
	if err := json.Unmarshal(line, &req); err != nil {
		return errorResponse(nil, CodeParseError, "parse error"), true
	}
	if req.JSONRPC != "2.0" || req.Method == "" {
		return errorResponse(req.ID, CodeInvalidRequest, "invalid request"), true
	}
	isNotification := len(req.ID) == 0

	s.mu.RLock()
	h, found := s.handlers[req.Method]
	s.mu.RUnlock()
	if !found {
		return errorResponse(req.ID, CodeMethodNotFound, "method not found"), !isNotification
	}

	result, err := h(i18n.WithLocale(ctx, req.Locale), req.Params)
	if err != nil {
		var rpcErr *Error
		if errors.As(err, &rpcErr) {
			return errorResponse(req.ID, rpcErr.Code, rpcErr.Message), !isNotification
		}
		s.log.Error("handler failed", "method", req.Method, "err", err)
		return errorResponse(req.ID, CodeInternalError, "internal error"), !isNotification
	}
	return Response{JSONRPC: "2.0", ID: req.ID, Result: result}, !isNotification
}

func errorResponse(id json.RawMessage, code int, msg string) Response {
	if len(id) == 0 {
		id = json.RawMessage("null")
	}
	return Response{JSONRPC: "2.0", ID: id, Error: &Error{Code: code, Message: msg}}
}
