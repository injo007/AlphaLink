<?php

namespace App\Services\Infrastructure;

use App\Models\AuditEvent;
use App\Models\ManagedServer;
use App\Models\ManagedServerIp;
use App\Models\SendingDomain;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/** Executes the reference ServerChangeDomain order against an already installed AlmaLinux 9 host. */
class AlphaLinkChangeDomainRunner
{
    public function __construct(
        private readonly AlphaLinkChangeDomainSelectionLoader $selectionLoader,
        private readonly AlphaLinkInstallerServerCredentialResolver $credentials,
        private readonly AlphaLinkInstallerSshSessionFactory $sessions,
        private readonly AlphaLinkCentos9HostPreparation $hostPreparation,
        private readonly AlphaLinkBulkInstallDnsRecordPlanner $dnsPlanner,
        private readonly AlphaLinkBulkInstallDomainRecordStage $domainRecordStage,
        private readonly AlphaLinkCentos9VmtaDeploymentStage $vmtaStage,
        private readonly AlphaLinkCentos9HttpsDeploymentStage $httpsStage,
        private readonly AlphaLinkChangeDomainDnsRecordWriter $dnsWriter,
        private readonly AlphaLinkBulkInstallIspCatalog $ispCatalog,
        private readonly AlphaLinkBulkInstallPrivateAssetReader $assets,
        private readonly DkimKeyMaterialManager $dkimKeys,
        private readonly AlphaLinkReviewedAssetDigestVerifier $assetDigests,
        private readonly AlphaLinkManualDnsVerifier $manualDnsVerifier,
        private readonly AlphaLinkPmtaMonitorModeResolver $pmtaMonitorModeResolver,
        private readonly AlphaLinkPendingManualDnsPlanStore $pendingManualDnsPlans = new AlphaLinkPendingManualDnsPlanStore,
    ) {}

