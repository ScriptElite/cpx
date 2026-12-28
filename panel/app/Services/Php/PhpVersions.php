<?php

namespace App\Services\Php;

use App\Jobs\RunComponentOperation;
use App\Models\ComponentOperation;
use App\Models\PanelUpdate;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Components\Components;
use Illuminate\Support\Str;

/**
 * PHP 版本（服务 → PHP 版本）：服务器的默认版本（新站点使用）、各版本的
 * php.ini 默认值和扩展，以及每个站点的 PHP 设置和 PHP-FPM 进程池。
 * 安装和移除版本属于组件操作，与“软件”中的操作相同。
 */
class PhpVersions
{
    /**
     * 按版本显示的服务器级 php.ini 设置：
     * key => [标签, 类型, 帮助]。类型：size（128M）、seconds、int、onoff、
     * flag（1/0）、text。
     */
    public const INI = [
        'memory_limit' => ['Memory limit', 'size', 'The most memory a request may use.'],
        'upload_max_filesize' => ['Largest file upload', 'size', 'The size of a single uploaded file.'],
        'post_max_size' => ['Largest form submission', 'size', 'A whole request including files; must be larger than the upload limit.'],
        'max_execution_time' => ['Longest run time', 'seconds', 'Seconds; 0 means unlimited.'],
        'max_input_time' => ['Longest input read time', 'seconds', 'Seconds; raise it for large uploads.'],
        'max_input_vars' => ['Most form fields', 'int', '3000 or more is recommended for large menu and product forms.'],
        'max_file_uploads' => ['Max files per request', 'int', ''],
        'display_errors' => ['Show errors on the page', 'onoff', 'Keep it off on live sites; errors are written to the log.'],
        'allow_url_fopen' => ['Open remote addresses like files', 'onoff', 'Calls such as file_get_contents("https://...").'],
        'date.timezone' => ['Time zone', 'text', 'For example Asia/Shanghai.'],
        'session.gc_maxlifetime' => ['Session lifetime', 'seconds', 'Seconds.'],
        'opcache.enable' => ['OPcache', 'flag', 'Keeps compiled PHP code in memory; makes sites noticeably faster.'],
        'opcache.memory_consumption' => ['OPcache memory', 'int', 'MB.'],
        'opcache.interned_strings_buffer' => ['OPcache string memory', 'int', 'MB.'],
        'opcache.max_accelerated_files' => ['OPcache file count', 'int', '20000 or more for large applications.'],
        'opcache.validate_timestamps' => ['Check changed files', 'flag', 'If off, PHP-FPM must be restarted when the code changes.'],
        'opcache.revalidate_freq' => ['Check interval', 'seconds', 'Seconds.'],
    ];

    /**
     * 命令行（artisan、队列工作进程、调度器、Composer）保留自身取值的 INI
     * 设置；对应 agent 的 php.WebOnly。
     */
    public const WEB_ONLY = ['memory_limit', 'max_execution_time', 'max_input_time', 'display_errors'];

    /** 站点可覆盖的设置：key => [标签, 类型]。 */
    public const SITE_INI = [
        'memory_limit' => ['Memory limit', 'size'],
        'upload_max_filesize' => ['Largest file upload', 'size'],
        'post_max_size' => ['Largest form submission', 'size'],
        'max_execution_time' => ['Longest run time', 'seconds'],
        'max_input_time' => ['Longest input read time', 'seconds'],
        'max_input_vars' => ['Most form fields', 'int'],
        'display_errors' => ['Show errors on the page', 'onoff'],
    ];

