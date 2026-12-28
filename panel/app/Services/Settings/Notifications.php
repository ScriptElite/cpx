<?php

namespace App\Services\Settings;

use App\Models\Certificate;
use App\Models\Customer;
use App\Models\NotificationEvent;
use App\Models\Setting;
use App\Models\TuningChange;
use App\Models\User;
use App\Services\Backups\Backups;
use App\Services\Customers\Quotas;
use App\Services\Customers\UsageNotices;
use App\Services\Sites\SiteProblems;
use App\Services\System\SystemServices;
use App\Services\Updates\Updates;
use App\Support\Locales;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * 设置 → 通知：当出现需要管理员关注的情况时发送电子邮件和 Webhook：
 * 证书、备份、更新、磁盘空间、已停止的服务、无响应的站点、失败的部署、
 * 失败的定时任务、崩溃的队列工作进程。
 *
 * cpx:notify 会将当前存在的问题与已告知管理员的内容进行比较，每次运行只
 * 发送一条消息，包含新出现的问题和已消失的问题。同一问题只告知一次，
 * 不会每次运行都发送。
 *
 * 问题按其原文文本识别；每条问题都会以面板支持的所有语言书写，每位管理员
 * 会收到其本国语言的邮件，Webhook 则使用为其选定的语言。
 */
class Notifications
{
    public const KEY = 'notifications';

    /** 当文件系统空间占用达到此比例时，即视为磁盘问题。 */
    public const DISK_LIMIT = 0.9;

    public function __construct(private readonly OutgoingMail $mail) {}

