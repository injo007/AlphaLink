<?php

namespace Tests\Feature;

use App\Models\DomainProvider;
use App\Models\SendingDomain;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Infrastructure\AlphaLinkAssignmentDnsRecordWriter;
use App\Services\Infrastructure\AlphaLinkBulkInstallDomainDnsRecordWriter;
use App\Services\Infrastructure\AlphaLinkDomainProviderConnectionTester;
use App\Services\Infrastructure\AlphaLinkDomainProviderImport;
use App\Services\Infrastructure\AlphaLinkDomainProviderRefresh;
use App\Services\Infrastructure\AlphaLinkDomainRecordsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DynadotDnsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dynadot_connection_import_and_refresh_work_with_api_key_only(): void
    {
        Http::fake(function ($request) {
            if (($request['command'] ?? null) === 'list_domain') {
                return Http::response([
                    'ListDomainInfoResponse' => [
                        'ResponseCode' => 0,
                        'Status' => 'success',
                        'MainDomains' => [[
                            'Name' => 'dynadot-example.com',
                            'Expiration' => '1798761600000',
                            'Privacy' => 'full',
                            'RenewOption' => 'auto renew',
                            'Disabled' => 'no',
                            'Hold' => 'no',
                        ]],
                    ],
                ], 200);
            }
            if (($request['command'] ?? null) === 'domain_info') {
                return Http::response([
                    'DomainInfoResponse' => [
                        'ResponseCode' => 0,
                        'Status' => 'success',
                        'DomainInfo' => [
                            'Name' => 'dynadot-example.com',
                            'Expiration' => '1830297600000',
                            'Privacy' => 'partial',
                            'RenewOption' => 'auto renew',
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        [$owner, $workspace, $provider] = $this->workspaceWithDynadotProvider();

        $message = app(AlphaLinkDomainProviderConnectionTester::class)->test($provider, '127.0.0.1');
        $this->assertStringContainsString('Connected to Dynadot', $message);

        $added = app(AlphaLinkDomainProviderImport::class)->import($workspace, $owner, $provider, '127.0.0.1');
        $this->assertSame(1, $added);

        $domain = SendingDomain::query()->where('workspace_id', $workspace->getKey())->where('name', 'dynadot-example.com')->firstOrFail();
        $this->assertTrue($domain->have_who_is);
        $this->assertTrue($domain->have_renew);

        $this->assertTrue(app(AlphaLinkDomainProviderRefresh::class)->refresh($workspace, $owner, $domain, '127.0.0.1'));
        $this->assertSame('2028-01-01', $domain->fresh()->expire_at?->toDateString());
    }

    public function test_dynadot_records_manager_loads_hosts_and_updates_nameservers(): void
    {
        Http::fake(function ($request) {
            return match ($request['command'] ?? null) {
                'get_dns' => Http::response([
                    'GetDnsResponse' => [
                        'ResponseCode' => 0,
                        'Status' => 'success',
                        'GetDns' => [
                            'NameServerSettings' => [
                                'TTL' => '300',
                                'MainDomains' => [['RecordType' => 'A', 'Value' => '192.0.2.10']],
                                'SubDomains' => [['Subhost' => 'www', 'RecordType' => 'CNAME', 'Value' => 'dynadot-example.com']],
                            ],
                        ],
                    ],
                ], 200),
                'domain_info' => Http::response([
                    'DomainInfoResponse' => [
                        'ResponseCode' => 0,
                        'Status' => 'success',
                        'DomainInfo' => [
                            'NameServerSettings' => [
                                'NameServers' => [
                                    ['ServerName' => 'ns1.dynadot.com'],
                                    ['ServerName' => 'ns2.dynadot.com'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
                'set_ns' => Http::response([
                    'SetNsResponse' => ['ResponseCode' => 0, 'Status' => 'success'],
                ], 200),
                default => Http::response([], 404),
            };
        });

        [, $workspace, $provider] = $this->workspaceWithDynadotProvider();
        $domain = $this->sendingDomain($workspace, $provider, 'dynadot-example.com');

        $manager = app(AlphaLinkDomainRecordsManager::class);
        $loaded = $manager->load($domain);

        $this->assertTrue($loaded['hosts']['status']);
        $this->assertCount(2, $loaded['hosts']['data']);
        $this->assertTrue($loaded['nameservers']['status']);
        $this->assertSame([['nameserver' => 'ns1.dynadot.com'], ['nameserver' => 'ns2.dynadot.com']], $loaded['nameservers']['data']);

        $this->assertTrue($manager->update($domain, 'nameservers', [
            ['nameserver' => 'ns1.example.net'],
            ['nameserver' => 'ns2.example.net'],
        ]));
        Http::assertSent(fn ($request) => ($request['command'] ?? null) === 'set_ns'
            && ($request['ns0'] ?? null) === 'ns1.example.net'
            && ($request['ns1'] ?? null) === 'ns2.example.net');
    }

    public function test_dynadot_install_and_assignment_dns_preserve_unrelated_records(): void
    {
        $setDnsPayloads = [];
        Http::fake(function ($request) use (&$setDnsPayloads) {
            return match ($request['command'] ?? null) {
                'domain_info' => Http::response([
                    'DomainInfoResponse' => ['ResponseCode' => 0, 'Status' => 'success', 'DomainInfo' => ['Name' => 'dynadot-example.com']],
                ], 200),
                'get_dns' => Http::response([
                    'GetDnsResponse' => [
                        'ResponseCode' => 0,
                        'Status' => 'success',
                        'GetDns' => [
                            'NameServerSettings' => [
                                'TTL' => '300',
                                'MainDomains' => [
                                    ['Type' => 'A', 'Value' => '198.51.100.1'],
                                    ['Type' => 'TXT', 'Value' => 'google-site-verification=keep-me'],
                                ],
                                'SubDomains' => [
                                    ['Subdomain' => 'ragnar', 'Type' => 'CNAME', 'Value' => 'dynadot-example.com'],
                                    ['Subdomain' => 'ragnar', 'Type' => 'TXT', 'Value' => 'v=spf1 include:old.example -all'],
                                    ['Subdomain' => 'ragnar', 'Type' => 'TXT', 'Value' => 'custom-keep=yes'],
                                ],
                            ],
                        ],
                    ],
                ], 200),
                'set_dns2' => (function () use ($request, &$setDnsPayloads) {
                    $setDnsPayloads[] = $request->data();

                    return Http::response([
                        'SetDnsResponse' => ['ResponseCode' => 0, 'Status' => 'success'],
                    ], 200);
                })(),
                default => Http::response([], 404),
            };
        });

        [, $workspace, $provider] = $this->workspaceWithDynadotProvider();
        $domain = $this->sendingDomain($workspace, $provider, 'dynadot-example.com');

        $bulkWriter = app(AlphaLinkBulkInstallDomainDnsRecordWriter::class);
        $this->assertTrue($bulkWriter->isDomainAvailable($domain));
        $this->assertTrue($bulkWriter->setHosts($domain, [
            ['host' => '@', 'address' => '152.42.131.198', 'type' => 'A', 'ttl' => '60'],
            ['host' => 'ragnar', 'address' => '152.42.131.198', 'type' => 'A', 'ttl' => '60'],
        ]));

        $assignmentWriter = app(AlphaLinkAssignmentDnsRecordWriter::class);
        $this->assertTrue($assignmentWriter->isAssignmentDomainAvailable($domain));
        $this->assertTrue($assignmentWriter->setAssignmentHosts($domain, [
            ['host' => 'ragnar', 'address' => '152.42.131.198', 'type' => 'A', 'ttl' => '60'],
            ['host' => 'ragnar', 'address' => 'v=spf1 ip4:152.42.131.198 -all', 'type' => 'TXT', 'ttl' => '60'],
        ]));

        $this->assertCount(2, $setDnsPayloads);
        $merged = $setDnsPayloads[1];
        $this->assertSame('a', $merged['main_record_type0']);
        $this->assertSame('198.51.100.1', $merged['main_record0']);
        $this->assertSame('txt', $merged['main_record_type1']);
        $this->assertSame('google-site-verification=keep-me', $merged['main_record1']);
        $this->assertContains('custom-keep=yes', array_values($merged));
        $this->assertContains('v=spf1 ip4:152.42.131.198 -all', array_values($merged));
        $this->assertNotContains('v=spf1 include:old.example -all', array_values($merged));
    }

    /** @return array{User, Workspace, DomainProvider} */
    private function workspaceWithDynadotProvider(): array
    {
        $owner = User::factory()->create();
        $workspace = Workspace::query()->create([
            'name' => 'Dynadot workspace',
            'slug' => 'dynadot-workspace-'.bin2hex(random_bytes(4)),
            'created_by' => $owner->getKey(),
        ]);
        $provider = DomainProvider::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'Dynadot Registry',
            'type' => 'dynadot',
            'api_key' => 'synthetic-dynadot-key',
            'is_active' => true,
        ]);

        return [$owner, $workspace, $provider];
    }

    private function sendingDomain(Workspace $workspace, DomainProvider $provider, string $name): SendingDomain
    {
        return SendingDomain::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => $name,
            'state' => 'verified',
            'verification_token' => bin2hex(random_bytes(24)),
            'created_by' => $workspace->created_by,
            'domains_provider_id' => $provider->getKey(),
            'provider_domain_id' => $name,
            'status' => 'new',
            'is_our' => true,
            'is_active' => true,
        ]);
    }
}