    /** 客户的站点默认禁用的函数，除非按站点单独允许。 */
    public const DANGEROUS = ['exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'pcntl_exec', 'show_source'];

    /** Cpx 为每个进程池设置的设置项；永远不可更改。 */
    public const RESERVED = ['open_basedir', 'upload_tmp_dir', 'sys_temp_dir', 'session.save_path', 'error_log', 'log_errors',
        'disable_functions', 'disable_classes', 'extension', 'zend_extension', 'extension_dir', 'doc_root', 'user_dir'];

    /** 进程管理器：key => [标签, 说明]。 */
    public const PM = [
        'ondemand' => ['On demand (recommended)', 'Workers start with requests and stop when idle; uses little memory.'],
        'dynamic' => ['Kept ready', 'A few workers always wait ready; the first request is faster on busy sites.'],
        'static' => ['Fixed number', 'As many workers as the maximum always run; this uses the most memory.'],
    ];

    public const DEFAULT_MAX_CHILDREN = 10;

    /** 客户可为单个站点分配的最大 PHP 工作进程数。 */
    public const CUSTOMER_MAX_CHILDREN = 20;

    public const SIZE_PATTERN = '/^(-1|[1-9]\d{0,5}[KMG]?)$/i';

    /** agent 接受的 php.ini 名称和取值格式。 */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/';

    public const VALUE_PATTERN = '/^[A-Za-z0-9_.,:\/ +*@~=%-]*$/';

    /** @var list<string>|null */
    private ?array $installed = null;

    public function __construct(
        private readonly AgentClient $agent,
        private readonly Components $components,
    ) {}

    /**
     * 已安装的 PHP 版本，最新的在前；无法连接 agent 时返回 null。
     *
     * @return list<string>|null
     */
    public function installed(): ?array
    {
        if ($this->installed !== null) {
            return $this->installed;
        }
        try {
            $versions = array_values((array) ($this->agent->call('php.versions') ?? []));
        } catch (AgentException) {
            return null;
        }
        usort($versions, fn ($a, $b) => version_compare($b, $a));

        return $this->installed = $versions;
    }

    /**
     * 新站点使用的版本：PHP 页面上选定且已安装的版本，否则为已安装的最新版本。
     *
     * @param  list<string>|null  $available  可选择的版本（某个套餐的）
     */
    public function default(?array $available = null): ?string
    {
        $available ??= $this->installed() ?? [];
        usort($available, fn ($a, $b) => version_compare($b, $a));
        $chosen = Setting::get('php.default_version');

        return in_array($chosen, $available, true) ? $chosen : ($available[0] ?? null);
    }

    /**
     * 客户站点被禁用的函数。
     *
     * @return list<string>
     */
    public function disabledFunctions(): array
    {
        return Setting::get('php.disabled_functions', self::DANGEROUS);
    }

    /**
     * 某个版本的 php.ini 值、扩展以及 Cpx 的默认值。
     *
     * @return array<string, mixed>
     */
    public function info(string $version): array
    {
        return (array) $this->agent->call('php.info', ['version' => $version]);
    }

    /**
     * PHP 版本表格的各行（组件信息加上默认标记）。
     *
     * @return list<array<string, mixed>>|null
     */
    public function rows(?string &$error = null): ?array
    {
        $groups = $this->components->rows('php', $error);
        if ($groups === null) {
            return null;
        }
        $default = $this->default(array_values(array_map(fn ($r) => substr($r['id'], 3), array_filter($groups[''] ?? [], fn ($r) => $r['installed']))));

        return array_map(fn ($r) => [
            ...$r,
            'number' => substr($r['id'], 3),
            'sites' => Site::where('php_version', substr($r['id'], 3))->orderBy('domain')->pluck('domain')->all(),
            'default' => $r['installed'] && substr($r['id'], 3) === $default,
        ], $groups[''] ?? []);
    }

    /**
     * 开始安装或移除一个可选扩展。返回该操作，或无法开始的原因。
     */
    public function startExtension(string $version, string $name, bool $remove, ?User $user): ComponentOperation|string
    {
        if (! preg_match('/^\d\.\d$/', $version) || ! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
            return __('This extension cannot be managed here.');
        }
        if (ComponentOperation::running()->exists() || $this->components->databaseSetupRunning()) {
            return __('Another installation is running. Try again when it finishes.');
        }
        if (PanelUpdate::running()->exists()) {
            return __('Cpx is updating. Try again when it finishes.');
        }
        $operation = ComponentOperation::create([
            'component' => 'php'.$version,
            'action' => $remove ? 'ext-remove' : 'ext-install',
            'detail' => $name,
            'run' => 'c'.Str::lower(Str::random(23)),
            'user_id' => $user?->id,
        ]);
        RunComponentOperation::dispatch($operation);

        return $operation;
    }

    /**
     * 软件包列表上次检查更新的时间（在 rows() 之后）。
     */
    public function checkedAt(): ?string
    {
        return $this->components->checkedAt();
    }

    /**
     * php.ini 大小（如 128M 或 1G）对应的兆字节数；-1 或无效值返回 null。
     */
    public static function megabytes(?string $value): ?int
    {
        if ($value === null || ! preg_match('/^(\d+)([KMG]?)$/i', trim($value), $m)) {
            return null;
        }

        return match (strtoupper($m[2])) {
            'G' => (int) $m[1] * 1024,
            'M' => (int) $m[1],
            'K' => intdiv((int) $m[1], 1024),
            default => intdiv((int) $m[1], 1024 * 1024),
        };
    }

    /**
     * 解析自定义指令，每行一个 “name = value”。返回指令，或以消息形式返回
     * 第一个问题。
     *
     * @return array<string, string>|string
     */
    public static function parseCustom(string $text, bool $customer): array|string
    {
        $out = [];
        foreach (preg_split('/\R/', $text) as $i => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, ';') || str_starts_with($line, '#')) {
                continue;
            }
            if (! str_contains($line, '=')) {
                return __('Line :i. is not in the "name = value" form.', ['i' => ($i + 1)]);
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $value = trim($value, '"');
            if (! preg_match(self::KEY_PATTERN, $key) || strlen($key) > 64) {
                return __('":key" is not a valid php.ini name.', ['key' => $key]);
            }
            if (in_array($key, self::RESERVED, true) || ($customer && in_array($key, ['auto_prepend_file', 'auto_append_file'], true))) {
                return __(':key is set by Cpx and cannot be changed.', ['key' => $key]);
            }
            if (array_key_exists($key, self::SITE_INI)) {
                return __('Use the field above for :key.', ['key' => $key]);
            }
            if (! preg_match(self::VALUE_PATTERN, $value) || strlen($value) > 200) {
                return __('The value of :key may contain only letters, digits, spaces and . , : / + * @ ~ = % _ -', ['key' => $key]);
            }
            $out[$key] = $value;
        }
        if (count($out) > 30) {
            return __('At most 30 custom directives can be added.');
        }

        return $out;
    }

