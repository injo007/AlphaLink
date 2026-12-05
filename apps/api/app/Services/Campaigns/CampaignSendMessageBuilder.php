<?php

namespace App\Services\Campaigns;

use App\Models\CampaignRecipientSnapshotItem;
use App\Models\CampaignSendRun;
use App\Models\ManagedServer;
use App\Models\ManagedServerIp;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceCampaignNegative;
use App\Models\WorkspaceCloudShellAccount;
use App\Models\WorkspaceOfferAsset;
use App\Services\Infrastructure\AlphaLinkBulkInstallVmtaPlanner;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Resolve one immutable campaign revision into the PMTA message and route used for delivery. */
class CampaignSendMessageBuilder
{
    public function __construct(
        private readonly AlphaLinkCampaignSendCatalog $catalog,
        private readonly AlphaLinkCampaignTagRenderer $tagRenderer,
        private readonly AlphaLinkBulkInstallVmtaPlanner $vmtaPlanner,
        private readonly AlphaLinkCampaignTrackingTokenBuilder $trackingTokenBuilder,
        private readonly CampaignRedirectUrlPolicy $redirectUrlPolicy,
        private readonly CampaignPersonalizationTags $personalizationTags,
    ) {}

    /** @return array<string, mixed> */
    public function context(CampaignSendRun $run): array
    {
        $run->loadMissing(['campaign', 'revision', 'recipientSnapshot']);
        $revision = $run->revision;
        $setup = data_get($revision?->payload, 'send_setup');
        if (! is_array($setup)) {
            throw ValidationException::withMessages(['campaign' => 'The saved campaign has no send configuration.']);
        }
        $setup = app(CampaignAutoFailoverService::class)->applyFailoverOverridesToSetup($run, $setup);

        $workspace = Workspace::query()->whereKey($run->workspace_id)->where('status', 'active')->firstOrFail();
        $user = User::query()->findOrFail($run->requested_by);
        $membership = $user->workspaces()->whereKey($workspace->getKey())->first();
        if (! $membership) {
            throw ValidationException::withMessages(['campaign' => 'The send owner no longer has access to this workspace.']);
        }
        $role = (string) $membership->pivot->role;
        $route = (string) ($setup['route_option'] ?? '');
        $ipType = (string) ($setup['ip_type'] ?? '');
        $serverIds = array_values(array_map('strval', (array) ($setup['server_ids'] ?? [])));
        $selectedIds = array_values(array_map('strval', (array) ($setup['ip_ids'] ?? [])));
        if (! in_array($route, ['ip', 'vmta', 'smtp', 'domain', 'cloud_shell', 'np'], true) || ! in_array($ipType, ['all', 'ipv4', 'ipv6'], true)) {
            throw ValidationException::withMessages(['send_setup' => 'The saved server route is no longer valid. Edit and save the campaign routing before sending.']);
        }

        $validated = $this->catalog->validateRevisionRouting($workspace, $user, $role, $route, $ipType, $serverIds, $selectedIds);
        if ($route === 'cloud_shell') {
            $accounts = WorkspaceCloudShellAccount::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('user_id', $user->getKey())
                ->where('authorization_status', 'authorized')
                ->whereIn('id', $validated['ip_ids'])
                ->orderBy('email')
                ->get()
                ->values();
            if ($accounts->isEmpty()) {
                throw ValidationException::withMessages(['send_setup.ip_ids' => 'Select at least one authorized Cloud Shell account before sending.']);
            }
            $servers = collect();
            $choicesByServer = collect();
            $port = 0;
        } else {
            $accounts = collect();
            $options = $this->catalog->options($workspace, $user, $role, [
                'server_ids' => $validated['server_ids'],
                'route' => $route,
                'ip_type' => $ipType,
            ]);
            $serversById = $workspace->managedServers()
                ->whereIn('id', $validated['server_ids'])
                ->where('is_active', true)
                ->where('is_installed', true)
                ->get()
                ->keyBy(fn (ManagedServer $server): string => (string) $server->getKey());
            $servers = collect($validated['server_ids'])
                ->map(fn (string $id): ?ManagedServer => $serversById->get($id))
                ->filter()
                ->values();
            if ($servers->count() !== count($validated['server_ids'])) {
                throw ValidationException::withMessages(['send_setup.server_ids' => 'A selected server is no longer active and installed.']);
            }

            $choices = collect($options['ips'] ?? [])
                ->filter(fn (array|object $choice): bool => in_array((string) data_get($choice, 'id'), $validated['ip_ids'], true))
                ->map(fn (array|object $choice): array => (array) $choice)
                ->values();

            $disabledDomains = array_values(array_unique(array_filter(array_map('strtolower', (array) data_get($run->execution_options, 'disabled_domains', [])))));
            if (! empty($disabledDomains)) {
                $healthyChoices = $choices->reject(function (array $choice) use ($disabledDomains): bool {
                    foreach (['vmta_domain', 'dns', 'name', 'username', 'vmta_name', 'pmta_name', 'ip', 'id'] as $key) {
                        $val = strtolower(trim((string) ($choice[$key] ?? '')));
                        if ($val !== '' && in_array($val, $disabledDomains, true)) {
                            return true;
                        }
                    }

                    return false;
                })->values();

                if ($healthyChoices->isNotEmpty()) {
                    $choices = $healthyChoices;
                }
            }

            $choicesByServer = $choices->groupBy(fn (array $choice): string => (string) ($choice['server_id'] ?? ''));
            if (empty($disabledDomains)) {
                foreach ($servers as $server) {
                    if ($choicesByServer->get((string) $server->getKey(), collect())->isEmpty()) {
                        throw ValidationException::withMessages(['send_setup.ip_ids' => 'Every selected server must have at least one selected IP or SMTP route.']);
                    }
                }
            }
            $configuredPort = $workspace->infrastructureSettings?->pmta_port ?? config('infrastructure.pmta_port');
            $port = filter_var($configuredPort, FILTER_VALIDATE_INT);
            if ($port === false || $port < 1 || $port > 65535) {
                throw ValidationException::withMessages(['pmta_port' => 'Configure a valid PMTA SMTP listener port before sending.']);
            }
        }

        $snapshot = $run->recipientSnapshot;
        $offer = $workspace->offers()->whereKey($snapshot->offer_id)->firstOrFail();
        $fromIds = array_values(array_map('intval', (array) ($setup['from_asset_ids'] ?? [])));
        $subjectIds = array_values(array_map('intval', (array) ($setup['subject_asset_ids'] ?? [])));
        $fromAssets = $this->assets($workspace, $fromIds, 'from');
        $subjectAssets = $this->assets($workspace, $subjectIds, 'subject');
        if ($fromIds !== [] && count($fromAssets) !== count($fromIds)) {
            throw ValidationException::withMessages(['send_setup.from_asset_ids' => 'A selected From address is no longer active. Save the campaign with a current From address.']);
        }
        if ($subjectIds !== [] && count($subjectAssets) !== count($subjectIds)) {
            throw ValidationException::withMessages(['send_setup.subject_asset_ids' => 'A selected Subject is no longer active. Save the campaign with a current Subject.']);
        }

        $negative = filled($setup['negative_id'] ?? null)
            ? WorkspaceCampaignNegative::query()->where('workspace_id', $workspace->getKey())->whereKey($setup['negative_id'])->first()
            : null;
        $negativePath = $negative && Storage::disk('local')->exists($negative->path)
            ? Storage::disk('local')->path($negative->path)
            : '';
        $domainFallback = trim((string) ($setup['domain'] ?? ''));
        $context = [
            'run' => $run,
            'campaign' => $run->campaign,
            'revision' => $revision,
            'snapshot' => $snapshot,
            'offer' => $offer,
            'workspace' => $workspace,
            'setup' => $setup,
            'route' => $route,
            'port' => (int) $port,
            'servers' => $servers,
            'cloud_shell_accounts' => $accounts,
            'choices_by_server' => $choicesByServer,
            'from_assets' => $fromAssets,
            'subject_assets' => $subjectAssets,
            'negative_path' => $negativePath,
            'placeholder_rows' => $this->filterDisabledPlaceholderRows(
                (array) ($setup['placeholder_inputs'] ?? $setup['placeholders'] ?? []),
                app(CampaignAutoFailoverService::class)->disabledPlaceholderDomains($run, $setup),
            ),
            'header_template' => $this->headerTemplate((string) ($revision->payload['header'] ?? '')),
            'body_template' => (string) ($revision->payload['body'] ?? $revision->payload['html_body'] ?? ''),
            'return_path' => (string) ($revision->payload['return_path'] ?? ''),
            'domain_fallback' => $domainFallback,
        ];

        if (trim($context['body_template']) === '') {
            throw ValidationException::withMessages(['body' => 'The campaign message body is empty. Edit the campaign and add message content before sending.']);
        }

        return $context;
    }

