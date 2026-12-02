<?php

namespace App\Services\Infrastructure;

use App\Models\DomainProvider;
use Throwable;

final class AppFrontendProxyManager
{
    public function __construct(private CloudflareDnsApi $cloudflare) {}

    /** @return array{hostname: string, zone: string, zone_id: string, state: bool|string, record_count: int, record_types: list<string>, records: list<array<string, mixed>>} */
    public function inspect(DomainProvider $provider, string $hostname): array
    {
        $hostname = $this->normalizeHostname($hostname);
        $zone = $this->cloudflare->zoneForManagedHostname($provider, $hostname);
        $records = $this->cloudflare->listDnsRecords($provider, $zone['id']);
        $records = array_values(array_filter($records, static function (array $record) use ($hostname): bool {
            $name = strtolower(rtrim((string) ($record['name'] ?? ''), '.'));

            return $name === $hostname
                && in_array(strtoupper((string) ($record['type'] ?? '')), ['A', 'AAAA', 'CNAME'], true);
        }));

        if ($records === []) {
            throw new CloudflareDnsApiException('No A, AAAA, or CNAME DNS record exists for the configured app hostname.');
        }

        $states = array_values(array_unique(array_map(
            static fn (array $record): bool => (bool) ($record['proxied'] ?? false),
            $records,
        )));

        return [
            'hostname' => $hostname,
            'zone' => $zone['name'],
            'zone_id' => $zone['id'],
            'state' => count($states) === 1 ? $states[0] : 'mixed',
            'record_count' => count($records),
            'record_types' => array_values(array_unique(array_map(
                static fn (array $record): string => strtoupper((string) $record['type']),
                $records,
            ))),
            'records' => $records,
        ];
    }

    /** @return array{hostname: string, zone: string, zone_id: string, state: bool|string, record_count: int, record_types: list<string>, records: list<array<string, mixed>>} */
    public function setProxyStatus(DomainProvider $provider, string $hostname, bool $enabled): array
    {
        $before = $this->inspect($provider, $hostname);
        $changed = [];

        try {
            foreach ($before['records'] as $record) {
                if ((bool) ($record['proxied'] ?? false) === $enabled) {
                    continue;
                }

                $this->cloudflare->setDnsRecordProxyStatus(
                    $provider,
                    $before['zone_id'],
                    $record,
                    $enabled,
                );
                $changed[] = $record;
            }

            $confirmed = $this->inspect($provider, $hostname);
            if ($confirmed['state'] !== $enabled) {
                throw new CloudflareDnsApiException('Cloudflare returned a mixed proxy state after the update.');
            }

            return $confirmed;
        } catch (Throwable $exception) {
            $rollbackFailed = false;
            foreach (array_reverse($changed) as $record) {
                try {
                    $this->cloudflare->setDnsRecordProxyStatus(
                        $provider,
                        $before['zone_id'],
                        $record,
                        (bool) ($record['proxied'] ?? false),
                    );
                } catch (Throwable) {
                    $rollbackFailed = true;
                }
            }

            if ($rollbackFailed) {
                throw new CloudflareDnsApiException('The proxy update was incomplete. Refresh its status before trying again.');
            }
            if ($exception instanceof CloudflareDnsApiException) {
                throw $exception;
            }

            throw new CloudflareDnsApiException('Cloudflare did not update the frontend proxy.');
        }
    }

    private function normalizeHostname(string $hostname): string
    {
        $hostname = strtolower(rtrim(trim($hostname), '.'));
        if (filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new CloudflareDnsApiException('The configured app hostname is invalid.');
        }

        return $hostname;
    }
}
