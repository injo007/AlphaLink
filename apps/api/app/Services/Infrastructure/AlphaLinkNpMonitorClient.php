<?php

namespace App\Services\Infrastructure;

use App\Models\ManagedServer;
use App\Services\Campaigns\PmtaProxySettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Communicates with the AlphaLink NP (No-PMTA) Monitor Agent running on an NP-enabled server. */
class AlphaLinkNpMonitorClient
{
    public function __construct(
        private readonly PmtaProxySettings $proxySettings = new PmtaProxySettings,
    ) {}

    /** @return array<string, mixed> */
    public function status(ManagedServer $server): array
    {
        return $this->request($server, 'GET', '/api/status');
    }

    /** @return array<string, mixed> */
    public function queues(ManagedServer $server): array
    {
        return $this->request($server, 'GET', '/api/queues');
    }

    /** @return array<string, mixed> */
    public function logs(ManagedServer $server, int $limit = 150): array
    {
        return $this->request($server, 'GET', '/api/logs?limit='.max(10, min($limit, 500)));
    }

    /** @return array<string, mixed> */
    public function action(ManagedServer $server, string $action, ?string $target = null): array
    {
        return $this->request($server, 'POST', '/api/action', [
            'action' => $action,
            'target' => $target ?? '',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function request(ManagedServer $server, string $method, string $path, ?array $payload = null): array
    {
        if ($server->mta_engine !== 'np') {
            throw new RuntimeException('Selected server is not configured for NP (No-PMTA) monitoring.');
        }

        $port = (int) ($server->np_monitor_port ?: config('infrastructure.pmta_admin_port', 8090));
        $token = $this->resolveToken($server);
        $url = sprintf('http://%s:%d%s', $server->ip_address, $port, $path);

        $options = ['timeout' => 12, 'connect_timeout' => 6];
        $proxy = $server->workspace ? $this->proxySettings->forWorkspace($server->workspace) : null;
        if (is_array($proxy) && is_string($proxy['url'] ?? null) && $proxy['url'] !== '') {
            $options['proxy'] = $proxy['url'];
        }

        $client = Http::withHeaders([
            'X-AlphaLink-NP-Token' => $token,
            'Accept' => 'application/json',
        ])->withOptions($options);

        $response = $method === 'POST'
            ? $client->post($url, $payload ?? [])
            : $client->get($url);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'NP Monitor Agent returned HTTP %d from %s.',
                $response->status(),
                $server->name,
            ));
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    private function resolveToken(ManagedServer $server): string
    {
        if (! is_string($server->np_monitor_token) || $server->np_monitor_token === '') {
            throw new RuntimeException('NP Monitor token is missing for this server. Reinstall with PMTA unchecked to provision it.');
        }

        return Crypt::decryptString($server->np_monitor_token);
    }
}
