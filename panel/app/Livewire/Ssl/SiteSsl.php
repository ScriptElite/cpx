<?php

namespace App\Livewire\Ssl;

use App\Enums\CertificateStatus;
use App\Livewire\Attributes\ForCustomers;
use App\Models\Certificate;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\AgentUnavailableException;
use App\Services\Ssl\Certificates;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * 站点内的 SSL 工具：其证书、Let's Encrypt 或上传的证书，
 * 以及 HTTP 到 HTTPS 的重定向。
 */
#[Layout('components.layouts.app')]
#[ForCustomers]
class SiteSsl extends Component
{
    public int $siteId;

    public bool $requesting = false;

    public bool $includeAliases = true;

    public bool $wildcard = false;

    public bool $uploading = false;

    public string $certificatePem = '';

    public string $privateKeyPem = '';

    public string $chainPem = '';

    public bool $confirmingRemove = false;

    public function mount(int $site): void
    {
        $this->siteId = Site::visibleTo(auth()->user())->findOrFail($site)->id;
    }

    public function openRequest(): void
    {
        $this->reset('includeAliases', 'wildcard');
        $this->requesting = true;
    }

    public function requestCertificate(Certificates $certificates): void
    {
        $site = $this->site();
        if ($site === null || $this->busy($site)) {
            return;
        }
        $wildcard = $this->wildcard && $certificates->zoneFor($site->domain) !== null;
        if (! $this->includeAliases && ! $wildcard) {
            // 仅该域名本身：从本次请求中去掉其他名称。
            $site->setAttribute('aliases', []);
            $site->setRelation('subdomains', collect());
            $site->setRelation('redirects', collect());
        }
        $certificate = $certificates->letsEncrypt($site, $wildcard);
        $this->requesting = false;
        $this->dispatch('toast', message: $certificate->isInstalled()
            ? __('Getting the :domain certificate again.', ['domain' => $site->domain])
            : __('Getting a Let\'s Encrypt certificate for :domain.', ['domain' => $site->domain]));
    }

    public function renew(Certificates $certificates): void
    {
        $certificate = $this->site()?->certificate;
        if ($certificate === null || ! $certificate->isLetsEncrypt() || $certificate->status === CertificateStatus::Issuing) {
            return;
        }
        $certificates->reissue($certificate);
        $this->dispatch('toast', message: __('Renewing the certificate.'));
    }

    public function openUpload(): void
    {
        $this->reset('certificatePem', 'privateKeyPem', 'chainPem');
        $this->resetValidation();
        $this->uploading = true;
    }

    public function upload(Certificates $certificates, AgentClient $agent): void
    {
        $site = $this->site();
        if ($site === null || $this->busy($site)) {
            return;
        }
        $this->validate([
            'certificatePem' => ['required', 'string', 'max:65536'],
            'privateKeyPem' => ['required', 'string', 'max:32768'],
            'chainPem' => ['nullable', 'string', 'max:65536'],
        ], [], ['certificatePem' => 'certificate', 'privateKeyPem' => __('private key'), 'chainPem' => __('intermediate certificates')]);

        $previous = $site->certificate_id;
        try {
            $certificates->upload($site, $agent, $this->certificatePem, $this->privateKeyPem, $this->chainPem);
        } catch (AgentException $e) {
            $this->addError('certificatePem', $e instanceof AgentUnavailableException
                ? __('The server agent cannot be reached. Check it on the server with "systemctl status cpx-agent".')
                : self::uploadError($e->reason));

            return;
        }
        $this->reset('certificatePem', 'privateKeyPem', 'chainPem');
        $this->uploading = false;
        $this->dispatch('toast',
            message: __('Certificate uploaded; applying the site\'s HTTPS settings.'),
            source: $this->getId(),
            undo: ['method' => 'undoSwap', 'args' => [$previous]],
        );
    }

