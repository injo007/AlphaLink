<?php

namespace App\Services\Infrastructure;

use App\Models\DomainProvider;
use App\Models\SendingDomain;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;
use Throwable;

/** Sends the same replacement record sets as AlphaLink Namecheap and GoDaddy adapters. */
class AlphaLinkRegistrarChangeDomainDnsRecordWriter implements AlphaLinkAssignmentDnsRecordWriter, AlphaLinkBulkInstallDomainDnsRecordWriter, AlphaLinkChangeDomainDnsRecordWriter, AlphaLinkDomainRecordsHostWriter
{
    private const ALLOWED_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'SOA', 'SRV', 'TXT'];

    public function __construct(
        private readonly CloudflareDnsApi $cloudflareDnsApi,
        private readonly DynadotDnsApi $dynadotDnsApi = new DynadotDnsApi,
    ) {}

    public function isDomainAvailable(SendingDomain $domain): bool
    {
        foreach ($this->candidateProvidersFor($domain) as $provider) {
            if ($this->providerHasDomain($provider, $domain)) {
                return true;
            }
        }

        return false;
    }

    public function isAssignmentDomainAvailable(SendingDomain $domain): bool
    {
        foreach ($this->candidateProvidersFor($domain) as $provider) {
            $type = strtolower((string) $provider->type);
            if ($type === 'cloudflare') {
                try {
                    $savedZoneId = $this->isPrimaryProvider($provider, $domain) ? $this->cloudflareSavedZoneId($domain) : null;
                    $this->cloudflareDnsApi->zoneForManagedHostname($provider, (string) $domain->name, $savedZoneId);

                    return true;
                } catch (Throwable) {
                    continue;
                }
            }

            if ($type === 'godaddy' && $this->goDaddyDomainFor($provider, (string) $domain->name) !== null) {
                return true;
            }

            if ($type === 'dynadot' && $this->dynadotDnsApi->resolveDomainForHostname($provider, (string) $domain->name) !== null) {
                return true;
            }
        }

        return false;
    }

    public function cleanDomainRecords(SendingDomain $domain): bool
    {
        foreach ($this->candidateProvidersFor($domain) as $provider) {
            $type = strtolower((string) $provider->type);
            if ($type === 'cloudflare') {
                if (! $this->hasCloudflareZone($provider, $domain, $this->isPrimaryProvider($provider, $domain))) {
                    continue;
                }

                $savedZoneId = $this->isPrimaryProvider($provider, $domain) ? $this->cloudflareSavedZoneId($domain) : null;
                $zoneId = $this->cloudflareDnsApi->zoneIdForExactDomain($provider, (string) $domain->name, $savedZoneId);
                $this->cloudflareDnsApi->purgeZoneDnsRecords($provider, $zoneId, (string) $domain->name);

                return true;
            }

            if ($type === 'godaddy' && $this->hasGoDaddyDomain($provider, (string) $domain->name)) {
                return $this->cleanGoDaddyHosts($provider, (string) $domain->name);
            }

            if ($type === 'dynadot' && $this->dynadotDnsApi->hasDomain($provider, (string) $domain->name)) {
                return $this->dynadotDnsApi->setDns2($provider, (string) $domain->name, []);
            }

            if ($type === 'namecheap' && $this->hasNamecheapDomain($provider, (string) $domain->name)) {
                return $this->setNamecheapHosts($provider, (string) $domain->name, []);
            }
        }

        return false;
    }

    public function setHosts(SendingDomain $domain, array $records): bool
    {
        if ($domain->domains_provider_id === null && $records === []) {
            return false;
        }

        $candidates = $this->candidateProvidersFor($domain);
        if ($candidates === []) {
            return false;
        }

        if (count($candidates) === 1 && $this->isPrimaryProvider($candidates[0], $domain)) {
            $provider = $candidates[0];
            if (strtolower((string) $provider->type) === 'cloudflare') {
                $zoneId = $this->cloudflareDnsApi->zoneIdForExactDomain(
                    $provider,
                    (string) $domain->name,
                    $this->cloudflareSavedZoneId($domain),
                );

                return $this->cloudflareDnsApi->synchronizeInstallerRecords($provider, $zoneId, (string) $domain->name, $records);
            }

            return $this->setHostsWithProvider($provider, $domain->name, $records, (string) $domain->provider_domain_id);
        }

        $primaryCloudflareException = null;
        foreach ($candidates as $provider) {
            $isPrimary = $this->isPrimaryProvider($provider, $domain);
            $type = strtolower((string) $provider->type);

            if ($type === 'cloudflare') {
                try {
                    $savedZoneId = $isPrimary ? $this->cloudflareSavedZoneId($domain) : null;
                    $zoneId = $this->cloudflareDnsApi->zoneIdForExactDomain($provider, (string) $domain->name, $savedZoneId);
                    if ($this->cloudflareDnsApi->synchronizeInstallerRecords($provider, $zoneId, (string) $domain->name, $records)) {
                        return true;
                    }
                } catch (CloudflareDnsApiException $exception) {
                    if ($isPrimary) {
                        $primaryCloudflareException = $exception;
                    }
                } catch (Throwable) {
                    // Try the next saved authenticated registry.
                }

                continue;
            }

            if (! $this->providerHasDomain($provider, $domain)) {
                continue;
            }

            if ($this->setHostsWithProvider($provider, $domain->name, $records, $isPrimary ? (string) $domain->provider_domain_id : '')) {
                return true;
            }
        }

        if ($primaryCloudflareException instanceof CloudflareDnsApiException) {
            throw $primaryCloudflareException;
        }

        return false;
    }

    public function setAssignmentHosts(SendingDomain $domain, array $records): bool
    {
        $candidates = $this->candidateProvidersFor($domain);
        if ($candidates === []) {
            return false;
        }

        $domainName = strtolower(rtrim(trim((string) $domain->name), '.'));
        $primaryException = null;
        $hasSupportedProvider = false;

        foreach ($candidates as $provider) {
            $isPrimary = $this->isPrimaryProvider($provider, $domain);
            $type = strtolower((string) $provider->type);

            if ($type === 'cloudflare') {
                $hasSupportedProvider = true;
                try {
                    $savedZoneId = $isPrimary ? $this->cloudflareSavedZoneId($domain) : null;
                    $zone = $this->cloudflareDnsApi->zoneForManagedHostname($provider, $domainName, $savedZoneId);
                    $fqdnRecords = array_map(static function (array $record) use ($domainName): array {
                        $host = strtolower(rtrim(trim((string) $record['host']), '.'));
                        $record['host'] = $host === '@' ? $domainName : $host.'.'.$domainName;

                        return $record;
                    }, $records);

                    if ($this->cloudflareDnsApi->ensureAssignmentRecords($provider, $zone['id'], $zone['name'], $fqdnRecords)) {
                        return true;
                    }
                } catch (Throwable $exception) {
                    if ($isPrimary || count($candidates) === 1) {
                        $primaryException = $exception;
                    }
                }

                continue;
            }

            if ($type === 'godaddy') {
                $goDaddyDomain = $this->goDaddyDomainFor($provider, $domainName);
                if ($goDaddyDomain === null) {
                    continue;
                }
                $hasSupportedProvider = true;
                try {
                    if ($this->setGoDaddyAssignmentHosts($provider, $goDaddyDomain, $domainName, $records)) {
                        return true;
                    }
                } catch (Throwable $exception) {
                    if ($isPrimary || count($candidates) === 1) {
                        $primaryException = $exception;
                    }
                }

                continue;
            }

            if ($type === 'dynadot') {
                $dynadotDomain = $this->dynadotDnsApi->resolveDomainForHostname($provider, $domainName);
                if ($dynadotDomain === null) {
                    continue;
                }
                $hasSupportedProvider = true;
                try {
                    if ($this->dynadotDnsApi->ensureAssignmentRecords($provider, $dynadotDomain, $domainName, $records)) {
                        return true;
                    }
                } catch (Throwable $exception) {
                    if ($isPrimary || count($candidates) === 1) {
                        $primaryException = $exception;
                    }
                }
            }
        }

        if ($primaryException instanceof Throwable) {
            throw $primaryException;
        }

        if (! $hasSupportedProvider) {
            throw new \RuntimeException('Non-destructive multi-domain DNS provisioning is unavailable for the selected provider.');
        }

        return false;
    }

    /** @param list<array{host: string, address: string, type: string, ttl: string}> $records */
    public function setDomainRecordsHosts(SendingDomain $domain, array $records): bool
    {
        if (! $domain->is_our) {
            return false;
        }

        $provider = $this->providerFor($domain);
        if (! $provider instanceof DomainProvider) {
            return false;
        }

        return $this->setHostsWithProvider($provider, $domain->name, $records, (string) $domain->provider_domain_id);
    }

    private function providerFor(SendingDomain $domain): ?DomainProvider
    {
        return DomainProvider::query()
            ->whereKey($domain->domains_provider_id)
            ->where(fn ($query) => $query->whereNull('workspace_id')->orWhere('workspace_id', $domain->workspace_id))
            ->first();
    }

    /** @return list<DomainProvider> */
    private function candidateProvidersFor(SendingDomain $domain): array
    {
        $candidates = [];
        $seenIds = [];

        $allActive = DomainProvider::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('workspace_id')->orWhere('workspace_id', $domain->workspace_id))
            ->orderByRaw("CASE LOWER(type) WHEN 'cloudflare' THEN 0 WHEN 'godaddy' THEN 1 WHEN 'dynadot' THEN 2 WHEN 'namecheap' THEN 3 ELSE 4 END")
            ->orderBy('id')
            ->get();

        $primary = $domain->domains_provider_id !== null ? $this->providerFor($domain) : null;

        // Always check Cloudflare first (preferring the domain's linked Cloudflare provider if set).
        if ($primary instanceof DomainProvider && $primary->is_active && strtolower((string) $primary->type) === 'cloudflare') {
            $candidates[] = $primary;
            $seenIds[(string) $primary->getKey()] = true;
        }
        foreach ($allActive as $provider) {
            if (strtolower((string) $provider->type) !== 'cloudflare') {
                continue;
            }
            $key = (string) $provider->getKey();
            if (! isset($seenIds[$key])) {
                $candidates[] = $provider;
                $seenIds[$key] = true;
            }
        }

        // Next check the domain's linked non-Cloudflare provider, then all remaining active registries.
        if ($primary instanceof DomainProvider && $primary->is_active) {
            $key = (string) $primary->getKey();
            if (! isset($seenIds[$key])) {
                $candidates[] = $primary;
                $seenIds[$key] = true;
            }
        }
        foreach ($allActive as $provider) {
            $key = (string) $provider->getKey();
            if (! isset($seenIds[$key])) {
                $candidates[] = $provider;
                $seenIds[$key] = true;
            }
        }

        return $candidates;
    }

    private function isPrimaryProvider(DomainProvider $provider, SendingDomain $domain): bool
    {
        return $domain->domains_provider_id !== null
            && (string) $provider->getKey() === (string) $domain->domains_provider_id;
    }

    private function cloudflareSavedZoneId(SendingDomain $domain): ?string
    {
        $saved = trim((string) $domain->provider_domain_id);

        return preg_match('/\A[a-f0-9]{32}\z/i', $saved) === 1 ? $saved : null;
    }

    private function providerHasDomain(DomainProvider $provider, SendingDomain $domain): bool
    {
        if (! $provider->is_active) {
            return false;
        }

        return match (strtolower((string) $provider->type)) {
            'cloudflare' => $this->hasCloudflareZone($provider, $domain, $this->isPrimaryProvider($provider, $domain)),
            'namecheap' => $this->hasNamecheapDomain($provider, (string) $domain->name),
            'godaddy' => $this->hasGoDaddyDomain($provider, (string) $domain->name),
            'dynadot' => $this->dynadotDnsApi->hasDomain($provider, (string) $domain->name),
            default => false,
        };
    }

    private function hasCloudflareZone(DomainProvider $provider, SendingDomain $domain, bool $useSavedZoneId = true): bool
    {
        try {
            $this->cloudflareDnsApi->zoneIdForExactDomain(
                $provider,
                (string) $domain->name,
                $useSavedZoneId ? $this->cloudflareSavedZoneId($domain) : null,
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function hasNamecheapDomain(DomainProvider $provider, string $domain): bool
    {
        if (mb_strlen((string) $provider->username) < 4 || mb_strlen((string) $provider->api_key) < 4) {
            return false;
        }

        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return false;
        }

        $sld = array_shift($labels);
        try {
            $response = Http::asForm()->timeout(10)->retry(1)->post('https://api.namecheap.com/xml.response', [
                'ApiUser' => $provider->username,
                'ApiKey' => $provider->api_key,
                'UserName' => $provider->username,
                'ClientIP' => request()->ip() ?: '127.0.0.1',
                'Command' => 'namecheap.domains.getInfo',
                'SLD' => $sld,
                'TLD' => implode('.', $labels),
            ]);
            if (! $response->successful()) {
                return false;
            }

            $previous = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($response->body(), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return $xml instanceof SimpleXMLElement
                && strtolower((string) $xml['Status']) === 'ok'
                && isset($xml->CommandResponse->DomainGetInfoResult);
        } catch (Throwable) {
            return false;
        }
    }

    private function goDaddyDomainFor(DomainProvider $provider, string $hostname): ?string
    {
        $hostname = strtolower(rtrim(trim($hostname), '.'));
        if ($hostname === '' || ! str_contains($hostname, '.')) {
            return null;
        }

        $labels = explode('.', $hostname);
        while (count($labels) >= 2) {
            $candidate = implode('.', $labels);
            if ($this->hasGoDaddyDomain($provider, $candidate)) {
                return $candidate;
            }
            array_shift($labels);
        }

        return null;
    }

    /** @param list<array{host: string, address: string, type: string, ttl: string}> $records */
    private function setGoDaddyAssignmentHosts(
        DomainProvider $provider,
        string $goDaddyDomain,
        string $domainName,
        array $records,
    ): bool {
        $apiKey = trim((string) $provider->api_key);
        $apiSecret = trim((string) $provider->api_secret);
        $goDaddyDomain = strtolower(rtrim(trim($goDaddyDomain), '.'));
        $domainName = strtolower(rtrim(trim($domainName), '.'));
        if (mb_strlen($apiKey) < 4 || mb_strlen($apiSecret) < 4 || $goDaddyDomain === '') {
            return false;
        }

        $groups = [];
        $seen = [];
        foreach ($this->filterRecords($records) as $record) {
            $type = strtoupper(trim((string) $record['type']));
            if (! in_array($type, ['A', 'AAAA', 'MX', 'TXT'], true)) {
                continue;
            }
            $host = strtolower(rtrim(trim((string) $record['host']), '.'));
            $fqdn = $host === '@'
                ? $domainName
                : (($host === $domainName || str_ends_with($host, '.'.$domainName)) ? $host : $host.'.'.$domainName);
            if ($fqdn === $goDaddyDomain) {
                $name = '@';
            } elseif (str_ends_with($fqdn, '.'.$goDaddyDomain)) {
                $name = substr($fqdn, 0, -strlen('.'.$goDaddyDomain));
            } else {
                continue;
            }

            $data = trim((string) $record['address']);
            $dedupeKey = $type.'|'.$name.'|'.$data;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $groups[$type.'|'.$name][] = [
                'data' => $data,
                'ttl' => max((int) $record['ttl'], 600),
                ...($type === 'MX' ? ['priority' => 10] : []),
            ];
        }

        if ($groups === []) {
            return true;
        }

        $request = Http::baseUrl('https://api.godaddy.com/')
            ->acceptJson()
            ->timeout(60)
            ->retry(2)
            ->withHeaders(['Authorization' => "sso-key {$apiKey}:{$apiSecret}"]);

        foreach ($groups as $key => $entries) {
            [$type, $name] = explode('|', $key, 2);
            $payload = $entries;

            if ($type === 'TXT') {
                $existingResponse = $request->get('v1/domains/'.rawurlencode($goDaddyDomain).'/records/TXT/'.rawurlencode($name));
                if ($existingResponse->successful() && is_array($existingResponse->json())) {
                    $preserved = [];
                    $seenTxt = [];
                    foreach ($entries as $entry) {
                        $seenTxt[$entry['data']] = true;
                    }
                    foreach ($existingResponse->json() as $existing) {
                        if (! is_array($existing)) {
                            continue;
                        }
                        $existingData = trim((string) ($existing['data'] ?? ''));
                        if ($existingData === '' || $this->isManagedEmailAuthTxt($existingData) || isset($seenTxt[$existingData])) {
                            continue;
                        }
                        $seenTxt[$existingData] = true;
                        $preserved[] = [
                            'data' => $existingData,
                            'ttl' => max((int) ($existing['ttl'] ?? 600), 600),
                        ];
                    }
                    $payload = array_merge($preserved, $entries);
                }
            }

            $response = $request->put(
                'v1/domains/'.rawurlencode($goDaddyDomain).'/records/'.rawurlencode($type).'/'.rawurlencode($name),
                $payload,
            );
            if (! $response->successful()) {
                throw new \RuntimeException('GoDaddy rejected DNS update for '.$name.'.'.$goDaddyDomain.' ('.$type.', HTTP '.$response->status().').');
            }
        }

        return true;
    }

    private function hasGoDaddyDomain(DomainProvider $provider, string $domain): bool
    {
        $apiKey = trim((string) $provider->api_key);
        $apiSecret = trim((string) $provider->api_secret);
        $domain = trim($domain);
        if (mb_strlen($apiKey) < 4 || mb_strlen($apiSecret) < 4 || $domain === '') {
            return false;
        }

        try {
            return Http::baseUrl('https://api.godaddy.com/')
                ->acceptJson()
                ->timeout(10)
                ->retry(1)
                ->withHeaders(['Authorization' => "sso-key {$apiKey}:{$apiSecret}"])
                ->get('v1/domains/'.rawurlencode($domain))
                ->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /** @param list<array{host: string, address: string, type: string, ttl: string}> $records */
    private function setHostsWithProvider(DomainProvider $provider, string $domain, array $records, string $zoneId): bool
    {
        try {
            return match (strtolower((string) $provider->type)) {
                'namecheap' => $this->setNamecheapHosts($provider, $domain, $records),
                'godaddy' => $this->setGoDaddyHosts($provider, $domain, $records),
                'dynadot' => $this->dynadotDnsApi->setDns2($provider, $domain, $this->filterRecords($records)),
                'cloudflare' => $this->cloudflareDnsApi->synchronizeInstallerRecords($provider, $zoneId, $domain, $records),
                default => false,
            };
        } catch (Throwable) {
            return false;
        }
    }

    /** @param list<array{host: string, address: string, type: string, ttl: string}> $records */
    private function setNamecheapHosts(DomainProvider $provider, string $domain, array $records): bool
    {
        if (mb_strlen((string) $provider->username) < 4 || mb_strlen((string) $provider->api_key) < 4) {
            return false;
        }

        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return false;
        }

        $parameters = [
            'ApiUser' => $provider->username,
            'ApiKey' => $provider->api_key,
            'UserName' => $provider->username,
            'ClientIP' => request()->ip() ?: '127.0.0.1',
            'Command' => 'namecheap.domains.dns.setHosts',
            'EmailType' => 'MX',
            'SLD' => array_shift($labels),
            'TLD' => implode('.', $labels),
        ];

        $seenRecords = [];
        $index = 0;
        foreach ($this->filterRecords($records) as $record) {
            $dedupeKey = strtoupper($record['type']).'|'.strtolower(trim($record['host'])).'|'.trim($record['address']);
            if (isset($seenRecords[$dedupeKey])) {
                continue;
            }
            $seenRecords[$dedupeKey] = true;

            $parameters["HostName{$index}"] = $record['host'];
            $parameters["Address{$index}"] = $record['address'];
            $parameters["RecordType{$index}"] = $record['type'];
            $parameters["TTL{$index}"] = $record['ttl'];
            if ($record['type'] === 'MX') {
                $parameters["MXPre{$index}"] = '10';
            }
            $index++;
        }

        $response = Http::asForm()->timeout(60)->retry(2)->post('https://api.namecheap.com/xml.response', $parameters);
        if (! $response->successful()) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body(), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml instanceof SimpleXMLElement
            && strtolower((string) $xml['Status']) === 'ok'
            && strtolower((string) ($xml->CommandResponse->DomainDNSSetHostsResult['IsSuccess'] ?? 'false')) === 'true';
    }

    /** @param list<array{host: string, address: string, type: string, ttl: string}> $records */
    private function setGoDaddyHosts(DomainProvider $provider, string $domain, array $records): bool
    {
        $apiKey = trim((string) $provider->api_key);
        $apiSecret = trim((string) $provider->api_secret);
        $domain = trim($domain);
        if (mb_strlen($apiKey) < 4 || mb_strlen($apiSecret) < 4 || $domain === '') {
            return false;
        }

        $request = Http::baseUrl('https://api.godaddy.com/')
            ->acceptJson()
            ->timeout(60)
            ->retry(2)
            ->withHeaders(['Authorization' => "sso-key {$apiKey}:{$apiSecret}"]);

        $replacement = [];
        $seen = [];
        foreach ($this->filterRecords($records) as $record) {
            $type = strtoupper($record['type']);
            if (in_array($type, ['NS', 'SOA'], true)) {
                continue;
            }
            $name = trim($record['host']) !== '' ? trim($record['host']) : '@';
            $data = trim((string) $record['address']);
            $dedupeKey = $type.'|'.strtolower($name).'|'.$data;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $replacement[] = [
                'type' => $type,
                'name' => $name,
                'data' => $data,
                'ttl' => max((int) $record['ttl'], 600),
                ...($type === 'MX' ? ['priority' => 10] : []),
            ];
        }

        if ($replacement === []) {
            return $this->cleanGoDaddyHosts($provider, $domain);
        }

        return $request->put('v1/domains/'.rawurlencode($domain).'/records', $replacement)->successful();
    }

    private function cleanGoDaddyHosts(DomainProvider $provider, string $domain): bool
    {
        $apiKey = trim((string) $provider->api_key);
        $apiSecret = trim((string) $provider->api_secret);
        $domain = trim($domain);
        if (mb_strlen($apiKey) < 4 || mb_strlen($apiSecret) < 4 || $domain === '') {
            return false;
        }

        return Http::baseUrl('https://api.godaddy.com/')
            ->acceptJson()
            ->timeout(60)
            ->retry(2)
            ->withHeaders(['Authorization' => "sso-key {$apiKey}:{$apiSecret}"])
            ->delete('v1/domains/'.rawurlencode($domain).'/records')
            ->successful();
    }

    private function isManagedEmailAuthTxt(string $content): bool
    {
        $content = trim(str_replace('"', '', $content));

        return preg_match('/\Av=(?:spf1|dkim1|dmarc1)(?:\s|;)/i', $content) === 1;
    }

    /** @param list<array{host: string, address: string, type: string, ttl: string}> $records
     * @return list<array{host: string, address: string, type: string, ttl: string}>
     */
    private function filterRecords(array $records): array
    {
        return array_values(array_filter($records, static fn (array $record): bool => in_array($record['type'], self::ALLOWED_TYPES, true)));
    }
}
