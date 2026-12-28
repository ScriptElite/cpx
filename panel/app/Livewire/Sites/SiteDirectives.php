<?php

namespace App\Livewire\Sites;

use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Sites\SiteDomains;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Web 服务器指令：管理员为站点的 Nginx server 块（以及站点运行在 Apache
 * 后面时的 Apache vhost）编写的自定义配置行。Web 服务器会在使用它们之前
 * 先进行测试；若测试被拒绝则不做任何更改，并显示服务器自身给出的消息。
 * 仅限管理员：这些配置行会以 Web 服务器的权限运行。
 */
#[Layout('components.layouts.app')]
class SiteDirectives extends Component
{
    public const MAX_BYTES = 64 * 1024;

    public int $siteId;

    public string $nginx = '';

    public string $apache = '';

    public function mount(int $site): void
    {
        $model = Site::findOrFail($site);
        $this->siteId = $model->id;
        $this->nginx = (string) $model->nginx_directives;
        $this->apache = (string) $model->apache_directives;
    }

    private function site(): Site
    {
        return Site::with('systemUser.customer')->findOrFail($this->siteId);
    }

    public function save(SiteDomains $domains): void
    {
        $this->resetValidation();
        $site = $this->site();
        $values = ['nginx_directives' => self::clean($this->nginx), 'apache_directives' => self::clean($this->apache)];
        foreach (['nginx_directives' => 'nginx', 'apache_directives' => 'apache'] as $column => $field) {
            if (strlen((string) $values[$column]) > self::MAX_BYTES) {
                $this->addError($field, __('At most 64 KB can be written.'));
            }
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        $before = $site->only(array_keys($values));
        if ($before === $values) {
            $this->dispatch('toast', message: __('No changes.'));

            return;
        }
        try {
            $domains->change($site, fn () => $site->update($values));
        } catch (AgentException $e) {
            $field = $site->web_server === Site::APACHE && str_starts_with($e->reason, 'apache') ? 'apache' : 'nginx';
            $this->addError($field, $e->forPeople());

            return;
        }
        $token = Str::random(24);
        Cache::put('site-directives-undo:'.$token, ['site_id' => $site->id, ...$before], SiteDomains::UNDO_SECONDS);
        $this->dispatch('toast', message: __('The directives were tested and applied.'), source: $this->getId(), undo: ['method' => 'undo', 'args' => [$token]]);
    }

    public function undo(SiteDomains $domains, string $token): void
    {
        $saved = Cache::pull('site-directives-undo:'.$token);
        $site = $this->site();
        if ($saved === null || $saved['site_id'] !== $site->id) {
            return;
        }
        $values = ['nginx_directives' => $saved['nginx_directives'], 'apache_directives' => $saved['apache_directives']];
        try {
            $domains->change($site, fn () => $site->update($values));
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not undo: :for_people', ['for_people' => $e->forPeople()]));

            return;
        }
        $this->nginx = (string) $values['nginx_directives'];
        $this->apache = (string) $values['apache_directives'];
        $this->resetValidation();
        $this->dispatch('toast', message: __('The directives are back to their previous state.'));
    }

    private static function clean(string $text): ?string
    {
        $text = trim(str_replace("\r\n", "\n", $text));

        return $text === '' ? null : $text;
    }

    public function render(): View
    {
        $site = $this->site();

        return view('livewire.sites.directives', ['site' => $site])
            ->title(__('Web server directives · :domain · Cpx', ['domain' => $site->domain]));
    }
}