    /** @return array{server: ?ManagedServer, cloud_shell_account?: WorkspaceCloudShellAccount, header: string, body: string, envelope_from: string, recipient: string, route: array<string, mixed>, unsubscribe_url: string, domain: string} */
    public function build(array $context, CampaignRecipientSnapshotItem $item, string $recipient): array
    {
        if ($context['route'] === 'cloud_shell') {
            return $this->buildCloudShell($context, $item, $recipient);
        }

        $position = (int) $item->position;
        $servers = $context['servers'];
        $serverIndex = ($position - 1) % $servers->count();
        /** @var ManagedServer $server */
        $server = $servers->get($serverIndex);
        $serverChoices = $context['choices_by_server']->get((string) $server->getKey(), collect())->values();
        if ($serverChoices->isEmpty()) {
            $fallbackServer = $servers->first(fn ($s) => $context['choices_by_server']->get((string) $s->getKey(), collect())->isNotEmpty());
            if ($fallbackServer) {
                $server = $fallbackServer;
                $serverChoices = $context['choices_by_server']->get((string) $server->getKey())->values();
            }
        }
        $choiceIndex = $serverChoices->isNotEmpty() ? (intdiv(max(0, $position - 1), max(1, $servers->count())) % $serverChoices->count()) : 0;
        $choice = $serverChoices->get($choiceIndex) ?? $context['choices_by_server']->flatten(1)->first();
        $ipRows = ManagedServerIp::query()
            ->where('workspace_id', $context['workspace']->getKey())
            ->where('managed_server_id', $server->getKey())
            ->where('is_active', true)
            ->with(['domain:id,name,is_our', 'history'])
            ->orderBy('id')
            ->get();
        $primaryIp = $ipRows->first(fn (ManagedServerIp $candidate): bool => (string) $candidate->ip === (string) $server->ip_address)
            ?? $ipRows->first();
        $routeIp = $ipRows->first(fn (ManagedServerIp $candidate): bool => (string) $candidate->getKey() === (string) ($choice['managed_server_ip_id'] ?? $choice['id'] ?? ''))
            ?? $ipRows->first(fn (ManagedServerIp $candidate): bool => (string) $candidate->ip === (string) ($choice['ip'] ?? ''))
            ?? $primaryIp;

        $vmtaName = match ($context['route']) {
            'ip', 'domain' => $this->vmtaPlanner->ipVirtualMtaName((string) ($choice['ip'] ?? '')),
            'smtp', 'vmta' => trim((string) ($choice['pmta_name'] ?? '')),
        };
        if ($vmtaName === '' || preg_match('/\A[A-Za-z0-9_.:-]{1,255}\z/', $vmtaName) !== 1) {
            throw ValidationException::withMessages(['send_setup.ip_ids' => 'The selected PMTA route has no valid pushed Virtual MTA name. Refresh route selections and push the route before sending.']);
        }

        $domain = match ($context['route']) {
            'domain' => trim((string) ($choice['domain'] ?? '')),
            'vmta' => trim((string) ($choice['vmta_domain'] ?? '')),
            default => trim((string) ($context['domain_fallback'] !== ''
                ? $context['domain_fallback']
                : ($choice['dns'] ?? $routeIp?->dns ?? ''))),
        };
        if ($context['route'] === 'vmta' && $domain === '') {
            throw ValidationException::withMessages(['send_setup.ip_ids' => 'The selected VMTA has no configured sending domain.']);
        }
        if ($context['route'] === 'domain' && (! ($choice['is_ready'] ?? false)
            || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)) {
            throw ValidationException::withMessages(['send_setup.ip_ids' => 'The selected sending-domain assignment is no longer active or has no configured DKIM identity. Refresh domain routes before sending.']);
        }

        $from = $context['from_assets'] === [] ? ['id' => 0, 'value' => ''] : $context['from_assets'][($position - 1) % count($context['from_assets'])];
        $subject = $context['subject_assets'] === [] ? ['id' => 0, 'value' => ''] : $context['subject_assets'][($position - 1) % count($context['subject_assets'])];
        $token = $this->campaignToken($context, $item, $choice, $from, $subject);
        $installParameters = $context['route'] === 'domain'
            ? [
                'tracking' => filled($choice['tracking_host'] ?? null),
                'tracking_https_ready' => (bool) ($choice['tracking_https_ready'] ?? false),
                'tracking_host' => (string) ($choice['tracking_host'] ?? ''),
            ]
            : (array) $server->install_parameters;
        $trackingHost = $this->redirectUrlPolicy->readyTrackingHost($installParameters);
        $unsubscribeParameters = ['campaign' => $context['campaign']->getKey(), 'item' => $item->getKey()];
        $trackingParameters = [
            ...$unsubscribeParameters,
            'token' => $token,
            'isp_id' => $context['setup']['isp_id'] ?? null,
            'server_id' => $server->getKey(),
            'ip_id' => $routeIp?->getKey(),
            'domain_id' => $routeIp?->sending_domain_id ?? $choice['sending_domain_id'] ?? null,
            'from_id' => $from['id'] ?? null,
            'subject_id' => $subject['id'] ?? null,
            'creative_id' => $context['setup']['creative_asset_id'] ?? null,
        ];
        if ($trackingHost !== null) {
            $unsubscribeUrl = $this->redirectUrlPolicy->campaignTrackingUnsubscribeUrl($trackingHost, $token);
            $clickUrl = $this->redirectUrlPolicy->campaignTrackingClickUrl($trackingHost, $token);
            $openUrl = $this->redirectUrlPolicy->campaignTrackingOpenUrl($trackingHost, $token);
        } else {
            $expiration = now()->addYears(10);
            $unsubscribeUrl = $this->redirectUrlPolicy->signedApplicationCampaignUrl(
                'public.campaign-unsubscribe', $expiration, $unsubscribeParameters,
            );
            $clickUrl = $this->redirectUrlPolicy->signedApplicationCampaignUrl(
                'public.campaign-click', $expiration, $trackingParameters,
            );
            $openUrl = $this->redirectUrlPolicy->signedApplicationCampaignUrl(
                'public.campaign-open', $expiration, $trackingParameters,
            );
        }
        $tags = [
            'server' => (string) $server->name.(string) $server->getKey(),
            'main_domain' => (string) ($primaryIp?->dns ?: $primaryIp?->domain?->name ?: 'NA'),
            'ip' => (string) ($routeIp?->ip ?: $choice['ip'] ?? $server->ip_address),
            'domain' => $domain,
            'domain_https' => $trackingHost !== null && $this->redirectUrlPolicy->isTrackingHostOrSubdomain($domain, $trackingHost),
            'rdns' => strtolower(rtrim(trim((string) ($routeIp?->history?->ptr ?: $domain)), '.')),
            'idi' => (string) ($routeIp?->getKey() ?? '0'),
            'idd' => (string) ($context['route'] === 'domain'
                ? ($choice['sending_domain_id'] ?? '0')
                : ($routeIp?->sending_domain_id ?? $choice['sending_domain_id'] ?? '0')),
            'ids' => (string) $server->getKey(),
            'ide' => (string) $item->contact_id,
            'to' => $recipient,
            'name' => explode('@', $recipient)[0],
            'from' => (string) $from['value'],
            'subject' => (string) $subject['value'],
            'date' => now()->toRfc2822String(),
            'negative' => $context['negative_path'],
            'token' => $token,
            'boundary' => Str::random(30),
            'reply' => $unsubscribeUrl,
            'click_url' => $clickUrl,
            'open_url' => $openUrl,
            'url' => $clickUrl,
            'unsub' => $unsubscribeUrl,
            'unsubscribe' => $unsubscribeUrl,
            'optout' => $unsubscribeUrl,
            'textarea' => '',
            'smtp' => in_array($context['route'], ['ip', 'smtp'], true) ? (string) ($choice['username'] ?? '') : '',
            'smtp_name' => in_array($context['route'], ['ip', 'smtp'], true) ? (string) ($choice['name'] ?? '') : '',
            'tag' => '',
        ];
        $cache = [];
        $header = $this->tagRenderer->render($context['header_template'], $tags, $context['placeholder_rows'], $position - 1, $cache);
        $body = $this->tagRenderer->render($context['body_template'], $tags, $context['placeholder_rows'], $position - 1, $cache);
        $returnPath = $this->tagRenderer->render($context['return_path'], $tags, $context['placeholder_rows'], $position - 1, $cache);
        $profile = [
            'first_name' => $item->recipient_first_name,
            'last_name' => $item->recipient_last_name,
        ];
        $htmlBody = preg_match('/^\s*content-type\s*:\s*text\/html/im', $header) === 1;
        $header = $this->personalizationTags->personalizeSubjectHeader($header, $profile, $recipient);
        $body = $this->personalizationTags->personalizeBody($body, $profile, $recipient, $htmlBody);
        if ($trackingHost !== null && $this->redirectUrlPolicy->isTrackingHostOrSubdomain($domain, $trackingHost)) {
            $header = $this->redirectUrlPolicy->forceSchemeForHost($header, $domain, 'https');
            $body = $this->redirectUrlPolicy->forceSchemeForHost($body, $domain, 'https');
            $returnPath = $this->redirectUrlPolicy->forceSchemeForHost($returnPath, $domain, 'https');
        }
        if ($context['route'] === 'np' || $server->mta_engine === 'np') {
            $npRoute = $context['route'] === 'smtp' && isset($choice['id'])
                ? 'np_smtp_'.$choice['id']
                : trim((string) ($choice['np_transport'] ?? ''));
            $header = $this->setHeader($header, 'X-AlphaLink-NP-Route', $npRoute !== '' ? $npRoute : 'np_1');
        } else {
            $header = $this->setHeader($header, 'X-virtual-MTA', $vmtaName);
        }
        $header = $this->setHeader($header, 'X-ENVID', $context['run']->getKey().'-'.$position);
        $header = $this->setHeader($header, 'X-JOB', (string) $context['run']->getKey());
        if ($unsubscribeUrl !== '') {
            $header = $this->setHeader($header, 'List-Unsubscribe', '<'.$unsubscribeUrl.'>');
            $header = $this->setHeader($header, 'List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }

        $contentType = collect(preg_split('/\r\n|\r|\n/', $header) ?: [])
            ->first(fn (string $line): bool => preg_match('/^\s*content-type\s*:\s*text\/html/i', $line) === 1);
        if ($unsubscribeUrl !== '') {
            $body = $this->appendUnsubscribe($body, $unsubscribeUrl, $contentType !== null);
        }
        $hasFromHeader = preg_match('/^\s*from\s*:/im', $header) === 1;
        $fromAddress = $hasFromHeader ? $this->headerEmail($header, 'from') : '';
        $smtpCandidate = trim((string) ($choice['username'] ?? ''));
        $fallbackEnvelopeFrom = filter_var($smtpCandidate, FILTER_VALIDATE_EMAIL) !== false
            ? $smtpCandidate
            : ($domain !== '' ? 'bounce@'.$domain : 'noreply@alphalink.local');
        $envelopeFrom = trim($returnPath) === '' ? ($hasFromHeader ? $fromAddress : $fallbackEnvelopeFrom) : $this->emailAddress($returnPath);
        $fieldsToValidate = $hasFromHeader ? ['From' => $fromAddress, 'Return-Path' => $envelopeFrom] : ['Return-Path' => $envelopeFrom];
        foreach ($fieldsToValidate as $label => $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([$label === 'From' ? 'header' : 'return_path' => "The campaign {$label} must resolve to a valid email address using its selected server and SMTP tags."]);
            }
        }
        if ($context['route'] === 'domain') {
            foreach ($fieldsToValidate as $label => $address) {
                $addressDomain = strtolower((string) substr($address, (int) strrpos($address, '@') + 1));
                if ($addressDomain !== strtolower($domain)) {
                    throw ValidationException::withMessages([
                        $label === 'From' ? 'header' : 'return_path' => "The campaign {$label} must use the selected sending domain {$domain}.",
                    ]);
                }
            }
        }
        if (! preg_match('/^\s*to\s*:/im', $header)) {
            $header = rtrim($header)."\nTo: ".$recipient;
        }
        if (! $hasFromHeader && filter_var($smtpCandidate, FILTER_VALIDATE_EMAIL) !== false) {
            $displayName = AlphaLinkCampaignTagRenderer::formatSmtpDisplayName($smtpCandidate, (string) ($choice['name'] ?? ''));
            $header = rtrim($header)."\nFrom: ".($displayName !== '' ? "{$displayName} <{$smtpCandidate}>" : $smtpCandidate);
        }

        return ['server' => $server, 'header' => $header, 'body' => $body, 'envelope_from' => $envelopeFrom, 'recipient' => $recipient, 'route' => $choice, 'unsubscribe_url' => $unsubscribeUrl, 'domain' => $domain];
    }

    /** Build every selected server's first message before the first delivery begins. */
    public function assertReady(CampaignSendRun $run): array
    {
        $context = $this->context($run);
        $firstItem = CampaignRecipientSnapshotItem::query()
            ->where('workspace_id', $run->workspace_id)
            ->where('snapshot_id', $run->recipient_snapshot_id)
            ->where('position', $run->start_position)
            ->with('address')
            ->firstOrFail();
        $address = (string) ($firstItem->address?->email ?? '');
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['recipient_snapshot' => 'The saved recipient address is missing or invalid. Rebuild the recipient snapshot before sending.']);
        }
        if ($context['route'] === 'cloud_shell') {
            foreach ($context['cloud_shell_accounts'] as $index => $account) {
                $position = (int) $run->start_position + $index;
                $probeItem = clone $firstItem;
                $probeItem->setAttribute('position', $position);
                $this->build($context, $probeItem, $address);
            }

            return $context;
        }

