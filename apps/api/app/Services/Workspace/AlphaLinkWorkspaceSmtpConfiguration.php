<?php

namespace App\Services\Workspace;

use App\Models\ManagedServer;
use App\Models\ManagedServerIp;
use App\Models\ManagedServerMta;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceGoogleProject;
use App\Services\Infrastructure\AlphaLinkInstallerSshSession;
use App\Services\PmtaRemoteConfiguration;
use App\Services\PmtaSmtpConfigBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Deploys and resets Workspace SMTP routes owned by the selected AlphaLink user. */
class AlphaLinkWorkspaceSmtpConfiguration
{
    private const KNOWN_CRASHING_RELAY_BINARY_SHA256 = '2ec93c845ce385477da1e639d03dc4b0f22f0aa89ed21637abe58792f6ca1f98';

    public function __construct(private readonly PmtaRemoteConfiguration $remote) {}

    /** @return list<array{id: string, data: string, success: bool}> */
    public function push(Workspace $workspace, User $user, array $ipIds, array $projectIds, bool $splitOnIps, ?\Closure $onProgress = null): array
    {
        $report = static function (array $payload) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($payload);
            }
        };

        $report(['percent' => 8, 'stage' => 'Validating selected IPs and Workspace projects…', 'status' => 'running']);
        $ips = $this->selectedIps($workspace, $ipIds);
        $projects = WorkspaceGoogleProject::query()->availableTo($workspace, $user)
            ->with('accounts')
            ->where('is_active', true)->whereIn('id', $projectIds)->get();
        if ($projects->count() !== count(array_unique($projectIds))) {
            throw new RuntimeException('Project not found or inactive.');
        }

        $smtpAccounts = [];
        foreach ($projects as $project) {
            foreach ($project->accounts as $account) {
                $smtpAccounts[] = ['email' => $account->email, 'project_name' => $project->name];
            }
        }
        if ($smtpAccounts === []) {
            throw new RuntimeException('No Workspace accounts were found in the selected projects.');
        }

        $totalAccounts = count($smtpAccounts);
        $report([
            'percent' => 14,
            'stage' => "Loaded {$totalAccounts} accounts across {$projects->count()} projects; verifying relay assets…",
            'total_accounts' => $totalAccounts,
        ]);

        $relayAssets = $this->requireRelayAssets();
        $chunks = collect($smtpAccounts)->split(count($ips));
        foreach ($ips as $index => $ip) {
            $ips[$index]['smtp_accounts'] = $splitOnIps ? ($chunks->has($index) ? $chunks[$index]->all() : []) : $smtpAccounts;
        }
        $grouped = collect($ips)->groupBy('managed_server_id');
        $totalServers = max(1, $grouped->count());
        $completedServers = 0;
        $succeededServers = 0;
        $failedServers = 0;
        $report([
            'percent' => 18,
            'stage' => "Deploying to {$totalServers} server".($totalServers === 1 ? '' : 's').'…',
            'total_servers' => $totalServers,
        ]);

        $results = [];
        $serverIndex = 0;
        foreach ($grouped as $serverId => $serverIps) {
            $serverIndex++;
            $basePercent = 18 + (int) floor((($serverIndex - 1) / $totalServers) * 78);
            $stepSpan = max(4, (int) floor(78 / $totalServers));
            $server = ManagedServer::query()->where('workspace_id', $workspace->id)->whereKey($serverId)->first();
            if (! $server) {
                $completedServers++;
                $failedServers++;
                $results[] = ['id' => (string) $serverId, 'data' => 'Server Not Found', 'success' => false];
                $report([
                    'percent' => 18 + (int) floor(($completedServers / $totalServers) * 78),
                    'stage' => "Server {$serverIndex}/{$totalServers}: Server Not Found",
                    'completed_servers' => $completedServers,
                    'succeeded_servers' => $succeededServers,
                    'failed_servers' => $failedServers,
                ]);

                continue;
            }
            $serverLabel = (string) ($server->name ?: $server->id);
            $report([
                'percent' => $basePercent + (int) floor($stepSpan * 0.15),
                'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Preparing SMTP routes…",
                'current_server' => $serverLabel,
            ]);
            $createdIds = [];
            $routeIdsToActivate = [];
            $relayDeploymentMayBeBroken = false;
            try {
                $existingRoutes = ManagedServerMta::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('managed_server_id', $server->id)
                    ->where('user_id', $user->id)
                    ->where('mta_type', 'smtp')
                    ->orderBy('id')
                    ->get()
                    ->groupBy(fn (ManagedServerMta $mta): string => $mta->managed_server_ip_id.'|'.mb_strtolower(trim((string) $mta->username)).'|'.(string) $mta->name);
                foreach ($serverIps as $ip) {
                    foreach ($ip['smtp_accounts'] as $account) {
                        $routeKey = $ip['id'].'|'.mb_strtolower(trim($account['email'])).'|'.$account['project_name'];
                        $matchingRoutes = $existingRoutes->get($routeKey, collect());
                        $mta = $matchingRoutes->first(fn (ManagedServerMta $route): bool => $route->is_active)
                            ?? $matchingRoutes->first();
                        if (! $mta) {
                            $mta = ManagedServerMta::query()->create([
                                'workspace_id' => $workspace->id,
                                'managed_server_id' => $server->id,
                                'managed_server_ip_id' => $ip['id'],
                                'ip' => $ip['ip'],
                                'dns' => $ip['dns'],
                                'ip_type' => $ip['type'],
                                'mta_type' => 'smtp',
                                'username' => $account['email'],
                                'name' => $account['project_name'],
                                // Keep routes out of the campaign catalog until the
                                // remote relay, PMTA config, and final reload pass.
                                'is_active' => false,
                                'user_id' => $user->id,
                            ]);
                            $createdIds[] = $mta->id;
                            $existingRoutes->put($routeKey, $matchingRoutes->push($mta));
                        }
                        $routeIdsToActivate[] = (int) $mta->getKey();
                    }
                }
                if ($routeIdsToActivate === []) {
                    throw new RuntimeException('Nothing Generated');
                }

                $configurationRoutes = ManagedServerMta::query()
                    ->where('workspace_id', $workspace->id)
                    ->where('managed_server_id', $server->id)
                    ->where('user_id', $user->id)
                    ->where('mta_type', 'smtp')
                    ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', $routeIdsToActivate))
                    ->orderBy('id')
                    ->get();
                $data = $configurationRoutes
                    ->map(fn (ManagedServerMta $mta): string => $this->renderVmta(
                        $mta,
                        (string) ($mta->name ?: $mta->username),
                        (int) ($server->install_parameters['pmta_version'] ?? 40),
                    ))
                    ->implode('');

                $report([
                    'percent' => $basePercent + (int) floor($stepSpan * 0.4),
                    'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Uploading Workspace relay & accounts…",
                ]);
                $session = $this->remote->open($server);
                $this->installRelay($session, $projects, $relayAssets, $relayDeploymentMayBeBroken);
                $relayDeploymentMayBeBroken = false;
                $report([
                    'percent' => $basePercent + (int) floor($stepSpan * 0.72),
                    'stage' => $server->mta_engine === 'np'
                        ? "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Installing Postfix NP Workspace routes & reloading Postfix…"
                        : "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Installing PMTA config & reloading PMTA…",
                ]);
                if ($server->mta_engine === 'np') {
                    $this->pushNpWorkspaceRoutes($session, $user, $configurationRoutes);
                } else {
                    $temporary = '/etc/pmta/conf/tmp_workspace_'.$user->id;
                    $configuration = '/etc/pmta/conf/workspace_'.$user->id;
                    $data = str_replace(['$', '"', '!', '___'], ['\$', '\"', '\!', '"'], $data);
                    if (! $session->upload($data, $temporary)) {
                        throw new RuntimeException('Workspace SMTP configuration upload failed.');
                    }
                    $backup = '/etc/pmta/.workspace_'.$user->id.'-'.Str::uuid().'.bak';
                    $hadConfiguration = trim((string) $session->exec('test -f '.escapeshellarg($configuration).' && echo yes || echo no')) === 'yes';
                    if ($hadConfiguration) {
                        $backupResult = (string) $session->exec('cp -p '.escapeshellarg($configuration).' '.escapeshellarg($backup).' && echo __WORKSPACE_CONFIG_BACKUP_READY__');
                        if (! str_contains($backupResult, '__WORKSPACE_CONFIG_BACKUP_READY__')) {
                            throw new RuntimeException('The existing Workspace SMTP configuration could not be backed up.');
                        }
                    }

                    try {
                        $installResult = (string) $session->exec('mv -f '.escapeshellarg($temporary).' '.escapeshellarg($configuration).' && echo __WORKSPACE_CONFIG_INSTALLED__');
                        if (! str_contains($installResult, '__WORKSPACE_CONFIG_INSTALLED__')) {
                            throw new RuntimeException('The Workspace SMTP configuration could not be installed.');
                        }

                        $finalReload = (string) $session->exec('pmta reload');
                        if (! str_contains($finalReload, 'reloaded') && ! str_contains($finalReload, 'running')) {
                            throw new RuntimeException($finalReload !== '' ? $finalReload : 'PMTA did not confirm the Workspace SMTP configuration reload.');
                        }

                        $routeChecks = $configurationRoutes
                            ->map(fn (ManagedServerMta $mta): string => 'grep -Fq -- '.escapeshellarg(
                                '<virtual-mta '.PmtaSmtpConfigBuilder::workspaceVirtualMtaName((string) $mta->ip, (int) $mta->getKey()).'>',
                            ).' '.escapeshellarg($configuration))
                            ->implode(' && ');
                        $routeHealth = (string) $session->exec('set -e; '.$routeChecks.' && echo __WORKSPACE_PMTA_ROUTES_READY__');
                        if (! str_contains($routeHealth, '__WORKSPACE_PMTA_ROUTES_READY__')) {
                            throw new RuntimeException('The Workspace SMTP routes were not present in the reloaded PMTA configuration.');
                        }
                    } catch (Throwable $exception) {
                        if ($hadConfiguration) {
                            $session->exec('mv -f '.escapeshellarg($backup).' '.escapeshellarg($configuration));
                        } else {
                            $session->exec('rm -f '.escapeshellarg($configuration));
                        }
                        $session->exec('pmta reload');

                        throw $exception;
                    } finally {
                        $session->exec('rm -f '.escapeshellarg($temporary));
                    }

                    if ($hadConfiguration) {
                        $session->exec('rm -f '.escapeshellarg($backup));
                    }
                }
                ManagedServerMta::query()->where('workspace_id', $workspace->id)
                    ->where('managed_server_id', $server->id)->where('user_id', $user->id)
                    ->whereIn('id', $routeIdsToActivate)->update(['is_active' => true]);
                $completedServers++;
                $succeededServers++;
                $results[] = ['id' => (string) $server->id, 'data' => 'Workspace Pushed Successfully', 'success' => true];
                $report([
                    'percent' => 18 + (int) floor(($completedServers / $totalServers) * 78),
                    'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Pushed successfully.",
                    'completed_servers' => $completedServers,
                    'succeeded_servers' => $succeededServers,
                    'failed_servers' => $failedServers,
                ]);
            } catch (Throwable $exception) {
                if ($relayDeploymentMayBeBroken) {
                    // installRelay stops/replaces the service before its final
                    // listener check. Existing rows are no longer trustworthy
                    // if the new relay fails that check, so hide them from
                    // Campaign Test until a healthy push succeeds.
                    ManagedServerMta::query()->where('workspace_id', $workspace->id)
                        ->where('managed_server_id', $server->id)->where('user_id', $user->id)
                        ->where('mta_type', 'smtp')->update(['is_active' => false]);
                }
                if ($createdIds !== []) {
                    ManagedServerMta::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->whereIn('id', $createdIds)->delete();
                }
                $completedServers++;
                $failedServers++;
                $results[] = ['id' => (string) $server->id, 'data' => $exception->getMessage(), 'success' => false];
                $report([
                    'percent' => 18 + (int) floor(($completedServers / $totalServers) * 78),
                    'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Failed — {$exception->getMessage()}",
                    'completed_servers' => $completedServers,
                    'succeeded_servers' => $succeededServers,
                    'failed_servers' => $failedServers,
                ]);
            }
        }

        $report([
            'percent' => 100,
            'stage' => $failedServers === 0
                ? "Push completed ({$succeededServers}/{$totalServers} servers)."
                : ($succeededServers > 0 ? "Push partially completed ({$succeededServers} succeeded, {$failedServers} failed)." : "Push failed on {$failedServers} server(s)."),
            'status' => $failedServers === 0 ? 'completed' : ($succeededServers > 0 ? 'partial' : 'failed'),
            'completed_servers' => $completedServers,
            'succeeded_servers' => $succeededServers,
            'failed_servers' => $failedServers,
        ]);

        return $results;
    }

    /** @return list<array{id: string, data: string, success: bool}> */
    public function reset(Workspace $workspace, User $user, array $ipIds, ?\Closure $onProgress = null): array
    {
        $report = static function (array $payload) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($payload);
            }
        };

        $report(['percent' => 10, 'stage' => 'Validating selected IPs…', 'status' => 'running']);
        $ips = $this->selectedIps($workspace, $ipIds);
        $grouped = collect($ips)->groupBy('managed_server_id');
        $totalServers = max(1, $grouped->count());
        $completedServers = 0;
        $succeededServers = 0;
        $failedServers = 0;
        $report(['percent' => 18, 'stage' => "Resetting {$totalServers} server".($totalServers === 1 ? '' : 's').'…', 'total_servers' => $totalServers]);
        $results = [];
        $serverIndex = 0;
        foreach ($grouped as $serverId => $serverIps) {
            $serverIndex++;
            $server = ManagedServer::query()->where('workspace_id', $workspace->id)->whereKey($serverId)->first();
            if (! $server) {
                $completedServers++;
                $failedServers++;
                $results[] = ['id' => (string) $serverId, 'data' => 'Server Not Found', 'success' => false];

                continue;
            }
            $serverLabel = (string) ($server->name ?: $server->id);
            $report([
                'percent' => 18 + (int) floor((($serverIndex - 0.5) / $totalServers) * 78),
                'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Removing Workspace PMTA config & reloading…",
                'current_server' => $serverLabel,
            ]);

            try {
                $session = $this->remote->open($server);
                if ($server->mta_engine === 'np') {
                    $begin = "# BEGIN ALPHALINK NP WORKSPACE {$user->id}";
                    $end = "# END ALPHALINK NP WORKSPACE {$user->id}";
                    $cmd = sprintf(
                        "sed -i '/^%s$/,/^%s$/d' /etc/postfix/master.cf && postfix check && systemctl restart postfix && echo __NP_WORKSPACE_RESET_OK__",
                        preg_quote($begin, '/'),
                        preg_quote($end, '/'),
                    );
                    $res = (string) $session->exec($cmd);
                    if (! str_contains($res, '__NP_WORKSPACE_RESET_OK__')) {
                        throw new RuntimeException($res !== '' ? trim($res) : 'Postfix did not confirm the NP Workspace SMTP reset.');
                    }
                    ManagedServerMta::query()->where('workspace_id', $workspace->id)->where('managed_server_id', $server->id)
                        ->where('user_id', $user->id)->where('mta_type', 'smtp')->delete();
                    $completedServers++;
                    $succeededServers++;
                    $results[] = ['id' => (string) $server->id, 'data' => 'NP Workspace SMTP reset successfully.', 'success' => true];

                    continue;
                }
                $configuration = '/etc/pmta/conf/workspace_'.$user->id;
                $backup = '/etc/pmta/.workspace_'.$user->id.'-'.Str::uuid().'.bak';
                $backupResult = (string) $session->exec(
                    'if test -f '.escapeshellarg($configuration)
                        .'; then cp -p '.escapeshellarg($configuration).' '.escapeshellarg($backup)
                        .' && echo __WORKSPACE_RESET_BACKUP_READY__; else echo __WORKSPACE_RESET_CONFIG_ABSENT__; fi',
                );
                $hadConfiguration = str_contains($backupResult, '__WORKSPACE_RESET_BACKUP_READY__');
                if (! $hadConfiguration && ! str_contains($backupResult, '__WORKSPACE_RESET_CONFIG_ABSENT__')) {
                    throw new RuntimeException('The existing Workspace SMTP configuration could not be backed up.');
                }

                try {
                    $removeResult = (string) $session->exec(
                        'rm -f '.escapeshellarg($configuration).' && echo __WORKSPACE_RESET_CONFIG_REMOVED__',
                    );
                    if (! str_contains($removeResult, '__WORKSPACE_RESET_CONFIG_REMOVED__')) {
                        throw new RuntimeException('The Workspace SMTP configuration could not be removed.');
                    }

                    $reloadResult = (string) $session->exec('pmta reload');
                    if (! str_contains($reloadResult, 'reloaded') && ! str_contains($reloadResult, 'running')) {
                        throw new RuntimeException($reloadResult !== '' ? $reloadResult : 'PMTA did not confirm the Workspace SMTP reset.');
                    }
                } catch (Throwable $exception) {
                    if ($hadConfiguration) {
                        $restoreResult = (string) $session->exec(
                            'mv -f '.escapeshellarg($backup).' '.escapeshellarg($configuration).' && echo __WORKSPACE_RESET_RESTORED__',
                        );
                        if (! str_contains($restoreResult, '__WORKSPACE_RESET_RESTORED__')) {
                            throw new RuntimeException($exception->getMessage().' The previous Workspace configuration could not be restored.');
                        }
                    } else {
                        $session->exec('rm -f '.escapeshellarg($configuration));
                    }
                    $session->exec('pmta reload');

                    throw $exception;
                }

                if ($hadConfiguration) {
                    $session->exec('rm -f '.escapeshellarg($backup));
                }
                ManagedServerMta::query()->where('workspace_id', $workspace->id)->where('managed_server_id', $server->id)
                    ->where('user_id', $user->id)->where('mta_type', 'smtp')->delete();
                $completedServers++;
                $succeededServers++;
                $results[] = ['id' => (string) $server->id, 'data' => 'Workspace SMTP reset successfully.', 'success' => true];
                $report([
                    'percent' => 18 + (int) floor(($completedServers / $totalServers) * 78),
                    'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Reset complete.",
                    'completed_servers' => $completedServers,
                    'succeeded_servers' => $succeededServers,
                    'failed_servers' => $failedServers,
                ]);
            } catch (Throwable $exception) {
                $completedServers++;
                $failedServers++;
                $results[] = ['id' => (string) $server->id, 'data' => $exception->getMessage(), 'success' => false];
                $report([
                    'percent' => 18 + (int) floor(($completedServers / $totalServers) * 78),
                    'stage' => "Server {$serverIndex}/{$totalServers} ({$serverLabel}): Failed — {$exception->getMessage()}",
                    'completed_servers' => $completedServers,
                    'succeeded_servers' => $succeededServers,
                    'failed_servers' => $failedServers,
                ]);
            }
        }

        $report([
            'percent' => 100,
            'stage' => $failedServers === 0
                ? "Reset completed ({$succeededServers}/{$totalServers} servers)."
                : ($succeededServers > 0 ? "Reset partially completed ({$succeededServers} succeeded, {$failedServers} failed)." : "Reset failed on {$failedServers} server(s)."),
            'status' => $failedServers === 0 ? 'completed' : ($succeededServers > 0 ? 'partial' : 'failed'),
            'completed_servers' => $completedServers,
            'succeeded_servers' => $succeededServers,
            'failed_servers' => $failedServers,
        ]);

        return $results;
    }

    private function selectedIps(Workspace $workspace, array $ipIds): array
    {
        $ips = ManagedServerIp::query()->with('server')
            ->where('workspace_id', $workspace->id)->where('is_active', true)
            ->whereHas('server', fn ($query) => $query->where('is_active', true)->where('is_installed', true))
            ->whereIn('id', $ipIds)->orderBy('id')->get();
        if ($ips->count() !== count(array_unique($ipIds))) {
            throw new RuntimeException('Choose active IPs from active, installed servers in this workspace.');
        }

        return $ips->map(fn (ManagedServerIp $ip): array => [
            'id' => $ip->id,
            'managed_server_id' => $ip->managed_server_id,
            'ip' => $ip->ip,
            'dns' => $ip->dns,
            'type' => $ip->type,
        ])->all();
    }

    /** @param Collection<int, ManagedServerMta> $routes */
    private function pushNpWorkspaceRoutes(AlphaLinkInstallerSshSession $session, User $user, Collection $routes): void
    {
        $begin = "# BEGIN ALPHALINK NP WORKSPACE {$user->id}";
        $end = "# END ALPHALINK NP WORKSPACE {$user->id}";
        $lines = [$begin];

        foreach ($routes as $mta) {
            $email = (string) $mta->username;
            $projectName = (string) ($mta->name ?: $email);
            $password = rtrim(strtr(base64_encode($projectName), '+/', '-_'), '=');
            $transport = 'np_smtp_'.$mta->getKey();
            $lines[] = "{$transport} unix -       -       n       -       -       smtp";
            $lines[] = "  -o smtp_helo_name={$mta->dns}";
            $lines[] = '  -o relayhost=[127.0.0.1]:1028';
            $lines[] = '  -o smtp_sasl_auth_enable=yes';
            $lines[] = "  -o smtp_sasl_password_maps=static:{$email}:{$password}";
            $lines[] = '  -o smtp_sasl_security_options=noanonymous';
            $lines[] = '  -o smtp_sasl_tls_security_options=noanonymous';
            $lines[] = '  -o smtp_sasl_mechanism_filter=plain,login';
            $lines[] = '  -o smtp_tls_security_level=none';
            $lines[] = '  -o smtp_header_checks=regexp:/etc/postfix/np_smtp_header_checks';
        }
        $lines[] = $end;

        $tempPath = '/etc/postfix/tmp_np_workspace_'.$user->id.'.cf';
        if (! $session->upload(implode("\n", $lines)."\n", $tempPath)) {
            throw new RuntimeException('NP Workspace SMTP configuration upload failed.');
        }

        $headerChecksContent = "/^X-AlphaLink-NP-Route:\\s*(np_smtp_[0-9]+)/ FILTER \$1:[127.0.0.1]:1028\n/^X-AlphaLink-NP-Route:\\s*(np_[a-zA-Z0-9_]+)/ FILTER \$1:\n";
        $session->upload($headerChecksContent, '/etc/postfix/np_header_checks');
        $session->upload("/^X-AlphaLink-NP-Route:/ IGNORE\n/^Received:/ IGNORE\n", '/etc/postfix/np_smtp_header_checks');

        $cmd = sprintf(
            "(rpm -q cyrus-sasl-plain >/dev/null 2>&1 || dnf install -y cyrus-sasl-plain >/dev/null 2>&1 || true) && sed -i '/^%s$/,/^%s$/d' /etc/postfix/master.cf && cat %s >> /etc/postfix/master.cf && rm -f %s && postfix check && systemctl restart postfix && echo __NP_WORKSPACE_READY__",
            preg_quote($begin, '/'),
            preg_quote($end, '/'),
            escapeshellarg($tempPath),
            escapeshellarg($tempPath),
        );
        $result = (string) $session->exec($cmd);
        if (! str_contains($result, '__NP_WORKSPACE_READY__')) {
            throw new RuntimeException('Postfix did not confirm the NP Workspace SMTP reload: '.trim($result));
        }
    }

    private function renderVmta(ManagedServerMta $mta, string $projectName, int $version): string
    {
        $email = $mta->username;
        $password = rtrim(strtr(base64_encode($projectName), '+/', '-_'), '=');
        $route = $version !== 40 ? 'smtp-hosts' : 'route';

        return '<virtual-mta '.PmtaSmtpConfigBuilder::workspaceVirtualMtaName((string) $mta->ip, (int) $mta->getKey()).">\n"
            ."    smtp-source-ip {$mta->ip}\n"
            ."    host-name {$mta->dns}\n"
            ."<domain *>\n"
            ."    queue-to workspace.queue\n"
            ."    deliver-local-dsn no\n"
            ."</domain>\n"
            ."<domain workspace.queue>\n"
            ."    use-unencrypted-plain-auth yes\n"
            ."    auth-username {$email}\n"
            ."    auth-password ___{$password}___\n"
            ."    {$route} 127.0.0.1:1028\n"
            ."    max-smtp-out 5\n"
            ."    require-starttls yes\n"
            ."</domain>\n"
            ."</virtual-mta>\n";
    }

    /** @return array{binary: string, service: string, config: string} */
    private function requireRelayAssets(): array
    {
        $directory = rtrim((string) config('infrastructure.workspace_relay_assets_directory'), DIRECTORY_SEPARATOR);
        if ($directory === '') {
            throw new RuntimeException('Workspace relay deployment assets are missing or invalid.');
        }
        $assets = [
            'binary' => $directory.DIRECTORY_SEPARATOR.'workspace_relay',
            'service' => $directory.DIRECTORY_SEPARATOR.'workspace_relay.service',
            'config' => $directory.DIRECTORY_SEPARATOR.'config.json',
        ];
        foreach ($assets as $name => $path) {
            if (! is_file($path) || is_link($path) || ! is_readable($path) || filesize($path) === 0) {
                throw new RuntimeException('Workspace relay deployment assets are missing or invalid.');
            }
        }
        if (hash_file('sha256', $assets['binary']) === self::KNOWN_CRASHING_RELAY_BINARY_SHA256) {
            throw new RuntimeException(
                'The bundled Workspace relay executable is known to fail startup. Push was cancelled before contacting servers; replace pmta/workspace_relay with a verified Linux x86-64 build.',
            );
        }
        $configuration = json_decode((string) file_get_contents($assets['config']), true);
        if (! is_array($configuration)
            || ($configuration['listen_addr'] ?? null) !== '127.0.0.1:1028'
            || ($configuration['service_accounts_dir'] ?? null) !== '/etc/workspace_relay/accounts') {
            throw new RuntimeException('The Workspace relay configuration is invalid.');
        }

        return $assets;
    }

    /**
     * @param  Collection<int, WorkspaceGoogleProject>  $projects
     * @param  array{binary: string, service: string, config: string}  $assets
     */
    private function installRelay(
        AlphaLinkInstallerSshSession $session,
        Collection $projects,
        array $assets,
        bool &$relayDeploymentMayBeBroken,
    ): void {
        $this->requireRemoteMarker(
            $session,
            'mkdir -p /etc/workspace_relay/accounts /var/lib/workspace_relay /var/log/workspace_relay && chmod 700 /etc/workspace_relay /etc/workspace_relay/accounts && echo __WORKSPACE_DIRS_READY__',
            '__WORKSPACE_DIRS_READY__',
            'Workspace relay directories could not be prepared.',
        );

        $binaryTemporary = '/usr/sbin/.workspace_relay-'.Str::uuid().'.new';
        if (! $session->uploadFile($assets['binary'], $binaryTemporary)) {
            throw new RuntimeException('Workspace relay binary upload failed.');
        }

        $configurationTemporary = '/etc/workspace_relay/.config-'.Str::uuid().'.new';
        if (! $session->uploadFile($assets['config'], $configurationTemporary)) {
            throw new RuntimeException('Workspace relay configuration upload failed.');
        }

        foreach ($projects as $project) {
            $accountPath = '/etc/workspace_relay/accounts/'.$project->name.'.json';
            $accountTemporary = '/etc/workspace_relay/accounts/.account-'.Str::uuid().'.new';
            if (! $session->upload($project->service_account_json, $accountTemporary)) {
                throw new RuntimeException('Workspace service-account upload failed.');
            }

            $this->requireRemoteMarker(
                $session,
                'test -s '.escapeshellarg($accountTemporary).' && chmod 600 '.escapeshellarg($accountTemporary)
                    .' && mv -f '.escapeshellarg($accountTemporary).' '.escapeshellarg($accountPath)
                    .' && test -s '.escapeshellarg($accountPath).' && echo __WORKSPACE_ACCOUNT_READY__',
                '__WORKSPACE_ACCOUNT_READY__',
                'Workspace service-account file was not installed correctly.',
            );
        }

        $binaryDestination = '/usr/sbin/workspace_relay';
        $configurationDestination = '/etc/workspace_relay/config.json';
        $serviceDestination = '/etc/systemd/system/workspace_relay.service';
        $serviceTemporary = '/etc/systemd/system/.workspace_relay-'.Str::uuid().'.new';
        if (! $session->uploadFile($assets['service'], $serviceTemporary)) {
            throw new RuntimeException('Workspace relay service upload failed.');
        }

        $this->requireRemoteMarker(
            $session,
            'if ! test -s '.escapeshellarg($binaryTemporary)
                .' || ! test -s '.escapeshellarg($configurationTemporary)
                .' || ! test -s '.escapeshellarg($serviceTemporary)
                .'; then echo "Workspace relay staging files are incomplete." >&2; exit 1; fi; echo __WORKSPACE_RELAY_STAGED__',
            '__WORKSPACE_RELAY_STAGED__',
            'Workspace relay staging files are incomplete.',
        );

        $relayDeploymentMayBeBroken = true;
        $bannerProbe = 'timeout 2 bash -c '.escapeshellarg(
            'exec 3<>/dev/tcp/127.0.0.1/1028; IFS= read -r -t 2 greeting <&3; printf "%s" "$greeting" | tr -d "\\r"',
        ).' 2>/dev/null || true';
        $lastRelayLog = 'journalctl -u workspace_relay.service -n 4 --no-pager -o cat 2>/dev/null | tail -n 1 | tr "\\n" " " | cut -c1-300';
        $activationScript = 'set -e; systemctl stop workspace_relay.service >/dev/null 2>&1 || true; '
            .'chmod 700 '.escapeshellarg($binaryTemporary).' && chown root:root '.escapeshellarg($binaryTemporary)
            .' && mv -f '.escapeshellarg($binaryTemporary).' '.escapeshellarg($binaryDestination)
            .' && chmod 600 '.escapeshellarg($configurationTemporary)
            .' && chown root:root '.escapeshellarg($configurationTemporary)
            .' && mv -f '.escapeshellarg($configurationTemporary).' '.escapeshellarg($configurationDestination)
            .' && chmod 600 /etc/workspace_relay/accounts/*.json'
            .' && chown root:root '.escapeshellarg($serviceTemporary)
            .' && mv -f '.escapeshellarg($serviceTemporary).' '.escapeshellarg($serviceDestination)
            .' && systemctl daemon-reload && systemctl enable workspace_relay.service; '
            .'if ! systemctl restart workspace_relay.service >/dev/null 2>&1; then '
            .'printf "__WORKSPACE_RELAY_RESTART_FAILED__ service=%s sub=%s result=%s exec_status=%s listener=%s reason=%s\\n" '
            .'"$(systemctl show -p ActiveState --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(systemctl show -p SubState --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(systemctl show -p Result --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(systemctl show -p ExecMainStatus --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(ss -H -ltn sport = :1028 2>/dev/null | awk \'{print $4}\' | paste -sd, -)" '
            .'"$('.$lastRelayLog.')"; exit 0; fi; '
            .'for attempt in $(seq 1 30); do '
            .'if systemctl is-active --quiet workspace_relay.service; then '
            .'banner=$('.$bannerProbe.'); '
            .'if printf "%s\\n" "$banner" | grep -Eq "^220 .*ESMTP Service Ready$"; then '
            .'echo __WORKSPACE_RELAY_READY__; exit 0; fi; fi; sleep 1; done; '
            .'printf "__WORKSPACE_RELAY_NOT_READY__ service=%s sub=%s result=%s exec_status=%s listener=%s reason=%s\\n" '
            .'"$(systemctl show -p ActiveState --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(systemctl show -p SubState --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(systemctl show -p Result --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(systemctl show -p ExecMainStatus --value workspace_relay.service 2>/dev/null || echo unknown)" '
            .'"$(ss -H -ltn sport = :1028 2>/dev/null | awk \'{print $4}\' | paste -sd, -)" '
            .'"$('.$lastRelayLog.')"; exit 0';
        $activation = $session->exec('bash -c '.escapeshellarg($activationScript).' 2>&1');
        if (! is_string($activation) || ! str_contains($activation, '__WORKSPACE_RELAY_READY__')) {
            $session->exec('rm -f '.escapeshellarg($binaryTemporary).' '.escapeshellarg($configurationTemporary).' '.escapeshellarg($serviceTemporary));
            $diagnostic = preg_match('/__WORKSPACE_RELAY_(?:RESTART_FAILED|NOT_READY)__ ([^\r\n]+)/', (string) $activation, $matches)
                ? trim($matches[1])
                : 'activation command failed before the service became ready';
            $diagnostic = preg_replace('/\b(password|token|secret|private[_ -]?key)\b\s*[=:]\s*\S+/i', '${1}=[redacted]', $diagnostic) ?? $diagnostic;
            $diagnostic = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $diagnostic) ?? $diagnostic;
            $diagnostic = mb_substr($diagnostic, 0, 700);
            throw new RuntimeException('Workspace relay readiness failed after restart: '.$diagnostic.'. Existing Workspace SMTP routes remain disabled until a healthy push succeeds.');
        }
    }

    private function requireRemoteMarker(
        AlphaLinkInstallerSshSession $session,
        string $command,
        string $marker,
        string $message,
    ): void {
        $output = $session->exec('set -e; '.$command);
        if (! is_string($output) || ! str_contains($output, $marker)) {
            throw new RuntimeException($message);
        }
    }
}
