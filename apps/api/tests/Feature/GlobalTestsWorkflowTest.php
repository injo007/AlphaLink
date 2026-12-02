<?php

namespace Tests\Feature;

use App\Models\ManagedServer;
use App\Models\ManagedServerIp;
use App\Models\ManagedServerMta;
use App\Models\PmtaSmtpConfig;
use App\Models\PmtaVirtualMta;
use App\Models\SendingDomain;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCloudShellAccount;
use App\Models\WorkspaceGlobalTestLog;
use App\Services\Campaigns\AlphaLinkGlobalTestReverseDnsResolver;
use App\Services\Campaigns\AlphaLinkGlobalTestRunner;
use App\Services\Campaigns\PmtaCampaignTestTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Tests\TestCase;

class GlobalTestsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $resolver = Mockery::mock(AlphaLinkGlobalTestReverseDnsResolver::class);
        $resolver->shouldReceive('resolve')->andReturnUsing(fn (string $ip, string $fallback): string => $fallback);
        $this->app->instance(AlphaLinkGlobalTestReverseDnsResolver::class, $resolver);
    }

    public function test_global_test_page_uses_reference_navigation_and_exposes_the_test_controls(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');

        $this->actingAs($owner)
            ->get(route('console.global-tests.index', $workspace->getKey()))
            ->assertOk()
            ->assertSee('GLOBAL TESTS')
            ->assertSee('campaign-create-page')
            ->assertSee('Select Header')
            ->assertSee('PLACEHOLDERS')
            ->assertSee('Messages:')
            ->assertSee('SEND TEST')
            ->assertSee($this->cleanWorkspaceUrl(route('console.global-tests.histories', $workspace->getKey())), false)
            ->assertSee('global-tests.js')
            ->assertSee('id="saved-email-manager"', false)
            ->assertSee('id="placeholder-content" hidden', false)
            ->assertSee('id="toggle-placeholders"', false)
            ->assertSee('id="clear-placeholders"', false)
            ->assertSee('id="global-server-search-dialog"', false)
            ->assertSee('id="global-pmta-panels"', false)
            ->assertSee('id="global-projected-messages"', false)
            ->assertSee('<option value="cloud_shell">CS (route not configured)</option>', false)
            ->assertSee('No authorized Cloud Shell account is linked to your user in this workspace.')
            ->assertSee('Manage Cloud Shell accounts')
            ->assertDontSee('limited to one recipient')
            ->assertSee('The selected PMTA server is not wired to a Cloud Shell route. Selecting an account does not provision a PMTA handoff, so AlphaLink does not submit this test.')
            ->assertSee('id="cloud-shell-lock-hint"', false);
    }

    public function test_selected_cloud_shell_account_and_pmta_server_have_no_dispatch_handoff(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $account = WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $owner->getKey(),
        ]);

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldNotReceive('run');
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);
        $nativeSender = Mockery::mock(AlphaLinkGlobalTestNativeSender::class);
        $nativeSender->shouldNotReceive('send');
        $this->app->instance(AlphaLinkGlobalTestNativeSender::class, $nativeSender);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), [
                'option' => 'cloud_shell',
                'servers' => [$server->getKey()],
                'ips' => [$account->getKey()],
                'email_test' => ['test@example.test'],
                'repeat' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('capability', 'handoff_unconfigured')
            ->assertJsonPath('message', 'The selected PMTA server is not wired to a Cloud Shell route. Selecting an account does not provision a PMTA handoff, so AlphaLink did not submit this test.');

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_cloud_shell_test_with_multiple_recipients_and_repeats_is_rejected_without_a_quantity_cap(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldNotReceive('run');
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);
        $nativeSender = Mockery::mock(AlphaLinkGlobalTestNativeSender::class);
        $nativeSender->shouldNotReceive('send');
        $this->app->instance(AlphaLinkGlobalTestNativeSender::class, $nativeSender);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), [
                'option' => 'cloud_shell',
                'email_test' => ['first@example.test', 'second@example.test'],
                'repeat' => 5,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('capability', 'handoff_unconfigured')
            ->assertJsonPath('message', 'The selected PMTA server is not wired to a Cloud Shell route. Selecting an account does not provision a PMTA handoff, so AlphaLink did not submit this test.');

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_catalog_returns_only_active_installed_server_ip_options_from_the_workspace(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $otherServer = $this->server($workspace, $owner, '203.0.113.50', ['is_installed' => false]);
        $otherDomain = $this->domain($workspace, $owner, 'offline.example.test');
        $this->ip($workspace, $otherServer, $otherDomain, '203.0.113.51', 'offline.example.test');

        $this->actingAs($owner)
            ->getJson(route('console.global-tests.catalog', [
                $workspace->getKey(),
                'servers' => [$server->getKey()],
                'option' => 'ip',
                'type' => 'ipv4',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'servers')
            ->assertJsonPath('servers.0.id', $server->getKey())
            ->assertJsonCount(1, 'ips')
            ->assertJsonPath('ips.0.id', $ip->getKey())
            ->assertJsonPath('ips.0.dns', 'mta.example.test');
    }

    public function test_cloud_shell_catalog_returns_only_the_current_users_authorized_accounts_without_credentials(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $otherWorkspace = $this->workspace($owner, 'owner');
        $otherUser = User::factory()->create(['access_role' => User::ACCESS_ROLE_OPERATOR]);
        $workspace->users()->attach($otherUser->getKey(), ['role' => 'operator']);

        $authorizedAccount = WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $owner->getKey(),
            'email' => 'authorized@example.test',
            'environment_state' => 'running',
            'managed_server_id' => $server = $this->server($workspace, $owner, '203.0.113.40')->getKey(),
        ]);
        WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $owner->getKey(),
            'email' => 'reauthorization@example.test',
            'authorization_status' => 'needs_reauth',
        ]);
        WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $otherUser->getKey(),
            'email' => 'another-user@example.test',
        ]);
        WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $otherWorkspace->getKey(),
            'user_id' => $owner->getKey(),
            'email' => 'another-workspace@example.test',
        ]);

        $this->actingAs($owner)
            ->getJson(route('console.global-tests.catalog', [
                $workspace->getKey(),
                'option' => 'cloud_shell',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'cloud_shell_accounts')
            ->assertJsonPath('cloud_shell_accounts.0.id', $authorizedAccount->getKey())
            ->assertJsonPath('cloud_shell_accounts.0.server_id', $server)
            ->assertJsonPath('cloud_shell_accounts.0.email', 'authorized@example.test')
            ->assertJsonPath('cloud_shell_accounts.0.authorization_status', 'authorized')
            ->assertJsonPath('cloud_shell_accounts.0.environment_state', 'running')
            ->assertJsonMissingPath('cloud_shell_accounts.0.access_token')
            ->assertJsonMissingPath('cloud_shell_accounts.0.refresh_token')
            ->assertDontSee('synthetic-access-token')
            ->assertDontSee('synthetic-refresh-token')
            ->assertDontSee('another-user@example.test')
            ->assertDontSee('another-workspace@example.test')
            ->assertDontSee('reauthorization@example.test');
    }

    public function test_cloud_shell_server_assignment_is_workspace_scoped_and_does_not_provision_a_route(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $otherWorkspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $foreignServer = $this->server($otherWorkspace, $owner, '203.0.113.50');
        $account = WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $owner->getKey(),
        ]);
        $assignment = route('console.global-tests.cloud-shell-accounts.server', [$workspace->getKey(), $account->getKey()]);

        $this->actingAs($owner)->get(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey()))
            ->assertOk()->assertSee('SAVE ASSOCIATION')->assertSee($server->name);
        $this->put($assignment, ['managed_server_id' => $foreignServer->getKey()])
            ->assertSessionHas('error');
        $this->assertNull($account->fresh()->managed_server_id);

        $this->put($assignment, ['managed_server_id' => $server->getKey()])
            ->assertSessionHas('status', 'PMTA server association saved. This does not configure a PMTA handoff or enable Cloud Shell delivery.');
        $this->assertSame($server->getKey(), $account->fresh()->managed_server_id);
        $this->getJson(route('console.global-tests.catalog', [$workspace->getKey(), 'option' => 'cloud_shell', 'servers' => [$server->getKey()]]))
            ->assertJsonPath('cloud_shell_accounts.0.server_id', $server->getKey());
        $this->getJson(route('console.global-tests.catalog', [$workspace->getKey(), 'option' => 'cloud_shell', 'servers' => [$foreignServer->getKey()]]))
            ->assertJsonCount(0, 'cloud_shell_accounts');
        $this->assertDatabaseCount('workspace_global_test_logs', 0);

        $this->put($assignment, ['managed_server_id' => ''])->assertSessionHas('status');
        $this->assertNull($account->fresh()->managed_server_id);
        $this->getJson(route('console.global-tests.catalog', [$workspace->getKey(), 'option' => 'cloud_shell']))
            ->assertJsonCount(0, 'cloud_shell_accounts');
        $this->assertDatabaseCount('workspace_cloud_shell_account_events', 2);
    }

    public function test_viewer_cannot_assign_a_cloud_shell_account_to_a_pmta_server(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $viewer = User::factory()->create(['access_role' => User::ACCESS_ROLE_VIEWER]);
        $workspace->users()->attach($viewer->getKey(), ['role' => 'viewer']);
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $account = WorkspaceCloudShellAccount::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $viewer->getKey(),
        ]);

        $this->actingAs($viewer)->put(route('console.global-tests.cloud-shell-accounts.server', [$workspace->getKey(), $account->getKey()]), [
            'managed_server_id' => $server->getKey(),
        ])->assertForbidden();
        $this->assertNull($account->fresh()->managed_server_id);
    }

    public function test_sender_output_is_saved_with_the_reference_payload_and_returned_without_page_reload(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $encodedHeader = base64_encode("MIME-version: 1.0\nTo: [to]\nFrom: info@[domain]");

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldReceive('isConfigured')->once()->andReturn(true);
        $runner->shouldReceive('run')
            ->once()
            ->with(Mockery::on(fn (array $configuration): bool => $configuration['workspaceId'] === $workspace->getKey()
                && $configuration['repeat'] === 3
                && $configuration['header'] === $encodedHeader
                && $configuration['servers'][0]['ips'][0]['idi'] === $ip->getKey()
                && $configuration['servers'][0]['ips'][0]['vmta'] === 'mta-203.0.113.41'
            ))
            ->andReturn(['configured' => true, 'output' => 'Accepted by local sender.', 'error' => '', 'exit_code' => 0]);
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), [
                'return_path' => '[rnd]@[domain]',
                'email_test' => ['test@example.test'],
                'header' => $encodedHeader,
                'body' => base64_encode('<p>[ip]</p>'),
                'option' => 'ip',
                'type' => 'ipv4',
                'servers' => [$server->getKey()],
                'ips' => [$ip->getKey()],
                'placeholders' => [['data' => ['alpha'], 'rotate_every' => 1]],
                'repeat' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data', 'Accepted by local sender.')
            ->assertJsonStructure(['log_id']);

        $log = WorkspaceGlobalTestLog::query()->sole();
        $this->assertSame($workspace->getKey(), $log->workspace_id);
        $this->assertSame($owner->getKey(), $log->actor_user_id);
        $this->assertSame(['test@example.test'], $log->data['email_tests']);
        $this->assertSame($encodedHeader, $log->data['header']);
        $this->assertSame('ip', $log->data['mta']);
        $this->assertSame('Accepted by local sender.', $log->output);
    }

    public function test_global_test_uses_the_native_pmta_transport_renders_the_selected_route_and_saves_output(): void
    {
        config(['infrastructure.pmta_port' => 2525]);
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $selectedDomain = $this->domain($workspace, $owner, 'selected.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $this->ip($workspace, $server, $selectedDomain, '203.0.113.42', 'selected.example.test');
        $capturedRawMessage = '';
        $capturedEnvelope = null;

        $transport = Mockery::mock(SmtpTransport::class);
        $transport->shouldReceive('start')->once();
        $transport->shouldReceive('send')->once()->withArgs(function ($message, $envelope) use (&$capturedRawMessage, &$capturedEnvelope): bool {
            $capturedRawMessage = $message->toString();
            $capturedEnvelope = $envelope;

            return true;
        });
        $transport->shouldReceive('stop')->once();
        $factory = Mockery::mock(PmtaCampaignTestTransport::class);
        $factory->shouldReceive('forAddress')->once()->with($server->ip_address, 2525)->andReturn($transport);
        $this->app->instance(PmtaCampaignTestTransport::class, $factory);

        $payload = $this->validRequest($server, $ip);
        $payload['domain'] = $selectedDomain->name;
        $payload['header'] = base64_encode("MIME-version: 1.0\nTo: [to]\nFrom: [rnd] <info@[domain]>\nSubject: [server] [ip]");
        $payload['body'] = base64_encode('<p>Route [ip] for [to]</p>');

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), $payload)
            ->assertOk()
            ->assertJsonPath('data', 'PMTA accepted 1 of 1 test message(s). Inbox delivery is unconfirmed.')
            ->assertJsonStructure(['log_id']);

        $this->assertStringContainsString('To: test@example.test', $capturedRawMessage);
        $this->assertStringContainsString('Subject: '.$server->name.$server->getKey().' 203.0.113.41', $capturedRawMessage);
        $this->assertStringContainsString('X-Virtual-Mta: mta-203.0.113.41', $capturedRawMessage);
        $this->assertStringContainsString('Route 203.0.113.41 for test@example.test', $capturedRawMessage);
        $this->assertMatchesRegularExpression('/\\A[a-zA-Z0-9]{18}@selected\\.example\\.test\\z/', $capturedEnvelope->getSender()->getAddress());
        $this->assertSame(1, WorkspaceGlobalTestLog::query()->count());
    }

    public function test_global_test_rejects_a_dispatch_over_the_run_message_limit_before_connecting(): void
    {
        config(['infrastructure.pmta_port' => 2525, 'global-tests.max_messages' => 1]);
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $factory = Mockery::mock(PmtaCampaignTestTransport::class);
        $factory->shouldNotReceive('forAddress');
        $this->app->instance(PmtaCampaignTestTransport::class, $factory);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), array_replace(
                $this->validRequest($server, $ip),
                ['repeat' => 2],
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('repeat');

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_viewer_cannot_send_global_test_messages(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->create([
            'access_role' => User::ACCESS_ROLE_VIEWER,
            'roles' => ['global_tests.manage'],
        ]);
        $workspace = $this->workspace($owner, 'owner');
        $workspace->users()->attach($viewer->getKey(), ['role' => 'viewer']);
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldNotReceive('run');
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        $this->actingAs($viewer)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), $this->validRequest($server, $ip))
            ->assertForbidden();

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_no_sender_output_does_not_create_a_history_row(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldReceive('isConfigured')->once()->andReturn(true);
        $runner->shouldReceive('run')->once()->andReturn([
            'configured' => true,
            'output' => '',
            'error' => 'PMTA did not return output.',
            'exit_code' => 1,
        ]);
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), $this->validRequest($server, $ip))
            ->assertStatus(400)
            ->assertJsonPath('data', 'Could Not Send PMTA did not return output.');

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_vmta_and_smtp_payloads_match_the_alpha_link_identifier_and_name_format(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $vmta = $this->mta($workspace, $server, $ip, $owner, 'vmta', 'vmta-user');
        $smtp = $this->mta($workspace, $server, $ip, $owner, 'smtp', 'smtp-user');

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldReceive('isConfigured')->twice()->andReturn(true);
        $runner->shouldReceive('run')->once()->with(Mockery::on(fn (array $configuration): bool => $configuration['servers'][0]['ips'][0]['idi'] === $ip->getKey()
            && $configuration['servers'][0]['ips'][0]['idd'] === 0
            && $configuration['servers'][0]['ips'][0]['vmta'] === 'vmta-203.0.113.41-'.$vmta->getKey().'-vmta-user'
        ))->andReturn(['configured' => true, 'output' => 'VMTA output.', 'error' => '', 'exit_code' => 0]);
        $runner->shouldReceive('run')->once()->with(Mockery::on(fn (array $configuration): bool => $configuration['servers'][0]['ips'][0]['idi'] === $ip->getKey()
            && $configuration['servers'][0]['ips'][0]['idd'] === 0
            && $configuration['servers'][0]['ips'][0]['vmta'] === 'smtp-203.0.113.41-'.$smtp->getKey()
        ))->andReturn(['configured' => true, 'output' => 'SMTP output.', 'error' => '', 'exit_code' => 0]);
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        foreach ([['vmta', $vmta], ['smtp', $smtp]] as [$route, $mta]) {
            $this->actingAs($owner)
                ->postJson(route('console.global-tests.test', $workspace->getKey()), array_replace(
                    $this->validRequest($server, $ip),
                    ['option' => $route, 'ips' => [(string) $mta->getKey()]],
                ))
                ->assertOk();
        }
    }

    public function test_global_test_accepts_pmta_smtp_catalog_ids_and_maps_them_to_the_native_route_name(): void
    {
        config(['infrastructure.pmta_port' => 2525]);
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $smtp = PmtaSmtpConfig::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'created_by' => $owner->getKey(),
            'ip' => $ip->ip,
            'dns' => $ip->dns,
            'username' => 'smtp-user',
            'password' => 'synthetic-password',
            'host' => 'smtp.example.test',
            'port' => 587,
            'google_script' => false,
            'is_active' => true,
        ]);

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldReceive('isConfigured')->once()->with(2525)->andReturn(true);
        $runner->shouldReceive('run')
            ->once()
            ->with(Mockery::on(fn (array $configuration): bool => $configuration['servers'][0]['ips'][0]['idi'] === $ip->getKey()
                && $configuration['servers'][0]['ips'][0]['vmta'] === 'smtp-203.0.113.41-'.$smtp->getKey()
            ))
            ->andReturn(['configured' => true, 'output' => 'SMTP route accepted.', 'error' => '', 'exit_code' => 0]);
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), array_replace(
                $this->validRequest($server, $ip),
                ['option' => 'smtp', 'ips' => ['pmta-smtp:'.$smtp->getKey()]],
            ))
            ->assertOk()
            ->assertJsonPath('data', 'SMTP route accepted.');
    }

    public function test_empty_placeholder_array_matches_reference_minimum_validation(): void
    {
        $owner = $this->owner();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), array_replace(
                $this->validRequest($server, $ip),
                ['placeholders' => []],
            ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('placeholders');

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_unconfigured_alpha_link_sender_fails_closed_without_creating_a_history_row(): void
    {
        config(['global-tests.sender_path' => null, 'infrastructure.pmta_port' => 0]);
        $owner = User::factory()->create();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $resolver = Mockery::mock(AlphaLinkGlobalTestReverseDnsResolver::class);
        $resolver->shouldNotReceive('resolve');
        $this->app->instance(AlphaLinkGlobalTestReverseDnsResolver::class, $resolver);

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), $this->validRequest($server, $ip))
            ->assertStatus(503)
            ->assertJsonPath('data', 'Could Not Send: this workspace has no valid PMTA SMTP listener port configured.');

        $this->assertDatabaseCount('workspace_global_test_logs', 0);
    }

    public function test_native_pmta_sender_runs_when_external_binary_is_absent_and_supports_domain_and_omitted_placeholders(): void
    {
        config(['global-tests.sender_path' => null, 'infrastructure.pmta_port' => 2525]);
        $owner = User::factory()->create();
        $workspace = $this->workspace($owner, 'owner');
        $server = $this->server($workspace, $owner, '203.0.113.40');
        $domain = $this->domain($workspace, $owner, 'mta.example.test');
        $customDomain = $this->domain($workspace, $owner, 'custom.example.test');
        $ip = $this->ip($workspace, $server, $domain, '203.0.113.41', 'mta.example.test');
        $this->ip($workspace, $server, $customDomain, '203.0.113.42', 'custom.example.test');

        $runner = Mockery::mock(AlphaLinkGlobalTestRunner::class);
        $runner->shouldReceive('isConfigured')->once()->with(2525)->andReturn(false);
        $this->app->instance(AlphaLinkGlobalTestRunner::class, $runner);

        $transport = Mockery::mock(SmtpTransport::class);
        $transport->shouldReceive('start')->once();
        $transport->shouldReceive('send')
            ->once()
            ->withArgs(function ($rawMessage, $envelope): bool {
                $rawText = $rawMessage->toString();

                return str_contains($rawText, 'X-virtual-MTA: mta-203.0.113.41')
                    && str_contains($rawText, 'from: test <info@custom.example.test>')
                    && $envelope->getSender()->getAddress() === 'bounce@custom.example.test'
                    && $envelope->getRecipients()[0]->getAddress() === 'test@example.test';
            });
        $transport->shouldReceive('stop')->once();

        $factory = Mockery::mock(PmtaCampaignTestTransport::class);
        $factory->shouldReceive('forServer')->once()->andReturn($transport);
        $this->app->instance(PmtaCampaignTestTransport::class, $factory);

        $payload = $this->validRequest($server, $ip);
        unset($payload['placeholders']);
        $payload['domain'] = 'custom.example.test';
        $payload['return_path'] = 'bounce@[domain]';
        $payload['header'] = base64_encode("MIME-version: 1.0\nTo: [to]\nfrom: test <info@[domain]>\nSubject: Hi [ip]");

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), $payload)
            ->assertOk()
            ->assertJsonStructure(['data', 'log_id']);

        $log = WorkspaceGlobalTestLog::query()->sole();
        $this->assertStringContainsString('ACCEPTED by PMTA:2525', (string) $log->output);
        $this->assertSame('custom.example.test', $log->data['domain'] ?? null);
    }

    public function test_operator_cannot_view_another_members_global_test_history(): void
    {
        $owner = User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
        $operator = User::factory()->create(['access_role' => User::ACCESS_ROLE_OPERATOR]);
        $workspace = $this->workspace($owner, 'owner');
        $workspace->users()->attach($operator->getKey(), ['role' => 'operator']);
        $log = $workspace->globalTestLogs()->create([
            'actor_user_id' => $owner->getKey(),
            'data' => ['email_tests' => ['private@example.test'], 'servers' => [], 'ips' => []],
            'output' => 'Private sender output.',
        ]);

        $this->actingAs($operator)
            ->get(route('console.global-tests.histories', $workspace->getKey()))
            ->assertOk()
            ->assertDontSee('private@example.test');
        $this->get(route('console.global-tests.history', [$workspace->getKey(), $log->getKey()]))
            ->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function validRequest(ManagedServer $server, ManagedServerIp $ip): array
    {
        return [
            'return_path' => '[rnd]@[domain]',
            'email_test' => ['test@example.test'],
            'header' => base64_encode("MIME-version: 1.0\nTo: [to]\nFrom: info@[domain]"),
            'body' => base64_encode(''),
            'option' => 'ip',
            'type' => 'ipv4',
            'servers' => [$server->getKey()],
            'ips' => [(string) $ip->getKey()],
            'placeholders' => [['data' => ['alpha'], 'rotate_every' => 1]],
            'repeat' => 1,
        ];
    }

    private function workspace(User $owner, string $role): Workspace
    {
        if ($owner->access_role !== $role) {
            $owner->forceFill(['access_role' => $role])->save();
        }

        $workspace = Workspace::query()->create([
            'name' => 'Global Test workspace',
            'slug' => 'global-test-'.Str::lower(Str::random(8)),
            'created_by' => $owner->getKey(),
        ]);
        $workspace->users()->attach($owner->getKey(), ['role' => $role]);

        return $workspace;
    }

    private function owner(): User
    {
        return User::factory()->create(['access_role' => User::ACCESS_ROLE_OWNER]);
    }

    /** @param array<string, mixed> $overrides */
    private function server(Workspace $workspace, User $owner, string $ipAddress, array $overrides = []): ManagedServer
    {
        return $workspace->managedServers()->create(array_replace([
            'name' => 'Synthetic sender server',
            'provider' => 'Fixture provider',
            'ip_address' => $ipAddress,
            'ssh_port' => 22,
            'ssh_username' => 'root',
            'state' => 'verified',
            'is_active' => true,
            'is_installed' => true,
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', $ipAddress),
            'created_by' => $owner->getKey(),
        ], $overrides));
    }

    private function domain(Workspace $workspace, User $owner, string $name): SendingDomain
    {
        return SendingDomain::query()->create([
            'workspace_id' => $workspace->getKey(),
            'name' => $name,
            'state' => 'verified',
            'verification_token' => Str::random(32),
            'created_by' => $owner->getKey(),
            'status' => 'free',
            'is_our' => false,
            'is_active' => true,
        ]);
    }

    private function ip(Workspace $workspace, ManagedServer $server, SendingDomain $domain, string $address, string $dns): ManagedServerIp
    {
        return ManagedServerIp::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'sending_domain_id' => $domain->getKey(),
            'ip' => $address,
            'type' => 'ipv4',
            'dns' => $dns,
            'is_active' => true,
        ]);
    }

    private function mta(Workspace $workspace, ManagedServer $server, ManagedServerIp $ip, User $owner, string $type, string $username): ManagedServerMta
    {
        $virtualMta = $type === 'vmta' ? PmtaVirtualMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'created_by' => $owner->getKey(),
            'ip' => $ip->ip,
            'domain' => $ip->dns,
            'name' => $username,
            'duplicate_index' => 1,
            'route' => false,
            'is_active' => true,
        ]) : null;

        return ManagedServerMta::query()->create([
            'workspace_id' => $workspace->getKey(),
            'managed_server_id' => $server->getKey(),
            'managed_server_ip_id' => $ip->getKey(),
            'ip' => $ip->ip,
            'dns' => $ip->dns,
            'ip_type' => 'ipv4',
            'mta_type' => $type,
            'username' => $username,
            'pmta_virtual_mta_id' => $virtualMta?->getKey(),
            'is_active' => true,
            'user_id' => $owner->getKey(),
        ]);
    }
}