    /**
     * agent 的 site.apply 会为站点的 PHP 收到什么：其自身设置、套餐的内存
     * 上限以及客户站点默认禁用的函数。返回 null 表示沿用服务器默认值。
     *
     * @return array<string, mixed>|null
     */
    public function siteSpec(Site $site): ?array
    {
        $s = $site->php_settings ?? [];
        $customer = $site->customer();
        $values = [];
        $admin = [];
        foreach (self::SITE_INI as $key => $_) {
            $v = $s['ini'][$key] ?? null;
            if ($v !== null && $v !== '') {
                $values[$key] = (string) $v;
            }
        }
        $custom = self::parseCustom((string) ($s['custom'] ?? ''), $customer !== null);
        if (is_array($custom)) {
            $values += $custom;
        }
        // 客户的内存上限是一道天花板，站点代码无法通过 ini_set 提高。
        $cap = $customer?->package?->max_php_memory_mb;
        if ($cap !== null) {
            $own = self::megabytes($values['memory_limit'] ?? null);
            unset($values['memory_limit']);
            $admin['memory_limit'] = ($own !== null && $own <= $cap ? $own : min($cap, $this->serverMemory($site->php_version) ?? 256)).'M';
        }
        $spec = [];
        if ($values !== []) {
            $spec['values'] = $values;
        }
        if ($admin !== []) {
            $spec['admin_values'] = $admin;
        }
        if ($customer !== null && ! ($s['allow_functions'] ?? false)) {
            $spec['disable_functions'] = $this->disabledFunctions();
        }
        foreach (['pm', 'max_children', 'max_requests', 'request_timeout'] as $key) {
            if (! empty($s[$key])) {
                $spec[$key] = $key === 'pm' ? (string) $s[$key] : (int) $s[$key];
            }
        }
        if (($spec['pm'] ?? null) === 'ondemand') {
            unset($spec['pm']);
        }
        if (($body = self::megabytes($values['post_max_size'] ?? null)) !== null && $body > 0) {
            $spec['body_mb'] = $body;
        }

        return $spec === [] ? null : $spec;
    }

    /**
     * 某版本的站点默认获得的内存上限（MB），按上次读取的结果。
     */
    public function serverMemory(string $version): ?int
    {
        return self::megabytes(Setting::get('php.memory.'.$version));
    }

    /**
     * 记住某版本的默认内存上限，供客户的上限使用。
     *
     * @param  array<string, mixed>  $info  php.info 的返回结果
     */
    public function remember(array $info): void
    {
        if (isset($info['version'], $info['values']['memory_limit'])) {
            Setting::put('php.memory.'.$info['version'], $info['values']['memory_limit']);
        }
    }
}
