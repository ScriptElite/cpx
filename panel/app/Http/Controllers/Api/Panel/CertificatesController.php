<?php

namespace App\Http\Controllers\Api\Panel;

use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\Site;
use App\Services\Ssl\Certificates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SSL：各站点的证书、按需申请 Let's Encrypt 证书、续期以及
 * HTTP 到 HTTPS 的跳转。
 */
class CertificatesController extends ApiController
{
    /**
     * GET /api/v1/certificates：每个可见站点及其证书。
     */
    public function index(Request $request): JsonResponse
    {
        $sites = Site::visibleTo($this->user($request))->with('certificate', 'certificates')->orderBy('domain')->get();

        return response()->json(['data' => $sites->map(fn (Site $s) => $this->ssl($s))->values()]);
    }

    public function show(Request $request, string $domain): JsonResponse
    {
        return response()->json(['data' => $this->ssl($this->findSite($request, $domain, ['certificates']))]);
    }

    /**
     * POST /api/v1/sites/{domain}/ssl {wildcard?, only_domain?}：向
     * Let's Encrypt 申请证书（为站点域名申请新的证书，或重新申请
     * 相同域名）。
     */
    public function issue(Request $request, Certificates $certificates, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['certificates', 'subdomains', 'redirects']);
        $data = $request->validate(['wildcard' => ['nullable', 'boolean'], 'only_domain' => ['nullable', 'boolean']]);
        if ($refusal = $this->busy($site)) {
            return $this->refuse($refusal, 409);
        }
        $wildcard = ($data['wildcard'] ?? false) && $certificates->zoneFor($site->domain) !== null;
        if (($data['wildcard'] ?? false) && ! $wildcard) {
            return $this->refuse(__('A wildcard certificate needs the domain\'s DNS zone on this server.'));
        }
        if (($data['only_domain'] ?? false) && ! $wildcard) {
            // 仅限域名本身：从本次请求中去掉其他名称。
            $site->setAttribute('aliases', []);
            $site->setRelation('subdomains', collect());
            $site->setRelation('redirects', collect());
        }
        $certificate = $certificates->letsEncrypt($site, $wildcard);
        $this->audit($request, 'SSL · '.$site->domain, $certificate->isInstalled()
            ? __('Getting the :domain certificate again.', ['domain' => $site->domain])
            : __('Getting a Let\'s Encrypt certificate for :domain.', ['domain' => $site->domain]), route('sites.ssl', $site, false));

        return response()->json(['data' => $this->ssl($site->fresh(['certificate', 'certificates']))], 202);
    }

    /**
     * POST /api/v1/sites/{domain}/ssl/renew：立即续期 Let's Encrypt
     * 证书。
     */
    public function renew(Request $request, Certificates $certificates, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['certificates']);
        $certificate = $site->certificate;
        if ($certificate === null || ! $certificate->isLetsEncrypt()) {
            return $this->refuse(__('This site has no Let\'s Encrypt certificate; get one first.'));
        }
        if ($refusal = $this->busy($site)) {
            return $this->refuse($refusal, 409);
        }
        $certificates->reissue($certificate);
        $this->audit($request, 'SSL · '.$site->domain, __('Renewing the certificate.'), route('sites.ssl', $site, false));

        return response()->json(['data' => $this->ssl($site->fresh(['certificate', 'certificates']))], 202);
    }

    /**
     * PUT /api/v1/sites/{domain}/ssl/https {redirect}：将 HTTP 跳转到
     * HTTPS，或停止该跳转。
     */
    public function https(Request $request, Certificates $certificates, string $domain): JsonResponse
    {
        $site = $this->findSite($request, $domain, ['certificates']);
        $on = (bool) $request->validate(['redirect' => ['required', 'boolean']])['redirect'];
        if ($site->status->isBusy()) {
            return $this->refuse(__('The site is changing right now; try again a little later.'), 409);
        }
        if ($on && ! $site->hasHttps()) {
            return $this->refuse(__('A certificate is needed first; the redirect cannot be turned on without HTTPS.'));
        }
        if ((bool) $site->https_redirect !== $on) {
            $certificates->setRedirect($site, $on);
            $this->audit($request, 'SSL · '.$site->domain, $on ? __('HTTP requests will be redirected to HTTPS.') : __('HTTP redirect turned off.'), route('sites.ssl', $site, false));
        }

        return response()->json(['data' => $this->ssl($site->fresh(['certificate', 'certificates']))]);
    }

    private function busy(Site $site): ?string
    {
        $pending = $site->pendingCertificate();
        if ($site->status->isBusy() || $site->certificate?->status === CertificateStatus::Issuing || $pending?->status === CertificateStatus::Issuing) {
            return __('A certificate is being obtained for this site, or the site is changing.');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function ssl(Site $site): array
    {
        $certificate = $site->certificate;
        $pending = $site->pendingCertificate();
        $state = $site->sslState();

        return [
            'site' => $site->domain,
            'state' => ['text' => $state->label(), 'tone' => $state->tone(), 'busy' => $state->isBusy()],
            'https_redirect' => (bool) $site->https_redirect,
            'certificate' => $certificate ? $this->certificate($certificate) : null,
            'pending' => $pending && $pending->id !== $certificate?->id ? $this->certificate($pending) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function certificate(Certificate $c): array
    {
        return [
            'source' => $c->source,
            'issuer' => $c->issuerLabel(),
            'names' => $c->domains ?? [],
            'status' => $c->status->value,
            'not_after' => $c->not_after?->toIso8601String(),
            'days_left' => $c->daysLeft(),
            'auto_renew' => (bool) $c->auto_renew,
            'error' => $c->last_error ?? $c->renew_error,
        ];
    }
}
