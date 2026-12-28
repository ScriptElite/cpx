# Cpx 界面编写指南

Cpx：开源的 Web 托管面板（Plesk/cPanel 替代方案），内置强大的 Laravel 工具集与 AI（Claude）。界面语言为简体中文。

## 文件结构
- `pages/<名称>.html` = 仅包含 `<main>` 标签的**内容**，其后可选一个 `<script>` 块。侧边栏、顶部栏、AI 抽屉、通知（toast）、主题、图标都在公共外壳中（`src/`）。不要修改它们。
- 构建：`python3 build.py <名称>` -> `out/<名称>.html`。检查：`NODE_PATH=$(npm root -g) node check.js <名称>` -> `shots/<名称>-desktop.png`（浅色主题 1440）和 `shots/<名称>-mobile.png`（深色主题 400）。scrollWidth 必须等于 viewport，且不得出现错误。
- 示例：`pages/index.html`（主面板）和 `ds-body.html`（设计系统）。沿用相同的视觉语言、类名和密度。

## 公共外壳提供的能力
- `<main>` 已通过 `space-y-6` 提供纵向间距；页面直接排列各个区块。
- 带有 `data-toast="消息"` 的每个按钮被点击时会显示通知；若加上 `data-undo="1"`，会出现"撤销"。通过 JS 调用：`toast('消息', true)`。
- `<svg class="spark w-full h-12" data-values="1,2,3" data-color="accent|info|warn|ok|crit" viewBox="0 0 200 48" preserveAspectRatio="none"></svg>` 迷你图表；若动态添加，需调用 `renderSparks(el)`。
- Lucide 图标：`<i data-lucide="activity" class="w-4 h-4"></i>`（lucide 0.460.0 的名称）。若用 JS 添加 HTML，最后需调用 `lucide.createIcons()`。
- 页面脚本在公共脚本之前执行；在点击处理函数中可以使用 `toast`、`renderSparks`、`lucide`。

## 视觉规则
- 颜色只能使用 token 类名：bg、surface、surface-2、line、fg、muted、accent、accent-fg、accent-soft、ok/ok-soft、warn/warn-soft、crit/crit-soft/on-crit、info/info-soft。绝不使用 hex、`text-white`（红色按钮上用 `text-on-crit`）、`gray-*`、`blue-*` 等。浅色/深色主题会自动生效。
- 状态颜色含义：ok 表示没有问题，warn 表示需要关注，crit 表示访客正在受影响，info 表示进行中的任务。accent 仅用于主要操作、链接、Cpx 和 AI。
- 字体：IBM Plex Sans；域名、IP、路径、命令、版本、hash、记录值使用 `font-mono`。数字使用 `num` 类（tabular）。中文数字格式：1,240、21.4 GB、92%；时间采用 24 小时制（23:41）。
- 尺寸：页面标题 `text-[22px] font-semibold tracking-tight`；区块标题 `text-[14.5px] font-semibold`；正文 13–13.5px；标签 `text-2xs uppercase tracking-[.06em] text-muted font-medium`。
- 区块卡片：`rounded-xl border border-line bg-surface`，标题栏 `flex items-center gap-3 px-5 h-12 border-b border-line`。阴影只用于浮层。
- 按钮：主要 `h-9 px-3.5 rounded-md bg-accent text-accent-fg hover:brightness-110 text-[13.5px] font-medium`；次要 `border border-line bg-surface hover:bg-surface-2`；小号 `h-8 px-3 text-[13px]`；危险 `bg-crit text-on-crit`；干预 `bg-fg text-bg`。
- 徽章：`inline-flex items-center gap-1.5 text-2xs font-medium px-2 py-0.5 rounded-full bg-ok-soft text-ok` + `<i class="w-1.5 h-1.5 rounded-full bg-ok"></i>`。
- 提示行：左侧边缘 `absolute left-0 inset-y-0 w-1 bg-warn` 竖条 + 图标 + 加粗标题 + 带数字的说明 + 最多两个操作。
- 选项卡（页面内）：带下划线的选项卡（参考 ds-body.html 中"选项卡与表格"示例）。选项卡要真正可用（用少量 JS 切换面板），默认选项卡应有内容。
- 表格：放在 `<div class="relative overflow-x-auto scroll-thin">` 中，表格加 `min-w-[...]`；需要时单元格加 `whitespace-nowrap`。Grid/flex 子元素加 `min-w-0`。
- 页面顶部：标题 + 一行上下文说明（`text-[13px] text-muted`）在左侧，主要操作在右侧。若有"需要关注的事项"，先显示它，再显示摘要，最后显示细节。
- 手机宽度（400px）下不得出现横向滚动；网格必须降为单列。
- 不使用 emoji、渐变、装饰性点缀。若需要空状态，参考 ds-body.html 的示例。
- 文案：按钮说明它将做什么（"添加记录"、"恢复备份"），错误提示说明如何修复。用户熟悉的名称在前，技术名称以 mono 字体紧随其后。不可逆操作（删除、恢复）需要确认弹窗；可撤销的操作在 toast 中提供"撤销"。
- AI：与页面相关的"Cpx AI"建议/摘要最多出现一处，使用 `bg-accent-soft/60` 背景，带 sparkles 图标。AI 无需确认即可执行的只有 IP 封禁和临时资源限制；其余建议都以"批准 / 取消"卡片呈现。

