<?php

namespace App\Services\Campaigns;

use App\Jobs\ProcessCampaignSendRun;
use App\Models\CampaignSendRun;
use App\Models\ManagedServer;
use App\Models\ManagedServerMta;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CampaignAutoFailoverService
{
    public function __construct(
        private readonly PmtaQueueAdmin $pmtaQueueAdmin,
        private readonly PmtaProxySettings $proxySettings,
    ) {}

    public function isEnabled(CampaignSendRun $run): bool
    {
        return (bool) data_get($run->execution_options, 'auto_failover_enabled', false);
    }

    /**
     * @return array<string>
     */
    public function getDisabledDomains(CampaignSendRun $run): array
    {
        return array_values(array_unique(array_filter(array_map('strtolower', (array) data_get($run->execution_options, 'disabled_domains', [])))));
    }

    /**
     * @return array<string, int>
     */
    public function getDomainErrorCounts(CampaignSendRun $run): array
    {
        return (array) data_get($run->execution_options, 'domain_error_counts', []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getFailoverEvents(CampaignSendRun $run): array
    {
        return array_values((array) data_get($run->execution_options, 'failover_events', []));
    }

    /**
     * Check an error string or status code against configured failover patterns.
     */
    public function matchesErrorPattern(CampaignSendRun $run, string $errorText): bool
    {
        if (trim($errorText) === '') {
            return false;
        }

        $rawPatterns = data_get($run->execution_options, 'failover_error_patterns', '421, rate limit, too many connections, temporarily deferred, user complaints');
        $rawList = is_array($rawPatterns)
            ? $rawPatterns
            : (preg_split('/[\r\n,;]+/', strtolower((string) $rawPatterns)) ?: []);
        $patterns = array_values(array_unique(array_filter(array_map(
            static fn (mixed $item): string => strtolower(trim((string) $item)),
            $rawList,
        ), static fn (string $pattern): bool => $pattern !== '')));

        $normalizedError = strtolower($errorText);
        foreach ($patterns as $pattern) {
            if ($pattern !== '' && str_contains($normalizedError, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record an attempt error and evaluate circuit breaker threshold.
     *
     * @return array{triggered: bool, domain: string, action: ?string, message: string}
     */
    public function recordAttemptError(
        CampaignSendRun $run,
        string $domain,
        string $errorText,
        ?ManagedServer $server = null,
        int $increment = 1,
    ): array {
        if (! $this->isEnabled($run)) {
            return ['triggered' => false, 'domain' => $domain, 'action' => null, 'message' => 'Auto-failover disabled'];
        }

        $domain = $this->normalizeVmtaKey($run, $domain);
        if ($domain === '' || ! $this->matchesErrorPattern($run, $errorText)) {
            return ['triggered' => false, 'domain' => $domain, 'action' => null, 'message' => 'Error does not match failover pattern'];
        }

        $disabledDomains = $this->getDisabledDomains($run);
        if (in_array($domain, $disabledDomains, true)) {
            return ['triggered' => false, 'domain' => $domain, 'action' => null, 'message' => 'Domain already disabled'];
        }

        $threshold = max(1, (int) data_get($run->execution_options, 'failover_threshold', 5));
        $errorCounts = $this->getDomainErrorCounts($run);
        $errorCounts[$domain] = ($errorCounts[$domain] ?? 0) + max(1, $increment);

        $options = $run->execution_options ?? [];
        $options['domain_error_counts'] = $errorCounts;
        $run->execution_options = $options;
        $run->save();

        if ($errorCounts[$domain] >= $threshold) {
            return $this->triggerFailover($run, $domain, $errorText, $server);
        }

        return [
            'triggered' => false,
            'domain' => $domain,
            'action' => 'incremented',
            'message' => "Error recorded ({$errorCounts[$domain]}/{$threshold} toward threshold)",
        ];
    }

    /**
     * Execute the Circuit Breaker: Pause -> Purge Spool -> Remove Domain -> Resume.
     *
     * @return array{triggered: bool, domain: string, action: string, message: string}
     */
    public function triggerFailover(
        CampaignSendRun $run,
        string $domain,
        string $errorText,
        ?ManagedServer $server = null,
    ): array {
        $domain = strtolower(trim($domain));
        $originalState = $run->state;

        // 1. PAUSE send run
        $run->update(['state' => 'paused']);

        // 2. PURGE in-flight spool messages in PMTA if configured
        $purgedSpool = false;
        $purgeConfigured = (bool) data_get($run->execution_options, 'failover_purge_spool', true);
        if ($purgeConfigured && $server instanceof ManagedServer) {
            try {
                $port = $this->resolvePmtaAdminPort($run);
                $workspace = $run->workspace;
                if (! $workspace instanceof Workspace) {
                    throw new RuntimeException('The campaign has no workspace PMTA proxy settings.');
                }
                $proxy = $this->proxySettings->forWorkspace($workspace);
                if ($proxy === null) {
                    throw new RuntimeException('Configure the PMTA relay proxy before running queue commands.');
                }
                // Purge domain queue on PMTA server
                $this->pmtaQueueAdmin->run($server, $port, 'delete', 'domain', ['*/*'], $proxy['url']);
                $purgedSpool = true;
            } catch (Throwable $e) {
                Log::warning("PMTA queue purge warning on {$server->name}: ".$e->getMessage());
            }
        }

        // 3. REMOVE DOMAIN from active placeholder & routing pool
        $disabledDomains = $this->getDisabledDomains($run);
        if (! in_array($domain, $disabledDomains, true)) {
            $disabledDomains[] = $domain;
        }

        $allConfiguredDomains = $this->extractConfiguredDomains($run);
        $remainingDomains = array_values(array_diff($allConfiguredDomains, $disabledDomains));
        $remainingCount = count($remainingDomains);

        // 4. LOG EVENT
        $events = $this->getFailoverEvents($run);
        $event = [
            'id' => (string) Str::uuid(),
            'timestamp' => now()->toIso8601String(),
            'domain' => $domain,
            'server_name' => $server?->name ?? 'Configured Server',
            'server_ip' => $server?->ip_address ?? '',
            'error_sample' => Str::limit($errorText, 200),
            'purged_spool' => $purgedSpool,
            'remaining_domains' => $remainingDomains,
            'remaining_count' => $remainingCount,
            'action' => 'domain_removed',
            'message' => "Deferred threshold reached for {$domain}. PMTA queue purged: ".($purgedSpool ? 'Yes' : 'No').". Removed from [domain] pool. Remaining active domains: {$remainingCount}.",
        ];
        array_unshift($events, $event);

        $options = $run->execution_options ?? [];
        $options['disabled_domains'] = $disabledDomains;
        $options['failover_events'] = array_slice($events, 0, 50); // Keep last 50 events
        $run->execution_options = $options;
        $run->save();

        // 5. RESUME or HALT
        $manualPause = (bool) data_get($run->fresh()->execution_options, 'operator_paused', false);
        if ($remainingCount > 0 && ! $manualPause) {
            $run->update(['state' => 'running']);
            ProcessCampaignSendRun::dispatch($run->getKey());
            $action = 'resumed_with_remaining';
            $msg = "Domain {$domain} removed from rotation. Send resumed with {$remainingCount} healthy domains.";
        } else {
            $run->update(['state' => 'paused']);
            $action = $manualPause ? 'paused_by_operator' : 'paused_all_disabled';
            $msg = $manualPause
                ? 'A routing issue was recorded while the operator pause was active. The campaign remains paused.'
                : 'All configured domains have been deferred. Campaign send paused by Circuit Breaker.';
        }

        return [
            'triggered' => true,
            'domain' => $domain,
            'action' => $action,
            'message' => $msg,
        ];
    }

    /**
     * Restore a previously disabled domain back into the rotation.
     *
     * @return array{restored: bool, message: string}
     */
    public function restoreDomain(CampaignSendRun $run, string $domain): array
    {
        $domain = strtolower(trim($domain));
        $disabledDomains = $this->getDisabledDomains($run);

        if (! in_array($domain, $disabledDomains, true)) {
            return ['restored' => false, 'message' => "Domain {$domain} is not currently disabled."];
        }

        $disabledDomains = array_values(array_diff($disabledDomains, [$domain]));
        $errorCounts = $this->getDomainErrorCounts($run);
        unset($errorCounts[$domain]);

        $events = $this->getFailoverEvents($run);
        $events[] = [
            'id' => (string) Str::uuid(),
            'timestamp' => now()->toIso8601String(),
            'domain' => $domain,
            'server_name' => 'Operator',
            'server_ip' => '',
            'error_sample' => 'Manual operator restore',
            'purged_spool' => false,
            'remaining_domains' => array_values(array_diff($this->extractConfiguredDomains($run), $disabledDomains)),
            'remaining_count' => count(array_diff($this->extractConfiguredDomains($run), $disabledDomains)),
            'action' => 'domain_restored',
            'message' => "Domain {$domain} manually restored by operator.",
        ];

        $options = $run->execution_options ?? [];
        $options['disabled_domains'] = $disabledDomains;
        $options['domain_error_counts'] = $errorCounts;
        $options['failover_events'] = array_slice($events, 0, 50);
        $run->execution_options = $options;
        $run->save();

        if ($run->state === 'paused' && ! (bool) data_get($run->execution_options, 'operator_paused', false)) {
            $run->update(['state' => 'running']);
            ProcessCampaignSendRun::dispatch($run->getKey());
        }

        return ['restored' => true, 'message' => "Domain {$domain} restored to rotation."];
    }

    /**
     * Inspect PMTA queues on campaign servers for deferral/limitation errors.
     *
     * @return list<array{domain: string, queue: string, error: string, count: int}>
     */
    public function inspectPmtaQueues(CampaignSendRun $run): array
    {
        if (! $this->isEnabled($run)) {
            return [];
        }

        $setup = $run->revision?->payload['send_setup'] ?? [];
        $serverIds = (array) ($setup['server_ids'] ?? []);
        if (empty($serverIds)) {
            return [];
        }

        $servers = ManagedServer::query()
            ->whereIn('id', $serverIds)
            ->where('is_active', true)
            ->get();

        $port = $this->resolvePmtaAdminPort($run);
        $workspace = $run->workspace;
        if (! $workspace instanceof Workspace) {
            return [];
        }
        $proxy = $this->proxySettings->forWorkspace($workspace);
        $httpOptions = ['allow_redirects' => false];
        if ($proxy !== null) {
            $httpOptions['proxy'] = $proxy['url'];
        }
        $detected = [];

        foreach ($servers as $server) {
            $endpoint = rtrim(PmtaPanelUrl::forInstallation((string) $server->ip_address, null, $port, false), '/');
            if ($endpoint === '') {
                continue;
            }

            try {
                // 1. Inspect currently queued/deferred messages in PMTA
                $response = Http::connectTimeout(2)
                    ->timeout(4)
                    ->withOptions($httpOptions)
                    ->get($endpoint.'/command', [
                        'format' => 'xml',
                        'command' => 'show queues',
                    ]);

                if ($response->successful()) {
                    $xml = @simplexml_load_string($response->body(), '\\SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
                    if ($xml) {
                        $queues = $xml->xpath('//queue') ?: [];
                        foreach ($queues as $qNode) {
                            $qVmta = strtolower(trim((string) ($qNode->vmta ?? $qNode['vmta'] ?? '')));
                            $qName = strtolower(trim((string) ($qNode->name ?? $qNode->domain ?? $qNode['name'] ?? $qNode['domain'] ?? '')));
                            if ($qVmta === '' && str_contains($qName, '/')) {
                                [, $qVmta] = explode('/', $qName, 2);
                            }
                            $qError = trim((string) ($qNode->lastError ?? $qNode['lastError'] ?? $qNode->error ?? $qNode['error'] ?? ''));
                            $qCount = max(1, (int) ($qNode->rcpt ?? $qNode['rcpt'] ?? $qNode->count ?? $qNode['count'] ?? 1));

                            if ($qError !== '' && $this->matchesErrorPattern($run, $qError)) {
                                $targetKey = $this->normalizeVmtaKey($run, $qVmta !== '' ? $qVmta : $qName);
                                $detected[] = [
                                    'domain' => $targetKey,
                                    'queue' => $qVmta !== '' ? $qVmta : $qName,
                                    'error' => $qError,
                                    'count' => $qCount,
                                ];
                                $this->recordAttemptError($run, $targetKey, $qError, $server, $qCount);
                            }
                        }
                    }
                }

                // 2. Inspect PMTA live accounting bounce/transient CSV files via /logs + /getFile
                $detected = array_merge($detected, $this->inspectPmtaAccountingLogs($run, $server, $endpoint, $httpOptions));
            } catch (Throwable $e) {
                // Ignore transient PMTA connection timeouts
            }
        }

        return $detected;
    }

    /**
     * Parse PMTA live bounce/transient accounting CSVs from /logs -> /getFile.
     *
     * @param  array<string, mixed>  $httpOptions
     * @return list<array{domain: string, queue: string, error: string, count: int}>
     */
    private function inspectPmtaAccountingLogs(
        CampaignSendRun $run,
        ManagedServer $server,
        string $endpoint,
        array $httpOptions,
    ): array {
        $detected = [];
        $logsResp = Http::connectTimeout(2)
            ->timeout(4)
            ->withOptions($httpOptions)
            ->get($endpoint.'/logs');

        if (! $logsResp->successful()) {
            return [];
        }

        if (preg_match_all('/getFile\?file=([^"\'\s>]+)/i', $logsResp->body(), $matches) < 1 || empty($matches[1])) {
            return [];
        }

        $bounceFiles = [];
        $transientFiles = [];
        foreach ($matches[1] as $rawFile) {
            $decoded = html_entity_decode(rawurldecode($rawFile), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $base = basename($decoded);
            if (str_starts_with($base, 'b-') && str_ends_with($base, '.csv')) {
                $bounceFiles[$base] = $decoded;
            } elseif (str_starts_with($base, 't-') && str_ends_with($base, '.csv')) {
                $transientFiles[$base] = $decoded;
            }
        }

        krsort($bounceFiles);
        krsort($transientFiles);
        $targetFiles = array_merge(array_slice($bounceFiles, 0, 2, true), array_slice($transientFiles, 0, 1, true));
        if ($targetFiles === []) {
            return [];
        }

        $runId = (string) $run->getKey();
        $processedHashes = array_values((array) data_get($run->execution_options, 'pmta_processed_hashes', []));
        $hashLookup = array_flip($processedHashes);
        $recentBounces = array_values((array) data_get($run->execution_options, 'pmta_recent_bounces', []));
        $newEntries = [];

        foreach ($targetFiles as $filePath) {
            $csvResp = Http::connectTimeout(2)
                ->timeout(5)
                ->withOptions($httpOptions)
                ->get($endpoint.'/getFile', ['file' => $filePath]);

            if (! $csvResp->successful()) {
                continue;
            }

            $lines = preg_split("/\r\n|\n|\r/", trim($csvResp->body())) ?: [];
            if (count($lines) < 2) {
                continue;
            }

            $headers = array_map(static fn ($h): string => trim((string) $h), str_getcsv(array_shift($lines), ',', '"', '\\'));
            $colIndex = array_flip($headers);
            $idxVmta = $colIndex['vmta'] ?? null;
            $idxJob = $colIndex['jobId'] ?? null;
            $idxEnv = $colIndex['envId'] ?? null;
            $idxStatus = $colIndex['dsnStatus'] ?? null;
            $idxDiag = $colIndex['dsnDiag'] ?? null;
            $idxRcpt = $colIndex['rcpt'] ?? null;
            $idxTime = $colIndex['timeLogged'] ?? null;
            $idxCat = $colIndex['bounceCat'] ?? null;

            foreach ($lines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $row = str_getcsv($line, ',', '"', '\\');
                $jobId = $idxJob !== null ? trim((string) ($row[$idxJob] ?? '')) : '';
                $envId = $idxEnv !== null ? trim((string) ($row[$idxEnv] ?? '')) : '';
                if ($jobId !== '' && $jobId !== $runId) {
                    continue;
                }
                if ($jobId === '' && $envId !== '' && ! str_starts_with($envId, $runId.'-')) {
                    continue;
                }

                $rawVmta = $idxVmta !== null ? trim((string) ($row[$idxVmta] ?? '')) : '';
                $dsnStatus = $idxStatus !== null ? trim((string) ($row[$idxStatus] ?? '')) : '';
                $dsnDiag = $idxDiag !== null ? trim((string) ($row[$idxDiag] ?? '')) : '';
                $rcpt = $idxRcpt !== null ? strtolower(trim((string) ($row[$idxRcpt] ?? ''))) : '';
                $timeLogged = $idxTime !== null ? trim((string) ($row[$idxTime] ?? '')) : '';
                $bounceCat = $idxCat !== null ? trim((string) ($row[$idxCat] ?? '')) : '';

                if ($rawVmta === '' || ($dsnStatus === '' && $dsnDiag === '')) {
                    continue;
                }

                $hash = sha1("{$envId}|{$timeLogged}|{$rawVmta}|{$rcpt}|{$dsnStatus}");
                if (isset($hashLookup[$hash])) {
                    continue;
                }
                $hashLookup[$hash] = true;
                $processedHashes[] = $hash;

                $vmtaKey = $this->normalizeVmtaKey($run, $rawVmta);
                $errorText = trim(($dsnStatus !== '' ? $dsnStatus.' — ' : '').$dsnDiag);
                $newEntries[] = [
                    'vmta' => $vmtaKey,
                    'raw_vmta' => $rawVmta,
                    'error' => $errorText,
                    'rcpt' => $rcpt,
                    'dsn_status' => $dsnStatus,
                    'category' => $bounceCat,
                    'time' => $timeLogged,
                ];
            }
        }

        if ($newEntries === []) {
            return [];
        }

        foreach (array_reverse($newEntries) as $entry) {
            array_unshift($recentBounces, [
                'rcpt' => $entry['rcpt'],
                'vmta' => $entry['vmta'],
                'dsn_status' => $entry['dsn_status'],
                'error' => Str::limit($entry['error'], 220),
                'category' => $entry['category'],
                'time' => $entry['time'],
            ]);
        }

        $options = $run->execution_options ?? [];
        $options['pmta_processed_hashes'] = array_slice($processedHashes, -500);
        $options['pmta_recent_bounces'] = array_slice($recentBounces, 0, 50);
        $run->execution_options = $options;
        $run->save();

        foreach ($newEntries as $entry) {
            if ($this->matchesErrorPattern($run, $entry['error'])) {
                $detected[] = [
                    'domain' => $entry['vmta'],
                    'queue' => $entry['raw_vmta'],
                    'error' => $entry['error'],
                    'count' => 1,
                ];
                $this->recordAttemptError($run, $entry['vmta'], $entry['error'], $server, 1);
            }
        }

        return $detected;
    }

    private function normalizeVmtaKey(CampaignSendRun $run, string $rawVmta): string
    {
        $normalized = strtolower(trim($rawVmta));
        if ($normalized === '') {
            return '';
        }

        $configured = $this->extractConfiguredDomains($run);
        if (in_array($normalized, $configured, true)) {
            return $normalized;
        }

        if (preg_match('/(?:^|-)([a-z]+_[a-z0-9_]+)$/', $normalized, $matches) === 1) {
            $short = $matches[1];
            if ($configured === [] || in_array($short, $configured, true)) {
                return $short;
            }
        }

        return $normalized;
    }

    /**
     * Get list of all domains configured for this campaign.
     *
     * @return array<string>
     */
    public function extractConfiguredDomains(CampaignSendRun $run): array
    {
        $setup = $run->revision?->payload['send_setup'] ?? [];
        $domains = [];

        if (! empty($setup['domain'])) {
            $domains[] = strtolower(trim((string) $setup['domain']));
        }

        // Check if VMTA domains are stored in options or IPs
        if (! empty($setup['vmta_domains']) && is_array($setup['vmta_domains'])) {
            foreach ($setup['vmta_domains'] as $d) {
                if (is_string($d) && trim($d) !== '') {
                    $domains[] = strtolower(trim($d));
                }
            }
        }

        $ipIds = array_values(array_filter(array_map('strval', (array) ($setup['ip_ids'] ?? [])), 'ctype_digit'));
        if ($ipIds !== [] && in_array((string) ($setup['route_option'] ?? ''), ['vmta', 'smtp'], true)) {
            $vmtaNames = ManagedServerMta::query()
                ->whereIn('id', array_map('intval', $ipIds))
                ->pluck('name')
                ->map(fn ($n): string => strtolower(trim((string) $n)))
                ->filter()
                ->all();
            if ($vmtaNames !== []) {
                return array_values(array_unique($vmtaNames));
            }
        }

        return array_values(array_unique(array_filter($domains)));
    }

    private function resolvePmtaAdminPort(CampaignSendRun $run): int
    {
        $configured = $run->workspace?->infrastructureSettings?->pmta_admin_port;

        return is_numeric($configured) && (int) $configured >= 1 && (int) $configured <= 65535
            ? (int) $configured
            : (int) config('infrastructure.pmta_admin_port', 1213);
    }
}