    public function setRedirect(bool $on, Certificates $certificates): void
    {
        $site = $this->site();
        if ($site === null || $this->busy($site) || $site->https_redirect === $on) {
            return;
        }
        $certificates->setRedirect($site, $on);
        $this->dispatch('toast',
            message: $on ? __('HTTP requests will be redirected to HTTPS.') : __('HTTP redirect turned off.'),
            source: $this->getId(),
            undo: ['method' => 'setRedirect', 'args' => [! $on]],
        );
    }

    public function setAutoRenew(bool $on): void
    {
        $certificate = $this->site()?->certificate;
        if (! $certificate?->isLetsEncrypt() || $certificate->auto_renew === $on) {
            return;
        }
        $certificate->update(['auto_renew' => $on]);
        $this->dispatch('toast',
            message: $on ? __('Automatic renewal turned on.') : __('Automatic renewal turned off; when the certificate expires the site will show an HTTPS error.'),
            source: $this->getId(),
            undo: ['method' => 'setAutoRenew', 'args' => [! $on]],
        );
    }

    public function remove(Certificates $certificates): void
    {
        $site = $this->site();
        $this->confirmingRemove = false;
        if ($site === null || $site->certificate_id === null || $this->busy($site)) {
            return;
        }
        $previous = $site->certificate_id;
        $certificates->use($site, null);
        $this->dispatch('toast',
            message: __('Certificate removed; the site will open over HTTP only.'),
            source: $this->getId(),
            undo: ['method' => 'undoSwap', 'args' => [$previous]],
        );
    }

    /**
     * 上传和移除的撤销：返回之前使用的证书，
     * 前提是服务器上仍有该证书。
     */
    public function undoSwap(?int $previous, Certificates $certificates): void
    {
        $site = $this->site();
        if ($site === null) {
            return;
        }
        $certificate = $previous === null ? null : $site->certificates()->find($previous);
        if ($previous !== null && $certificate === null) {
            $this->dispatch('toast', message: __('The previous certificate is no longer on the server; it could not be brought back.'));

            return;
        }
        $certificates->use($site, $certificate);
        $this->dispatch('toast', message: __('Undone.'));
    }

    public function render(Certificates $certificates): View
    {
        $site = $this->site();
        if ($site === null) {
            return view('livewire.sites.gone');
        }
        $certificate = $site->certificate;
        // 尚未生成证书的请求。
        $pending = $site->certificates()
            ->whereKeyNot($site->certificate_id ?? 0)
            ->whereIn('status', [CertificateStatus::Issuing, CertificateStatus::WaitingDns, CertificateStatus::Failed])
            ->latest('id')
            ->first();

        return view('livewire.ssl.site', [
            'site' => $site,
            'certificate' => $certificate,
            'pending' => $pending,
            'zone' => $certificates->zoneFor($site->domain),
            'busy' => $site->status->isBusy() || $certificate?->status === CertificateStatus::Issuing || $pending?->status === CertificateStatus::Issuing,
        ])->title('SSL · '.$site->domain.' · Cpx');
    }

    private function site(): ?Site
    {
        return Site::visibleTo(auth()->user())->with('certificate')->find($this->siteId);
    }

    private function busy(Site $site): bool
    {
        return $site->status->isBusy();
    }

    /**
     * 将 agent 返回的原因转换成上传表单中的一句话。
     */
    public static function uploadError(string $reason): string
    {
        return match (true) {
            str_contains($reason, 'does not belong') => __('The private key does not belong to this certificate.'),
            str_contains($reason, 'expired') => __('The certificate has expired.'),
            str_contains($reason, 'does not cover') => __('The certificate does not cover this domain. :reason', ['reason' => $reason]),
            str_contains($reason, 'password') => __('The private key has a passphrase; upload it without one.'),
            str_contains($reason, 'no PEM certificate') => __('The certificate is not in PEM format (it must start with -----BEGIN CERTIFICATE-----).'),
            str_contains($reason, 'no PEM private key') => __('The private key is not in PEM format (it must start with -----BEGIN PRIVATE KEY-----).'),
            default => __('The certificate could not be installed: :reason', ['reason' => $reason]),
        };
    }
}
