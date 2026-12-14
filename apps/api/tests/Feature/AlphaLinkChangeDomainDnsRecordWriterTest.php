<?php

namespace Tests\Feature;

use App\Models\DomainProvider;
use App\Models\SendingDomain;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Infrastructure\AlphaLinkBulkInstallDomainDnsRecordWriter;
use App\Services\Infrastructure\AlphaLinkRegistrarChangeDomainDnsRecordWriter;
use App\Services\Infrastructure\CloudflareDnsApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AlphaLinkChangeDomainDnsRecordWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_install_dns_boundary_resolves_to_the_same_source_mapped_registrar_adapter(): void
    {
        self::assertInstanceOf(
            AlphaLinkRegistrarChangeDomainDnsRecordWriter::class,
            app(AlphaLinkBulkInstallDomainDnsRecordWriter::class),
        );
    }

    public function test_namecheap_replaces_hosts_using_reference_sld_tld_record_parameters(): void
    {
        Http::fake(['https://api.namecheap.com/xml.response' => Http::response(
            '<ApiResponse Status="OK"><CommandResponse><DomainDNSSetHostsResult IsSuccess="true" /></CommandResponse></ApiResponse>',
            200,
        )]);
        [$domain] = $this->ownedDomain('namecheap', ['username' => 'fixture-user', 'api_key' => 'synthetic-key']);

        $result = app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => 'relay', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ], [
            'host' => '@', 'address' => 'v=spf1 ip4:203.0.113.12 -all', 'type' => 'TXT', 'ttl' => '60',
        ]]);

        self::assertTrue($result);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.namecheap.com/xml.response'
            && $request['Command'] === 'namecheap.domains.dns.setHosts'
            && $request['SLD'] === 'example'
            && $request['TLD'] === 'co.uk'
            && $request['HostName0'] === 'relay'
            && $request['RecordType0'] === 'A'
            && $request['TTL0'] === '60'
            && $request['HostName1'] === '@');
    }

    public function test_godaddy_replaces_only_requested_rrsets_and_preserves_unrelated_txt(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = [$request->method(), $request->url(), $request->data()];

            if ($request->method() === 'GET') {
                return Http::response([
                    ['data' => 'v=spf1 include:old.example -all', 'ttl' => 600],
                    ['data' => 'google-site-verification=keep-me', 'ttl' => 3600],
                ], 200);
            }

            return Http::response(null, 204);
        });
        [$domain] = $this->ownedDomain('godaddy', ['api_key' => 'synthetic-key', 'api_secret' => 'synthetic-secret']);

        $result = app(AlphaLinkRegistrarChangeDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => 'v=spf1 ip4:203.0.113.12 -all', 'type' => 'TXT', 'ttl' => '300',
        ], [
            'host' => '@', 'address' => 'mx.example.com', 'type' => 'MX', 'ttl' => '60',
        ]]);

        self::assertTrue($result);
        self::assertCount(1, $requests);
        self::assertSame('PUT', $requests[0][0]);
        self::assertSame('https://api.godaddy.com/v1/domains/example.co.uk/records', $requests[0][1]);
        self::assertSame([
            ['type' => 'TXT', 'name' => '@', 'data' => 'v=spf1 ip4:203.0.113.12 -all', 'ttl' => 600],
            ['type' => 'MX', 'name' => '@', 'data' => 'mx.example.com', 'ttl' => 600, 'priority' => 10],
        ], $requests[0][2]);
    }

    public function test_cloudflare_install_dns_replaces_only_managed_records_and_preserves_unrelated_records(): void
    {
        $zoneId = str_repeat('a', 32);
        $dnsRecords = [[
            'id' => str_repeat('d', 32), 'type' => 'A', 'name' => 'unrelated.example.co.uk',
            'content' => '198.51.100.4', 'ttl' => 300, 'proxied' => false,
        ], [
            'id' => str_repeat('e', 32), 'type' => 'TXT', 'name' => 'spf.example.co.uk',
            'content' => '"v=spf1 include:old.example -all"', 'ttl' => 300,
        ], [
            'id' => str_repeat('f', 32), 'type' => 'TXT', 'name' => 'spf.example.co.uk',
            'content' => '"google-site-verification=keep-me"', 'ttl' => 3600,
        ]];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['patches'] ?? [] as $record) {
                    foreach ($dnsRecords as $index => $current) {
                        if (($current['id'] ?? null) === ($record['id'] ?? null)) {
                            $dnsRecords[$index] = [...$current, ...$record];
                        }
                    }
                }
                foreach ($request->data()['deletes'] ?? [] as $record) {
                    $dnsRecords = array_values(array_filter($dnsRecords, static fn (array $current): bool => ($current['id'] ?? null) !== ($record['id'] ?? null)));
                }
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    $dnsRecords[] = [
                        ...$record,
                        'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT),
                    ];
                }

                return Http::response([
                    'success' => true,
                    'result' => ['posts' => $request->data()['posts'] ?? [], 'patches' => [], 'puts' => [], 'deletes' => []],
                ]);
            }

            return Http::response([
                'success' => true,
                'result' => $dnsRecords,
                'result_info' => ['total_pages' => 1],
            ]);
        });
        [$domain, $provider] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();

        $result = app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '300',
        ], [
            'host' => '@', 'address' => '2001:41d0:601:2000::e65', 'type' => 'AAAA', 'ttl' => '300',
        ], [
            'host' => 'spf', 'address' => 'v=spf1 ip4:203.0.113.12 -all', 'type' => 'TXT', 'ttl' => '300',
        ]]);

        self::assertTrue($result);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.$zoneId.'/dns_records?page=1&per_page=100'
            && $request->hasHeader('Authorization', 'Bearer synthetic-cloudflare-token'));
        $batchPayloads = Http::recorded(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.$zoneId.'/dns_records/batch')
            ->map(static fn ($pair) => $pair[0]->data())
            ->values()
            ->all();
        self::assertCount(2, $batchPayloads);
        self::assertSame([
            'deletes' => [
                ['id' => str_repeat('e', 32)],
            ],
        ], $batchPayloads[0]);
        self::assertSame([
            'posts' => [
                ['type' => 'A', 'name' => 'example.co.uk', 'content' => '203.0.113.12', 'ttl' => 300, 'proxied' => false],
                ['type' => 'AAAA', 'name' => 'example.co.uk', 'content' => '2001:41d0:601:2000::e65', 'ttl' => 300, 'proxied' => false],
                ['type' => 'TXT', 'name' => 'spf.example.co.uk', 'content' => '"v=spf1 ip4:203.0.113.12 -all"', 'ttl' => 300],
            ],
        ], $batchPayloads[1]);
        self::assertSame([
            [
                'id' => str_repeat('d', 32), 'type' => 'A', 'name' => 'unrelated.example.co.uk',
                'content' => '198.51.100.4', 'ttl' => 300, 'proxied' => false,
            ],
            [
                'id' => str_repeat('f', 32), 'type' => 'TXT', 'name' => 'spf.example.co.uk',
                'content' => '"google-site-verification=keep-me"', 'ttl' => 3600,
            ],
        ], array_values(array_filter(
            $dnsRecords,
            static fn (array $record): bool => in_array($record['id'], [str_repeat('d', 32), str_repeat('f', 32)], true)
        )));
        self::assertCount(2, Http::recorded(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), '/dns_records')));
        self::assertSame($provider->getKey(), $domain->fresh()->domains_provider_id);
    }

    public function test_cloudflare_quotes_and_chunks_long_txt_values_at_rfc1035_boundaries(): void
    {
        $zoneId = str_repeat('a', 32);
        $dnsRecords = [];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    $dnsRecords[] = [...$record, 'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT)];
                }

                return Http::response(['success' => true, 'result' => ['posts' => $request->data()['posts'] ?? []]]);
            }

            return Http::response(['success' => true, 'result' => $dnsRecords, 'result_info' => ['total_pages' => 1]]);
        });
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();
        $longDkim = 'v=DKIM1; p='.str_repeat('A', 270);

        self::assertTrue(app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => 'selector._domainkey', 'address' => $longDkim, 'type' => 'TXT', 'ttl' => '300',
        ]]));

        $expectedContent = '"'.substr($longDkim, 0, 255).'" "'.substr($longDkim, 255).'"';
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/dns_records/batch')
            && $request->data()['posts'][0]['content'] === $expectedContent);
    }

    public function test_cloudflare_splits_a_prequoted_long_txt_value_into_valid_character_strings(): void
    {
        $zoneId = str_repeat('a', 32);
        $dnsRecords = [];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    $dnsRecords[] = [...$record, 'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT)];
                }

                return Http::response(['success' => true, 'result' => ['posts' => $request->data()['posts'] ?? []]]);
            }

            return Http::response(['success' => true, 'result' => $dnsRecords, 'result_info' => ['total_pages' => 1]]);
        });
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();
        $longDkim = 'v=DKIM1; p='.str_repeat('A', 270);

        self::assertTrue(app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => 'selector._domainkey', 'address' => '"'.$longDkim.'"', 'type' => 'TXT', 'ttl' => '300',
        ]]));

        $expectedContent = '"'.substr($longDkim, 0, 255).'" "'.substr($longDkim, 255).'"';
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/dns_records/batch')
            && ($request->data()['posts'][0]['content'] ?? null) === $expectedContent);
    }

    public function test_domain_availability_rejects_a_cloudflare_provider_without_an_exact_zone(): void
    {
        Http::fake(['https://api.cloudflare.com/client/v4/zones*' => Http::response([
            'success' => true,
            'result' => [['id' => str_repeat('b', 32), 'name' => 'different.example.co.uk']],
            'result_info' => ['total_pages' => 1],
        ])]);
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);

        self::assertFalse(app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->isDomainAvailable($domain));
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api.cloudflare.com/client/v4/zones?')
            && $request->hasHeader('Authorization', 'Bearer synthetic-cloudflare-token'));
    }

    public function test_domain_availability_checks_namecheap_domain_ownership(): void
    {
        Http::fake(['https://api.namecheap.com/xml.response' => Http::response(
            '<ApiResponse Status="OK"><CommandResponse><DomainGetInfoResult ID="123"><DomainName>example.co.uk</DomainName></DomainGetInfoResult></CommandResponse></ApiResponse>',
            200,
        )]);
        [$domain] = $this->ownedDomain('namecheap', ['username' => 'fixture-user', 'api_key' => 'synthetic-key']);

        self::assertTrue(app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->isDomainAvailable($domain));
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://api.namecheap.com/xml.response'
            && $request['Command'] === 'namecheap.domains.getInfo'
            && $request['SLD'] === 'example'
            && $request['TLD'] === 'co.uk');
    }

    public function test_domain_availability_checks_godaddy_registered_domain(): void
    {
        Http::fake(['https://api.godaddy.com/v1/domains/example.co.uk' => Http::response([], 200)]);
        [$domain] = $this->ownedDomain('godaddy', ['api_key' => 'synthetic-key', 'api_secret' => 'synthetic-secret']);

        self::assertTrue(app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->isDomainAvailable($domain));
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.godaddy.com/v1/domains/example.co.uk'
            && $request->hasHeader('Authorization', 'sso-key synthetic-key:synthetic-secret'));
    }

    public function test_cloudflare_successful_batch_must_be_visible_in_the_selected_zone(): void
    {
        $zoneId = str_repeat('a', 32);
        Http::fake(function ($request) use ($zoneId) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                return Http::response(['success' => true, 'result' => ['posts' => []]]);
            }

            return Http::response([
                'success' => true,
                'result' => [],
                'result_info' => ['total_pages' => 1],
            ]);
        });
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();

        $this->expectException(CloudflareDnsApiException::class);
        $this->expectExceptionMessage('Cloudflare accepted the DNS update but the selected zone does not contain the requested installer records.');

        app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ]]);
    }

    public function test_cloudflare_installer_changes_proxied_addresses_to_dns_only(): void
    {
        $zoneId = str_repeat('a', 32);
        $dnsRecords = [[
            'id' => str_repeat('d', 32), 'type' => 'A', 'name' => 'example.co.uk',
            'content' => '203.0.113.12', 'ttl' => 60, 'proxied' => true,
        ]];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['deletes'] ?? [] as $record) {
                    $dnsRecords = array_values(array_filter($dnsRecords, static fn (array $current): bool => ($current['id'] ?? null) !== ($record['id'] ?? null)));
                }
                foreach ($request->data()['patches'] ?? [] as $record) {
                    foreach ($dnsRecords as $index => $current) {
                        if (($current['id'] ?? null) === ($record['id'] ?? null)) {
                            $dnsRecords[$index] = [...$current, ...$record];
                        }
                    }
                }
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    $dnsRecords[] = [...$record, 'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT)];
                }

                return Http::response(['success' => true, 'result' => ['deletes' => $request->data()['deletes'] ?? [], 'posts' => $request->data()['posts'] ?? []]]);
            }

            return Http::response(['success' => true, 'result' => $dnsRecords, 'result_info' => ['total_pages' => 1]]);
        });
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();

        self::assertTrue(app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ]]));
        $batchPayloads = Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/dns_records/batch'))
            ->map(static fn ($pair) => $pair[0]->data())
            ->values()
            ->all();
        self::assertCount(2, $batchPayloads);
        self::assertSame(['deletes' => [['id' => str_repeat('d', 32)]]], $batchPayloads[0]);
        self::assertSame([
            'posts' => [[
                'type' => 'A', 'name' => 'example.co.uk',
                'content' => '203.0.113.12', 'ttl' => 60, 'proxied' => false,
            ]],
        ], $batchPayloads[1]);
    }

    public function test_cloudflare_install_rejects_a_saved_zone_that_belongs_to_another_domain(): void
    {
        $zoneId = str_repeat('a', 32);
        Http::fake(['https://api.cloudflare.com/client/v4/zones*' => Http::response([
            'success' => true,
            'result' => [['id' => $zoneId, 'name' => 'other.example.test']],
            'result_info' => ['total_pages' => 1],
        ])]);
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();

        $this->expectException(CloudflareDnsApiException::class);
        $this->expectExceptionMessage('The selected domain does not have exactly one matching Cloudflare zone.');

        app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ]]);
    }

    public function test_external_domains_use_their_provider_and_missing_provider_fails_closed(): void
    {
        Http::fake(['https://api.namecheap.com/xml.response' => Http::response(
            '<ApiResponse Status="OK"><CommandResponse><DomainDNSSetHostsResult IsSuccess="true" /></CommandResponse></ApiResponse>',
            200,
        )]);
        [$domain] = $this->ownedDomain('namecheap', ['username' => 'fixture-user', 'api_key' => 'synthetic-key']);
        $domain->forceFill(['is_our' => false])->save();
        $writer = app(AlphaLinkRegistrarChangeDomainDnsRecordWriter::class);

        self::assertTrue($writer->setHosts($domain, []));
        Http::assertSentCount(1);

        $domain->forceFill(['is_our' => true, 'domains_provider_id' => null])->save();
        self::assertFalse($writer->setHosts($domain, []));
        Http::assertSentCount(1);
    }

    public function test_godaddy_deduplicates_repeated_records_for_multi_ip_install(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = [$request->method(), $request->url(), $request->data()];

            return Http::response(null, 204);
        });
        [$domain] = $this->ownedDomain('godaddy', ['api_key' => 'synthetic-key', 'api_secret' => 'synthetic-secret']);

        $result = app(AlphaLinkRegistrarChangeDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ], [
            'host' => '@', 'address' => '2001:db8::12', 'type' => 'AAAA', 'ttl' => '60',
        ], [
            'host' => '@', 'address' => 'example.co.uk', 'type' => 'MX', 'ttl' => '60',
        ], [
            'host' => '@', 'address' => 'example.co.uk', 'type' => 'MX', 'ttl' => '60',
        ], [
            'host' => '_dmarc', 'address' => 'v=DMARC1; p=none', 'type' => 'TXT', 'ttl' => '60',
        ], [
            'host' => '_dmarc', 'address' => 'v=DMARC1; p=none', 'type' => 'TXT', 'ttl' => '60',
        ]]);

        self::assertTrue($result);
        self::assertCount(1, $requests);
        self::assertSame([
            ['type' => 'A', 'name' => '@', 'data' => '203.0.113.12', 'ttl' => 600],
            ['type' => 'AAAA', 'name' => '@', 'data' => '2001:db8::12', 'ttl' => 600],
            ['type' => 'MX', 'name' => '@', 'data' => 'example.co.uk', 'ttl' => 600, 'priority' => 10],
            ['type' => 'TXT', 'name' => '_dmarc', 'data' => 'v=DMARC1; p=none', 'ttl' => 600],
        ], $requests[0][2]);
    }

    public function test_cloudflare_deletes_conflicting_cname_and_matches_unquoted_txt_response(): void
    {
        $zoneId = str_repeat('a', 32);
        $cnameId = str_repeat('c', 32);
        $dnsRecords = [[
            'id' => $cnameId, 'type' => 'CNAME', 'name' => 'www.example.co.uk',
            'content' => 'example.co.uk', 'ttl' => 300,
        ]];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['deletes'] ?? [] as $record) {
                    $dnsRecords = array_values(array_filter($dnsRecords, static fn (array $current): bool => ($current['id'] ?? null) !== ($record['id'] ?? null)));
                }
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    if ($record['type'] === 'TXT') {
                        $record['content'] = trim((string) $record['content'], '"');
                    }
                    $dnsRecords[] = [...$record, 'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT)];
                }

                return Http::response(['success' => true, 'result' => ['deletes' => $request->data()['deletes'] ?? [], 'posts' => $request->data()['posts'] ?? []]]);
            }

            return Http::response(['success' => true, 'result' => $dnsRecords, 'result_info' => ['total_pages' => 1]]);
        });
        [$domain] = $this->ownedDomain('cloudflare', ['api_key' => 'synthetic-cloudflare-token']);
        $domain->forceFill(['provider_domain_id' => $zoneId])->save();

        $result = app(AlphaLinkBulkInstallDomainDnsRecordWriter::class)->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ], [
            'host' => 'www', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ], [
            'host' => '@', 'address' => 'v=spf1 ip4:203.0.113.12 -all', 'type' => 'TXT', 'ttl' => '60',
        ]]);

        self::assertTrue($result);
        $batchPayloads = Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/dns_records/batch'))
            ->map(static fn ($pair) => $pair[0]->data())
            ->values()
            ->all();
        self::assertSame(['deletes' => [['id' => $cnameId]]], $batchPayloads[0]);
    }

    public function test_registry_lookup_and_dns_write_fall_back_across_saved_authenticated_registries(): void
    {
        $zoneId = str_repeat('a', 32);
        $dnsRecords = [];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_starts_with($request->url(), 'https://api.godaddy.com/')) {
                return Http::response(['code' => 'NOT_FOUND'], 404);
            }
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    $dnsRecords[] = [...$record, 'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT)];
                }

                return Http::response(['success' => true, 'result' => ['posts' => $request->data()['posts'] ?? []]]);
            }

            return Http::response(['success' => true, 'result' => $dnsRecords, 'result_info' => ['total_pages' => 1]]);
        });

        [$domain] = $this->ownedDomain('godaddy', ['api_key' => 'synthetic-key', 'api_secret' => 'synthetic-secret']);
        DomainProvider::query()->create([
            'workspace_id' => $domain->workspace_id,
            'name' => 'Fallback Cloudflare',
            'type' => 'cloudflare',
            'is_active' => true,
            'api_key' => 'synthetic-cloudflare-token',
        ]);

        $writer = app(AlphaLinkBulkInstallDomainDnsRecordWriter::class);
        self::assertTrue($writer->isDomainAvailable($domain));
        self::assertTrue($writer->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ]]));
    }

    public function test_cloudflare_is_checked_before_linked_non_cloudflare_registry(): void
    {
        $zoneId = str_repeat('a', 32);
        $dnsRecords = [];
        Http::fake(function ($request) use ($zoneId, &$dnsRecords) {
            if (str_contains($request->url(), '/zones?')) {
                return Http::response([
                    'success' => true,
                    'result' => [['id' => $zoneId, 'name' => 'example.co.uk']],
                    'result_info' => ['total_pages' => 1],
                ]);
            }
            if (str_ends_with($request->url(), '/dns_records/batch')) {
                foreach ($request->data()['posts'] ?? [] as $index => $record) {
                    $dnsRecords[] = [...$record, 'id' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT)];
                }

                return Http::response(['success' => true, 'result' => ['posts' => $request->data()['posts'] ?? []]]);
            }
            if (str_contains($request->url(), 'api.cloudflare.com')) {
                return Http::response(['success' => true, 'result' => $dnsRecords, 'result_info' => ['total_pages' => 1]]);
            }

            return Http::response(['unexpected' => true], 500);
        });

        [$domain] = $this->ownedDomain('dynadot', ['api_key' => 'synthetic-dynadot-key']);
        DomainProvider::query()->create([
            'workspace_id' => $domain->workspace_id,
            'name' => 'Primary Cloudflare',
            'type' => 'cloudflare',
            'is_active' => true,
            'api_key' => 'synthetic-cloudflare-token',
        ]);

        $writer = app(AlphaLinkBulkInstallDomainDnsRecordWriter::class);
        self::assertTrue($writer->isDomainAvailable($domain));
        self::assertTrue($writer->setHosts($domain, [[
            'host' => '@', 'address' => '203.0.113.12', 'type' => 'A', 'ttl' => '60',
        ]]));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.dynadot.com'));
    }

    /** @param array<string, mixed> $credentials @return array{SendingDomain, DomainProvider} */
    private function ownedDomain(string $type, array $credentials): array
    {
        $owner = User::factory()->create();
        $workspace = Workspace::query()->create([
            'name' => 'Registrar workspace',
            'slug' => 'registrar-workspace-'.bin2hex(random_bytes(4)),
            'created_by' => $owner->getKey(),
        ]);
        $provider = DomainProvider::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'Synthetic '.$type,
            'type' => $type,
            'is_active' => true,
            ...$credentials,
        ]);
        $domain = SendingDomain::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'example.co.uk',
            'state' => 'verified',
            'verification_token' => bin2hex(random_bytes(24)),
            'created_by' => $owner->getKey(),
            'domains_provider_id' => $provider->getKey(),
            'status' => 'new',
            'is_our' => true,
            'is_active' => true,
        ]);

        return [$domain, $provider];
    }
}
