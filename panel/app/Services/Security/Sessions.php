<?php

namespace App\Services\Security;

use App\Models\RememberedBrowser;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 账户的登录位置：面板将会话保存在数据库中，因此可以在此列出每个浏览器
 * 并将其登出。结束会话时也会忘记该会话所属的、勾选过“记住我”的浏览器
 * （参见 RememberedBrowsers）；否则它会自己走回来。
 */
class Sessions
{
    /** 列表中如何表示会话已经结束、但仍被记住的浏览器。 */
    public const REMEMBERED = 'remembered:';

    public function __construct(private readonly RememberedBrowsers $browsers) {}

    public function available(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * 账户的会话（当前浏览器排在最前），以及会话已结束但仍被记住的浏览器。
     *
     * @return list<array{id: string, ip: ?string, agent: string, last: Carbon, current: bool, remembered: ?Carbon}>
     */
    public function of(User $user, ?string $current): array
    {
        if (! $this->available()) {
            return [];
        }
        $remembered = RememberedBrowser::where('user_id', $user->id)->where('expires_at', '>', now())->get()->keyBy('id');
        $withSession = [];
        $list = $this->table()->where('user_id', $user->id)->orderByDesc('last_activity')->limit(50)->get()
            ->map(function ($s) use ($current, $remembered, &$withSession) {
                // 当前浏览器自己的会话按现在的状态读取，而不是按上次请求
                // 结束时保存的内容。
                $browser = $remembered->get($s->id === $current ? $this->browsers->currentId() : self::browserOf((string) $s->payload));
                $withSession[] = $browser?->id;

                return [
                    'id' => (string) $s->id,
                    'ip' => $s->ip_address,
                    'agent' => self::describe((string) $s->user_agent),
                    'last' => Carbon::createFromTimestamp($s->last_activity),
                    'current' => $s->id === $current,
                    'remembered' => $browser?->expires_at,
                ];
            });
        foreach ($remembered->except(array_filter($withSession)) as $browser) {
            $list->push([
                'id' => self::REMEMBERED.$browser->id,
                'ip' => $browser->ip_address,
                'agent' => self::describe((string) $browser->user_agent),
                'last' => $browser->last_used_at,
                'current' => false,
                'remembered' => $browser->expires_at,
            ]);
        }

        return $list->sortByDesc(fn ($s) => [$s['current'], $s['last']->getTimestamp()])->values()->all();
    }

    /**
     * 登出一个会话并忘记它的浏览器；它会被直接删除，无法撤销。
     */
    public function revoke(User $user, string $id): void
    {
        if (str_starts_with($id, self::REMEMBERED)) {
            $this->browsers->forget($user, (int) substr($id, strlen(self::REMEMBERED)));

            return;
        }
        if (! $this->available()) {
            return;
        }
        $session = $this->table()->where('user_id', $user->id)->where('id', $id)->first();
        if ($session !== null) {
            $this->browsers->forget($user, self::browserOf((string) $session->payload));
            $this->table()->where('user_id', $user->id)->where('id', $id)->delete();
        }
    }

    /**
     * 登出该账户除 $keep 之外的所有会话，并忘记除 $keepBrowser 之外的
     * 全部被记住的浏览器。返回结束了多少个登录。
     */
    public function revokeOthers(User $user, ?string $keep, ?int $keepBrowser = null): int
    {
        $others = RememberedBrowser::where('user_id', $user->id)->where('expires_at', '>', now())
            ->when($keepBrowser, fn ($q) => $q->where('id', '!=', $keepBrowser))->pluck('id')->all();
        $closed = 0;
        if ($this->available()) {
            $sessions = $this->table()->where('user_id', $user->id)->when($keep, fn ($q) => $q->where('id', '!=', $keep))->get(['id', 'payload']);
            // 一个有会话的被记住浏览器只算一次。
            $others = array_diff($others, $sessions->map(fn ($s) => self::browserOf((string) $s->payload))->all());
            $closed = $this->table()->where('user_id', $user->id)->whereIn('id', $sessions->pluck('id'))->delete();
        }
        $this->browsers->forgetOthers($user, $keepBrowser);

        return $closed + count($others);
    }

    private function table(): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }

    /**
     * 已保存的会话属于哪个被记住的浏览器：按会话存储写入的格式读取会话内容。
     */
    private static function browserOf(string $payload): ?int
    {
        try {
            $data = (string) base64_decode($payload, true);
            if (config('session.encrypt')) {
                $data = (string) app('encrypter')->decrypt($data, false);
            }
            $data = config('session.serialization') === 'json' ? json_decode($data, true) : @unserialize($data, ['allowed_classes' => false]);
        } catch (Throwable) {
            return null;
        }
        $id = is_array($data) ? data_get($data, RememberedBrowsers::SESSION_KEY) : null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * 根据 user agent 返回 "Chrome · Windows"。
     */
    public static function describe(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            str_contains($agent, 'curl/') => 'curl',
            default => __('Browser'),
        };
        $os = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? $browser.' · '.$os : $browser;
    }
}
