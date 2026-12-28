<?php

namespace App\Services\Security;

use App\Models\CountryBlock;
use App\Models\IpAllow;
use App\Models\IpBlock;
use App\Models\Setting;
use App\Models\SiteStatItem;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Monitor\MonitorException;
use App\Support\Countries;
use App\Support\ReadOnlyGuard;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 国家：服务器拒绝其访客的国家。列表保存在 country_blocks 中，作用范围保存在
 * 一个设置项中；只要二者之一发生变化，就会把完整列表和作用范围发送给 agent，
 * agent 再根据其国家表（记录地址注册所在地，与站点统计使用同一张表）
 * 推导出对应的地址。
 *
 * 作用范围 "web"：所有站点返回 403，经 Cloudflare 代理时同样如此。
 * 作用范围 "server"：防火墙还会丢弃它们的新连接，但发往 web 端口、DNS
 * 和接收邮件的连接除外。
 *
 * 放行的地址、服务器自身地址以及 Cloudflare 的地址段始终放行。
 */
class CountryBlocks
{
    /** @var list<string> */
    public const SCOPES = ['web', 'server'];

    /** 保存作用范围的设置项；在有人选择之前为 "web"。 */
    public const SCOPE_KEY = 'security.country_scope';

    /** 在修改列表并同步给 agent 期间持有，避免两次修改交错执行。 */
    public const LOCK = 'country-blocks.push';

    /** agent 最近一次报告其持有的内容，缓存一分钟。 */
    public const STATUS_KEY = 'country-blocks.status';

    public function __construct(
        private readonly AgentClient $agent,
        private readonly AddressGeo $geo,
    ) {}

    public function scope(): string
    {
        $scope = Setting::get(self::SCOPE_KEY, 'web');

        return in_array($scope, self::SCOPES, true) ? $scope : 'web';
    }

    /**
     * 已封禁国家的代码，按字母顺序排列。
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return CountryBlock::orderBy('code')->pluck('code')->all();
    }

    /**
     * 封禁国家，并在给出作用范围时一并设置。不是国家代码、已封禁或
     * 调用方当前连接所在地的国家会被跳过，并附上一句原因说明。
     * 若无剩余可封禁项则不做任何修改，作用范围也不变。
     *
     * @param  list<string>  $codes
     * @param  list<string>  $mine  调用方的地址
     * @return array{blocked: list<string>, skipped: list<array{text: string, message: string}>, scope: string} "scope" 为调用前的作用范围
     *
     * @throws ScopeRefused 当作用范围将变为整个服务器而调用方自身所在国家已被封禁时
     * @throws MonitorException 当国家表尚不存在、作用范围无效，或他人正在修改列表时
     * @throws AgentException 当 agent 无法应用该列表时；此时不存储任何内容
     */
    public function block(array $codes, ?string $scope = null, ?User $by = null, array $mine = []): array
    {
        $before = $this->scope();
        $scope = self::checked($scope ?? $before);
        $home = $this->home($mine);
        $known = $this->codes();
        $new = [];
        $skipped = [];
        foreach ($codes as $text) {
            $text = trim((string) $text);
            $code = strtoupper($text);
            if (in_array($code, $new, true)) {
                continue;
            }
            if (! Countries::valid($code)) {
                $skipped[] = ['text' => $text, 'message' => __('Not a country code.')];
            } elseif (in_array($code, $known, true)) {
                $skipped[] = ['text' => Countries::name($code), 'message' => __('This country is blocked already.')];
            } elseif ($code === $home) {
                $skipped[] = ['text' => Countries::name($code), 'message' => __('You are connected from here now; the country you are connected from cannot be blocked.')];
            } else {
                $new[] = $code;
            }
        }
        if ($new === []) {
            return ['blocked' => [], 'skipped' => $skipped, 'scope' => $before];
        }
        if ($scope !== $before) {
            $this->guardCaller($scope, $home, $mine);
        }
        $status = $this->status(fresh: true);
        if ($status['reachable'] && ! $status['loaded']) {
            throw new MonitorException(__('The country table has not been downloaded yet; try again in a few minutes.'));
        }
        sort($new);
        // 仅当 agent 接受了该列表时才保留这些行。
        self::alone(fn () => DB::transaction(function () use ($new, $scope, $before, $by) {
            foreach ($new as $code) {
                CountryBlock::firstOrCreate(['code' => $code], ['user_id' => $by?->id]);
            }
            if ($scope !== $before) {
                Setting::put(self::SCOPE_KEY, $scope);
            }
            $this->push();
        }));

        return ['blocked' => $new, 'skipped' => $skipped, 'scope' => $before];
    }