    /**
     * @param  list<array{ip_id: int, ip: string, type: string, old_domain_id: string, domain_id: string, sub: string, main: bool}>  $rows
     * @param  array{https: bool, spf: bool, dkim: bool, dmarc: bool}  $options
     * @param  callable(string): void  $log
     */
    public function run(
        Workspace $workspace,
        User $actor,
        ManagedServer $server,
        array $rows,
        array $options,
        callable $log,
        ?string $requestId = null,
    ): void {
        if ((string) $server->workspace_id !== (string) $workspace->getKey()
            || ! $server->is_active || ! $server->is_installed) {
            throw new RuntimeException('Choose an active, installed server from this workspace.');
        }
        $hostFacts = is_array($server->host_facts) ? $server->host_facts : [];
        if ((new AlphaLinkInstallPlatform)->installerFamily((string) ($hostFacts['os_pretty_name'] ?? '')) !== 'centos9') {
            throw new RuntimeException('Change Domain is currently available for the verified AlmaLinux 9 / CentOS 9 host workflow.');
        }

        $saved = $this->selectionLoader->load($workspace, $server)['data'];
        $this->validateRows($saved, $rows);
        $domains = $this->loadDomains($workspace, $rows);
        $parameters = is_array($server->install_parameters) ? $server->install_parameters : [];
        unset($parameters['manual_dns_plans']);
        $tracking = (bool) ($parameters['tracking'] ?? false);
        $imap = (bool) ($parameters['imap'] ?? false);
        $dkimSelector = (string) ($workspace->infrastructureSettings?->dkim_key ?? '');
        $dkimMaterial = ['private_key' => '', 'public_record' => ''];
        if ($options['dkim']) {
            $root = config('infrastructure.install_assets_directory');
            $legacyPrivateKey = null;
            if (is_string($root) && $root !== '' && $this->assetDigests->verifiesAsset($root, 'install/dkim.json')) {
                $legacyContents = $this->assets->read($root, 'install/dkim.json', false);
                $legacyMaterial = is_string($legacyContents) ? json_decode($legacyContents, true) : null;
                $legacyPrivateKey = is_array($legacyMaterial) && is_string($legacyMaterial['value'] ?? null)
                    ? $legacyMaterial['value']
                    : null;
            }
            $dkimMaterial = $this->dkimKeys->ensureForWorkspace($workspace, $dkimSelector, $legacyPrivateKey);
            $dkimSelector = $dkimMaterial['selector'];
        }

        $mainRow = collect($rows)->firstWhere('main', true) ?? $rows[0];
        $mainDomain = $domains[(string) $mainRow['domain_id']];
        $mainHostname = trim((string) $mainRow['sub']) !== ''
            ? trim((string) $mainRow['sub']).'.'.(string) $mainDomain->name
            : (string) $mainDomain->name;
        $deploymentDomain = $mainDomain->is_our ? (string) $mainDomain->name : $mainHostname;
        $subdomains = array_values(array_diff($this->subdomains($rows, $domains), [$deploymentDomain]));
        $formatted = $this->domainGroups($rows, $domains);
        $pmtaMonitor = null;
        if ($options['https'] || array_key_exists('pmta_version', $parameters)) {
            $infrastructureSettings = $workspace->infrastructureSettings;
            $pmtaVersion = (int) ($parameters['pmta_version'] ?? 40);
            $adminPort = $infrastructureSettings?->pmta_admin_port;
            if (! in_array($pmtaVersion, [40, 45, 50], true)
                || ! is_int($adminPort) || $adminPort < 1 || $adminPort > 32767) {
                throw new RuntimeException('PMTA monitor settings are unavailable; configure a valid PMTA admin port before changing the domain.');
            }
            $pmtaMonitor = [
                'version' => $pmtaVersion,
                'admin_port' => $adminPort,
                'development_ips' => is_array($infrastructureSettings->dev_ips) ? $infrastructureSettings->dev_ips : [],
                'production_ips' => is_array($infrastructureSettings->production_ips) ? $infrastructureSettings->production_ips : [],
                'allow_all_monitor' => (bool) $infrastructureSettings->allow_all_monitor,
                'relay_ips' => is_array($infrastructureSettings->pmta_relay_ips) ? $infrastructureSettings->pmta_relay_ips : [],
            ];
        }

        $log('Prepare Changing Domain Server : '.$server->getKey());
        $credential = $this->credentials->resolve($server);
        $session = new AlphaLinkFailClosedInstallerTransport(
            $this->sessions->create($server, $credential['secret'], $credential['type']),
        );
        $pmtaDirectMonitor = $pmtaMonitor !== null
            && $this->pmtaMonitorModeResolver->resolve($session, $pmtaMonitor['version'], $pmtaMonitor['admin_port']);
        if ($pmtaDirectMonitor) {
            $log('Verified PMTA 4.0 direct-monitor mode; preserving the public-IP listener without an Nginx proxy.');
        }
        $dnsGroups = $this->resolveDnsGroups(
            $workspace,
            $server,
            $formatted,
            $tracking,
            $imap,
            $options,
            $dkimSelector,
            $dkimMaterial['public_record'],
            $session,
            $log,
            (string) $server->ip_address,
        );
        $this->prepareApacheConfigurationDirectory($session);
        $log('Prepare PMTA configuration directories');
        $this->preparePmtaConfigurationDirectories($session);
        $log('End preparing PMTA configuration directories');

        $log('Setup Host');
        $this->hostPreparation->configureHost($session, (string) $server->ip_address, $deploymentDomain);
        $log('End Setting Host');

        $log('Setup VHost');
        $this->writeVhost($session, $deploymentDomain, $subdomains, $tracking);
        $log('End Setting VHost');

        $dnsRecordResults = $this->writeDomainRecords($dnsGroups, $tracking, $imap, $options, $dkimSelector, $dkimMaterial['public_record'], $log);
        $mainDomainDnsReady = $dnsRecordResults[(string) $mainDomain->getKey()] ?? false;
        $monitorDomain = $mainDomainDnsReady ? $deploymentDomain : null;
        if (! $mainDomainDnsReady) {
            $log(sprintf(
                'The selected domain %s is unavailable from its DNS provider; using public IP %s for the PMTA monitor and skipping domain HTTPS.',
                $mainDomain->name,
                $server->ip_address,
            ));
        }

        $log('Setup VMTAS');
        $vmtaRows = [];
        foreach ($rows as $row) {
            $domain = $domains[(string) $row['domain_id']];
            $vmtaRows[] = [
                'ip' => $row['ip'],
                'sub' => $row['sub'],
                'domain' => (string) $domain->name,
                'is_our' => (bool) $domain->is_our,
            ];
        }
        $this->vmtaStage->run(
            $session,
            $session,
            false,
            $vmtaRows,
            $this->ispCatalog->vmtaNames($workspace),
            $dkimSelector,
            $options['dkim'],
            $dkimMaterial['private_key'],
        );
        $log('End Setting VMTAS');

        $pmtaMonitorHttps = false;
        if ($options['https'] || $pmtaMonitor !== null) {
            if ($monitorDomain !== null) {
                $log($options['https'] ? 'Setup Https' : 'Setup HTTPS for PMTA Web Monitor');
            } else {
                $log('Skip domain HTTPS; no verified DNS-provider record is available.');
            }
            $this->httpsStage->run($session, $monitorDomain, $monitorDomain === null ? [] : $subdomains);
        }
        if ($pmtaMonitor !== null) {
            $pmtaMonitorHttps = $this->httpsStage->configurePmtaMonitor(
                $session,
                $session,
                $monitorDomain,
                $pmtaMonitor['version'],
                $pmtaMonitor['admin_port'],
                $pmtaMonitor['development_ips'],
                $pmtaMonitor['production_ips'],
                $pmtaMonitor['allow_all_monitor'],
                $pmtaMonitor['relay_ips'],
                $pmtaDirectMonitor,
            );
        }
        if ($options['https'] || $pmtaMonitor !== null) {
            $log('Setting Https');
        }

        $log('Cleaning');
        $this->persist($workspace, $actor, $server, $rows, $domains, $parameters, $tracking, $imap, $options, $mainDomainDnsReady, $pmtaMonitorHttps, $requestId);
        $log('Done Changing Domain');
    }

