<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCloudShellAccount;
use App\Models\WorkspaceCloudShellAccountEvent;
use App\Services\CloudShell\CloudShellAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CloudShellAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_accounts_are_scoped_to_the_current_operator_and_oauth_defaults_off(): void
    {
        config(['cloud-shell.enabled' => false]);
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $operator = $this->user(User::ACCESS_ROLE_OPERATOR);
        $workspace = $this->workspace($owner, 'owner');
        $workspace->users()->attach($operator->getKey(), ['role' => 'operator']);
        $this->account($workspace, $operator, 'operator-subject', 'mine@example.test');
        $this->account($workspace, $owner, 'owner-subject', 'owners@example.test');

        $this->actingAs($operator)
            ->get(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey()))
            ->assertOk()
            ->assertSee('mine@example.test')
            ->assertDontSee('owners@example.test')
            ->assertSee('Account authorization unavailable.')
            ->assertSee('class="btn-command-primary disabled"', false)
            ->assertSee($this->cleanWorkspaceUrl(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey())), false)
            ->assertDontSee('synthetic-access-token')
            ->assertDontSee('synthetic-refresh-token');

        Http::assertNothingSent();
    }

    public function test_account_routes_require_global_tests_manage_permission_for_custom_roles(): void
    {
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $viewer = User::factory()->create([
            'access_role' => User::ACCESS_ROLE_VIEWER,
            'roles' => ['global_tests.view'],
        ]);
        $manager = User::factory()->create([
            'access_role' => User::ACCESS_ROLE_VIEWER,
            'roles' => ['global_tests.manage'],
        ]);
        $workspace = $this->workspace($owner, 'owner');
        $workspace->users()->attach($viewer->getKey(), ['role' => 'viewer']);
        $workspace->users()->attach($manager->getKey(), ['role' => 'viewer']);

        $this->actingAs($viewer)
            ->get(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey()))
            ->assertForbidden();
        $this->actingAs($manager)
            ->get(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey()))
            ->assertOk();
    }

    public function test_callback_requires_an_authenticated_session_and_mismatched_redirect_host_disables_oauth(): void
    {
        $this->get(route('google.cloudshell.callback', ['state' => 'invalid-state', 'code' => 'synthetic-code']))
            ->assertRedirect(route('login'));

        $this->enableOAuth();
        config(['cloud-shell.redirect_uri' => 'https://other.example.test/auth/google/cloudshell/callback']);
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');

        $this->actingAs($owner)
            ->get(route('console.global-tests.cloud-shell-accounts.connect', $workspace->getKey()))
            ->assertServerError();

        Http::assertNothingSent();
    }

    public function test_oauth_uses_state_pkce_and_cloud_platform_scope_then_encrypts_tokens(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $start = $this->actingAs($owner)
            ->get(route('console.global-tests.cloud-shell-accounts.connect', $workspace->getKey()))
            ->assertRedirect();
        parse_str((string) parse_url($start->headers->get('Location'), PHP_URL_QUERY), $parameters);

        $this->assertSame('/auth/google/cloudshell/callback', route('google.cloudshell.callback', [], false));
        $this->assertSame('https://app.example.test/auth/google/cloudshell/callback', $parameters['redirect_uri'] ?? null);
        $this->assertSame('code', $parameters['response_type'] ?? null);
        $this->assertSame('S256', $parameters['code_challenge_method'] ?? null);
        $this->assertSame('consent', $parameters['prompt'] ?? null);
        $this->assertContains('https://www.googleapis.com/auth/cloud-platform', explode(' ', (string) ($parameters['scope'] ?? '')));
        $this->assertSame(64, strlen((string) ($parameters['state'] ?? '')));
        $this->assertSame(43, strlen((string) ($parameters['code_challenge'] ?? '')));
        $flow = array_values((array) session('cloud_shell.oauth.pending'))[0];
        $verifier = Crypt::decryptString($flow['code_verifier']);
        $this->assertSame($parameters['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
        $this->assertNotSame($verifier, $flow['code_verifier']);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'synthetic-oauth-access',
                'refresh_token' => 'synthetic-oauth-refresh',
                'expires_in' => 3600,
                'scope' => 'openid email https://www.googleapis.com/auth/cloud-platform',
            ]),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'sub' => 'google-subject-1', 'email' => 'Operator@Example.test', 'email_verified' => true,
            ]),
        ]);

        $this->get(route('google.cloudshell.callback', ['state' => $parameters['state'], 'code' => 'synthetic-code']))->assertRedirect($this->cleanWorkspaceUrl(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey())));

        $account = WorkspaceCloudShellAccount::query()->sole();
        $this->assertSame($workspace->getKey(), $account->workspace_id);
        $this->assertSame($owner->getKey(), $account->user_id);
        $this->assertSame('google-subject-1', $account->google_subject);
        $this->assertSame('operator@example.test', $account->email);
        $this->assertSame('synthetic-oauth-access', $account->access_token);
        $this->assertSame('synthetic-oauth-refresh', $account->refresh_token);
        $this->assertNotSame('synthetic-oauth-access', $account->getRawOriginal('access_token'));
        $this->assertNotSame('synthetic-oauth-refresh', $account->getRawOriginal('refresh_token'));
        $this->assertArrayNotHasKey('access_token', $account->toArray());
        $this->assertArrayNotHasKey('refresh_token', $account->toArray());
        $this->assertSame('oauth_connected', WorkspaceCloudShellAccountEvent::query()->sole()->event);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'authorization_code'
            && isset($request['code_verifier']));
    }

    public function test_inspection_refreshes_expired_token_and_stores_only_environment_state(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $account = $this->account($workspace, $owner, 'google-subject-2', 'inspect@example.test', [
            'access_token' => 'synthetic-expired-access',
            'token_expires_at' => now()->subMinute(),
        ]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'synthetic-refreshed-access', 'expires_in' => 3600]),
            'https://cloudshell.googleapis.com/v1/users/me/environments/default' => Http::response([
                'state' => 'RUNNING',
                'sshHost' => 'must-not-be-persisted.example.test',
                'sshPort' => 6000,
                'sshUsername' => 'must-not-be-persisted',
                'publicKeys' => ['synthetic-public-key'],
            ]),
        ]);

        $this->actingAs($owner)
            ->post(route('console.global-tests.cloud-shell-accounts.inspect', [$workspace->getKey(), $account->getKey()]))
            ->assertRedirect($this->cleanWorkspaceUrl(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey())))
            ->assertSessionHas('status', 'Cloud Shell environment state updated: RUNNING.');

        $account->refresh();
        $this->assertSame('RUNNING', $account->environment_state);
        $this->assertNotNull($account->environment_observed_at);
        $this->assertSame('synthetic-refreshed-access', $account->access_token);
        $this->assertSame('synthetic-refresh-token', $account->refresh_token);
        $this->assertStringNotContainsString('must-not-be-persisted', json_encode($account->getAttributes()));
        $this->assertSame('RUNNING', WorkspaceCloudShellAccountEvent::query()->sole()->status);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://cloudshell.googleapis.com/v1/users/me/environments/default'
            && $request->hasHeader('Authorization', 'Bearer synthetic-refreshed-access'));
    }

    public function test_refresh_persists_a_provider_rotated_refresh_token(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $account = $this->account($workspace, $owner, 'google-subject-rotated', 'rotated@example.test', [
            'token_expires_at' => now()->subMinute(),
        ]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'synthetic-refreshed-access',
                'refresh_token' => 'synthetic-rotated-refresh-token',
                'expires_in' => 3600,
            ]),
        ]);

        $accessToken = app(CloudShellAccountService::class)->refreshIfNeeded($account);
        $account->refresh();

        $this->assertSame('synthetic-refreshed-access', $accessToken);
        $this->assertSame('synthetic-rotated-refresh-token', $account->refresh_token);
        $this->assertNotSame('synthetic-rotated-refresh-token', $account->getRawOriginal('refresh_token'));
    }

    public function test_provider_failure_is_reduced_to_a_safe_error_code(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $account = $this->account($workspace, $owner, 'google-subject-3', 'forbidden@example.test');
        Http::fake(['https://cloudshell.googleapis.com/v1/users/me/environments/default' => Http::response([
            'error' => ['message' => 'private provider detail must not be stored'],
        ], 403)]);

        $this->actingAs($owner)
            ->post(route('console.global-tests.cloud-shell-accounts.inspect', [$workspace->getKey(), $account->getKey()]))
            ->assertRedirect()
            ->assertSessionHas('error', 'Google denied Cloud Shell access. Check the account, project restrictions, and consented Cloud Shell scope.');

        $account->refresh();
        $this->assertSame('unavailable', $account->environment_state);
        $this->assertSame('cloud_shell_forbidden', $account->last_error_code);
        $this->assertStringNotContainsString('private provider detail', json_encode($account->getAttributes()));
        $event = WorkspaceCloudShellAccountEvent::query()->sole();
        $this->assertSame('cloud_shell_forbidden', $event->error_code);
        $this->assertNull($event->metadata);
    }

    public function test_invalid_grant_moves_account_to_reauthorization_required_and_clears_unusable_tokens(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $account = $this->account($workspace, $owner, 'google-subject-reauth', 'reauth@example.test', [
            'token_expires_at' => now()->subMinute(),
        ]);
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->actingAs($owner)
            ->post(route('console.global-tests.cloud-shell-accounts.inspect', [$workspace->getKey(), $account->getKey()]))
            ->assertRedirect()
            ->assertSessionHas('error', 'Google authorization expired or was revoked. Reauthorize this account before the next inspection.');

        $account->refresh();
        $this->assertSame('needs_reauth', $account->authorization_status);
        $this->assertSame('unavailable', $account->environment_state);
        $this->assertNull($account->access_token);
        $this->assertNull($account->refresh_token);
        $this->assertSame('reauthorization_required', WorkspaceCloudShellAccountEvent::query()->sole()->error_code);
    }

    public function test_unknown_environment_state_is_recorded_as_unknown_without_provider_fields(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $account = $this->account($workspace, $owner, 'google-subject-unknown', 'unknown@example.test');
        Http::fake(['https://cloudshell.googleapis.com/v1/users/me/environments/default' => Http::response([
            'state' => 'FUTURE_STATE', 'sshHost' => 'private-host.example.test',
        ])]);

        $this->actingAs($owner)
            ->post(route('console.global-tests.cloud-shell-accounts.inspect', [$workspace->getKey(), $account->getKey()]))
            ->assertRedirect()
            ->assertSessionHas('error', 'Cloud Shell returned an unrecognized environment state. The raw response was discarded.');

        $account->refresh();
        $this->assertSame('unknown', $account->environment_state);
        $this->assertSame('environment_state_unknown', $account->last_error_code);
        $this->assertStringNotContainsString('private-host.example.test', json_encode($account->getAttributes()));
        $this->assertSame('unknown', WorkspaceCloudShellAccountEvent::query()->sole()->status);
    }

    public function test_oauth_callback_rejects_missing_cloud_platform_scope_and_unverified_email(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $firstStart = $this->actingAs($owner)
            ->get(route('console.global-tests.cloud-shell-accounts.connect', $workspace->getKey()))
            ->assertRedirect();
        parse_str((string) parse_url($firstStart->headers->get('Location'), PHP_URL_QUERY), $firstParameters);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::sequence()
                ->push(['access_token' => 'synthetic-no-scope', 'expires_in' => 3600])
                ->push([
                    'access_token' => 'synthetic-unverified', 'expires_in' => 3600,
                    'scope' => 'openid email https://www.googleapis.com/auth/cloud-platform',
                ]),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'sub' => 'unverified-subject', 'email' => 'unverified@example.test', 'email_verified' => false,
            ]),
        ]);

        $this->get(route('google.cloudshell.callback', ['state' => $firstParameters['state'], 'code' => 'synthetic-no-scope-code']))->assertSessionHas('error', 'The Google grant does not include the required Cloud Shell scope. Reauthorize after the app owner reviews the OAuth client.');
        $this->assertSame(0, WorkspaceCloudShellAccount::query()->count());

        $secondStart = $this->get(route('console.global-tests.cloud-shell-accounts.connect', $workspace->getKey()))->assertRedirect();
        parse_str((string) parse_url($secondStart->headers->get('Location'), PHP_URL_QUERY), $secondParameters);
        $this->get(route('google.cloudshell.callback', ['state' => $secondParameters['state'], 'code' => 'synthetic-unverified-code']))->assertSessionHas('error', 'Google authorization or Cloud Shell inspection failed. Provider details and credentials were discarded.');
        $this->assertSame(0, WorkspaceCloudShellAccount::query()->count());
        Http::assertSentCount(3);
    }

    public function test_reauthorization_updates_the_same_account_and_keeps_its_refresh_token_when_google_omits_one(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');
        $account = $this->account($workspace, $owner, 'reauthorize-subject', 'reauthorize@example.test', [
            'access_token' => null,
            'token_expires_at' => null,
            'authorization_status' => 'needs_reauth',
        ]);
        $start = $this->actingAs($owner)
            ->get(route('console.global-tests.cloud-shell-accounts.connect', [
                $workspace->getKey(), 'account' => $account->getKey(),
            ]))
            ->assertRedirect();
        parse_str((string) parse_url($start->headers->get('Location'), PHP_URL_QUERY), $parameters);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'synthetic-reauthorized-access',
                'expires_in' => 3600,
                'scope' => 'openid email https://www.googleapis.com/auth/cloud-platform',
            ]),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'sub' => 'reauthorize-subject', 'email' => 'reauthorize@example.test', 'email_verified' => true,
            ]),
        ]);

        $this->get(route('google.cloudshell.callback', [
            'state' => $parameters['state'], 'code' => 'synthetic-reauthorize-code',
        ]))->assertRedirect($this->cleanWorkspaceUrl(route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey())));

        $account->refresh();
        $this->assertSame(1, WorkspaceCloudShellAccount::query()->count());
        $this->assertSame('synthetic-reauthorized-access', $account->access_token);
        $this->assertSame('synthetic-refresh-token', $account->refresh_token);
        $this->assertSame('authorized', $account->authorization_status);
        $this->assertSame('oauth_reauthorized', WorkspaceCloudShellAccountEvent::query()->sole()->event);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['redirect_uri'] === 'https://app.example.test/auth/google/cloudshell/callback');
    }

    public function test_disconnect_clears_tokens_and_does_not_change_a_different_operators_account(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $operator = $this->user(User::ACCESS_ROLE_OPERATOR);
        $workspace = $this->workspace($owner, 'owner');
        $workspace->users()->attach($operator->getKey(), ['role' => 'operator']);
        $account = $this->account($workspace, $operator, 'operator-subject', 'operator@example.test');
        $other = $this->account($workspace, $owner, 'owner-subject', 'owner@example.test');
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response('', 200)]);

        $this->actingAs($operator)
            ->delete(route('console.global-tests.cloud-shell-accounts.disconnect', [$workspace->getKey(), $account->getKey()]))
            ->assertRedirect()
            ->assertSessionHas('status', 'Google grant revocation was requested. Local tokens were cleared.');

        $account->refresh();
        $other->refresh();
        $this->assertSame('disconnected', $account->authorization_status);
        $this->assertNull($account->access_token);
        $this->assertNull($account->refresh_token);
        $this->assertSame('authorized', $other->authorization_status);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/revoke'
            && $request['token'] === 'synthetic-refresh-token');
    }

    public function test_same_google_identity_cannot_be_linked_by_a_second_operator_in_the_workspace(): void
    {
        $this->enableOAuth();
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $operator = $this->user(User::ACCESS_ROLE_OPERATOR);
        $workspace = $this->workspace($owner, 'owner');
        $workspace->users()->attach($operator->getKey(), ['role' => 'operator']);
        $this->account($workspace, $owner, 'shared-google-subject', 'owner@example.test');
        $start = $this->actingAs($operator)
            ->get(route('console.global-tests.cloud-shell-accounts.connect', $workspace->getKey()))
            ->assertRedirect();
        parse_str((string) parse_url($start->headers->get('Location'), PHP_URL_QUERY), $parameters);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'synthetic-duplicate-access',
                'refresh_token' => 'synthetic-duplicate-refresh',
                'expires_in' => 3600,
                'scope' => 'openid email https://www.googleapis.com/auth/cloud-platform',
            ]),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'sub' => 'shared-google-subject', 'email' => 'owner@example.test', 'email_verified' => true,
            ]),
        ]);

        $this->get(route('google.cloudshell.callback', ['state' => $parameters['state'], 'code' => 'synthetic-code']))->assertSessionHas('error', 'That Google identity is already linked to another operator in this workspace. Each operator must use an independent Google identity.');

        $this->assertSame(1, WorkspaceCloudShellAccount::query()->count());
        $this->assertSame($owner->getKey(), WorkspaceCloudShellAccount::query()->sole()->user_id);
    }

    public function test_cloud_shell_send_attempt_is_rejected_before_existing_pmta_dispatch(): void
    {
        $owner = $this->user(User::ACCESS_ROLE_OWNER);
        $workspace = $this->workspace($owner, 'owner');

        $this->actingAs($owner)
            ->postJson(route('console.global-tests.test', $workspace->getKey()), ['transport' => 'cloud_shell'])
            ->assertUnprocessable()
            ->assertJsonPath('capability', 'handoff_unconfigured');

        $this->postJson(route('console.global-tests.test', $workspace->getKey()), ['option' => 'cloud_shell'])
            ->assertUnprocessable()
            ->assertJsonPath('capability', 'handoff_unconfigured');
    }

    private function enableOAuth(): void
    {
        config([
            'cloud-shell.enabled' => true,
            'cloud-shell.client_id' => 'synthetic-client-id',
            'cloud-shell.client_secret' => 'synthetic-client-secret',
            'app.url' => 'https://app.example.test',
            'cloud-shell.redirect_uri' => null,
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['access_role' => $role]);
    }

    private function workspace(User $owner, string $role): Workspace
    {
        $workspace = Workspace::query()->create([
            'name' => 'Cloud Shell workspace',
            'slug' => 'cloud-shell-'.Str::lower(Str::random(8)),
            'created_by' => $owner->getKey(),
        ]);
        $workspace->users()->attach($owner->getKey(), ['role' => $role]);

        return $workspace;
    }

    /** @param array<string, mixed> $overrides */
    private function account(Workspace $workspace, User $user, string $subject, string $email, array $overrides = []): WorkspaceCloudShellAccount
    {
        return WorkspaceCloudShellAccount::query()->create(array_replace([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $user->getKey(),
            'google_subject' => $subject,
            'email' => $email,
            'access_token' => 'synthetic-access-token',
            'refresh_token' => 'synthetic-refresh-token',
            'token_expires_at' => now()->addHour(),
            'authorization_status' => 'authorized',
            'environment_state' => 'unknown',
        ], $overrides));
    }
}