## 公共示例数据宇宙（请一致使用）
- 服务器 `srv-sh-01`，Ubuntu 24.04.1 LTS，8 核，32 GB，480 GB NVMe，IPv4 `203.0.113.21`，IPv6 `2001:db8:4:2a::21`。已安装 Cpx 1.4.1，1.4.2 已就绪。管理员：张伟。其他用户：李娜（客户负责人）。
- 24 个站点。重要的有：shoponline.com（WordPress/Woo，当前正遭受攻击，PHP 池 12/12）、logistics.example + panel.logistics.example（Laravel 12，队列被阻塞的 SendInvoiceJob）、api.logistics.example（Laravel 12，健康，版本 #148 8f3c2a1）、staging.logistics.example（上次部署在 migrate 步骤失败）、news.atlas.example（Laravel 11，群发 1,840 封/小时）、coffee.example（WooCommerce）和 old.coffee.example（SSL 6 天后到期，A 记录指向另一台服务器 104.21.8.17）、clinic.example（静态 + PHP 8.4）、atlas.example、logistics.example。
- 客户：商城在线、快捷物流、阿特拉斯出版、咖啡工坊、蓝色诊所（以及若干小客户）。套餐：入门版、专业版、Laravel 专业版、企业版。
- 攻击者 IP：45.155.205.233、193.42.33.117、103.153.79.6；AI 自动封禁的 185.220.101.47（23:41）。当前时间约为 23:50。
- 服务栈：Nginx 1.26.2、PHP-FPM 8.3/8.4/8.5、MySQL 8.4.3（客户）、PostgreSQL 17.2（面板）、Redis 7.4.1、PowerDNS 4.9.2、Postfix 3.8.6、Dovecot 2.3.21、Rspamd 3.10、Roundcube、Let's Encrypt、nftables + fail2ban + ModSecurity/Coraza WAF、cgroup v2 按站点限额。

## 第二轮：简洁内页规则（与上述内容冲突时，以本规则为准）
反馈："内页过于杂乱，请参考 Plesk 和 cPanel。"第一轮的页面（pages-v1/）密度过高。新范式类似 Plesk 和 cPanel 的工具页面：每个页面只做一件事。
参考页面：`pages/mail.html`（列表页范式）和 `pages/site-detail.html`（cPanel 风格的工具网格）。请将它们直接作为模板照搬。

页面结构，依次为：
1. 标题（h1）+ 一行简洁说明（"管理邮箱……"）。右侧最多一个选择器（域名/站点/应用）或 1–2 个按钮。
2. 单个区块卡片。内部最多 4 个选项卡（不需要就不要选项卡）。
3. 选项卡内部：工具栏（主要"新建/添加 X" + 依赖选中的"删除"等 1–2 个次要按钮 + 右侧搜索），其下方只有一张表格。表格最多 5–6 列。每行最多一个行内操作（"删除"、"编辑"）。
4. 设置选项卡像 Plesk 表单：左侧标签（220px），右侧字段，行使用 `divide-y`，最底部是"保存 / 取消"。较少使用的设置放在 `<details>` "高级"下并默认收起。
5. 创建/编辑：小型模态表单（3–5 个字段）。删除和不可逆操作：确认模态框。

禁止（在内容页中）：指标卡片/迷你趋势条、"需要注意的事项"列表、AI 建议卡片、并排的多个区块卡片、同一页面同时出现多张表格、侧栏图表、装饰性说明、像第一轮那样把所有内容塞进一屏。如果某问题确实与该页面的对象相关，就在表格行中用徽章显示（例如 SSL 行的"剩余 6 天"提示徽章），不要单独开提示块。最多允许一行信息条作为例外。
AI 只存在于顶部栏的 Cpx AI 抽屉中以及它自己的页面上。
中文命名要贴近 cPanel/Plesk 用户的习惯："邮箱"、"DNS 记录"、"计划任务"、"数据库用户"。
目标：页面文件小于 20 KB；首屏只呈现一张表格或一个表单。
使用 `hidden` 属性来隐藏（CSS 中有 `[hidden]{display:none!important}`）。
- 管理多个对象（DNS、站点等）的区块：先显示对象列表，点击行后进入该对象的详情页（类似 Plesk）。详情页中包含面包屑导航和"返回列表"。DNS 和 Laravel 明确要求如此；邮件和文件管理器也一样。生成列表页请使用 mklist.py。

## 原创性规则（2026-10-18）
可以参考 Plesk 和 cPanel 的运作方式（列表 → 详情、站点内工具、按站点选择 Web 服务器），但外观不得逐字复制：不照搬它们的选项卡名称、菜单/工具名称及顺序、图标、颜色、页面布局和说明文案。Cpx 使用自己的布局、名称和文案。本内容不构成法律意见；发布前应咨询律师。
