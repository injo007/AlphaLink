<?php

namespace App\Services\Campaigns;

use App\Jobs\ProcessCampaignSendRun;
use App\Models\CampaignSendRun;
use App\Models\ManagedServer;
use App\Models\ManagedServerIp;
use App\Models\ManagedServerMta;
use App\Models\PmtaSmtpConfig;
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
        bool $dispatchContinuation = true,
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
            return $this->triggerFailover($run, $domain, $errorText, $server, $dispatchContinuation);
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
        bool $dispatchContinuation = true,
    ): array {
        $domain = strtolower(trim($domain));

        // 1. PURGE in-flight spool messages in PMTA if configured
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

        // 2. REMOVE DOMAIN / VMTA from active placeholder & routing pool without pausing while healthy routes remain
        $disabledDomains = $this->getDisabledDomains($run);
        if ($domain !== '' && ! in_array($domain, $disabledDomains, true)) {
            $disabledDomains[] = $domain;
        }

        $options = $run->execution_options ?? [];
        $options['disabled_domains'] = $disabledDomains;
        $removalSummary = $this->recordDomainRemovalOverrides($run, $domain, $options);

        $allConfiguredDomains = $this->extractConfiguredDomains($run);
        $remainingDomains = array_values(array_diff($allConfiguredDomains, $disabledDomains));
        $remainingCount = count($remainingDomains);
        $hasSelectedRoutes = ! $removalSummary['had_ip_ids'] || count($removalSummary['remaining_ip_ids']) > 0;
        $canContinue = $remainingCount > 0 && $hasSelectedRoutes;

        // 3. LOG EVENT
        $events = $this->getFailoverEvents($run);
        $removedIpCount = count($removalSummary['removed_ip_ids']);
        $event = [
            'id' => (string) Str::uuid(),
            'timestamp' => now()->toIso8601String(),
            'domain' => $domain,
            'server_name' => $server?->name ?? 'Configured Server',
            'server_ip' => $server?->ip_address ?? '',
            'error_sample' => Str::limit($errorText, 200),
            'purged_spool' => $purgedSpool,
            'removed_ip_ids' => $removalSummary['removed_ip_ids'],
            'remaining_domains' => $remainingDomains,
            'remaining_count' => $remainingCount,
            'action' => 'domain_removed',
            'message' => "Deferred threshold reached for {$domain}. PMTA queue purged: ".($purgedSpool ? 'Yes' : 'No').". Removed {$removedIpCount} route(s) and matching placeholders. Remaining active domains: {$remainingCount}.",
        ];
        array_unshift($events, $event);

        $options['failover_events'] = array_slice($events, 0, 50); // Keep last 50 events
        $run->execution_options = $options;
        $run->save();

        // 4. KEEP RUNNING with healthy domains, or PAUSE if none remain / operator paused
        $manualPause = (bool) data_get($run->fresh()->execution_options, 'operator_paused', false);
        if ($canContinue && ! $manualPause) {
            if ($run->state === 'paused') {
                $run->update(['state' => 'running']);
            }
            if ($dispatchContinuation) {
                ProcessCampaignSendRun::dispatch($run->getKey());
            }
            $action = 'resumed_with_remaining';
            $msg = "Domain {$domain} removed from rotation. Send continuing with {$remainingCount} healthy domains.";
        } else {
            $run->update(['state' => $manualPause ? 'paused' : 'ended']);
            $action = $manualPause ? 'paused_by_operator' : 'ended_all_disabled';
            $msg = $manualPause
                ? 'A routing issue was recorded while the operator pause was active. The campaign remains paused.'
                : 'All configured domains have been deferred. Campaign send ended by Circuit Breaker.';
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
        unset(
            $options['failover_removed_ip_ids'][$domain],
            $options['failover_removed_placeholders'][$domain],
            $options['failover_removed_setup_domain'][$domain],
        );
        if (isset($options['pmta_recent_bounces']) && is_array($options['pmta_recent_bounces'])) {
            $options['pmta_recent_bounces'] = array_values(array_filter(
                $options['pmta_recent_bounces'],
                fn ($b): bool => $this->normalizeDomain((string) ($b['vmta'] ?? '')) !== $domain,
            ));
        }
        $options['disabled_domains'] = $disabledDomains;
        $options['domain_error_counts'] = $errorCounts;
        $options['failover_events'] = array_slice($events, 0, 50);
        $run->execution_options = $options;
        $run->save();

        if (in_array($run->state, ['paused', 'ended'], true) && ! (bool) data_get($run->execution_options, 'operator_paused', false)) {
            $run->update(['state' => 'running']);
            ProcessCampaignSendRun::dispatch($run->getKey());
        }

        return ['restored' => true, 'message' => "Domain {$domain} restored to rotation."];
    }

    /**
     * Restore all disabled domains back into rotation.
     *
     * @return array{restored_count: int, message: string}
     */
    public function restoreAllDomains(CampaignSendRun $run): array
    {
        $disabledDomains = $this->getDisabledDomains($run);
        if ($disabledDomains === []) {
            return ['restored_count' => 0, 'message' => 'No disabled domains to restore.'];
        }

        $restoredCount = count($disabledDomains);
        $options = $run->execution_options ?? [];
        $options['disabled_domains'] = [];
        $options['domain_error_counts'] = [];
        $options['pmta_recent_bounces'] = [];
        $options['pmta_bounced_count'] = 0;
        unset(
            $options['failover_removed_ip_ids'],
            $options['failover_removed_placeholders'],
            $options['failover_removed_setup_domain'],
        );

        $events = $this->getFailoverEvents($run);
        array_unshift($events, [
            'id' => (string) Str::uuid(),
            'timestamp' => now()->toIso8601String(),
            'domain' => implode(', ', $disabledDomains),
            'server_name' => 'Operator',
            'server_ip' => '',
            'error_sample' => 'Bulk operator restore',
            'purged_spool' => false,
            'remaining_domains' => $this->extractConfiguredDomains($run),
            'remaining_count' => count($this->extractConfiguredDomains($run)),
            'action' => 'bulk_restored',
            'message' => "Restored {$restoredCount} domain(s) to rotation by operator.",
        ]);
        $options['failover_events'] = array_slice($events, 0, 50);

        $run->execution_options = $options;
        $run->save();

        if (in_array($run->state, ['paused', 'ended'], true) && ! (bool) data_get($run->execution_options, 'operator_paused', false)) {
            $run->update(['state' => 'running']);
            ProcessCampaignSendRun::dispatch($run->getKey());
        }

        return ['restored_count' => $restoredCount, 'message' => "Restored {$restoredCount} domain(s) to rotation."];
    }

    /**
     * Clear failover log events from the send run's live telemetry.
     */
    public function clearEvents(CampaignSendRun $run): void
    {
        $options = $run->execution_options ?? [];
        $options['failover_events'] = [];
        $run->execution_options = $options;
        $run->save();
    }

    /**
     * Inspect PMTA queues on campaign servers for deferral/limitation errors.
     *
     * @return list<array{domain: string, queue: string, error: string, count: int}>
     */
    public function inspectPmtaQueues(CampaignSendRun $run, bool $dispatchContinuation = true): array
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
                                $this->recordAttemptError($run, $targetKey, $qError, $server, $qCount, $dispatchContinuation);
                            }
                        }
                    }
                }

                // 2. Inspect PMTA live accounting bounce/transient CSV files via /logs + /getFile
                $detected = array_merge($detected, $this->inspectPmtaAccountingLogs($run, $server, $endpoint, $httpOptions, $dispatchContinuation));
            } catch (Throwable $e) {
                Log::warning("PMTA queue inspection warning on {$server->name}: ".$e->getMessage());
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
        bool $dispatchContinuation = true,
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
        $options['pmta_bounced_count'] = (int) ($options['pmta_bounced_count'] ?? 0) + count($newEntries);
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
                $this->recordAttemptError($run, $entry['vmta'], $entry['error'], $server, 1, $dispatchContinuation);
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

    /**
     * Apply active failover domain/VMTA/placeholder removals onto a campaign's
     * send_setup array for UI display (Edit Campaign) and send execution.
     *
     * @param  array<string, mixed>  $setup
     * @return array<string, mixed>
     */
    public function applyFailoverOverridesToSetup(CampaignSendRun $run, array $setup): array
    {
        $disabledTargets = $this->getDisabledDomains($run);
        if ($disabledTargets === []) {
            return $setup;
        }

        $placeholderTargets = $this->disabledPlaceholderDomains($run, $setup);
        $routeMeta = $this->resolveRouteMetaByChoiceId($run, $setup);
        $removedIpIdsByTarget = (array) data_get($run->execution_options, 'failover_removed_ip_ids', []);
        $explicitlyRemovedIds = [];
        foreach ($disabledTargets as $target) {
            foreach ((array) ($removedIpIdsByTarget[$target] ?? []) as $id) {
                $explicitlyRemovedIds[(string) $id] = true;
            }
        }

        $removedIndices = [];
        $originalIpCount = 0;
        if (isset($setup['ip_ids']) && is_array($setup['ip_ids'])) {
            $originalIpIds = array_values($setup['ip_ids']);
            $originalIpCount = count($originalIpIds);
            $remainingIpIds = [];
            foreach ($originalIpIds as $index => $choiceId) {
                $idStr = (string) $choiceId;
                if (isset($explicitlyRemovedIds[$idStr])) {
                    $removedIndices[$index] = true;

                    continue;
                }
                $meta = $routeMeta[$idStr] ?? null;
                if ($meta !== null && $this->routeMetaMatchesTargets($meta, $disabledTargets)) {
                    $removedIndices[$index] = true;

                    continue;
                }
                $remainingIpIds[] = $choiceId;
            }
            $setup['ip_ids'] = array_values($remainingIpIds);
        }

        if (isset($setup['placeholders']) && is_array($setup['placeholders'])) {
            foreach ($setup['placeholders'] as $rowIndex => $row) {
                if (! is_array($row) || ! is_array($row['data'] ?? null)) {
                    continue;
                }
                $lines = array_values($row['data']);
                $positionalMatch = $originalIpCount > 0 && count($lines) === $originalIpCount && $removedIndices !== [];
                $keptLines = [];
                foreach ($lines as $lineIndex => $line) {
                    if ($positionalMatch && isset($removedIndices[$lineIndex])) {
                        continue;
                    }
                    if ($placeholderTargets !== [] && $this->matchesAnyLineDomain((string) $line, $placeholderTargets)) {
                        continue;
                    }
                    $keptLines[] = $line;
                }
                $setup['placeholders'][$rowIndex]['data'] = $keptLines;
            }
        }

        if (isset($setup['placeholder_inputs']) && is_array($setup['placeholder_inputs'])) {
            foreach ($setup['placeholder_inputs'] as $rowIndex => $row) {
                if (! is_array($row) || ! is_string($row['data_text'] ?? null)) {
                    continue;
                }
                $lines = array_values(array_filter(
                    preg_split('/\r\n|\r|\n/', $row['data_text']) ?: [],
                    static fn (string $line): bool => trim($line) !== '',
                ));
                $positionalMatch = $originalIpCount > 0 && count($lines) === $originalIpCount && $removedIndices !== [];
                $kept = [];
                foreach ($lines as $lineIndex => $line) {
                    if ($positionalMatch && isset($removedIndices[$lineIndex])) {
                        continue;
                    }
                    if ($placeholderTargets !== [] && $this->matchesAnyLineDomain($line, $placeholderTargets)) {
                        continue;
                    }
                    $kept[] = $line;
                }
                $setup['placeholder_inputs'][$rowIndex]['data_text'] = implode("\n", $kept);
            }
        }

        $currentSetupDomain = $this->normalizeDomain((string) ($setup['domain'] ?? ''));
        if ($currentSetupDomain !== '' && $this->matchesAnyDomain($currentSetupDomain, $placeholderTargets)) {
            $fallbackDomain = '';
            foreach ((array) ($setup['ip_ids'] ?? []) as $remainingId) {
                $candidate = $routeMeta[(string) $remainingId]['domain'] ?? '';
                if ($candidate !== '') {
                    $fallbackDomain = $candidate;
                    break;
                }
            }
            $setup['domain'] = $fallbackDomain;
        }

        return $setup;
    }

    /**
     * Resolve all domains that should be removed from placeholders for this run,
     * including domains belonging to disabled VMTA names (e.g. `v_1`).
     *
     * @param  array<string, mixed>  $setup
     * @return list<string>
     */
    public function disabledPlaceholderDomains(CampaignSendRun $run, array $setup = []): array
    {
        $disabledTargets = $this->getDisabledDomains($run);
        if ($disabledTargets === []) {
            return [];
        }

        if ($setup === []) {
            $setup = (array) ($run->revision?->payload['send_setup'] ?? []);
        }

        $domains = $disabledTargets;
        $routeMeta = $this->resolveRouteMetaByChoiceId($run, $setup);
        foreach ($routeMeta as $meta) {
            if ($this->routeMetaMatchesTargets($meta, $disabledTargets) && $meta['domain'] !== '') {
                $domains[] = $meta['domain'];
            }
        }

        return array_values(array_unique(array_filter($domains)));
    }

    /**
     * @param  array<string, mixed>  $executionOptions
     * @return array{had_ip_ids: bool, removed_ip_ids: list<string>, remaining_ip_ids: list<string>}
     */
    private function recordDomainRemovalOverrides(CampaignSendRun $run, string $target, array &$executionOptions): array
    {
        $run->loadMissing(['campaign', 'revision']);
        $revision = $run->revision ?? $run->campaign?->latestRevision;
        $payload = is_array($revision?->payload) ? $revision->payload : [];
        $setup = is_array($payload['send_setup'] ?? null) ? $payload['send_setup'] : [];
        $originalIpIds = array_values(array_map('strval', (array) ($setup['ip_ids'] ?? [])));
        $hadIpIds = $originalIpIds !== [];

        $routeMeta = $this->resolveRouteMetaByChoiceId($run, $setup);
        $disabledTargets = array_values(array_unique(array_filter([
            ...array_map('strtolower', (array) ($executionOptions['disabled_domains'] ?? [])),
            $target,
        ])));

        $removedForThisTarget = [];
        $remainingIpIds = [];
        $matchedDomains = [$target];

        foreach ($originalIpIds as $choiceId) {
            $meta = $routeMeta[$choiceId] ?? null;
            if ($meta !== null && $this->routeMetaMatchesTargets($meta, [$target])) {
                $removedForThisTarget[] = $choiceId;
                if ($meta['domain'] !== '') {
                    $matchedDomains[] = $meta['domain'];
                }
            } elseif ($meta !== null && $this->routeMetaMatchesTargets($meta, $disabledTargets)) {
                // Already removed by an earlier failover event
            } else {
                $remainingIpIds[] = $choiceId;
            }
        }

        $matchedDomains = array_values(array_unique(array_filter($matchedDomains)));
        $removedPlaceholders = [];
        if (isset($setup['placeholders']) && is_array($setup['placeholders'])) {
            foreach ($setup['placeholders'] as $rowIndex => $row) {
                if (! is_array($row) || ! is_array($row['data'] ?? null)) {
                    continue;
                }
                $removedLines = array_values(array_filter(
                    array_map('strval', $row['data']),
                    fn (string $line): bool => $this->matchesAnyLineDomain($line, $matchedDomains),
                ));
                if ($removedLines !== []) {
                    $removedPlaceholders[(string) $rowIndex] = $removedLines;
                }
            }
        }

        if ($removedForThisTarget !== []) {
            $executionOptions['failover_removed_ip_ids'][$target] = $removedForThisTarget;
        }
        if ($removedPlaceholders !== []) {
            $executionOptions['failover_removed_placeholders'][$target] = $removedPlaceholders;
        }

        return [
            'had_ip_ids' => $hadIpIds,
            'removed_ip_ids' => $removedForThisTarget,
            'remaining_ip_ids' => $remainingIpIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $setup
     * @return array<string, array{domain: string, name: string, username: string}>
     */
    private function resolveRouteMetaByChoiceId(CampaignSendRun $run, array $setup): array
    {
        $route = (string) ($setup['route_option'] ?? '');
        $ipIds = array_values(array_unique(array_map('strval', (array) ($setup['ip_ids'] ?? []))));
        if ($ipIds === [] || ! in_array($route, ['vmta', 'ip', 'smtp'], true)) {
            return [];
        }

        $numericIds = array_values(array_map('intval', array_filter($ipIds, static fn (string $id): bool => ctype_digit($id))));
        $meta = [];

        if ($route === 'vmta' && $numericIds !== []) {
            $mtas = ManagedServerMta::query()
                ->where('workspace_id', $run->workspace_id)
                ->whereIn('id', $numericIds)
                ->with('virtualMta:id,domain,name')
                ->get(['id', 'dns', 'name', 'username', 'pmta_virtual_mta_id']);
            foreach ($mtas as $mta) {
                $meta[(string) $mta->getKey()] = [
                    'domain' => $this->normalizeDomain((string) ($mta->virtualMta?->domain ?: $mta->dns)),
                    'name' => strtolower(trim((string) ($mta->name ?: $mta->virtualMta?->name))),
                    'username' => strtolower(trim((string) $mta->username)),
                ];
            }
        } elseif ($route === 'ip' && $numericIds !== []) {
            $ips = ManagedServerIp::query()
                ->where('workspace_id', $run->workspace_id)
                ->whereIn('id', $numericIds)
                ->with('domain:id,name')
                ->get(['id', 'dns', 'ip', 'sending_domain_id']);
            foreach ($ips as $ip) {
                $meta[(string) $ip->getKey()] = [
                    'domain' => $this->normalizeDomain((string) ($ip->dns ?: $ip->domain?->name)),
                    'name' => strtolower(trim((string) $ip->ip)),
                    'username' => '',
                ];
            }
        } elseif ($route === 'smtp') {
            $pmtaSmtpIds = [];
            foreach ($ipIds as $id) {
                if (preg_match('/\Apmta-smtp:([1-9][0-9]*)\z/', $id, $matches) === 1) {
                    $pmtaSmtpIds[] = (int) $matches[1];
                }
            }
            if ($pmtaSmtpIds !== []) {
                $configs = PmtaSmtpConfig::query()
                    ->where('workspace_id', $run->workspace_id)
                    ->whereIn('id', $pmtaSmtpIds)
                    ->get(['id', 'dns', 'username']);
                foreach ($configs as $config) {
                    $meta['pmta-smtp:'.$config->getKey()] = [
                        'domain' => $this->normalizeDomain((string) $config->dns),
                        'name' => strtolower(trim((string) $config->username)),
                        'username' => strtolower(trim((string) $config->username)),
                    ];
                }
            }
            if ($numericIds !== []) {
                $mtas = ManagedServerMta::query()
                    ->where('workspace_id', $run->workspace_id)
                    ->whereIn('id', $numericIds)
                    ->get(['id', 'dns', 'name', 'username']);
                foreach ($mtas as $mta) {
                    $meta[(string) $mta->getKey()] = [
                        'domain' => $this->normalizeDomain((string) $mta->dns),
                        'name' => strtolower(trim((string) ($mta->name ?: $mta->username))),
                        'username' => strtolower(trim((string) $mta->username)),
                    ];
                }
            }
        }

        return $meta;
    }

    /**
     * @param  array{domain: string, name: string, username: string}  $meta
     * @param  list<string>  $targets
     */
    private function routeMetaMatchesTargets(array $meta, array $targets): bool
    {
        foreach ($targets as $rawTarget) {
            $target = $this->normalizeDomain($rawTarget);
            if ($target === '') {
                continue;
            }
            if ($meta['domain'] !== '' && $this->domainMatchesTarget($meta['domain'], $target)) {
                return true;
            }
            if ($meta['name'] !== '' && $meta['name'] === $target) {
                return true;
            }
            if ($meta['username'] !== '' && $meta['username'] === $target) {
                return true;
            }
        }

        return false;
    }

    private function normalizeDomain(string $domain): string
    {
        return strtolower(rtrim(trim($domain), '.'));
    }

    private function domainMatchesTarget(string $candidateDomain, string $targetDomain): bool
    {
        $candidate = $this->normalizeDomain($candidateDomain);
        $target = $this->normalizeDomain($targetDomain);

        return $candidate !== '' && $target !== '' && ($candidate === $target || str_ends_with($candidate, '.'.$target));
    }

    public function lineMatchesDomain(string $line, string $targetDomain): bool
    {
        $target = $this->normalizeDomain($targetDomain);
        $trimmed = strtolower(trim($line));
        if ($target === '' || $trimmed === '') {
            return false;
        }
        if ($this->domainMatchesTarget($trimmed, $target)) {
            return true;
        }
        if (str_contains($trimmed, '@')) {
            $host = trim((string) substr($trimmed, strrpos($trimmed, '@') + 1), " \t\n\r\0\x0B<>");
            if ($this->domainMatchesTarget($host, $target)) {
                return true;
            }
        }
        if (preg_match('/\Ahttps?:\/\//i', $trimmed) === 1) {
            $host = (string) parse_url($trimmed, PHP_URL_HOST);
            if ($this->domainMatchesTarget($host, $target)) {
                return true;
            }
        } elseif (! str_contains($trimmed, ' ')) {
            $host = (string) parse_url('http://'.$trimmed, PHP_URL_HOST);
            if ($this->domainMatchesTarget($host, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $targets
     */
    private function matchesAnyDomain(string $candidateDomain, array $targets): bool
    {
        foreach ($targets as $target) {
            if ($this->domainMatchesTarget($candidateDomain, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $targets
     */
    private function matchesAnyLineDomain(string $line, array $targets): bool
    {
        foreach ($targets as $target) {
            if ($this->lineMatchesDomain($line, $target)) {
                return true;
            }
        }

        return false;
    }

    private function resolvePmtaAdminPort(CampaignSendRun $run): int
    {
        $configured = $run->workspace?->infrastructureSettings?->pmta_admin_port;

        return is_numeric($configured) && (int) $configured >= 1 && (int) $configured <= 65535
            ? (int) $configured
            : (int) config('infrastructure.pmta_admin_port', 1213);
    }
}
