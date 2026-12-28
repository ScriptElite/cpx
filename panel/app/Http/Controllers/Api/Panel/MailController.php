<?php

namespace App\Http\Controllers\Api\Panel;

use App\Enums\MailDomainStatus;
use App\Livewire\Mail\MailDomainShow;
use App\Models\Mailbox;
use App\Models\MailDomain;
use App\Models\MailForwarder;
use App\Models\Site;
use App\Services\Customers\Quotas;
use App\Services\Mail\MailDomains;
use App\Services\Mail\MailPassword;
use App\Services\Mail\MailSettings;
use App\Support\Hostnames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 电子邮件：邮件域名、其邮箱和转发。调用者未提供密码时，会在
 * 此处生成并仅返回一次；面板只保存其哈希值。
 */
class MailController extends ApiController
{
    public function __construct(private readonly MailDomains $domains) {}

    public function index(Request $request): JsonResponse
    {
        $domains = MailDomain::visibleTo($this->user($request))->withCount('mailboxes', 'forwarders')->orderBy('name')->get();

        return response()->json(['data' => $domains->map(fn (MailDomain $d) => [
            'name' => $d->name,
            'status' => $d->status->value,
            'mailboxes' => $d->mailboxes_count,
            'forwarders' => $d->forwarders_count,
            'last_error' => $d->last_error,
        ])->values()]);
    }

    public function show(Request $request, string $domain): JsonResponse
    {
        return response()->json(['data' => $this->domainData($this->find($request, $domain))]);
    }

    /**
     * POST /api/v1/mail/domains {name}：为域名开启邮件（客户：
     * 只能是其自己站点的域名）。
     */
    public function enable(Request $request, MailSettings $settings): JsonResponse
    {
        $user = $this->user($request);
        $name = Hostnames::normalize((string) $request->validate(['name' => ['required', 'string', 'max:253']], [], ['name' => __('domain')])['name']);
        if (! Hostnames::isValidDomain($name)) {
            return $this->refuse(__('Enter a valid domain, for example example.com.'));
        }
        if (! $settings->isSetUp()) {
            return $this->refuse(__('The mail server is not set up yet; set it up on the Email page of the panel first.'), 409);
        }
        if ($name === $settings->hostname()) {
            return $this->refuse(__('This is the mail server\'s own name; turn on email for the domain itself.'));
        }
        $site = Site::visibleTo($user)->where('domain', $name)->first();
        if (! $user->is_admin && $site === null && ! Site::visibleTo($user)->whereJsonContains('aliases', $name)->exists()) {
            return $this->refuse(__('You can turn on email only for the domains of your own sites.'), 403);
        }
        $existing = MailDomain::where('name', $name)->first();
        if ($existing !== null && $existing->status !== MailDomainStatus::Deleting) {
            return $this->refuse(__('Email is already on for this domain.'), 409);
        }
        $domain = $this->domains->enable($name, $site);
        $this->audit($request, __('Email'), $existing ? __('Email turned on again for :name; the mailboxes are back.', ['name' => $name]) : __('Email turned on for :name.', ['name' => $name]));

        return response()->json(['data' => $this->domainData($domain->fresh())], 202);
    }