    /** @param list<array<string, mixed>> $saved @param list<array<string, mixed>> $rows */
    private function validateRows(array $saved, array $rows): void
    {
        if ($rows === [] || count($rows) !== count($saved) || count($rows) > 128) {
            throw new InvalidArgumentException('The changed IP assignments must include every saved server IP exactly once.');
        }

        $savedById = collect($saved)->keyBy('ip_id');
        $seen = [];
        $mainCount = 0;
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['ip_id']) || ! is_numeric($row['ip_id'])) {
                throw new InvalidArgumentException('The changed IP assignment is invalid.');
            }
            $id = (int) $row['ip_id'];
            $original = $savedById->get($id);
            if ($original === null || isset($seen[$id])) {
                throw new InvalidArgumentException('The changed IP assignments do not match the saved server IPs.');
            }
            $seen[$id] = true;
            foreach (['ip', 'type', 'old_domain_id'] as $key) {
                if (! is_string($row[$key] ?? null) || $row[$key] !== $original[$key]) {
                    throw new InvalidArgumentException('The changed IP assignments do not match the saved server IPs.');
                }
            }
            if (! is_string($row['domain_id'] ?? null) || ! Str::isUuid($row['domain_id'])
                || ! is_string($row['sub'] ?? null) || strlen($row['sub']) > 63
                || ($row['sub'] !== '' && ! preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/iD', $row['sub']))
                || ! is_bool($row['main'] ?? null)) {
                throw new InvalidArgumentException('The changed domain or subdomain values are invalid.');
            }
            $mainCount += $row['main'] ? 1 : 0;
        }
        if ($mainCount > 1) {
            throw new InvalidArgumentException('Only one server IP can be marked as MAIN.');
        }
    }

    /** @param list<array<string, mixed>> $rows @return array<string, SendingDomain> */
    private function loadDomains(Workspace $workspace, array $rows): array
    {
        $ids = array_values(array_unique(array_column($rows, 'domain_id')));
        $domains = $workspace->sendingDomains()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->whereIn('status', ['free', 'new', 'used'])
            ->with(['histories' => fn ($query) => $query->select('id', 'workspace_id', 'sending_domain_id', 'is_listed_spamhaus', 'is_listed_hostkarma')])
            ->get()
            ->filter(fn (SendingDomain $domain): bool => $domain->histories->isEmpty() || $domain->histories->contains(
                fn ($history): bool => ! $history->is_listed_spamhaus && ! $history->is_listed_hostkarma,
            ))
            ->keyBy(fn (SendingDomain $domain): string => (string) $domain->getKey())
            ->all();

        if (count($domains) !== count($ids)) {
            throw new RuntimeException('One or more selected domains are no longer active and available.');
        }

        return $domains;
    }

    /** @param list<array<string, mixed>> $rows @param array<string, SendingDomain> $domains @return list<string> */
    private function subdomains(array $rows, array $domains): array
    {
        $result = [];
        foreach ($rows as $row) {
            $domain = $domains[$row['domain_id']];
            $hostname = trim((string) $row['sub']) !== ''
                ? trim((string) $row['sub']).'.'.(string) $domain->name
                : (string) $domain->name;
            if ($domain->is_our) {
                $result[] = 'www.'.$domain->name;
            }
            $result[] = $hostname;
        }

        return array_values(array_unique($result));
    }

    /** @param list<array<string, mixed>> $rows @param array<string, SendingDomain> $domains
     * @return array<string, array{domain: SendingDomain, rows: list<array<string, mixed>>}>
     */
    private function domainGroups(array $rows, array $domains): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $domain = $domains[$row['domain_id']];
            $groups[(string) $domain->getKey()]['domain'] = $domain;
            $groups[(string) $domain->getKey()]['rows'][] = [
                ...$row,
                'domain' => (string) $domain->name,
            ];
        }

        return $groups;
    }

    /** @param array<string, array{domain: SendingDomain, rows: list<array<string, mixed>>}> $groups
     * @param  array{https: bool, spf: bool, dkim: bool, dmarc: bool}  $options
     * @param  callable(string): void  $log
     */
    private function resolveDnsGroups(
        Workspace $workspace,
        ManagedServer $server,
        array $groups,
        bool $tracking,
        bool $imap,
        array $options,
        string $dkimSelector,
        string $dkimPublicKey,
        AlphaLinkInstallerRemoteCommandTransport $session,
        callable $log,
        string $registeredPublicIp,
    ): array {
        $resolver = new AlphaLinkCentos9PublicIpResolver($session);
        $pendingManualDnsPlans = [];
        $this->pendingManualDnsPlans->replace($workspace, $server, []);
        foreach ($groups as &$group) {
            $group['rows'] = $this->domainRecordStage->resolvePublicAddresses(
                $group['rows'],
                $resolver,
                $log,
                $registeredPublicIp,
            );
            $records = $this->domainRecordStage->plannedDomainRecords($group['domain'], $group['rows'], [
                'tracking' => $tracking,
                'imap' => $imap,
                'spf' => $options['spf'],
                'dkim' => $options['dkim'],
                'dmarc' => $options['dmarc'],
            ], $dkimSelector, $dkimPublicKey);

            $inRegistry = $this->dnsWriter instanceof AlphaLinkBulkInstallDomainDnsRecordWriter
                && $this->dnsWriter->isDomainAvailable($group['domain']);
            $group['registry_available'] = $inRegistry;

            if (! $group['domain']->is_our && ! $inRegistry) {
                $pendingManualDnsPlans[] = [
                    'domain_id' => (string) $group['domain']->getKey(),
                    'domain' => (string) $group['domain']->name,
                    'records' => $records,
                ];
                $this->pendingManualDnsPlans->replace($workspace, $server, $pendingManualDnsPlans);

                $manualRecords = array_map(static fn (array $row): array => [
                    'hostname' => trim((string) ($row['sub'] ?? '')) !== ''
                        ? trim((string) $row['sub']).'.'.(string) $group['domain']->name
                        : (string) $group['domain']->name,
                    'ip' => (string) $row['ip'],
                ], $group['rows']);
                if (! $this->manualDnsVerifier->verifies($manualRecords)) {
                    throw new RuntimeException(
                        'External DNS A/AAAA records must point to the selected server IPs before changing the domain. Add the manual records and retry.',
                    );
                }

                $group['external_dns_verified'] = true;
                $log('Verified external A/AAAA records for '.$group['domain']->name.'; no DNS provider changes were made.');
            }
        }
        unset($group);

        return $groups;
    }

    /** @return array<string, bool> */
    private function writeDomainRecords(
        array $groups,
        bool $tracking,
        bool $imap,
        array $options,
        string $dkimSelector,
        string $dkimPublicKey,
        callable $log,
    ): array {
        $results = [];
        foreach ($groups as $group) {
            $domain = $group['domain'];
            $inRegistry = (bool) ($group['registry_available'] ?? false);
            if (! $domain->is_our && ! $inRegistry) {
                $results[(string) $domain->getKey()] = (bool) ($group['external_dns_verified'] ?? false);
                $log('External DNS was verified before host changes; no provider records were changed for '.$domain->name);

                continue;
            }
            $log('Config Hosts A-AAAA-MX... For '.$domain->name);
            $ips = $group['rows'];
            $records = $this->dnsPlanner->records((bool) $domain->is_our, $ips, [
                'tracking' => $tracking,
                'imap' => $imap,
                'spf' => $options['spf'],
                'dkim' => $options['dkim'],
                'dmarc' => $options['dmarc'],
            ], $dkimSelector, $dkimPublicKey);
            try {
                $success = $this->dnsWriter->setHosts($domain, $records);
            } catch (\Throwable $exception) {
                $success = false;
                $log('DNS provider update failed for '.$domain->name.': '.$exception->getMessage());
            }
            $results[(string) $domain->getKey()] = $success;
            $log($success ? 'Done Setting Records' : 'Failed Setting Records');
        }

        return $results;
    }

    /** @param list<array<string, mixed>> $rows @param array<string, SendingDomain> $domains
     * @param  array<string, mixed>  $parameters  @param array{https: bool, spf: bool, dkim: bool, dmarc: bool} $options
     */
    private function persist(
        Workspace $workspace,
        User $actor,
        ManagedServer $server,
        array $rows,
        array $domains,
        array $parameters,
        bool $tracking,
        bool $imap,
        array $options,
        bool $mainDomainDnsReady,
        bool $pmtaMonitorHttps,
        ?string $requestId,
    ): void {
        DB::transaction(function () use ($workspace, $actor, $server, $rows, $domains, $parameters, $tracking, $imap, $options, $mainDomainDnsReady, $pmtaMonitorHttps, $requestId): void {
            $oldIds = [];
            foreach ($rows as $row) {
                $domain = $domains[$row['domain_id']];
                $dns = $row['sub'] !== '' ? $row['sub'].'.'.$domain->name : $domain->name;
                ManagedServerIp::query()
                    ->where('workspace_id', $workspace->getKey())
                    ->where('managed_server_id', $server->getKey())
                    ->whereKey($row['ip_id'])
                    ->firstOrFail()
                    ->forceFill(['sending_domain_id' => $domain->getKey(), 'dns' => $dns])
                    ->saveOrFail();

                if ($domain->is_our) {
                    $domain->forceFill(['status' => 'used'])->saveOrFail();
                }
                if ((string) $row['old_domain_id'] !== (string) $row['domain_id']) {
                    $oldIds[(string) $row['old_domain_id']] = (string) $row['old_domain_id'];
                }
            }
            if ($oldIds !== []) {
                $workspace->sendingDomains()->whereIn('id', array_values($oldIds))->update(['status' => 'free']);
            }

            $parameters['data'] = array_map(function (array $row) use ($domains): array {
                $domain = $domains[$row['domain_id']];

                return [...$row, 'domain' => (string) $domain->name, 'is_our' => (bool) $domain->is_our];
            }, $rows);
            $parameters['tracking'] = $tracking;
            $parameters['imap'] = $imap;
            $parameters['spf'] = $options['spf'];
            $parameters['dkim'] = $options['dkim'];
            $parameters['dmarc'] = $options['dmarc'];
            $parameters['https'] = $options['https'] && $mainDomainDnsReady;
            if (array_key_exists('pmta_version', $parameters)) {
                $parameters['pmta_monitor_https'] = $pmtaMonitorHttps;
            }
            $server->forceFill(['install_parameters' => $parameters])->saveOrFail();

            AuditEvent::query()->create([
                'workspace_id' => $workspace->getKey(),
                'actor_user_id' => $actor->getKey(),
                'action' => 'server.domain_changed',
                'subject_type' => 'managed_server',
                'subject_id' => (string) $server->getKey(),
                'request_id' => $requestId,
                'properties' => ['ip_count' => count($rows), 'domain_count' => count($domains)],
                'occurred_at' => now(),
            ]);
        });
    }

    private function writeVhost(AlphaLinkInstallerRemoteCommandTransport&AlphaLinkInstallerRemoteFileTransport $session, string $domain, array $subdomains, bool $tracking): void
    {
        if (! preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/iD', $domain)) {
            throw new InvalidArgumentException('The selected main domain is not a valid hostname.');
        }
        $fileName = Str::slug(str_replace('.', '_', $domain), '_');
        $serverAlias = $subdomains === [] ? '' : '    ServerAlias '.implode(' ', $subdomains);
        $trackingRoutes = $tracking
            ? "    RewriteEngine On\n"
                ."    RewriteRule ^/healthz$ /index.php [END,QSA]\n"
                ."    RewriteRule ^/([A-Za-z0-9]{10}[roubROUB][A-Za-z0-9_-]{1,4096}(?:/[A-Za-z0-9_-]+)*)$ /index.php?__alphalink_long_uri=$1 [END,QSA,B]\n"
                ."    RewriteRule ^/[A-Za-z0-9]{1,54}?([A-Za-z0-9]{10}[roubROUB]MD[A-Za-z0-9_-]{20,4096}(?:/[A-Za-z0-9_-]+)*)$ /index.php?__alphalink_long_uri=$1 [END,QSA,B]\n"
                ."    RewriteRule ^/[A-Za-z0-9]{1,9}([roubROUB][A-Za-z0-9_-]{1,4096}(?:/[A-Za-z0-9_-]+)*)$ /index.php?__alphalink_long_uri=ALPHALINK0$1 [END,QSA,B]\n"
            : '';
        $content = "<VirtualHost *:80>\n"
            ."    ServerName {$domain}\n"
            .($serverAlias === '' ? '' : $serverAlias."\n")
            ."    DocumentRoot \"/var/mini/public\"\n"
            .$trackingRoutes
            ."    <Directory /var/mini/public>\n"
            ."        AllowOverride None\n"
            ."        Options -Indexes -FollowSymLinks -ExecCGI\n"
            ."        Require all granted\n"
            .'        <FilesMatch "(?i)^(?!index\\.php$).*\\.(php[0-9]?|phtml|phar)$">'."\n"
            ."            Require all denied\n"
            ."        </FilesMatch>\n"
            ."    </Directory>\n"
            ."    ErrorLog \"logs/{$fileName}-error.log\"\n"
            ."    CustomLog \"logs/{$fileName}-access.log\" common\n"
            ."</VirtualHost>\n";

        if (! $session->upload($content, '/etc/httpd/conf.d/'.$fileName.'.conf')) {
            throw new RuntimeException('The Apache virtual host configuration could not be uploaded.');
        }
        $apacheRestart = trim((string) $session->exec('httpd -t && systemctl restart httpd && printf ALPHALINK_APACHE_VHOST_READY'));
        if (! str_contains($apacheRestart, 'ALPHALINK_APACHE_VHOST_READY')) {
            $detail = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $apacheRestart) ?? '';
            $detail = mb_substr(trim($detail), 0, 240);
            $message = 'Apache did not accept or restart with the changed virtual host configuration.';
            if ($detail !== '') {
                $message .= ' Remote output: '.$detail;
            }

            throw new RuntimeException($message);
        }
    }

    private function prepareApacheConfigurationDirectory(AlphaLinkInstallerRemoteCommandTransport $session): void
    {
        $ready = $session->exec(
            '(rpm -q httpd >/dev/null 2>&1 || dnf -y install httpd >/dev/null 2>&1) || { printf ALPHALINK_HTTPD_INSTALL_FAILED; exit 1; }; '
                .'(test -s /etc/httpd/conf/httpd.conf || (dnf reinstall -y httpd httpd-core >/dev/null 2>&1 || dnf reinstall -y httpd >/dev/null 2>&1)) && test -s /etc/httpd/conf/httpd.conf || { printf ALPHALINK_HTTPD_CONFIG_RESTORE_FAILED; exit 1; }; '
                .'mkdir -p /etc/httpd/conf.d || { printf ALPHALINK_HTTPD_CONF_DIR_CREATE_FAILED; exit 1; }; '
                .'test -d /etc/httpd/conf.d || { printf ALPHALINK_HTTPD_CONF_DIR_MISSING; exit 1; }; '
                .'test -w /etc/httpd/conf.d || { printf ALPHALINK_HTTPD_CONF_DIR_NOT_WRITABLE; exit 1; }; '
                .'printf ALPHALINK_APACHE_CONF_DIR_READY',
        );

        $output = (string) $ready;
        if (! str_contains($output, 'ALPHALINK_APACHE_CONF_DIR_READY')) {
            $reason = match (true) {
                str_contains($output, 'ALPHALINK_HTTPD_INSTALL_FAILED') => 'Apache could not be installed with DNF',
                str_contains($output, 'ALPHALINK_HTTPD_CONFIG_RESTORE_FAILED') => 'the base /etc/httpd/conf/httpd.conf is missing and could not be restored by reinstalling httpd',
                str_contains($output, 'ALPHALINK_HTTPD_CONF_DIR_CREATE_FAILED') => 'the SSH account could not create /etc/httpd/conf.d',
                str_contains($output, 'ALPHALINK_HTTPD_CONF_DIR_MISSING') => '/etc/httpd/conf.d is still missing after creation',
                str_contains($output, 'ALPHALINK_HTTPD_CONF_DIR_NOT_WRITABLE') => 'the SSH account cannot write to /etc/httpd/conf.d',
                default => 'the server returned no readiness marker; check SSH privileges and DNF access',
            };

            throw new RuntimeException('Apache preparation failed: '.$reason.'.');
        }
    }

    private function preparePmtaConfigurationDirectories(AlphaLinkInstallerRemoteCommandTransport $session): void
    {
        $ready = $session->exec(
            'mkdir -p /etc/pmta/conf || { printf ALPHALINK_PMTA_CONF_DIR_CREATE_FAILED; exit 1; }; '
                .'mkdir -p /etc/pmta/settings || { printf ALPHALINK_PMTA_SETTINGS_DIR_CREATE_FAILED; exit 1; }; '
                .'test -d /etc/pmta/conf && test -w /etc/pmta/conf || { printf ALPHALINK_PMTA_CONF_DIR_NOT_WRITABLE; exit 1; }; '
                .'test -d /etc/pmta/settings && test -w /etc/pmta/settings || { printf ALPHALINK_PMTA_SETTINGS_DIR_NOT_WRITABLE; exit 1; }; '
                .'printf ALPHALINK_PMTA_CONFIG_DIRS_READY',
        );

        $output = (string) $ready;
        if (! str_contains($output, 'ALPHALINK_PMTA_CONFIG_DIRS_READY')) {
            $reason = match (true) {
                str_contains($output, 'ALPHALINK_PMTA_CONF_DIR_CREATE_FAILED') => 'the SSH account could not create /etc/pmta/conf',
                str_contains($output, 'ALPHALINK_PMTA_SETTINGS_DIR_CREATE_FAILED') => 'the SSH account could not create /etc/pmta/settings',
                str_contains($output, 'ALPHALINK_PMTA_CONF_DIR_NOT_WRITABLE') => '/etc/pmta/conf is missing or not writable',
                str_contains($output, 'ALPHALINK_PMTA_SETTINGS_DIR_NOT_WRITABLE') => '/etc/pmta/settings is missing or not writable',
                default => 'the server returned no readiness marker; check SSH privileges',
            };

            throw new RuntimeException('PMTA configuration preparation failed: '.$reason.'.');
        }
    }
}
