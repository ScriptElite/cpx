<?php

namespace App\Livewire\Settings;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Setting;
use App\Services\Agent\AgentException;
use App\Services\Settings\PanelSettings;
use App\Services\Sites\SiteDomains;
use App\Services\Ssl\Certificates;
use App\Support\Hostnames;
use App\Support\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * 设置 → 常规：面板的名称、地址、端口、时区、
 * 语言和会话时长，以及面板自己的证书。
 */
#[Layout('components.layouts.app')]
#[Title('General settings · Cpx')]
class GeneralSettings extends Component
{
    public string $hostname = '';

    public string $panelName = '';

    public string $timezone = '';

    /** 服务器的默认语言。 */
    public string $locale = '';

    public bool $sshBanner = false;

    public string $sshBannerText = '';

    public string $sessionMinutes = '';

    /** 勾选“记住我”的浏览器被记住的天数；0 表示关闭。 */
    public string $rememberDays = '';

    public bool $changingPort = false;

    public string $port = '';

    public bool $uploading = false;

    public string $certificate = '';

    public string $privateKey = '';

    public string $chain = '';

    public function mount(PanelSettings $settings): void
    {
        $this->hostname = (string) Setting::get('panel.hostname', '');
        $this->panelName = (string) Setting::get('panel.name', '');
        $this->timezone = $settings->timezone();
        $this->locale = $settings->locale();
        $banner = $settings->sshBanner();
        $this->sshBanner = $banner['enabled'];
        $this->sshBannerText = $banner['text'];
        $this->sessionMinutes = (string) $settings->sessionMinutes();
        $this->rememberDays = (string) $settings->rememberDays();
    }

    public function save(PanelSettings $settings, Certificates $certificates): void
    {
        $this->hostname = Hostnames::normalize($this->hostname);
        $this->panelName = trim($this->panelName);
        $this->sessionMinutes = trim($this->sessionMinutes);
        $this->validate([
            'hostname' => [
                'nullable',
                fn ($attr, $value, $fail) => Hostnames::isValidDomain($value) ? null : $fail(__('Enter a valid name, for example panel.example.com.')),
                fn ($attr, $value, $fail) => $this->usedBySite($value) ? $fail(__('This name is used by a site; choose a separate name for the panel, for example panel.:value.', ['value' => $value])) : null,
                fn ($attr, $value, $fail) => $value !== '' && $value === Setting::get('mail.hostname') ? $fail(__('This name is the mail server\'s name; choose a separate name for the panel.')) : null,
            ],
            'panelName' => ['nullable', 'string', 'max:80'],
            'timezone' => ['required', 'string', 'max:64', fn ($attr, $value, $fail) => in_array($value, timezone_identifiers_list(), true) ? null : $fail(__('Choose a time zone from the list.'))],
            'locale' => ['required', Rule::in(array_keys(Locales::all()))],
            'sshBanner' => ['boolean'],
            'sshBannerText' => ['nullable', 'string', 'max:4000'],
            'sessionMinutes' => ['required', 'integer', 'min:15', 'max:10080'],
            'rememberDays' => ['required', Rule::in(array_map('strval', PanelSettings::REMEMBER_CHOICES))],
        ], [
            'sessionMinutes.min' => __('The session length must be at least 15 minutes.'),
            'sessionMinutes.max' => __('The session length can be 7 days (10080 minutes) at most.'),
        ], ['hostname' => __('panel address'), 'panelName' => __('control panel name'), 'timezone' => __('time zone'), 'locale' => __('language'), 'sessionMinutes' => __('session length'), 'rememberDays' => __('remember me length')]);

        $previous = $this->current($settings);
        if ($this->sshBanner && trim($this->sshBannerText) === '') {
            $this->addError('sshBannerText', __('Write the banner text or turn the banner off.'));

            return;
        }
        if ($this->sshBanner !== $previous['ssh_banner'] || $this->sshBannerText !== $previous['ssh_banner_text']) {
            try {
                $settings->setSshBanner($this->sshBanner, $this->sshBannerText);
            } catch (AgentException $e) {
                $this->addError('sshBannerText', __('The SSH login banner could not be saved: :reason', ['reason' => $e->reason]));

                return;
            }
        }
        if ($this->timezone !== $previous['timezone']) {
            try {
                $settings->setTimezone($this->timezone);
            } catch (AgentException $e) {
                $this->addError('timezone', __('The server\'s time zone could not be changed: :reason', ['reason' => $e->reason]));

                return;
            }
        }
        $settings->setSessionMinutes((int) $this->sessionMinutes);
        if ((int) $this->rememberDays !== $previous['remember']) {
            $settings->setRememberDays((int) $this->rememberDays);
        }
        $settings->setLocale($this->locale);
        Setting::put('panel.hostname', $this->hostname ?: null);
        Setting::put('panel.name', $this->panelName !== '' ? $this->panelName : null);

        // 新地址会立即获取证书；DNS 检查会在该地址指向此处
        // 之前阻止 Let's Encrypt 介入。
        $issuing = $this->hostname !== '' && $this->hostname !== ($previous['hostname'] ?? '') && ! $this->panelBusy();
        if ($issuing) {
            $certificates->issuePanel($this->hostname);
        }

        $message = $issuing ? __('General settings saved. Getting the panel certificate.') : __('General settings saved.');
        // 当此人使用服务器的默认设置时，页面会立即切换为新语言
        // （撤销仍保留在活动日志中）。
        if (Locales::forUser(auth()->user()) !== app()->getLocale()) {
            Locales::apply(Locales::forUser(auth()->user()));
            session()->flash('toast', $issuing ? __('General settings saved. Getting the panel certificate.') : __('General settings saved.'));
            $this->redirect(route('settings.general'));

            return;
        }
        $this->dispatch('toast', message: $message, source: $this->getId(), undo: ['method' => 'undoSave', 'args' => [$previous]]);
    }