    /**
     * 解除国家封禁。返回 restore() 恢复它们所需的内容；未封禁的国家会被忽略。
     *
     * @param  list<string>  $codes
     * @return list<array{code: string, user_id: ?int, at: string}>
     *
     * @throws AgentException 当 agent 无法应用该列表时；此时不会解除任何内容
     * @throws MonitorException 当他人正在修改列表时
     */
    public function unblock(array $codes): array
    {
        $codes = array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), $codes)));
        if (CountryBlock::whereIn('code', $codes)->doesntExist()) {
            return [];
        }

        return self::alone(fn () => DB::transaction(function () use ($codes) {
            $rows = CountryBlock::whereIn('code', $codes)->orderBy('code')->get();
            $lifted = $rows->map(fn (CountryBlock $b) => ['code' => $b->code, 'user_id' => $b->user_id, 'at' => $b->created_at->toIso8601String()])->all();
            CountryBlock::whereKey($rows->modelKeys())->delete();
            if ($lifted !== []) {
                $this->push();
            }

            return $lifted;
        }));
    }

    /**
     * 为所有已封禁国家设置作用范围。返回调用前的作用范围。
     *
     * @param  list<string>  $mine  调用方的地址
     *
     * @throws ScopeRefused 当调用方自身所在国家已被封禁而作用范围为整个服务器时
     * @throws MonitorException 当作用范围无效，或他人正在修改列表时
     * @throws AgentException 当 agent 无法应用该变更时；此时作用范围保持不变
     */
    public function setScope(string $scope, array $mine = []): string
    {
        $scope = self::checked($scope);
        $before = $this->scope();
        if ($scope === $before) {
            return $before;
        }
        $this->guardCaller($scope, $this->home($mine), $mine);
        self::alone(fn () => DB::transaction(function () use ($scope) {
            Setting::put(self::SCOPE_KEY, $scope);
            $this->push();
        }));

        return $before;
    }

    /**
     * 仅为网站封禁某个国家时，面板保持开放，因此该国的管理员仍可登录。
     * 若作用范围为整个服务器，调用方将被挡在面板和 SSH 之外：因此予以拒绝，
     * 除非调用方的地址已被放行（防火墙在判断国家之前会先接受这些地址）。
     *
     * @param  list<string>  $mine
     *
     * @throws ScopeRefused
     */
    private function guardCaller(string $scope, ?string $home, array $mine): void
    {
        if ($scope !== 'server' || $home === null || ! in_array($home, $this->codes(), true)) {
            return;
        }
        $allows = IpAllow::all();
        foreach ($mine as $address) {
            if (IpAllows::match((string) $address, $allows) !== null) {
                return;
            }
        }
        throw new ScopeRefused(__('The country you are connected from (:country) is blocked. With the whole server as scope you could not reach the panel or SSH either; unblock this country first, or add your address to Allowed addresses.', ['country' => Countries::name($home)]));
    }

    /**
     * 撤销：按原封禁日期和封禁人恢复被解除的国家，并在给出作用范围时一并恢复。
     * 期间再次被封禁的国家保留其现有行。
     *
     * @param  list<array{code: string, user_id?: ?int, at?: ?string}>  $entries
     *
     * @throws AgentException
     * @throws MonitorException
     */
    public function restore(array $entries, ?string $scope = null): void
    {
        $scope = $scope === null ? null : self::checked($scope);
        self::alone(fn () => DB::transaction(function () use ($entries, $scope) {
            $known = $this->codes();
            $changed = false;
            foreach ($entries as $entry) {
                $code = strtoupper((string) ($entry['code'] ?? ''));
                if (! Countries::valid($code) || in_array($code, $known, true)) {
                    continue;
                }
                $by = $entry['user_id'] ?? null;
                $row = new CountryBlock(['code' => $code, 'user_id' => $by !== null && User::whereKey($by)->exists() ? (int) $by : null]);
                $at = isset($entry['at']) ? CarbonImmutable::parse($entry['at']) : now();
                $row->created_at = $at;
                $row->updated_at = $at;
                $row->save();
                $known[] = $code;
                $changed = true;
            }
            if ($scope !== null && $scope !== $this->scope()) {
                Setting::put(self::SCOPE_KEY, $scope);
                $changed = true;
            }
            if ($changed) {
                $this->push();
            }
        }));
    }

    /**
     * 控制台的退出方式（`cpx firewall countries off`）：解除所有封禁，
     * 作用范围为下一次保留。即使面板未列出任何内容也会通知 agent，
     * 以防二者不一致。
     *
     * @return list<string> 之前被封禁的国家
     *
     * @throws AgentException
     * @throws MonitorException
     */
    public function off(): array
    {
        return self::alone(fn () => DB::transaction(function () {
            $codes = $this->codes();
            CountryBlock::query()->delete();
            $this->push();

            return $codes;
        }));
    }

    /**
     * agent 当前持有的内容：是否有国家表、国家表的下载时间，以及每个已封禁
     * 国家在表中的地址段数量。最多每分钟查询一次；从不抛出异常。
     *
     * 当 agent 的列表与面板不一致时（例如在恢复之后，或迁移到另一台服务器后），
     * 会把面板的列表发给它。只读管理员不执行此操作，因其不修改任何内容；
     * 在他人正在修改列表时也不执行：他们发送的内容就是列表。
     *
     * @return array{loaded: bool, updated: ?CarbonImmutable, ranges: array<string, int>, reachable: bool}
     */
    public function status(bool $fresh = false): array
    {
        $held = $fresh ? null : Cache::get(self::STATUS_KEY);
        if (! is_array($held)) {
            try {
                $held = $this->remember($this->reconciled((array) $this->agent->call('firewall.countries.list', [], 15)));
            } catch (AgentException) {
                return ['loaded' => false, 'updated' => null, 'ranges' => [], 'reachable' => false];
            }
        }

        return [
            'loaded' => (bool) $held['loaded'],
            'updated' => $held['updated'] !== null ? CarbonImmutable::parse($held['updated']) : null,
            'ranges' => $held['ranges'],
            'reachable' => true,
        ];
    }

    /**
     * 调用方当前连接所在地的国家，该国家不能被封禁；
     * 当表无法识别其地址时为 null。
     *
     * @param  list<string>  $mine
     */
    public function home(array $mine): ?string
    {
        $found = array_values($this->geo->lookup(array_values($mine)));

        return $found[0] ?? null;
    }

    /**
     * 所有站点在过去 $days 天（含今天）从各个国家收到的汇总：
     * 代码 => 请求数与访客数（两天访问或访问两个站点的访客会各计一次）。
     *
     * @return array<string, array{requests: int, visitors: int}>
     */
    public function traffic(int $days = 30): array
    {
        $rows = SiteStatItem::query()->toBase()
            ->where('kind', 'country')
            ->where('day', '>=', today()->subDays($days - 1)->toDateString())
            ->whereRaw("value ~ '^[A-Z]{2}$'")
            ->groupBy('value')->orderBy('value')
            ->selectRaw('value, sum(requests) as requests, sum(visitors) as visitors')
            ->get();
        $traffic = [];
        foreach ($rows as $row) {
            $traffic[$row->value] = ['requests' => (int) $row->requests, 'visitors' => (int) $row->visitors];
        }

        return $traffic;
    }

    /**
     * 当前各个国家分别有多少地址被逐个封禁。
     *
     * @return array<string, int>
     */
    public function blockedAddresses(): array
    {
        return IpBlock::active()->whereNotNull('country')->where('country', '!=', AddressGeo::UNKNOWN)
            ->toBase()->groupBy('country')->selectRaw('country, count(*) as n')
            ->pluck('n', 'country')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * @throws MonitorException
     */
    private static function checked(string $scope): string
    {
        if (! in_array($scope, self::SCOPES, true)) {
            throw new MonitorException(__('The scope can be "web" or "server".'));
        }

        return $scope;
    }

    /**
     * 在没有其他修改进行时执行对列表的一次修改。
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws MonitorException 当另一项修改在半分钟后仍未完成时
     */
    private static function alone(Closure $change): mixed
    {
        try {
            return Cache::lock(self::LOCK, 180)->block(30, $change);
        } catch (LockTimeoutException) {
            throw new MonitorException(__('Another operation is changing the blocked countries right now; try again in a moment.'));
        }
    }

    /**
     * 将当前列表和作用范围发送给 agent。
     *
     * @throws AgentException
     */
    private function push(): void
    {
        $this->remember((array) $this->agent->call('firewall.countries.apply', ['countries' => $this->codes(), 'scope' => $this->scope()], config('cpx.agent.job_timeout')));
    }

    /**
     * 当 agent 持有另一份列表时，在收到面板列表后返回其响应。
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     *
     * @throws AgentUnavailableException
     */
    private function reconciled(array $answer): array
    {
        $lock = ReadOnlyGuard::active() ? null : Cache::lock(self::LOCK, 180);
        if (! $lock?->get()) {
            return $answer;
        }
        try {
            $wanted = $this->codes();
            $scope = $this->scope();
            $held = array_map('strval', (array) ($answer['countries'] ?? []));
            sort($held);
            if ($held !== $wanted || ($wanted !== [] && ($answer['scope'] ?? 'web') !== $scope)) {
                $answer = (array) $this->agent->call('firewall.countries.apply', ['countries' => $wanted, 'scope' => $scope], config('cpx.agent.job_timeout'));
            }
        } catch (AgentUnavailableException $e) {
            throw $e;
        } catch (AgentException) {
            // agent 在线但拒绝了请求（尚未有国家表）；页面会说明这一点，
            // 列表会在下次再次发送。
        } finally {
            $lock->release();
        }

        return $answer;
    }

    /**
     * 将 agent 的回复缓存一分钟。
     *
     * @param  array<string, mixed>  $answer
     * @return array{loaded: bool, updated: ?string, ranges: array<string, int>}
     */
    private function remember(array $answer): array
    {
        $held = [
            'loaded' => (bool) ($answer['loaded'] ?? false),
            'updated' => isset($answer['updated']) && is_string($answer['updated']) ? $answer['updated'] : null,
            'ranges' => array_map('intval', (array) ($answer['ranges'] ?? [])),
        ];
        Cache::put(self::STATUS_KEY, $held, now()->addSeconds(60));

        return $held;
    }
}
