package mail

import (
	"context"
	"encoding/json"
	"sort"
	"strings"
	"time"

	"github.com/ScriptElite/cpx/agent/internal/host"
	"github.com/ScriptElite/cpx/agent/internal/hostname"
)

// Queue 是 Postfix 的邮件队列：等待投递的邮件。
type Queue struct {
	Installed bool `json:"installed"`
	// Active 表示正在投递，Deferred 表示投递失败后等待重试，
	// Hold 表示被搁置、等待释放。
	Active   int `json:"active"`
	Deferred int `json:"deferred"`
	Hold     int `json:"hold"`
	// Domains 按发件人域对邮件分组，数量最多的在前。
	Domains []QueueDomain `json:"domains"`
	// Messages 是最早的邮件（最多 200 封）。
	Messages []QueueMessage `json:"messages"`
}

// QueueDomain 是队列中由某个发件人域发出的部分。
type QueueDomain struct {
	Domain   string    `json:"domain"`
	Active   int       `json:"active"`
	Deferred int       `json:"deferred"`
	Hold     int       `json:"hold"`
	Oldest   time.Time `json:"oldest"`
	// Reason 是最常见的投递问题。
	Reason string `json:"reason"`
}

// QueueMessage 是一封排队中的邮件。
type QueueMessage struct {
	ID         string    `json:"id"`
	Queue      string    `json:"queue"`
	Sender     string    `json:"sender"`
	Recipients []string  `json:"recipients"`
	Arrived    time.Time `json:"arrived"`
	Size       int       `json:"size"`
	Reason     string    `json:"reason"`
}

type postqueueEntry struct {
	Queue      string `json:"queue_name"`
	ID         string `json:"queue_id"`
	Arrival    int64  `json:"arrival_time"`
	Size       int    `json:"message_size"`
	Sender     string `json:"sender"`
	Recipients []struct {
		Address string `json:"address"`
		Reason  string `json:"delay_reason"`
	} `json:"recipients"`
}

func (m *Manager) postfixInstalled() bool { return m.exists("/usr/sbin/postfix") }

// readQueue 用 "postqueue -j" 列出队列。
func (m *Manager) readQueue(ctx context.Context) ([]postqueueEntry, error) {
	out, err := m.h.Run(ctx, host.Command{Name: "postqueue", Args: []string{"-j"}})
	if err != nil {
		return nil, &OperationError{err}
	}
	var list []postqueueEntry
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimSpace(line)
		if !strings.HasPrefix(line, "{") {
			continue
		}
		var e postqueueEntry
		if json.Unmarshal([]byte(line), &e) == nil && e.ID != "" {
			list = append(list, e)
		}
	}
	return list, nil
}

func senderDomain(sender string) string {
	_, d, ok := strings.Cut(sender, "@")
	if !ok || sender == "" {
		// 退信的发送者为空。
		return ""
	}
	return strings.ToLower(d)
}

// Queue 返回邮件队列。
func (m *Manager) Queue(ctx context.Context) (Queue, error) {
	q := Queue{Domains: []QueueDomain{}, Messages: []QueueMessage{}}
	if !m.postfixInstalled() {
		return q, nil
	}
	q.Installed = true
	list, err := m.readQueue(ctx)
	if err != nil {
		return q, err
	}
	sort.Slice(list, func(i, j int) bool { return list[i].Arrival < list[j].Arrival })
	domains := map[string]*QueueDomain{}
	reasons := map[string]map[string]int{}
	for _, e := range list {
		d := senderDomain(e.Sender)
		qd := domains[d]
		if qd == nil {
			qd = &QueueDomain{Domain: d, Oldest: time.Unix(e.Arrival, 0).UTC()}
			domains[d] = qd
			reasons[d] = map[string]int{}
		}
		msg := QueueMessage{ID: e.ID, Queue: e.Queue, Sender: e.Sender, Recipients: []string{}, Arrived: time.Unix(e.Arrival, 0).UTC(), Size: e.Size}
		for _, r := range e.Recipients {
			msg.Recipients = append(msg.Recipients, r.Address)
			if r.Reason != "" && msg.Reason == "" {
				msg.Reason = r.Reason
			}
		}
		if msg.Reason != "" {
			reasons[d][shortReason(msg.Reason)]++
		}
		switch e.Queue {
		case "active", "incoming", "maildrop":
			q.Active++
			qd.Active++
		case "hold":
			q.Hold++
			qd.Hold++
		default:
			q.Deferred++
			qd.Deferred++
		}
		if len(q.Messages) < 200 {
			q.Messages = append(q.Messages, msg)
		}
	}
	for d, qd := range domains {
		best := 0
		for r, n := range reasons[d] {
			if n > best || (n == best && r < qd.Reason) {
				qd.Reason, best = r, n
			}
		}
		q.Domains = append(q.Domains, *qd)
	}
	sort.Slice(q.Domains, func(i, j int) bool {
		a, b := q.Domains[i], q.Domains[j]
		if ta, tb := a.Active+a.Deferred+a.Hold, b.Active+b.Deferred+b.Hold; ta != tb {
			return ta > tb
		}
		return a.Domain < b.Domain
	})
	return q, nil
}

// shortReason 保留投递问题的第一句。
func shortReason(r string) string {
	r = strings.TrimSpace(r)
	if len(r) > 160 {
		r = r[:160] + "…"
	}
	return r
}

// FlushQueue 要求 Postfix 立即重试所有延迟的邮件。
func (m *Manager) FlushQueue(ctx context.Context) error {
	if !m.postfixInstalled() {
		return ErrNotSetUp
	}
	if _, err := m.h.Run(ctx, host.Command{Name: "postqueue", Args: []string{"-f"}}); err != nil {
		return &OperationError{err}
	}
	return nil
}

// HoldDomain 搁置某个发件人域在队列中的邮件，使发送垃圾邮件的站点
// 停止发信；ReleaseDomain 会释放它们。Postfix 当前正在投递的邮件会
// 让它完成本次尝试。空的域表示退信（没有发件人）。两者都返回发生
// 变化的邮件数量。
func (m *Manager) HoldDomain(ctx context.Context, domain string) (int, error) {
	return m.moveDomain(ctx, domain, true)
}

// ReleaseDomain 释放某个发件人域被搁置的邮件。
func (m *Manager) ReleaseDomain(ctx context.Context, domain string) (int, error) {
	return m.moveDomain(ctx, domain, false)
}

func (m *Manager) moveDomain(ctx context.Context, domain string, hold bool) (int, error) {
	domain = strings.ToLower(strings.TrimSpace(domain))
	if domain != "" {
		if err := hostname.Validate(domain); err != nil {
			return 0, invalid("%s", err.Error())
		}
	}
	if !m.postfixInstalled() {
		return 0, ErrNotSetUp
	}
	list, err := m.readQueue(ctx)
	if err != nil {
		return 0, err
	}
	var ids []string
	for _, e := range list {
		if senderDomain(e.Sender) != domain || (e.Queue == "hold") != !hold || (hold && e.Queue == "active") {
			continue
		}
		ids = append(ids, e.ID)
	}
	if len(ids) == 0 {
		return 0, nil
	}
	flag := "-H"
	if hold {
		flag = "-h"
	}
	// "-" 表示从标准输入读取队列 ID。
	if _, err := m.h.Run(ctx, host.Command{Name: "postsuper", Args: []string{flag, "-"}, Stdin: []byte(strings.Join(ids, "\n") + "\n")}); err != nil {
		return 0, &OperationError{err}
	}
	return len(ids), nil
}
