<?php

namespace App\Services\Infrastructure;

use App\Models\DomainProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Dynadot API3 (JSON) client for domain listing, info, nameservers, and DNS record provisioning. */
class DynadotDnsApi
{
    private const API_URL = 'https://api.dynadot.com/api3.json';

    public function testReadAccess(DomainProvider $provider): void
    {
        $this->call($provider, 'list_domain', 'ListDomainInfoResponse');
    }

    /**
     * @return list<array{provider_domain_id: string, name: string, have_who_is: bool, have_renew: bool, expire_at: ?string}>
     */
    public function listDomains(DomainProvider $provider): array
    {
        $payload = $this->call($provider, 'list_domain', 'ListDomainInfoResponse');
        $domains = $payload['MainDomains'] ?? [];
        if (! is_array($domains)) {
            throw new AlphaLinkDomainProviderImportException('Dynadot returned an invalid domain list.');
        }

        $rows = [];
        foreach ($domains as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (strtolower((string) ($entry['Disabled'] ?? 'no')) === 'yes'
                || strtolower((string) ($entry['Hold'] ?? 'no')) === 'yes') {
                continue;
            }

            $name = strtolower(rtrim(trim((string) ($entry['Name'] ?? '')), '.'));
            if ($name === '') {
                continue;
            }

            $rows[] = [
                'provider_domain_id' => $name,
                'name' => $name,
                'have_who_is' => $this->hasPrivacy($entry['Privacy'] ?? null),
                'have_renew' => $this->hasAutoRenew($entry['RenewOption'] ?? null),
                'expire_at' => $this->parseExpiration($entry['Expiration'] ?? null),
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function domainInfo(DomainProvider $provider, string $domain): array
    {
        $payload = $this->call($provider, 'domain_info', 'DomainInfoResponse', [
            'domain' => strtolower(rtrim(trim($domain), '.')),
        ]);

        $info = $payload['DomainInfo'] ?? null;

        return is_array($info) ? $info : $payload;
    }

    public function hasDomain(DomainProvider $provider, string $domain): bool
    {
        $apiKey = trim((string) $provider->api_key);
        $domain = strtolower(rtrim(trim($domain), '.'));
        if (mb_strlen($apiKey) < 4 || $domain === '') {
            return false;
        }

        try {
            $this->domainInfo($provider, $domain);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function resolveDomainForHostname(DomainProvider $provider, string $hostname): ?string
    {
        $hostname = strtolower(rtrim(trim($hostname), '.'));
        if ($hostname === '' || ! str_contains($hostname, '.')) {
            return null;
        }

        $labels = explode('.', $hostname);
        while (count($labels) >= 2) {
            $candidate = implode('.', $labels);
            if ($this->hasDomain($provider, $candidate)) {
                return $candidate;
            }
            array_shift($labels);
        }

        return null;
    }

    /**
     * @return array{hosts: list<array{host: string, type: string, value: string, ttl: string}>, ttl: string}
     */
    public function getDns(DomainProvider $provider, string $domain): array
    {
        $payload = $this->call($provider, 'get_dns', 'GetDnsResponse', [
            'domain' => strtolower(rtrim(trim($domain), '.')),
        ]);

        $settings = $payload['GetDns']['NameServerSettings'] ?? $payload['NameServerSettings'] ?? [];
        if (! is_array($settings)) {
            $settings = [];
        }

        $ttl = (string) ($settings['TTL'] ?? '300');
        $hosts = [];

        foreach ($settings['MainDomains'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $type = strtoupper(trim((string) ($entry['Type'] ?? '')));
            $value = trim((string) ($entry['Value'] ?? ''));
            if ($type === '' || $value === '') {
                continue;
            }
            $hosts[] = [
                'host' => '@',
                'type' => $type,
                'value' => $value,
                'ttl' => $ttl,
            ];
        }

        foreach ($settings['SubDomains'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $sub = strtolower(rtrim(trim((string) ($entry['Subdomain'] ?? '')), '.'));
            $type = strtoupper(trim((string) ($entry['Type'] ?? '')));
            $value = trim((string) ($entry['Value'] ?? ''));
            if ($sub === '' || $type === '' || $value === '') {
                continue;
            }
            $hosts[] = [
                'host' => $sub,
                'type' => $type,
                'value' => $value,
                'ttl' => $ttl,
            ];
        }

        return ['hosts' => $hosts, 'ttl' => $ttl];
    }

    /**
     * Replaces the domain's Dynadot DNS records via set_dns2.
     *
     * @param  list<array{host: string, address: string, type: string, ttl: string}>  $records
     */
    public function setDns2(DomainProvider $provider, string $domain, array $records): bool
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        if ($domain === '') {
            return false;
        }

        $params = [
            'domain' => $domain,
            'ttl' => '300',
        ];

        $mainIndex = 0;
        $subIndex = 0;
        $seen = [];

        foreach ($records as $record) {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if (! in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'SPF'], true)) {
                continue;
            }
            $host = strtolower(rtrim(trim((string) ($record['host'] ?? '')), '.'));
            $host = $host === '' ? '@' : $host;
            if ($host !== '@' && str_ends_with($host, '.'.$domain)) {
                $host = substr($host, 0, -strlen('.'.$domain));
            } elseif ($host === $domain) {
                $host = '@';
            }

            $value = trim((string) ($record['address'] ?? ''));
            if ($value === '') {
                continue;
            }

            $dedupeKey = $type.'|'.$host.'|'.$value;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $dynadotType = strtolower($type);
            if ($host === '@') {
                $params["main_record_type{$mainIndex}"] = $dynadotType;
                $params["main_record{$mainIndex}"] = $value;
                if ($type === 'MX') {
                    $params["main_recordx{$mainIndex}"] = '10';
                }
                $mainIndex++;
            } else {
                $params["subdomain{$subIndex}"] = $host;
                $params["sub_record_type{$subIndex}"] = $dynadotType;
                $params["sub_record{$subIndex}"] = $value;
                if ($type === 'MX') {
                    $params["sub_recordx{$subIndex}"] = '10';
                }
                $subIndex++;
            }
        }

        $this->call($provider, 'set_dns2', 'SetDnsResponse', $params, post: true);

        return true;
    }

    /**
     * Merges assignment DNS records into the existing Dynadot DNS configuration without
     * wiping unrelated hosts or non-email-authentication TXT records.
     *
     * @param  list<array{host: string, address: string, type: string, ttl: string}>  $records
     */
    public function ensureAssignmentRecords(
        DomainProvider $provider,
        string $dynadotDomain,
        string $domainName,
        array $records,
    ): bool {
        $dynadotDomain = strtolower(rtrim(trim($dynadotDomain), '.'));
        $domainName = strtolower(rtrim(trim($domainName), '.'));

        $desired = [];
        $desiredGroups = [];
        $desiredNames = [];

        foreach ($records as $record) {
            $type = strtoupper(trim((string) ($record['type'] ?? '')));
            if (! in_array($type, ['A', 'AAAA', 'MX', 'TXT'], true)) {
                continue;
            }
            $host = strtolower(rtrim(trim((string) ($record['host'] ?? '')), '.'));
            $fqdn = $host === '@'
                ? $domainName
                : (($host === $domainName || str_ends_with($host, '.'.$domainName)) ? $host : $host.'.'.$domainName);
            if ($fqdn === $dynadotDomain) {
                $relative = '@';
            } elseif (str_ends_with($fqdn, '.'.$dynadotDomain)) {
                $relative = substr($fqdn, 0, -strlen('.'.$dynadotDomain));
            } else {
                continue;
            }

            $value = trim((string) ($record['address'] ?? ''));
            if ($value === '') {
                continue;
            }

            $desiredNames[$relative] = true;
            $desiredGroups[$relative.'|'.$type] = true;
            $desired[] = [
                'host' => $relative,
                'address' => $value,
                'type' => $type,
                'ttl' => (string) ($record['ttl'] ?? '300'),
            ];
        }

        if ($desired === []) {
            return true;
        }

        $existing = $this->getDns($provider, $dynadotDomain);
        $merged = [];
        foreach ($existing['hosts'] as $current) {
            $host = strtolower(rtrim(trim($current['host']), '.'));
            $type = strtoupper(trim($current['type']));
            $value = trim($current['value']);

            if ($type === 'CNAME' && isset($desiredNames[$host])) {
                continue;
            }
            if (isset($desiredGroups[$host.'|'.$type])) {
                if ($type === 'TXT' && ! $this->isManagedEmailAuthTxt($value)) {
                    $merged[] = ['host' => $host, 'address' => $value, 'type' => $type, 'ttl' => $current['ttl']];
                }

                continue;
            }

            $merged[] = ['host' => $host, 'address' => $value, 'type' => $type, 'ttl' => $current['ttl']];
        }

        foreach ($desired as $record) {
            $merged[] = $record;
        }

        return $this->setDns2($provider, $dynadotDomain, $merged);
    }

    /** @param list<string> $nameservers */
    public function setNameservers(DomainProvider $provider, string $domain, array $nameservers): bool
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        $params = ['domain' => $domain];
        foreach (array_values($nameservers) as $index => $ns) {
            $trimmed = trim($ns);
            if ($trimmed !== '') {
                $params["ns{$index}"] = $trimmed;
            }
        }

        $this->call($provider, 'set_ns', 'SetNsResponse', $params, post: true);

        return true;
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     */
    private function call(
        DomainProvider $provider,
        string $command,
        string $responseKey,
        array $params = [],
        bool $post = false,
    ): array {
        $apiKey = trim((string) $provider->api_key);
        if (mb_strlen($apiKey) < 4) {
            throw new RuntimeException('A Dynadot API key is required for this action.');
        }

        $query = array_merge(['key' => $apiKey, 'command' => $command], $params);
        $request = $this->request();
        $response = $post
            ? $request->asForm()->post(self::API_URL.'?'.http_build_query(['key' => $apiKey, 'command' => $command]), $params)
            : $request->get(self::API_URL, $query);

        return $this->extractPayload($response, $responseKey);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(30)
            ->connectTimeout(5)
            ->withoutRedirecting();
    }

    /** @return array<string, mixed> */
    private function extractPayload(Response $response, string $responseKey): array
    {
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new RuntimeException('Dynadot rejected the API request (HTTP '.$response->status().').');
        }

        if (isset($body['Response']) && is_array($body['Response'])) {
            $code = (string) ($body['Response']['ResponseCode'] ?? '-1');
            if ($code !== '0') {
                $error = trim((string) ($body['Response']['Error'] ?? 'Dynadot returned an error.'));
                throw new RuntimeException('Dynadot API error: '.$error);
            }
        }

        $payload = $body[$responseKey] ?? null;
        if (! is_array($payload)) {
            throw new RuntimeException('Dynadot returned an unexpected API response.');
        }

        $code = (string) ($payload['ResponseCode'] ?? '');
        $status = strtolower((string) ($payload['Status'] ?? ''));
        if ($code !== '0' && $status !== 'success') {
            $error = trim((string) ($payload['Error'] ?? 'Dynadot rejected the request.'));
            throw new RuntimeException('Dynadot API error: '.$error);
        }

        return $payload;
    }

    private function isManagedEmailAuthTxt(string $content): bool
    {
        $content = trim(str_replace('"', '', $content));

        return preg_match('/\Av=(?:spf1|dkim1|dmarc1)(?:\s|;)/i', $content) === 1;
    }

    private function hasPrivacy(mixed $privacy): bool
    {
        return in_array(strtolower(trim((string) $privacy)), ['full', 'partial', 'on', 'yes', 'true'], true);
    }

    private function hasAutoRenew(mixed $renew): bool
    {
        return str_contains(strtolower(trim((string) $renew)), 'auto');
    }

    private function parseExpiration(mixed $expiration): ?string
    {
        $raw = trim((string) $expiration);
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            $ts = (int) $raw;
            if ($ts > 9_999_999_999) {
                $ts = intdiv($ts, 1000);
            }

            return CarbonImmutable::createFromTimestampUTC($ts)->toDateString();
        }

        try {
            return CarbonImmutable::parse($raw)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
