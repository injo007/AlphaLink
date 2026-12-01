<?php

namespace App\Services\CloudShell;

use App\Models\WorkspaceCloudShellAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class CloudShellAccountService
{
    public const CLOUD_PLATFORM_SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    /** @return array{access_token: string, refresh_token: ?string, expires_at: Carbon} */
    public function exchangeAuthorizationCode(string $code, string $verifier, string $redirectUri): array
    {
        $response = $this->send(fn () => $this->http()->asForm()->post((string) config('cloud-shell.token_endpoint'), [
            'code' => $code,
            'client_id' => (string) config('cloud-shell.client_id'),
            'client_secret' => (string) config('cloud-shell.client_secret'),
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ]));

        if (! $response->successful()) {
            throw new CloudShellProviderException($this->safeOAuthError($response->json('error')));
        }

        $payload = $response->json();
        $this->assertAccessTokenPayload($payload, requireScope: true);

        return [
            'access_token' => $payload['access_token'],
            'refresh_token' => is_string($payload['refresh_token'] ?? null) ? $payload['refresh_token'] : null,
            'expires_at' => now()->addSeconds((int) $payload['expires_in']),
        ];
    }

    /** @return array{google_subject: string, email: string} */
    public function identity(string $accessToken): array
    {
        $response = $this->send(fn () => $this->http()->withToken($accessToken)
            ->get((string) config('cloud-shell.userinfo_endpoint')));

        if (! $response->successful()) {
            throw new CloudShellProviderException($response->status() === 401 ? 'identity_token_rejected' : 'identity_lookup_failed');
        }

        $payload = $response->json();
        if (! is_array($payload)
            || ! is_string($payload['sub'] ?? null)
            || trim($payload['sub']) === ''
            || strlen($payload['sub']) > 255
            || ! is_string($payload['email'] ?? null)
            || strlen($payload['email']) > 255
            || filter_var($payload['email'], FILTER_VALIDATE_EMAIL) === false
            || ($payload['email_verified'] ?? false) !== true) {
            throw new CloudShellProviderException('identity_unverified');
        }

        return [
            'google_subject' => $payload['sub'],
            'email' => mb_strtolower($payload['email']),
        ];
    }

    public function refreshIfNeeded(WorkspaceCloudShellAccount $account): string
    {
        if (is_string($account->access_token)
            && $account->token_expires_at?->isAfter(now()->addSeconds(60))) {
            return $account->access_token;
        }

        if (! is_string($account->refresh_token) || $account->refresh_token === '') {
            throw new CloudShellProviderException('reauthorization_required');
        }

        $response = $this->send(fn () => $this->http()->asForm()->post((string) config('cloud-shell.token_endpoint'), [
            'client_id' => (string) config('cloud-shell.client_id'),
            'client_secret' => (string) config('cloud-shell.client_secret'),
            'refresh_token' => $account->refresh_token,
            'grant_type' => 'refresh_token',
        ]));

        if (! $response->successful()) {
            throw new CloudShellProviderException($this->safeOAuthError($response->json('error')));
        }

        $payload = $response->json();
        $this->assertAccessTokenPayload($payload, requireScope: false);
        $scope = $payload['scope'] ?? null;
        if (is_string($scope) && ! in_array(self::CLOUD_PLATFORM_SCOPE, preg_split('/\s+/', trim($scope)) ?: [], true)) {
            throw new CloudShellProviderException('cloud_platform_scope_missing');
        }

        $rotatedRefreshToken = $payload['refresh_token'] ?? null;
        $account->forceFill([
            'access_token' => $payload['access_token'],
            'refresh_token' => is_string($rotatedRefreshToken) && $rotatedRefreshToken !== ''
                ? $rotatedRefreshToken
                : $account->refresh_token,
            'token_expires_at' => now()->addSeconds((int) $payload['expires_in']),
            'authorization_status' => 'authorized',
            'last_error_code' => null,
        ])->save();

        return $account->access_token;
    }

    /**
     * Read only. This deliberately retains only the documented state enum and never stores SSH or web endpoints,
     * public keys, provider response bodies, or inferred network details.
     *
     * @return array{state: string, error_code: ?string}
     */
    public function inspectEnvironment(WorkspaceCloudShellAccount $account): array
    {
        $accessToken = $this->refreshIfNeeded($account);
        $response = $this->send(fn () => $this->http()->withToken($accessToken)
            ->get((string) config('cloud-shell.environment_endpoint')));

        if (! $response->successful()) {
            $errorCode = match ($response->status()) {
                401 => 'authorization_rejected',
                403 => 'cloud_shell_forbidden',
                404 => 'environment_not_found',
                default => 'cloud_shell_api_error',
            };

            throw new CloudShellProviderException($errorCode);
        }

        $state = $response->json('state');
        $knownStates = ['STATE_UNSPECIFIED', 'SUSPENDED', 'PENDING', 'RUNNING', 'DELETING'];

        return [
            'state' => is_string($state) && in_array($state, $knownStates, true) ? $state : 'unknown',
            'error_code' => is_string($state) && in_array($state, $knownStates, true) ? null : 'environment_state_unknown',
        ];
    }

    public function revokeProviderGrant(WorkspaceCloudShellAccount $account): bool
    {
        $token = $account->refresh_token ?: $account->access_token;
        if (! is_string($token) || $token === '') {
            return false;
        }

        try {
            $response = $this->send(fn () => $this->http()->asForm()->post((string) config('cloud-shell.revocation_endpoint'), [
                'token' => $token,
            ]));

            return $response->successful();
        } catch (CloudShellProviderException) {
            return false;
        }
    }

    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new CloudShellProviderException('provider_unreachable');
        }
    }

    private function http()
    {
        return Http::acceptJson()
            ->withoutRedirecting()
            ->connectTimeout((int) config('cloud-shell.connect_timeout_seconds', 3))
            ->timeout((int) config('cloud-shell.http_timeout_seconds', 8));
    }

    private function assertAccessTokenPayload(mixed $payload, bool $requireScope): void
    {
        if (! is_array($payload)
            || ! is_string($payload['access_token'] ?? null)
            || $payload['access_token'] === ''
            || strlen($payload['access_token']) > 8192
            || (is_string($payload['refresh_token'] ?? null) && strlen($payload['refresh_token']) > 8192)
            || ! is_numeric($payload['expires_in'] ?? null)
            || (int) $payload['expires_in'] < 1
            || (int) $payload['expires_in'] > 86400) {
            throw new CloudShellProviderException('invalid_token_response');
        }

        if ($requireScope) {
            $scopes = is_string($payload['scope'] ?? null) ? preg_split('/\s+/', trim($payload['scope'])) : [];
            if (! in_array(self::CLOUD_PLATFORM_SCOPE, $scopes ?: [], true)) {
                throw new CloudShellProviderException('cloud_platform_scope_missing');
            }
        }
    }

    private function safeOAuthError(mixed $error): string
    {
        return match ($error) {
            'invalid_grant' => 'reauthorization_required',
            'invalid_client' => 'oauth_client_rejected',
            'access_denied' => 'consent_denied',
            default => 'oauth_request_failed',
        };
    }
}