    /**
     * @param  array{hostname: ?string, name: ?string, timezone: string, locale?: string, session: int, remember?: int, ssh_banner?: bool, ssh_banner_text?: string}  $previous
     */
    public function undoSave(PanelSettings $settings, array $previous): void
    {
        $timezone = (string) ($previous['timezone'] ?? '');
        if ($timezone !== '' && in_array($timezone, timezone_identifiers_list(), true) && $timezone !== $settings->timezone()) {
            try {
                $settings->setTimezone($timezone);
            } catch (AgentException $e) {
                $this->dispatch('toast', message: __('The time zone could not be changed back: :reason', ['reason' => $e->reason]));

                return;
            }
        }
        $settings->setSessionMinutes(max(15, min(10080, (int) ($previous['session'] ?? PanelSettings::DEFAULT_SESSION_MINUTES))));
        // 更短的天数让面板忘记的浏览器保持忘记。
        $remember = (int) ($previous['remember'] ?? $settings->rememberDays());
        if (in_array($remember, PanelSettings::REMEMBER_CHOICES, true) && $remember !== $settings->rememberDays()) {
            $settings->setRememberDays($remember);
        }
        if (Locales::supports($previous['locale'] ?? null)) {
            $settings->setLocale($previous['locale']);
        }
        try {
            $settings->setSshBanner((bool) ($previous['ssh_banner'] ?? false), (string) ($previous['ssh_banner_text'] ?? ''));
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The SSH login banner could not be restored: :reason', ['reason' => $e->reason]));

            return;
        }
        $hostname = Hostnames::normalize((string) ($previous['hostname'] ?? ''));
        Setting::put('panel.hostname', $hostname !== '' && Hostnames::isValidDomain($hostname) ? $hostname : null);
        $panelName = trim((string) ($previous['name'] ?? ''));
        Setting::put('panel.name', $panelName !== '' ? $panelName : null);
        $this->mount($settings);
        $this->resetValidation();
        $this->dispatch('toast', message: __('The change to the general settings was undone.'));
    }

    public function openPort(PanelSettings $settings): void
    {
        $this->resetValidation('port');
        $this->port = '';
        $this->changingPort = $settings->portChange() === null;
    }

