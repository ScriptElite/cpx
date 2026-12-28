<?php

namespace App\Services\Audit;

use App\Livewire\Access;
use App\Models\AuditEntry;
use App\Models\LaravelApp;
use App\Models\Site;
use App\Models\User;
use App\Support\Impersonation;
use Closure;
use Illuminate\Support\Str;
use Livewire\Attributes\Title;
use Livewire\Component;
use ReflectionClass;
use Throwable;

use function Livewire\store;
use function Livewire\wrap;

/**
 * 活动日志：通过面板执行的每个操作及其操作者。
 *
 * 面板页面已经在提示条（toast）中告诉用户自己做了什么（"DNS
 * 记录已删除。"），在可撤销时提供撤销。每次 Livewire 调用发送的
 * 每个提示条都会成为一条记录，因此新页面无需额外代码即可被记入日志；
 * API、AI 的自动操作、登录以及少数纯 HTTP 操作会自行记录。
 *
 * 从日志中撤销会打开执行该操作的页面，并在那里调用相同的撤销方法，
 * 其检查与提示条上的按钮相同。
 */
final class AuditLog
{
    /** 请求页面撤销某条记录的查询参数。 */
    public const UNDO_PARAM = 'geri-al';

    /** 按 Livewire 命名空间划分的分区。 */
    private const SECTIONS = [
        'Sites' => 'Sites', 'Dns' => 'Domains & DNS', 'Mail' => 'Email', 'Databases' => 'Databases',
        'Ssl' => 'SSL Certificates', 'Laravel' => 'Laravel', 'Customers' => 'Customers & Plans', 'Backups' => 'Backups',
        'Security' => 'Security', 'Services' => 'Services', 'Components' => 'Software', 'Monitor' => 'Live Monitor',
        'Ai' => 'AI', 'Settings' => 'Settings', 'Account' => 'Account security',
    ];

