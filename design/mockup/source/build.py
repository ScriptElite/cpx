#!/usr/bin/env python3
"""编译 Cpx 页面：pages/<名称>.html（main 内容 + 可选 <script>）-> out/<名称>.html"""
import os, sys
D = os.path.dirname(os.path.abspath(__file__))
PAGES = {
  'index': 'Cpx 面板', 'live-monitor': 'Cpx 实时监控', 'ai-assistant': 'Cpx AI 助手',
  'sites': 'Cpx 站点', 'site-detail': 'Cpx 站点详情', 'laravel': 'Cpx Laravel',
  'dns': 'Cpx DNS', 'dns-detail': 'Cpx DNS 记录', 'laravel-detail': 'Cpx Laravel 应用', 'mail-detail': 'Cpx 邮箱', 'files-detail': 'Cpx 文件管理器', 'php-settings': 'Cpx PHP 与 Web 服务器', 'mail': 'Cpx 邮件', 'databases': 'Cpx 数据库',
  'ssl': 'Cpx SSL', 'security': 'Cpx 安全',
  'backups': 'Cpx 备份', 'services': 'Cpx 服务', 'customers': 'Cpx 客户',
  'components': 'Cpx 软件管理', 'settings': 'Cpx 设置', 'updates': 'Cpx 更新',
}
ACTIVE_ALIAS = {'site-detail': 'sites', 'dns-detail': 'dns', 'laravel-detail': 'laravel', 'mail-detail': 'mail', 'files-detail': 'sites', 'php-settings': 'sites', 'updates': 'settings'}
NAV = [
  (None, [('index', 'layout-dashboard', '概览', ''), ('live-monitor', 'activity', '实时监控', 'crit:2'), ('ai-assistant', 'sparkles', 'Cpx AI', '')]),
  ('托管', [('sites', 'globe', '站点', '24'), ('laravel', 'layers', 'Laravel', '7'), ('dns', 'network', '域名与 DNS', ''),
                  ('mail', 'mail', '邮件', ''), ('databases', 'database', '数据库', ''), ('ssl', 'shield-check', 'SSL 证书', '')]),
  ('账户', [('customers', 'users', '客户与套餐', '')]),
  ('服务器', [('security', 'shield-alert', '安全', ''), ('backups', 'archive', '备份', ''), ('services', 'server-cog', '服务', ''), ('components', 'package-plus', '软件管理', ''),
              ('settings', 'settings', '工具与设置', '')]),
]
def nav(active):
    active = ACTIVE_ALIAS.get(active, active)
    out = ['<nav class="flex-1 overflow-y-auto scroll-thin px-3 py-4 space-y-6 text-[13.5px]" aria-label="主菜单">']
    for g, items in NAV:
        out.append('      <div>')
        if g: out.append(f'        <p class="px-3 mb-1.5 text-2xs uppercase tracking-[.08em] text-nav-muted font-medium">{g}</p>')
        out.append('        <div class="space-y-0.5">')
        for key, icon, label, badge in items:
            on = key == active
            cls = 'bg-nav-active text-white font-medium' if on else 'text-nav-fg/80 hover:bg-nav-active hover:text-white'
            ic = ' text-accent' if on else ''
            b = ''
            if badge.startswith('crit:'):
                b = f'<span class="ml-auto min-w-5 h-5 px-1.5 rounded-full bg-crit text-on-crit text-2xs font-semibold grid place-items-center num">{badge[5:]}</span>'
            elif badge:
                b = f'<span class="ml-auto text-2xs text-nav-muted num">{badge}</span>'
            cur = ' aria-current="page"' if on else ''
            out.append(f'          <a href="{key}.html"{cur} class="flex items-center gap-3 px-3 h-9 rounded-md {cls}"><i data-lucide="{icon}" class="w-4 h-4{ic}"></i>{label}{b}</a>')
        out.append('        </div>\n      </div>')
    out.append('    </nav>')
    return '\n'.join(out)
def wrap(h, b):
    return ('<!doctype html>\n<html lang="zh-CN">\n<head>\n<meta charset="utf-8">\n'
            '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">\n' + h + '</head>\n<body>\n' + b + '</body>\n</html>\n')
def build(name):
    head = open(f'{D}/src/head.html').read().replace('{{TITLE}}', PAGES[name])
    top = open(f'{D}/src/shell-top.html').read().replace('{{NAV}}', nav(name))
    bottom = open(f'{D}/src/shell-bottom.html').read()
    body = top + open(f'{D}/pages/{name}.html').read() + '\n' + bottom
    open(f'{D}/out/{name}.html', 'w').write(wrap(head, body))
    if name == 'index':
        open(f'{D}/out/_index-fragment.html', 'w').write(head + body)
if __name__ == '__main__':
    names = sys.argv[1:] or [n for n in PAGES if os.path.exists(f'{D}/pages/{n}.html')]
    for n in names: build(n); print('built', n)
