@extends('layouts.admin-shell')

@section('title', 'Campaigns')

@section('content')
    <div class="block block-rounded campaign-register-page">
        <div class="block-header campaign-register-page-header">
            <div class="campaign-register-heading">
                <span class="campaign-register-heading-icon" aria-hidden="true"><i class="fas fa-paper-plane"></i></span>
                <div class="campaign-register-heading-copy">
                    <span class="campaign-register-eyebrow">EMAIL OPERATIONS</span>
                    <h1 class="block-title">My Campaigns</h1>
                    <p>{{ $showOperatorCampaigns ? 'Review campaign activity for workspace operators.' : 'Review campaigns, delivery progress, and send readiness.' }}</p>
                </div>
            </div>
            <span class="campaign-hero-illustration" aria-hidden="true"><i class="fas fa-paper-plane"></i></span>
            <div class="block-options d-flex align-items-center">
                <form method="GET" action="{{ route('console.campaigns.index', $workspace->id) }}" class="campaign-availability-controls" aria-label="Campaign availability filter">
                    <input type="hidden" name="from" value="{{ $from->toDateString() }}">
                    <input type="hidden" name="to" value="{{ $to->toDateString() }}">
                    @if ($search !== '')
                        <input type="hidden" name="q" value="{{ $search }}">
                    @endif
                    <input type="hidden" name="per_page" value="{{ $perPage }}">
                    @if ($activeOnly)
                        <input type="hidden" name="send_state" value="active">
                    @endif
                    <div class="custom-control custom-switch custom-control-danger custom-control-inline mb-0">
                        <input id="campaign-disabled" name="disabled" value="1" type="checkbox" class="custom-control-input" @checked($showDisabled) onchange="this.form.submit()">
                        <label class="custom-control-label" for="campaign-disabled">SHOW DISABLED</label>
                    </div>
                    <button id="campaign-analytics-visibility-toggle" class="campaign-analytics-visibility-toggle" type="button" aria-controls="campaign-intelligence" aria-expanded="true" data-storage-key="alphalink:campaign-analytics:{{ $workspace->getKey() }}">
                        <i class="fas fa-chart-bar" aria-hidden="true"></i><span>Hide analytics</span>
                    </button>
                    @if ($isAdmin)
                        <div class="campaign-operator-filter" aria-label="Operator campaign filter">
                            <label class="custom-control custom-switch campaign-operator-toggle" for="campaign-operator-campaigns">
                                <input id="campaign-operator-campaigns" name="view_operator_campaigns" value="1" type="checkbox" class="custom-control-input" @checked($showOperatorCampaigns) onchange="this.form.submit()">
                                <span class="custom-control-label">Show operator campaigns</span>
                            </label>
                            @if ($showOperatorCampaigns)
                                <label class="sr-only" for="campaign-operator-select">Select operator</label>
                                <select id="campaign-operator-select" class="form-control form-control-sm" name="operator_id" aria-label="Select operator" onchange="this.form.submit()">
                                    <option value="">All operators</option>
                                    @foreach ($operatorUsers as $operator)
                                        <option value="{{ $operator->id }}" @selected($selectedOperatorId === (int) $operator->id)>{{ $operator->name ?: $operator->username }}{{ ! $operator->is_active ? ' (Inactive)' : '' }}</option>
                                    @endforeach
                                </select>
                            @endif
                        </div>
                    @endif
                </form>
                <button type="button" class="btn-block-option" data-toggle="block-option" data-action="fullscreen_toggle" aria-label="Toggle campaign register fullscreen">
                    <i class="si si-size-fullscreen" aria-hidden="true"></i>
                </button>
            </div>
        </div>
        <div class="block-content block-content-full">
            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <strong>Campaign send was not started.</strong>
                    <ul class="mb-0 mt-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div id="campaign-auto-test-feedback" class="alert d-none" role="status" aria-live="polite"></div>

            @if ($showOperatorCampaigns)
                <p class="campaign-operator-view-note" role="status"><i class="fas fa-eye" aria-hidden="true"></i> Read-only view for {{ $selectedOperator ? ($selectedOperator->name ?: $selectedOperator->username) : 'all workspace operators' }}. Campaign actions stay with the campaign owner/operator.</p>
            @endif

            <div class="campaign-workspace-grid">
                <main class="campaign-register-main" aria-label="Campaign operations">
                    <section class="campaign-overview" aria-label="Campaign overview">
                        <article class="campaign-overview-card campaign-overview-total">
                            <span class="campaign-overview-icon" aria-hidden="true"><i class="fas fa-paper-plane"></i></span>
                            <span class="campaign-overview-copy"><span>Total Campaigns</span><strong data-campaign-overview-value="total">{{ number_format($campaignOverview['total']) }}</strong><small>In selected date range</small></span>
                        </article>
                        <article class="campaign-overview-card campaign-overview-active" title="Active means enabled and available to launch; active send runs are shown separately.">
                            <span class="campaign-overview-icon" aria-hidden="true"><i class="fas fa-play"></i></span>
                            <span class="campaign-overview-copy"><span>Active</span><strong data-campaign-overview-value="active">{{ number_format($campaignOverview['active']) }}</strong><small>Enabled for launch</small></span>
                        </article>
                        <article class="campaign-overview-card campaign-overview-paused">
                            <span class="campaign-overview-icon" aria-hidden="true"><i class="fas fa-pause"></i></span>
                            <span class="campaign-overview-copy"><span>Paused</span><strong data-campaign-overview-value="paused">{{ number_format($campaignOverview['paused']) }}</strong><small>Disabled campaigns</small></span>
                        </article>
                        <article class="campaign-overview-card campaign-overview-completed" title="Counts campaigns with a completed send run in the selected date range.">
                            <span class="campaign-overview-icon" aria-hidden="true"><i class="fas fa-check"></i></span>
                            <span class="campaign-overview-copy"><span>Completed</span><strong data-campaign-overview-value="completed">{{ number_format($campaignOverview['completed']) }}</strong><small>Completed send runs</small></span>
                        </article>
                        <article class="campaign-overview-card campaign-overview-issues" title="Includes failed or review-required sends and failed recipient preparation.">
                            <span class="campaign-overview-icon" aria-hidden="true"><i class="fas fa-exclamation-triangle"></i></span>
                            <span class="campaign-overview-copy"><span>Issues</span><strong data-campaign-overview-value="issues">{{ number_format($campaignOverview['issues']) }}</strong><small>Failed or needs review</small></span>
                        </article>
                    </section>

            <div class="d-flex flex-wrap align-items-center justify-content-between mb-2 campaign-register-toolbar">
                <div class="d-flex align-items-center campaign-register-actions">
                    <form method="GET" action="{{ route('console.campaigns.index', $workspace->id) }}" class="form-inline mr-2" aria-label="Campaign rows per page">
                        <input type="hidden" name="from" value="{{ $from->toDateString() }}">
                        <input type="hidden" name="to" value="{{ $to->toDateString() }}">
                        @if ($search !== '')
                            <input type="hidden" name="q" value="{{ $search }}">
                        @endif
                        @if ($showDisabled)
                            <input type="hidden" name="disabled" value="1">
                        @endif
                        @if ($activeOnly)
                            <input type="hidden" name="send_state" value="active">
                        @endif
                        @if ($showOperatorCampaigns)
                            <input type="hidden" name="view_operator_campaigns" value="1">
                            @if ($selectedOperatorId)
                                <input type="hidden" name="operator_id" value="{{ $selectedOperatorId }}">
                            @endif
                        @endif
                        <label class="sr-only" for="campaign-per-page">Rows per page</label>
                        <select id="campaign-per-page" name="per_page" class="form-control form-control-sm" onchange="this.form.submit()" aria-label="Show campaign rows">
                            @foreach ([20, 50, 100] as $pageSize)
                                <option value="{{ $pageSize }}" @selected($perPage === $pageSize)>Show {{ $pageSize }} rows</option>
                            @endforeach
                        </select>
                    </form>
                    @if ($canOperateCampaigns)
                        <a class="btn btn-sm btn-alt-primary campaign-register-create" href="{{ route('console.campaigns.create', $workspace->id) }}" title="Create campaign"><i class="fas fa-plus" aria-hidden="true"></i><span>New campaign</span></a>
                    @endif
                    @php
                        $campaignBrowseQuery = request()->except(['page', 'send_state']);
                        if (! $activeOnly) {
                            $campaignBrowseQuery['send_state'] = 'active';
                        }
                        $campaignBrowseUrl = route('console.campaigns.index', array_merge([$workspace->id], $campaignBrowseQuery));
                    @endphp
                    <a class="btn btn-sm campaign-register-active {{ $activeOnly ? 'btn-primary' : 'btn-alt-secondary' }}" href="{{ $campaignBrowseUrl }}" title="{{ $activeOnly ? 'Show all campaigns' : 'Show active campaign sends' }}" aria-label="{{ $activeOnly ? 'Show all campaigns' : 'Show active campaign sends' }}"><i class="fas fa-paper-plane mr-1" aria-hidden="true"></i>{{ $activeOnly ? 'All campaigns' : 'Active sends' }} <span class="badge badge-light ml-1">{{ $activeSendCount }}</span></a>
                    <a class="btn btn-sm btn-alt-secondary campaign-register-active" href="{{ $campaignLogsUrl }}" title="Review campaign tests, updates, and send history"><i class="fas fa-history mr-1" aria-hidden="true"></i>Campaign logs</a>
                    @if ($canManageVisibleCampaigns)
                        <button class="btn btn-sm btn-alt-danger campaign-register-icon-action" type="submit" form="campaign-bulk-form" id="campaign-bulk-disable-open" disabled title="Select campaigns to disable" aria-label="Disable selected campaigns"><i class="fas fa-trash" aria-hidden="true"></i></button>
                    @endif
                    <a class="btn btn-sm btn-alt-secondary campaign-register-icon-action" href="{{ request()->fullUrl() }}" title="Reload campaign register" aria-label="Reload campaign register"><i class="fas fa-sync-alt" aria-hidden="true"></i></a>
                </div>
                <form id="campaign-filter-form" method="GET" action="{{ route('console.campaigns.index', $workspace->id) }}" class="form-inline mb-2 campaign-register-filters" aria-label="Filter campaigns" data-analytics-date-range-form data-storage-key="campaigns" data-min-date="none" novalidate>
                    <input type="hidden" name="per_page" value="{{ $perPage }}">
                    @if ($showDisabled)
                        <input type="hidden" name="disabled" value="1">
                    @endif
                    @if ($activeOnly)
                        <input type="hidden" name="send_state" value="active">
                    @endif
                    @if ($showOperatorCampaigns)
                        <input type="hidden" name="view_operator_campaigns" value="1">
                        @if ($selectedOperatorId)
                            <input type="hidden" name="operator_id" value="{{ $selectedOperatorId }}">
                        @endif
                    @endif
                    <label for="analytics-dates" class="mr-1">Date</label>
                    <input id="analytics-dates" type="text" class="form-control form-control-sm mr-2 campaign-date-range" value="{{ $from->toDateString() }} - {{ $to->toDateString() }}" readonly aria-label="Choose campaign date range">
                    <input type="hidden" name="from" value="{{ $from->toDateString() }}">
                    <input type="hidden" name="to" value="{{ $to->toDateString() }}">
                    <label class="sr-only" for="campaign-search">Search campaigns</label>
                    <div class="campaign-search-control">
                        <input id="campaign-search" name="q" type="search" class="form-control form-control-sm" value="{{ $search }}" maxlength="120" placeholder="Search.." aria-label="Search campaigns">
                        <button id="campaign-search-clear" class="campaign-search-clear" type="button" aria-label="Clear campaign search" title="Clear search" hidden><i class="fas fa-times" aria-hidden="true"></i></button>
                    </div>
                    <button class="btn btn-sm btn-alt-secondary ml-1" type="submit" title="Apply campaign filters" aria-label="Apply campaign filters"><i class="fas fa-search" aria-hidden="true"></i></button>
                    @if ($canOperateCampaigns)
                        <a class="campaign-register-test-link" href="{{ route('console.campaigns.test-draft.create', $workspace->id) }}" aria-label="New test message"><i class="far fa-envelope" aria-hidden="true"></i><span>New test message</span></a>
                    @endif
                </form>
            </div>
            @if ($activeOnly)
                <p class="small text-muted mb-2" role="status">Showing campaigns with an active send, including campaigns created outside the selected date range. Stop prevents new recipients from starting; an in-progress SMTP message may finish.</p>
            @endif
            @if ($canManageVisibleCampaigns)
                <div class="d-flex align-items-center flex-wrap px-3 py-2 mb-2" style="gap: 8px; border: 1px solid var(--co-border, #e1def4); border-radius: 13px; background: var(--co-surface, #fff); box-shadow: var(--co-shadow, 0 2px 8px rgba(20,25,55,.04));" id="campaign-bulk-toolbar">
                    <span id="campaign-selection-count" class="small font-weight-bold text-muted mr-2" aria-live="polite">0 selected</span>
                    <button type="button" class="btn btn-sm btn-alt-success" id="campaign-bulk-start" disabled><i class="fas fa-play mr-1" aria-hidden="true"></i>Start</button>
                    <button type="button" class="btn btn-sm btn-alt-warning" id="campaign-bulk-pause" disabled><i class="fas fa-pause mr-1" aria-hidden="true"></i>Pause</button>
                    <button type="button" class="btn btn-sm btn-alt-danger" id="campaign-bulk-stop" disabled><i class="fas fa-stop mr-1" aria-hidden="true"></i>Stop</button>
                    <button type="submit" form="campaign-bulk-form" class="btn btn-sm btn-alt-danger" id="campaign-bulk-delete-btn" disabled><i class="fas fa-trash mr-1" aria-hidden="true"></i>Delete</button>
                </div>
            @else
                <div id="campaign-selection-count" class="text-muted small mb-2" aria-live="polite" hidden></div>
            @endif

            <form id="campaign-bulk-form" method="POST" action="{{ route('console.campaigns.bulk-disable', $workspace->id) }}" @if (! $canManageVisibleCampaigns) hidden @endif>
                @csrf
                @method('PATCH')
            </form>

            <div class="table-responsive campaign-register-table-wrap" tabindex="0" role="region" aria-label="Campaign register. Scroll horizontally to view every column.">
                <table class="table table-sm table-hover campaign-register-table" aria-label="My campaigns">
                    <thead>
                        <tr>
                            <th scope="col" data-campaign-column="select">
                                @if ($canManageVisibleCampaigns)
                                    <input id="campaign-select-all" type="checkbox" aria-label="Select all campaigns on this page" form="campaign-bulk-form">
                                @else
                                    <input id="campaign-select-all" class="sr-only" type="checkbox" disabled aria-label="Campaign selection unavailable in read-only access">
                                @endif
                            </th>
                            <th scope="col" data-campaign-column="campaign">#</th>
                            <th scope="col" data-campaign-column="isp">ISP</th>
                            <th scope="col" data-campaign-column="offer">OFFER</th>
                            <th scope="col" data-campaign-column="server">SERVER</th>
                            <th scope="col" data-campaign-column="actions">ACTIONS</th>
                            <th scope="col" data-campaign-column="progress">PROGRESS</th>
                            <th scope="col" data-campaign-column="send">SEND</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($campaigns as $campaign)
                            @php
                                $register = $campaign->send_register ?? [];
                                $ispName = trim((string) ($register['isp'] ?? ''));
                                $ispKey = strtolower($ispName);
                                $ispIcon = match (true) {
                                    str_contains($ispKey, 'gmail'), str_contains($ispKey, 'google') => 'fab fa-google campaign-isp-brand-google',
                                    str_contains($ispKey, 'yahoo') => 'fab fa-yahoo campaign-isp-brand-yahoo',
                                    str_contains($ispKey, 'outlook'), str_contains($ispKey, 'hotmail'), str_contains($ispKey, 'microsoft'), str_contains($ispKey, 'live.com') => 'fab fa-microsoft campaign-isp-brand-microsoft',
                                    str_contains($ispKey, 'apple'), str_contains($ispKey, 'icloud') => 'fab fa-apple campaign-isp-brand-apple',
                                    str_contains($ispKey, 'proton') => 'fas fa-shield-alt campaign-isp-brand-proton',
                                    default => 'fas fa-envelope campaign-isp-brand-generic',
                                };
                                $sendRun = $campaign->send_run;
                                $sendActive = $sendRun && in_array($sendRun->state, ['planned', 'running'], true);
                            @endphp
                            <tr data-campaign-focus-id="{{ $campaign->id }}" tabindex="0" aria-label="{{ $showOperatorCampaigns ? 'Campaign '.$campaign->name : 'Show analytics for '.$campaign->name }}" title="{{ $showOperatorCampaigns ? 'Operator campaign · read only' : 'Select this campaign to view its analytics' }}">
                                <td data-campaign-column="select">
                                    @if ($canManageVisibleCampaigns)
                                        <input class="campaign-row-select" type="checkbox" name="campaign_ids[]" value="{{ $campaign->id }}" form="campaign-bulk-form" aria-label="Select campaign {{ $campaign->name }}"
                                            data-send-state="{{ $sendRun?->state ?? '' }}"
                                            data-send-ready="{{ $campaign->send_ready ? '1' : '0' }}"
                                            data-send-url="{{ route('console.campaigns.send', [$workspace->id, $campaign->id]) }}"
                                            data-pause-url="{{ $sendRun ? route('console.campaigns.send-pause', [$workspace->id, $campaign->id, $sendRun->id]) : '' }}"
                                            data-resume-url="{{ $sendRun ? route('console.campaigns.send-resume', [$workspace->id, $campaign->id, $sendRun->id]) : '' }}"
                                            data-stop-url="{{ $sendRun ? route('console.campaigns.send-stop', [$workspace->id, $campaign->id, $sendRun->id]) : '' }}">
                                    @endif
                                </td>
                                <td data-campaign-column="campaign">
                                    @if ($canManageVisibleCampaigns)
                                        <a class="campaign-row-number" href="{{ route('console.campaigns.show', [$workspace->id, $campaign->id]) }}" title="{{ $campaign->name }} · created {{ $campaign->created_at?->format('Y-m-d H:i') }}">{{ $campaign->campaign_number ?? (($campaigns->firstItem() ?? 1) + $loop->index) }}</a>
                                    @else
                                        <span class="campaign-row-number">{{ $campaign->campaign_number ?? (($campaigns->firstItem() ?? 1) + $loop->index) }}</span>
                                    @endif
                                    @if (($register['configured'] ?? false) && ! empty($register['routes_summary']['route_option']))
                                        @php
                                            $routeOptionTag = (string) $register['routes_summary']['route_option'];
                                            $routeOptionLabel = $routeOptionTag === 'cloud_shell' ? 'CS' : strtoupper($routeOptionTag);
                                        @endphp
                                        <span class="badge badge-info ml-1" title="Route option: {{ $routeOptionLabel }}">{{ $routeOptionLabel }}</span>
                                    @endif
                                    <div class="small text-muted">{{ $campaign->name }}</div>
                                    @if ($showOperatorCampaigns)
                                        <div class="small text-muted">{{ $campaign->creator?->name ?: ($campaign->creator?->username ?: 'Unknown operator') }}</div>
                                    @endif
                                </td>
                                <td data-campaign-column="isp">
                                    @if (! $canOperateCampaigns)
                                        <span class="text-muted">Hidden</span>
                                    @elseif ($ispName !== '')
                                        @php
                                            $ispAudienceLists = $register['audience_lists'] ?? [];
                                            $ispAudienceCount = count($ispAudienceLists);
                                            $campaignDisplayRef = '#'.($campaign->campaign_number ?? (($campaigns->firstItem() ?? 1) + $loop->index)).' · '.$campaign->name;
                                        @endphp
                                        <button
                                            type="button"
                                            class="campaign-isp-trigger"
                                            data-campaign-isp-popover
                                            data-campaign-id="{{ $campaign->id }}"
                                            data-campaign-ref="{{ $campaignDisplayRef }}"
                                            data-isp-name="{{ $ispName }}"
                                            data-isp-icon="{{ $ispIcon }}"
                                            data-country="{{ $register['country'] ?? 'ALL' }}"
                                            data-audience-lists="{{ json_encode($ispAudienceLists) }}"
                                            aria-haspopup="dialog"
                                            aria-expanded="false"
                                            aria-controls="campaign-isp-popover"
                                            title="{{ $ispName }} · Click to view selected lists ({{ $ispAudienceCount }})"
                                            aria-label="View selected lists for {{ $campaign->name }} ({{ $ispName }}, {{ $ispAudienceCount }} selected)"
                                        >
                                            <span class="campaign-isp-brand"><i class="{{ $ispIcon }}" aria-hidden="true"></i></span>
                                            @if ($ispAudienceCount > 0)
                                                <span class="campaign-isp-count">{{ $ispAudienceCount }}</span>
                                            @endif
                                        </button>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td data-campaign-column="offer">{{ $canOperateCampaigns ? ($register['offer'] ?? '—') : 'Hidden' }}</td>
                                <td data-campaign-column="server">
                                    @if ($canOperateCampaigns)
                                        @forelse (($register['servers'] ?? []) as $serverName)
                                            <span class="badge badge-primary">{{ $serverName }}</span>
                                        @empty
                                            —
                                        @endforelse
                                    @else
                                        <span class="text-muted">Hidden</span>
                                    @endif
                                </td>
                                <td data-campaign-column="actions">
                                    @if ($canManageVisibleCampaigns)
                                    @if ($campaign->kind !== 'transactional' && ($register['configured'] ?? false))
                                        <select id="campaign-send-type-{{ $campaign->id }}" class="sr-only" name="send_type" form="campaign-auto-test-{{ $campaign->id }}" aria-label="Stored send type for {{ $campaign->name }}" hidden>
                                            @foreach (['delay' => 'DELAY', 'delayp' => 'DELAYP', 'delayps' => 'DELAYPS', 'hs' => 'HS', 'hsp' => 'HSP', 'hsps' => 'HSPS', 'pickup' => 'PICKUP', 'pickups' => 'PICKUPS'] as $sendType => $sendTypeLabel)
                                                <option value="{{ $sendType }}" @selected(($register['send_type'] ?? 'delay') === $sendType)>{{ $sendTypeLabel }}</option>
                                            @endforeach
                                        </select>
                                        <form id="campaign-auto-test-{{ $campaign->id }}" method="POST" action="{{ route('console.campaigns.auto-test', [$workspace->id, $campaign->id]) }}" class="d-none" data-campaign-auto-test-form data-logs-url="{{ route('console.campaigns.show', [$workspace->id, $campaign->id]) }}#campaign-test-logs" data-ip-count="{{ count($campaign->latestRevision?->payload['send_setup']['ip_ids'] ?? []) }}" data-send-type-selector="campaign-send-type-{{ $campaign->id }}" data-submit-button="campaign-auto-test-submit-{{ $campaign->id }}">
                                            @csrf
                                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        </form>
                                    @endif
                                    <div class="campaign-register-row-actions" role="group" aria-label="Actions for {{ $campaign->name }}">
                                        <a class="btn btn-link btn-sm campaign-register-icon-action" href="{{ route('console.campaigns.show', [$workspace->id, $campaign->id]) }}" title="Open saved draft" aria-label="Open {{ $campaign->name }}"><i class="fas fa-eye" aria-hidden="true"></i></a>
                                        <a class="btn btn-link btn-sm campaign-register-icon-action" href="{{ route('console.campaigns.show', [$workspace->id, $campaign->id]) }}#campaign-test-logs" title="Open campaign test logs" aria-label="Open test logs for {{ $campaign->name }}"><i class="fas fa-history" aria-hidden="true"></i></a>
                                        @if ($campaign->kind === 'transactional')
                                            <a class="btn btn-link btn-sm campaign-register-icon-action" href="{{ route('console.campaigns.show', [$workspace->id, $campaign->id]) }}#test-email" title="Send one test email through Symfony Mailer" aria-label="Open test email for {{ $campaign->name }}"><i class="far fa-paper-plane" aria-hidden="true"></i></a>
                                        @elseif (($register['configured'] ?? false))
                                            <button id="campaign-auto-test-submit-{{ $campaign->id }}" class="btn btn-link btn-sm campaign-register-icon-action" type="submit" form="campaign-auto-test-{{ $campaign->id }}" title="Test saved campaign settings" aria-label="Test {{ $campaign->name }}"><i class="far fa-paper-plane" aria-hidden="true"></i></button>
                                        @else
                                            <button class="btn btn-link btn-sm campaign-register-icon-action" type="button" disabled title="Save Email Test addresses, Header and server settings to test this campaign." aria-label="Test unavailable for {{ $campaign->name }}"><i class="far fa-paper-plane" aria-hidden="true"></i></button>
                                        @endif
                                        @if ($campaign->kind === 'marketing')
                                            <a class="btn btn-link btn-sm campaign-register-icon-action" href="{{ route('console.campaigns.edit', [$workspace->id, $campaign->id]) }}" title="Edit campaign" aria-label="Edit {{ $campaign->name }}"><i class="fas fa-edit" aria-hidden="true"></i></a>
                                            <button type="button" class="btn btn-link btn-sm campaign-register-icon-action" data-campaign-quick-edit-open data-quick-edit-url="{{ route('console.campaigns.quick-edit', [$workspace->id, $campaign->id]) }}" data-quick-edit-update-url="{{ route('console.campaigns.quick-edit.update', [$workspace->id, $campaign->id]) }}" title="Quick Edit (Header, Body, IPs, Delay, Send Type) without interrupting send" aria-label="Quick edit {{ $campaign->name }}"><i class="fas fa-sliders-h" aria-hidden="true"></i></button>
                                        @endif
                                        <button type="button" class="btn btn-link btn-sm campaign-register-icon-action" data-campaign-routes-open data-campaign-name="{{ $campaign->name }}" data-campaign-routes="{{ json_encode($register['routes_summary'] ?? ['route_option' => 'ip', 'domains' => [], 'ips' => []]) }}" title="View domains & IPs used" aria-label="View domains and IPs for {{ $campaign->name }}"><i class="fas fa-network-wired" aria-hidden="true"></i></button>
                                    @endif
                                    @unless ($showOperatorCampaigns)
                                        <button type="button" class="btn btn-link btn-sm campaign-register-icon-action" data-campaign-statistics-toggle data-campaign-id="{{ $campaign->id }}" aria-expanded="false" aria-controls="campaign-statistics-{{ $campaign->id }}" data-statistics-url="{{ route('console.campaign-statistics.index', [$workspace->id, 'campaign_id' => $campaign->id, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'inline' => 1]) }}" title="Show campaign statistics and focus analytics" aria-label="Show statistics for {{ $campaign->name }}"><i class="fas fa-chart-bar" aria-hidden="true"></i></button>
                                        <button type="button" class="btn btn-link btn-sm campaign-register-icon-action" data-campaign-telemetry-toggle data-campaign-id="{{ $campaign->id }}" aria-expanded="false" aria-controls="campaign-telemetry-{{ $campaign->id }}" data-telemetry-url="{{ route('console.campaigns.telemetry', [$workspace->id, $campaign->id]) }}" data-restore-url="{{ route('console.campaigns.telemetry.restore-domain', [$workspace->id, $campaign->id]) }}" data-restore-all-url="{{ route('console.campaigns.telemetry.restore-all', [$workspace->id, $campaign->id]) }}" data-clear-events-url="{{ route('console.campaigns.telemetry.clear-events', [$workspace->id, $campaign->id]) }}" title="Live Telemetry & Failover Process" aria-label="Show live telemetry for {{ $campaign->name }}"><i class="fas fa-heartbeat text-info" aria-hidden="true"></i></button>
                                    @endunless
                                    @if ($canOperateCampaigns)
                                        @if ($campaign->kind === 'marketing' && ($register['configured'] ?? false))
                                            <a class="btn btn-link btn-sm campaign-register-icon-action" href="{{ route('console.campaigns.clone', [$workspace->id, $campaign->id]) }}" data-campaign-clone-open title="Clone campaign" aria-label="Clone {{ $campaign->name }}" aria-haspopup="dialog"><i class="fas fa-clone" aria-hidden="true"></i></a>
                                        @else
                                            <button type="button" class="btn btn-link btn-sm campaign-register-icon-action" disabled title="Only campaigns with a saved audience setup can be cloned." aria-label="Clone unavailable for {{ $campaign->name }}"><i class="fas fa-clone" aria-hidden="true"></i></button>
                                        @endif
                                        <button type="button" class="btn btn-link btn-sm campaign-register-icon-action {{ $campaign->is_active ? 'campaign-register-icon-action-danger' : 'campaign-register-icon-action-success' }} campaign-status-open" data-campaign-name="{{ $campaign->name }}" data-next-active="{{ $campaign->is_active ? '0' : '1' }}" data-status-url="{{ route('console.campaigns.status', [$workspace->id, $campaign->id]) }}" title="{{ $sendActive ? 'Stop the active send before disabling this campaign.' : ($campaign->is_active ? 'Disable campaign' : 'Restore campaign') }}" aria-label="{{ $sendActive ? 'Stop active send before disabling '.$campaign->name : ($campaign->is_active ? 'Disable ' : 'Restore ').$campaign->name }}" @disabled($sendActive)><i class="{{ $campaign->is_active ? 'fas fa-trash' : 'fas fa-trash-restore' }}" aria-hidden="true"></i></button>
                                    @endif
                                    </div>
                                </td>
                                <td data-campaign-column="progress">
                                    @php
                                        $sendProcessed = $sendRun
                                            ? (int) $sendRun->accepted_count + (int) $sendRun->rejected_count + (int) $sendRun->suppressed_count + (int) $sendRun->uncertain_count
                                            : 0;
                                        $sendPercent = $sendRun && $sendRun->recipient_count > 0
                                            ? min(100, (int) floor($sendProcessed * 100 / $sendRun->recipient_count))
                                            : 0;
                                    @endphp
                                    @if ($campaign->status === 'preparing_snapshot')
                                        <span class="badge badge-primary" data-snapshot-state>PREPARING SUPPRESSION</span>
                                        <div class="progress campaign-progress-track" role="progressbar" aria-label="Campaign suppression preparation" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ (int) $campaign->snapshot_build_percent }}" @if ($canManageVisibleCampaigns) data-campaign-snapshot-progress data-progress-url="{{ route('console.campaigns.snapshot-progress', [$workspace->id, $campaign->id]) }}" @endif>
                                            <div class="progress-bar progress-bar-striped progress-bar-animated" style="width: {{ max(5, (int) $campaign->snapshot_build_percent) }}%"></div>
                                        </div>
                                        <div class="small text-muted" data-snapshot-summary>{{ $canOperateCampaigns ? 'Preparing the cloned recipient list…' : 'Recipient preparation is underway.' }}</div>
                                        <div class="small text-danger" data-snapshot-error hidden></div>
                                    @elseif ($campaign->status === 'snapshot_failed')
                                        <span class="badge badge-danger">PREPARATION FAILED</span>
                                        <div class="small text-danger">{{ $campaign->snapshot_build_error ?? 'Recipient preparation failed.' }}</div>
                                        @if ($canManageVisibleCampaigns)
                                            <a class="small" href="{{ route('console.campaigns.show', [$workspace->id, $campaign->id]) }}">Review and retry</a>
                                        @else
                                            <span class="small text-muted">Contact an operator to review.</span>
                                        @endif
                                    @elseif ($sendRun)
                                        <span class="badge {{ in_array($sendRun->state, ['completed', 'running'], true) ? 'badge-primary' : (in_array($sendRun->state, ['needs_review', 'paused'], true) ? 'badge-warning' : (in_array($sendRun->state, ['failed', 'ended'], true) ? 'badge-danger' : 'badge-secondary')) }}" data-send-state>{{ strtoupper(str_replace('_', ' ', $sendRun->state)) }}</span>
                                        <div class="progress campaign-progress-track" role="progressbar" aria-label="Campaign send progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $sendPercent }}" @if ($canManageVisibleCampaigns && in_array($sendRun->state, ['planned', 'running'], true)) data-campaign-send-progress data-progress-url="{{ route('console.campaigns.send-progress', [$workspace->id, $campaign->id, $sendRun->id]) }}" @endif>
                                            <div class="progress-bar {{ $sendRun->state === 'needs_review' ? 'bg-warning' : ($sendRun->state === 'failed' ? 'bg-danger' : '') }}" style="width: {{ $sendPercent }}%"></div>
                                        </div>
                                        <div class="small text-muted" data-send-summary>{{ $sendProcessed }} / {{ $sendRun->recipient_count }} · {{ $sendRun->accepted_count }} accepted · {{ $sendRun->rejected_count }} rejected · {{ $sendRun->suppressed_count }} suppressed · {{ $sendRun->uncertain_count }} uncertain</div>
                                        @if ($canManageVisibleCampaigns && in_array($sendRun->state, ['planned', 'running'], true))
                                            <div class="small text-muted" data-send-next data-sleep-email="{{ (int) ($register['sleep_email'] ?? 0) }}" data-next-batch-at="{{ $sendRun->execution_options['next_batch_at'] ?? '' }}">{{ $sendRun->state === 'planned' ? 'Waiting for send worker…' : ((int) ($register['sleep_email'] ?? 0) > 0 ? 'Pacing: '.(int) $register['sleep_email'].' ms between recipients.' : 'Processing next batch…') }}</div>
                                        @endif
                                        @if ($canManageVisibleCampaigns && $sendRun->last_smtp_error)
                                            <div class="small text-danger">Latest SMTP rejection: {{ $sendRun->last_smtp_error }}</div>
                                        @endif
                                        @if ($sendRun->state === 'failed')
                                            <div class="small text-danger">The sender stopped before completion. Review the latest error and retry only if no recipients were accepted.</div>
                                        @elseif ($sendRun->state === 'needs_review')
                                            <div class="small text-warning">Some SMTP outcomes are uncertain. This revision is locked to prevent duplicate delivery.</div>
                                        @elseif ($sendRun->state === 'stopped')
                                            <div class="small text-muted">Stopped by an operator. Accepted messages remain sent; clone or revise before sending again.</div>
                                        @endif
                                    @else
                                        <span class="badge badge-secondary">DRAFT</span><div class="small text-muted">No send recorded</div>
                                    @endif
                                </td>
                                <td class="text-nowrap campaign-send-cell" data-campaign-column="send">
                                    @if ($canManageVisibleCampaigns)
                                        <div class="d-flex align-items-center justify-content-between flex-wrap mb-1" style="gap: 4px;">
                                            <div>
                                                @if ($campaign->is_restricted)
                                                    <span class="badge badge-warning">RESTRICTED</span>
                                                @elseif ($sendRun && in_array($sendRun->state, ['planned', 'running'], true))
                                                    <span class="badge badge-primary">{{ $sendRun->state === 'planned' ? 'QUEUED' : 'SENDING' }}</span>
                                                @elseif ($sendRun && $sendRun->state === 'paused')
                                                    <span class="badge badge-warning">PAUSED</span>
                                                @elseif ($sendRun && $sendRun->state === 'ended')
                                                    <span class="badge badge-danger">ENDED (NO DOMAINS)</span>
                                                @elseif ($sendRun && in_array($sendRun->state, ['completed', 'needs_review'], true))
                                                    <span class="badge badge-secondary">REVISION SENT</span>
                                                @elseif ($campaign->send_ready)
                                                    <span class="badge badge-success">READY TO SEND</span>
                                                @elseif ($campaign->status === 'preparing_snapshot')
                                                    <span class="badge badge-primary">PREPARING</span>
                                                @else
                                                    <span class="badge badge-warning">SEND NOT READY</span>
                                                @endif
                                            </div>
                                            <div class="d-flex align-items-center" style="gap: 4px;">
                                                @foreach (($register['pmta_panels'] ?? []) as $panel)
                                                    <a class="btn btn-link btn-sm campaign-send-icon-action" href="{{ $panel['url'] }}" target="_blank" rel="noopener noreferrer" title="Open PMTA Web Monitor on {{ $panel['name'] }}" aria-label="Open PMTA Web Monitor on {{ $panel['name'] }}"><i class="fas fa-server" aria-hidden="true"></i></a>
                                                @endforeach
                                                <a class="btn btn-link btn-sm campaign-send-icon-action" href="{{ route('console.campaigns.visitors', [$workspace->id, $campaign->id]) }}" title="Open campaign visitor logs" aria-label="Open visitor logs for {{ $campaign->name }}"><i class="fas fa-eye" aria-hidden="true"></i></a>
                                            </div>
                                        </div>
                                        @if ($campaign->is_restricted)
                                            <button type="button" class="btn btn-link btn-sm campaign-send-icon-action" disabled title="This campaign is restricted. Unrestrict it from Campaign Logs before starting a new send." aria-label="Campaign restricted; new sends are blocked"><i class="fas fa-ban text-warning" aria-hidden="true"></i></button>
                                        @elseif ($sendRun && in_array($sendRun->state, ['planned', 'running'], true))
                                            <div class="campaign-send-controls">
                                                <form method="POST" action="{{ route('console.campaigns.send-pause', [$workspace->id, $campaign->id, $sendRun->id]) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-warning btn-sm campaign-send-pause" title="Pause sending {{ $campaign->name }}" aria-label="Pause sending {{ $campaign->name }}"><i class="fas fa-pause mr-1" aria-hidden="true"></i>PAUSE</button>
                                                </form>
                                                <button type="button" class="btn btn-danger btn-sm campaign-send-danger" data-campaign-stop-open data-campaign-name="{{ $campaign->name }}" data-stop-url="{{ route('console.campaigns.send-stop', [$workspace->id, $campaign->id, $sendRun->id]) }}" aria-label="Stop sending {{ $campaign->name }}"><i class="fas fa-stop mr-1" aria-hidden="true"></i>STOP</button>
                                            </div>
                                        @elseif ($sendRun && in_array($sendRun->state, ['paused', 'ended'], true))
                                            <div class="campaign-send-controls">
                                                <form method="POST" action="{{ route('console.campaigns.send-resume', [$workspace->id, $campaign->id, $sendRun->id]) }}" class="d-inline">
                                                    @csrf
                                                    <button type="submit" class="btn btn-success btn-sm campaign-send-resume" title="Resume sending {{ $campaign->name }}" aria-label="Resume sending {{ $campaign->name }}"><i class="fas fa-play mr-1" aria-hidden="true"></i>RESUME</button>
                                                </form>
                                                <button type="button" class="btn btn-danger btn-sm campaign-send-danger" data-campaign-stop-open data-campaign-name="{{ $campaign->name }}" data-stop-url="{{ route('console.campaigns.send-stop', [$workspace->id, $campaign->id, $sendRun->id]) }}" aria-label="Stop sending {{ $campaign->name }}"><i class="fas fa-stop mr-1" aria-hidden="true"></i>STOP</button>
                                            </div>
                                        @elseif ($sendRun && in_array($sendRun->state, ['completed', 'needs_review'], true))
                                            <button type="button" class="btn btn-link btn-sm campaign-send-icon-action" disabled title="This revision already has a send record. Revise or clone the campaign before sending again." aria-label="Campaign revision already sent"><i class="fas fa-paper-plane text-muted" aria-hidden="true"></i></button>
                                        @elseif ($campaign->send_ready)
                                            <form method="POST" action="{{ route('console.campaigns.send', [$workspace->id, $campaign->id]) }}" class="d-inline" data-campaign-send-form>
                                                @csrf
                                                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                                <button type="submit" class="btn btn-success btn-sm campaign-send-primary" title="Send the saved campaign through its selected PMTA routes" aria-label="Send {{ $campaign->name }}"><i class="fas fa-paper-plane mr-1" aria-hidden="true"></i>SEND</button>
                                            </form>
                                        @elseif ($campaign->status === 'preparing_snapshot')
                                            <button type="button" class="btn btn-link btn-sm campaign-send-icon-action" disabled title="Suppression and recipient preparation are running." aria-label="Campaign preparation running"><i class="fas fa-spinner fa-spin text-primary" aria-hidden="true"></i></button>
                                        @else
                                            <button type="button" class="btn btn-link btn-sm campaign-send-icon-action" disabled title="The campaign must have a completed recipient snapshot and valid saved server routes before sending." aria-label="Send not ready"><i class="fas fa-paper-plane text-muted" aria-hidden="true"></i></button>
                                        @endif
                                    @else
                                        <span class="text-muted small">Read only</span>
                                    @endif
                                </td>
                            </tr>
                            <tr id="campaign-statistics-{{ $campaign->id }}" data-campaign-statistics-panel hidden>
                                <td colspan="8" data-campaign-colspan>
                                    <section class="campaign-statistics-dropdown" aria-label="Statistics for {{ $campaign->name }}">
                                        <div data-statistics-content role="status" aria-live="polite">Loading campaign statistics…</div>
                                    </section>
                                </td>
                            </tr>
                            <tr id="campaign-telemetry-{{ $campaign->id }}" data-campaign-telemetry-panel hidden>
                                <td colspan="8" data-campaign-colspan class="p-0 border-top-0">
                                    <section class="campaign-telemetry-dropdown p-3 bg-light border-bottom" aria-label="Live Telemetry for {{ $campaign->name }}">
                                        <div data-telemetry-content role="status" aria-live="polite">Loading telemetry and failover status…</div>
                                    </section>
                                </td>
                            </tr>
                        @empty
                            <tr data-campaign-empty-row><td colspan="8" class="text-center text-muted" data-campaign-colspan>No data available in table</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="campaign-register-scroll-note"><i class="fas fa-arrows-left-right" aria-hidden="true"></i> Scroll horizontally to view all campaign fields and actions.</p>

            <div class="d-flex justify-content-end mt-2">{{ $campaigns->links() }}</div>
            <p class="text-muted small mb-0">Showing {{ $campaigns->firstItem() ?? 0 }} to {{ $campaigns->lastItem() ?? 0 }} of {{ $campaigns->total() }} campaigns in the selected date range.</p>
                </main>

                <aside id="campaign-intelligence" class="campaign-intelligence" aria-label="Campaign intelligence">
                    <section class="campaign-intelligence-card campaign-analytics-card" data-campaign-analytics data-aggregate-url="{{ route('console.campaign-statistics.index', array_merge([$workspace->id], ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'register' => 1], $operatorCampaignViewQuery ?? [])) }}">
                        <header class="campaign-intelligence-heading">
                            <span class="campaign-intelligence-heading-icon" aria-hidden="true"><i class="fas fa-chart-bar"></i></span>
                            <div><h2>Campaign Analytics</h2><p>Attributed engagement for the selected period</p></div>
                            <label class="sr-only" for="campaign-analytics-select">Select campaign for analytics and Campaign Information</label>
                            <select id="campaign-analytics-select" class="campaign-analytics-select" aria-label="Select campaign for analytics and Campaign Information">
                                <option value="all">All campaigns</option>
                                @foreach ($campaigns as $analyticsCampaign)
                                    <option value="{{ $analyticsCampaign->id }}" data-name="{{ $analyticsCampaign->name }}" data-id="{{ substr($analyticsCampaign->id, 0, 8) }}"
                                        @if ($canOperateCampaigns)
                                            data-offer="{{ $analyticsCampaign->send_register['offer'] ?? '—' }}" data-isp="{{ $analyticsCampaign->send_register['isp'] ?? '—' }}" data-server="{{ implode(', ', $analyticsCampaign->send_register['servers'] ?? []) ?: '—' }}" data-send-type="{{ strtoupper($analyticsCampaign->send_register['send_type'] ?? '—') }}" data-total-send="{{ $analyticsCampaign->send_register['total_send'] ?? '—' }}" data-fraction-ip="{{ $analyticsCampaign->send_register['fraction_ip'] ?? '—' }}" data-sleep-email="{{ $analyticsCampaign->send_register['sleep_email'] ?? '—' }}" data-sleep-ip="{{ $analyticsCampaign->send_register['sleep_ip'] ?? '—' }}" data-seed-every="{{ $analyticsCampaign->send_register['seed_every'] ?? '—' }}" data-send-type-input="campaign-send-type-{{ $analyticsCampaign->id }}" data-send-type-editable="{{ $analyticsCampaign->kind === 'marketing' && ($analyticsCampaign->send_register['configured'] ?? false) ? '1' : '0' }}"
                                        @else
                                            data-send-type-editable="0"
                                        @endif
                                        data-send-state="{{ strtoupper(str_replace('_', ' ', $analyticsCampaign->send_run?->state ?? $analyticsCampaign->status)) }}" data-created="{{ $analyticsCampaign->created_at?->format('M j, Y') ?? '—' }}">{{ $analyticsCampaign->name }}</option>
                                @endforeach
                            </select>
                        </header>
                        <div class="campaign-analytics-period"><i class="far fa-calendar-alt" aria-hidden="true"></i><span>{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }}</span></div>
                        <div class="campaign-analytics-metrics" aria-live="polite">
                            <article class="campaign-analytics-metric metric-opens"><span class="metric-icon" aria-hidden="true"><i class="far fa-envelope"></i></span><span><small>Opens</small><strong data-campaign-metric="opens">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-clicks"><span class="metric-icon" aria-hidden="true"><i class="fas fa-mouse-pointer"></i></span><span><small>Clicks</small><strong data-campaign-metric="clicks">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-leads"><span class="metric-icon" aria-hidden="true"><i class="fas fa-users"></i></span><span><small>Leads</small><strong data-campaign-metric="leads">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-sent" title="Recipient attempts accepted by the SMTP transport"><span class="metric-icon" aria-hidden="true"><i class="fas fa-paper-plane"></i></span><span><small>Sent</small><strong data-campaign-metric="sent">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-deliveries" title="Delivery feedback events imported from PMTA"><span class="metric-icon" aria-hidden="true"><i class="fas fa-inbox"></i></span><span><small>Delivered</small><strong data-campaign-metric="deliveries">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-unsubscribes"><span class="metric-icon" aria-hidden="true"><i class="fas fa-user-minus"></i></span><span><small>Unsubs</small><strong data-campaign-metric="unsubscribes">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-bounces"><span class="metric-icon" aria-hidden="true"><i class="fas fa-exclamation-triangle"></i></span><span><small>Bounces</small><strong data-campaign-metric="bounces">—</strong></span></article>
                            <article class="campaign-analytics-metric metric-soft-bounces"><span class="metric-icon" aria-hidden="true"><i class="fas fa-layer-group"></i></span><span><small>Soft Bounces</small><strong data-campaign-metric="soft_bounces">—</strong></span></article>
                        </div>
                        <div class="campaign-chart-heading">
                            <h3>Engagement Over Time</h3>
                            <div class="campaign-chart-tabs" role="group" aria-label="Engagement chart metric">
                                <button type="button" data-campaign-series="opens" aria-pressed="true">Opens</button>
                                <button type="button" data-campaign-series="clicks" aria-pressed="false">Clicks</button>
                                <button type="button" data-campaign-series="leads" aria-pressed="false">Leads</button>
                            </div>
                        </div>
                        <div class="campaign-engagement-chart" data-campaign-engagement-chart role="img" aria-label="Campaign opens over time"></div>
                        <p class="campaign-analytics-status" data-campaign-analytics-status role="status" aria-live="polite">Loading campaign activity…</p>
                        <p class="campaign-analytics-coverage">Sent = SMTP accepted. Delivered and bounce counts use imported PMTA feedback; engagement is unique tracked activity.</p>
                    </section>

                    <section class="campaign-intelligence-card campaign-information-card" aria-labelledby="campaign-information-title">
                        <header class="campaign-intelligence-heading campaign-information-heading">
                            <span class="campaign-intelligence-heading-icon" aria-hidden="true"><i class="fas fa-info-circle"></i></span>
                            <div><h2 id="campaign-information-title" data-campaign-info-title>Campaign Information</h2><p data-campaign-info-name>All campaigns</p></div>
                        </header>
                        <dl class="campaign-information-grid" data-campaign-information-details hidden>
                            <div><dt><i class="fas fa-fingerprint" aria-hidden="true"></i>Campaign ID</dt><dd data-campaign-info="id">All</dd></div>
                            <div><dt><i class="fas fa-calendar-alt" aria-hidden="true"></i>Created</dt><dd data-campaign-info="created">—</dd></div>
                            <div><dt><i class="fas fa-tag" aria-hidden="true"></i>Offer</dt><dd data-campaign-info="offer">—</dd></div>
                            <div><dt><i class="fas fa-paper-plane" aria-hidden="true"></i>Send type</dt><dd><span data-campaign-info="send-type">—</span><select class="campaign-information-send-type" data-campaign-info-send-type aria-label="Send type for selected campaign" hidden disabled>
                                @foreach (['delay' => 'DELAY', 'delayp' => 'DELAYP', 'delayps' => 'DELAYPS', 'hs' => 'HS', 'hsp' => 'HSP', 'hsps' => 'HSPS', 'pickup' => 'PICKUP', 'pickups' => 'PICKUPS'] as $sendType => $sendTypeLabel)
                                    <option value="{{ $sendType }}">{{ $sendTypeLabel }}</option>
                                @endforeach
                            </select></dd></div>
                            <div><dt><i class="fas fa-globe" aria-hidden="true"></i>ISP</dt><dd data-campaign-info="isp">—</dd></div>
                            <div><dt><i class="fas fa-server" aria-hidden="true"></i>Server</dt><dd data-campaign-info="server">—</dd></div>
                            <div><dt><i class="fas fa-users" aria-hidden="true"></i>Total to send</dt><dd data-campaign-info="total-send">—</dd></div>
                            <div><dt><i class="fas fa-layer-group" aria-hidden="true"></i>IP fraction</dt><dd data-campaign-info="fraction-ip">—</dd></div>
                            <div><dt><i class="far fa-clock" aria-hidden="true"></i>Email wait (s)</dt><dd data-campaign-info="sleep-email">—</dd></div>
                            <div><dt><i class="far fa-clock" aria-hidden="true"></i>IP wait (s)</dt><dd data-campaign-info="sleep-ip">—</dd></div>
                            <div><dt><i class="fas fa-seedling" aria-hidden="true"></i>Seed every</dt><dd data-campaign-info="seed-every">—</dd></div>
                            <div><dt><i class="fas fa-wave-square" aria-hidden="true"></i>Latest status</dt><dd data-campaign-info="send-state">—</dd></div>
                        </dl>
                        <dl class="campaign-information-grid campaign-aggregate-grid" data-campaign-aggregate-summary>
                            <div><dt><i class="fas fa-paper-plane" aria-hidden="true"></i>Sent (SMTP accepted)</dt><dd data-campaign-aggregate-metric="sent">—</dd></div>
                            <div><dt><i class="fas fa-inbox" aria-hidden="true"></i>Delivered (PMTA)</dt><dd data-campaign-aggregate-metric="deliveries">—</dd></div>
                            <div><dt><i class="far fa-envelope" aria-hidden="true"></i>Opens</dt><dd data-campaign-aggregate-metric="opens">—</dd></div>
                            <div><dt><i class="fas fa-mouse-pointer" aria-hidden="true"></i>Clicks</dt><dd data-campaign-aggregate-metric="clicks">—</dd></div>
                            <div><dt><i class="fas fa-user-minus" aria-hidden="true"></i>Unsubscribes</dt><dd data-campaign-aggregate-metric="unsubscribes">—</dd></div>
                            <div><dt><i class="fas fa-users" aria-hidden="true"></i>Leads</dt><dd data-campaign-aggregate-metric="leads">—</dd></div>
                            <div><dt><i class="fas fa-exclamation-triangle" aria-hidden="true"></i>Bounces</dt><dd data-campaign-aggregate-metric="bounces">—</dd></div>
                            <div><dt><i class="fas fa-layer-group" aria-hidden="true"></i>Soft bounces</dt><dd data-campaign-aggregate-metric="soft_bounces">—</dd></div>
                        </dl>
                    </section>
                </aside>
            </div>
        </div>
    </div>

    <dialog id="campaign-status-dialog" aria-labelledby="campaign-status-title" aria-describedby="campaign-status-description" class="campaign-status-dialog">
        <h2 id="campaign-status-title">Change campaign availability</h2>
        <p id="campaign-status-description"></p>
        <form id="campaign-status-form" method="POST" action="">
            @csrf
            @method('PATCH')
            <input id="campaign-status-value" type="hidden" name="is_active" value="">
            <div class="d-flex justify-content-end">
                <button type="button" class="btn btn-alt-secondary mr-2" id="campaign-status-cancel">Cancel</button>
                <button type="submit" class="btn btn-primary" id="campaign-status-confirm">Continue</button>
            </div>
        </form>
    </dialog>

    <dialog id="campaign-stop-dialog" aria-labelledby="campaign-stop-title" aria-describedby="campaign-stop-description" class="campaign-status-dialog">
        <h2 id="campaign-stop-title">Stop campaign send</h2>
        <p id="campaign-stop-description"></p>
        <form id="campaign-stop-form" method="POST" action="">
            @csrf
            <div class="d-flex justify-content-end">
                <button type="button" class="btn btn-alt-secondary mr-2" id="campaign-stop-cancel">Keep sending</button>
                <button type="submit" class="btn btn-danger" id="campaign-stop-confirm">Stop sending</button>
            </div>
        </form>
    </dialog>

    <dialog id="campaign-action-dialog" aria-labelledby="campaign-action-title" aria-describedby="campaign-action-description" class="campaign-status-dialog">
        <h2 id="campaign-action-title"></h2>
        <p id="campaign-action-description"></p>
        <div class="d-flex justify-content-end">
            <button type="button" class="btn btn-alt-secondary mr-2" id="campaign-action-cancel">Cancel</button>
            <button type="button" class="btn btn-primary" id="campaign-action-confirm">Continue</button>
        </div>
    </dialog>

    <dialog id="campaign-bulk-dialog" aria-labelledby="campaign-bulk-title" aria-describedby="campaign-bulk-description" class="campaign-status-dialog">
        <h2 id="campaign-bulk-title">Disable selected campaigns</h2>
        <p id="campaign-bulk-description">The selected drafts will be removed from the active campaign register. Stop any active send before disabling its campaign.</p>
        <div class="d-flex justify-content-end">
            <button type="button" class="btn btn-alt-secondary mr-2" id="campaign-bulk-cancel">Cancel</button>
            <button type="button" class="btn btn-danger" id="campaign-bulk-confirm">Disable campaigns</button>
        </div>
    </dialog>

    <dialog id="campaign-clone-dialog" class="campaign-clone-dialog" aria-labelledby="campaign-clone-dialog-title" aria-modal="true">
        <div class="campaign-clone-dialog-header">
            <h2 id="campaign-clone-dialog-title">CLONE CAMPAIGN</h2>
            <button type="button" class="btn btn-sm btn-alt-secondary" data-campaign-clone-dialog-close aria-label="Close clone campaign dialog"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div id="campaign-clone-dialog-content" aria-live="polite">
            <p class="text-muted mb-0">Loading campaign settings…</p>
        </div>
    </dialog>

    <dialog id="campaign-routes-dialog" class="campaign-clone-dialog" aria-labelledby="campaign-routes-dialog-title" aria-modal="true">
        <div class="campaign-clone-dialog-header">
            <div>
                <h2 id="campaign-routes-dialog-title">Domains &amp; IPs</h2>
                <p id="campaign-routes-dialog-subtitle" class="text-muted small mb-0"></p>
            </div>
            <button type="button" class="btn btn-sm btn-alt-secondary" data-campaign-routes-close aria-label="Close domains and IPs dialog"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <div id="campaign-routes-dialog-content">
            <div class="mb-3">
                <div class="small font-weight-bold text-uppercase text-muted mb-1">Domains Used</div>
                <div id="campaign-routes-domains" class="d-flex flex-wrap" style="gap: 6px;"></div>
            </div>
            <div>
                <div class="small font-weight-bold text-uppercase text-muted mb-1">IPs / Routes Used</div>
                <div class="table-responsive" style="max-height: 320px;">
                    <table class="table table-sm table-bordered mb-0">
                        <thead>
                            <tr>
                                <th>Server</th>
                                <th>IP / Route</th>
                                <th>Domain</th>
                                <th>rDNS</th>
                            </tr>
                        </thead>
                        <tbody id="campaign-routes-ips-body"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </dialog>

    <dialog id="campaign-quick-edit-dialog" class="campaign-clone-dialog" aria-labelledby="campaign-quick-edit-title" aria-modal="true">
        <div class="campaign-clone-dialog-header">
            <div>
                <h2 id="campaign-quick-edit-title">Quick Edit Campaign</h2>
                <p id="campaign-quick-edit-subtitle" class="text-muted small mb-0">Update header, body, IPs, delay, or send type without interrupting the active send.</p>
            </div>
            <button type="button" class="btn btn-sm btn-alt-secondary" data-campaign-quick-edit-close aria-label="Close quick edit dialog"><i class="fas fa-times" aria-hidden="true"></i></button>
        </div>
        <form id="campaign-quick-edit-form">
            @csrf
            <div id="campaign-quick-edit-feedback" class="alert d-none mb-2 py-2 px-3 small" role="alert"></div>
            <div class="form-row">
                <div class="form-group col-md-4 mb-2">
                    <label for="campaign-qe-send-type">Send Type</label>
                    <select id="campaign-qe-send-type" name="send_type" class="form-control form-control-sm">
                        @foreach (['delay' => 'DELAY', 'delayp' => 'DELAYP', 'delayps' => 'DELAYPS', 'hs' => 'HS', 'hsp' => 'HSP', 'hsps' => 'HSPS', 'pickup' => 'PICKUP', 'pickups' => 'PICKUPS'] as $st => $stLabel)
                            <option value="{{ $st }}">{{ $stLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-4 mb-2">
                    <label for="campaign-qe-sleep-email">Delay Email (ms)</label>
                    <input id="campaign-qe-sleep-email" name="sleep_email" type="number" min="0" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-4 mb-2">
                    <label for="campaign-qe-sleep-ip">Delay IP (ms)</label>
                    <input id="campaign-qe-sleep-ip" name="sleep_ip" type="number" min="0" class="form-control form-control-sm">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group col-md-3 mb-2">
                    <label for="campaign-qe-total-send">Total Send</label>
                    <input id="campaign-qe-total-send" name="total_send" type="number" min="1" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-3 mb-2">
                    <label for="campaign-qe-fraction-ip">Fraction IP</label>
                    <input id="campaign-qe-fraction-ip" name="fraction_ip" type="number" min="1" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-3 mb-2">
                    <label for="campaign-qe-seed-every">Test / Seed Every</label>
                    <input id="campaign-qe-seed-every" name="seed_every" type="number" min="0" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-3 mb-2">
                    <label for="campaign-qe-bounce-limit">Bounce Limit</label>
                    <input id="campaign-qe-bounce-limit" name="bounce_limit" type="number" min="0" class="form-control form-control-sm">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group col-md-4 mb-2">
                    <label for="campaign-qe-duplicate-data">Duplicate Data</label>
                    <input id="campaign-qe-duplicate-data" name="duplicate_data" type="number" min="1" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-8 mb-2">
                    <label for="campaign-qe-ips">Selected IPs / Routes</label>
                    <select id="campaign-qe-ips" name="ip_ids[]" class="form-control form-control-sm" multiple size="4"></select>
                </div>
            </div>
            <div class="border rounded p-2 mb-2 bg-light" id="qe-failover-card">
                <div class="d-flex align-items-center justify-content-between flex-wrap">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-shield-alt text-primary mr-2" aria-hidden="true"></i>
                        <strong class="small">Automated PMTA Deferral Failover (Circuit Breaker)</strong>
                    </div>
                    <div class="d-flex align-items-center">
                        <span id="qe-failover-pattern-count" class="badge badge-primary mr-2 d-none">0 queue errors</span>
                        <div class="custom-control custom-switch mb-0">
                            <input type="checkbox" class="custom-control-input" id="qe-auto-failover-toggle" name="auto_failover_enabled" value="1">
                            <label class="custom-control-label small font-weight-bold" for="qe-auto-failover-toggle">Enable</label>
                        </div>
                    </div>
                </div>
                <div id="qe-auto-failover-options" class="d-none mt-2 pt-2 border-top">
                    <input id="qe-failover-error-patterns" name="failover_error_patterns" type="hidden" value="">
                    <div class="d-flex align-items-center justify-content-between mb-1">
                        <label for="qe-failover-error-input" class="small font-weight-bold mb-0">Target Queue &amp; Deferral Errors</label>
                        <div class="small">
                            <button type="button" id="qe-failover-reset-defaults" class="btn btn-link btn-sm p-0 mr-2">Reset defaults</button>
                            <button type="button" id="qe-failover-clear-all" class="btn btn-link btn-sm text-muted p-0">Clear all</button>
                        </div>
                    </div>
                    <div id="qe-failover-tags-list" class="d-flex flex-wrap border rounded bg-white p-2 mb-2" style="gap: 6px; min-height: 38px;"></div>
                    <div class="input-group input-group-sm mb-2">
                        <input id="qe-failover-error-input" type="text" class="form-control" placeholder="Add queue error or SMTP code (e.g. 451, try again later)">
                        <div class="input-group-append">
                            <button type="button" id="qe-failover-error-add" class="btn btn-primary"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Add Error</button>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center mb-2" style="gap: 5px;">
                        <span class="small text-muted font-weight-bold mr-1">Quick add:</span>
                        @foreach (['421', '451', '452', 'rate limit', 'too many connections', 'temporarily deferred', 'user complaints', 'try again later', 'over quota', 'blocked'] as $preset)
                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" style="border-radius: 999px; font-size: 10px;" data-qe-failover-preset="{{ $preset }}">+ {{ $preset }}</button>
                        @endforeach
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-6 mb-1">
                            <label for="qe-failover-threshold" class="small font-weight-bold mb-1">Error Threshold</label>
                            <input id="qe-failover-threshold" name="failover_threshold" type="number" min="1" max="500" class="form-control form-control-sm" value="5">
                        </div>
                        <div class="form-group col-md-6 mb-1 d-flex align-items-center pt-3">
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="qe-failover-purge-spool" name="failover_purge_spool" value="1">
                                <label class="custom-control-label small" for="qe-failover-purge-spool">Purge PMTA Queue on Failover</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="form-group mb-2">
                <label for="campaign-qe-header">Header</label>
                <textarea id="campaign-qe-header" name="header" rows="5" class="form-control form-control-sm font-mono" required></textarea>
            </div>
            <div class="form-group mb-2">
                <label for="campaign-qe-body">Body (HTML)</label>
                <textarea id="campaign-qe-body" name="body" rows="6" class="form-control form-control-sm font-mono" required></textarea>
            </div>
            <div class="d-flex justify-content-end" style="gap: 8px;">
                <button class="btn btn-alt-secondary" type="button" data-campaign-quick-edit-close>Cancel</button>
                <button id="campaign-qe-submit" class="btn btn-primary" type="submit"><i class="fas fa-save mr-1" aria-hidden="true"></i>Save Changes</button>
            </div>
        </form>
    </dialog>

    <div id="campaign-isp-popover" class="campaign-isp-popover" role="dialog" aria-modal="false" aria-labelledby="campaign-isp-popover-title" hidden>
        <div class="campaign-isp-popover-head">
            <div class="campaign-isp-popover-identity">
                <span id="campaign-isp-popover-brand" class="campaign-isp-popover-brand" aria-hidden="true"><i class="fas fa-envelope"></i></span>
                <div class="campaign-isp-popover-title-wrap">
                    <div class="campaign-isp-popover-eyebrow">
                        <span id="campaign-isp-popover-isp">ISP</span>
                        <span id="campaign-isp-popover-country" class="campaign-isp-popover-country" hidden>ALL</span>
                    </div>
                    <h3 id="campaign-isp-popover-title" class="campaign-isp-popover-title">Lists</h3>
                </div>
            </div>
            <div class="campaign-isp-popover-actions">
                <button type="button" id="campaign-isp-popover-copy" class="campaign-isp-popover-icon-btn" title="Copy selected list names" aria-label="Copy selected list names" hidden>
                    <i class="far fa-copy" aria-hidden="true"></i>
                </button>
                <button type="button" id="campaign-isp-popover-close" class="campaign-isp-popover-icon-btn" title="Close (Esc)" aria-label="Close selected lists popup">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>
        </div>
        <div id="campaign-isp-popover-search-wrap" class="campaign-isp-popover-search-wrap" hidden>
            <i class="fas fa-search campaign-isp-popover-search-icon" aria-hidden="true"></i>
            <input type="search" id="campaign-isp-popover-search" class="campaign-isp-popover-search" placeholder="Filter lists or segment type…" aria-label="Filter selected audience lists">
        </div>
        <div id="campaign-isp-popover-body" class="campaign-isp-popover-body"></div>
        <div id="campaign-isp-popover-foot" class="campaign-isp-popover-foot">
            <span id="campaign-isp-popover-summary"></span>
            <span class="campaign-isp-popover-hint">ESC to close</span>
        </div>
    </div>
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('console-assets/vendor/daterangepicker/daterangepicker.css') }}">
    <style>
        body.command-os-shell .campaign-register-page-header { position: relative; isolation: isolate; overflow: hidden; min-height: 124px; background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)), var(--co-surface) 52%, color-mix(in srgb, var(--co-blue) 8%, var(--co-surface))); }
        body.command-os-shell .campaign-register-page-header::before { position: absolute; z-index: -1; inset: -65% -5% -55% 28%; border-radius: 50%; background: radial-gradient(ellipse at 52% 50%, color-mix(in srgb, var(--co-purple-bright) 22%, transparent), transparent 57%), radial-gradient(ellipse at 73% 54%, color-mix(in srgb, var(--co-blue) 22%, transparent), transparent 48%); content: ""; animation: campaign-hero-glow 9s ease-in-out infinite alternate; }
        body.command-os-shell .campaign-register-page-header::after { position: absolute; z-index: -1; right: -5%; bottom: -42px; left: 30%; height: 94px; border-top: 1px solid color-mix(in srgb, var(--co-purple) 18%, transparent); border-radius: 50% 50% 0 0; background: linear-gradient(180deg, color-mix(in srgb, var(--co-purple) 7%, transparent), transparent 78%); content: ""; transform: rotate(-2deg); animation: campaign-hero-wave 12s ease-in-out infinite alternate; }
        .campaign-hero-illustration { position: absolute; z-index: -1; top: 23px; right: 17%; display: grid; width: 94px; height: 72px; place-items: center; color: color-mix(in srgb, var(--co-purple) 60%, var(--co-blue)); filter: drop-shadow(0 12px 13px color-mix(in srgb, var(--co-purple) 28%, transparent)); opacity: .42; transform: rotate(-15deg); }
        .campaign-hero-illustration i { font-size: 58px; }
        @keyframes campaign-hero-glow { from { transform: translateX(-1.5%) scale(.98); } to { transform: translateX(1.5%) scale(1.03); } }
        @keyframes campaign-hero-wave { from { transform: translateX(-1%) rotate(-2deg); } to { transform: translateX(1%) rotate(1deg); } }
        .campaign-workspace-grid { display: grid; grid-template-columns: minmax(0, 2.05fr) minmax(350px, 1fr); align-items: start; gap: 14px; }
        .campaign-register-main { min-width: 0; }
        .campaign-intelligence { display: grid; gap: 12px; min-width: 0; }
        .campaign-overview { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 9px; margin: 1px 0 13px; }
        .campaign-overview-card { display: flex; align-items: center; gap: 9px; min-width: 0; min-height: 83px; padding: 10px; border: 1px solid var(--co-border); border-radius: 13px; background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 4%, var(--co-surface)), var(--co-surface)); box-shadow: 0 5px 16px color-mix(in srgb, var(--co-purple) 7%, transparent); }
        .campaign-overview-icon { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border: 1px solid color-mix(in srgb, currentColor 14%, transparent); border-radius: 50%; color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 11%, var(--co-surface)); font-size: 15px; }
        .campaign-overview-copy { display: grid; gap: 1px; min-width: 0; }
        .campaign-overview-copy > span { overflow: hidden; color: var(--co-muted); font-size: 9px; font-weight: 750; text-overflow: ellipsis; white-space: nowrap; }
        .campaign-overview-copy strong { color: var(--co-ink); font-size: 20px; font-weight: 800; line-height: 1.15; font-variant-numeric: tabular-nums; }
        .campaign-overview-copy small { overflow: hidden; color: var(--co-subtle); font-size: 8px; text-overflow: ellipsis; white-space: nowrap; }
        .campaign-overview-active .campaign-overview-icon { color: #0ea66d; background: color-mix(in srgb, #16bd82 12%, var(--co-surface)); }
        .campaign-overview-paused .campaign-overview-icon { color: #964cf3; background: color-mix(in srgb, #964cf3 11%, var(--co-surface)); }
        .campaign-overview-completed .campaign-overview-icon { color: #168bf0; background: color-mix(in srgb, #168bf0 11%, var(--co-surface)); }
        .campaign-overview-issues .campaign-overview-icon { color: #ec4869; background: color-mix(in srgb, #ec4869 11%, var(--co-surface)); }
        .campaign-intelligence-card { overflow: hidden; border: 1px solid var(--co-border); border-radius: 15px; color: var(--co-ink); background: linear-gradient(145deg, var(--co-surface), color-mix(in srgb, var(--co-purple) 3%, var(--co-surface))); box-shadow: var(--co-shadow); }
        .campaign-intelligence-heading { display: flex; align-items: center; gap: 9px; min-width: 0; padding: 12px 13px 10px; border-bottom: 1px solid var(--co-border); }
        .campaign-intelligence-heading-icon { display: grid; flex: 0 0 32px; width: 32px; height: 32px; place-items: center; border: 1px solid color-mix(in srgb, var(--co-purple) 18%, var(--co-border)); border-radius: 10px; color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); font-size: 14px; }
        .campaign-intelligence-heading > div { min-width: 0; }
        .campaign-intelligence-heading h2 { margin: 0; color: var(--co-ink); font-size: 13px; font-weight: 800; letter-spacing: -.02em; }
        .campaign-intelligence-heading p { overflow: hidden; margin: 3px 0 0; color: var(--co-muted); font-size: 8px; text-overflow: ellipsis; white-space: nowrap; }
        .campaign-analytics-select { flex: 0 1 145px; min-width: 94px; height: 32px; margin-left: auto; padding: 0 8px; border: 1px solid var(--co-border-strong); border-radius: 9px; color: var(--co-ink); background: var(--co-surface); font-size: 9px; }
        .campaign-analytics-period { display: flex; align-items: center; gap: 7px; margin: 10px 12px; color: var(--co-muted); font-size: 9px; }
        .campaign-analytics-period i { color: var(--co-purple); }
        .campaign-analytics-metrics { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 7px; padding: 0 11px 11px; }
        .campaign-analytics-metric { display: flex; align-items: center; gap: 7px; min-width: 0; min-height: 58px; padding: 8px; border: 1px solid color-mix(in srgb, var(--co-border) 86%, transparent); border-radius: 11px; background: color-mix(in srgb, var(--co-surface) 92%, var(--co-purple) 8%); }
        .campaign-analytics-metric .metric-icon { display: grid; flex: 0 0 30px; width: 30px; height: 30px; place-items: center; border-radius: 50%; color: #803cfa; background: color-mix(in srgb, #9a55ff 13%, var(--co-surface)); font-size: 12px; }
        .campaign-analytics-metric > span:last-child { display: grid; min-width: 0; }
        .campaign-analytics-metric small { color: var(--co-muted); font-size: 8px; font-weight: 700; white-space: nowrap; }
        .campaign-analytics-metric strong { overflow: hidden; color: var(--co-ink); font-size: 15px; font-weight: 800; text-overflow: ellipsis; font-variant-numeric: tabular-nums; }
        .campaign-analytics-metric.metric-clicks .metric-icon { color: #168bef; background: color-mix(in srgb, #168bef 12%, var(--co-surface)); }
        .campaign-analytics-metric.metric-leads .metric-icon { color: #9a42ec; background: color-mix(in srgb, #9a42ec 12%, var(--co-surface)); }
        .campaign-analytics-metric.metric-unsubscribes .metric-icon { color: #d34395; background: color-mix(in srgb, #d34395 12%, var(--co-surface)); }
        .campaign-analytics-metric.metric-bounces .metric-icon { color: #e84a69; background: color-mix(in srgb, #e84a69 12%, var(--co-surface)); }
        .campaign-analytics-metric.metric-soft-bounces .metric-icon { color: #824be6; background: color-mix(in srgb, #824be6 12%, var(--co-surface)); }
        .campaign-analytics-metric.metric-sent .metric-icon { color: #168bef; background: color-mix(in srgb, #168bef 12%, var(--co-surface)); }
        .campaign-analytics-metric.metric-deliveries .metric-icon { color: #19a974; background: color-mix(in srgb, #19a974 12%, var(--co-surface)); }
        .campaign-chart-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 0 12px 8px; }
        .campaign-chart-heading h3 { margin: 0; color: var(--co-ink); font-size: 11px; font-weight: 800; }
        .campaign-chart-tabs { display: inline-flex; gap: 3px; padding: 3px; border: 1px solid var(--co-border); border-radius: 10px; background: var(--co-surface-muted); }
        .campaign-chart-tabs button { min-height: 25px; padding: 0 9px; border: 0; border-radius: 7px; color: var(--co-muted); background: transparent; font-size: 8px; font-weight: 750; cursor: pointer; }
        .campaign-chart-tabs button[aria-pressed="true"] { color: #fff; background: linear-gradient(110deg, var(--co-purple-bright), var(--co-purple)); box-shadow: 0 3px 8px color-mix(in srgb, var(--co-purple) 22%, transparent); }
        .campaign-chart-tabs button:focus-visible,
        .campaign-analytics-select:focus-visible { outline: 2px solid var(--co-purple); outline-offset: 2px; }
        .campaign-engagement-chart { width: 100%; height: 188px; }
        .campaign-analytics-status { min-height: 15px; margin: -2px 12px 5px; color: var(--co-muted); font-size: 8px; }
        .campaign-analytics-status:empty { display: none; }
        .campaign-analytics-coverage { margin: 0; padding: 9px 12px 11px; border-top: 1px solid var(--co-border); color: var(--co-subtle); font-size: 8px; line-height: 1.5; }
        .campaign-information-heading { border-bottom: 0; }
        .campaign-information-heading p { color: var(--co-purple); font-weight: 750; }
        .campaign-information-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 12px; margin: 0; padding: 0 13px 13px; }
        .campaign-information-grid[hidden] { display: none !important; }
        .campaign-information-grid > div { display: grid; grid-template-columns: minmax(78px, .8fr) minmax(0, 1.2fr); align-items: center; gap: 6px; min-width: 0; padding: 9px 0; border-top: 1px solid color-mix(in srgb, var(--co-border) 76%, transparent); }
        .campaign-information-grid dt { display: flex; align-items: center; gap: 6px; min-width: 0; color: var(--co-muted); font-size: 8px; font-weight: 700; }
        .campaign-information-grid dt i { color: var(--co-purple); }
        .campaign-information-grid dd { overflow: hidden; margin: 0; color: var(--co-ink); font-size: 8px; font-weight: 750; text-overflow: ellipsis; white-space: nowrap; }
        .campaign-information-grid dd [hidden] { display: none !important; }
        .campaign-information-send-type { width: 100%; min-width: 0; height: 27px; padding: 0 7px; border: 1px solid var(--co-border-strong); border-radius: 8px; color: var(--co-ink); background: var(--co-surface); font: inherit; font-weight: 750; }
        .campaign-information-send-type:focus-visible { outline: 2px solid var(--co-purple); outline-offset: 2px; }
        body.command-os-shell .campaign-register-page {
            margin: 0 0 18px;
            overflow: hidden;
            border: 1px solid var(--co-border);
            border-radius: 17px;
            color: var(--co-ink);
            background: var(--co-surface);
            box-shadow: var(--co-shadow);
            --campaign-action-danger: #cf4054;
            --campaign-action-success: #15845e;
        }
        html[data-command-theme='dark'] body.command-os-shell .campaign-register-page {
            --campaign-action-danger: #ff8497;
            --campaign-action-success: #62ddb1;
        }
        body.command-os-shell .campaign-register-page-header {
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            min-height: 88px;
            padding: 15px 20px;
            border-bottom: 1px solid var(--co-border);
            background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 8%, var(--co-surface)), var(--co-surface) 48%, color-mix(in srgb, var(--co-blue) 6%, var(--co-surface)));
        }
        .campaign-register-heading { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .campaign-register-heading-icon {
            display: grid;
            flex: 0 0 46px;
            width: 46px;
            height: 46px;
            place-items: center;
            border: 1px solid color-mix(in srgb, var(--co-purple) 24%, var(--co-border));
            border-radius: 14px;
            color: #fff;
            background: linear-gradient(145deg, var(--co-purple-bright), var(--co-purple));
            box-shadow: 0 7px 18px color-mix(in srgb, var(--co-purple) 24%, transparent);
            font-size: 18px;
        }
        .campaign-register-heading-copy { min-width: 0; }
        .campaign-register-eyebrow { color: var(--co-purple); font-size: 9px; font-weight: 800; letter-spacing: .14em; }
        body.command-os-shell .campaign-register-page .campaign-register-heading-copy .block-title {
            margin: 2px 0 3px;
            color: var(--co-ink);
            font-size: 20px;
            font-weight: 780;
            letter-spacing: -.04em;
            line-height: 1.15;
        }
        .campaign-register-heading-copy p { margin: 0; color: var(--co-muted); font-size: 10px; }
        .campaign-register-page .block-options { flex: 1 1 auto; gap: 12px; justify-content: flex-end; min-width: 0; margin: 0; }
        .campaign-register-page .block-options form { margin: 0; }
        .campaign-availability-controls { align-items: center; display: flex; flex: 1 1 auto; flex-wrap: nowrap; gap: 16px; justify-content: flex-end; min-width: 0; }
        .campaign-register-page .custom-control-label { color: var(--co-muted); font-size: 9px; font-weight: 750; letter-spacing: .06em; white-space: nowrap; }
        .campaign-register-page .custom-control-label::before { border-color: var(--co-border-strong); background: var(--co-surface-muted); box-shadow: none; }
        .campaign-register-page .custom-control-input:checked ~ .custom-control-label::before { border-color: var(--co-purple); background-color: var(--co-purple); }
        .campaign-analytics-visibility-toggle { display: inline-flex; align-items: center; gap: 7px; min-height: 33px; padding: 0 10px; border: 1px solid var(--co-border-strong); border-radius: 9px; color: var(--co-purple); background: var(--co-surface); font-size: 9px; font-weight: 750; white-space: nowrap; }
        .campaign-analytics-visibility-toggle:hover { border-color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 5%, var(--co-surface)); }
        .campaign-workspace-grid.is-analytics-hidden { grid-template-columns: minmax(0, 1fr); }
        .campaign-intelligence[hidden] { display: none !important; }
        .campaign-register-page .btn-block-option { display: grid; width: 34px; height: 34px; place-items: center; border: 1px solid var(--co-border); border-radius: 10px; color: var(--co-muted); background: var(--co-surface); }
        .campaign-register-page .btn-block-option:hover { border-color: var(--co-purple); color: var(--co-purple); }
        body.command-os-shell .campaign-register-page > .block-content { padding: 16px 18px 18px; }
        .campaign-register-toolbar {
            gap: 10px 14px;
            margin: 0 0 14px !important;
            padding: 10px;
            border: 1px solid var(--co-border);
            border-radius: 13px;
            background: linear-gradient(110deg, color-mix(in srgb, var(--co-purple) 4%, var(--co-surface-muted)), var(--co-surface-muted));
        }
        .campaign-register-actions { flex: 0 1 auto; flex-wrap: wrap; gap: 7px; min-width: 0; }
        .campaign-register-actions form { margin: 0 !important; }
        .campaign-register-actions .form-control,
        .campaign-register-filters .form-control {
            height: 35px;
            border: 1px solid var(--co-border-strong);
            border-radius: 9px;
            color: var(--co-ink);
            background-color: var(--co-surface);
            box-shadow: none;
            font-size: 10px;
        }
        .campaign-register-actions .form-control:focus,
        .campaign-register-filters .form-control:focus { border-color: var(--co-purple); box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 12%, transparent); }
        .campaign-availability-controls select.form-control { height: 35px; min-width: 170px; border: 1px solid var(--co-border-strong); border-radius: 9px; color: var(--co-ink); background-color: var(--co-surface); box-shadow: none; font-size: 10px; }
        .campaign-register-actions .form-control { min-width: 126px; }
        .campaign-register-page .campaign-register-create,
        .campaign-register-page .campaign-register-active,
        .campaign-register-page .campaign-register-icon-action,
        .campaign-register-page .campaign-register-filters > button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 35px;
            border-radius: 9px;
            font-size: 10px;
            font-weight: 700;
            text-decoration: none;
        }
        .campaign-register-page .campaign-register-create { gap: 7px; padding: 0 13px; border: 1px solid var(--co-purple); color: #fff; background: linear-gradient(105deg, var(--co-purple-bright), var(--co-purple)); box-shadow: 0 4px 10px color-mix(in srgb, var(--co-purple) 20%, transparent); }
        .campaign-register-page .campaign-register-create:hover { color: #fff; filter: brightness(1.04); transform: translateY(-1px); }
        .campaign-register-page .campaign-register-active { padding: 0 10px; border: 1px solid var(--co-border-strong); }
        .campaign-register-page .campaign-register-active.btn-alt-secondary { color: var(--co-ink); background: var(--co-surface); }
        .campaign-register-page .campaign-register-active.btn-primary { border-color: var(--co-purple); color: #fff; background: var(--co-purple); }
        .campaign-register-page .campaign-register-icon-action { width: 35px; padding: 0; border: 1px solid var(--co-border-strong); color: var(--co-muted); background: var(--co-surface); }
        .campaign-register-page .campaign-register-icon-action:hover:not(:disabled) { border-color: var(--co-purple); color: var(--co-purple); }
        .campaign-register-page .campaign-register-icon-action:disabled { opacity: .45; }
        .campaign-register-filters { display: flex; flex: 1 1 560px; align-items: center; justify-content: flex-end; gap: 7px; min-width: 0; margin: 0 !important; }
        .campaign-register-filters > label:not(.sr-only) { margin: 0 !important; color: var(--co-muted); font-size: 10px; font-weight: 700; }
        .campaign-register-filters .campaign-date-range { width: 190px; margin: 0 !important; }
        .campaign-register-filters .campaign-search-control { flex: 0 1 220px; min-width: 130px; }
        .campaign-operator-filter { display: flex; flex: 0 0 auto; align-items: center; flex-wrap: nowrap; gap: 10px; min-width: max-content; }
        .campaign-operator-toggle { margin: 0; color: var(--co-ink); font-size: 10px; font-weight: 700; white-space: nowrap; }
        .campaign-operator-filter select.form-control { flex: 0 0 230px; width: 230px; min-width: 0; }
        .campaign-operator-view-note { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; padding: 10px 13px; border: 1px solid color-mix(in srgb, var(--co-blue) 26%, var(--co-border)); border-radius: 10px; color: var(--co-ink); background: color-mix(in srgb, var(--co-blue) 7%, var(--co-surface)); font-size: 11px; }
        .campaign-operator-view-note i { color: var(--co-blue); }
        .campaign-register-filters input[type="search"] { width: 100%; max-width: none; padding-right: 30px; }
        .campaign-search-clear { color: var(--co-muted); }
        .campaign-register-page .campaign-register-filters > button { width: 35px; padding: 0; border: 1px solid var(--co-border-strong); color: var(--co-muted); background: var(--co-surface); }
        .campaign-register-page .campaign-register-filters > button:hover { border-color: var(--co-purple); color: var(--co-purple); }
        .campaign-register-test-link { display: inline-flex; align-items: center; gap: 6px; padding: 7px 9px; border-radius: 8px; color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 7%, var(--co-surface)); font-size: 10px; font-weight: 700; white-space: nowrap; }
        .campaign-register-test-link:hover { color: var(--co-purple-bright); text-decoration: none; }
        .campaign-register-page .alert { border-radius: 11px; }
        .campaign-register-table { font-size: .8rem; min-width: 1080px; }
        .campaign-register-table-wrap { overflow: auto; border: 1px solid var(--co-border); border-radius: 13px; background: var(--co-surface); box-shadow: var(--co-shadow); scrollbar-color: var(--co-border-strong) transparent; scrollbar-width: thin; }
        .campaign-register-table-wrap:focus-visible { outline: 3px solid color-mix(in srgb, var(--co-purple) 38%, transparent); outline-offset: 3px; }
        .campaign-register-table { margin: 0; border-collapse: separate; border-spacing: 0; color: var(--co-ink); font-size: 10px; }
        .campaign-register-page .campaign-register-table thead th { position: sticky; top: 0; z-index: 2; padding: 11px 9px; border-top: 0; border-bottom: 1px solid rgba(122, 60, 255, .28); color: #fff !important; background: linear-gradient(90deg, #5b28e0 0%, #7a3cff 100%) !important; font-size: 9px; font-weight: 800; letter-spacing: .07em; text-transform: uppercase; white-space: nowrap; }
        .campaign-register-page .campaign-register-table thead th a, .campaign-register-page .campaign-register-table thead th button { color: #fff !important; }
        .campaign-register-page .campaign-telemetry-dropdown { max-width: 100%; overflow: hidden; background: var(--co-surface-muted, #f8f7fd) !important; color: var(--co-ink, #1e214d); border-color: var(--co-border, #e1def4) !important; }
        .campaign-register-page .campaign-telemetry-card { background: var(--co-surface, #fff); border: 1px solid var(--co-border, #e1def4); border-radius: 13px; color: var(--co-ink, #1e214d); overflow: hidden; }
        .campaign-register-page .campaign-telemetry-card-header { background: var(--co-surface-muted, #f8f7fd); border-bottom: 1px solid var(--co-border, #e1def4); color: var(--co-ink, #1e214d); }
        .campaign-register-page .campaign-telemetry-attempts-table { table-layout: fixed; width: 100%; color: var(--co-ink, #1e214d); }
        .campaign-register-page .campaign-telemetry-attempts-table thead th { background: var(--co-surface-muted, #f8f7fd); color: var(--co-muted, #64709b); border-bottom: 1px solid var(--co-border, #e1def4); font-size: 10px; font-weight: 800; text-transform: uppercase; }
        .campaign-register-page .campaign-telemetry-attempts-table td { border-top: 1px solid color-mix(in srgb, var(--co-border, #e1def4) 70%, transparent); }
        .campaign-register-page .campaign-telemetry-attempts-table th, .campaign-register-page .campaign-telemetry-attempts-table td { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle; }
        .campaign-register-table td { padding: 10px 9px; border-top: 1px solid color-mix(in srgb, var(--co-border) 76%, transparent); color: var(--co-ink); vertical-align: middle; }
        .campaign-register-table tbody tr:first-child td { border-top: 0; }
        .campaign-register-table tbody tr:hover td { background: color-mix(in srgb, var(--co-purple) 4%, var(--co-surface)); }
        .campaign-register-table tbody tr[data-campaign-focus-id] { cursor: pointer; }
        .campaign-register-table tbody tr[data-campaign-focus-id]:focus-visible { outline: 2px solid var(--co-purple); outline-offset: -2px; }
        .campaign-register-table tbody tr[data-campaign-focus-id].is-focused td { background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); }
        .campaign-register-table tbody tr[data-campaign-focus-id].is-selected td { background: color-mix(in srgb, var(--co-blue) 6%, var(--co-surface)); }
        .campaign-register-table .campaign-row-number { display: inline-flex; min-width: 25px; height: 24px; align-items: center; justify-content: center; padding: 0 6px; border: 1px solid color-mix(in srgb, var(--co-purple) 25%, var(--co-border)); border-radius: 8px; color: var(--co-purple) !important; background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); font-variant-numeric: tabular-nums; text-decoration: none; }
        .campaign-register-table .campaign-row-number:hover { border-color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 15%, var(--co-surface)); }
        .campaign-register-table [data-campaign-column="campaign"] { min-width: 138px; }
        .campaign-register-table [data-campaign-column="offer"] { min-width: 220px; max-width: 300px; line-height: 1.4; }
        .campaign-register-table [data-campaign-column="campaign"] a { color: var(--co-purple); font-size: 10px; font-weight: 800; }
        .campaign-register-table [data-campaign-column="campaign"] .small { display: block; max-width: 170px; margin-top: 3px; color: var(--co-muted) !important; font-size: 9px; line-height: 1.4; }
        .campaign-register-table [data-campaign-column="actions"] { min-width: 136px; }
        .campaign-register-row-actions { display: grid; grid-template-columns: repeat(5, 30px); gap: 3px; justify-content: start; width: max-content; max-width: 100%; }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action { display: inline-flex; align-items: center; justify-content: center; width: 30px; min-width: 30px; height: 30px; min-height: 30px; margin: 0; padding: 0; border: 1px solid color-mix(in srgb, var(--co-purple) 24%, var(--co-border)); border-radius: 8px; color: var(--co-purple); background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 13%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 9%, var(--co-surface))); box-shadow: 0 2px 6px color-mix(in srgb, var(--co-purple) 12%, transparent); cursor: pointer; text-decoration: none; transition: border-color .16s ease, box-shadow .16s ease, transform .16s ease, background .16s ease; }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action i { color: currentColor; font-size: 13px; line-height: 1; }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action:hover:not(:disabled) { border-color: color-mix(in srgb, var(--co-purple) 54%, var(--co-border)); color: var(--co-purple-bright); background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 22%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 16%, var(--co-surface))); box-shadow: 0 4px 10px color-mix(in srgb, var(--co-purple) 20%, transparent); transform: translateY(-1px); }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action:focus-visible { outline: 3px solid color-mix(in srgb, var(--co-purple) 32%, transparent); outline-offset: 2px; }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action:disabled { cursor: not-allowed; opacity: .48; box-shadow: none; }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action-danger { color: var(--campaign-action-danger); background: linear-gradient(145deg, color-mix(in srgb, var(--campaign-action-danger) 12%, var(--co-surface)), color-mix(in srgb, var(--campaign-action-danger) 7%, var(--co-surface))); border-color: color-mix(in srgb, var(--campaign-action-danger) 28%, var(--co-border)); }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action-danger:hover:not(:disabled) { color: var(--campaign-action-danger); background: linear-gradient(145deg, color-mix(in srgb, var(--campaign-action-danger) 19%, var(--co-surface)), color-mix(in srgb, var(--campaign-action-danger) 12%, var(--co-surface))); border-color: color-mix(in srgb, var(--campaign-action-danger) 50%, var(--co-border)); }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action-success { color: var(--campaign-action-success); background: linear-gradient(145deg, color-mix(in srgb, var(--campaign-action-success) 12%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 7%, var(--co-surface))); border-color: color-mix(in srgb, var(--campaign-action-success) 28%, var(--co-border)); }
        .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action-success:hover:not(:disabled) { color: var(--campaign-action-success); background: linear-gradient(145deg, color-mix(in srgb, var(--campaign-action-success) 19%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 12%, var(--co-surface))); border-color: color-mix(in srgb, var(--campaign-action-success) 50%, var(--co-border)); }
        .campaign-register-table .campaign-isp-brand { display: inline-flex; align-items: center; gap: 7px; min-width: 0; font-weight: 700; white-space: nowrap; }
        .campaign-register-table .campaign-isp-brand i { display: inline-grid; width: 19px; height: 19px; flex: 0 0 19px; place-items: center; font-size: 15px; }
        .campaign-register-table .campaign-isp-brand-google { color: #4285f4; }
        .campaign-register-table .campaign-isp-brand-yahoo { color: #6001d2; }
        .campaign-register-table .campaign-isp-brand-microsoft { color: #00a4ef; }
        .campaign-register-table .campaign-isp-brand-apple { color: var(--co-ink); }
        .campaign-register-table .campaign-isp-brand-proton { color: #6d4aff; }
        .campaign-register-table .campaign-isp-brand-generic { color: var(--co-muted); }
        .campaign-register-table .campaign-isp-trigger {
            position: relative;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            min-height: 30px;
            padding: 4px 8px;
            border: 1px solid color-mix(in srgb, var(--co-purple) 18%, var(--co-border));
            border-radius: 10px;
            background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 6%, var(--co-surface)), var(--co-surface));
            box-shadow: 0 2px 6px color-mix(in srgb, var(--co-purple) 8%, transparent);
            cursor: pointer;
            transition: transform .16s ease, border-color .16s ease, box-shadow .16s ease, background .16s ease;
        }
        .campaign-register-table .campaign-isp-trigger:hover,
        .campaign-register-table .campaign-isp-trigger[aria-expanded="true"] {
            border-color: color-mix(in srgb, var(--co-purple) 52%, var(--co-border));
            background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 14%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 9%, var(--co-surface)));
            box-shadow: 0 4px 12px color-mix(in srgb, var(--co-purple) 20%, transparent);
            transform: translateY(-1px);
        }
        .campaign-register-table .campaign-isp-trigger:focus-visible {
            outline: 3px solid color-mix(in srgb, var(--co-purple) 34%, transparent);
            outline-offset: 2px;
        }
        .campaign-register-table .campaign-isp-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 18px;
            height: 18px;
            padding: 0 5px;
            border-radius: 999px;
            color: var(--co-purple);
            background: color-mix(in srgb, var(--co-purple) 13%, var(--co-surface));
            font-size: 9px;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
            line-height: 1;
        }
        .campaign-isp-popover {
            position: fixed;
            z-index: 11040;
            display: flex;
            flex-direction: column;
            width: min(410px, calc(100vw - 24px));
            max-height: min(440px, calc(100dvh - 24px));
            overflow: hidden;
            border: 1px solid color-mix(in srgb, var(--co-purple) 26%, var(--co-border-strong));
            border-radius: 16px;
            color: var(--co-ink);
            background: color-mix(in srgb, var(--co-surface) 95%, var(--co-purple) 5%);
            box-shadow: 0 22px 56px rgb(11 18 43 / 24%), 0 2px 10px color-mix(in srgb, var(--co-purple) 14%, transparent);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            font-family: Inter, 'Segoe UI', Arial, sans-serif;
            animation: campaign-dialog-enter .16s cubic-bezier(.2,.8,.2,1) both;
        }
        .campaign-isp-popover[hidden] { display: none !important; }
        [data-command-theme='dark'] .campaign-isp-popover {
            background: color-mix(in srgb, var(--co-surface) 94%, #1b1636 6%);
            box-shadow: 0 26px 64px rgb(3 6 18 / 65%), 0 0 0 1px color-mix(in srgb, var(--co-purple) 28%, transparent);
        }
        .campaign-isp-popover-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 13px 15px 11px;
            border-bottom: 1px solid var(--co-border);
            background: linear-gradient(108deg, color-mix(in srgb, var(--co-purple) 11%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 6%, var(--co-surface)) 70%, var(--co-surface));
        }
        .campaign-isp-popover-identity { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .campaign-isp-popover-brand {
            display: grid;
            flex: 0 0 34px;
            width: 34px;
            height: 34px;
            place-items: center;
            border: 1px solid color-mix(in srgb, var(--co-purple) 24%, var(--co-border));
            border-radius: 10px;
            background: var(--co-surface);
            box-shadow: 0 3px 9px color-mix(in srgb, var(--co-purple) 14%, transparent);
            font-size: 16px;
        }
        .campaign-isp-popover-brand .campaign-isp-brand-google { color: #4285f4; }
        .campaign-isp-popover-brand .campaign-isp-brand-yahoo { color: #6001d2; }
        .campaign-isp-popover-brand .campaign-isp-brand-microsoft { color: #00a4ef; }
        .campaign-isp-popover-brand .campaign-isp-brand-apple { color: var(--co-ink); }
        .campaign-isp-popover-brand .campaign-isp-brand-proton { color: #6d4aff; }
        .campaign-isp-popover-brand .campaign-isp-brand-generic { color: var(--co-muted); }
        .campaign-isp-popover-title-wrap { min-width: 0; }
        .campaign-isp-popover-eyebrow {
            display: flex;
            align-items: center;
            gap: 6px;
            color: var(--co-purple);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .12em;
            text-transform: uppercase;
        }
        .campaign-isp-popover-country {
            padding: 1px 6px;
            border: 1px solid color-mix(in srgb, var(--co-blue) 26%, var(--co-border));
            border-radius: 999px;
            color: var(--co-blue);
            background: color-mix(in srgb, var(--co-blue) 10%, var(--co-surface));
            font-size: 8px;
            letter-spacing: .06em;
        }
        .campaign-isp-popover-title {
            overflow: hidden;
            margin: 2px 0 0;
            color: var(--co-ink);
            font-size: 13px;
            font-weight: 780;
            letter-spacing: -.02em;
            line-height: 1.25;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .campaign-isp-popover-actions { display: flex; flex: 0 0 auto; align-items: center; gap: 6px; }
        .campaign-isp-popover-icon-btn {
            display: grid;
            width: 28px;
            height: 28px;
            place-items: center;
            padding: 0;
            border: 1px solid var(--co-border-strong);
            border-radius: 8px;
            color: var(--co-muted);
            background: var(--co-surface);
            font-size: 11px;
            cursor: pointer;
            transition: border-color .14s ease, color .14s ease, background .14s ease;
        }
        .campaign-isp-popover-icon-btn:hover { border-color: var(--co-purple); color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 8%, var(--co-surface)); }
        .campaign-isp-popover-icon-btn.is-copied { border-color: #10b981; color: #10b981; background: color-mix(in srgb, #10b981 12%, var(--co-surface)); }
        .campaign-isp-popover-icon-btn:focus-visible { outline: 3px solid color-mix(in srgb, var(--co-purple) 34%, transparent); outline-offset: 2px; }
        .campaign-isp-popover-search-wrap { position: relative; padding: 9px 14px 4px; }
        .campaign-isp-popover-search-icon { position: absolute; top: 50%; left: 24px; color: var(--co-subtle); font-size: 11px; transform: translateY(-20%); pointer-events: none; }
        .campaign-isp-popover-search {
            width: 100%;
            height: 32px;
            padding: 0 10px 0 28px;
            border: 1px solid var(--co-border-strong);
            border-radius: 9px;
            color: var(--co-ink);
            background: var(--co-surface-muted);
            font-size: 11px;
            outline: none;
        }
        .campaign-isp-popover-search:focus { border-color: var(--co-purple); background: var(--co-surface); box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 13%, transparent); }
        .campaign-isp-popover-body {
            overflow-y: auto;
            padding: 13px 15px;
            scrollbar-color: var(--co-border-strong) transparent;
        }
        .campaign-isp-popover-pills { display: flex; flex-wrap: wrap; gap: 7px; }
        .campaign-isp-segment-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            max-width: 100%;
            padding: 5px 10px;
            border: 1px solid color-mix(in srgb, var(--pill-accent, var(--co-blue)) 30%, var(--co-border));
            border-radius: 9px;
            color: var(--co-ink);
            background: linear-gradient(135deg, color-mix(in srgb, var(--pill-accent, var(--co-blue)) 13%, var(--co-surface)), color-mix(in srgb, var(--pill-accent, var(--co-blue)) 5%, var(--co-surface)));
            font-size: 11px;
            font-weight: 700;
            line-height: 1.25;
            box-shadow: 0 2px 5px color-mix(in srgb, var(--pill-accent, var(--co-blue)) 10%, transparent);
            transition: transform .14s ease, border-color .14s ease;
        }
        .campaign-isp-segment-pill:hover { transform: translateY(-1px); border-color: color-mix(in srgb, var(--pill-accent, var(--co-blue)) 58%, var(--co-border)); }
        .campaign-isp-segment-dot { width: 7px; height: 7px; flex: 0 0 7px; border-radius: 50%; background: var(--pill-accent, var(--co-blue)); box-shadow: 0 0 0 2px color-mix(in srgb, var(--pill-accent, var(--co-blue)) 22%, transparent); }
        .campaign-isp-segment-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .campaign-isp-segment-tag {
            flex: 0 0 auto;
            padding: 1px 5px;
            border-radius: 5px;
            color: var(--pill-accent, var(--co-blue));
            background: color-mix(in srgb, var(--pill-accent, var(--co-blue)) 14%, var(--co-surface));
            font-size: 8px;
            font-weight: 800;
            letter-spacing: .06em;
            text-transform: uppercase;
        }
        .campaign-isp-segment-pill[data-segment-type="click"] { --pill-accent: #2563eb; }
        .campaign-isp-segment-pill[data-segment-type="lead"] { --pill-accent: #059669; }
        .campaign-isp-segment-pill[data-segment-type="fresh"] { --pill-accent: #7c3aed; }
        .campaign-isp-segment-pill[data-segment-type="open"] { --pill-accent: #0891b2; }
        .campaign-isp-segment-pill[data-segment-type="delivery"] { --pill-accent: #4f46e5; }
        .campaign-isp-segment-pill[data-segment-type="unsubscribe"] { --pill-accent: #d97706; }
        .campaign-isp-segment-pill[data-segment-type="mix"] { --pill-accent: #c026d3; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="click"] { --pill-accent: #60a5fa; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="lead"] { --pill-accent: #34d399; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="fresh"] { --pill-accent: #a78bfa; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="open"] { --pill-accent: #22d3ee; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="delivery"] { --pill-accent: #818cf8; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="unsubscribe"] { --pill-accent: #fbbf24; }
        [data-command-theme='dark'] .campaign-isp-segment-pill[data-segment-type="mix"] { --pill-accent: #e879f9; }
        .campaign-isp-popover-empty {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 18px 10px;
            border: 1px dashed var(--co-border-strong);
            border-radius: 12px;
            color: var(--co-muted);
            background: var(--co-surface-muted);
            font-size: 11px;
            text-align: center;
        }
        .campaign-isp-popover-foot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 8px 15px;
            border-top: 1px solid var(--co-border);
            color: var(--co-subtle);
            background: var(--co-surface-muted);
            font-size: 9px;
            font-weight: 650;
        }
        .campaign-isp-popover-hint { letter-spacing: .04em; opacity: .85; }
        @media (max-width: 560px) {
            .campaign-isp-popover { left: 12px !important; right: 12px !important; width: auto; }
        }
        @media (prefers-reduced-motion: reduce) {
            .campaign-register-table .campaign-isp-trigger,
            .campaign-isp-segment-pill,
            .campaign-isp-popover { transition: none; animation: none; }
        }
        .campaign-register-page .campaign-send-cell a.campaign-send-icon-action,
        .campaign-register-page .campaign-send-cell button.campaign-send-icon-action { display: inline-flex; width: 28px; height: 28px; align-items: center; justify-content: center; margin: 0; padding: 0; border: 1px solid color-mix(in srgb, var(--co-purple) 26%, var(--co-border)); border-radius: 8px; color: var(--co-purple); background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 12%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 8%, var(--co-surface))); box-shadow: 0 2px 7px color-mix(in srgb, var(--co-purple) 10%, transparent); text-decoration: none; transition: transform .16s ease, box-shadow .16s ease, border-color .16s ease, background .16s ease; }
        .campaign-register-page .campaign-send-cell .campaign-send-icon-action i { color: currentColor; font-size: 12px; }
        .campaign-register-page .campaign-send-cell .campaign-send-icon-action:hover:not(:disabled) { border-color: color-mix(in srgb, var(--co-purple) 55%, var(--co-border)); color: var(--co-purple-bright); background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 19%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 13%, var(--co-surface))); box-shadow: 0 4px 10px color-mix(in srgb, var(--co-purple) 19%, transparent); transform: translateY(-1px); }
        .campaign-register-page .campaign-send-cell .campaign-send-icon-action:focus-visible,
        .campaign-register-page .campaign-send-cell .campaign-send-primary:focus-visible,
        .campaign-register-page .campaign-send-cell .campaign-send-danger:focus-visible,
        .campaign-register-page .campaign-send-cell .campaign-send-pause:focus-visible,
        .campaign-register-page .campaign-send-cell .campaign-send-resume:focus-visible { outline: 3px solid color-mix(in srgb, var(--co-purple) 32%, transparent); outline-offset: 2px; }
        .campaign-register-page .campaign-send-cell .campaign-send-icon-action:disabled { cursor: not-allowed; opacity: .48; box-shadow: none; }
        .campaign-register-page .campaign-send-cell form { display: inline-flex; margin: 0 3px 4px 0; }
        .campaign-register-page .campaign-send-cell .campaign-send-primary,
        .campaign-register-page .campaign-send-cell .campaign-send-danger,
        .campaign-register-page .campaign-send-cell .campaign-send-pause,
        .campaign-register-page .campaign-send-cell .campaign-send-resume { min-height: 34px; padding: 0 10px; border: 1px solid transparent; border-radius: 9px; color: #fff; font-size: 10px; font-weight: 750; letter-spacing: .04em; box-shadow: 0 4px 11px color-mix(in srgb, var(--co-purple) 21%, transparent); transition: transform .16s ease, box-shadow .16s ease; }
        .campaign-register-page .campaign-send-cell .campaign-send-primary { border-color: color-mix(in srgb, var(--co-purple) 56%, transparent); background: linear-gradient(115deg, var(--co-purple-bright), var(--co-purple)); }
        .campaign-register-page .campaign-send-cell .campaign-send-danger { border-color: color-mix(in srgb, #db3d64 56%, transparent); background: linear-gradient(115deg, #f16b87, #c92f58); }
        .campaign-register-page .campaign-send-cell .campaign-send-pause { border-color: color-mix(in srgb, #d58b09 56%, transparent); background: linear-gradient(115deg, #e9ad35, #c77b00); }
        .campaign-register-page .campaign-send-cell .campaign-send-resume { border-color: color-mix(in srgb, #168459 56%, transparent); background: linear-gradient(115deg, #37b885, #147c59); }
        .campaign-register-page .campaign-send-cell .campaign-send-primary:hover,
        .campaign-register-page .campaign-send-cell .campaign-send-danger:hover,
        .campaign-register-page .campaign-send-cell .campaign-send-pause:hover,
        .campaign-register-page .campaign-send-cell .campaign-send-resume:hover { color: #fff; box-shadow: 0 6px 14px color-mix(in srgb, var(--co-purple) 29%, transparent); transform: translateY(-1px); }
        .campaign-register-page .campaign-send-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; }
        .campaign-register-page .campaign-send-cell > div { margin-top: 2px; }
        @media (prefers-reduced-motion: reduce) {
            .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action { transition: none; }
            .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action:hover:not(:disabled) { transform: none; }
            .campaign-register-page .campaign-send-cell .campaign-send-icon-action,
            .campaign-register-page .campaign-send-cell .campaign-send-primary,
            .campaign-register-page .campaign-send-cell .campaign-send-danger { transition: none; }
            .campaign-register-page .campaign-send-cell .campaign-send-pause,
            .campaign-register-page .campaign-send-cell .campaign-send-resume { transition: none; }
            .campaign-register-page .campaign-send-cell .campaign-send-icon-action:hover:not(:disabled),
            .campaign-register-page .campaign-send-cell .campaign-send-primary:hover,
            .campaign-register-page .campaign-send-cell .campaign-send-danger:hover { transform: none; }
            .campaign-register-page .campaign-send-cell .campaign-send-pause:hover,
            .campaign-register-page .campaign-send-cell .campaign-send-resume:hover { transform: none; }
        }
        .campaign-register-table [data-campaign-column="send"] { min-width: 160px; }
        .campaign-register-table [data-campaign-column="progress"] { width: 300px; min-width: 240px; max-width: 340px; white-space: normal; }
        .campaign-register-table th[data-campaign-column="send"],
        .campaign-register-table td[data-campaign-column="send"] { position: sticky; right: 0; z-index: 1; background: var(--co-surface); box-shadow: -8px 0 12px color-mix(in srgb, var(--co-ink) 6%, transparent); }
        .campaign-register-page .campaign-register-table th[data-campaign-column="send"] { z-index: 3; background: #7a3cff !important; color: #fff !important; }
        .campaign-register-table tbody tr:hover td[data-campaign-column="send"] { background: color-mix(in srgb, var(--co-purple) 4%, var(--co-surface)); }
        .campaign-register-table .form-control { min-width: 94px; height: 30px; border: 1px solid var(--co-border); border-radius: 8px; color: var(--co-ink); background: var(--co-surface); font-size: 9px; }
        .campaign-register-table .badge { border-radius: 20px; font-size: 8px; font-weight: 750; letter-spacing: .025em; }
        .campaign-register-table .badge-primary { color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 12%, var(--co-surface)); }
        .campaign-register-table .badge-secondary { color: var(--co-muted); background: color-mix(in srgb, var(--co-muted) 12%, var(--co-surface)); }
        .campaign-register-table .badge-warning { color: #a65d00; background: #fff2d8; }
        .campaign-register-table .badge-success { color: #08784e; background: #def8ec; }
        .campaign-register-table .badge-danger { color: #b52c49; background: #ffe5eb; }
        .campaign-register-table .campaign-progress-track { width: min(100%, 17rem); max-width: 100%; height: 4px; margin: 5px 0 4px; overflow: hidden; border-radius: 20px; background: var(--co-surface-muted); }
        .campaign-register-table .progress-bar { background: linear-gradient(90deg, var(--co-blue), var(--co-purple-bright)); }
        .campaign-register-table [data-campaign-column="progress"] .small { line-height: 1.4; }
        .campaign-register-table [data-campaign-column="progress"] .text-danger { overflow-wrap: anywhere; }
        .campaign-register-scroll-note { display: none; margin: 9px 2px 0; color: var(--co-subtle); font-size: 9px; }
        .campaign-statistics-dropdown { padding: 12px; border: 1px solid var(--co-border); border-top: 0; color: var(--co-ink); background: var(--co-surface-muted); }
        .campaign-statistics-table { font-size: .78rem; margin-bottom: 0; table-layout: fixed; width: 100%; }
        .campaign-statistics-table thead th { border-top: 0; color: var(--co-muted); font-size: 8px; font-weight: 800; padding: .55rem .6rem .35rem; white-space: nowrap; }
        .campaign-statistics-table td { color: var(--co-ink); font-variant-numeric: tabular-nums; padding: .35rem .6rem .55rem; }
        .campaign-statistics-empty { color: var(--co-muted); padding: .65rem .6rem; }
        .campaign-register-toolbar .btn[disabled] { cursor: not-allowed; opacity: .55; }
        .campaign-register-filters .campaign-search-control { position: relative; }
        .campaign-search-clear { align-items: center; background: transparent; border: 0; color: #77818a; display: inline-flex; height: 100%; justify-content: center; padding: 0 .45rem; position: absolute; right: 0; top: 0; }
        .campaign-search-clear[hidden] { display: none; }
        .campaign-search-clear:focus-visible { outline: 2px solid var(--co-purple); outline-offset: 2px; }
        .campaign-status-dialog,
        .campaign-clone-dialog { border: 1px solid var(--co-border-strong); border-radius: 16px; color: var(--co-ink); background: var(--co-surface); box-shadow: 0 24px 80px rgb(13 20 48 / 25%); }
        .campaign-status-dialog { max-width: 32rem; padding: 1.4rem; width: min(92vw, 32rem); }
        .campaign-status-dialog::backdrop,
        .campaign-clone-dialog::backdrop { background: rgb(8 13 31 / 58%); backdrop-filter: blur(4px); }
        .campaign-status-dialog h2 { margin: 0 0 .7rem; color: var(--co-ink); font-size: 17px; font-weight: 760; letter-spacing: -.025em; }
        .campaign-status-dialog p { color: var(--co-muted); font-size: 12px; line-height: 1.6; }
        .campaign-status-dialog .btn { border-radius: 9px; font-size: 11px; font-weight: 700; }
        .campaign-clone-dialog { max-height: min(90vh, 56rem); max-width: 56rem; overflow: auto; padding: 1.25rem; width: min(94vw, 56rem); }
        .campaign-clone-dialog-header { align-items: center; border-bottom: 1px solid var(--co-border); display: flex; justify-content: space-between; margin: -0.25rem 0 1rem; padding-bottom: .7rem; }
        .campaign-clone-dialog-header h2 { color: var(--co-ink); font-size: 15px; font-weight: 760; margin: 0; }
        .campaign-clone-form-content .form-group { margin-bottom: 1rem; }
        /* Keep every campaign overlay inside the Command OS visual system. */
        .campaign-status-dialog,
        .campaign-clone-dialog {
            max-height: min(90dvh, 56rem);
            overscroll-behavior: contain;
            scrollbar-color: var(--co-border-strong) transparent;
        }
        .campaign-status-dialog[open],
        .campaign-clone-dialog[open] { animation: campaign-dialog-enter .18s cubic-bezier(.2,.8,.2,1) both; }
        @keyframes campaign-dialog-enter {
            from { opacity: 0; transform: translateY(8px) scale(.985); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .campaign-status-dialog::backdrop,
        .campaign-clone-dialog::backdrop { background: rgb(8 13 31 / 64%); backdrop-filter: blur(6px); }
        .campaign-status-dialog form > .d-flex,
        .campaign-status-dialog > .d-flex { gap: 8px; margin-top: 1.15rem; }
        .campaign-status-dialog .btn-alt-secondary,
        .campaign-clone-dialog .btn-alt-secondary {
            border: 1px solid var(--co-border-strong);
            color: var(--co-ink);
            background: var(--co-surface-muted);
        }
        .campaign-status-dialog .btn-primary,
        .campaign-clone-dialog #clone-submit {
            border-color: var(--co-purple);
            color: #fff;
            background: linear-gradient(110deg, var(--co-purple-bright), var(--co-purple));
            box-shadow: 0 5px 14px color-mix(in srgb, var(--co-purple) 22%, transparent);
        }
        .campaign-status-dialog .btn-danger { border-color: #d43e60; color: #fff; background: #d43e60; }
        .campaign-status-dialog .btn:focus-visible,
        .campaign-clone-dialog .btn:focus-visible { outline: 3px solid color-mix(in srgb, var(--co-purple) 35%, transparent); outline-offset: 2px; }
        .campaign-clone-dialog { padding: clamp(16px, 2.4vw, 26px); }
        .campaign-clone-dialog-header {
            position: sticky;
            z-index: 2;
            top: calc(-1 * clamp(16px, 2.4vw, 26px));
            margin: calc(-1 * clamp(16px, 2.4vw, 26px)) calc(-1 * clamp(16px, 2.4vw, 26px)) 18px;
            padding: 18px clamp(16px, 2.4vw, 26px) 14px;
            background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)), var(--co-surface) 72%);
            backdrop-filter: blur(16px);
        }
        .campaign-clone-dialog-header h2 { display: flex; align-items: center; gap: 9px; font-size: 16px; letter-spacing: -.025em; }
        .campaign-clone-dialog-header h2::before {
            display: grid;
            width: 34px;
            height: 34px;
            place-items: center;
            border-radius: 10px;
            color: #fff;
            background: linear-gradient(145deg, var(--co-purple-bright), var(--co-purple));
            content: "⧉";
            font-size: 17px;
        }
        .campaign-clone-dialog-header .btn { display: grid; width: 34px; height: 34px; place-items: center; padding: 0; border-radius: 10px; }
        .campaign-clone-form-content > .alert { margin-bottom: 16px; padding: 12px 14px; border: 1px solid var(--co-border); border-radius: 11px; color: var(--co-muted); background: var(--co-surface-muted); font-size: 11px; line-height: 1.55; }
        .campaign-clone-form-content > .alert-info { border-color: color-mix(in srgb, var(--co-blue) 24%, var(--co-border)); color: var(--co-ink); background: color-mix(in srgb, var(--co-blue) 7%, var(--co-surface)); }
        .campaign-clone-form-content > .alert-danger { border-color: color-mix(in srgb, #d43e60 30%, var(--co-border)); background: color-mix(in srgb, #d43e60 7%, var(--co-surface)); }
        .campaign-clone-form-content form { margin: 0; }
        .campaign-clone-form-content label { margin-bottom: 6px; color: var(--co-muted); font-size: 10px; font-weight: 750; }
        .campaign-clone-form-content .form-control,
        .campaign-clone-form-content .bootstrap-select > .dropdown-toggle {
            min-height: 40px;
            border: 1px solid var(--co-border-strong);
            border-radius: 10px;
            color: var(--co-ink);
            background-color: var(--co-surface);
            box-shadow: none;
            font-size: 11px;
        }
        .campaign-clone-form-content .form-control:focus,
        .campaign-clone-form-content .bootstrap-select > .dropdown-toggle:focus,
        .campaign-clone-form-content .bootstrap-select.show > .dropdown-toggle {
            border-color: var(--co-purple);
            box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 12%, transparent);
        }
        .campaign-clone-form-content .bootstrap-select { width: 100% !important; }
        .campaign-clone-form-content .bootstrap-select .dropdown-menu {
            z-index: 11020;
            overflow: hidden;
            border: 1px solid var(--co-border-strong);
            border-radius: 11px;
            color: var(--co-ink);
            background: var(--co-surface);
            box-shadow: 0 14px 38px rgb(11 18 43 / 20%);
        }
        .campaign-clone-form-content .bootstrap-select .dropdown-menu .inner { scrollbar-color: var(--co-border-strong) transparent; }
        .campaign-clone-form-content .bootstrap-select .dropdown-menu li a { padding: 8px 12px; color: var(--co-ink); font-size: 10px; }
        .campaign-clone-form-content .bootstrap-select .dropdown-menu li a:hover,
        .campaign-clone-form-content .bootstrap-select .dropdown-menu li.selected a { color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); }
        .campaign-clone-form-content .form-text { color: var(--co-muted) !important; font-size: 9px; line-height: 1.5; }
        .campaign-clone-form-content #clone-recipient-estimate { color: var(--co-purple); font-variant-numeric: tabular-nums; }
        .campaign-clone-form-content #clone-status { min-height: 18px; margin: 6px 0 12px; }
        .campaign-clone-form-content #clone-progress .progress { height: 9px; overflow: hidden; border-radius: 99px; background: var(--co-surface-muted); }
        .campaign-clone-form-content #clone-progress .progress-bar { border-radius: inherit; background: linear-gradient(90deg, var(--co-blue), var(--co-purple-bright)); }
        .campaign-clone-form-content form > .d-flex { gap: 8px; padding-top: 12px; border-top: 1px solid var(--co-border); }
        .campaign-clone-form-content form > .d-flex .btn { min-height: 38px; padding-inline: 16px; border-radius: 10px; font-size: 10px; font-weight: 750; }
        .campaign-register-page .campaign-register-filters select.form-control,
        .campaign-register-page .campaign-register-actions select.form-control { appearance: auto; cursor: pointer; }
        .campaign-statistics-dropdown {
            padding: 14px;
            border: 1px solid var(--co-border);
            border-radius: 0 0 12px 12px;
            color: var(--co-ink);
            background: linear-gradient(110deg, color-mix(in srgb, var(--co-purple) 5%, var(--co-surface-muted)), var(--co-surface-muted));
        }
        .campaign-statistics-table { overflow: hidden; border: 1px solid var(--co-border); border-radius: 10px; background: var(--co-surface); }
        .campaign-statistics-table thead th { background: var(--co-surface-muted); }
        #campaign-auto-test-feedback { border-radius: 11px; box-shadow: var(--co-shadow); font-size: 11px; }
        /* The date range picker is attached directly to body by its vendor plugin. */
        body.command-os-shell .daterangepicker {
            z-index: 11010;
            overflow: hidden;
            border: 1px solid var(--co-border-strong);
            border-radius: 14px;
            color: var(--co-ink);
            background: var(--co-surface);
            box-shadow: 0 18px 54px rgb(11 18 43 / 24%);
            font-family: Inter, 'Segoe UI', Arial, sans-serif;
            font-size: 11px;
        }
        body.command-os-shell .daterangepicker:before { border-bottom-color: var(--co-border-strong); }
        body.command-os-shell .daterangepicker:after { border-bottom-color: var(--co-surface); }
        body.command-os-shell .daterangepicker .calendar-table { border: 0; border-radius: 9px; background: var(--co-surface); }
        body.command-os-shell .daterangepicker .calendar-table th,
        body.command-os-shell .daterangepicker .calendar-table td { min-width: 32px; height: 30px; border-radius: 8px; color: var(--co-ink); font-size: 10px; }
        body.command-os-shell .daterangepicker .calendar-table th { color: var(--co-muted); font-weight: 750; }
        body.command-os-shell .daterangepicker .calendar-table th.month { color: var(--co-ink); font-size: 11px; font-weight: 800; }
        body.command-os-shell .daterangepicker .calendar-table th.available span { border-color: var(--co-muted); }
        body.command-os-shell .daterangepicker .calendar-table th.available:hover,
        body.command-os-shell .daterangepicker td.available:hover { color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); }
        body.command-os-shell .daterangepicker td.off,
        body.command-os-shell .daterangepicker td.off.in-range,
        body.command-os-shell .daterangepicker td.off.start-date,
        body.command-os-shell .daterangepicker td.off.end-date { color: var(--co-subtle); background: transparent; opacity: .55; }
        body.command-os-shell .daterangepicker td.in-range { color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 11%, var(--co-surface)); }
        body.command-os-shell .daterangepicker td.active,
        body.command-os-shell .daterangepicker td.active:hover { color: #fff; background: linear-gradient(135deg, var(--co-purple-bright), var(--co-purple)); box-shadow: 0 3px 9px color-mix(in srgb, var(--co-purple) 25%, transparent); }
        body.command-os-shell .daterangepicker .ranges { padding: 8px; }
        body.command-os-shell .daterangepicker .ranges ul { width: 142px; }
        body.command-os-shell .daterangepicker .ranges li { margin: 2px 0; padding: 9px 10px; border-radius: 8px; color: var(--co-muted); font-size: 10px; font-weight: 650; }
        body.command-os-shell .daterangepicker .ranges li:hover { color: var(--co-purple); background: color-mix(in srgb, var(--co-purple) 8%, var(--co-surface)); }
        body.command-os-shell .daterangepicker .ranges li.active { color: #fff; background: linear-gradient(105deg, var(--co-purple-bright), var(--co-purple)); }
        body.command-os-shell .daterangepicker .drp-calendar.left { border-left-color: var(--co-border); }
        body.command-os-shell .daterangepicker .drp-buttons { border-top-color: var(--co-border); color: var(--co-muted); }
        body.command-os-shell .daterangepicker .drp-selected { font-size: 9px; }
        body.command-os-shell .daterangepicker .drp-buttons .btn { margin-left: 6px; padding: 7px 11px; border: 1px solid var(--co-border-strong); border-radius: 8px; color: var(--co-ink); background: var(--co-surface-muted); font-size: 10px; }
        body.command-os-shell .daterangepicker .drp-buttons .applyBtn { border-color: var(--co-purple); color: #fff; background: linear-gradient(105deg, var(--co-purple-bright), var(--co-purple)); }
        html[data-command-theme='dark'] body.command-os-shell .daterangepicker .calendar-table .next span,
        html[data-command-theme='dark'] body.command-os-shell .daterangepicker .calendar-table .prev span { border-color: var(--co-muted); }
        html[data-command-theme='dark'] body.command-os-shell .daterangepicker .ranges li:hover { background: color-mix(in srgb, var(--co-purple) 16%, var(--co-surface)); }
        @media (max-width: 767.98px) {
            .campaign-status-dialog { padding: 18px; }
            .campaign-clone-dialog { width: min(96vw, 38rem); }
            body.command-os-shell .daterangepicker { position: fixed !important; top: 50% !important; left: 50% !important; right: auto !important; width: min(94vw, 350px); max-height: 86dvh; overflow: auto; transform: translate(-50%, -50%); }
            body.command-os-shell .daterangepicker:before,
            body.command-os-shell .daterangepicker:after { display: none; }
            body.command-os-shell .daterangepicker .ranges,
            body.command-os-shell .daterangepicker .drp-calendar { float: none; width: 100%; max-width: none; }
            body.command-os-shell .daterangepicker .ranges ul { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 3px; width: 100%; }
            body.command-os-shell .daterangepicker .drp-calendar.left { padding: 8px; }
            body.command-os-shell .daterangepicker .drp-calendar.right { padding: 0 8px 8px; }
            body.command-os-shell .daterangepicker.show-calendar .ranges { margin-top: 0; }
        }
        @media (prefers-reduced-motion: reduce) {
            .campaign-status-dialog[open], .campaign-clone-dialog[open] { animation: none; }
        }
        html[data-command-theme='dark'] .campaign-register-table .badge-warning { color: #ffd591; background: rgb(209 126 20 / 22%); }
        html[data-command-theme='dark'] .campaign-register-table .badge-success { color: #75e4b4; background: rgb(25 173 116 / 20%); }
        html[data-command-theme='dark'] .campaign-register-table .badge-danger { color: #ff9eae; background: rgb(220 71 102 / 20%); }
        @media (max-width: 1299.98px) {
            .campaign-workspace-grid { grid-template-columns: minmax(0, 1fr); }
            .campaign-intelligence { grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; }
            .campaign-analytics-card { grid-row: span 2; }
        }
        @media (max-width: 767.98px) {
            .campaign-register-page .campaign-register-page-header { min-height: 115px; }
            .campaign-hero-illustration { top: 20px; right: 7%; transform: rotate(-15deg) scale(.8); }
            .campaign-workspace-grid { gap: 12px; }
            .campaign-overview { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .campaign-overview-card { min-height: 74px; }
            .campaign-overview-card:last-child { grid-column: 1 / -1; }
            .campaign-intelligence { grid-template-columns: minmax(0, 1fr); }
            .campaign-analytics-card { grid-row: auto; }
            .campaign-information-grid { gap: 0 10px; }
        }
        @media (prefers-reduced-motion: reduce) {
            body.command-os-shell .campaign-register-page-header::before,
            body.command-os-shell .campaign-register-page-header::after { animation: none; }
        }
        @media (max-width: 1100px) {
            .campaign-register-toolbar { align-items: stretch !important; }
            .campaign-register-actions { flex: 1 1 100%; }
            .campaign-register-filters { flex: 1 1 100%; justify-content: flex-start; }
            body.command-os-shell .campaign-register-page-header { flex-wrap: wrap; }
            .campaign-register-page .block-options { flex: 1 1 100%; justify-content: flex-start; }
            .campaign-availability-controls { flex-wrap: wrap; justify-content: flex-start; }
            .campaign-register-scroll-note { display: flex; align-items: center; gap: 6px; }
        }
        @media (max-width: 767.98px) {
            body.command-os-shell .campaign-register-page-header { align-items: flex-start; flex-direction: column; padding: 14px; }
            .campaign-register-page .block-options { justify-content: space-between; width: 100%; }
            body.command-os-shell .campaign-register-page > .block-content { padding: 12px; }
            .campaign-register-toolbar { padding: 9px; }
            .campaign-register-actions { width: 100%; }
            .campaign-register-actions .form-control { min-width: 116px; }
            .campaign-register-filters { align-items: center; width: 100%; }
            .campaign-availability-controls { justify-content: flex-start; }
            .campaign-operator-filter { flex: 0 1 auto; align-items: center; }
            .campaign-availability-controls select.form-control { flex: 0 1 180px; min-width: 150px; }
            .campaign-register-filters > label:not(.sr-only) { flex: 0 0 100%; }
            .campaign-register-filters .campaign-date-range { flex: 1 1 100%; width: 100%; }
            .campaign-register-filters .campaign-search-control { flex: 1 1 calc(100% - 46px); min-width: 0; }
            .campaign-register-filters input[type="search"] { width: 100%; }
            .campaign-register-test-link { flex: 1 1 100%; justify-content: center; }
            .campaign-register-page .campaign-register-row-actions { grid-template-columns: repeat(4, 34px); gap: 4px; }
            .campaign-register-page .campaign-register-row-actions .campaign-register-icon-action { width: 34px; min-width: 34px; height: 34px; min-height: 34px; }
        }
        @media (max-width: 767.98px) {
            .campaign-register-table th,
            .campaign-register-table th[data-campaign-column="send"],
            .campaign-register-table td[data-campaign-column="send"] { position: static; z-index: auto; box-shadow: none; }
        }
        @media (max-width: 420px) {
            .campaign-register-heading-icon { flex-basis: 40px; width: 40px; height: 40px; }
            body.command-os-shell .campaign-register-page .campaign-register-heading-copy .block-title { font-size: 18px; }
            .campaign-register-actions { gap: 6px; }
            .campaign-register-create { flex: 1 1 100%; }
            .campaign-register-active { flex: 1 1 auto; }
        }
    </style>
@endpush

@push('scripts')
    @vite('resources/js/campaign-register.ts')
    <script src="{{ asset('console-assets/vendor/daterangepicker/daterangepicker.js') }}?v=3.1.0"></script>
    <script src="{{ asset('console-assets/analytics-date-range.js') }}?v={{ substr(sha1_file(public_path('console-assets/analytics-date-range.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('console-assets/campaign-register-controls.js') }}?v={{ substr(sha1_file(public_path('console-assets/campaign-register-controls.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('console-assets/campaign-clone-modal.js') }}?v={{ substr(sha1_file(public_path('console-assets/campaign-clone-modal.js')), 0, 12) }}" defer></script>
    <script>
        (() => {
            const analyticsGrid = document.querySelector('.campaign-workspace-grid');
            const analyticsAside = document.getElementById('campaign-intelligence');
            const analyticsVisibilityToggle = document.getElementById('campaign-analytics-visibility-toggle');
            if (analyticsGrid && analyticsAside && analyticsVisibilityToggle) {
                const storageKey = analyticsVisibilityToggle.dataset.storageKey;
                let analyticsVisible = true;
                try {
                    const storedValue = window.localStorage.getItem(storageKey);
                    if (storedValue === 'hidden') analyticsVisible = false;
                } catch (_) {
                    // The control remains available when browser storage is disabled.
                }
                const updateAnalyticsVisibility = visible => {
                    analyticsVisible = visible;
                    analyticsAside.hidden = !visible;
                    analyticsGrid.classList.toggle('is-analytics-hidden', !visible);
                    analyticsVisibilityToggle.setAttribute('aria-expanded', String(visible));
                    analyticsVisibilityToggle.querySelector('span').textContent = visible ? 'Hide analytics' : 'Show analytics';
                    analyticsVisibilityToggle.querySelector('i').className = `fas ${visible ? 'fa-chart-bar' : 'fa-chart-line'}`;
                    try {
                        window.localStorage.setItem(storageKey, visible ? 'visible' : 'hidden');
                    } catch (_) {
                        // The current page still reflects the user's selection.
                    }
                };
                updateAnalyticsVisibility(analyticsVisible);
                analyticsVisibilityToggle.addEventListener('click', () => updateAnalyticsVisibility(!analyticsVisible));
            }

            const statusDialog = document.getElementById('campaign-status-dialog');
            const statusForm = document.getElementById('campaign-status-form');
            const statusConfirm = document.getElementById('campaign-status-confirm');
            const statusDescription = document.getElementById('campaign-status-description');
            const statusValue = document.getElementById('campaign-status-value');
            const bulkForm = document.getElementById('campaign-bulk-form');
            const bulkDialog = document.getElementById('campaign-bulk-dialog');
            const bulkButton = document.getElementById('campaign-bulk-disable-open');
            const selectedCount = document.getElementById('campaign-selection-count');
            const selectAll = document.getElementById('campaign-select-all');
            const rowSelections = Array.from(document.querySelectorAll('.campaign-row-select'));
            const selectableRows = rowSelections.filter(input => !input.disabled);
            const autoTestForms = Array.from(document.querySelectorAll('[data-campaign-auto-test-form]'));
            const autoTestFeedback = document.getElementById('campaign-auto-test-feedback');
            const liveSendProgress = Array.from(document.querySelectorAll('[data-campaign-send-progress]'));
            const snapshotProgressRows = Array.from(document.querySelectorAll('[data-campaign-snapshot-progress]'));
            const stopDialog = document.getElementById('campaign-stop-dialog');
            const stopForm = document.getElementById('campaign-stop-form');
            const stopCancel = document.getElementById('campaign-stop-cancel');
            const stopConfirm = document.getElementById('campaign-stop-confirm');
            const actionDialog = document.getElementById('campaign-action-dialog');
            const actionCancel = document.getElementById('campaign-action-cancel');
            const actionConfirm = document.getElementById('campaign-action-confirm');
            const confirmCampaignAction = (title, description, label) => new Promise(resolve => {
                if (actionDialog.open) {
                    resolve(false);
                    return;
                }
                document.getElementById('campaign-action-title').textContent = title;
                document.getElementById('campaign-action-description').textContent = description;
                actionConfirm.textContent = label;
                let confirmed = false;
                actionConfirm.onclick = () => { confirmed = true; actionDialog.close(); };
                actionCancel.onclick = () => actionDialog.close();
                actionDialog.addEventListener('close', () => resolve(confirmed), {once: true});
                actionDialog.showModal();
                actionCancel.focus();
            });

            document.querySelectorAll('[data-campaign-stop-open]').forEach(button => {
                button.addEventListener('click', () => {
                    stopForm.action = button.dataset.stopUrl;
                    document.getElementById('campaign-stop-description').textContent = `Stop sending “${button.dataset.campaignName}”? No new recipients will start. A message already being submitted to SMTP may finish.`;
                    stopDialog.showModal();
                    stopCancel.focus();
                });
            });
            stopCancel.addEventListener('click', () => stopDialog.close());
            stopForm.addEventListener('submit', () => {
                stopConfirm.disabled = true;
                stopConfirm.setAttribute('aria-busy', 'true');
                stopConfirm.textContent = 'Stopping…';
            });

            snapshotProgressRows.forEach(progress => {
                const refreshProgress = async () => {
                    try {
                        const response = await fetch(progress.dataset.progressUrl, {
                            cache: 'no-store',
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        if (!response.ok) return;
                        const result = await response.json();
                        const cell = progress.closest('td');
                        const badge = cell.querySelector('[data-snapshot-state]');
                        const summary = cell.querySelector('[data-snapshot-summary]');
                        const error = cell.querySelector('[data-snapshot-error]');
                        const bar = progress.querySelector('.progress-bar');
                        const percent = Math.max(0, Math.min(100, Number(result.percent || 0)));
                        progress.setAttribute('aria-valuenow', String(percent));
                        bar.style.width = `${Math.max(5, percent)}%`;
                        if (result.stage === 'suppression_file' && result.total) {
                            summary.textContent = `Checking suppression file · ${Math.floor(result.processed / 1048576)} MB of ${Math.ceil(result.total / 1048576)} MB`;
                        } else if (result.stage === 'audience' && result.total !== null) {
                            summary.textContent = `Checking selected addresses · ${Number(result.processed).toLocaleString()} of ${Number(result.total).toLocaleString()} · ${percent}%`;
                        } else {
                            const stages = {
                                queued: 'Waiting for the background preparation worker…',
                                counting_audience: 'Counting selected list addresses…',
                                writing_snapshot: 'Saving the recipient snapshot…',
                            };
                            summary.textContent = stages[result.stage] || `Preparing the cloned recipient list… ${percent}%`;
                        }
                        if (result.status === 'snapshot_failed') {
                            badge.textContent = 'PREPARATION FAILED';
                            badge.className = 'badge badge-danger';
                            error.hidden = false;
                            error.textContent = result.error || 'Recipient preparation failed. Open the campaign to review and retry.';
                            progress.removeAttribute('data-campaign-snapshot-progress');
                        } else if (result.ready) {
                            badge.textContent = 'DRAFT READY';
                            badge.className = 'badge badge-success';
                            summary.textContent = `Recipient snapshot ready · ${Number(result.total || result.processed || 0).toLocaleString()} addresses`;
                            progress.removeAttribute('data-campaign-snapshot-progress');
                            window.setTimeout(() => window.location.reload(), 900);
                        }
                    } catch (_) {
                        // Keep the last displayed progress when one status poll fails.
                    }
                };
                refreshProgress();
                const timer = window.setInterval(() => {
                    if (!progress.isConnected || !progress.hasAttribute('data-campaign-snapshot-progress')) {
                        window.clearInterval(timer);
                        return;
                    }
                    refreshProgress();
                }, 4000);
            });

            const metricDefinitions = [
                ['opens', 'OPEN'], ['clicks', 'CLICK'], ['leads', 'COUNT LEAD'], ['lead_revenue', 'LEAD'],
                ['unsubscribes', 'UNSUBSCRIBE'], ['bots', 'BOT'],
            ];
            const numberFormat = new Intl.NumberFormat();
            const currencyFormat = new Intl.NumberFormat(undefined, {style: 'currency', currency: 'USD', minimumFractionDigits: 0, maximumFractionDigits: 2});
            const renderCampaignStatistics = (target, rows) => {
                target.replaceChildren();
                if (!Array.isArray(rows) || rows.length === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'campaign-statistics-empty';
                    empty.textContent = 'No campaign statistics are recorded.';
                    target.append(empty);
                    return;
                }
                const totals = Object.fromEntries(metricDefinitions.map(([key]) => [key, 0]));
                for (const row of rows) {
                    for (const [key] of metricDefinitions) totals[key] += Number(row[key] || 0);
                }
                const table = document.createElement('table');
                table.className = 'table table-sm campaign-statistics-table';
                const head = document.createElement('thead');
                const headRow = document.createElement('tr');
                for (const [, label] of [...metricDefinitions, ['epc', 'EPC']]) {
                    const cell = document.createElement('th');
                    cell.scope = 'col';
                    cell.textContent = label;
                    headRow.append(cell);
                }
                head.append(headRow);
                const body = document.createElement('tbody');
                const row = document.createElement('tr');
                for (const [key] of metricDefinitions) {
                    const cell = document.createElement('td');
                    cell.textContent = key === 'lead_revenue' ? currencyFormat.format(totals[key]) : numberFormat.format(totals[key]);
                    row.append(cell);
                }
                const epc = document.createElement('td');
                epc.textContent = currencyFormat.format(totals.clicks > 0 ? totals.lead_revenue / totals.clicks : 0);
                row.append(epc);
                body.append(row);
                table.append(head, body);
                target.append(table);
            };
            document.querySelectorAll('[data-campaign-statistics-toggle]').forEach(button => {
                button.addEventListener('click', async () => {
                    const panel = document.getElementById(button.getAttribute('aria-controls'));
                    if (!panel) return;
                    const open = button.getAttribute('aria-expanded') !== 'true';
                    button.setAttribute('aria-expanded', String(open));
                    panel.hidden = !open;
                    if (!open || panel.dataset.loaded === 'true') return;
                    const target = panel.querySelector('[data-statistics-content]');
                    target.textContent = 'Loading campaign statistics…';
                    try {
                        const response = await fetch(button.dataset.statisticsUrl, {
                            cache: 'no-store',
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        if (!response.ok) throw new Error('Campaign statistics could not be loaded.');
                        renderCampaignStatistics(target, await response.json());
                        panel.dataset.loaded = 'true';
                    } catch (_) {
                        target.replaceChildren();
                        const message = document.createElement('span');
                        message.className = 'text-danger';
                        message.textContent = 'Campaign statistics could not be loaded. Try opening the full report or close and reopen this panel.';
                        target.append(message);
                    }
                });
            });

            const escapeHtml = str => String(str ?? '').replace(/[&<>'"]/g, tag => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[tag] || tag));

            const renderCampaignTelemetry = (target, data, restoreUrl, restoreAllUrl, clearEventsUrl) => {
                target.replaceChildren();

                const container = document.createElement('div');
                container.className = 'campaign-telemetry-view';

                const banner = document.createElement('div');
                banner.className = 'd-flex align-items-center justify-content-between flex-wrap mb-3 p-2 campaign-telemetry-card';
                banner.style.gap = '8px';

                const bannerLeft = document.createElement('div');
                bannerLeft.className = 'd-flex align-items-center flex-wrap';
                bannerLeft.style.gap = '6px';

                if (data.auto_failover_enabled) {
                    const patternChips = String(data.patterns || '')
                        .split(/[\r\n,;]+/)
                        .map(p => p.trim())
                        .filter(Boolean)
                        .map(p => `<code class="badge badge-primary px-2 py-1">${escapeHtml(p)}</code>`)
                        .join('');
                    bannerLeft.innerHTML = `
                        <span class="badge badge-success px-2 py-1"><i class="fas fa-shield-alt mr-1"></i> CIRCUIT BREAKER: ENABLED</span>
                        <span class="badge badge-info px-2 py-1">Threshold: ${data.threshold} errors</span>
                        <span class="badge badge-secondary px-2 py-1">Spool Purge: ${data.purge_spool ? 'Active' : 'Off'}</span>
                        <span class="small text-muted">Queue Errors:</span>${patternChips || '<span class="small text-muted">None</span>'}
                    `;
                } else {
                    bannerLeft.innerHTML = `
                        <span class="badge badge-secondary px-2 py-1 mr-2"><i class="fas fa-shield-alt mr-1"></i> CIRCUIT BREAKER: DISABLED</span>
                        <span class="small text-muted">Automated deferral failover is disabled for this campaign.</span>
                    `;
                }

                const bannerRight = document.createElement('div');
                const disabledCount = (data.disabled_domains || []).length;
                if (disabledCount > 0) {
                    bannerRight.innerHTML = `<span class="badge badge-danger px-2 py-1"><i class="fas fa-exclamation-triangle mr-1"></i> ${disabledCount} DOMAIN(S) REMOVED ON DEFERRAL</span>`;
                } else {
                    bannerRight.innerHTML = `<span class="badge badge-success px-2 py-1"><i class="fas fa-check-circle mr-1"></i> ALL DOMAINS HEALTHY</span>`;
                }

                banner.append(bannerLeft, bannerRight);
                container.append(banner);

                const sr = data.send_run || null;
                const kpiBar = document.createElement('div');
                kpiBar.className = 'mb-3 p-3 rounded text-white shadow-sm';
                kpiBar.style.background = 'linear-gradient(125deg, #131836 0%, #1e2352 55%, #2a1d54 100%)';
                kpiBar.style.border = '1px solid rgba(122, 60, 255, 0.35)';
                const isLive = sr && ['running', 'planned'].includes(sr.state);
                kpiBar.innerHTML = `
                    <div class="d-flex align-items-center justify-content-between flex-wrap mb-2" style="gap: 8px;">
                        <div class="d-flex align-items-center" style="gap: 8px;">
                            <span class="badge ${isLive ? 'badge-success' : 'badge-secondary'} px-2 py-1">
                                <i class="fas fa-circle mr-1" style="font-size: 8px;"></i> ${isLive ? 'LIVE STREAM' : (sr ? sr.state.toUpperCase() : 'NO RUN YET')}
                            </span>
                            <strong class="small">${escapeHtml(data.campaign_name || 'Campaign')}</strong>
                        </div>
                        <span class="small font-mono" style="color: #b8c2ff;">${sr ? `${Number(sr.processed || 0).toLocaleString()} / ${Number(sr.total || 0).toLocaleString()} (${sr.percent || 0}%)` : '0 / 0 (0%)'}</span>
                    </div>
                    <div class="progress mb-3" style="height: 7px; background: rgba(255,255,255,0.12); border-radius: 99px;">
                        <div class="progress-bar" style="width: ${sr ? (sr.percent || 0) : 0}%; background: linear-gradient(90deg, #4888f4, #9a4cff); border-radius: 99px;"></div>
                    </div>
                    <div class="row text-center">
                        <div class="col-6 col-md-3 mb-1">
                            <div class="p-2 rounded" style="background: rgba(255,255,255,0.06);">
                                <div class="small" style="color: #9aa7d6; font-size: 10px; text-transform: uppercase;">Processed</div>
                                <div class="h5 mb-0 font-weight-bold text-white">${sr ? Number(sr.processed || 0).toLocaleString() : 0}</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3 mb-1">
                            <div class="p-2 rounded" style="background: rgba(16, 185, 129, 0.14);">
                                <div class="small" style="color: #6ee7b7; font-size: 10px; text-transform: uppercase;">Accepted</div>
                                <div class="h5 mb-0 font-weight-bold" style="color: #34d399;">${sr ? Number(sr.accepted || 0).toLocaleString() : 0}</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3 mb-1">
                            <div class="p-2 rounded" style="background: rgba(239, 68, 68, 0.14);">
                                <div class="small" style="color: #fca5a5; font-size: 10px; text-transform: uppercase;">Rejected / Bounced</div>
                                <div class="h5 mb-0 font-weight-bold" style="color: #f87171;">${sr ? Number(sr.rejected || 0).toLocaleString() : 0}</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3 mb-1">
                            <div class="p-2 rounded" style="background: rgba(245, 158, 11, 0.14);">
                                <div class="small" style="color: #fcd34d; font-size: 10px; text-transform: uppercase;">Suppressed / Uncertain</div>
                                <div class="h5 mb-0 font-weight-bold" style="color: #fbbf24;">${sr ? Number((sr.suppressed || 0) + (sr.uncertain || 0)).toLocaleString() : 0}</div>
                            </div>
                        </div>
                    </div>
                `;
                container.append(kpiBar);

                const row = document.createElement('div');
                row.className = 'row';

                const colDomains = document.createElement('div');
                colDomains.className = 'col-md-5 mb-2';
                const domainCard = document.createElement('div');
                domainCard.className = 'h-100 campaign-telemetry-card';
                domainCard.innerHTML = `
                    <div class="px-3 py-2 font-weight-bold campaign-telemetry-card-header d-flex align-items-center justify-content-between">
                        <div><i class="fas fa-network-wired text-primary mr-1"></i> Assigned Domains &amp; Rotation Status</div>
                        ${disabledCount > 0 && restoreAllUrl ? '<button type="button" class="btn btn-outline-success btn-sm py-0 px-2" data-telemetry-restore-all>Restore All</button>' : ''}
                    </div>
                `;
                const restoreAllBtn = domainCard.querySelector('[data-telemetry-restore-all]');
                if (restoreAllBtn) {
                    restoreAllBtn.addEventListener('click', async () => {
                        restoreAllBtn.disabled = true;
                        restoreAllBtn.textContent = 'Restoring…';
                        try {
                            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
                            const resp = await fetch(restoreAllUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': csrf,
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: JSON.stringify({})
                            });
                            if (!resp.ok) throw new Error('Bulk restore failed');
                            target.dispatchEvent(new CustomEvent('telemetry:refresh'));
                        } catch (_) {
                            alert('Could not restore all domains. Please try again.');
                            restoreAllBtn.disabled = false;
                            restoreAllBtn.textContent = 'Restore All';
                        }
                    });
                }
                const domainBody = document.createElement('div');
                domainBody.className = 'card-body p-0';
                domainBody.style.maxHeight = '240px';
                domainBody.style.overflowY = 'auto';

                const domainList = data.domains || [];
                if (domainList.length === 0) {
                    domainBody.innerHTML = `<div class="p-3 text-muted small">No specific VMTA domains configured. Using primary server IPs.</div>`;
                } else {
                    const domainTable = document.createElement('table');
                    domainTable.className = 'table table-sm table-hover mb-0';
                    domainTable.innerHTML = `
                        <thead class="thead-light">
                            <tr>
                                <th>Domain</th>
                                <th>Status</th>
                                <th class="text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    `;
                    const tbody = domainTable.querySelector('tbody');
                    domainList.forEach(item => {
                        const tr = document.createElement('tr');
                        const isDis = item.status === 'disabled';
                        tr.innerHTML = `
                            <td>
                                <strong>${escapeHtml(item.domain)}</strong>
                                ${item.error_count > 0 ? `<span class="badge badge-warning ml-1">${item.error_count} err</span>` : ''}
                            </td>
                            <td>
                                ${isDis ? `<span class="badge badge-danger"><i class="fas fa-ban mr-1"></i> Removed</span>` : `<span class="badge badge-success"><i class="fas fa-check mr-1"></i> Active</span>`}
                            </td>
                            <td class="text-right"></td>
                        `;
                        const actionCell = tr.querySelector('td:last-child');
                        if (isDis) {
                            const restoreBtn = document.createElement('button');
                            restoreBtn.type = 'button';
                            restoreBtn.className = 'btn btn-outline-success btn-sm py-0 px-2';
                            restoreBtn.textContent = 'Restore';
                            restoreBtn.title = 'Re-add domain to rotation';
                            restoreBtn.addEventListener('click', async () => {
                                restoreBtn.disabled = true;
                                restoreBtn.textContent = 'Restoring…';
                                try {
                                    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
                                    const resp = await fetch(restoreUrl, {
                                        method: 'POST',
                                        headers: {
                                            'Content-Type': 'application/json',
                                            'Accept': 'application/json',
                                            'X-CSRF-TOKEN': csrf,
                                            'X-Requested-With': 'XMLHttpRequest'
                                        },
                                        body: JSON.stringify({ domain: item.domain })
                                    });
                                    if (!resp.ok) throw new Error('Restore failed');
                                    target.dispatchEvent(new CustomEvent('telemetry:refresh'));
                                } catch (_) {
                                    alert('Could not restore domain. Please try again.');
                                    restoreBtn.disabled = false;
                                    restoreBtn.textContent = 'Restore';
                                }
                            });
                            actionCell.append(restoreBtn);
                        } else {
                            actionCell.innerHTML = `<span class="text-muted small">—</span>`;
                        }
                        tbody.append(tr);
                    });
                    domainBody.append(domainTable);
                }
                domainCard.append(domainBody);
                colDomains.append(domainCard);

                const colEvents = document.createElement('div');
                colEvents.className = 'col-md-7 mb-2';
                const eventCard = document.createElement('div');
                eventCard.className = 'h-100 campaign-telemetry-card';
                const events = data.events || [];
                eventCard.innerHTML = `
                    <div class="px-3 py-2 font-weight-bold campaign-telemetry-card-header d-flex align-items-center justify-content-between">
                        <div><i class="fas fa-history text-info mr-1"></i> Automated Failover Process Log</div>
                        <div class="d-flex align-items-center" style="gap: 8px;">
                            <small class="text-muted">Real-time circuit breaker audit</small>
                            ${events.length > 0 && clearEventsUrl ? '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" data-telemetry-clear-log>Clear Log</button>' : ''}
                        </div>
                    </div>
                `;
                const clearLogBtn = eventCard.querySelector('[data-telemetry-clear-log]');
                if (clearLogBtn) {
                    clearLogBtn.addEventListener('click', async () => {
                        clearLogBtn.disabled = true;
                        clearLogBtn.textContent = 'Clearing…';
                        try {
                            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
                            const resp = await fetch(clearEventsUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': csrf,
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: JSON.stringify({})
                            });
                            if (!resp.ok) throw new Error('Clear log failed');
                            target.dispatchEvent(new CustomEvent('telemetry:refresh'));
                        } catch (_) {
                            alert('Could not clear failover log. Please try again.');
                            clearLogBtn.disabled = false;
                            clearLogBtn.textContent = 'Clear Log';
                        }
                    });
                }
                const eventBody = document.createElement('div');
                eventBody.className = 'card-body p-2';
                eventBody.style.maxHeight = '240px';
                eventBody.style.overflowY = 'auto';
                if (events.length === 0) {
                    eventBody.innerHTML = `
                        <div class="text-center py-4 text-muted small">
                            <i class="fas fa-check-circle text-success fa-2x mb-2 d-block"></i>
                            No failover events recorded. Sending clean without rate limit/deferral interruptions.
                        </div>
                    `;
                } else {
                    const list = document.createElement('ul');
                    list.className = 'list-unstyled mb-0';
                    events.forEach(ev => {
                        const li = document.createElement('li');
                        li.className = 'mb-2 p-2 rounded bg-light border-left border-warning';
                        const time = ev.timestamp ? new Date(ev.timestamp).toLocaleTimeString() : '';
                        li.innerHTML = `
                            <div class="d-flex align-items-center justify-content-between">
                                <strong class="small text-dark"><i class="fas fa-exclamation-circle text-warning mr-1"></i> ${escapeHtml(ev.domain)}: ${escapeHtml(ev.action || 'event')}</strong>
                                <span class="badge badge-light border text-muted">${time}</span>
                            </div>
                            <div class="small text-muted mt-1">${escapeHtml(ev.message || ev.error_sample || '')}</div>
                            ${ev.purged_spool ? '<span class="badge badge-info mt-1"><i class="fas fa-trash-alt mr-1"></i> In-Flight PMTA Spool Purged</span>' : ''}
                        `;
                        list.append(li);
                    });
                    eventBody.append(list);
                }
                eventCard.append(eventBody);
                colEvents.append(eventCard);

                row.append(colDomains, colEvents);
                container.append(row);

                const attemptsCard = document.createElement('div');
                attemptsCard.className = 'campaign-telemetry-card mt-2';
                attemptsCard.innerHTML = `
                    <div class="px-3 py-2 font-weight-bold campaign-telemetry-card-header d-flex align-items-center justify-content-between">
                        <div><i class="fas fa-stream text-primary mr-1"></i> Live Email &amp; Error Stream</div>
                        <small class="text-muted">Latest 25 delivery attempts</small>
                    </div>
                `;
                const attemptsBody = document.createElement('div');
                attemptsBody.className = 'p-0';
                const attempts = data.recent_attempts || [];
                if (attempts.length === 0) {
                    attemptsBody.innerHTML = `<div class="p-3 text-center text-muted small">No delivery attempts recorded for the latest run yet.</div>`;
                } else {
                    const wrap = document.createElement('div');
                    wrap.className = 'table-responsive';
                    wrap.style.maxHeight = '260px';
                    const tbl = document.createElement('table');
                    tbl.className = 'table table-sm table-hover mb-0 font-size-sm campaign-telemetry-attempts-table';
                    tbl.innerHTML = `
                        <thead>
                            <tr>
                                <th style="width: 24%;">Email</th>
                                <th style="width: 16%;">IP / VMTA</th>
                                <th style="width: 11%;">Status</th>
                                <th style="width: 10%;">Transport</th>
                                <th style="width: 30%;">Error / Response</th>
                                <th class="text-right" style="width: 9%;">Time</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    `;
                    const atBody = tbl.querySelector('tbody');
                    attempts.forEach((att) => {
                        const st = String(att.state || '').toLowerCase();
                        const badgeClass = st === 'accepted' ? 'badge-success' : (st === 'bounced' || st === 'rejected' || st === 'failed' ? 'badge-danger' : (st === 'suppressed' ? 'badge-warning' : 'badge-secondary'));
                        const tr = document.createElement('tr');
                        const emailText = String(att.email || '—');
                        const ipVmtaText = String(att.ip_vmta || '—');
                        const errText = String(att.error || 'OK');
                        tr.innerHTML = `
                            <td class="font-mono small" title="${escapeHtml(emailText)}">${escapeHtml(emailText)}</td>
                            <td class="font-mono small" title="${escapeHtml(ipVmtaText)}"><span class="badge badge-info">${escapeHtml(ipVmtaText)}</span></td>
                            <td><span class="badge ${badgeClass}">${escapeHtml(st.toUpperCase() || 'UNKNOWN')}</span></td>
                            <td class="small text-muted">${escapeHtml(att.transport || '—')}</td>
                            <td class="small font-mono ${att.error ? 'text-danger' : 'text-muted'}" title="${escapeHtml(errText)}">${escapeHtml(errText)}</td>
                            <td class="small text-muted text-right">${escapeHtml(att.time || '—')}</td>
                        `;
                        atBody.append(tr);
                    });
                    wrap.append(tbl);
                    attemptsBody.append(wrap);
                }
                attemptsCard.append(attemptsBody);
                container.append(attemptsCard);

                target.append(container);
            };

            const selectionCount = document.getElementById('campaign-selection-count');
            const bulkStartBtn = document.getElementById('campaign-bulk-start');
            const bulkPauseBtn = document.getElementById('campaign-bulk-pause');
            const bulkStopBtn = document.getElementById('campaign-bulk-stop');
            const bulkDeleteBtn = document.getElementById('campaign-bulk-delete-btn');
            const updateBulkToolbar = () => {
                const checked = Array.from(document.querySelectorAll('.campaign-row-select:checked'));
                const count = checked.length;
                if (selectionCount) {
                    selectionCount.textContent = `${count} selected`;
                    selectionCount.hidden = false;
                }
                if (bulkStartBtn) bulkStartBtn.disabled = count === 0;
                if (bulkPauseBtn) bulkPauseBtn.disabled = count === 0;
                if (bulkStopBtn) bulkStopBtn.disabled = count === 0;
                if (bulkDeleteBtn) bulkDeleteBtn.disabled = count === 0;
            };
            document.querySelectorAll('.campaign-row-select, #campaign-select-all').forEach((el) => el.addEventListener('change', () => setTimeout(updateBulkToolbar, 0)));
            const runBulkAction = async (mode) => {
                const checked = Array.from(document.querySelectorAll('.campaign-row-select:checked'));
                if (checked.length === 0) return;
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const tasks = checked.map(async (cb) => {
                    const st = cb.dataset.sendState || '';
                    let url = '';
                    const body = new FormData();
                    body.append('_token', csrf);
                    if (mode === 'start') {
                        if ((st === 'paused' || st === 'ended') && cb.dataset.resumeUrl) {
                            url = cb.dataset.resumeUrl;
                        } else if (cb.dataset.sendReady === '1' && cb.dataset.sendUrl) {
                            url = cb.dataset.sendUrl;
                            body.append('idempotency_key', (window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random()}`));
                        }
                    } else if (mode === 'pause' && (st === 'running' || st === 'planned') && cb.dataset.pauseUrl) {
                        url = cb.dataset.pauseUrl;
                    } else if (mode === 'stop' && (st === 'running' || st === 'planned' || st === 'paused' || st === 'ended') && cb.dataset.stopUrl) {
                        url = cb.dataset.stopUrl;
                    }
                    if (!url) return;
                    await fetch(url, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                });
                await Promise.allSettled(tasks);
                window.location.reload();
            };
            bulkStartBtn?.addEventListener('click', () => runBulkAction('start'));
            bulkPauseBtn?.addEventListener('click', () => runBulkAction('pause'));
            bulkStopBtn?.addEventListener('click', () => runBulkAction('stop'));
            updateBulkToolbar();

            document.querySelectorAll('[data-campaign-telemetry-toggle]').forEach(button => {
                let pollInterval = null;
                const panel = document.getElementById(button.getAttribute('aria-controls'));
                if (!panel) return;
                const target = panel.querySelector('[data-telemetry-content]');

                const loadTelemetry = async () => {
                    try {
                        const response = await fetch(button.dataset.telemetryUrl, {
                            cache: 'no-store',
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        if (!response.ok) throw new Error('Telemetry not available');
                        const data = await response.json();
                        renderCampaignTelemetry(
                            target,
                            data,
                            button.dataset.restoreUrl,
                            button.dataset.restoreAllUrl,
                            button.dataset.clearEventsUrl,
                        );
                    } catch (_) {
                        target.innerHTML = '<div class="text-danger p-2">Live telemetry could not be loaded. Please retry.</div>';
                    }
                };

                target.addEventListener('telemetry:refresh', loadTelemetry);

                button.addEventListener('click', async () => {
                    const open = button.getAttribute('aria-expanded') !== 'true';
                    button.setAttribute('aria-expanded', String(open));
                    panel.hidden = !open;
                    if (open) {
                        target.innerHTML = '<div class="text-center py-2"><i class="fas fa-spinner fa-spin mr-1"></i> Loading telemetry and failover status…</div>';
                        await loadTelemetry();
                        if (!pollInterval) {
                            pollInterval = setInterval(loadTelemetry, 4000);
                        }
                    } else {
                        if (pollInterval) {
                            clearInterval(pollInterval);
                            pollInterval = null;
                        }
                    }
                });
            });

            liveSendProgress.forEach(progress => {
                const refreshProgress = async () => {
                    try {
                        const response = await fetch(progress.dataset.progressUrl, {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        if (!response.ok) return;
                        const result = await response.json();
                        const bar = progress.querySelector('.progress-bar');
                        const cell = progress.closest('td');
                        const state = cell.querySelector('[data-send-state]');
                        const summary = cell.querySelector('[data-send-summary]');
                        const next = cell.querySelector('[data-send-next]');
                        progress.setAttribute('aria-valuenow', String(result.percent));
                        bar.style.width = `${result.percent}%`;
                        state.textContent = result.state.replaceAll('_', ' ').toUpperCase();
                        summary.textContent = `${result.processed} / ${result.total} · ${result.accepted} accepted · ${result.rejected} rejected · ${result.suppressed} suppressed · ${result.uncertain} uncertain`;
                        if (next) {
                            const dueAt = result.next_batch_at ? new Date(result.next_batch_at) : null;
                            if (result.state === 'planned') {
                                next.textContent = 'Waiting for send worker…';
                            } else if (result.state === 'running' && dueAt && !Number.isNaN(dueAt.getTime()) && dueAt.getTime() > Date.now()) {
                                const remaining = Math.max(0, (dueAt.getTime() - Date.now()) / 1000);
                                next.textContent = `Next recipient in about ${remaining.toFixed(1)} seconds.`;
                            } else if (result.state === 'running' && Number(next.dataset.sleepEmail) > 0) {
                                next.textContent = `Pacing: ${next.dataset.sleepEmail} ms between recipients.`;
                            } else {
                                next.textContent = result.state === 'running' ? 'Processing next batch…' : '';
                            }
                        }
                        if (!['planned', 'running'].includes(result.state)) {
                            progress.removeAttribute('data-campaign-send-progress');
                            if (!document.querySelector('.modal.show')) {
                                window.setTimeout(() => window.location.reload(), 1200);
                            }
                        }
                    } catch (_) {
                        // A missed refresh does not affect the queued send.
                    }
                };
                refreshProgress();
                const timer = window.setInterval(() => {
                    if (!progress.isConnected || !progress.hasAttribute('data-campaign-send-progress')) {
                        window.clearInterval(timer);
                        return;
                    }
                    refreshProgress();
                }, 4000);
            });

            const updateSelection = () => {
                const count = selectableRows.filter(input => input.checked).length;
                bulkButton.disabled = count === 0;
                selectedCount.textContent = `${count} campaign${count === 1 ? '' : 's'} selected`;
                selectedCount.hidden = count === 0;
                selectAll.checked = count > 0 && count === selectableRows.length;
                selectAll.indeterminate = count > 0 && count < selectableRows.length;
                selectAll.disabled = selectableRows.length === 0;
            };

            rowSelections.forEach(input => input.addEventListener('change', updateSelection));
            document.addEventListener('campaign-clear-bulk-selection', updateSelection);
            document.querySelectorAll('[data-campaign-send-form]').forEach(form => form.addEventListener('submit', async event => {
                event.preventDefault();
                const confirmed = await confirmCampaignAction('Start campaign send', 'Send this saved campaign to its selected, eligible recipients now? The saved sleep values are seconds between recipients and IP groups.', 'Start sending');
                if (!confirmed) {
                    return;
                }
                const button = form.querySelector('button[type="submit"]');
                if (button) {
                    button.disabled = true;
                    button.setAttribute('aria-busy', 'true');
                    button.innerHTML = '<i class="fas fa-spinner fa-spin mr-1" aria-hidden="true"></i>QUEUING';
                }
                form.submit();
            }));
            autoTestForms.forEach(form => form.addEventListener('submit', async event => {
                event.preventDefault();
                const ipCount = Number(form.dataset.ipCount || 0);
                if (ipCount > 100 && !await confirmCampaignAction('Test campaign on many IPs', `This test will use ${ipCount} selected IPs. Continue?`, 'Run test')) {
                    return;
                }

                const submitButton = document.getElementById(form.dataset.submitButton);
                const sendType = document.getElementById(form.dataset.sendTypeSelector);
                const originalMarkup = submitButton.innerHTML;
                const formData = new FormData(form);
                formData.set('send_type', sendType.value);
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
                submitButton.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i><span class="sr-only">Testing campaign</span>';
                autoTestFeedback.className = 'alert alert-info';
                autoTestFeedback.setAttribute('role', 'status');
                autoTestFeedback.textContent = 'Campaign Test is running. This page will stay open while PMTA responds.';
                autoTestFeedback.scrollIntoView({block: 'nearest'});

                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        body: formData,
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        credentials: 'same-origin',
                    });
                    const result = await response.json().catch(() => ({}));
                    const nextKey = form.querySelector('input[name="idempotency_key"]');
                    if (nextKey && result.next_idempotency_key) nextKey.value = result.next_idempotency_key;
                    if (!response.ok) {
                        const firstValidationError = Object.values(result.errors || {}).flat()[0];
                        throw new Error(result.data || result.message || firstValidationError || 'Campaign test failed.');
                    }
                    const accepted = result.outcome === 'accepted_by_transport';
                    autoTestFeedback.className = `alert alert-${accepted ? 'success' : 'warning'}`;
                    autoTestFeedback.setAttribute('role', 'status');
                    autoTestFeedback.textContent = result.data || 'Campaign test completed.';
                    window.AlphaLinkToast?.show(autoTestFeedback.textContent, accepted ? 'success' : 'warning');
                    if (result.attempt_id) {
                        const logLink = document.createElement('a');
                        logLink.href = form.dataset.logsUrl;
                        logLink.className = 'd-inline-block ml-2';
                        logLink.textContent = 'Open campaign test logs';
                        autoTestFeedback.append(' ', logLink);
                    }
                } catch (error) {
                    autoTestFeedback.className = 'alert alert-danger';
                    autoTestFeedback.setAttribute('role', 'alert');
                    autoTestFeedback.textContent = error instanceof Error ? error.message : 'Campaign test failed.';
                    window.AlphaLinkToast?.show(autoTestFeedback.textContent, 'danger');
                } finally {
                    submitButton.disabled = false;
                    submitButton.removeAttribute('aria-busy');
                    submitButton.innerHTML = originalMarkup;
                }
            }));
            selectAll.addEventListener('change', () => {
                selectableRows.forEach(input => { input.checked = selectAll.checked; });
            updateSelection();
                document.dispatchEvent(new CustomEvent('campaign-row-selection-change'));
            });

            document.querySelectorAll('.campaign-status-open').forEach(button => {
                button.addEventListener('click', () => {
                    const nextActive = button.dataset.nextActive === '1';
                    statusForm.action = button.dataset.statusUrl;
                    statusValue.value = nextActive ? '1' : '0';
                    statusDescription.textContent = nextActive
                        ? `Restore “${button.dataset.campaignName}” to the active campaign list?`
                        : `Disable “${button.dataset.campaignName}”? It will be excluded from the active campaign list. Stop any active send first.`;
                    statusConfirm.textContent = nextActive ? 'Restore campaign' : 'Disable campaign';
                    statusDialog.showModal();
                });
            });

            document.getElementById('campaign-status-cancel').addEventListener('click', () => statusDialog.close());
            statusForm.addEventListener('submit', () => {
                statusConfirm.disabled = true;
                statusConfirm.setAttribute('aria-busy', 'true');
                statusConfirm.textContent = 'Saving…';
            });

            bulkForm.addEventListener('submit', event => {
                if (selectableRows.every(input => !input.checked)) {
                    event.preventDefault();
                    return;
                }
                event.preventDefault();
                bulkDialog.showModal();
            });
            document.getElementById('campaign-bulk-cancel').addEventListener('click', () => bulkDialog.close());
            document.getElementById('campaign-bulk-confirm').addEventListener('click', () => {
                const confirm = document.getElementById('campaign-bulk-confirm');
                confirm.disabled = true;
                confirm.setAttribute('aria-busy', 'true');
                confirm.textContent = 'Disabling…';
                bulkForm.submit();
            });

            const ispPopover = document.getElementById('campaign-isp-popover');
            if (ispPopover) {
                const ispBrandBox = document.getElementById('campaign-isp-popover-brand');
                const ispNameEl = document.getElementById('campaign-isp-popover-isp');
                const ispCountryEl = document.getElementById('campaign-isp-popover-country');
                const ispTitleEl = document.getElementById('campaign-isp-popover-title');
                const ispCopyBtn = document.getElementById('campaign-isp-popover-copy');
                const ispCloseBtn = document.getElementById('campaign-isp-popover-close');
                const ispSearchWrap = document.getElementById('campaign-isp-popover-search-wrap');
                const ispSearchInput = document.getElementById('campaign-isp-popover-search');
                const ispBodyEl = document.getElementById('campaign-isp-popover-body');
                const ispSummaryEl = document.getElementById('campaign-isp-popover-summary');
                let activeIspTrigger = null;
                let currentIspItems = [];

                const renderIspPills = (query = '') => {
                    ispBodyEl.replaceChildren();
                    const term = query.trim().toLowerCase();
                    const filtered = term === ''
                        ? currentIspItems
                        : currentIspItems.filter(item =>
                            String(item.label || '').toLowerCase().includes(term)
                            || String(item.list_name || '').toLowerCase().includes(term)
                            || String(item.type || '').toLowerCase().includes(term)
                        );

                    if (filtered.length === 0) {
                        const empty = document.createElement('div');
                        empty.className = 'campaign-isp-popover-empty';
                        const icon = document.createElement('i');
                        icon.className = currentIspItems.length === 0 ? 'far fa-folder-open' : 'fas fa-search';
                        icon.setAttribute('aria-hidden', 'true');
                        const msg = document.createElement('span');
                        msg.textContent = currentIspItems.length === 0
                            ? 'No audience lists are saved on this campaign yet.'
                            : 'No saved lists match that filter.';
                        empty.append(icon, msg);
                        ispBodyEl.append(empty);
                        return;
                    }

                    const wrap = document.createElement('div');
                    wrap.className = 'campaign-isp-popover-pills';
                    for (const item of filtered) {
                        const pill = document.createElement('span');
                        const segType = String(item.type || 'fresh').toLowerCase();
                        pill.className = 'campaign-isp-segment-pill';
                        pill.dataset.segmentType = segType;
                        pill.title = String(item.label || '');

                        const dot = document.createElement('span');
                        dot.className = 'campaign-isp-segment-dot';
                        dot.setAttribute('aria-hidden', 'true');

                        const label = document.createElement('span');
                        label.className = 'campaign-isp-segment-label';
                        label.textContent = String(item.label || '');

                        const tag = document.createElement('span');
                        tag.className = 'campaign-isp-segment-tag';
                        tag.textContent = segType === 'unsubscribe' ? 'UNSUB' : segType.toUpperCase();

                        pill.append(dot, label, tag);
                        wrap.append(pill);
                    }
                    ispBodyEl.append(wrap);
                };

                const positionIspPopover = () => {
                    if (ispPopover.hidden || !activeIspTrigger || window.innerWidth <= 560) {
                        return;
                    }
                    const triggerRect = activeIspTrigger.getBoundingClientRect();
                    const popRect = ispPopover.getBoundingClientRect();
                    const margin = 12;
                    const gap = 8;

                    let left = triggerRect.left;
                    if (left + popRect.width > window.innerWidth - margin) {
                        left = Math.max(margin, triggerRect.right - popRect.width);
                    }
                    left = Math.max(margin, Math.min(left, window.innerWidth - popRect.width - margin));

                    let top = triggerRect.bottom + gap;
                    if (top + popRect.height > window.innerHeight - margin) {
                        const aboveTop = triggerRect.top - popRect.height - gap;
                        top = aboveTop >= margin ? aboveTop : Math.max(margin, window.innerHeight - popRect.height - margin);
                    }

                    ispPopover.style.left = `${Math.round(left)}px`;
                    ispPopover.style.top = `${Math.round(top)}px`;
                };

                const closeIspPopover = ({ restoreFocus = false } = {}) => {
                    if (ispPopover.hidden) return;
                    const prevTrigger = activeIspTrigger;
                    ispPopover.hidden = true;
                    if (prevTrigger) {
                        prevTrigger.setAttribute('aria-expanded', 'false');
                    }
                    activeIspTrigger = null;
                    if (restoreFocus && prevTrigger) {
                        prevTrigger.focus();
                    }
                };

                document.querySelectorAll('[data-campaign-isp-popover]').forEach(trigger => {
                    trigger.addEventListener('click', event => {
                        event.preventDefault();
                        event.stopPropagation();

                        if (activeIspTrigger === trigger && !ispPopover.hidden) {
                            closeIspPopover();
                            return;
                        }

                        if (activeIspTrigger) {
                            activeIspTrigger.setAttribute('aria-expanded', 'false');
                        }
                        activeIspTrigger = trigger;
                        trigger.setAttribute('aria-expanded', 'true');

                        let items = [];
                        try {
                            const parsed = JSON.parse(trigger.dataset.audienceLists || '[]');
                            if (Array.isArray(parsed)) items = parsed;
                        } catch (_) {
                            items = [];
                        }
                        currentIspItems = items;

                        const iconEl = document.createElement('i');
                        iconEl.className = trigger.dataset.ispIcon || 'fas fa-envelope campaign-isp-brand-generic';
                        iconEl.setAttribute('aria-hidden', 'true');
                        ispBrandBox.replaceChildren(iconEl);

                        ispNameEl.textContent = trigger.dataset.ispName || 'ISP';
                        const country = (trigger.dataset.country || '').trim();
                        if (country !== '') {
                            ispCountryEl.textContent = country.toUpperCase();
                            ispCountryEl.hidden = false;
                        } else {
                            ispCountryEl.hidden = true;
                        }

                        ispTitleEl.textContent = `Lists On ${trigger.dataset.campaignRef || 'Campaign'}`;
                        const uniqueLists = new Set(items.map(item => String(item.list_name || item.label || ''))).size;
                        ispSummaryEl.textContent = items.length === 0
                            ? '0 selected segments'
                            : `${items.length} segment${items.length === 1 ? '' : 's'} · ${uniqueLists} list${uniqueLists === 1 ? '' : 's'}`;

                        ispCopyBtn.hidden = items.length === 0;
                        ispCopyBtn.classList.remove('is-copied');
                        ispSearchWrap.hidden = items.length < 6;
                        ispSearchInput.value = '';
                        renderIspPills('');

                        ispPopover.hidden = false;
                        ispPopover.style.left = '12px';
                        ispPopover.style.top = '12px';
                        positionIspPopover();
                    });
                });

                ispSearchInput.addEventListener('input', () => renderIspPills(ispSearchInput.value));

                ispCopyBtn.addEventListener('click', async () => {
                    if (currentIspItems.length === 0) return;
                    const text = currentIspItems.map(item => String(item.label || '')).filter(Boolean).join(', ');
                    try {
                        if (navigator.clipboard?.writeText) {
                            await navigator.clipboard.writeText(text);
                        }
                        ispCopyBtn.classList.add('is-copied');
                        const check = document.createElement('i');
                        check.className = 'fas fa-check';
                        check.setAttribute('aria-hidden', 'true');
                        ispCopyBtn.replaceChildren(check);
                        window.AlphaLinkToast?.show('Copied selected audience lists.', 'success');
                        window.setTimeout(() => {
                            const copy = document.createElement('i');
                            copy.className = 'far fa-copy';
                            copy.setAttribute('aria-hidden', 'true');
                            ispCopyBtn.replaceChildren(copy);
                            ispCopyBtn.classList.remove('is-copied');
                        }, 1400);
                    } catch (_) {
                        window.AlphaLinkToast?.show('Copy failed. Please select and copy manually.', 'warning');
                    }
                });

                ispCloseBtn.addEventListener('click', () => closeIspPopover({ restoreFocus: true }));

                document.addEventListener('click', event => {
                    if (ispPopover.hidden) return;
                    if (!ispPopover.contains(event.target) && (!activeIspTrigger || !activeIspTrigger.contains(event.target))) {
                        closeIspPopover();
                    }
                });

                document.addEventListener('keydown', event => {
                    if (event.key === 'Escape' && !ispPopover.hidden) {
                        event.preventDefault();
                        closeIspPopover({ restoreFocus: true });
                    }
                });

                window.addEventListener('resize', () => {
                    if (!ispPopover.hidden) positionIspPopover();
                });

                window.addEventListener('scroll', () => {
                    if (ispPopover.hidden || !activeIspTrigger) return;
                    const rect = activeIspTrigger.getBoundingClientRect();
                    if (rect.bottom < 0 || rect.top > window.innerHeight) {
                        closeIspPopover();
                    } else {
                        positionIspPopover();
                    }
                }, true);
            }

            const routesDialog = document.getElementById('campaign-routes-dialog');
            const routesSubtitle = document.getElementById('campaign-routes-dialog-subtitle');
            const routesDomainsEl = document.getElementById('campaign-routes-domains');
            const routesIpsBody = document.getElementById('campaign-routes-ips-body');
            if (routesDialog && routesDomainsEl && routesIpsBody) {
                const closeRoutesDialog = () => {
                    if (routesDialog.open) routesDialog.close();
                };
                document.querySelectorAll('[data-campaign-routes-close]').forEach((btn) => btn.addEventListener('click', closeRoutesDialog));
                routesDialog.addEventListener('click', (event) => {
                    if (event.target === routesDialog) closeRoutesDialog();
                });
                document.querySelectorAll('[data-campaign-routes-open]').forEach((trigger) => {
                    trigger.addEventListener('click', () => {
                        let data = { route_option: 'ip', domains: [], ips: [] };
                        try {
                            data = JSON.parse(trigger.dataset.campaignRoutes || '{}');
                        } catch {}
                        const name = trigger.dataset.campaignName || 'Campaign';
                        const mode = String(data.route_option || 'ip').toUpperCase();
                        if (routesSubtitle) routesSubtitle.textContent = `${name} · Mode: ${mode}`;

                        routesDomainsEl.innerHTML = '';
                        const domains = Array.isArray(data.domains) ? data.domains : [];
                        if (domains.length === 0) {
                            const empty = document.createElement('span');
                            empty.className = 'text-muted small';
                            empty.textContent = 'No domains assigned.';
                            routesDomainsEl.appendChild(empty);
                        } else {
                            domains.forEach((d) => {
                                const badge = document.createElement('span');
                                badge.className = 'badge badge-primary';
                                badge.textContent = String(d);
                                routesDomainsEl.appendChild(badge);
                            });
                        }

                        routesIpsBody.innerHTML = '';
                        const ips = Array.isArray(data.ips) ? data.ips : [];
                        if (ips.length === 0) {
                            const tr = document.createElement('tr');
                            const td = document.createElement('td');
                            td.colSpan = 4;
                            td.className = 'text-muted text-center small';
                            td.textContent = 'No IPs or routes selected.';
                            tr.appendChild(td);
                            routesIpsBody.appendChild(tr);
                        } else {
                            ips.forEach((row) => {
                                const tr = document.createElement('tr');
                                [row.server || '—', row.ip || row.label || '—', row.domain || '—', row.rdns || '—'].forEach((val) => {
                                    const td = document.createElement('td');
                                    td.className = 'small';
                                    td.textContent = String(val);
                                    tr.appendChild(td);
                                });
                                routesIpsBody.appendChild(tr);
                            });
                        }

                        routesDialog.showModal();
                    });
                });
            }

            const qeDialog = document.getElementById('campaign-quick-edit-dialog');
            const qeForm = document.getElementById('campaign-quick-edit-form');
            const qeFeedback = document.getElementById('campaign-quick-edit-feedback');
            const qeSubtitle = document.getElementById('campaign-quick-edit-subtitle');
            const qeIps = document.getElementById('campaign-qe-ips');
            const qeSubmit = document.getElementById('campaign-qe-submit');
            const qeFailoverToggle = document.getElementById('qe-auto-failover-toggle');
            const qeFailoverOptions = document.getElementById('qe-auto-failover-options');
            const qeFailoverHidden = document.getElementById('qe-failover-error-patterns');
            const qeFailoverTags = document.getElementById('qe-failover-tags-list');
            const qeFailoverInput = document.getElementById('qe-failover-error-input');
            const qeFailoverAdd = document.getElementById('qe-failover-error-add');
            const qeFailoverReset = document.getElementById('qe-failover-reset-defaults');
            const qeFailoverClear = document.getElementById('qe-failover-clear-all');
            const qeFailoverCount = document.getElementById('qe-failover-pattern-count');
            const qeFailoverPresets = Array.from(document.querySelectorAll('[data-qe-failover-preset]'));
            const QE_DEFAULT_PATTERNS = ['421', 'rate limit', 'too many connections', 'temporarily deferred', 'user complaints'];
            let qeFailoverPatterns = [];
            const parseQePatterns = (raw) => {
                const seen = new Set();
                const out = [];
                String(raw || '').split(/[\r\n,;]+/).forEach((part) => {
                    const t = part.trim();
                    if (t && !seen.has(t.toLowerCase())) {
                        seen.add(t.toLowerCase());
                        out.push(t);
                    }
                });
                return out;
            };
            const renderQeFailover = () => {
                if (!qeFailoverHidden || !qeFailoverTags) return;
                qeFailoverHidden.value = qeFailoverPatterns.join(', ');
                qeFailoverTags.innerHTML = '';
                if (qeFailoverCount) {
                    qeFailoverCount.textContent = `${qeFailoverPatterns.length} queue ${qeFailoverPatterns.length === 1 ? 'error' : 'errors'}`;
                }
                if (qeFailoverPatterns.length === 0) {
                    qeFailoverTags.innerHTML = '<span class="small text-muted">No queue errors configured yet.</span>';
                } else {
                    qeFailoverPatterns.forEach((p, idx) => {
                        const chip = document.createElement('span');
                        chip.className = 'badge badge-light border text-primary px-2 py-1 d-inline-flex align-items-center';
                        chip.style.gap = '6px';
                        const code = document.createElement('span');
                        code.textContent = p;
                        const rm = document.createElement('button');
                        rm.type = 'button';
                        rm.className = 'btn btn-link btn-sm p-0 text-danger';
                        rm.style.lineHeight = '1';
                        rm.innerHTML = '&times;';
                        rm.addEventListener('click', () => { qeFailoverPatterns.splice(idx, 1); renderQeFailover(); });
                        chip.append(code, rm);
                        qeFailoverTags.appendChild(chip);
                    });
                }
                const active = new Set(qeFailoverPatterns.map((x) => x.toLowerCase()));
                qeFailoverPresets.forEach((b) => {
                    const pr = String(b.dataset.qeFailoverPreset || '');
                    const on = active.has(pr.toLowerCase());
                    b.classList.toggle('btn-primary', on);
                    b.classList.toggle('btn-outline-secondary', !on);
                    b.textContent = `${on ? '✓' : '+'} ${pr}`;
                });
            };
            const addQePatterns = (raw) => {
                const incoming = parseQePatterns(raw);
                if (incoming.length === 0) return;
                const existing = new Set(qeFailoverPatterns.map((x) => x.toLowerCase()));
                incoming.forEach((x) => { if (!existing.has(x.toLowerCase())) { existing.add(x.toLowerCase()); qeFailoverPatterns.push(x); } });
                renderQeFailover();
            };
            const syncQeFailoverVisibility = () => {
                const on = Boolean(qeFailoverToggle?.checked);
                qeFailoverOptions?.classList.toggle('d-none', !on);
                qeFailoverCount?.classList.toggle('d-none', !on);
            };
            qeFailoverToggle?.addEventListener('change', syncQeFailoverVisibility);
            const commitQeInput = () => {
                if (qeFailoverInput && qeFailoverInput.value.trim() !== '') {
                    addQePatterns(qeFailoverInput.value);
                    qeFailoverInput.value = '';
                }
            };
            qeFailoverAdd?.addEventListener('click', () => { commitQeInput(); qeFailoverInput?.focus(); });
            qeFailoverInput?.addEventListener('blur', commitQeInput);
            qeFailoverInput?.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') { e.preventDefault(); commitQeInput(); }
            });
            qeFailoverInput?.addEventListener('paste', (e) => {
                const pasted = e.clipboardData?.getData('text') || '';
                if (/[\r\n,;]/.test(pasted)) { e.preventDefault(); addQePatterns(pasted); qeFailoverInput.value = ''; }
            });
            qeFailoverPresets.forEach((b) => b.addEventListener('click', () => {
                const pr = String(b.dataset.qeFailoverPreset || '').trim();
                const idx = qeFailoverPatterns.findIndex((x) => x.toLowerCase() === pr.toLowerCase());
                if (idx >= 0) { qeFailoverPatterns.splice(idx, 1); renderQeFailover(); } else { addQePatterns(pr); }
            }));
            qeFailoverReset?.addEventListener('click', () => { qeFailoverPatterns = [...QE_DEFAULT_PATTERNS]; renderQeFailover(); });
            qeFailoverClear?.addEventListener('click', () => { qeFailoverPatterns = []; renderQeFailover(); });
            let qeUpdateUrl = '';
            if (qeDialog && qeForm) {
                const closeQe = () => { if (qeDialog.open) qeDialog.close(); };
                document.querySelectorAll('[data-campaign-quick-edit-close]').forEach((b) => b.addEventListener('click', closeQe));
                qeDialog.addEventListener('click', (e) => { if (e.target === qeDialog) closeQe(); });
                const setQeFeedback = (msg, tone = 'info') => {
                    if (!qeFeedback) return;
                    qeFeedback.className = `alert alert-${tone} mb-2 py-2 px-3 small`;
                    qeFeedback.textContent = msg;
                    qeFeedback.classList.remove('d-none');
                };
                document.querySelectorAll('[data-campaign-quick-edit-open]').forEach((btn) => {
                    btn.addEventListener('click', async () => {
                        qeUpdateUrl = btn.dataset.quickEditUpdateUrl || '';
                        qeFeedback?.classList.add('d-none');
                        qeDialog.showModal();
                        try {
                            const res = await fetch(btn.dataset.quickEditUrl, {
                                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                                credentials: 'same-origin',
                            });
                            const data = await res.json();
                            if (!res.ok) throw new Error(data.message || 'Could not load campaign settings.');
                            if (qeSubtitle) qeSubtitle.textContent = `${data.name || 'Campaign'} — edits apply without interrupting active sends.`;
                            document.getElementById('campaign-qe-send-type').value = data.send_type || 'delay';
                            document.getElementById('campaign-qe-total-send').value = String(data.total_send ?? 1);
                            document.getElementById('campaign-qe-sleep-email').value = String(data.sleep_email ?? 0);
                            document.getElementById('campaign-qe-sleep-ip').value = String(data.sleep_ip ?? 0);
                            document.getElementById('campaign-qe-fraction-ip').value = String(data.fraction_ip ?? 1);
                            document.getElementById('campaign-qe-seed-every').value = String(data.seed_every ?? 0);
                            document.getElementById('campaign-qe-bounce-limit').value = String(data.bounce_limit ?? 0);
                            document.getElementById('campaign-qe-duplicate-data').value = String(data.duplicate_data ?? 1);
                            if (qeFailoverToggle) qeFailoverToggle.checked = Boolean(data.auto_failover_enabled);
                            document.getElementById('qe-failover-threshold').value = String(data.failover_threshold ?? 5);
                            document.getElementById('qe-failover-purge-spool').checked = Boolean(data.failover_purge_spool ?? true);
                            qeFailoverPatterns = parseQePatterns(data.failover_error_patterns || QE_DEFAULT_PATTERNS.join(', '));
                            renderQeFailover();
                            syncQeFailoverVisibility();
                            document.getElementById('campaign-qe-header').value = data.header || '';
                            document.getElementById('campaign-qe-body').value = data.body || '';
                            if (qeIps) {
                                qeIps.innerHTML = '';
                                const selected = new Set((data.ip_ids || []).map(String));
                                (data.available_ips || []).forEach((item) => {
                                    const opt = document.createElement('option');
                                    opt.value = String(item.id);
                                    opt.textContent = String(item.label);
                                    opt.selected = selected.has(String(item.id));
                                    qeIps.appendChild(opt);
                                });
                            }
                        } catch (err) {
                            setQeFeedback(err instanceof Error ? err.message : 'Failed to load campaign settings.', 'danger');
                        }
                    });
                });
                qeForm.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    commitQeInput();
                    if (!qeUpdateUrl) return;
                    if (qeSubmit) qeSubmit.disabled = true;
                    try {
                        const res = await fetch(qeUpdateUrl, {
                            method: 'POST',
                            body: new FormData(qeForm),
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok) {
                            const firstErr = Object.values(data.errors || {}).flat()[0];
                            throw new Error(firstErr || data.message || 'Could not save campaign settings.');
                        }
                        setQeFeedback(data.message || 'Campaign updated without interrupting the send.', 'success');
                        window.AlphaLinkToast?.show(data.message || 'Campaign updated without interrupting the send.', 'success');
                    } catch (err) {
                        setQeFeedback(err instanceof Error ? err.message : 'Failed to save campaign settings.', 'danger');
                    } finally {
                        if (qeSubmit) qeSubmit.disabled = false;
                    }
                });
            }

            updateSelection();
        })();
    </script>
@endpush