    public function savePort(PanelSettings $settings): void
    {
        $this->resetValidation('port');
        $port = trim($this->port);
        $problem = ctype_digit($port) ? $settings->portProblem((int) $port) : __('Enter a port number, for example 9443.');
        if ($problem !== null) {
            $this->addError('port', $problem);

            return;
        }
        try {
            $settings->changePort((int) $port);
        } catch (AgentException $e) {
            $this->addError('port', $e->getCode() === AgentException::INVALID_PARAMS ? __('This port cannot be used: :reason', ['reason' => $e->reason]) : __('The port could not be changed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->changingPort = false;
        $this->dispatch('toast', message: __('The panel also opened on port :port. Open it from the new address and confirm.', ['port' => $port]));
    }

    /**
     * 保留新端口。只能从新端口本身确认：这表示该端口
     * 对确认者而言可访问。
     */
    public function acceptPort(PanelSettings $settings): void
    {
        $change = $settings->portChange();
        if ($change === null) {
            return;
        }
        if (request()->getPort() !== (int) $change['to']) {
            $this->dispatch('toast', message: __('Confirm from the new port; that shows the new port is reachable for you.'));

            return;
        }
        try {
            $settings->confirmPort();
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The port could not be changed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast', message: __('The panel is now only on port :to.', ['to' => $change['to']]), source: $this->getId(), undo: ['method' => 'portBack', 'args' => [(int) $change['from']]]);
    }

    public function revertPort(PanelSettings $settings): void
    {
        $change = $settings->portChange();
        if ($change === null) {
            return;
        }
        try {
            $settings->revertPort();
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('Could not return to the old port: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast', message: __('The port change was cancelled; the panel stayed on port :from.', ['from' => $change['from']]));
    }

    /**
     * 撤销已确认的更改：恢复之前的端口，并再次进入
     * 确认窗口。
     */
    public function portBack(PanelSettings $settings, int $port): void
    {
        if ($settings->portChange() !== null || $settings->portProblem($port) !== null) {
            return;
        }
        try {
            $settings->changePort($port);
        } catch (AgentException $e) {
            $this->dispatch('toast', message: __('The old port could not be opened: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->dispatch('toast', message: __('The panel opened on port :port again as well; confirm from the old address.', ['port' => $port]));
    }

    public function issuePanel(Certificates $certificates): void
    {
        $hostname = (string) Setting::get('panel.hostname', '');
        if ($hostname === '' || $this->panelBusy()) {
            return;
        }
        $certificates->issuePanel($hostname);
        $this->dispatch('toast', message: __('Getting the panel certificate.'));
    }

    public function openUpload(): void
    {
        $this->resetValidation();
        $this->certificate = $this->privateKey = $this->chain = '';
        $this->uploading = true;
    }

    public function uploadCertificate(PanelSettings $settings): void
    {
        $this->validate([
            'certificate' => ['required', 'string', 'max:65536', 'regex:/-----BEGIN CERTIFICATE-----/'],
            'privateKey' => ['required', 'string', 'max:65536', 'regex:/-----BEGIN [A-Z ]*PRIVATE KEY-----/'],
            'chain' => ['nullable', 'string', 'max:131072'],
        ], [
            'certificate.regex' => __('Paste a certificate in PEM format (it starts with -----BEGIN CERTIFICATE-----).'),
            'privateKey.regex' => __('Paste a private key in PEM format (it starts with -----BEGIN PRIVATE KEY-----).'),
        ], ['certificate' => 'certificate', 'privateKey' => __('private key'), 'chain' => __('intermediate certificates')]);
        try {
            $settings->uploadCertificate($this->certificate, $this->privateKey, $this->chain);
        } catch (AgentException $e) {
            $this->addError('certificate', __('The certificate could not be installed: :reason', ['reason' => $e->reason]));

            return;
        }
        $this->uploading = false;
        $this->certificate = $this->privateKey = $this->chain = '';
        // 撤销会为面板地址重新回到 Let's Encrypt。
        $this->dispatch('toast', message: __('The panel\'s own certificate was installed.'), source: $this->getId(),
            undo: Setting::get('panel.hostname') ? ['method' => 'issuePanel', 'args' => []] : null);
    }

    public function render(PanelSettings $settings): View
    {
        return view('livewire.settings.general', [
            'panel' => Certificate::where('kind', 'panel')->first(),
            'savedHostname' => (string) Setting::get('panel.hostname', ''),
            'portNow' => $settings->port(),
            'portChange' => $settings->portChange(),
            'requestPort' => request()->getPort(),
            'timezones' => $this->timezoneOptions($settings),
        ]);
    }

    /**
     * @return list<string>
     */
    private function timezoneOptions(PanelSettings $settings): array
    {
        $zones = array_values(array_intersect($settings->timezones(), timezone_identifiers_list()));
        if (! in_array($this->timezone, $zones, true)) {
            array_unshift($zones, $this->timezone);
        }

        return $zones;
    }

    /**
     * @return array{hostname: ?string, name: ?string, timezone: string, locale: string, session: int, remember: int, ssh_banner: bool, ssh_banner_text: string}
     */
    private function current(PanelSettings $settings): array
    {
        $banner = $settings->sshBanner();

        return [
            'hostname' => Setting::get('panel.hostname'),
            'name' => Setting::get('panel.name'),
            'timezone' => $settings->timezone(),
            'locale' => $settings->locale(),
            'session' => $settings->sessionMinutes(),
            'remember' => $settings->rememberDays(),
            'ssh_banner' => $banner['enabled'],
            'ssh_banner_text' => $banner['text'],
        ];
    }

    private function panelBusy(): bool
    {
        return Certificate::where('kind', 'panel')->where('status', CertificateStatus::Issuing)->exists();
    }

    private function usedBySite(string $hostname): bool
    {
        return app(SiteDomains::class)->siteFor($hostname) !== null;
    }
}
