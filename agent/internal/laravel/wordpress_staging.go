package laravel

import (
	"bytes"
	"context"
	_ "embed"
	"errors"
	"fmt"
	"strings"
)

// WordPress 的预发布副本（历史遗留文本中的“复制站点”）运行在正式站点的数据上：
// 若不加以处理，它会向正式站点的客户发送邮件（订单、密码重置、新闻通讯），
// 并运行他们的定时任务（订阅、导入）。当安装的地址为副本的地址时，
// 下面的 must-use 插件会阻止这两者；当副本发布到正式站点时，该插件会被移除。

// wpStagingPlugin 是预发布插件，相对于该目录。
const wpStagingPlugin = "wp-content/mu-plugins/cpx-staging.php"

//go:embed wordpress-staging.php
var wpStagingPHP []byte

// WPStaging 说明预发布副本限制在自身范围内的行为。
type WPStaging struct {
	// Mail 阻止邮件外发。
	Mail bool `json:"mail"`
	// Cron 阻止定时任务（WP-Cron）运行。
	Cron bool `json:"cron"`
}

// WPStagingSpec 为安装放置预发布插件；当 Staging 为 nil 或不阻止任何行为时移除它。
type WPStagingSpec struct {
	App
	Staging *WPStaging `json:"staging"`
}

// wpStagingContent 是站点地址（域名及其 www. 对应项）对应的插件。
func wpStagingContent(domain string, s WPStaging) []byte {
	domain = strings.ToLower(domain)
	hosts := fmt.Sprintf("['%s', '%s']", domain, "www."+domain)
	if twin, ok := strings.CutPrefix(domain, "www."); ok {
		hosts = fmt.Sprintf("['%s', '%s']", domain, twin)
	}
	b := bytes.Replace(wpStagingPHP, []byte("/*HOSTS*/[]"), []byte(hosts), 1)
	b = bytes.Replace(b, []byte("/*MAIL*/false"), []byte(fmt.Sprint(s.Mail)), 1)
	return bytes.Replace(b, []byte("/*CRON*/false"), []byte(fmt.Sprint(s.Cron)), 1)
}

// WordPressStaging 写入或移除预发布插件。它报告之后插件是否已就位。
func (m *Manager) WordPressStaging(ctx context.Context, spec WPStagingSpec) (bool, error) {
	if err := m.validateWP(spec.App); err != nil {
		return false, err
	}
	abs := spec.dir() + "/" + wpStagingPlugin
	if spec.Staging == nil || (!spec.Staging.Mail && !spec.Staging.Cron) {
		if m.exists(abs) {
			if _, err := m.userRun(ctx, spec.Target, "/", "rm", "-f", abs); err != nil {
				return true, &OperationError{errors.New("removing the staging plugin failed")}
			}
		}
		return false, nil
	}
	want := wpStagingContent(spec.Domain, *spec.Staging)
	if have, err := m.readFile(ctx, spec.Target, abs, 64<<10); err == nil && bytes.Equal(have, want) {
		return true, nil
	}
	if !m.isDir(spec.dir() + "/wp-content") {
		return false, &OperationError{errors.New("this WordPress has no wp-content folder")}
	}
	if _, err := m.userRun(ctx, spec.Target, "/", "mkdir", "-p", spec.dir()+"/wp-content/mu-plugins"); err != nil {
		return false, &OperationError{errors.New("creating wp-content/mu-plugins failed")}
	}
	if err := m.writeFile(ctx, spec.Target, abs, want, "0644"); err != nil {
		return false, &OperationError{err}
	}
	return true, nil
}