    /**
     * 记录一个操作。$user 默认为已登录账号；当管理员以客户身份操作时，
     * 记录的是该管理员。
     *
     * @param  array<string, mixed>  $extra  actor, section, url, component, undo, customer_id
     */
    public static function record(string $message, ?User $user = null, string $via = 'panel', array $extra = []): ?AuditEntry
    {
        try {
            $user ??= auth()->user();
            $actor = $user?->name ?? __('System');
            $admin = Impersonation::administrator();
            if ($admin !== null && $user?->isCustomer()) {
                $actor = __(':name (as :name2)', ['name' => $admin->name, 'name2' => $user->name]);
            }
            $actor = $extra['actor'] ?? $actor;

            return AuditEntry::create([
                'user_id' => $user?->id,
                'actor' => Str::limit($actor, 117),
                'via' => $via,
                'customer_id' => $extra['customer_id'] ?? ($user?->isCustomer() ? $user->customer_id : null),
                'section' => isset($extra['section']) ? Str::limit((string) $extra['section'], 117) : null,
                'message' => Str::limit($message, 2000),
                'url' => $extra['url'] ?? null,
                'component' => $extra['component'] ?? null,
                'undo' => $extra['undo'] ?? null,
                'ip' => app()->runningInConsole() ? null : request()->ip(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // 日志绝不会阻止它所描述的操作。
            report($e);

            return null;
        }
    }

    /**
     * 'call' 钩子：Livewire 方法运行后，记录它发送的提示条，
     * 并在该调用是其撤销操作时把对应记录标记为已撤销。
     */
    public static function watch(Component $component, string $method, array $params): ?Closure
    {
        if (str_starts_with($method, '$') || $method === '__dispatch' || auth()->user() === null) {
            return null;
        }
        $before = count(store($component)->get('dispatched', []));
        $flash = session()->get('toast');

        return function ($return) use ($component, $method, $params, $before, $flash) {
            $messages = [];
            foreach (array_slice(store($component)->get('dispatched', []), $before) as $event) {
                $e = $event->serialize();
                if ($e['name'] === 'toast' && is_string($e['params']['message'] ?? null)) {
                    $messages[] = [$e['params']['message'], $e['params']['undo'] ?? null];
                }
            }
            $flashed = session()->get('toast');
            if (is_string($flashed) && $flashed !== $flash) {
                $messages[] = [$flashed, null];
            }
            if ($messages !== []) {
                self::fromPage($component, $method, $params, $messages);
            }

            return $return;
        };
    }

    /**
     * @param  list<array{0: string, 1: array<string, mixed>|null}>  $messages
     */
    private static function fromPage(Component $component, string $method, array $params, array $messages): void
    {
        $user = auth()->user();
        $class = $component::class;
        // 提示条自带的撤销按钮：它所撤销的记录已完成。
        AuditEntry::where('user_id', $user->id)->where('component', $class)->whereNull('undone_at')
            ->where('created_at', '>', now()->subDay())->latest('id')->limit(20)->get()
            ->first(fn (AuditEntry $e) => ($e->undo['method'] ?? null) === $method && array_values($e->undo['args'] ?? []) === array_values($params))
            ?->update(['undone_at' => now()]);

        $url = self::pageUrl();
        foreach ($messages as [$message, $undo]) {
            self::record($message, $user, 'panel', [
                'section' => self::section($component),
                'url' => $url,
                'component' => $class,
                'undo' => is_array($undo) && is_string($undo['method'] ?? null) ? ['method' => $undo['method'], 'args' => array_values((array) ($undo['args'] ?? []))] : null,
            ]);
        }
    }

    /**
     * 用户当时所在的页面：整页加载时的地址，或 Livewire 更新请求
     * 来源的页面。
     */
    private static function pageUrl(): ?string
    {
        $request = request();
        $url = $request->hasHeader('X-Livewire') || str_contains($request->path(), 'livewire') ? $request->header('Referer') : $request->fullUrl();
        if (! is_string($url) || $url === '') {
            return null;
        }
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        // 仅保留路径：日志绝不能把人带到其他主机。
        return Str::limit(preg_replace('/([?&])'.self::UNDO_PARAM.'=\d+&?/', '$1', $path), 497, '');
    }

    /**
     * "站点 · coffee.example.com"、"Domains & DNS"、"SSL settings"。
     */
    public static function section(Component $component): string
    {
        $class = $component::class;
        $title = (new ReflectionClass($class))->getAttributes(Title::class);
        $name = $title !== [] ? Str::before((string) $title[0]->newInstance()->content, ' · ') : null;
        $name ??= self::SECTIONS[Str::of($class)->after('App\\Livewire\\')->before('\\')->toString()] ?? class_basename($class);
        $domain = match (true) {
            property_exists($component, 'siteId') && is_int($component->siteId ?? null) => Site::whereKey($component->siteId)->value('domain'),
            property_exists($component, 'appId') && is_int($component->appId ?? null) => LaravelApp::with('site')->find($component->appId)?->site?->domain,
            default => null,
        };

        return $domain ? $name.' · '.$domain : $name;
    }

    /**
     * 'mount' 钩子（在组件自身的 mount() 之后运行）：从日志的撤销链接
     * 打开的页面会撤销该记录，然后在没有该链接的情况下重新加载
     * 自身。
     */
    public static function undoOnMount(Component $component): void
    {
        $id = request()->query(self::UNDO_PARAM);
        $user = auth()->user();
        if (! is_string($id) || ! ctype_digit($id) || request()->hasHeader('X-Livewire') || $user === null) {
            return;
        }
        $entry = AuditEntry::find((int) $id);
        if ($entry === null || $entry->component !== $component::class) {
            return;
        }
        if ($user->isReadOnly() || ! $entry->undoable() || ! ($entry->user_id === $user->id || $user->isFullAdmin())) {
            session()->flash('toast', __('This action can no longer be undone.'));
            $component->redirect(self::withoutUndo(), navigate: true);

            return;
        }
        $method = $entry->undo['method'];
        Access::authorize($component, $method);
        $before = count(store($component)->get('dispatched', []));
        wrap($component)->{$method}(...$entry->undo['args'] ?? []);
        $entry->update(['undone_at' => now()]);
        $said = collect(array_slice(store($component)->get('dispatched', []), $before))
            ->map(fn ($e) => $e->serialize())->firstWhere('name', 'toast')['params']['message'] ?? __('Undone.');
        self::record($said, $user, 'panel', ['section' => self::section($component), 'url' => self::withoutUndo(), 'component' => $component::class]);
        session()->flash('toast', $said);
        $component->redirect(self::withoutUndo(), navigate: true);
    }

    private static function withoutUndo(): string
    {
        $query = request()->except(self::UNDO_PARAM);

        return '/'.ltrim(request()->path(), '/').($query === [] ? '' : '?'.http_build_query($query));
    }
}