    /**
     * @return array{emails: list<string>, webhook_url: string, webhook_secret: ?string, webhook_locale: ?string, events: array<string, bool>}
     */
    public function settings(): array
    {
        $saved = (array) Setting::get(self::KEY, []);

        return [
            'emails' => array_values((array) ($saved['emails'] ?? [])),
            'webhook_url' => (string) ($saved['webhook_url'] ?? ''),
            'webhook_secret' => $saved['webhook_secret'] ?? null,
            // null：服务器的默认语言
            'webhook_locale' => Locales::supports($saved['webhook_locale'] ?? null) ? $saved['webhook_locale'] : null,
            'events' => array_replace(array_fill_keys(array_keys(NotificationEvent::KINDS), true), (array) ($saved['events'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        Setting::put(self::KEY, array_replace($this->settings(), array_intersect_key($values, ['emails' => 1, 'webhook_url' => 1, 'webhook_secret' => 1, 'webhook_locale' => 1, 'events' => 1])));
    }

    /**
     * Webhook 的签名密钥，首次需要时生成。
     */
    public function secret(): string
    {
        $saved = $this->settings()['webhook_secret'];
        if ($saved !== null) {
            return Crypt::decryptString($saved);
        }
        $secret = Str::random(40);
        $this->save(['webhook_secret' => Crypt::encryptString($secret)]);

        return $secret;
    }

    /**
     * 邮件发送地址：已保存的地址，否则为完整管理员的地址。
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        $emails = $this->settings()['emails'];

        return $emails !== [] ? $emails : User::where('is_admin', true)->whereNull('removed_at')->whereNull('invite_token')
            ->where(fn ($q) => $q->where('role', 'full')->orWhereNull('role'))->orderBy('id')->pluck('email')->all();
    }

    /**
     * 按阅读语言分组的收件人：属于某个人的地址使用该人的语言，
     * 其余使用服务器默认语言。
     *
     * @return array<string, list<string>>
     */
    public function recipientsByLocale(): array
    {
        $people = User::whereIn('email', $this->recipients())->get()->keyBy(fn (User $u) => mb_strtolower($u->email));
        $out = [];
        foreach ($this->recipients() as $email) {
            $out[Locales::forUser($people->get(mb_strtolower($email)))][] = $email;
        }

        return $out;
    }

    /**
     * Webhook 标题使用的语言。
     */
    public function webhookLocale(): string
    {
        return $this->settings()['webhook_locale'] ?? Locales::serverDefault();
    }

    /**
     * 当前存在的问题：key => [kind, title, detail, url]。
     *
     * @return array<string, array{0: string, 1: string, 2: ?string, 3: ?string}>
     */
    public function problems(): array
    {
        $out = [];
        $certificates = Certificate::query()->needsAttention()->with('site')
            ->where(fn ($q) => $q->whereIn('kind', ['panel', 'mail'])->orWhereHas('users')->orWhereNull('not_after'))->get();
        foreach ($certificates as $c) {
            $name = match ($c->kind) {
                'panel' => 'Panel',
                'mail' => __('Mail server'),
                default => $c->site?->domain ?? implode(', ', (array) $c->domains),
            };
            $out['certificate:'.$c->id] = ['certificate', __(':name certificate: :label', ['name' => $name, 'label' => $c->state()->label()]),
                $c->renew_error ?? $c->last_error, $c->site ? route('sites.ssl', $c->site, false) : route('ssl.index', [], false)];
        }
        foreach (app(Backups::class)->problems() as $p) {
            $out['backup:'.substr(sha1($p['text']), 0, 16)] = ['backup', $p['text'], null, route('backups.index', [], false)];
        }
        foreach (app(Updates::class)->notices() as $n) {
            $out['update:'.substr(sha1($n['text']), 0, 16)] = ['update', $n['text'], null, route('settings.updates', [], false)];
        }
        foreach ($this->disks() as $path => $ratio) {
            $out['disk:'.$path] = ['disk', __('The :path disk is :ratio% full', ['path' => $path, 'ratio' => (int) floor($ratio * 100)]), __('Free up space: old backups, logs and trash folders.'), route('backups.index', [], false)];
        }
        $quotas = app(Quotas::class);
        foreach (Customer::with('package')->get() as $customer) {
            $report = $quotas->report($customer);
            $disk = $report['disk'];
            if ($disk['level'] === 'crit') {
                $out['disk:customer:'.$customer->id] = ['disk', __(':name filled their disk quota (:text)', ['name' => $customer->displayName(), 'text' => $disk['text']]), null, route('customers.show', $customer, false)];
            }
            $traffic = $report['traffic'];
            if ($traffic['level'] === 'crit') {
                $out['traffic:customer:'.$customer->id] = ['traffic', __(':name went over their monthly traffic limit (:text)', ['name' => $customer->displayName(), 'text' => $traffic['text']]),
                    __('The sites keep running; traffic resets at the start of the month. You may consider upgrading the plan.'), route('customers.usage', ['customer' => $customer, 'tab' => 'traffic'], false)];
            }
        }
        foreach (SystemServices::problems() as $s) {
            $out['service:'.$s['unit']] = ['service', __(':name is not running', ['name' => $s['name']]), null, route('services.show', $s['unit'], false)];
        }
        // 服务器未能顺利接受的优化变更，保留一天。
        foreach (TuningChange::where('status', 'rolled_back')->where('finished_at', '>=', now()->subDay())->get() as $c) {
            $out['tuning:'.$c->id] = ['service', __('Optimization change rolled back by itself: :title', ['title' => $c->title]), $c->note,
                route('services.show', ['unit' => $c->unit, 'tab' => 'recs'], false)];
        }

        foreach (app(SiteProblems::class)->all() as $key => $p) {
            $out[$key] = [$p['kind'], $p['title'], $p['text'] ?: null, $p['url']];
        }

        return $out;
    }

    /**
     * 占用达到或超过 DISK_LIMIT 的服务器文件系统：path => 已用比例。
     *
     * @return array<string, float>
     */
    public function disks(): array
    {
        $seen = [];
        $out = [];
        foreach ((array) config('cpx.disk_paths', ['/', '/home', '/var']) as $path) {
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
            if (! $total || $free === false || isset($seen[$total.':'.$free])) {
                continue;
            }
            $seen[$total.':'.$free] = true;
            $ratio = 1 - $free / $total;
            if ($ratio >= self::DISK_LIMIT) {
                $out[$path] = $ratio;
            }
        }

        return $out;
    }

    /**
     * cpx:notify 的一次运行。返回新出现和已解决的问题数量。
     *
     * @return array{opened: int, resolved: int}
     */
    public function check(): array
    {
        $settings = $this->settings();
        // 使用源语言英语：备份和更新问题的键来自其文本。
        $current = array_filter(Locales::using('en', fn () => $this->problems()), fn ($p) => $settings['events'][$p[0]] ?? true);
        $open = NotificationEvent::where('state', 'open')->get()->keyBy('key');

        $new = array_diff_key($current, $open->all());
        $texts = $new === [] ? [] : $this->texts(array_keys($new), $current);
        $opened = [];
        foreach ($new as $key => [$kind, $title, $detail, $url]) {
            $opened[] = NotificationEvent::updateOrCreate(['key' => $key], [
                'kind' => $kind, 'title' => Str::limit($title, 250), 'detail' => $detail, 'texts' => $texts[$key] ?? null, 'url' => $url,
                'state' => 'open', 'sent' => null, 'error' => null, 'opened_at' => now(), 'resolved_at' => null,
            ]);
        }
        $resolved = [];
        foreach ($open as $key => $event) {
            if (! array_key_exists($key, $current)) {
                $event->update(['state' => 'resolved', 'resolved_at' => now()]);
                $resolved[] = $event;
            }
        }
        if ($opened !== [] || $resolved !== []) {
            $this->deliver($opened, $resolved);
        }
        app(UsageNotices::class)->check();

        return ['opened' => count($opened), 'resolved' => count($resolved)];
    }

    /**
     * 新问题的标题和详情，包含所有语言：
     * key => locale => {title, detail}。
     *
     * @param  list<string>  $keys
     * @param  array<string, array{0: string, 1: string, 2: ?string, 3: ?string}>  $english
     * @return array<string, array<string, array{title: string, detail: ?string}>>
     */
    private function texts(array $keys, array $english): array
    {
        $out = [];
        foreach (array_keys(Locales::all()) as $locale) {
            $problems = Locales::using($locale, fn () => $this->problems());
            foreach ($keys as $key) {
                $p = $problems[$key] ?? $english[$key];
                $out[$key][$locale] = ['title' => Str::limit($p[1], 250), 'detail' => $p[2]];
            }
        }

        return $out;
    }

    /**
     * 在每个渠道发送一条测试消息；channel => null 或失败原因。
     *
     * @return array<string, ?string>
     */
    public function test(): array
    {
        $out = [];
        foreach ($this->recipientsByLocale() as $locale => $emails) {
            $out['email'] ??= Locales::using($locale, fn () => $this->mail->send($emails, __('Cpx test notification'),
                __("This is a test notification. Cpx's notifications reach this address.")."\n\n".$this->panelUrl()."\n"));
        }
        if ($this->settings()['webhook_url'] !== '') {
            $out['webhook'] = $this->post(['event' => 'cpx.test', 'problems' => [], 'resolved' => []]);
        }

        return $out;
    }

    /**
     * @param  list<NotificationEvent>  $opened
     * @param  list<NotificationEvent>  $resolved
     */
    private function deliver(array $opened, array $resolved): void
    {
        $settings = $this->settings();
        $sent = [];
        $errors = [];
        foreach ($this->recipientsByLocale() as $locale => $emails) {
            $error = Locales::using($locale, fn () => $this->mail->send($emails, $this->subject($opened, $resolved), $this->body($opened, $resolved)));
            $sent['email'] = ($sent['email'] ?? true) && $error === null;
            if ($error !== null) {
                $errors[] = __('Email: :error', ['error' => $error]);
            }
        }
        if ($settings['webhook_url'] !== '') {
            $locale = $this->webhookLocale();
            $item = fn (NotificationEvent $e) => ['kind' => $e->kind, 'key' => $e->key, 'title' => $e->titleIn($locale), 'detail' => $e->detailIn($locale),
                'url' => $e->url ? $this->panelUrl().$e->url : null, 'at' => ($e->resolved_at ?? $e->opened_at)->toIso8601String()];
            $error = $this->post(['event' => 'cpx.problems', 'problems' => array_map($item, $opened), 'resolved' => array_map($item, $resolved)]);
            $sent['webhook'] = $error === null;
            if ($error !== null) {
                $errors[] = 'Webhook: '.$error;
            }
        }
        foreach ([...$opened, ...$resolved] as $event) {
            $event->update(['sent' => array_replace((array) $event->sent, $sent), 'error' => $errors === [] ? null : implode(' · ', $errors)]);
        }
    }

    /**
     * 将 $payload 发送到 Webhook，并使用请求体的 HMAC-SHA256 签名，
     * 放在 X-Cpx-Signature 中。返回 null，或失败原因。
     *
     * @param  array<string, mixed>  $payload
     */
    private function post(array $payload): ?string
    {
        $body = json_encode(['server' => $this->serverName(), 'sent_at' => now()->toIso8601String(), ...$payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::timeout(10)->connectTimeout(5)
                ->withHeaders([
                    'User-Agent' => 'Cpx/'.config('cpx.version'),
                    'X-Cpx-Signature' => 'sha256='.hash_hmac('sha256', $body, $this->secret()),
                ])
                ->withBody($body, 'application/json')
                ->post($this->settings()['webhook_url']);
        } catch (Throwable $e) {
            return Str::limit($e->getMessage(), 200);
        }

        return $response->successful() ? null : __('the address answered HTTP :status', ['status' => $response->status()]);
    }

    /**
     * @param  list<NotificationEvent>  $opened
     * @param  list<NotificationEvent>  $resolved
     */
    private function subject(array $opened, array $resolved): string
    {
        $name = $this->serverName();
        if ($opened === []) {
            return '[Cpx] '.$name.': '.(count($resolved) === 1 ? __('resolved: :title', ['title' => $resolved[0]->titleIn()]) : trans_choice(':count problem resolved|:count problems resolved', count($resolved)));
        }

        return '[Cpx] '.$name.': '.(count($opened) === 1 ? $opened[0]->titleIn() : trans_choice(':count problem|:count problems', count($opened)));
    }

    /**
     * @param  list<NotificationEvent>  $opened
     * @param  list<NotificationEvent>  $resolved
     */
    private function body(array $opened, array $resolved): string
    {
        $lines = [];
        if ($opened !== []) {
            $lines[] = __('Needs your attention:');
            foreach ($opened as $e) {
                $lines[] = '';
                $lines[] = '- '.$e->kindName().': '.$e->titleIn();
                if ($e->detailIn()) {
                    $lines[] = '  '.Str::limit($e->detailIn(), 300);
                }
                if ($e->url) {
                    $lines[] = '  '.$this->panelUrl().$e->url;
                }
            }
        }
        if ($resolved !== []) {
            $lines[] = '';
            $lines[] = __('Resolved:');
            foreach ($resolved as $e) {
                $lines[] = '- '.$e->kindName().': '.$e->titleIn();
            }
        }
        $lines[] = '';
        $lines[] = __('You can change notifications under Settings → Notifications: :url', ['url' => $this->panelUrl().route('settings.notifications', [], false)]);

        return implode("\n", $lines);
    }

    private function serverName(): string
    {
        return (string) (Setting::get('server.hostname') ?: Setting::get('panel.hostname') ?: gethostname());
    }

    /**
     * https://panel.example.com:8443，用于消息中的链接。
     */
    public function panelUrl(): string
    {
        $host = Setting::get('panel.hostname');
        $settings = app(PanelSettings::class);

        return $host ? 'https://'.$host.':'.$settings->port() : rtrim((string) config('app.url'), '/');
    }
}
