<?php

namespace Tests\Feature;

use App\Models\DomainProvider;
use App\Models\SendingDomain;
use App\Services\Infrastructure\AlphaLinkRegistrarChangeDomainDnsRecordWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AlphaLinkAssignmentDnsWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_subdomain_assignment_records_are_written_in_its_parent_zone_without_deletes(): void
    {
        $zoneId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $provider = DomainProvider::query()->create([
            'name' => 'Cloudflare', 'type' => 'cloudflare', 'api_key' => 'test-api-token-12345678901234567890', 'is_active' => true,
        ]);
        $domain = new SendingDomain([
            'name' => 'mail.example.com', 'domains_provider_id' => $provider->getKey(), 'provider_domain_id' => $zoneId,
        ]);
        $current = [['type' => 'TXT', 'name' => 'example.com', 'content' => 'site-verification=preserve']];
        $writes = [];
        Http::fake(function ($request) use (&$current, &$writes, $zoneId) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response(['success' => true, 'result' => [['id' => $zoneId, 'name' => 'example.com']], 'result_info' => ['total_pages' => 1]]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['success' => true, 'result' => $current, 'result_info' => ['total_pages' => 1]]);
            }
            $writes[] = $request->data();
            foreach ($request->data()['posts'] ?? [] as $record) {
                $current[] = $record;
            }

            return Http::response(['success' => true, 'result' => []]);
        });

        $writer = app(AlphaLinkRegistrarChangeDomainDnsRecordWriter::class);
        $this->assertTrue($writer->isAssignmentDomainAvailable($domain));
        $this->assertTrue($writer->setAssignmentHosts($domain, [
            ['host' => '@', 'address' => '8.8.8.8', 'type' => 'A', 'ttl' => '60'],
            ['host' => 's1._domainkey', 'address' => 'v=DKIM1; p=ONE', 'type' => 'TXT', 'ttl' => '60'],
            ['host' => '_dmarc', 'address' => 'v=DMARC1; p=none', 'type' => 'TXT', 'ttl' => '60'],
        ]));
        $this->assertCount(1, $writes);
        $this->assertArrayNotHasKey('deletes', $writes[0]);
        $this->assertSame(['mail.example.com', 's1._domainkey.mail.example.com', '_dmarc.mail.example.com'], array_column($writes[0]['posts'], 'name'));
        $this->assertSame('site-verification=preserve', $current[0]['content']);
    }

    public function test_godaddy_assignment_records_are_written_non_destructively_per_rrset(): void
    {
        $provider = DomainProvider::query()->create([
            'name' => 'GoDaddy', 'type' => 'godaddy', 'api_key' => 'synthetic-key', 'api_secret' => 'synthetic-secret', 'is_active' => true,
        ]);
        $domain = new SendingDomain([
            'name' => 'brightwelldigest.com', 'domains_provider_id' => $provider->getKey(), 'is_our' => false,
        ]);
        $puts = [];
        Http::fake(function ($request) use (&$puts) {
            if ($request->method() === 'GET' && $request->url() === 'https://api.godaddy.com/v1/domains/brightwelldigest.com') {
                return Http::response(['domain' => 'brightwelldigest.com'], 200);
            }
            if ($request->method() === 'GET' && str_contains($request->url(), '/records/TXT/ragnar')) {
                return Http::response([
                    ['data' => 'v=spf1 include:old.example -all', 'ttl' => 600],
                    ['data' => 'google-site-verification=keep-me', 'ttl' => 3600],
                ], 200);
            }
            if ($request->method() === 'GET') {
                return Http::response([], 200);
            }
            $puts[$request->url()] = $request->data();

            return Http::response(null, 204);
        });

        $writer = app(AlphaLinkRegistrarChangeDomainDnsRecordWriter::class);
        $this->assertTrue($writer->isAssignmentDomainAvailable($domain));
        $this->assertTrue($writer->setAssignmentHosts($domain, [
            ['host' => 'ragnar', 'address' => '152.42.131.198', 'type' => 'A', 'ttl' => '60'],
            ['host' => 's1._domainkey.ragnar', 'address' => 'v=DKIM1; k=rsa; p=KEY', 'type' => 'TXT', 'ttl' => '60'],
            ['host' => '_dmarc.ragnar', 'address' => 'v=DMARC1; p=none', 'type' => 'TXT', 'ttl' => '60'],
            ['host' => 'ragnar', 'address' => 'v=spf1 ip4:152.42.131.198 -all', 'type' => 'TXT', 'ttl' => '60'],
        ]));

        $this->assertSame([['data' => '152.42.131.198', 'ttl' => 600]], $puts['https://api.godaddy.com/v1/domains/brightwelldigest.com/records/A/ragnar']);
        $this->assertSame([
            ['data' => 'google-site-verification=keep-me', 'ttl' => 3600],
            ['data' => 'v=spf1 ip4:152.42.131.198 -all', 'ttl' => 600],
        ], $puts['https://api.godaddy.com/v1/domains/brightwelldigest.com/records/TXT/ragnar']);
        $this->assertSame([['data' => 'v=DKIM1; k=rsa; p=KEY', 'ttl' => 600]], $puts['https://api.godaddy.com/v1/domains/brightwelldigest.com/records/TXT/s1._domainkey.ragnar']);
        $this->assertSame([['data' => 'v=DMARC1; p=none', 'ttl' => 600]], $puts['https://api.godaddy.com/v1/domains/brightwelldigest.com/records/TXT/_dmarc.ragnar']);
    }
}