        foreach ($context['servers'] as $index => $server) {
            $position = (int) $run->start_position + $index;
            $probeItem = clone $firstItem;
            $probeItem->setAttribute('position', $position);
            $this->build($context, $probeItem, $address);
        }

        return $context;
    }

    /** @return array{server: null, cloud_shell_account: WorkspaceCloudShellAccount, header: string, body: string, envelope_from: string, recipient: string, route: array<string, mixed>, unsubscribe_url: string, domain: string} */
    private function buildCloudShell(array $context, CampaignRecipientSnapshotItem $item, string $recipient): array
    {
        $position = (int) $item->position;
        $accounts = $context['cloud_shell_accounts'];
        $fraction = max(1, (int) ($context['setup']['parameters']['fraction_ip'] ?? $context['setup']['fraction_ip'] ?? 1));
        $accountIndex = intdiv(max(0, $position - 1), $fraction) % $accounts->count();
        /** @var WorkspaceCloudShellAccount $account */
        $account = $accounts->get($accountIndex);
        $domain = substr(strrchr($account->email, '@') ?: '@cloudshell.local', 1);

        $from = $context['from_assets'] === [] ? ['id' => 0, 'value' => ''] : $context['from_assets'][($position - 1) % count($context['from_assets'])];
        $subject = $context['subject_assets'] === [] ? ['id' => 0, 'value' => ''] : $context['subject_assets'][($position - 1) % count($context['subject_assets'])];
        $choice = ['id' => (string) $account->getKey(), 'email' => $account->email];
        $token = $this->campaignToken($context, $item, $choice, $from, $subject);

        $expiration = now()->addYears(10);
        $unsubscribeParameters = ['campaign' => $context['campaign']->getKey(), 'item' => $item->getKey()];
        $trackingParameters = [
            ...$unsubscribeParameters,
            'token' => $token,
            'isp_id' => $context['setup']['isp_id'] ?? null,
            'server_id' => null,
            'ip_id' => null,
            'domain_id' => null,
            'from_id' => $from['id'] ?? null,
            'subject_id' => $subject['id'] ?? null,
            'creative_id' => $context['setup']['creative_asset_id'] ?? null,
        ];
        $unsubscribeUrl = $this->redirectUrlPolicy->signedApplicationCampaignUrl('public.campaign-unsubscribe', $expiration, $unsubscribeParameters);
        $clickUrl = $this->redirectUrlPolicy->signedApplicationCampaignUrl('public.campaign-click', $expiration, $trackingParameters);
        $openUrl = $this->redirectUrlPolicy->signedApplicationCampaignUrl('public.campaign-open', $expiration, $trackingParameters);

        $tags = [
            'server' => 'cloud-shell',
            'main_domain' => $domain,
            'ip' => 'cloud-shell',
            'domain' => $domain,
            'domain_https' => false,
            'rdns' => 'cloud-shell',
            'idi' => '0',
            'idd' => '0',
            'ids' => (string) $account->getKey(),
            'ide' => (string) $item->contact_id,
            'to' => $recipient,
            'name' => explode('@', $recipient)[0],
            'from' => (string) $from['value'],
            'subject' => (string) $subject['value'],
            'date' => now()->toRfc2822String(),
            'negative' => $context['negative_path'],
            'token' => $token,
            'boundary' => Str::random(30),
            'reply' => $unsubscribeUrl,
            'click_url' => $clickUrl,
            'open_url' => $openUrl,
            'url' => $clickUrl,
            'unsub' => $unsubscribeUrl,
            'unsubscribe' => $unsubscribeUrl,
            'optout' => $unsubscribeUrl,
            'textarea' => '',
            'smtp' => $account->email,
            'smtp_name' => AlphaLinkCampaignTagRenderer::formatSmtpDisplayName((string) $account->email, (string) $account->name),
            'tag' => '',
        ];
        $cache = [];
        $header = $this->tagRenderer->render($context['header_template'], $tags, $context['placeholder_rows'], $position - 1, $cache);
        $body = $this->tagRenderer->render($context['body_template'], $tags, $context['placeholder_rows'], $position - 1, $cache);
        $returnPath = $this->tagRenderer->render($context['return_path'], $tags, $context['placeholder_rows'], $position - 1, $cache);
        $profile = ['first_name' => $item->recipient_first_name, 'last_name' => $item->recipient_last_name];
        $htmlBody = preg_match('/^\s*content-type\s*:\s*text\/html/im', $header) === 1;
        $header = $this->personalizationTags->personalizeSubjectHeader($header, $profile, $recipient);
        $body = $this->personalizationTags->personalizeBody($body, $profile, $recipient, $htmlBody);
        if ($unsubscribeUrl !== '') {
            $header = $this->setHeader($header, 'List-Unsubscribe', '<'.$unsubscribeUrl.'>');
            $header = $this->setHeader($header, 'List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            $contentType = collect(preg_split('/\r\n|\r|\n/', $header) ?: [])
                ->first(fn (string $line): bool => preg_match('/^\s*content-type\s*:\s*text\/html/i', $line) === 1);
            $body = $this->appendUnsubscribe($body, $unsubscribeUrl, $contentType !== null);
        }

        $header = preg_replace("/(\r?\n){2,}/", "\r\n", trim($header)) ?? trim($header);
        $hasFromHeader = preg_match('/^\s*from\s*:/im', $header) === 1;
        $fromAddress = $hasFromHeader ? $this->headerEmail($header, 'from') : '';
        $fallbackEnvelopeFrom = filter_var((string) ($account->email ?? ''), FILTER_VALIDATE_EMAIL) !== false
            ? (string) $account->email
            : ($domain !== '' ? 'bounce@'.$domain : 'noreply@alphalink.local');
        $envelopeFrom = trim($returnPath) === '' ? ($hasFromHeader ? $fromAddress : $fallbackEnvelopeFrom) : $this->emailAddress($returnPath);
        $fieldsToValidate = $hasFromHeader ? ['From' => $fromAddress, 'Return-Path' => $envelopeFrom] : ['Return-Path' => $envelopeFrom];
        foreach ($fieldsToValidate as $label => $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([$label === 'From' ? 'header' : 'return_path' => "The campaign {$label} must resolve to a valid email address."]);
            }
        }
        if (! preg_match('/^\s*to\s*:/im', $header)) {
            $header = rtrim($header)."\nTo: ".$recipient;
        }
        $accountEmail = (string) ($account->email ?? '');
        if (! $hasFromHeader && filter_var($accountEmail, FILTER_VALIDATE_EMAIL) !== false) {
            $displayName = AlphaLinkCampaignTagRenderer::formatSmtpDisplayName($accountEmail, (string) ($account->name ?? ''));
            $header = rtrim($header)."\nFrom: ".($displayName !== '' ? "{$displayName} <{$accountEmail}>" : $accountEmail);
        }

        return [
            'server' => null,
            'cloud_shell_account' => $account,
            'header' => $header,
            'body' => $body,
            'envelope_from' => $envelopeFrom,
            'recipient' => $recipient,
            'route' => $choice,
            'unsubscribe_url' => $unsubscribeUrl,
            'domain' => $domain,
        ];
    }

    private function campaignToken(array $context, CampaignRecipientSnapshotItem $item, array $choice, array $from, array $subject): string
    {
        return $this->trackingTokenBuilder->build([
            str_replace('-', '', (string) $context['campaign']->getKey()),
            str_replace('-', '', (string) $context['snapshot']->getKey()),
            str_replace('-', '', (string) $item->contact_id),
            $this->trackingType((string) $item->source_email_type),
            str_replace('-', '', (string) $item->source_list_id),
            (string) ($context['setup']['isp_id'] ?? '0'),
            str_replace('-', '', (string) ($choice['server_id'] ?? '0')),
            str_replace('-', '', (string) ($choice['managed_server_ip_id'] ?? $choice['id'] ?? '0')),
            str_replace('-', '', (string) ($choice['sending_domain_id'] ?? '0')),
            (string) ($from['id'] ?? '0'),
            (string) ($subject['id'] ?? '0'),
            (string) ($context['setup']['creative_asset_id'] ?? '0'),
        ], (string) config('app.name', 'NA'));
    }

    private function trackingType(string $sourceEmailType): string
    {
        return match ($sourceEmailType) {
            'fresh' => 'f',
            'delivery' => 'd',
            'open' => 'o',
            'click' => 'c',
            'lead' => 'l',
            'unsubscribe' => 'u',
            default => substr($sourceEmailType, 0, 1),
        };
    }

    /** @return list<array{id: int, value: string}> */
    private function assets(Workspace $workspace, array $ids, string $type): array
    {
        if ($ids === []) {
            return [];
        }
        $assets = WorkspaceOfferAsset::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('is_active', true)
            ->where('type', $type)
            ->whereIn('id', $ids)
            ->get(['id', 'value'])
            ->keyBy('id');

        return collect($ids)->map(fn (int $id): ?array => $assets->has($id)
            ? ['id' => $id, 'value' => (string) $assets->get($id)->value]
            : null)->filter()->values()->all();
    }

    /**
     * @param  array<int, mixed>  $rows
     * @param  list<string>  $disabledDomains
     * @return array<int, mixed>
     */
    private function filterDisabledPlaceholderRows(array $rows, array $disabledDomains): array
    {
        if ($disabledDomains === [] || $rows === []) {
            return $rows;
        }

        $failoverService = app(CampaignAutoFailoverService::class);
        $matchesDisabled = static function (string $line) use ($disabledDomains, $failoverService): bool {
            foreach ($disabledDomains as $disabledDomain) {
                if ($failoverService->lineMatchesDomain($line, $disabledDomain)) {
                    return true;
                }
            }

            return false;
        };

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            if (is_array($row['data'] ?? null)) {
                $rows[$index]['data'] = array_values(array_filter(
                    $row['data'],
                    static fn ($line): bool => ! $matchesDisabled((string) $line),
                ));
            }
            if (is_string($row['data_text'] ?? null)) {
                $lines = preg_split('/\r\n|\r|\n/', $row['data_text']) ?: [];
                $kept = array_values(array_filter(
                    $lines,
                    static fn (string $line): bool => trim($line) !== '' && ! $matchesDisabled($line),
                ));
                $rows[$index]['data_text'] = implode("\n", $kept);
            }
        }

        return $rows;
    }

    private function headerTemplate(string $header): string
    {
        $header = str_replace(["\r\n", "\r"], "\n", $header);
        $header = preg_replace('/^\s*to\s*:\s*.*$/im', 'To: [to]', $header) ?? $header;
        if (! preg_match('/^\s*to\s*:/im', $header)) {
            $header = rtrim($header)."\nTo: [to]";
        }

        return $header;
    }

    private function setHeader(string $header, string $name, string $value): string
    {
        $header = preg_replace('/^'.preg_quote($name, '/').'\s*:[^\n]*(?:\n[ \t][^\n]*)*/im', '', $header) ?? $header;

        return rtrim($header, "\n")."\n{$name}: {$value}";
    }

    private function headerEmail(string $header, string $field): string
    {
        $line = collect(preg_split('/\r\n|\r|\n/', $header) ?: [])
            ->first(fn (string $line): bool => preg_match('/^\s*'.preg_quote($field, '/').'\s*:/i', $line) === 1);

        return $line === null ? '' : $this->emailAddress((string) preg_replace('/^\s*'.preg_quote($field, '/').'\s*:\s*/i', '', $line));
    }

    private function emailAddress(string $value): string
    {
        if (preg_match('/<\s*([^<>]+)\s*>/', $value, $matches) === 1) {
            return trim($matches[1]);
        }

        return trim($value);
    }

    private function appendUnsubscribe(string $body, string $url, bool $html): string
    {
        if ($html) {
            $footer = '<p><a href="'.e($url).'">Unsubscribe</a></p>';
            if (preg_match('/<\/body\s*>/i', $body) === 1) {
                return preg_replace('/<\/body\s*>/i', $footer.'</body>', $body, 1) ?? $body.$footer;
            }

            return $body.$footer;
        }

        return rtrim($body)."\n\nUnsubscribe: {$url}\n";
    }
}