    /**
     * POST /api/v1/mail/domains/{domain}/mailboxes {name, password?, quota_mb?}
     */
    public function storeMailbox(Request $request, MailSettings $settings, Quotas $quotas, string $domain): JsonResponse
    {
        $domain = $this->find($request, $domain, writable: true);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'password' => ['nullable', 'string', 'max:200'],
            'quota_mb' => ['nullable', 'integer', 'min:0', 'max:10485760'],
        ], [], ['name' => __('name'), 'password' => __('password'), 'quota_mb' => __('quota')]);
        $name = mb_strtolower(trim($data['name']));
        if (($error = MailDomainShow::nameError($domain, $name)) !== null) {
            return $this->refuse($error);
        }
        $address = $domain->address($name);
        $generated = ($data['password'] ?? '') === '';
        $password = $generated ? MailPassword::generate() : $data['password'];
        if (($weak = MailPassword::weakness($password, $address)) !== null) {
            return $this->refuse($weak);
        }
        if ($refusal = $quotas->refusal($domain->site?->customer(), 'mailboxes')) {
            return $this->refuse($refusal);
        }
        $mailbox = $this->domains->createMailbox($domain, $name, $password, (int) ($data['quota_mb'] ?? $settings->defaultQuotaMb()));
        Quotas::forget();
        $this->audit($request, __('Email · :name', ['name' => $domain->name]), __(':address created.', ['address' => $address]));

        return response()->json(['data' => $this->mailbox($domain, $mailbox) + ['password' => $generated ? $password : null]], 201);
    }

    /**
     * PATCH /api/v1/mail/domains/{domain}/mailboxes/{name} {password?, generate?, quota_mb?}
     */
    public function updateMailbox(Request $request, string $domain, string $name): JsonResponse
    {
        $domain = $this->find($request, $domain, writable: true);
        $mailbox = $domain->mailboxes()->where('name', $name)->first() ?? $this->missing(__('There is no mailbox :address.', ['address' => $domain->address($name)]));
        $data = $request->validate([
            'password' => ['nullable', 'string', 'max:200'],
            'generate' => ['nullable', 'boolean'],
            'quota_mb' => ['nullable', 'integer', 'min:0', 'max:10485760'],
        ], [], ['password' => __('password'), 'quota_mb' => __('quota')]);
        $generated = (bool) ($data['generate'] ?? false) && ($data['password'] ?? '') === '';
        $password = $generated ? MailPassword::generate() : ($data['password'] ?? '');
        if ($password !== '' && ($weak = MailPassword::weakness($password, $domain->address($name))) !== null) {
            return $this->refuse($weak);
        }
        $values = isset($data['quota_mb']) ? ['quota_mb' => (int) $data['quota_mb']] : [];
        if ($values === [] && $password === '') {
            return $this->refuse(__('Nothing to change: give a new password or a quota.'));
        }
        $this->domains->updateMailbox($mailbox, $values, $password);
        $this->audit($request, __('Email · :name', ['name' => $domain->name]), $password !== '' ? __(':address updated. The new password works at once.', ['address' => $domain->address($name)]) : __(':address updated.', ['address' => $domain->address($name)]));

        return response()->json(['data' => $this->mailbox($domain, $mailbox->fresh()) + ['password' => $generated ? $password : null]]);
    }

    /**
     * DELETE /api/v1/mail/domains/{domain}/mailboxes/{name}：邮箱
     * 立即停用；其邮件在十分钟后删除。
     */
    public function destroyMailbox(Request $request, string $domain, string $name): JsonResponse
    {
        $domain = $this->find($request, $domain, writable: true);
        $mailbox = $domain->mailboxes()->where('name', $name)->first() ?? $this->missing(__('There is no mailbox :address.', ['address' => $domain->address($name)]));
        $this->domains->deleteMailboxes($domain, [$mailbox->id]);
        Quotas::forget();
        $this->audit($request, __('Email · :name', ['name' => $domain->name]), __(':address deleted.', ['address' => $mailbox->address()]));

        return response()->json(null, 204);
    }

    /**
     * PUT /api/v1/mail/domains/{domain}/forwarders/{name} {to}：name 为 "*"
     * 表示全收地址；to 是地址列表或地址文本。
     */
    public function saveForwarder(Request $request, string $domain, string $name): JsonResponse
    {
        $domain = $this->find($request, $domain, writable: true);
        $name = mb_strtolower($name);
        $request->validate(['to' => ['required']], [], ['to' => __('target')]);
        $existing = $domain->forwarders()->where('name', $name)->first();
        if ($existing === null && $name !== MailForwarder::CATCH_ALL && ($error = MailDomainShow::nameError($domain, $name)) !== null) {
            return $this->refuse($error);
        }
        $to = $request->input('to');
        [$list, $error] = MailDomainShow::parseAddresses(is_array($to) ? implode(',', $to) : (string) $to, $domain->address($name));
        if ($error !== null) {
            return $this->refuse($error);
        }
        if ($list === []) {
            return $this->refuse(__('Write at least one address.'));
        }
        $forwarder = $this->domains->saveForwarder($domain, $name, $list);
        $label = $name === MailForwarder::CATCH_ALL ? __('Catch-all forwarder') : $domain->address($name);
        $this->audit($request, __('Email · :name', ['name' => $domain->name]), $existing === null ? __(':label added.', ['label' => $label]) : __(':label updated.', ['label' => $label]));

        return response()->json(['data' => ['name' => $forwarder->name, 'address' => $name === MailForwarder::CATCH_ALL ? '*@'.$domain->name : $domain->address($name), 'to' => $forwarder->destinations]], $existing ? 200 : 201);
    }

    public function destroyForwarder(Request $request, string $domain, string $name): JsonResponse
    {
        $domain = $this->find($request, $domain, writable: true);
        $forwarder = $domain->forwarders()->where('name', mb_strtolower($name))->first() ?? $this->missing(__('There is no forwarder :address.', ['address' => $domain->address($name)]));
        $this->domains->deleteForwarder($forwarder);
        $this->audit($request, __('Email · :name', ['name' => $domain->name]), __(':label deleted.', ['label' => $forwarder->name === MailForwarder::CATCH_ALL ? __('Catch-all forwarder') : $domain->address($forwarder->name)]));

        return response()->json(null, 204);
    }

    private function find(Request $request, string $name, bool $writable = false): MailDomain
    {
        $domain = MailDomain::visibleTo($this->user($request))->with('site.systemUser.customer.package')->where('name', mb_strtolower($name))->first()
            ?? $this->missing(__('Email is not on for :name.', ['name' => $name]));
        if ($writable && $domain->status === MailDomainStatus::Deleting) {
            $this->missing(__('Email for :name is being turned off.', ['name' => $domain->name]));
        }

        return $domain;
    }

    /**
     * @return array<string, mixed>
     */
    private function domainData(MailDomain $domain): array
    {
        return [
            'name' => $domain->name,
            'status' => $domain->status->value,
            'site' => $domain->site?->domain,
            'spam_filter' => (bool) $domain->spam_filter,
            'last_error' => $domain->last_error,
            'mailboxes' => $domain->mailboxes()->orderBy('name')->get()->map(fn (Mailbox $m) => $this->mailbox($domain, $m))->values(),
            'forwarders' => $domain->forwarders()->orderBy('name')->get()->map(fn (MailForwarder $f) => [
                'name' => $f->name,
                'address' => $f->name === MailForwarder::CATCH_ALL ? '*@'.$domain->name : $domain->address($f->name),
                'to' => $f->destinations,
            ])->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mailbox(MailDomain $domain, Mailbox $m): array
    {
        return [
            'address' => $domain->address($m->name),
            'name' => $m->name,
            'quota_mb' => $m->quota_mb,
            'usage_bytes' => $m->usage_bytes,
            'forward_to' => $m->forward_to ?? [],
        ];
    }
}
