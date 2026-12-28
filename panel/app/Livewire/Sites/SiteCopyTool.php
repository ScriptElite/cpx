<?php

namespace App\Livewire\Sites;

use App\Livewire\Attributes\ForCustomers;
use App\Models\Database;
use App\Models\Site;
use App\Models\SiteCopy;
use App\Models\WordPressInstall;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\Backups;
use App\Services\Dns\DnsSettings;
use App\Services\Sites\SiteCopies;
use App\Services\Sites\SiteDomains;
use App\Support\Hostnames;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Json;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * 复制站点。在正式站点上：创建预发布副本（包括地址和数据库，并对搜索引擎
 * 隐藏）并查看其副本。在副本上：从正式站点同步至最新、将其发布到正式站点
 * （发布前先备份，可撤销）、设置是否对搜索引擎隐藏。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteCopyTool extends Component
{
    public int $siteId;

    public string $domain = '';

    public bool $withDatabases = true;

    public bool $noindex = true;

    /** 副本的 WordPress 不发送任何邮件。 */
    public bool $blockMail = true;

    /** 副本的 WordPress 不运行 WP-Cron。 */
    public bool $blockCron = true;

    /** refresh 或 publish，当其确认框打开时。 */
    public ?string $confirming = null;

    /** @var list<string> */
    public array $parts = SiteCopy::PARTS;

    /** 显示日志的那次运行。 */
    public ?int $shownId = null;

    public function mount(int $site, SiteCopies $copies): void
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($site);
        $this->siteId = $site->id;
        $this->domain = $copies->suggestedDomain($site);
        $this->noindex = $site->copy_of_id !== null ? $site->noindex : true;
        if ($site->copy_of_id !== null) {
            $this->blockMail = $site->copy_blocks_mail;
            $this->blockCron = $site->copy_blocks_cron;
        }
        $this->shownId = $this->runs($site)->first()?->id;
    }

    private function site(): Site
    {
        return Site::visibleTo(auth()->user())->with('systemUser.customer.package', 'copyOf.systemUser', 'wordpress')->findOrFail($this->siteId);
    }

    /**
     * 为此站点创建预发布副本。
     */
    public function create(SiteCopies $copies): void
    {
        $this->resetValidation();
        $site = $this->site();
        $this->domain = Hostnames::normalize($this->domain);
        if ($refusal = $copies->createRefusal(auth()->user(), $site)) {
            $this->addError('domain', $refusal);

            return;
        }
        if ($refusal = $copies->domainRefusal($site, $this->domain, auth()->user())) {
            $this->addError('domain', $refusal);

            return;
        }
        $run = $copies->create($site, $this->domain, $this->withDatabases, $this->noindex, auth()->user(), $this->blockMail, $this->blockCron);
        $this->shownId = $run->id;
        $this->dispatch('toast', message: __(':domain is being prepared; it opens once the files are copied.', ['domain' => $run->domain]));
    }

    public function openRun(string $kind): void
    {
        if (in_array($kind, [SiteCopy::REFRESH, SiteCopy::PUBLISH], true)) {
            $this->resetValidation();
            $this->parts = SiteCopy::PARTS;
            $this->confirming = $kind;
        }
    }

    /**
     * 按确认结果，从正式站点刷新副本，或发布副本。
     */
    public function start(SiteCopies $copies): void
    {
        $site = $this->site();
        $kind = $this->confirming;
        if ($site->copy_of_id === null || ! in_array($kind, [SiteCopy::REFRESH, SiteCopy::PUBLISH], true)) {
            return;
        }
        $parts = array_values(array_intersect(SiteCopy::PARTS, $this->parts));
        if ($parts === []) {
            $this->addError('parts', __('Choose at least one thing to copy.'));

            return;
        }
        if ($refusal = $copies->runRefusal($site, $kind)) {
            $this->addError('parts', $refusal);

            return;
        }
        $run = $copies->start($site, $kind, $parts, auth()->user());
        $this->confirming = null;
        $this->shownId = $run->id;
    }

    /**
     * 从正式站点发布前的备份中撤销一次发布。
     */
    public function undo(SiteCopies $copies, int $id): void
    {
        $run = SiteCopy::where('source_id', $this->site()->copy_of_id)->where('site_id', $this->siteId)->find($id);
        if ($run === null) {
            return;
        }
        $result = $copies->undo($run, auth()->user());
        $this->dispatch('toast', message: is_string($result) ? $result : __('The live site is being restored from the backup taken before the publish.'));
    }

    /**
     * 打开或关闭副本的 noindex 响应头（以及下次刷新时 WordPress 中的设置）。
     */
    public function saveNoindex(SiteDomains $domains): void
    {
        $site = $this->site();
        if ($site->copy_of_id === null || $site->noindex === $this->noindex) {
            return;
        }
        $before = $site->noindex;
        try {
            $domains->change($site, fn () => $site->update(['noindex' => $this->noindex]));
        } catch (AgentException $e) {
            $this->noindex = $before;
            $this->dispatch('toast', message: $e->forPeople());

            return;
        }
        $this->dispatch('toast',
            message: $this->noindex ? __('Hidden from search engines.') : __('Search engines may now index this copy.'),
            source: $this->getId(),
            undo: ['method' => 'undoNoindex', 'args' => [$before]],
        );
    }

    public function undoNoindex(SiteDomains $domains, bool $value): void
    {
        $this->noindex = $value;
        $this->saveNoindex($domains);
    }

    /**
     * 打开或关闭副本 WordPress 中的邮件和 WP-Cron。
     */
    public function saveStaging(SiteCopies $copies): void
    {
        $site = $this->site();
        if ($site->copy_of_id === null || ($site->copy_blocks_mail === $this->blockMail && $site->copy_blocks_cron === $this->blockCron)) {
            return;
        }
        $before = [$site->copy_blocks_mail, $site->copy_blocks_cron];
        try {
            $copies->setStaging($site, $this->blockMail, $this->blockCron);
        } catch (AgentException $e) {
            [$this->blockMail, $this->blockCron] = $before;
            $this->dispatch('toast', message: $e->forPeople());

            return;
        }
        $this->dispatch('toast',
            message: __('The copy\'s WordPress setting was saved.'),
            source: $this->getId(),
            undo: ['method' => 'undoStaging', 'args' => $before],
        );
    }

    public function undoStaging(SiteCopies $copies, bool $mail, bool $cron): void
    {
        [$this->blockMail, $this->blockCron] = [$mail, $cron];
        $this->saveStaging($copies);
    }

    public function show(int $id): void
    {
        $this->shownId = $this->visibleRuns()->whereKey($id)->value('id');
    }

    /**
     * 页面上显示的某个副本的日志，从 $offset 开始。
     *
     * @return array{data: string, offset: int, more: bool, done: bool, error?: string}|null
     */
    #[Json, Renderless]
    public function readRun(string $run, int $offset = 0): ?array
    {
        $op = $this->visibleRuns()->where('run', $run)->first();
        if ($op === null) {
            return null;
        }
        try {
            $chunk = app(AgentClient::class)->call('backup.run.read', ['run' => $run, 'offset' => max(0, $offset)]);
        } catch (AgentException) {
            return ['data' => '', 'offset' => $offset, 'more' => false, 'done' => ! $op->isBusy(), 'error' => __('The server agent cannot be reached.')];
        }
        $next = (int) ($chunk['offset'] ?? 0);

        return [
            'data' => (string) ($chunk['data'] ?? ''),
            'offset' => $next,
            'more' => $next < (int) ($chunk['size'] ?? 0),
            'done' => ! $op->isBusy(),
        ];
    }

    /**
     * 此页面显示的各次运行：属于该站点的副本，或属于此副本。
     */
    private function visibleRuns()
    {
        $site = Site::visibleTo(auth()->user())->findOrFail($this->siteId);

        return $site->copy_of_id === null
            ? SiteCopy::where('source_id', $site->id)
            : SiteCopy::where('site_id', $site->id);
    }

    /**
     * @return Collection<int, SiteCopy>
     */
    private function runs(Site $site)
    {
        return $this->visibleRuns()->with('site', 'user', 'restore')->latest('id')->limit(10)->get();
    }

    public function render(SiteCopies $copies, DnsSettings $dns): View
    {
        $site = $this->site();
        $runs = $this->runs($site);
        $source = $site->copyOf;

        return view('livewire.sites.copy', [
            'site' => $site,
            'source' => $source,
            'isCopy' => $site->copy_of_id !== null,
            'hasWordPress' => $site->wordpress?->status === WordPressInstall::ACTIVE,
            'copies' => $site->copies()->with('certificate')->orderBy('domain')->get(),
            'databases' => Database::where('site_id', $site->id)->orderBy('name')->get(),
            'runs' => $runs,
            'shown' => $this->shownId ? $runs->firstWhere('id', $this->shownId) : null,
            'busy' => $runs->contains(fn (SiteCopy $r) => $r->isBusy() || $r->restore?->isRunning()),
            'createRefusal' => $site->copy_of_id === null ? $copies->createRefusal(auth()->user(), $site) : null,
            'refreshRefusal' => $source ? $copies->runRefusal($site, SiteCopy::REFRESH) : null,
            'publishRefusal' => $source ? $copies->runRefusal($site, SiteCopy::PUBLISH) : null,
            'undoable' => fn (SiteCopy $r) => $r->kind === SiteCopy::PUBLISH && $r->status === 'succeeded' && $copies->undoable($r),
            'safetyDays' => Backups::SAFETY_DAYS,
            'ip' => $dns->ipv4(),
        ])->title(__('Copy site · :domain · Cpx', ['domain' => $site->domain]));
    }
}
