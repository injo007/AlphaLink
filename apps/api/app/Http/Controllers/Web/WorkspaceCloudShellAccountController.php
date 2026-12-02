<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ManagedServer;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCloudShellAccount;
use App\Models\WorkspaceCloudShellAccountEvent;
use App\Services\Authorization\WorkspaceAccess;
use App\Services\CloudShell\CloudShellAccountService;
use App\Services\CloudShell\CloudShellProviderException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class WorkspaceCloudShellAccountController extends Controller
{
    private const ALLOWED_ROLES = ['owner', 'admin', 'operator', 'viewer'];

    public function index(Request $request, string $workspace): View
    {
        $workspace = $this->workspaceFor($request->user(), $workspace);
        $accounts = WorkspaceCloudShellAccount::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $request->user()->getKey())
            ->with(['events' => fn ($query) => $query->latest('created_at')->limit(10), 'managedServer:id,name,ip_address'])
            ->orderBy('email')
            ->get();
        $servers = $workspace->managedServers()
            ->where('is_active', true)
            ->where('is_installed', true)
            ->when((string) $workspace->pivot->role === 'operator', fn ($query) => $query->whereHas(
                'allowedUsers', fn ($users) => $users->whereKey($request->user()->getKey()),
            ))
            ->orderBy('name')
            ->get(['id', 'name', 'ip_address']);
        $oauthConfigured = $this->oauthConfigured();
        $configurationMessage = $oauthConfigured
            ? null
            : 'Google Cloud Shell account linking is disabled. An app owner must enable it and configure the reviewed Google OAuth web client.';

        return view('console.global-tests.cloud-shell-accounts', compact(
            'workspace', 'accounts', 'servers', 'oauthConfigured', 'configurationMessage',
        ));
    }

    public function assignServer(Request $request, string $workspace, string $account): RedirectResponse
    {
        $workspace = $this->workspaceFor($request->user(), $workspace);
        abort_unless(in_array((string) $workspace->pivot->role, ['owner', 'admin', 'operator'], true), 403);
        $account = $this->ownedAccount($workspace, $request->user(), $account);
        $data = $request->validate(['managed_server_id' => ['nullable', 'uuid']]);
        $serverId = $data['managed_server_id'] ?? null;
        if ($serverId !== null) {
            $eligible = ManagedServer::query()
                ->where('workspace_id', $workspace->getKey())
                ->whereKey($serverId)
                ->where('is_active', true)
                ->where('is_installed', true)
                ->when((string) $workspace->pivot->role === 'operator', fn ($query) => $query->whereHas(
                    'allowedUsers', fn ($users) => $users->whereKey($request->user()->getKey()),
                ))
                ->exists();
            if (! $eligible) {
                return $this->accountListRedirect($workspace)->with('error', 'Select an active, installed PMTA server available to you in this workspace.');
            }
        }

        DB::transaction(function () use ($account, $workspace, $request, $serverId): void {
            $account->forceFill(['managed_server_id' => $serverId])->save();
            $this->recordEvent($workspace, $account, $request->user(), 'server_assignment_changed', $serverId === null ? 'unassigned' : 'assigned', null);
        });

        return $this->accountListRedirect($workspace)->with('status', $serverId === null
            ? 'PMTA server assignment removed. Cloud Shell delivery remains disabled.'
            : 'PMTA server association saved. This does not configure a PMTA handoff or enable Cloud Shell delivery.');
    }

    public function connect(Request $request, string $workspace): RedirectResponse
    {
        $workspace = $this->workspaceFor($request->user(), $workspace);
        abort_unless($this->oauthConfigured(), 503, 'Cloud Shell OAuth is disabled or not configured.');

        $targetAccount = null;
        if ($request->filled('account')) {
            $targetAccount = $this->ownedAccount($workspace, $request->user(), (string) $request->query('account'));
        }

        $state = Str::random(64);
        $verifier = Str::random(64);
        $redirectUri = $this->redirectUri();
        $pending = $request->session()->get('cloud_shell.oauth.pending', []);
        $pending = array_filter($pending, fn (array $flow): bool => ($flow['expires_at'] ?? 0) >= time());
        $pending[hash('sha256', $state)] = [
            'state_hash' => hash('sha256', $state),
            'code_verifier' => Crypt::encryptString($verifier),
            'workspace_id' => (string) $workspace->getKey(),
            'user_id' => (int) $request->user()->getKey(),
            'account_id' => $targetAccount?->getKey(),
            'redirect_uri' => $redirectUri,
            'expires_at' => time() + 600,
        ];
        $request->session()->put('cloud_shell.oauth.pending', array_slice($pending, -5, null, true));

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $authorizationUrl = (string) config('cloud-shell.authorization_endpoint').'?'.http_build_query([
            'client_id' => (string) config('cloud-shell.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', (array) config('cloud-shell.scopes', [])),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
        ], '', '&', PHP_QUERY_RFC3986);

        return redirect()->away($authorizationUrl);
    }

    public function callback(Request $request, CloudShellAccountService $cloudShell): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $state = $request->query('state');
        abort_unless(is_string($state) && strlen($state) <= 256, 403, 'OAuth state is invalid or expired.');

        $flowKey = hash('sha256', $state);
        $pending = (array) $request->session()->get('cloud_shell.oauth.pending', []);
        $flow = $pending[$flowKey] ?? null;
        abort_unless(is_array($flow)
            && isset($flow['state_hash'], $flow['workspace_id'], $flow['user_id'], $flow['code_verifier'], $flow['redirect_uri'], $flow['expires_at'])
            && hash_equals((string) $flow['state_hash'], $flowKey)
            && (int) $flow['user_id'] === (int) $user->getKey()
            && (int) $flow['expires_at'] >= time(), 403, 'OAuth state is invalid or expired.');

        unset($pending[$flowKey]);
        $request->session()->put('cloud_shell.oauth.pending', $pending);

        $workspace = $this->workspaceFor($user, (string) $flow['workspace_id']);
        if ($request->filled('error')) {
            return $this->accountListRedirect($workspace)->with('status', 'Google authorization was not completed.');
        }
        abort_unless($this->oauthConfigured(), 503, 'Cloud Shell OAuth is disabled or not configured.');
        $code = $request->query('code');
        abort_unless(is_string($code) && $code !== '' && strlen($code) <= 4096, 422, 'Google authorization did not return a usable code.');

        try {
            $verifier = Crypt::decryptString((string) $flow['code_verifier']);
            $tokens = $cloudShell->exchangeAuthorizationCode($code, $verifier, (string) $flow['redirect_uri']);
            $identity = $cloudShell->identity($tokens['access_token']);
            $account = DB::transaction(function () use ($workspace, $user, $flow, $identity, $tokens): WorkspaceCloudShellAccount {
                $account = WorkspaceCloudShellAccount::query()
                    ->where('workspace_id', $workspace->getKey())
                    ->where('google_subject', $identity['google_subject'])
                    ->lockForUpdate()
                    ->first();

                if ($account !== null && (int) $account->user_id !== (int) $user->getKey()) {
                    throw new CloudShellProviderException('identity_already_linked');
                }

                if (! empty($flow['account_id'])) {
                    $reauthorizing = $this->ownedAccount($workspace, $user, (string) $flow['account_id']);
                    abort_unless(hash_equals((string) $reauthorizing->google_subject, $identity['google_subject']), 403, 'Reconnect with the same Google identity.');
                    $account = $reauthorizing;
                }

                $account ??= new WorkspaceCloudShellAccount([
                    'workspace_id' => $workspace->getKey(),
                    'user_id' => $user->getKey(),
                    'google_subject' => $identity['google_subject'],
                ]);
                $account->forceFill([
                    'email' => $identity['email'],
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $tokens['refresh_token'] ?: $account->refresh_token,
                    'token_expires_at' => $tokens['expires_at'],
                    'authorization_status' => 'authorized',
                    'last_error_code' => null,
                ])->save();

                WorkspaceCloudShellAccountEvent::query()->create([
                    'workspace_id' => $workspace->getKey(),
                    'account_id' => $account->getKey(),
                    'actor_user_id' => $user->getKey(),
                    'event' => empty($flow['account_id']) ? 'oauth_connected' : 'oauth_reauthorized',
                    'status' => 'authorized',
                    'metadata' => ['email_verified' => true],
                ]);

                return $account;
            });

            return $this->accountListRedirect($workspace)->with('status', 'Google account '.$account->email.' is connected for this operator and workspace.');
        } catch (CloudShellProviderException $exception) {
            return $this->accountListRedirect($workspace)->with('error', $this->safeMessage($exception->errorCode));
        } catch (Throwable) {
            return $this->accountListRedirect($workspace)->with('error', 'Google authorization could not be completed. No provider response or credential was saved.');
        }
    }

    public function inspect(Request $request, string $workspace, string $account, CloudShellAccountService $cloudShell): RedirectResponse
    {
        $workspace = $this->workspaceFor($request->user(), $workspace);
        abort_unless($this->oauthConfigured(), 503, 'Cloud Shell inspection is disabled or not configured.');
        $account = $this->ownedAccount($workspace, $request->user(), $account);

        if ($account->authorization_status !== 'authorized') {
            return $this->accountListRedirect($workspace)->with('error', 'Reconnect this Google account before inspecting its Cloud Shell environment.');
        }

        try {
            $result = $cloudShell->inspectEnvironment($account);
            $account->forceFill([
                'environment_state' => $result['state'],
                'environment_observed_at' => now(),
                'last_error_code' => $result['error_code'],
            ])->save();
            $this->recordEvent($workspace, $account, $request->user(), 'environment_inspected', $result['state'], $result['error_code']);

            return $this->accountListRedirect($workspace)->with(
                $result['error_code'] ? 'error' : 'status',
                $result['error_code']
                    ? 'Cloud Shell returned an unrecognized environment state. The raw response was discarded.'
                    : 'Cloud Shell environment state updated: '.$result['state'].'.',
            );
        } catch (CloudShellProviderException $exception) {
            $needsReauthorization = $exception->errorCode === 'reauthorization_required'
                || $exception->errorCode === 'authorization_rejected';
            $account->forceFill([
                'authorization_status' => $needsReauthorization ? 'needs_reauth' : $account->authorization_status,
                'access_token' => $needsReauthorization ? null : $account->access_token,
                'refresh_token' => $exception->errorCode === 'reauthorization_required' ? null : $account->refresh_token,
                'environment_state' => 'unavailable',
                'environment_observed_at' => now(),
                'last_error_code' => $exception->errorCode,
            ])->save();
            $this->recordEvent($workspace, $account, $request->user(), 'environment_inspection_failed', 'unavailable', $exception->errorCode);

            return $this->accountListRedirect($workspace)->with('error', $this->safeMessage($exception->errorCode));
        } catch (Throwable) {
            $account->forceFill([
                'environment_state' => 'unavailable',
                'environment_observed_at' => now(),
                'last_error_code' => 'inspection_failed',
            ])->save();
            $this->recordEvent($workspace, $account, $request->user(), 'environment_inspection_failed', 'unavailable', 'inspection_failed');

            return $this->accountListRedirect($workspace)->with('error', 'Cloud Shell inspection could not be completed. Provider details and credentials were discarded.');
        }
    }

    public function disconnect(Request $request, string $workspace, string $account, CloudShellAccountService $cloudShell): RedirectResponse
    {
        $workspace = $this->workspaceFor($request->user(), $workspace);
        $account = $this->ownedAccount($workspace, $request->user(), $account);
        $providerRevoked = $this->oauthConfigured() && $cloudShell->revokeProviderGrant($account);

        DB::transaction(function () use ($account, $workspace, $request, $providerRevoked): void {
            $account->forceFill([
                'access_token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'authorization_status' => 'disconnected',
                'environment_state' => 'unknown',
                'environment_observed_at' => null,
                'last_error_code' => null,
            ])->save();
            $this->recordEvent($workspace, $account, $request->user(), 'oauth_disconnected', $providerRevoked ? 'provider_revoked' : 'local_only', null);
        });

        return $this->accountListRedirect($workspace)->with(
            'status',
            $providerRevoked
                ? 'Google grant revocation was requested. Local tokens were cleared.'
                : 'Local tokens were cleared. Google could not confirm grant revocation; remove AlphaLink access in your Google Account settings if needed.',
        );
    }

    private function oauthConfigured(): bool
    {
        return (bool) config('cloud-shell.enabled')
            && filled(config('cloud-shell.client_id'))
            && filled(config('cloud-shell.client_secret'))
            && $this->configuredRedirectUri() !== null;
    }

    private function redirectUri(): string
    {
        $redirectUri = $this->configuredRedirectUri();
        abort_unless($redirectUri !== null, 503, 'Cloud Shell OAuth requires a configured HTTPS app URL and matching Google OAuth redirect URI.');

        return $redirectUri;
    }

    private function configuredRedirectUri(): ?string
    {
        $appUrl = rtrim(trim((string) config('app.url')), '/');
        $appParts = parse_url($appUrl);
        if ($appParts === false || empty($appParts['host'])) {
            return null;
        }

        $appScheme = strtolower((string) ($appParts['scheme'] ?? ''));
        $appHost = strtolower((string) $appParts['host']);
        $secureAppUrl = $appScheme === 'https'
            || (app()->environment(['local', 'testing']) && $appScheme === 'http' && in_array($appHost, ['localhost', '127.0.0.1'], true));
        if (! $secureAppUrl) {
            return null;
        }

        $callbackPath = route('google.cloudshell.callback', [], false);
        $expectedUri = $appUrl.$callbackPath;
        $configuredUri = trim((string) config('cloud-shell.redirect_uri'));
        $redirectUri = $configuredUri !== '' ? $configuredUri : $expectedUri;
        $redirectParts = parse_url($redirectUri);
        if ($redirectParts === false || ! empty($redirectParts['query']) || ! empty($redirectParts['fragment']) || ! empty($redirectParts['user']) || ! empty($redirectParts['pass'])) {
            return null;
        }

        $redirectScheme = strtolower((string) ($redirectParts['scheme'] ?? ''));
        $redirectHost = strtolower((string) ($redirectParts['host'] ?? ''));
        $sameOrigin = $redirectScheme === $appScheme
            && $redirectHost === $appHost
            && ($redirectParts['port'] ?? null) === ($appParts['port'] ?? null);

        return $sameOrigin && ($redirectParts['path'] ?? '/') === $callbackPath ? $redirectUri : null;
    }

    private function workspaceFor(User $user, string $workspaceId): Workspace
    {
        return app(WorkspaceAccess::class)->find($user, $workspaceId, self::ALLOWED_ROLES);
    }

    private function ownedAccount(Workspace $workspace, User $user, string $accountId): WorkspaceCloudShellAccount
    {
        return WorkspaceCloudShellAccount::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $user->getKey())
            ->whereKey($accountId)
            ->firstOrFail();
    }

    private function recordEvent(Workspace $workspace, WorkspaceCloudShellAccount $account, User $actor, string $event, string $status, ?string $errorCode): void
    {
        WorkspaceCloudShellAccountEvent::query()->create([
            'workspace_id' => $workspace->getKey(),
            'account_id' => $account->getKey(),
            'actor_user_id' => $actor->getKey(),
            'event' => $event,
            'status' => $status,
            'error_code' => $errorCode,
        ]);
    }

    private function accountListRedirect(Workspace $workspace): RedirectResponse
    {
        return redirect()->route('console.global-tests.cloud-shell-accounts.index', $workspace->getKey());
    }

    private function safeMessage(string $errorCode): string
    {
        return match ($errorCode) {
            'reauthorization_required', 'authorization_rejected' => 'Google authorization expired or was revoked. Reauthorize this account before the next inspection.',
            'cloud_shell_forbidden' => 'Google denied Cloud Shell access. Check the account, project restrictions, and consented Cloud Shell scope.',
            'environment_not_found' => 'Google did not return the default Cloud Shell environment for this account.',
            'cloud_platform_scope_missing' => 'The Google grant does not include the required Cloud Shell scope. Reauthorize after the app owner reviews the OAuth client.',
            'provider_unreachable' => 'Google could not be reached. No Cloud Shell environment or message action was started.',
            'identity_already_linked' => 'That Google identity is already linked to another operator in this workspace. Each operator must use an independent Google identity.',
            default => 'Google authorization or Cloud Shell inspection failed. Provider details and credentials were discarded.',
        };
    }
}
