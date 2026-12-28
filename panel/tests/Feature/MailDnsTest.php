<?php

namespace Tests\Feature;

use App\Jobs\SyncDnsZone;
use App\Models\DnsZone;
use App\Models\MailDomain;
use App\Models\Setting;
use App\Services\Mail\MailDns;
use App\Services\Mail\PublicDns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailDnsTest extends TestCase
{
    use RefreshDatabase;

    private const DKIM = 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Setting::put('dns.ipv4', '203.0.113.10');
        Setting::put('mail.hostname', 'mail.example.net');
    }

    private function dns(): MailDns
    {
        return app(MailDns::class);
    }

    /** @return list<string> */
    private function records(DnsZone $zone): array
    {
        return $zone->records()->get()
            ->map(fn ($r) => trim("{$r->name} {$r->type} ".($r->priority !== null ? $r->priority.' ' : '')."{$r->content}"))
            ->all();
    }

    public function test_writes_mail_records_into_the_domains_zone(): void
    {
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $domain = MailDomain::factory()->create(['name' => 'coffee.example.com', 'dkim_record' => self::DKIM]);

        $this->assertNotNull($this->dns()->apply($domain));

        $records = $this->records($zone);
        foreach ([
            '@ MX 10 mail.coffee.example.com.',
            'mail A 203.0.113.10',
            '@ TXT v=spf1 a mx ip4:203.0.113.10 ~all',
            'cpx._domainkey TXT '.self::DKIM,
            '_dmarc TXT v=DMARC1; p=none',
            'autoconfig CNAME mail.example.net.',
            'autodiscover CNAME mail.example.net.',
            '_autodiscover._tcp SRV 0 1 443 mail.example.net.',
            '_submissions._tcp SRV 0 1 465 mail.example.net.',
            '_imaps._tcp SRV 0 1 993 mail.example.net.',
        ] as $want) {
            $this->assertContains($want, $records);
        }
        Queue::assertPushed(SyncDnsZone::class);

        // 再次应用不会产生任何更改。
        $this->assertNull($this->dns()->apply($domain));
        $this->assertSame('Records are fine', $this->dns()->summary($domain)->label());
    }

    public function test_leaves_records_the_user_changed_unless_asked_to_fix(): void
    {
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $zone->records()->create(['name' => '@', 'type' => 'TXT', 'content' => 'v=spf1 include:_spf.google.com ~all', 'ttl' => 3600]);
        $zone->records()->create(['name' => '@', 'type' => 'TXT', 'content' => 'google-site-verification=abc', 'ttl' => 3600]);
        $zone->records()->create(['name' => 'cpx._domainkey', 'type' => 'TXT', 'content' => 'v=DKIM1; p=old', 'ttl' => 3600]);
        $domain = MailDomain::factory()->create(['name' => 'coffee.example.com', 'dkim_record' => self::DKIM]);

        $this->dns()->apply($domain);
        $records = $this->records($zone);
        $this->assertContains('@ TXT v=spf1 include:_spf.google.com ~all', $records);
        $this->assertNotContains('@ TXT v=spf1 a mx ip4:203.0.113.10 ~all', $records);
        // Cpx 自己的 DKIM 密钥始终保持最新。
        $this->assertContains('cpx._domainkey TXT '.self::DKIM, $records);
        $this->assertNotContains('cpx._domainkey TXT v=DKIM1; p=old', $records);

        $spf = collect($this->dns()->check($domain, public: false))->firstWhere('key', 'spf');
        $this->assertSame('different', $spf['zone']);
        $this->assertSame(['v=spf1 include:_spf.google.com ~all'], $spf['current']);
        $this->assertSame('1 record differs', $this->dns()->summary($domain)->label());

        $this->dns()->apply($domain, fix: true);
        $records = $this->records($zone);
        $this->assertContains('@ TXT v=spf1 a mx ip4:203.0.113.10 ~all', $records);
        $this->assertNotContains('@ TXT v=spf1 include:_spf.google.com ~all', $records);
        $this->assertContains('@ TXT google-site-verification=abc', $records, 'other TXT records stay');
    }

    public function test_subdomain_records_go_into_the_parent_zone(): void
    {
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $domain = MailDomain::factory()->create(['name' => 'shop.coffee.example.com']);

        $this->dns()->apply($domain);

        $records = $this->records($zone);
        $this->assertContains('shop MX 10 mail.shop.coffee.example.com.', $records);
        $this->assertContains('mail.shop A 203.0.113.10', $records);
        $this->assertContains('_dmarc.shop TXT v=DMARC1; p=none', $records);
    }

    public function test_remove_takes_back_only_cpx_records(): void
    {
        $zone = DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $domain = MailDomain::factory()->create(['name' => 'coffee.example.com', 'dkim_record' => self::DKIM]);
        $this->dns()->apply($domain);
        $zone->records()->where('type', 'TXT')->where('name', '_dmarc')->update(['content' => 'v=DMARC1; p=reject']);

        $this->dns()->remove($domain);

        $this->assertSame([
            '@ NS ns1.example.net.',
            '@ NS ns2.example.net.',
            '@ A 203.0.113.10',
            'www CNAME coffee.example.com.',
            '_dmarc TXT v=DMARC1; p=reject',
        ], $this->records($zone));
    }

    public function test_domain_without_a_zone_here_lists_records_to_add_elsewhere(): void
    {
        $domain = MailDomain::factory()->create(['name' => 'disarida.com']);
        $this->assertNull($this->dns()->apply($domain));
        $this->assertSame('DNS is elsewhere', $this->dns()->summary($domain)->label());

        $this->app->instance(PublicDns::class, new class extends PublicDns
        {
            public function lookup(string $name, string $type): ?array
            {
                return match ("{$name} {$type}") {
                    'disarida.com MX' => ['10 mail.disarida.com.'],
                    'disarida.com TXT' => ['v=spf1 a mx ip4:203.0.113.10 ~all', 'other'],
                    default => [],
                };
            }
        });
        $rows = collect(app(MailDns::class)->check($domain))->keyBy('key');
        $this->assertSame('Propagated', $rows['mx']['badge']->label());
        $this->assertSame('Propagated', $rows['spf']['badge']->label());
        $this->assertSame('Missing', $rows['dmarc']['badge']->label());
        $this->assertSame('nozone', $rows['dmarc']['zone']);
    }

    public function test_records_written_but_not_yet_seen_publicly(): void
    {
        DnsZone::factory()->withRecords()->create(['name' => 'coffee.example.com']);
        $domain = MailDomain::factory()->create(['name' => 'coffee.example.com']);
        $this->dns()->apply($domain);
        $this->app->instance(PublicDns::class, new class extends PublicDns
        {
            public function lookup(string $name, string $type): ?array
            {
                return $type === 'MX' ? ['10 mail.coffee.example.com.'] : [];
            }
        });

        $rows = collect(app(MailDns::class)->check($domain))->keyBy('key');
        $this->assertSame('Propagated', $rows['mx']['badge']->label());
        $this->assertSame('Written', $rows['spf']['badge']->label());
        $this->assertFalse($rows['spf']['public']);
    }
}
