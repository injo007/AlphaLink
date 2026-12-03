<?php

namespace Tests\Feature;

use App\Jobs\ProcessCampaignSendRun;
use App\Models\Campaign;
use App\Models\CampaignRecipientSnapshot;
use App\Models\CampaignRevision;
use App\Models\CampaignSendRun;
use App\Models\ManagedServer;
use App\Models\ManagedServerIp;
use App\Models\ManagedServerMta;
use App\Models\PmtaVirtualMta;
use App\Models\SendingDomain;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceOffer;
use App\Models\WorkspaceSponsor;
use App\Services\Campaigns\CampaignAutoFailoverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CampaignAutoFailoverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessCampaignSendRun::class]);
    }

    public function test_auto_failover_service_detects_error_patterns(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'failover_error_patterns' => '421, rate limit, too many connections, temporarily deferred',
            'failover_threshold' => 3,
            'failover_purge_spool' => false,
            'disabled_domains' => [],
            'domain_error_counts' => [],
            'failover_events' => [],
        ]);

        $service = app(CampaignAutoFailoverService::class);

        $this->assertTrue($service->isEnabled($run));
        $this->assertTrue($service->matchesErrorPattern($run, '421 4.7.0 [TSS04] Message temporarily deferred'));
        $this->assertTrue($service->matchesErrorPattern($run, 'SMTP Error: 421 Rate limit exceeded'));
        $this->assertTrue($service->matchesErrorPattern($run, 'Connection rejected: too many connections'));
        $this->assertFalse($service->matchesErrorPattern($run, '550 5.1.1 User unknown'));
    }

    public function test_auto_failover_service_increments_and_triggers_circuit_breaker(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner, [
            'domain' => 'primary.com',
            'vmta_domains' => ['domain1.com', 'domain2.com'],
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'failover_error_patterns' => '421, rate limit',
            'failover_threshold' => 2,
            'failover_purge_spool' => false,
            'disabled_domains' => [],
            'domain_error_counts' => [],
            'failover_events' => [],
        ]);

        $service = app(CampaignAutoFailoverService::class);

        // First error: count = 1, below threshold 2
        $res1 = $service->recordAttemptError($run, 'domain1.com', '421 4.7.0 Rate limit exceeded');
        $this->assertFalse($res1['triggered']);
        $this->assertSame('incremented', $res1['action']);

        $run->refresh();
        $this->assertSame(1, $service->getDomainErrorCounts($run)['domain1.com']);
        $this->assertSame('running', $run->state);

        // Second error: reaches threshold 2 -> triggers failover!
        $res2 = $service->recordAttemptError($run, 'domain1.com', '421 4.7.0 Rate limit exceeded');
        $this->assertTrue($res2['triggered']);
        $this->assertSame('resumed_with_remaining', $res2['action']);

        $run->refresh();
        $this->assertContains('domain1.com', $service->getDisabledDomains($run));
        $events = $service->getFailoverEvents($run);
        $this->assertCount(1, $events);
        $this->assertSame('domain1.com', $events[0]['domain']);
        $this->assertSame('domain_removed', $events[0]['action']);
    }

    public function test_all_domains_disabled_pauses_send_run_safely(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner, [
            'domain' => 'onlydomain.com',
            'vmta_domains' => ['onlydomain.com'],
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'failover_error_patterns' => '421',
            'failover_threshold' => 1,
            'failover_purge_spool' => false,
            'disabled_domains' => [],
            'domain_error_counts' => [],
            'failover_events' => [],
        ]);

        $service = app(CampaignAutoFailoverService::class);
        $res = $service->recordAttemptError($run, 'onlydomain.com', '421 Service not available');

        $this->assertTrue($res['triggered']);
        $this->assertSame('ended_all_disabled', $res['action']);

        $run->refresh();
        $this->assertSame('ended', $run->state);
    }

    public function test_restore_domain_re_enables_domain_in_rotation(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner, [
            'domain' => 'domain1.com',
            'vmta_domains' => ['domain1.com'],
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'disabled_domains' => ['domain1.com'],
            'domain_error_counts' => ['domain1.com' => 5],
            'failover_events' => [],
        ], 'paused');

        $service = app(CampaignAutoFailoverService::class);
        $result = $service->restoreDomain($run, 'domain1.com');

        $this->assertTrue($result['restored']);
        $run->refresh();
        $this->assertNotContains('domain1.com', $service->getDisabledDomains($run));
        $this->assertArrayNotHasKey('domain1.com', $service->getDomainErrorCounts($run));
        $this->assertSame('running', $run->state);
    }

    public function test_telemetry_endpoint_returns_valid_circuit_breaker_data(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner, [
            'domain' => 'testfailover.com',
            'auto_failover_enabled' => true,
            'failover_threshold' => 10,
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'failover_threshold' => 10,
            'failover_error_patterns' => '421, rate limit',
            'failover_purge_spool' => true,
            'disabled_domains' => ['bad-domain.com'],
            'domain_error_counts' => ['bad-domain.com' => 10],
            'failover_events' => [
                [
                    'id' => (string) Str::uuid(),
                    'timestamp' => now()->toIso8601String(),
                    'domain' => 'bad-domain.com',
                    'action' => 'domain_removed',
                    'message' => 'Deferred threshold reached',
                    'purged_spool' => true,
                ],
            ],
        ]);
        $run->update(['accepted_count' => 10, 'rejected_count' => 2]);

        $response = $this->actingAs($owner)
            ->get(route('console.campaigns.telemetry', [$workspace->getKey(), $campaign->getKey()]))
            ->assertOk();

        $response->assertJson([
            'campaign_id' => $campaign->getKey(),
            'auto_failover_enabled' => true,
            'threshold' => 10,
            'disabled_domains' => ['bad-domain.com'],
            'send_run' => [
                'state' => 'running',
                'total' => 100,
                'accepted' => 10,
            ],
        ]);
    }

    public function test_restore_domain_endpoint_operates_cleanly(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'disabled_domains' => ['temp-deferred.com'],
            'domain_error_counts' => ['temp-deferred.com' => 5],
            'failover_events' => [],
        ], 'paused');

        $response = $this->actingAs($owner)
            ->postJson(route('console.campaigns.telemetry.restore-domain', [$workspace->getKey(), $campaign->getKey()]), [
                'domain' => 'temp-deferred.com',
            ])
            ->assertOk();

        $response->assertJson(['restored' => true]);

        $run->refresh();
        $this->assertNotContains('temp-deferred.com', (array) data_get($run->execution_options, 'disabled_domains'));
    }

    public function test_campaigns_index_renders_telemetry_toggle_button_and_drawer(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner);

        $response = $this->actingAs($owner)
            ->get(route('console.campaigns.index', $workspace->getKey()))
            ->assertOk();

        $response->assertSee('data-campaign-telemetry-toggle', false);
        $response->assertSee('id="campaign-telemetry-'.$campaign->getKey().'"', false);
        $response->assertSee('data-campaign-telemetry-panel', false);
    }

    public function test_failover_removes_vmta_and_placeholder_domain_without_pausing_and_reflects_in_edit_campaign(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $server = ManagedServer::query()->create([
            'workspace_id' => $workspace->getKey(),
            'created_by' => $owner->getKey(),
            'name' => 'Failover Server',
            'provider' => 'ovh',
            'ip_address' => '198.51.100.10',
            'ssh_port' => 22,
            'ssh_username' => 'root',
            'ssh_password' => 'fixture-password',
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::random(10)),
            'is_active' => true,
            'is_installed' => true,
            'status' => 'active',
        ]);
        $domain1 = SendingDomain::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'bad-vmta.example.test',
            'state' => 'verified',
            'verification_token' => 'fixture-bad-token',
            'created_by' => $owner->getKey(),
            'status' => 'free',
            'is_our' => false,
            'is_active' => true,
        ]);
        $domain2 = SendingDomain::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'good-vmta.example.test',
            'state' => 'verified',
            'verification_token' => 'fixture-good-token',
            'created_by' => $owner->getKey(),
            'status' => 'free',
            'is_our' => false,
            'is_active' => true,
        ]);
        $ip1 = ManagedServerIp::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'sending_domain_id' => $domain1->getKey(),
            'ip' => '198.51.100.11',
            'type' => 'ipv4',
            'dns' => 'bad-vmta.example.test',
            'is_active' => true,
        ]);
        $ip2 = ManagedServerIp::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'sending_domain_id' => $domain2->getKey(),
            'ip' => '198.51.100.12',
            'type' => 'ipv4',
            'dns' => 'good-vmta.example.test',
            'is_active' => true,
        ]);
        $vmta1 = PmtaVirtualMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip1->getKey(),
            'created_by' => $owner->getKey(),
            'ip' => $ip1->ip,
            'domain' => 'bad-vmta.example.test',
            'name' => 'v_bad',
            'duplicate_index' => 1,
            'route' => false,
            'is_active' => true,
        ]);
        $vmta2 = PmtaVirtualMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip2->getKey(),
            'created_by' => $owner->getKey(),
            'ip' => $ip2->ip,
            'domain' => 'good-vmta.example.test',
            'name' => 'v_good',
            'duplicate_index' => 1,
            'route' => false,
            'is_active' => true,
        ]);
        $mta1 = ManagedServerMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip1->getKey(),
            'ip' => $ip1->ip,
            'dns' => $ip1->dns,
            'ip_type' => 'ipv4',
            'mta_type' => 'vmta',
            'name' => 'v_bad',
            'pmta_virtual_mta_id' => $vmta1->getKey(),
            'is_active' => true,
            'user_id' => $owner->getKey(),
        ]);
        $mta2 = ManagedServerMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip2->getKey(),
            'ip' => $ip2->ip,
            'dns' => $ip2->dns,
            'ip_type' => 'ipv4',
            'mta_type' => 'vmta',
            'name' => 'v_good',
            'pmta_virtual_mta_id' => $vmta2->getKey(),
            'is_active' => true,
            'user_id' => $owner->getKey(),
        ]);

        $campaign = $this->campaignFor($workspace, $owner, [
            'route_option' => 'vmta',
            'ip_type' => 'ipv4',
            'server_ids' => [(string) $server->getKey()],
            'ip_ids' => [(string) $mta1->getKey(), (string) $mta2->getKey()],
            'domain' => 'bad-vmta.example.test',
            'placeholders' => [
                ['data' => ['bad-vmta.example.test', 'good-vmta.example.test'], 'rotate_every' => 1],
            ],
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'failover_error_patterns' => '421, rate limit',
            'failover_threshold' => 1,
            'failover_purge_spool' => false,
            'disabled_domains' => [],
            'domain_error_counts' => [],
            'failover_events' => [],
        ]);

        $service = app(CampaignAutoFailoverService::class);
        $result = $service->recordAttemptError($run, 'v_bad', '421 Rate limit exceeded', $server, 1, dispatchContinuation: false);

        $this->assertTrue($result['triggered']);
        $this->assertSame('resumed_with_remaining', $result['action']);
        Queue::assertNothingPushed();

        $run->refresh();
        $this->assertSame('running', $run->state);
        $this->assertContains('v_bad', $service->getDisabledDomains($run));
        $this->assertSame([(string) $mta1->getKey()], $run->execution_options['failover_removed_ip_ids']['v_bad'] ?? null);

        $effectiveSetup = $service->applyFailoverOverridesToSetup($run, $campaign->latestRevision->payload['send_setup']);
        $this->assertSame([(string) $mta2->getKey()], array_map('strval', $effectiveSetup['ip_ids']));
        $this->assertSame(['good-vmta.example.test'], $effectiveSetup['placeholders'][0]['data']);
        $this->assertSame('good-vmta.example.test', $effectiveSetup['domain']);

        $editResponse = $this->actingAs($owner)
            ->get(route('console.campaigns.edit', [$workspace->getKey(), $campaign->getKey()]))
            ->assertOk();

        $editHtml = $editResponse->getContent();
        $this->assertMatchesRegularExpression('/<option[^>]*value="'.preg_quote((string) $mta2->getKey(), '/').'"[^>]*selected/i', $editHtml);
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="'.preg_quote((string) $mta1->getKey(), '/').'"[^>]*selected/i', $editHtml);
        $this->assertDoesNotMatchRegularExpression('/<textarea[^>]*name="send_setup\[placeholder_inputs\]\[0\]\[data_text\]"[^>]*>[^<]*bad-vmta\.example\.test/i', $editHtml);
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="send_setup\[placeholder_inputs\]\[0\]\[data_text\]"[^>]*>[^<]*good-vmta\.example\.test/i', $editHtml);

        $service->restoreDomain($run, 'v_bad');
        $run->refresh();
        $restoredSetup = $service->applyFailoverOverridesToSetup($run, $campaign->latestRevision->payload['send_setup']);
        $this->assertSame([(string) $mta1->getKey(), (string) $mta2->getKey()], array_map('strval', $restoredSetup['ip_ids']));
        $this->assertSame(['bad-vmta.example.test', 'good-vmta.example.test'], $restoredSetup['placeholders'][0]['data']);
    }

    public function test_process_campaign_send_run_allows_lock_releases_without_max_attempts_exception(): void
    {
        $job = new ProcessCampaignSendRun('00000000-0000-0000-0000-000000000001');

        $this->assertGreaterThan(1, $job->tries);
        $this->assertSame(1, $job->maxExceptions);
    }

    public function test_bulk_restore_and_clear_log_endpoints_and_ui_hooks(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner, [
            'domain' => 'a.example.test',
            'vmta_domains' => ['a.example.test', 'b.example.test'],
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'disabled_domains' => ['a.example.test', 'b.example.test'],
            'domain_error_counts' => ['a.example.test' => 5, 'b.example.test' => 5],
            'failover_events' => [
                ['id' => (string) Str::uuid(), 'domain' => 'a.example.test', 'action' => 'domain_removed', 'message' => 'Removed a'],
                ['id' => (string) Str::uuid(), 'domain' => 'b.example.test', 'action' => 'domain_removed', 'message' => 'Removed b'],
            ],
        ], 'paused');

        $this->actingAs($owner)
            ->get(route('console.campaigns.index', $workspace->getKey()))
            ->assertOk()
            ->assertSee('data-restore-all-url', false)
            ->assertSee('data-clear-events-url', false)
            ->assertSee('data-telemetry-restore-all', false)
            ->assertSee('data-telemetry-clear-log', false);

        $this->actingAs($owner)
            ->postJson(route('console.campaigns.telemetry.restore-all', [$workspace->getKey(), $campaign->getKey()]))
            ->assertOk()
            ->assertJson(['restored_count' => 2]);

        $run->refresh();
        $this->assertSame([], (array) data_get($run->execution_options, 'disabled_domains'));
        $this->assertSame([], (array) data_get($run->execution_options, 'domain_error_counts'));
        $this->assertSame('running', $run->state);

        $this->actingAs($owner)
            ->postJson(route('console.campaigns.telemetry.clear-events', [$workspace->getKey(), $campaign->getKey()]))
            ->assertOk()
            ->assertJson(['cleared' => true]);

        $run->refresh();
        $this->assertSame([], (array) data_get($run->execution_options, 'failover_events'));
    }

    public function test_positional_placeholder_line_is_removed_when_vmta_shares_main_domain(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $server = ManagedServer::query()->create([
            'workspace_id' => $workspace->getKey(),
            'created_by' => $owner->getKey(),
            'name' => 'Shared Domain Server',
            'provider' => 'ovh',
            'ip_address' => '198.51.100.20',
            'ssh_port' => 22,
            'ssh_username' => 'root',
            'ssh_password' => 'fixture-password',
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::random(10)),
            'is_active' => true,
            'is_installed' => true,
            'status' => 'active',
        ]);
        $domain = SendingDomain::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'shared-main.example.test',
            'state' => 'verified',
            'verification_token' => 'fixture-shared-token',
            'created_by' => $owner->getKey(),
            'status' => 'free',
            'is_our' => false,
            'is_active' => true,
        ]);
        $ip = ManagedServerIp::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'sending_domain_id' => $domain->getKey(),
            'ip' => '198.51.100.21',
            'type' => 'ipv4',
            'dns' => 'shared-main.example.test',
            'is_active' => true,
        ]);
        $vmta1 = PmtaVirtualMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'created_by' => $owner->getKey(),
            'ip' => $ip->ip,
            'domain' => 'shared-main.example.test',
            'name' => 'v_1',
            'duplicate_index' => 1,
            'route' => false,
            'is_active' => true,
        ]);
        $vmta2 = PmtaVirtualMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'created_by' => $owner->getKey(),
            'ip' => $ip->ip,
            'domain' => 'shared-main.example.test',
            'name' => 'v_2',
            'duplicate_index' => 2,
            'route' => false,
            'is_active' => true,
        ]);
        $mta1 = ManagedServerMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'ip' => $ip->ip,
            'dns' => $ip->dns,
            'ip_type' => 'ipv4',
            'mta_type' => 'vmta',
            'name' => 'v_1',
            'pmta_virtual_mta_id' => $vmta1->getKey(),
            'is_active' => true,
            'user_id' => $owner->getKey(),
        ]);
        $mta2 = ManagedServerMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'ip' => $ip->ip,
            'dns' => $ip->dns,
            'ip_type' => 'ipv4',
            'mta_type' => 'vmta',
            'name' => 'v_2',
            'pmta_virtual_mta_id' => $vmta2->getKey(),
            'is_active' => true,
            'user_id' => $owner->getKey(),
        ]);

        $campaign = $this->campaignFor($workspace, $owner, [
            'route_option' => 'vmta',
            'ip_type' => 'ipv4',
            'server_ids' => [(string) $server->getKey()],
            'ip_ids' => [(string) $mta1->getKey(), (string) $mta2->getKey()],
            'placeholders' => [
                ['data' => ['line1-bad.example.test', 'line2-good.example.test'], 'rotate_every' => 1],
            ],
        ]);
        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'failover_error_patterns' => '550',
            'failover_threshold' => 1,
            'failover_purge_spool' => false,
            'disabled_domains' => [],
            'domain_error_counts' => [],
            'failover_events' => [],
        ]);

        $service = app(CampaignAutoFailoverService::class);
        $service->recordAttemptError($run, 'v_1', '550 5.7.1 rejected', $server, 1, dispatchContinuation: false);
        $run->refresh();

        $effectiveSetup = $service->applyFailoverOverridesToSetup($run, $campaign->latestRevision->payload['send_setup']);
        $this->assertSame([(string) $mta2->getKey()], array_map('strval', $effectiveSetup['ip_ids']));
        $this->assertSame(['line2-good.example.test'], $effectiveSetup['placeholders'][0]['data']);
    }

    public function test_telemetry_counts_pmta_bounces_and_ended_run_can_be_resumed_and_shows_route_tag(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $workspace = $this->workspaceFor($owner);
        $campaign = $this->campaignFor($workspace, $owner, [
            'route_option' => 'vmta',
            'domain' => 'only.example.test',
            'vmta_domains' => ['only.example.test'],
        ]);

        $run = $this->createSendRun($workspace, $campaign, $owner, [
            'auto_failover_enabled' => true,
            'disabled_domains' => ['only.example.test'],
            'pmta_bounced_count' => 7,
            'pmta_recent_bounces' => [
                ['rcpt' => 'a@gmail.com', 'vmta' => 'v_1', 'dsn_status' => '5.7.1', 'error' => '550', 'time' => '22:00:00'],
            ],
        ], 'ended');

        $this->actingAs($owner)
            ->get(route('console.campaigns.telemetry', [$workspace->getKey(), $campaign->getKey()]))
            ->assertOk()
            ->assertJsonPath('send_run.state', 'ended')
            ->assertJsonPath('send_run.rejected', 7);

        $this->actingAs($owner)
            ->get(route('console.campaigns.index', $workspace->getKey()))
            ->assertOk()
            ->assertSee('ENDED (NO DOMAINS)', false)
            ->assertSee('RESUME', false)
            ->assertSee('>VMTA<', false);

        $this->actingAs($owner)
            ->post(route('console.campaigns.send-resume', [$workspace->getKey(), $campaign->getKey(), $run->getKey()]))
            ->assertRedirect();

        $run->refresh();
        $this->assertSame('running', $run->state);
    }

    private function workspaceFor(User $user): Workspace
    {
        $workspace = Workspace::query()->create([
            'name' => 'Auto-Failover Test Workspace',
            'slug' => 'failover-'.Str::lower(Str::random(10)),
            'created_by' => $user->getKey(),
        ]);
        $workspace->users()->attach($user->getKey(), ['role' => 'owner']);

        return $workspace;
    }

    private function campaignFor(Workspace $workspace, User $user, array $extraSetup = []): Campaign
    {
        $campaign = Campaign::query()->create([
            'workspace_id' => $workspace->getKey(),
            'created_by' => $user->getKey(),
            'name' => 'Failover Test Campaign',
            'kind' => 'marketing',
            'status' => 'draft',
            'is_active' => true,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $revision = CampaignRevision::query()->create([
            'campaign_id' => $campaign->getKey(),
            'revision_number' => 1,
            'payload' => [
                'send_setup' => array_merge([
                    'route_option' => 'vmta',
                    'ip_type' => 'ipv4',
                    'server_ids' => [],
                    'ip_ids' => [],
                    'domain' => 'default.com',
                    'auto_failover_enabled' => false,
                ], $extraSetup),
            ],
            'content_sha256' => hash('sha256', 'dummy'),
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', 'dummy'),
            'created_by' => $user->getKey(),
            'created_at' => now(),
        ]);

        return $campaign;
    }

    private function createSendRun(Workspace $workspace, Campaign $campaign, User $owner, array $options, string $state = 'running'): CampaignSendRun
    {
        $revision = $campaign->latestRevision;

        $sponsor = WorkspaceSponsor::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => 'Sponsor '.Str::random(5),
            'affiliate_id' => (string) Str::uuid(),
            'url' => 'https://sponsor.test',
            'username' => 'fixture-user',
            'password' => 'fixture-password',
            'api_key' => 'fixture-api-key',
            'type' => 'everflow',
            'allowed_users' => [],
            'is_active' => true,
            'status' => 'active',
        ]);

        $offer = WorkspaceOffer::query()->create([
            'workspace_id' => $workspace->getKey(),
            'sponsor_id' => $sponsor->getKey(),
            'offer_id' => (string) Str::uuid(),
            'name' => 'Synthetic offer',
            'type' => 'CPA',
            'vertical' => 'general',
            'geo_target' => ['US'],
            'payout' => 1,
            'redirect' => 'https://example.test',
            'allowed_days' => WorkspaceOffer::ALLOWED_DAYS,
            'status' => 'live',
            'allowed_users' => [],
            'is_active' => true,
            'suppression_path' => 'synthetic.txt',
            'suppression_sha256' => str_repeat('a', 64),
            'suppression_format' => 'email',
            'suppression_updated_at' => now()->toDateString(),
        ]);

        $snapshot = CampaignRecipientSnapshot::query()->create([
            'workspace_id' => $workspace->getKey(),
            'campaign_id' => $campaign->getKey(),
            'revision_id' => $revision->getKey(),
            'offer_id' => $offer->getKey(),
            'suppression_sha256' => str_repeat('a', 64),
            'selection' => [],
            'recipient_count' => 100,
            'recipients_sha256' => str_repeat('b', 64),
            'created_at' => now(),
        ]);

        return CampaignSendRun::query()->create([
            'id' => (string) Str::uuid(),
            'workspace_id' => $workspace->getKey(),
            'campaign_id' => $campaign->getKey(),
            'revision_id' => $revision->getKey(),
            'recipient_snapshot_id' => $snapshot->getKey(),
            'requested_by' => $owner->getKey(),
            'send_type' => 'delay',
            'state' => $state,
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::random(10)),
            'execution_options' => $options,
            'recipient_count' => 100,
            'start_position' => 1,
            'next_position' => 1,
        ]);
    }
}
