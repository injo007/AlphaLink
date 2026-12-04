@extends('layouts.admin-shell')

@php
    $isDrop = $kind === 'drop';
    $isWarmup = $kind === 'warmup';
    $dropSendTypes = ['delay' => 'DELAY', 'delayp' => 'DELAYP (parallel)', 'hs' => 'HS', 'hsp' => 'HSP (parallel)', 'pickup' => 'PICKUP (parallel)'];
    $warmupSendTypes = ['delay' => 'DELAY', 'delayp' => 'DELAYP (parallel)', 'delayps' => 'DELAYPS (parallel)', 'hs' => 'HS', 'hsp' => 'HSP (parallel)', 'hsps' => 'HSPS (parallel by server)', 'pickup' => 'PICKUP (parallel)', 'pickups' => 'PICKUPS (parallel by server)'];
    $setup = (array) old('send_setup', $content['send_setup'] ?? []);
    $selectedSegments = array_map('strval', old('send_setup.audience_segments', $setup['audience_segments'] ?? []));
    $selectedEmailTypes = array_map('strval', old('send_setup.email_types', $setup['email_types'] ?? []));
    $selectedServers = array_map('strval', old($isWarmup ? 'server_ids' : 'send_setup.server_ids', $setup['server_ids'] ?? []));
    $selectedIps = array_map('strval', old($isWarmup ? 'ip_ids' : 'send_setup.ip_ids', $setup['ip_ids'] ?? []));
    $selectedEmailTestAddresses = old('email_test_addresses', $content['email_test_addresses'] ?? []);
    if (! is_array($selectedEmailTestAddresses)) {
        $selectedEmailTestAddresses = preg_split('/[\r\n,;]+/', (string) $selectedEmailTestAddresses, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
    $selectedEmailTestAddresses = array_map(fn ($address): string => trim((string) $address), $selectedEmailTestAddresses);
    $emailTestText = old('email_test_addresses_text', implode("\n", $content['email_test_addresses'] ?? []));
    $placeholderRows = collect($setup['placeholders'] ?? [])->map(fn (array $row): array => [
        'data_text' => implode("\n", $row['data'] ?? []),
        'rotate_every' => $row['rotate_every'] ?? 1,
    ])->all();
    $countryCatalog = function_exists('get_countries_iso2') ? get_countries_iso2() : [];
    $selectedOfferCountry = strtoupper((string) old('send_setup.offer_country', $setup['offer_country'] ?? 'ALL'));
    $selectedCountries = collect(old('countries', $content['countries'] ?? (filled($setup['country'] ?? null) && strtoupper((string) $setup['country']) !== 'ALL' ? [$setup['country']] : [])))
        ->map(fn ($country): string => strtoupper((string) $country))->unique()->values()->all();
    $availableCountryCodes = collect(array_keys($countryCatalog))
        ->merge(collect($sendOptions['offers'])->flatMap(fn (array $offer): array => (array) ($offer['geo_target'] ?? [])))
        ->merge(collect($sendOptions['segments'])->pluck('country'))
        ->merge($selectedCountries)
        ->push($selectedOfferCountry)
        ->filter(fn ($country): bool => filled($country) && strtoupper((string) $country) !== 'ALL')
        ->map(fn ($country): string => strtoupper((string) $country))->unique()->sort()->values();
    $selectedSponsor = old('send_setup.sponsor_id', $setup['sponsor_id'] ?? '');
    $selectedOffer = old('send_setup.offer_id', $setup['offer_id'] ?? '');
    $selectedIsp = old('send_setup.isp_id', $setup['isp_id'] ?? '');
    $selectedRoute = old($isWarmup ? 'route_option' : 'send_setup.route_option', $setup['route_option'] ?? 'ip');
    $selectedIpType = old($isWarmup ? 'ip_type' : 'send_setup.ip_type', $setup['ip_type'] ?? 'all');
    $pmtaPanelTargets = collect($sendOptions['servers'])
        ->mapWithKeys(fn (array $server): array => [(string) $server['id'] => $server['pmta_panel_display_url'] ?? $server['pmta_panel_url'] ?? null])
        ->filter(fn ($url): bool => filled($url))
        ->all();
    $selectedPanelTargets = collect($selectedServers)
        ->map(fn (string $serverId): ?string => $pmtaPanelTargets[$serverId] ?? null)
        ->filter(fn ($url): bool => filled($url))
        ->values();
    $body = old('html_body', $content['html_body'] ?? '');
    $header = old('header', $content['header'] ?? ($isDrop
        ? "MIME-version: 1.0\nContent-type: text/html\nTo: [to]\nfrom: [from] <info@[domain]>\nSubject: [subject]\nDate: [date]"
        : "MIME-version: 1.0\nContent-type: text/html\nTo: [to]\nfrom: [rnd] <info@[domain]>\nSubject: [ip]_[rnda_5]_[domain]\nDate: [date]"));
@endphp

@section('title', $isDrop ? ($draft ? 'Edit Drop' : 'New Drop') : ($draft ? 'Edit Warmup' : 'New Warmup'))

@section('content')
@if ($isWarmup)
<div class="campaign-create-page warmup-create-page">
    <div class="campaign-create-hero mb-3">
        <div class="campaign-create-hero-icon" aria-hidden="true">
            <i class="fas fa-fire"></i>
        </div>
        <div class="campaign-create-hero-copy">
            <span class="campaign-register-eyebrow">WARMUP OPERATIONS // SEED INFRASTRUCTURE</span>
            <h1>{{ $draft ? 'Edit Warmup' : 'New Warmup' }}</h1>
            <p>Configure reputation ramp-up, seed lists, PMTA routing, and pacing schedules.</p>
        </div>
    </div>
    <nav class="campaign-stage-track mb-4" aria-label="Warmup stages">
        <ol>
            <li class="is-complete" data-step="1"><span><span class="step-badge">1</span><strong>Targeting</strong></span><small>Seeds &amp; audiences</small></li>
            <li class="is-current" data-step="2"><span><span class="step-badge">2</span><strong>Configuration</strong></span><small>Headers &amp; message</small></li>
            <li data-step="3"><span><span class="step-badge">3</span><strong>Sending</strong></span><small>Servers &amp; pacing</small></li>
            <li data-step="4"><span><span class="step-badge">4</span><strong>Review</strong></span><small>Summary &amp; launch</small></li>
        </ol>
    </nav>
    <div class="campaign-create-layout">
        <main class="campaign-create-main">
@endif
<div class="quick-nav" aria-label="{{ $isDrop ? 'Drop actions' : 'Warmup actions' }}">
    <button class="quick-nav-trigger" type="button" aria-label="Open page actions" aria-expanded="false" aria-controls="mailer-page-actions"><i class="fas {{ $isDrop ? 'fa-bolt' : 'fa-fire' }}"></i><span></span></button>
    <ul id="mailer-page-actions" role="menu" aria-hidden="true">
        <li class="quick-nav-heading"><span>{{ $isDrop ? 'DROP ACTIONS' : 'WARMUP ACTIONS' }}</span><i class="fas {{ $isDrop ? 'fa-paper-plane' : 'fa-fire' }}"></i></li>
        @if ($draft)
            <li><a href="#" data-save-draft><span>SAVE {{ $isDrop ? 'DROP' : 'WARMUP' }}</span><i class="fas fa-save"></i></a></li>
        @endif
        @if ($isDrop)
            <li><a href="{{ route('console.drops.drafts.create', $workspace->id) }}"><span>NEW DROP DRAFT</span><i class="fas fa-plus"></i></a></li>
        @else
            <li><a href="{{ route('console.warmups.create', $workspace->id) }}"><span>CREATE WARMUP</span><i class="fas fa-plus"></i></a></li>
        @endif
        @if ($isWarmup)
            <li><a href="#" data-send-action title="Create a new Warmup from these settings and start it"><span>CREATE &amp; SEND WARMUP</span><i class="fas fa-paper-plane"></i></a></li>
        @elseif ($draft)
            <li><a href="#" data-send-action title="Queue this saved Drop using the saved recipient selection"><span>SEND DROP</span><i class="fas fa-paper-plane"></i></a></li>
        @else
            <li><a href="#" class="text-muted" aria-disabled="true" title="Save this draft before sending"><span>SEND DROP — SAVE DRAFT FIRST</span><i class="fas fa-paper-plane"></i></a></li>
        @endif
        @if ($isWarmup)
            <li><a href="#" data-test-action title="Test the current Warmup form values and Email Test recipients"><span>TEST CURRENT WARMUP</span><i class="fas fa-vial"></i></a></li>
        @elseif ($draft)
            <li><a href="#" data-test-action title="Test the latest saved message and route using the current Email Test addresses"><span>TEST</span><i class="fas fa-vial"></i></a></li>
        @else
            <li><a href="#" class="text-muted" aria-disabled="true" title="Save this draft before testing"><span>TEST — SAVE DRAFT FIRST</span><i class="fas fa-vial"></i></a></li>
        @endif
        @if ($isDrop)
            <li><a href="#" class="text-muted" aria-disabled="true" title="No verified Drop scheduling workflow is connected"><span>SCHEDULE — UNAVAILABLE</span><i class="fas fa-calendar-alt"></i></a></li>
        @endif
        <li><a href="{{ route('clean.console.pmta-admin.index', ['server_ids' => $selectedServers]) }}" data-pmta-admin-link target="_blank" rel="noopener noreferrer"><span>PMTA ADMIN</span><i class="fas fa-grip-horizontal"></i></a></li>
        <li><a href="{{ $selectedPanelTargets->first() ?? '#' }}" data-pmta-panel-link data-pmta-panel-targets='@json($pmtaPanelTargets)' data-selected-panel-urls='@json($selectedPanelTargets)' target="_blank" rel="noopener noreferrer"><span>PMTA PANEL</span><i class="fas fa-server"></i></a></li>
        <li><a href="#" id="clear-mailer-params"><span>CLEAR PARAMS</span><i class="fas fa-trash"></i></a></li>
        <li><a href="{{ $indexUrl }}"><span>BACK TO {{ $isDrop ? 'DROP DRAFTS' : 'MY WARMUPS' }}</span><i class="fas fa-arrow-left"></i></a></li>
    </ul>
    <span class="quick-nav-bg"></span>
</div>
<div class="quick-nav-overlay"></div>
<ul id="mailer-draft-context-menu" class="mailer-draft-context-menu" role="menu" aria-label="{{ $isDrop ? 'Drop' : 'Warmup' }} page actions" hidden></ul>
@if ($isWarmup || $draft)
    <form id="mailer-draft-test-action" method="post" action="{{ $isWarmup ? route('console.campaigns.manual-test', $workspace->getKey()) : route('console.campaigns.auto-test', [$workspace->getKey(), $draft->getKey()]) }}" hidden>
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
        @if ($isWarmup && $draft)
            <input type="hidden" name="test_campaign_id" value="{{ $draft->getKey() }}">
            <input type="hidden" name="expected_revision_id" value="{{ $draft->latestRevision?->getKey() }}">
        @endif
        @if ($isDrop)
            <input type="hidden" name="send_type" value="{{ $setup['send_type'] ?? $content['send_type'] ?? 'delay' }}">
        @endif
        <input type="hidden" name="email_test_addresses_text" value="{{ $emailTestText }}">
    </form>
@endif
@if ($draft)
    <form id="mailer-draft-send-action" method="post" action="{{ $sendUrl }}" hidden>
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
    </form>
@endif

<section class="block block-rounded {{ $isWarmup ? 'warmup-composer-page' : '' }}" id="mailer-composer" data-options-url="{{ $optionsUrl }}" data-seed-load-url="{{ $seedEmailsUrl }}" data-kind="{{ $kind }}">
    <div class="block-header {{ $isWarmup ? 'warmup-composer-header' : '' }}">
        @if ($isWarmup)
            <div class="warmup-composer-heading">
                <span class="warmup-composer-heading-icon" aria-hidden="true"><i class="fas fa-fire"></i></span>
                <div>
                    <span class="warmup-composer-eyebrow">{{ $draft ? 'EDIT WARMUP' : 'NEW WARMUP' }}</span>
                    <h1>{{ $draft ? 'Edit Warmup' : 'New Warmup' }}</h1>
                    <p>Configure your message, seed audience, and send pacing.</p>
                </div>
            </div>
        @else
            <h3 class="block-title">DROP : {{ $draft?->getKey() ?? 'NEW' }} - TYPE: {{ strtoupper($setup['send_type'] ?? 'DRAFT') }} - PROCESSED: NO</h3>
        @endif
        <div class="block-options d-flex align-items-center" style="gap:.5rem">
            <a class="btn btn-sm {{ $isWarmup ? 'warmup-composer-back' : 'btn-alt-secondary' }}" href="{{ $indexUrl }}" aria-label="{{ $isDrop ? 'Back to Drop Drafts' : 'Back to My Warmups' }}">
                <i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>{{ $isDrop ? 'DROP DRAFTS' : 'MY WARMUPS' }}
            </a>
            <span class="badge badge-secondary {{ $isWarmup ? 'warmup-composer-draft-badge' : '' }}">DRAFT</span>
            <button type="button" class="btn-block-option {{ $isWarmup ? 'warmup-composer-fullscreen' : '' }}" data-toggle="block-option" data-action="fullscreen_toggle" aria-label="Toggle fullscreen"><i class="si si-size-fullscreen" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="block-content block-content-full">
        <p class="small text-muted mb-3 {{ $isWarmup ? 'warmup-composer-note' : '' }}" role="note">
            @if ($isWarmup)
                AlphaLink draft · Save keeps your latest changes and returns to My Warmups. Test uses the open Warmup form without saving first.
            @else
                AlphaLink draft · Save to keep composer changes. Test uses the latest saved message and route with the current Email Test addresses.
            @endif
        </p>
        @if (session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
        @if ($errors->any())
            <div class="alert alert-danger" role="alert"><strong>Review these fields:</strong><ul class="mb-0 mt-2">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        @if ($isWarmup)
            <nav class="warmup-composer-section-nav" aria-label="Jump to warmup section">
                <a href="#warmup-test-setup"><span class="warmup-composer-step-number">01</span><span class="warmup-composer-step-copy"><strong>Test setup</strong><small>Return path and recipients</small></span><i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                <a href="#warmup-message-content"><span class="warmup-composer-step-number">02</span><span class="warmup-composer-step-copy"><strong>Message content</strong><small>Headers, body, placeholders</small></span><i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                <a href="#warmup-sending-pacing"><span class="warmup-composer-step-number">03</span><span class="warmup-composer-step-copy"><strong>Sending &amp; pacing</strong><small>Servers, seeds, rate limits</small></span><i class="fas fa-arrow-right" aria-hidden="true"></i></a>
            </nav>
        @endif

        <form id="mailer-draft-form" method="post" action="{{ $draft ? $updateUrl : $storeUrl }}">
            @csrf
            @if ($draft)
                @method('put')
                <input type="hidden" name="source_revision_id" value="{{ $draft->latestRevision?->id }}">
            @endif
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            @if ($isWarmup)
                <input type="hidden" id="warmup-submission-intent" name="submission_intent" value="save">
                <input type="hidden" id="warmup-send-idempotency-key" name="send_idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            @endif
            @include('console.mailer-drafts.partials.tags')
            @if ($isDrop)
                <input type="hidden" id="mailer-draft-name" name="name" value="{{ old('name', $draft?->name ?? 'New Drop') }}">
                <div class="form-row">
                    <div class="form-group col-sm-12 col-md-4"><label for="drop-sponsor">Sponsors:</label><select id="drop-sponsor" name="send_setup[sponsor_id]" class="form-control selectpicker" data-live-search="true"><option value="">Select Sponsor</option>@foreach ($sendOptions['sponsors'] as $sponsor)<option value="{{ $sponsor['id'] }}" @selected((string) $selectedSponsor === (string) $sponsor['id'])>{{ $sponsor['name'] }}</option>@endforeach</select></div>
                    <div class="form-group col-sm-12 col-md-2"><label for="drop-offer-country">Offers Country:</label><select id="drop-offer-country" name="send_setup[offer_country]" class="form-control selectpicker"><option value="ALL" @selected($selectedOfferCountry === 'ALL')>ALL</option>@foreach ($availableCountryCodes as $code)<option value="{{ $code }}" @selected($selectedOfferCountry === $code)>{{ $code }}{{ isset($countryCatalog[$code]) ? ' — '.$countryCatalog[$code] : '' }}</option>@endforeach</select></div>
                    <div class="form-group col-sm-12 col-md-6"><label for="drop-offer">Offers:</label><select id="drop-offer" name="send_setup[offer_id]" class="form-control selectpicker"><option value="">Select Offer</option>@foreach ($sendOptions['offers'] as $offer)<option value="{{ $offer['id'] }}" @selected((string) $selectedOffer === (string) $offer['id'])>({{ $offer['offer_id'] }}) {{ $offer['name'] }} — {{ $offer['vertical'] }}</option>@endforeach</select></div>
                </div>
            @else
                <input type="hidden" id="mailer-draft-name" name="name" value="{{ old('name', $draft?->name ?? 'New Warmup') }}">
            @endif

            @if ($isWarmup)
                <section id="warmup-test-setup" class="warmup-composer-panel warmup-composer-test-panel" aria-labelledby="warmup-test-title">
                    <header class="warmup-composer-panel-heading"><span class="warmup-composer-panel-icon" aria-hidden="true"><i class="fas fa-vial"></i></span><span><strong id="warmup-test-title">Test setup</strong><small>Choose a return path and saved test recipients.</small></span></header>
            @endif
            <div class="form-row {{ $isWarmup ? 'warmup-message-fields' : '' }}">
                <div class="form-group col-sm-12 col-md-4"><label for="return_path">Return Path:</label><input id="return_path" name="return_path" type="text" class="form-control" maxlength="320" placeholder="Return Path" value="{{ old('return_path', $content['return_path'] ?? '[rnd]@[domain]') }}"></div>
                <div class="form-group col-sm-12 col-md-4"><label for="saved-emails">Saved Emails:</label><div class="input-group"><select id="saved-emails" class="form-control selectpicker" multiple data-actions-box="true" data-live-search="true" data-selected-text-format="count > 1" data-size="5" title="Select Emails">@foreach ($savedEmails as $savedEmail)<option value="{{ $savedEmail->email }}" @selected(in_array($savedEmail->email, $selectedEmailTestAddresses, true))>{{ $savedEmail->email }}</option>@endforeach</select><div class="input-group-append"><button type="button" id="add-saved-email" class="btn btn-alt-primary" title="Add a saved or new email test address" aria-label="Add Email Test"><i class="fas fa-plus" aria-hidden="true"></i></button></div></div></div>
                <div class="form-group col-sm-12 col-md-4"><label for="email-test-addresses">{{ $isDrop ? 'Emails Test' : 'Email Test' }}:</label><textarea id="email-test-addresses" name="email_test_addresses_text" rows="1" class="form-control" placeholder="Email Test">{{ $emailTestText }}</textarea></div>
            </div>
            @if ($isWarmup)
                </section>
                <section id="warmup-message-content" class="warmup-composer-panel warmup-composer-content-panel" aria-labelledby="warmup-content-title">
                    <header class="warmup-composer-panel-heading"><span class="warmup-composer-panel-icon" aria-hidden="true"><i class="fas fa-envelope-open-text"></i></span><span><strong id="warmup-content-title">Message content</strong><small>Set sender details, headers, body, and placeholders.</small></span></header>
            @endif

            @unless ($isWarmup)<hr>@endunless
            @if ($isDrop)
                <div class="form-row">
                    @include('console.campaigns.partials.header-library', ['workspace' => $workspace, 'textareaId' => 'mailer-header', 'idPrefix' => 'mailer'])
                    <div class="col-md-6"><div class="form-row"><div class="form-group col-sm-12 col-md-6"><label for="mailer-domain">Domains:</label><select id="mailer-domain" name="send_setup[domain]" class="form-control selectpicker" data-allow-clear="true"><option value="">Select Domain</option>@foreach ($sendOptions['campaign_domains'] as $domainOption)<option value="{{ $domainOption['value'] }}" @selected((string) old('send_setup.domain', $setup['domain'] ?? '') === (string) $domainOption['value'])>{{ $domainOption['name'] }}{{ $domainOption['id'] ?? '' }} - {{ $domainOption['dns'] }}</option>@endforeach</select></div><div class="form-group col-sm-12 col-md-6"><label for="mailer-negative">Negative token file:</label><select id="mailer-negative" name="send_setup[negative_id]" class="form-control selectpicker" data-allow-clear="true"><option value="">Select token file</option>@foreach ($sendOptions['negatives'] as $negative)<option value="{{ $negative['id'] }}" @selected((string) ($setup['negative_id'] ?? '') === (string) $negative['id'])>{{ $negative['name'] }}</option>@endforeach</select></div></div></div>
                </div>
            @else
                <div class="form-row">
                    <div class="col-sm-12 col-md-6">
                        @include('console.campaigns.partials.header-library', ['workspace' => $workspace, 'textareaId' => 'mailer-header', 'idPrefix' => 'mailer', 'containerClass' => 'form-group col-md-12'])
                        <label for="mailer-header-editor">Header:
                            <button type="button" class="btn btn-link btn-sm p-0" id="mailer-header-shuffle" title="Shuffle header lines" aria-label="Shuffle header lines"><i class="fas fa-random"></i></button>
                            <button type="button" class="btn btn-link btn-sm p-0 disabled" title="Header encoding is not available on draft pages" aria-label="Header encoding unavailable" aria-disabled="true" tabindex="-1"><i class="fas fa-pencil-ruler"></i></button>
                        </label>
                        <div id="mailer-header-editor" class="mailer-ace-editor" role="textbox" aria-multiline="true" aria-label="Header editor" tabindex="0"></div><textarea id="mailer-header" name="header" class="form-control resize-none" rows="10" spellcheck="false">{{ $header }}</textarea>
                    </div>
                    <div class="col-sm-12 col-md-6">
                <div class="form-row"><div class="form-group col-sm-12 col-md-6"><label for="mailer-domain">Domain:</label><select id="mailer-domain" name="domain" class="form-control selectpicker" data-allow-clear="true"><option value="">Select Domain</option>@foreach ($sendOptions['campaign_domains'] as $domainOption)<option value="{{ $domainOption['value'] }}" @selected((string) old('domain', $content['domain'] ?? '') === (string) $domainOption['value'])>{{ $domainOption['name'] }}{{ $domainOption['id'] ?? '' }} - {{ $domainOption['dns'] }}</option>@endforeach</select></div><div class="form-group col-sm-12 col-md-6"><label for="mailer-negative">Negative token file:</label><select id="mailer-negative" name="negative_id" class="form-control selectpicker" data-allow-clear="true"><option value="">Select token file</option>@foreach ($sendOptions['negatives'] as $negative)<option value="{{ $negative['id'] }}" @selected((string) ($content['send_setup']['negative_id'] ?? '') === (string) $negative['id'])>{{ $negative['name'] }}</option>@endforeach</select></div></div>
                        <div class="form-group"><label for="mailer-body">Body:
                            <button type="button" id="mailer-body-preview-open" class="btn btn-link btn-sm p-0" title="Preview HTML" aria-controls="mailer-body-preview"><i class="fas fa-eye"></i></button>
                        </label><div id="mailer-body-editor" class="mailer-ace-editor" role="textbox" aria-multiline="true" aria-label="HTML body editor" tabindex="0"></div><textarea id="mailer-body" name="html_body" class="form-control resize-none" rows="10" spellcheck="false">{{ $body }}</textarea></div>
                    </div>
                </div>
            @endif

            @if ($isDrop)
                <div class="form-row">
                    <div class="form-group col-md-4"><label for="drop-from">From:</label><select class="form-control selectpicker" id="drop-from" name="send_setup[from_asset_ids][]" multiple data-live-search="true" data-actions-box="true" data-size="5">@foreach (collect($sendOptions['offers'])->firstWhere('id', (int) $selectedOffer)['assets'] ?? [] as $asset)@if ($asset['type'] === 'from')<option value="{{ $asset['id'] }}" @selected(in_array((string) $asset['id'], array_map('strval', $setup['from_asset_ids'] ?? []), true))>{{ $asset['value'] }}</option>@endif @endforeach</select><input type="hidden" name="from" value="{{ old('from', $content['from'] ?? '') }}"></div>
                    <div class="form-group col-md-4"><label for="drop-subject-values">Subjects:</label><select class="form-control selectpicker" id="drop-subject-values" name="send_setup[subject_asset_ids][]" multiple data-live-search="true" data-actions-box="true" data-size="5">@foreach (collect($sendOptions['offers'])->firstWhere('id', (int) $selectedOffer)['assets'] ?? [] as $asset)@if ($asset['type'] === 'subject')<option value="{{ $asset['id'] }}" @selected(in_array((string) $asset['id'], array_map('strval', $setup['subject_asset_ids'] ?? []), true))>{{ $asset['value'] }}</option>@endif @endforeach</select><input type="hidden" name="subject" value="{{ old('subject', $content['subject'] ?? 'Drop') }}"></div>
                    <div class="form-group col-md-4"><label for="drop-creative">Creatives:</label><select class="form-control selectpicker" id="drop-creative" name="send_setup[creative_asset_id]"><option value="">Select Creative</option>@foreach (collect($sendOptions['offers'])->firstWhere('id', (int) $selectedOffer)['assets'] ?? [] as $asset)@if ($asset['type'] === 'creative')<option value="{{ $asset['id'] }}" @selected((string) ($setup['creative_asset_id'] ?? '') === (string) $asset['id'])>{{ $asset['value'] }}</option>@endif @endforeach</select></div>
                </div>
            @endif

            @if ($isDrop)
            <div class="form-row">
                <div class="form-group col-md-6">
                    <label for="mailer-header-editor">Header:
                        <button type="button" class="btn btn-link btn-sm p-0" id="mailer-header-shuffle" title="Shuffle header lines" aria-label="Shuffle header lines"><i class="fas fa-random"></i></button>
                        <button type="button" class="btn btn-link btn-sm p-0 disabled" id="mailer-header-encode" title="Header encoding is not available on this draft page" aria-label="Header encoding unavailable" aria-disabled="true" tabindex="-1"><i class="fas fa-pencil-ruler"></i></button>
                    </label>
                    <div id="mailer-header-editor" class="mailer-ace-editor" role="textbox" aria-multiline="true" aria-label="Header editor" tabindex="0"></div><textarea id="mailer-header" name="header" class="form-control resize-none" rows="20" spellcheck="false">{{ $header }}</textarea>
                </div>
                <div class="form-group col-md-6">
                    <label for="mailer-body-editor">Body:
                        <button type="button" id="mailer-body-preview-open" class="btn btn-link btn-sm p-0" title="Preview HTML" aria-controls="mailer-body-preview"><i class="fas fa-eye"></i></button>
                    </label>
                    <div class="d-flex align-items-center mb-2"><div class="custom-control custom-switch"><input class="custom-control-input" type="checkbox" id="mailer-map-body" name="map_body" value="1" @checked(old('map_body', $content['map_body'] ?? false))><label class="custom-control-label" for="mailer-map-body">MAP BODY</label></div><button type="button" id="mailer-insert-open-pixel" class="btn btn-link btn-sm p-0 ml-2" title="Insert open tracking pixel" aria-label="Insert open tracking pixel"><i class="fas fa-bullseye"></i></button></div>
                    <div id="mailer-body-editor" class="mailer-ace-editor" role="textbox" aria-multiline="true" aria-label="HTML body editor" tabindex="0"></div><textarea id="mailer-body" name="html_body" class="form-control resize-none" rows="20" spellcheck="false">{{ $body }}</textarea>
                    <small class="form-text text-muted">HTML is saved without rewriting domain tags or external URLs. MAP BODY is stored as a draft preference.</small>
                </div>
            </div>
            @endif
            <dialog id="mailer-body-preview" class="mailer-preview-dialog" aria-labelledby="mailer-preview-title"><div class="mailer-preview-header"><h4 id="mailer-preview-title" class="h5 mb-0">HTML Preview</h4><button type="button" class="btn btn-sm btn-alt-secondary" id="mailer-body-preview-close" aria-label="Close preview"><i class="fas fa-times"></i></button></div><iframe id="mailer-body-preview-frame" title="HTML body preview" sandbox=""></iframe></dialog>

            <div class="form-row">
                @include('console.campaigns.partials.placeholder-editor', [
                    'idPrefix' => 'mailer',
                    'namePrefix' => $isDrop ? 'send_setup[placeholder_inputs]' : 'placeholder_inputs',
                    'combinationName' => $isDrop ? 'send_setup[placeholder_combination]' : 'placeholder_combination',
                    'allCombinationName' => $isDrop ? 'send_setup[placeholder_all_combination]' : 'placeholder_all_combination',
                    'rows' => old($isDrop ? 'send_setup.placeholder_inputs' : 'placeholder_inputs', $placeholderRows),
                    'combination' => old($isDrop ? 'send_setup.placeholder_combination' : 'placeholder_combination', $setup['placeholder_combination'] ?? false),
                    'allCombination' => old($isDrop ? 'send_setup.placeholder_all_combination' : 'placeholder_all_combination', $setup['placeholder_all_combination'] ?? false),
                ])
            </div>
            @if ($isWarmup)
                </section>
                <section id="warmup-sending-pacing" class="warmup-composer-panel warmup-composer-delivery-panel" aria-labelledby="warmup-delivery-title">
                    <header class="warmup-composer-panel-heading"><span class="warmup-composer-panel-icon" aria-hidden="true"><i class="fas fa-route"></i></span><span><strong id="warmup-delivery-title">Sending &amp; pacing</strong><small>Choose the route, seed source, delivery mode, and rate limits.</small></span></header>
            @endif

            @if ($isDrop)
                <div class="form-row align-items-start">
                    <div class="col-sm-12 col-md-7">
                        <div class="form-row"><div class="form-group col-sm-3"><label for="send-route">Option:</label><select id="send-route" name="send_setup[route_option]" class="form-control selectpicker" data-size="4" data-hide-disabled="false"><option value="ip" @selected($selectedRoute === 'ip')>IP</option><option value="vmta" @selected($selectedRoute === 'vmta')>VMTA</option><option value="smtp" @selected($selectedRoute === 'smtp')>SMTP</option><option value="np" @selected($selectedRoute === 'np')>NP (No-PMTA)</option><option value="cloud_shell" disabled>CS (verification pending)</option></select><small class="form-text text-muted">CS sending is disabled until Cloud Shell use and live delivery are verified; it cannot be used for Drop sends. <a href="{{ route('console.global-tests.index', $workspace->id) }}">Open Global Tests</a>.</small></div><div class="form-group col-sm-2"><label for="send-ip-type">Type IP:</label><select id="send-ip-type" name="send_setup[ip_type]" class="form-control selectpicker"><option value="all" @selected($selectedIpType === 'all')>ALL</option><option value="ipv4" @selected($selectedIpType === 'ipv4')>IPV4</option><option value="ipv6" @selected($selectedIpType === 'ipv6')>IPV6</option></select></div><div class="form-group col-sm-7"><label for="send-servers">Servers: <button type="button" id="reload-send-options" class="btn btn-link btn-sm p-0" title="Reload servers" aria-label="Reload servers"><i class="fas fa-sync"></i></button></label><select id="send-servers" name="send_setup[server_ids][]" class="form-control selectpicker" multiple data-live-search="true" data-actions-box="true" data-selected-text-format="count > 5" data-size="6">@foreach ($sendOptions['servers'] as $server)<option value="{{ $server['id'] }}" @selected(in_array((string) $server['id'], $selectedServers, true))>{{ $server['name'] }}{{ $server['id'] }} | {{ $server['ip'] }}</option>@endforeach</select></div></div>
                        @include('console.mailer-drafts.partials.send-ips', ['inputName' => 'send_setup[ip_ids][]'])
                    </div>
                    <div class="col-sm-12 col-md-5">
                        <div class="form-row"><div class="form-group col-sm-12 col-md-4"><label for="drop-isp">ISPs:</label><select id="drop-isp" name="send_setup[isp_id]" class="form-control selectpicker" data-live-search="true" data-allow-clear="true"><option value="">Select ISP</option>@foreach ($sendOptions['isps'] as $isp)<option value="{{ $isp['id'] }}" @selected((string) $selectedIsp === (string) $isp['id'])>{{ $isp['name'] }}</option>@endforeach</select></div><div class="form-group col-sm-12 col-md-4"><label for="drop-country">Countries:</label><select id="drop-country" name="countries[]" class="form-control selectpicker" multiple data-live-search="true" data-actions-box="true" data-selected-text-format="count > 5" data-size="6" title="Select Countries">@foreach ($availableCountryCodes as $code)<option value="{{ $code }}" @selected(in_array($code, $selectedCountries, true))>{{ $code }}</option>@endforeach</select></div><div class="form-group col-sm-12 col-md-4"><label for="drop-filter">Filters:</label><select id="drop-filter" name="send_setup[email_types][]" class="form-control selectpicker" multiple data-live-search="true" data-actions-box="true" data-selected-text-format="count > 3" data-size="6" title="Select Filters">@foreach (\App\Models\ContactListMembership::CAMPAIGN_TYPES as $emailType)<option value="{{ $emailType }}" @selected(in_array($emailType, $selectedEmailTypes, true))>{{ strtoupper($emailType) }}</option>@endforeach</select></div></div>
                        <div class="form-group"><div id="drop-list-box" class="block block-bordered" style="height:400px"><div class="block-header"><span>Lists: <span id="drop-list-selection-count" class="text-primary">{{ count($selectedSegments) }} List(s) Selected</span></span><span><button type="button" class="btn btn-link btn-sm p-0" id="refresh-drop-lists" title="Refresh lists" aria-label="Refresh lists"><i class="fas fa-sync-alt"></i></button><button type="button" class="btn btn-link btn-sm p-0 ml-1" id="select-drop-lists" title="Select all lists" aria-label="Select all lists"><i class="fas fa-check"></i></button><button type="button" class="btn btn-link btn-sm p-0 ml-1" id="clear-drop-lists" title="Deselect all lists" aria-label="Deselect all lists"><i class="fas fa-times"></i></button></span></div><div class="block-content pt-2" style="height:350px;overflow:auto"><div id="drop-segments" class="custom-control custom-checkbox">@foreach ($sendOptions['segments'] as $segment)<div class="custom-control custom-checkbox mb-1"><input id="drop-segment-{{ \Illuminate\Support\Str::slug($segment['id']) }}" class="custom-control-input drop-segment-option" type="checkbox" name="send_setup[audience_segments][]" value="{{ $segment['id'] }}" data-country="{{ strtoupper($segment['country']) }}" data-recipient-count="{{ $segment['recipient_count'] }}" @checked(in_array((string) $segment['id'], $selectedSegments, true))><label class="custom-control-label" for="drop-segment-{{ \Illuminate\Support\Str::slug($segment['id']) }}">{{ $segment['name'] }} — {{ strtoupper($segment['email_type']) }} — {{ $segment['country'] }} · {{ number_format($segment['recipient_count']) }}</label></div>@endforeach</div></div></div></div>
                        <div class="form-row"><div class="form-group col-sm-12 col-md-8"><label for="drop-send-type">Send Mode:</label><select id="drop-send-type" name="send_setup[send_type]" class="form-control">@foreach ($dropSendTypes as $type => $label)<option value="{{ $type }}" @selected(($setup['send_type'] ?? 'delay') === $type)>{{ $label }}</option>@endforeach</select></div><div class="form-group col-sm-12 col-md-4"><label for="drop-duplicate-data">Duplicate Data:</label><input id="drop-duplicate-data" name="send_setup[duplicate_data]" type="number" min="1" max="1000" class="form-control" value="{{ old('send_setup.duplicate_data', $setup['duplicate_data'] ?? 1) }}"></div></div>
                        <div class="form-row">
                            @foreach ([['start_from', 'Start', 0], ['total_send', 'Count', 0], ['test_after', 'Test After', 1000], ['batch', 'Batch', 1000], ['delay', 'Delay (MS)', 1000], ['bounce_limit', 'Bounce Limit', 1000]] as [$field, $label, $default])<div class="form-group col-sm-12 col-md-4"><label for="drop-{{ $field }}">{{ $label }}:</label><input id="drop-{{ $field }}" name="send_setup[{{ $field }}]" type="number" min="{{ $field === 'batch' ? 1 : 0 }}" max="{{ $field === 'batch' ? 1000 : 2147483647 }}" class="form-control" value="{{ old('send_setup.'.$field, $setup[$field] ?? $default) }}"></div>@endforeach
                        </div>
                    </div>
                </div>
            @else
                <div class="warmup-delivery-routing-box mb-4">
                    <div class="form-row align-items-end mb-3">
                        <div class="form-group col-sm-12 col-md-3 mb-0">
                            <label class="command-form-label font-weight-bold" for="send-route"><i class="fas fa-random mr-1 text-purple"></i> Option:</label>
                            <select id="send-route" name="route_option" class="form-control selectpicker" data-size="5" data-hide-disabled="false">
                                <option value="ip" @selected($selectedRoute === 'ip')>IP</option>
                                <option value="vmta" @selected($selectedRoute === 'vmta')>VMTA</option>
                                <option value="smtp" @selected($selectedRoute === 'smtp')>SMTP</option>
                                <option value="np" @selected($selectedRoute === 'np')>NP (No-PMTA)</option>
                                <option value="domain" @selected($selectedRoute === 'domain')>DOMAIN</option>
                                <option value="cloud_shell" disabled>CS (verification pending)</option>
                            </select>
                            <small class="form-text text-muted">CS sending is disabled until Cloud Shell use and live delivery are verified; it cannot be used for Warmup sends. <a href="{{ route('console.global-tests.index', $workspace->id) }}">Open Global Tests</a>.</small>
                        </div>
                        <div class="form-group col-sm-12 col-md-2 mb-0">
                            <label class="command-form-label font-weight-bold" for="send-ip-type"><i class="fas fa-network-wired mr-1 text-purple"></i> Type IP:</label>
                            <select id="send-ip-type" name="ip_type" class="form-control selectpicker">
                                <option value="all" @selected($selectedIpType === 'all')>ALL</option>
                                <option value="ipv4" @selected($selectedIpType === 'ipv4')>IPV4</option>
                                <option value="ipv6" @selected($selectedIpType === 'ipv6')>IPV6</option>
                            </select>
                        </div>
                        <div class="form-group col-sm-12 col-md-7 mb-0">
                            <label class="command-form-label font-weight-bold" for="send-servers">
                                <i class="fas fa-server mr-1 text-purple"></i> Servers:
                                <button type="button" id="reload-send-options" class="btn btn-link btn-sm p-0 ml-1 text-purple" title="Reload servers" aria-label="Reload servers"><i class="fas fa-sync-alt"></i></button>
                            </label>
                            <select id="send-servers" name="server_ids[]" class="form-control selectpicker" multiple data-live-search="true" data-actions-box="true" data-selected-text-format="count > 5" data-size="6" title="Select Servers">
                                @foreach ($sendOptions['servers'] as $server)
                                    <option value="{{ $server['id'] }}" @selected(in_array((string) $server['id'], $selectedServers, true))>{{ $server['name'] }}{{ $server['id'] }} | {{ $server['ip'] }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    @include('console.mailer-drafts.partials.send-ips', ['inputName' => 'ip_ids[]'])
                </div>

                <div class="row align-items-start mt-3">
                    <div class="col-sm-12 col-md-6 mb-3">
                        <div class="warmup-composer-param-card p-3 border rounded-lg bg-surface">
                            <div class="d-flex align-items-center mb-2 pb-2 border-bottom">
                                <i class="fas fa-users-cog text-purple mr-2 font-size-lg"></i>
                                <strong class="text-uppercase font-size-sm letter-spacing-sm">Seed Audience &amp; Inboxes</strong>
                            </div>
                            <div class="form-group">
                                <label class="command-form-label font-weight-bold" for="warmup-seeds">Seed Lists: <span id="warmup-seed-total" class="badge badge-purple ml-1">{{ number_format($seedLists->whereIn('id', old('seed_list_ids', $content['seed_list_ids'] ?? []))->sum('emails_count')) }} seeds</span></label>
                                <select id="warmup-seeds" name="seed_list_ids[]" class="form-control selectpicker" multiple data-live-search="true" data-actions-box="true" data-selected-text-format="count > 3" data-size="6" title="Select Seed Lists">
                                    @foreach ($seedLists as $seedList)
                                        <option value="{{ $seedList->id }}" data-count="{{ $seedList->emails_count }}" @selected(in_array((int) $seedList->id, array_map('intval', old('seed_list_ids', $content['seed_list_ids'] ?? [])), true))>ID: {{ $seedList->id }}_{{ $seedList->name }} | TOTAL: {{ number_format($seedList->emails_count) }}</option>
                                    @endforeach
                                </select>
                                <small class="form-text text-muted mt-1"><a href="{{ $seedListsUrl }}" target="_blank"><i class="fas fa-external-link-alt mr-1"></i>Manage seed lists</a></small>
                            </div>
                            <div class="form-group mb-3">
                                <label class="command-form-label font-weight-bold" for="warmup-seed-accounts">Direct Seed Accounts from Selected Lists (one per line):</label>
                                <textarea id="warmup-seed-accounts" rows="5" class="form-control font-monospace resize-none" placeholder="Select one or more seed lists to display their inboxes here." readonly aria-describedby="warmup-seed-inbox-status"></textarea>
                                <small id="warmup-seed-inbox-status" class="form-text text-muted" aria-live="polite">Select seed lists to display their inbox addresses here.</small>
                            </div>
                            <div class="form-group mb-0">
                                <label class="command-form-label font-weight-bold" for="warmup-additional-seed-accounts">Manual Direct Seed Accounts (one per line):</label>
                                <textarea id="warmup-additional-seed-accounts" name="seed_accounts_text" rows="3" class="form-control font-monospace resize-none" placeholder="seed1@domain.com&#10;seed2@domain.com">{{ old('seed_accounts_text', $content['seed_accounts_text'] ?? '') }}</textarea>
                            </div>
                        </div>
                    </div>

                    <div class="col-sm-12 col-md-6 mb-3">
                        <div class="warmup-composer-param-card p-3 border rounded-lg bg-surface">
                            <div class="d-flex align-items-center mb-2 pb-2 border-bottom">
                                <i class="fas fa-tachometer-alt text-purple mr-2 font-size-lg"></i>
                                <strong class="text-uppercase font-size-sm letter-spacing-sm">Pacing &amp; Throttle Limits</strong>
                            </div>
                            <div class="form-row">
                                <div class="form-group col-sm-12 col-md-6">
                                    <label class="command-form-label font-weight-bold" for="warmup-send-type">Send Type:</label>
                                    <select id="warmup-send-type" name="send_type" class="form-control selectpicker">
                                        @foreach ($warmupSendTypes as $type => $label)
                                            <option value="{{ $type }}" @selected(old('send_type', $content['send_type'] ?? 'delay') === $type)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                @if ($draft)
                                    <div class="form-group col-sm-12 col-md-6">
                                        <label class="command-form-label font-weight-bold" for="warmup-start-from">Start From Index:</label>
                                        <input id="warmup-start-from" name="start_from" type="number" min="0" class="form-control" value="{{ old('start_from', $content['start_from'] ?? 0) }}">
                                    </div>
                                @else
                                    <div class="form-group col-sm-12 col-md-6">
                                        <label class="command-form-label font-weight-bold" for="warmup-total_send">Total Send Count:</label>
                                        <input id="warmup-total_send" name="total_send" type="number" min="1" max="2147483647" class="form-control" value="{{ old('total_send', $content['total_send'] ?? 1) }}">
                                    </div>
                                @endif
                            </div>
                            <div class="form-row">
                                @if ($draft)
                                    <div class="form-group col-sm-6 col-md-6">
                                        <label class="command-form-label font-weight-bold" for="warmup-total_send">Total Send:</label>
                                    <input id="warmup-total_send" name="total_send" type="number" min="1" max="2147483647" class="form-control" value="{{ old('total_send', $content['total_send'] ?? 1) }}">
                                    </div>
                                @endif
                                <div class="form-group col-sm-6 {{ $draft ? 'col-md-6' : 'col-md-6' }}">
                                    <label class="command-form-label font-weight-bold" for="warmup-fraction_ip">Fraction IP:</label>
                                    <input id="warmup-fraction_ip" name="fraction_ip" type="number" min="0" max="2147483647" class="form-control" value="{{ old('fraction_ip', $content['fraction_ip'] ?? 1) }}">
                                </div>
                                <div class="form-group col-sm-6 {{ $draft ? 'col-md-6' : 'col-md-6' }}">
                                    <label class="command-form-label font-weight-bold" for="warmup-sleep_email">Sleep Email (MS):</label>
                                    <input id="warmup-sleep_email" name="sleep_email" type="number" min="0" max="2147483647" class="form-control" value="{{ old('sleep_email', $content['sleep_email'] ?? 0) }}">
                                </div>
                                <div class="form-group col-sm-6 col-md-6">
                                    <label class="command-form-label font-weight-bold" for="warmup-sleep_ip">Sleep IP (MS):</label>
                                    <input id="warmup-sleep_ip" name="sleep_ip" type="number" min="0" max="2147483647" class="form-control" value="{{ old('sleep_ip', $content['sleep_ip'] ?? 0) }}">
                                </div>
                                <div class="form-group col-sm-6 col-md-6">
                                    <label class="command-form-label font-weight-bold" for="warmup-seed_every">Test After (Seeds):</label>
                                    <input id="warmup-seed_every" name="seed_every" type="number" min="0" max="2147483647" class="form-control" value="{{ old('seed_every', $content['seed_every'] ?? 0) }}">
                                </div>
                                <div class="form-group col-sm-6 col-md-6">
                                    <label class="command-form-label font-weight-bold" for="warmup-bounce_limit">Bounce Limit:</label>
                                    <input id="warmup-bounce_limit" name="bounce_limit" type="number" min="0" max="2147483647" class="form-control" value="{{ old('bounce_limit', $content['bounce_limit'] ?? 1000) }}">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            @if ($isWarmup)
                </section>
            @endif
            <div class="d-flex flex-wrap align-items-center mt-2 {{ $isWarmup ? 'warmup-composer-actions' : '' }}" style="gap:.75rem">
                <button class="btn btn-primary {{ $isWarmup ? 'warmup-composer-save' : '' }}" id="save-mailer-draft" type="submit"><i class="fas fa-save mr-1"></i>{{ $draft ? 'SAVE NEW REVISION' : ($isDrop ? 'SAVE DROP DRAFT' : 'CREATE WARMUP') }}</button>
                <a class="btn {{ $isWarmup ? 'warmup-composer-cancel' : 'btn-alt-secondary' }}" href="{{ $indexUrl }}">CANCEL</a>
                @if ($isWarmup)
                    <button class="btn btn-alt-primary warmup-composer-send" type="button" data-send-action><i class="fas fa-paper-plane mr-1"></i>CREATE &amp; SEND WARMUP</button>
                    <span class="text-muted small">Save returns to My Warmups. Create &amp; Send saves this revision first.</span>
                @else
                    <span class="text-muted small">Save draft revision</span>
                @endif
            </div>
        </form>
    </div>
</section>
@if ($isWarmup)
        </main>
        <aside class="campaign-create-summary" id="warmup-summary">
            <section class="campaign-summary-card">
                <div class="campaign-summary-heading">
                    <span class="campaign-summary-icon" aria-hidden="true"><i class="fas fa-fire"></i></span>
                    <div><h2>Warmup Summary</h2><p>Review warmup parameters</p></div>
                </div>
                <ul class="campaign-summary-checklist">
                    <li><span><i class="fas fa-seedling mr-1 text-purple"></i> Seed Accounts</span><strong id="warmup-summary-seeds-status">{{ count(old('seed_list_ids', $content['seed_list_ids'] ?? [])) > 0 ? 'Selected' : 'Pending' }}</strong></li>
                    <li><span><i class="fas fa-server mr-1 text-purple"></i> Servers &amp; IPs</span><strong id="warmup-summary-servers-status">{{ count($selectedServers) > 0 ? 'Selected' : 'Pending' }}</strong></li>
                    <li><span><i class="fas fa-envelope mr-1 text-purple"></i> Headers &amp; Body</span><strong id="warmup-summary-body-status">Configured</strong></li>
                    <li><span><i class="fas fa-clock mr-1 text-purple"></i> Pacing &amp; Delay</span><strong id="warmup-summary-pacing-status">Configured</strong></li>
                    <li><span><i class="fas fa-layer-group mr-1 text-purple"></i> Placeholders</span><strong class="is-optional">Optional</strong></li>
                </ul>
            </section>
            <section class="campaign-summary-card">
                <h2>Quick Stats</h2>
                <div class="campaign-summary-stats">
                    <div><i class="fas fa-seedling" aria-hidden="true"></i><strong id="warmup-quick-seeds">{{ number_format($seedLists->whereIn('id', old('seed_list_ids', $content['seed_list_ids'] ?? []))->sum('emails_count')) }}</strong><span>Seeds</span></div>
                    <div><i class="fas fa-server" aria-hidden="true"></i><strong id="warmup-quick-servers">{{ count($selectedServers) }}</strong><span>Servers</span></div>
                    <div><i class="fas fa-network-wired" aria-hidden="true"></i><strong id="warmup-quick-routes">{{ count($selectedIps) }}</strong><span>Routes</span></div>
                </div>
            </section>
            <section class="campaign-summary-card campaign-readiness-card">
                <div class="campaign-readiness-heading"><h2>Warmup Readiness</h2><strong id="warmup-readiness-pct">100%</strong></div>
                <div class="campaign-readiness-track" role="progressbar" aria-label="Warmup readiness" aria-valuemin="0" aria-valuemax="100" aria-valuenow="100">
                    <span id="warmup-readiness-bar" style="width: 100%;"></span>
                </div>
                <small id="warmup-readiness-desc">All required configuration valid</small>
            </section>
            <section class="campaign-summary-actions">
                <p>{{ $draft ? 'Save changes and return to My Warmups, or create a new Warmup from these settings and start it.' : 'Save the Warmup or create a new Warmup and start it in one step.' }}</p>
                <button class="btn btn-primary campaign-create-submit" id="warmup-summary-save-btn" type="button" onclick="document.getElementById('save-mailer-draft').click()">
                    <i class="fas fa-save mr-1"></i> {{ $draft ? 'SAVE WARMUP' : 'CREATE WARMUP' }}
                </button>
                <button class="btn btn-alt-primary campaign-create-submit mt-2" type="button" data-send-action>
                    <i class="fas fa-paper-plane mr-1"></i> CREATE &amp; SEND WARMUP
                </button>
            </section>
        </aside>
    </div>
</div>
@endif
<dialog id="campaign-test-address-dialog" class="mailer-test-address-dialog" aria-labelledby="campaign-test-address-title" data-store-url="{{ route('console.campaign-test-addresses.store', $workspace->getKey()) }}">
    <form id="campaign-test-address-form" method="dialog">
        <header><div><h2 id="campaign-test-address-title">Add Email Test</h2><p>Save this address to your personal test list and add it to the current draft.</p></div><button type="button" data-test-address-close aria-label="Close dialog"><i class="fas fa-times" aria-hidden="true"></i></button></header>
        <label for="campaign-test-address-email">Email address</label>
        <input id="campaign-test-address-email" type="email" class="form-control" maxlength="255" autocomplete="email" required>
        <p id="campaign-test-address-error" class="mailer-test-address-error" role="alert" hidden></p>
        <footer><button type="button" class="btn btn-alt-secondary" data-test-address-close>Cancel</button><button id="campaign-test-address-save" type="submit" class="btn btn-primary"><i class="fas fa-plus mr-1" aria-hidden="true"></i>Add Email Test</button></footer>
    </form>
</dialog>
@endsection

@push('styles')
<style>
    .mailer-ace-editor { border: 1px solid #d1d8e0; display: none; width: 100%; }
    .mailer-preview-dialog { border: 0; border-radius: .25rem; box-shadow: 0 .5rem 2rem rgba(0,0,0,.28); height: min(85vh, 800px); max-height: 90vh; max-width: min(1100px, calc(100vw - 2rem)); padding: 0; width: 100%; }
    .mailer-preview-dialog::backdrop { background: rgba(0,0,0,.58); }
    .mailer-preview-header { align-items: center; border-bottom: 1px solid #e4e7ed; display: flex; justify-content: space-between; padding: .75rem 1rem; }
    .mailer-preview-dialog iframe { border: 0; height: calc(100% - 3.5rem); width: 100%; }
    .mailer-tags-dialog { border: 0; border-radius: .25rem; box-shadow: 0 .5rem 2rem rgba(0,0,0,.28); max-height: 90vh; max-width: min(1140px, calc(100vw - 2rem)); overflow: auto; padding: 0; width: min(1140px, calc(100vw - 2rem)); }
    .mailer-tags-dialog::backdrop { background: rgba(0,0,0,.58); }
    .mailer-ip-selector select { min-height: 13rem; }
    .mailer-ip-selector-actions { align-items: center; display: flex; flex-direction: column; gap: .35rem; justify-content: center; padding-bottom: .35rem; }
    .mailer-ip-selector-actions .btn { min-width: 2.7rem; }
    .warmup-composer-shell { --warmup-ink: var(--co-ink); --warmup-muted: var(--co-muted); --warmup-border: var(--co-border); --warmup-purple: var(--co-purple); --warmup-purple-bright: var(--co-purple-bright); color: var(--warmup-ink); min-width: 0; }
    .mailer-test-address-dialog { width: min(430px, calc(100vw - 24px)); padding: 0; border: 1px solid var(--co-border); border-radius: 15px; color: var(--co-ink); background: var(--co-surface); box-shadow: 0 24px 80px rgba(22, 19, 48, .3); }
    .mailer-test-address-dialog::backdrop { background: rgba(17, 19, 35, .58); backdrop-filter: blur(2px); }
    .mailer-test-address-dialog form { display: grid; gap: 10px; padding: 17px; }
    .mailer-test-address-dialog header, .mailer-test-address-dialog footer { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    .mailer-test-address-dialog header { padding-bottom: 10px; border-bottom: 1px solid var(--co-border); }
    .mailer-test-address-dialog h2 { margin: 0; color: var(--co-ink); font-size: 17px; }
    .mailer-test-address-dialog p { margin: 3px 0 0; color: var(--co-muted); font-size: 11px; }
    .mailer-test-address-dialog label { color: var(--co-ink); font-size: 11px; font-weight: 750; }
    .mailer-test-address-dialog [data-test-address-close] { border: 0; color: var(--co-muted); background: transparent; }
    .mailer-test-address-dialog footer { justify-content: flex-end; margin-top: 5px; }
    .mailer-test-address-dialog .mailer-test-address-error { color: #c43852; }

    /* Modern Floating Actions to match Campaigns */
    .quick-nav {
        position: fixed !important;
        top: calc(50% - 24px) !important;
        right: max(16px, env(safe-area-inset-right)) !important;
        z-index: 1100 !important;
        margin: 0 !important;
        pointer-events: auto !important;
        width: 48px !important;
        height: 48px !important;
    }
    .quick-nav .quick-nav-bg { display: none !important; }
    .quick-nav-trigger {
        position: relative !important;
        width: 48px !important;
        height: 48px !important;
        display: grid !important;
        place-items: center !important;
        background: linear-gradient(145deg, #b64eff, #7028f4 72%) !important;
        border: 1px solid rgba(255, 255, 255, 0.85) !important;
        border-radius: 16px !important;
        box-shadow: 0 8px 24px rgba(112, 40, 244, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.45) !important;
        color: #ffffff !important;
        cursor: pointer !important;
        transition: transform 0.18s ease, box-shadow 0.18s ease, border-radius 0.18s ease !important;
    }
    .quick-nav-trigger:hover,
    .quick-nav-trigger:focus-visible {
        border-radius: 18px !important;
        box-shadow: 0 10px 28px rgba(112, 40, 244, 0.5), 0 0 0 4px rgba(148, 78, 255, 0.2) !important;
        transform: scale(1.05) !important;
        outline: none !important;
    }
    .quick-nav-trigger i { font-size: 18px !important; color: #ffffff !important; }
    .quick-nav-trigger span { display: none !important; }

    /* Actions Panel */
    .quick-nav #mailer-page-actions {
        position: fixed !important;
        right: 74px !important;
        top: 50% !important;
        transform: translateY(-50%) scale(0.95) !important;
        width: min(265px, calc(100vw - 90px)) !important;
        max-height: calc(100vh - 30px) !important;
        overflow-y: auto !important;
        overscroll-behavior: contain !important;
        padding: 8px !important;
        background: linear-gradient(145deg, var(--co-surface), var(--co-surface-muted)) !important;
        border: 1px solid var(--co-border) !important;
        border-radius: 18px !important;
        box-shadow: 0 20px 52px rgba(15, 23, 42, 0.25), 0 4px 12px rgba(15, 23, 42, 0.1) !important;
        list-style: none !important;
        margin: 0 !important;
        opacity: 0 !important;
        visibility: hidden !important;
        pointer-events: none !important;
        transition: opacity 0.2s ease, transform 0.2s ease, visibility 0.2s ease !important;
        z-index: 1101 !important;
        backdrop-filter: blur(16px) !important;
    }
    .quick-nav.nav-is-visible #mailer-page-actions {
        opacity: 1 !important;
        visibility: visible !important;
        pointer-events: auto !important;
        transform: translateY(-50%) scale(1) !important;
    }
    .quick-nav #mailer-page-actions .quick-nav-heading {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        padding: 6px 10px 10px !important;
        margin-bottom: 6px !important;
        border-bottom: 1px solid rgba(139, 92, 246, 0.16) !important;
        font-size: 9px !important;
        font-weight: 800 !important;
        letter-spacing: 0.12em !important;
        color: var(--co-purple) !important;
        text-transform: uppercase !important;
    }
    .quick-nav #mailer-page-actions .quick-nav-heading i { font-size: 13px !important; color: var(--co-purple-bright) !important; }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) { margin-bottom: 2px !important; }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a {
        display: flex !important;
        align-items: center !important;
        justify-content: flex-start !important;
        gap: 10px !important;
        min-height: 40px !important;
        height: auto !important;
        line-height: normal !important;
        padding: 7px 10px !important;
        border-radius: 10px !important;
        color: var(--co-ink) !important;
        font-size: 10px !important;
        font-weight: 750 !important;
        text-decoration: none !important;
        transition: background 0.15s ease, color 0.15s ease, transform 0.15s ease !important;
        white-space: nowrap !important;
    }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a:hover,
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a:focus-visible {
        background: rgba(139, 92, 246, 0.12) !important;
        color: var(--co-purple) !important;
        transform: translateX(2px) !important;
        outline: none !important;
    }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a i {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        width: 28px !important;
        height: 28px !important;
        flex: 0 0 28px !important;
        position: static !important;
        background: rgba(139, 92, 246, 0.12) !important;
        border: 1px solid rgba(139, 92, 246, 0.2) !important;
        border-radius: 8px !important;
        color: var(--co-purple) !important;
        font-size: 12px !important;
        order: -1 !important;
    }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a span {
        flex: 1 !important;
        opacity: 1 !important;
        transform: none !important;
        color: inherit !important;
        text-align: left !important;
    }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a::before,
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a::after { display: none !important; }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a[aria-disabled="true"],
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a.text-muted { color: var(--co-muted) !important; opacity: 0.55 !important; cursor: not-allowed !important; }
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a[aria-disabled="true"] i,
    .quick-nav #mailer-page-actions li:not(.quick-nav-heading) a.text-muted i { background: var(--co-surface-muted) !important; border-color: transparent !important; color: var(--co-muted) !important; }

    /* Overlay backdrop */
    .quick-nav-overlay {
        position: fixed !important;
        inset: 0 !important;
        z-index: 1099 !important;
        background: rgba(15, 23, 42, 0.35) !important;
        backdrop-filter: blur(4px) !important;
        opacity: 0 !important;
        pointer-events: none !important;
        transition: opacity 0.2s ease !important;
    }
    .quick-nav.nav-is-visible + .quick-nav-overlay,
    .quick-nav.nav-is-visible ~ .quick-nav-overlay {
        opacity: 1 !important;
        pointer-events: auto !important;
        display: block !important;
    }

    .warmup-composer-page { background: var(--co-surface); border: 1px solid var(--co-border); border-radius: 17px; box-shadow: var(--co-shadow); color: var(--warmup-ink); margin-bottom: 20px; overflow: visible; }
    .warmup-composer-page > .warmup-composer-header { align-items: center; background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)), var(--co-surface) 52%, color-mix(in srgb, var(--co-blue) 8%, var(--co-surface))); border-bottom: 1px solid var(--co-border); border-radius: 16px 16px 0 0; gap: 16px; min-height: 106px; overflow: hidden; padding: 17px 20px; position: relative; }
    .warmup-composer-header::after { background: radial-gradient(ellipse at 80% 10%, color-mix(in srgb, var(--co-purple-bright) 16%, transparent), transparent 45%); content: ""; inset: 0; pointer-events: none; position: absolute; }
    .warmup-composer-heading { align-items: center; display: flex; gap: 13px; min-width: 0; position: relative; z-index: 1; }
    .warmup-composer-heading-icon { align-items: center; background: linear-gradient(145deg, var(--co-purple-bright), var(--co-purple)); border: 1px solid color-mix(in srgb, var(--co-purple) 25%, var(--co-border)); border-radius: 14px; box-shadow: 0 7px 18px color-mix(in srgb, var(--co-purple) 25%, transparent); color: #fff; display: grid; flex: 0 0 46px; font-size: 18px; height: 46px; justify-items: center; width: 46px; }
    .warmup-composer-eyebrow { color: var(--co-purple); display: block; font-size: 9px; font-weight: 820; letter-spacing: .14em; }
    .warmup-composer-heading h1 { color: var(--co-ink); font-size: clamp(20px, 2vw, 25px); font-weight: 800; letter-spacing: -.04em; line-height: 1.15; margin: 2px 0 3px; }
    .warmup-composer-heading p { color: var(--co-muted); font-size: 10px; margin: 0; }
    .warmup-composer-page .block-options { display: flex !important; flex: 0 0 auto; flex-wrap: nowrap; gap: 8px !important; justify-content: flex-end; margin: 0; position: relative; z-index: 1; }
    
    /* High-contrast Buttons */
    .warmup-composer-page .warmup-composer-back,
    .warmup-composer-page .warmup-composer-cancel {
        align-items: center;
        border: 1px solid var(--co-border-strong);
        border-radius: 9px;
        color: var(--co-ink) !important;
        background: var(--co-surface-muted) !important;
        display: inline-flex;
        font-size: 10px;
        font-weight: 750;
        justify-content: center;
        min-height: 36px;
        padding: 0 14px;
        text-decoration: none;
        transition: all 0.16s ease;
    }
    .warmup-composer-page .warmup-composer-back:hover,
    .warmup-composer-page .warmup-composer-cancel:hover {
        border-color: var(--co-purple);
        color: #fff !important;
        background: var(--co-purple) !important;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px color-mix(in srgb, var(--co-purple) 25%, transparent);
    }
    html[data-command-theme='dark'] .warmup-composer-page .warmup-composer-back,
    html[data-command-theme='dark'] .warmup-composer-page .warmup-composer-cancel {
        color: #e2e8f0 !important;
        background: rgba(30, 41, 59, 0.7) !important;
        border-color: rgba(139, 92, 246, 0.3) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .warmup-composer-back:hover,
    html[data-command-theme='dark'] .warmup-composer-page .warmup-composer-cancel:hover {
        color: #ffffff !important;
        background: #8b5cf6 !important;
        border-color: #8b5cf6 !important;
        box-shadow: 0 4px 14px rgba(139, 92, 246, 0.4);
    }
    .warmup-composer-page .warmup-composer-draft-badge { background: color-mix(in srgb, var(--co-purple) 11%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 19%, var(--co-border)); border-radius: 20px; color: var(--co-purple); font-size: 8px; font-weight: 800; letter-spacing: .06em; padding: 6px 9px; }
    .warmup-composer-page .warmup-composer-fullscreen { align-items: center; background: var(--co-surface); border: 1px solid var(--co-border); border-radius: 9px; color: var(--co-muted); display: grid; height: 34px; justify-items: center; width: 34px; }
    .warmup-composer-page .warmup-composer-fullscreen:hover { border-color: var(--co-purple); color: var(--co-purple); }
    .warmup-composer-page > .block-content { padding: 16px 18px 20px; }
    .warmup-composer-note { align-items: center; background: color-mix(in srgb, var(--co-blue) 5%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-blue) 16%, var(--co-border)); border-radius: 10px; color: var(--co-muted) !important; display: flex; font-size: 10px !important; min-height: 38px; padding: 8px 11px; }
    .warmup-composer-section-nav { display: grid; gap: 8px; grid-template-columns: repeat(3, minmax(0, 1fr)); margin: -3px 0 13px; }
    .warmup-composer-section-nav a { align-items: center; background: linear-gradient(125deg, color-mix(in srgb, var(--co-purple) 5%, var(--co-surface)), var(--co-surface)); border: 1px solid var(--co-border); border-radius: 11px; color: var(--co-ink); display: flex; gap: 9px; min-height: 57px; min-width: 0; padding: 8px 10px; text-decoration: none; transition: border-color .16s ease, box-shadow .16s ease, transform .16s ease; }
    .warmup-composer-section-nav a:hover, .warmup-composer-section-nav a:focus-visible { border-color: color-mix(in srgb, var(--co-purple) 55%, var(--co-border)); box-shadow: 0 4px 13px color-mix(in srgb, var(--co-purple) 10%, transparent); color: var(--co-ink); outline: 0; transform: translateY(-1px); }
    .warmup-composer-step-number { align-items: center; background: color-mix(in srgb, var(--co-purple) 10%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 19%, var(--co-border)); border-radius: 9px; color: var(--co-purple); display: inline-flex; flex: 0 0 32px; font-size: 9px; font-weight: 850; height: 32px; justify-content: center; letter-spacing: .04em; }
    .warmup-composer-step-copy { display: grid; gap: 2px; min-width: 0; }
    .warmup-composer-step-copy strong { color: var(--co-ink); font-size: 10px; font-weight: 790; line-height: 1.2; }
    .warmup-composer-step-copy small { color: var(--co-muted); font-size: 8px; line-height: 1.25; }
    .warmup-composer-section-nav a > i { color: var(--co-purple); font-size: 9px; margin-left: auto; }
    .warmup-composer-page #warmup-test-setup, .warmup-composer-page #warmup-message-content, .warmup-composer-page #warmup-sending-pacing { scroll-margin-top: 76px; }
    .warmup-composer-panel:target { border-color: color-mix(in srgb, var(--co-purple) 42%, var(--co-border)); box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 8%, transparent), var(--co-shadow); }
    .warmup-composer-panel { background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 3%, var(--co-surface)), var(--co-surface)); border: 1px solid var(--co-border); border-radius: 14px; box-shadow: 0 5px 16px color-mix(in srgb, var(--co-purple) 5%, transparent); margin: 0 0 13px; padding: 13px 14px 7px; }
    .warmup-composer-panel-heading { align-items: center; border-bottom: 1px solid color-mix(in srgb, var(--co-purple) 13%, var(--co-border)); display: flex; gap: 9px; margin: -13px -14px 13px; min-height: 55px; padding: 9px 14px; }
    .warmup-composer-panel-icon { align-items: center; background: color-mix(in srgb, var(--co-purple) 10%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 15%, var(--co-border)); border-radius: 10px; color: var(--co-purple); display: grid; flex: 0 0 32px; height: 32px; justify-items: center; width: 32px; }
    .warmup-composer-panel-heading > span:last-child { display: grid; gap: 2px; min-width: 0; }
    .warmup-composer-panel-heading strong { color: var(--co-ink); font-size: 12px; font-weight: 800; }
    .warmup-composer-panel-heading small { color: var(--co-muted); font-size: 9px; }
    .warmup-composer-page .form-group { margin-bottom: 9px; min-width: 0; }
    .warmup-composer-page label { color: var(--co-ink); font-size: 10px; font-weight: 720; margin-bottom: 5px; }
    .warmup-composer-page .form-control, .warmup-composer-page .bootstrap-select > .dropdown-toggle { background-color: var(--co-surface); border: 1px solid var(--co-border-strong); border-radius: 8px; color: var(--co-ink); font-size: 11px; min-height: 34px; }
    .warmup-composer-page .form-control:not(textarea):not([multiple]):not(.bootstrap-select) { height: 34px; }
    .warmup-composer-page .form-control:focus, .warmup-composer-page .bootstrap-select > .dropdown-toggle:focus { border-color: var(--co-purple); box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 12%, transparent); }
    .warmup-composer-page textarea.form-control { line-height: 1.5; min-height: 42px; padding: 8px 10px; resize: none; }
    .warmup-composer-page .bootstrap-select { max-width: 100%; width: 100% !important; }
    .warmup-composer-page .bootstrap-select.form-control { background: transparent !important; border: 0 !important; box-shadow: none !important; height: auto; min-height: 0; padding: 0 !important; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle { align-items: center !important; display: flex !important; height: 34px !important; justify-content: space-between !important; line-height: 1.2 !important; min-height: 34px !important; min-width: 0; padding: 0 10px !important; text-align: left; width: 100% !important; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option, .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option-inner, .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option-inner-inner { min-width: 0; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option { align-items: center; display: flex; height: 100%; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option-inner-inner { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .warmup-composer-page .bootstrap-select .dropdown-menu { background: var(--co-surface); border: 1px solid var(--co-border); border-radius: 10px; box-shadow: 0 12px 32px color-mix(in srgb, var(--co-ink) 16%, transparent); color: var(--co-ink); max-width: min(calc(100vw - 20px), 620px); z-index: 1085; }
    .warmup-composer-page .bootstrap-select .dropdown-menu li a { color: var(--co-ink); font-size: 11px; }
    .warmup-composer-page .bootstrap-select .dropdown-menu li a:hover, .warmup-composer-page .bootstrap-select .dropdown-menu li.selected a { background: color-mix(in srgb, var(--co-purple) 10%, var(--co-surface)); color: var(--co-purple); }
    .warmup-composer-page .input-group > .bootstrap-select.form-control { flex: 1 1 0; min-width: 0; }
    .warmup-composer-page .input-group-append .btn { align-items: center; border: 1px solid color-mix(in srgb, #1aa477 35%, var(--co-border)); border-radius: 9px; display: inline-flex; height: 34px; justify-content: center; margin-left: 6px; width: 36px; }
    .warmup-composer-page .campaign-header-library .input-group { align-items: flex-start; display: flex; gap: 6px; }
    .warmup-composer-page .campaign-header-library .input-group > .form-control { flex: 1 1 0; min-width: 0; }
    .warmup-composer-page .campaign-header-library .input-group > .input-group-append { display: flex; flex: 0 0 auto; gap: 5px; margin-left: 0; }
    .warmup-composer-page .campaign-icon-button { align-items: center; background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 10%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 8%, var(--co-surface))); border: 1px solid color-mix(in srgb, var(--co-purple) 20%, var(--co-border)); border-radius: 9px; box-shadow: 0 2px 6px color-mix(in srgb, var(--co-ink) 8%, transparent); color: var(--co-purple); display: inline-flex; flex: 0 0 36px; height: 34px; justify-content: center; padding: 0; transition: background .16s ease, border-color .16s ease, box-shadow .16s ease, transform .16s ease; width: 36px; }
    .warmup-composer-page .campaign-icon-button:hover:not(:disabled) { border-color: var(--co-purple); box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 12%, transparent); color: var(--co-purple); transform: translateY(-1px); }
    .warmup-composer-page .campaign-icon-button.is-save { background: linear-gradient(145deg, #e8fbf5, #ddf6ee); border-color: #b8e8d9; color: #138465; }
    .warmup-composer-page .campaign-icon-button.is-delete { background: linear-gradient(145deg, #fff0f2, #ffe8eb); border-color: #f4c4cd; color: #bd4054; }
    .warmup-composer-page .campaign-icon-button:disabled { box-shadow: none; cursor: not-allowed; opacity: .48; transform: none; }
    .warmup-composer-page #add-saved-email { background: linear-gradient(145deg, #e8fbf5, #ddf6ee); border-color: #b8e8d9; color: #138465; flex: 0 0 36px; margin-left: 0; width: 36px; }
    .warmup-composer-page #add-saved-email:hover { background: linear-gradient(145deg, #dff7ef, #d0f0e5); box-shadow: 0 0 0 3px rgb(25 169 116 / 12%); }
    .warmup-composer-page .campaign-header-library [data-header-status] { color: var(--co-muted); font-size: 9px; line-height: 1.4; }
    html[data-command-theme='dark'] .warmup-composer-page .campaign-icon-button { background: linear-gradient(145deg, #28244b, #202947); border-color: #514477; color: #d8c1ff; }
    html[data-command-theme='dark'] .warmup-composer-page .campaign-icon-button.is-save { background: linear-gradient(145deg, #183d3b, #163333); border-color: #2e6960; color: #83e2c4; }
    html[data-command-theme='dark'] .warmup-composer-page .campaign-icon-button.is-delete { background: linear-gradient(145deg, #482936, #3b2635); border-color: #704454; color: #ff9aaa; }
    html[data-command-theme='dark'] .warmup-composer-page #add-saved-email { background: linear-gradient(145deg, #183d3b, #163333); border-color: #2e6960; color: #83e2c4; }
    .warmup-composer-page .mailer-ace-editor, .warmup-composer-page textarea[name="header"], .warmup-composer-page textarea[name="html_body"] { border: 1px solid var(--co-border); border-radius: 9px; }
    .warmup-composer-page textarea[name="header"], .warmup-composer-page textarea[name="html_body"] { background: color-mix(in srgb, var(--co-surface-muted) 58%, var(--co-surface)); font-family: var(--co-font-mono, ui-monospace, SFMono-Regular, Consolas, monospace); font-size: 10px; min-height: 220px; }
    .warmup-composer-page .mailer-ace-editor { overflow: hidden; }
    .warmup-composer-page .mailer-ip-selector { background: color-mix(in srgb, var(--co-purple) 3%, var(--co-surface)); border: 1px solid var(--co-border); border-radius: 13px; padding: 12px; }
    .warmup-composer-page .mailer-ip-selector select { background: var(--co-surface); border: 1px solid var(--co-border-strong); border-radius: 9px; color: var(--co-ink); min-height: 300px; width: 100%; }
    .warmup-composer-page .mailer-ip-selector-actions .btn { align-items: center; background: var(--co-surface); border: 1px solid var(--co-border); border-radius: 9px; color: var(--co-purple); display: inline-flex; height: 32px; justify-content: center; min-width: 34px; }
    .warmup-composer-page #warmup-seed-accounts { min-height: 220px; }
    .warmup-composer-page .alert[aria-label="Usable message tags"] { align-items: center; background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 7%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 5%, var(--co-surface))); border: 1px solid color-mix(in srgb, var(--co-purple) 18%, var(--co-border)); border-radius: 12px; color: var(--co-ink); display: flex; flex-wrap: wrap; gap: 5px 9px; justify-content: flex-start; margin: 0 0 16px; padding: 12px 14px; text-align: left !important; }
    .warmup-composer-page .alert[aria-label="Usable message tags"] strong { color: var(--co-purple); flex: 0 0 auto; font-size: 9px; font-weight: 850; letter-spacing: .06em; }
    .warmup-composer-page .alert[aria-label="Usable message tags"] span { color: var(--co-muted); font-family: var(--co-font-mono, ui-monospace, SFMono-Regular, Consolas, monospace); font-size: 9px; line-height: 1.7; overflow-wrap: anywhere; }
    .warmup-composer-page .alert[aria-label="Usable message tags"] span.d-block { flex: 1 1 100%; }
    .warmup-composer-page .alert[aria-label="Usable message tags"] .btn-link { align-items: center; background: color-mix(in srgb, var(--co-purple) 8%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 18%, var(--co-border)); border-radius: 8px; color: var(--co-purple); display: inline-flex; height: 27px; justify-content: center; margin-left: auto; padding: 0; width: 27px; }
    .warmup-composer-page .alert[aria-label="Usable message tags"] .btn-link:hover { background: color-mix(in srgb, var(--co-purple) 15%, var(--co-surface)); }
    .warmup-composer-page [data-campaign-placeholder-editor] { background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 4%, var(--co-surface)), var(--co-surface)); border: 1px solid var(--co-border); border-radius: 13px; box-shadow: 0 4px 13px color-mix(in srgb, var(--co-purple) 6%, transparent); margin: 0; overflow: hidden; }
    .warmup-composer-page [data-campaign-placeholder-editor] > .block-header { align-items: center; background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 8%, var(--co-surface-muted)), color-mix(in srgb, var(--co-blue) 4%, var(--co-surface))); border-bottom: 1px solid var(--co-border); display: flex; flex-wrap: wrap; gap: 10px 14px; justify-content: space-between; min-height: 58px; padding: 9px 12px; }
    .warmup-composer-page [data-campaign-placeholder-editor] .campaign-placeholder-heading { min-width: 180px; }
    .warmup-composer-page [data-campaign-placeholder-editor] .campaign-placeholder-heading .block-title { align-items: center; color: var(--co-ink); display: flex; font-size: 12px; font-weight: 820; letter-spacing: -.01em; margin: 0 0 2px; }
    .warmup-composer-page [data-campaign-placeholder-editor] .campaign-placeholder-heading p { color: var(--co-muted); font-size: 9px; line-height: 1.4; margin: 0; }
    .warmup-composer-page .campaign-placeholder-toolbar { align-items: center; display: flex; flex: 0 1 auto; flex-wrap: wrap; gap: 7px; justify-content: flex-end; margin: 0; }
    .warmup-composer-page .campaign-placeholder-toolbar [data-placeholder-add] { align-items: center; background: linear-gradient(140deg, var(--co-purple), var(--co-purple-bright)); border: 1px solid var(--co-purple); border-radius: 9px; box-shadow: 0 3px 9px color-mix(in srgb, var(--co-purple) 20%, transparent); color: #fff; display: inline-flex; font-size: 10px; font-weight: 750; gap: 7px; justify-content: center; line-height: 1.25; min-height: 36px; padding: 5px 12px; }
    .warmup-composer-page .campaign-placeholder-toolbar [data-placeholder-add]:hover { box-shadow: 0 5px 13px color-mix(in srgb, var(--co-purple) 28%, transparent); transform: translateY(-1px); }
    .warmup-composer-page .campaign-mode-toggle { align-items: center; background: linear-gradient(145deg, var(--co-surface), var(--co-surface-muted)); border: 1px solid var(--co-border); border-radius: 9px; color: var(--co-muted); cursor: pointer; display: inline-flex; flex: 0 1 auto; gap: 7px; margin: 0; min-height: 36px; padding: 6px 9px; position: relative; }
    .warmup-composer-page .campaign-mode-toggle:focus-within { border-color: var(--co-purple); box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 12%, transparent); }
    .warmup-composer-page .campaign-mode-input { clip-path: inset(50%); height: 1px; margin: 0; overflow: hidden; position: absolute; white-space: nowrap; width: 1px; }
    .warmup-composer-page .campaign-mode-track { background: #b9c1d2; border-radius: 999px; box-shadow: inset 0 1px 2px rgb(28 38 65 / 14%); flex: 0 0 32px; height: 19px; position: relative; transition: background .16s ease; width: 32px; }
    .warmup-composer-page .campaign-mode-track::after { background: #fff; border-radius: 50%; box-shadow: 0 1px 3px rgb(28 38 65 / 24%); content: ''; height: 13px; left: 3px; position: absolute; top: 3px; transition: transform .16s ease; width: 13px; }
    .warmup-composer-page .campaign-mode-input:checked + .campaign-mode-track { background: var(--co-purple); }
    .warmup-composer-page .campaign-mode-input:checked + .campaign-mode-track::after { transform: translateX(13px); }
    .warmup-composer-page .campaign-mode-input:focus-visible + .campaign-mode-track { outline: 2px solid var(--co-purple); outline-offset: 3px; }
    .warmup-composer-page .campaign-mode-label { color: inherit; font-size: 9px; font-weight: 800; line-height: 1.2; text-transform: uppercase; white-space: nowrap; }
    .warmup-composer-page .campaign-placeholder-mode .campaign-field-icon { color: var(--co-purple); flex: 0 0 12px; margin: 0; width: 12px; }
    .warmup-composer-page [data-campaign-placeholder-editor] > .block-content { padding: 11px 12px 12px; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table { border-collapse: separate; border-spacing: 0; margin-bottom: 0; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table thead th { background: var(--co-surface-muted); border-bottom: 1px solid var(--co-border); border-top: 0; color: var(--co-muted); font-size: 9px; font-weight: 800; letter-spacing: .045em; padding: 9px 8px; vertical-align: middle; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table thead th:nth-child(1) { width: 56%; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table thead th:nth-child(2) { width: 29%; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table thead th:nth-child(3) { width: 15%; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td { background: color-mix(in srgb, var(--co-surface) 90%, var(--co-purple) 10%); border-top: 1px solid color-mix(in srgb, var(--co-border) 78%, transparent); padding: 8px 7px; vertical-align: middle; }
    .warmup-composer-page [data-campaign-placeholder-editor] .table tbody tr:hover td { background: color-mix(in srgb, var(--co-purple) 5%, var(--co-surface)); }
    .warmup-composer-page [data-campaign-placeholder-editor] .table tbody tr:first-child td { border-top: 0; }
    .warmup-composer-page [data-campaign-placeholder-editor] textarea.form-control { min-height: 54px; resize: vertical; }
    .warmup-composer-page [data-campaign-placeholder-editor] .form-control { background: var(--co-surface); border-color: var(--co-border-strong); border-radius: 8px; }
    .warmup-composer-page [data-campaign-placeholder-editor] [data-placeholder-remove] { align-items: center; background: color-mix(in srgb, #e94560 8%, var(--co-surface)); border: 1px solid color-mix(in srgb, #e94560 24%, var(--co-border)); border-radius: 9px; color: #c43d50; display: inline-flex; height: 34px; justify-content: center; transition: background .16s ease, transform .16s ease; width: 36px; }
    .warmup-composer-page [data-campaign-placeholder-editor] [data-placeholder-remove]:hover { background: color-mix(in srgb, #e94560 14%, var(--co-surface)); transform: translateY(-1px); }
    .warmup-composer-page [data-campaign-placeholder-editor] .table-responsive:not(:has(tbody tr)) { display: none; }
    .warmup-composer-page [data-campaign-placeholder-editor] .text-muted { font-size: 9px; line-height: 1.5; }
    html[data-command-theme='dark'] .warmup-composer-page [data-campaign-placeholder-editor] .campaign-mode-toggle { background: linear-gradient(145deg, var(--co-surface-muted), var(--co-surface)); color: var(--co-ink); }
    html[data-command-theme='dark'] .warmup-composer-page [data-campaign-placeholder-editor] .campaign-mode-track { background: #64708d; }
    html[data-command-theme='dark'] .warmup-composer-page [data-campaign-placeholder-editor] .campaign-mode-input:checked + .campaign-mode-track { background: var(--co-purple); }
    html[data-command-theme='dark'] .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td { background: color-mix(in srgb, var(--co-surface) 92%, var(--co-purple) 8%); }
    html[data-command-theme='dark'] .warmup-composer-page [data-campaign-placeholder-editor] .table tbody tr:hover td { background: color-mix(in srgb, var(--co-purple) 12%, var(--co-surface)); }
    .warmup-composer-page .form-text, .warmup-composer-page .text-muted { color: var(--co-muted) !important; font-size: 9px; line-height: 1.45; }
    .warmup-composer-page .form-text a { color: var(--co-purple); font-weight: 750; }
    .warmup-composer-page .warmup-composer-actions { background: linear-gradient(110deg, color-mix(in srgb, var(--co-purple) 5%, var(--co-surface)), color-mix(in srgb, var(--co-blue) 4%, var(--co-surface))); border: 1px solid var(--co-border); border-radius: 12px; margin-top: 4px !important; padding: 11px; }
    .warmup-composer-page .warmup-composer-save { background: linear-gradient(105deg, var(--co-purple-bright), var(--co-purple)); border: 1px solid var(--co-purple); border-radius: 9px; box-shadow: 0 5px 13px color-mix(in srgb, var(--co-purple) 23%, transparent); color: #fff; font-size: 10px; font-weight: 800; min-height: 38px; padding: 0 15px; }
    .warmup-composer-page .warmup-composer-save:hover { color: #fff; filter: brightness(1.05); transform: translateY(-1px); }
    .warmup-composer-page dialog { background: var(--co-surface); border: 1px solid var(--co-border); border-radius: 16px; color: var(--co-ink); box-shadow: 0 24px 70px color-mix(in srgb, var(--co-ink) 25%, transparent); }
    .warmup-composer-page dialog::backdrop { background: rgb(19 13 48 / 54%); backdrop-filter: blur(4px); }
    /* Warmup controls use one consistent surface, including bootstrap-select's generated button. */
    .warmup-composer-page { min-width: 0; width: 100%; }
    .warmup-composer-page > .block-content, .warmup-composer-page form, .warmup-composer-panel, .warmup-composer-panel .form-row, .warmup-composer-panel .form-group { min-width: 0; overflow: visible; }
    .warmup-composer-page .form-group { margin-bottom: 13px; }
    .warmup-composer-page label { font-size: 11px; font-weight: 760; letter-spacing: .005em; margin-bottom: 6px; }
    .warmup-composer-page .form-control,
    .warmup-composer-page .bootstrap-select > .dropdown-toggle {
        background-color: color-mix(in srgb, var(--co-surface-muted) 46%, var(--co-surface));
        border-color: var(--co-border-strong);
        border-radius: 9px;
        box-shadow: none;
        color: var(--co-ink);
        font-size: 12px;
        min-height: 40px;
        transition: background-color .16s ease, border-color .16s ease, box-shadow .16s ease;
    }
    .warmup-composer-page .form-control:not(textarea):not([multiple]):not(.bootstrap-select) { height: 40px; }
    .warmup-composer-page .form-control:hover:not(:disabled):not(:focus),
    .warmup-composer-page .bootstrap-select > .dropdown-toggle:hover { background-color: var(--co-surface); border-color: color-mix(in srgb, var(--co-purple) 34%, var(--co-border-strong)); }
    .warmup-composer-page .form-control:focus,
    .warmup-composer-page .bootstrap-select > .dropdown-toggle:focus,
    .warmup-composer-page .bootstrap-select > .dropdown-toggle:focus-visible {
        background-color: var(--co-surface);
        border-color: var(--co-purple);
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 13%, transparent);
        outline: 0;
    }
    .warmup-composer-page .form-control:disabled { background-color: var(--co-surface-muted); color: var(--co-muted); cursor: not-allowed; opacity: .72; }
    .warmup-composer-page select.form-control:not(.selectpicker):not([multiple]) {
        appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%23715be8' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
        background-position: right 11px center;
        background-repeat: no-repeat;
        padding-right: 34px;
    }
    .warmup-composer-page .bootstrap-select { position: relative; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle {
        background-image: none;
        border: 1px solid var(--co-border-strong);
        height: 40px !important;
        min-height: 40px !important;
        padding: 0 11px !important;
    }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option { align-items: center; display: flex; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle .filter-option-inner-inner { line-height: 1.35; }
    .warmup-composer-page .bootstrap-select > .dropdown-toggle .bs-caret { align-items: center; color: var(--co-purple); display: inline-flex; margin-left: 8px; }
    .warmup-composer-page .bootstrap-select.show,
    .warmup-composer-page .bootstrap-select.open { position: relative; z-index: 1120; }
    .warmup-composer-page .bootstrap-select > .dropdown-menu:not(.inner) {
        background: var(--co-surface);
        border: 1px solid var(--co-border);
        border-radius: 12px !important;
        box-shadow: 0 16px 36px color-mix(in srgb, var(--co-ink) 19%, transparent);
        color: var(--co-ink);
        max-width: min(calc(100vw - 24px), 620px);
        min-width: 100%;
        overflow: hidden;
        padding: 6px !important;
        z-index: 1125 !important;
    }
    html[data-command-theme] body.command-os-shell .warmup-composer-page .bootstrap-select > .dropdown-menu:not(.inner) {
        border-radius: 12px !important;
        padding: 6px !important;
        z-index: 1125 !important;
    }
    .warmup-composer-page .bootstrap-select .dropdown-menu.inner {
        background: transparent !important;
        border: 0 !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        color: inherit;
        max-width: none;
        animation: none !important;
        margin: 0;
        padding: 0 !important;
        z-index: auto !important;
    }
    html[data-command-theme] body.command-os-shell .warmup-composer-page .bootstrap-select .dropdown-menu.inner {
        animation: none !important;
        background: transparent !important;
        border: 0 !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        padding: 0 !important;
        z-index: auto !important;
    }
    .warmup-composer-page .bootstrap-select .dropdown-menu li a {
        align-items: center;
        border-radius: 7px;
        color: var(--co-ink);
        display: flex;
        font-size: 12px;
        line-height: 1.35;
        min-height: 34px;
        padding: 7px 10px;
        white-space: normal;
    }
    .warmup-composer-page .bootstrap-select .dropdown-menu li a:hover,
    .warmup-composer-page .bootstrap-select .dropdown-menu li.selected a,
    .warmup-composer-page .bootstrap-select .dropdown-menu li.active a { background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); color: var(--co-purple); }
    .warmup-composer-page .bootstrap-select .bs-searchbox { padding: 2px 2px 7px; }
    .warmup-composer-page .bootstrap-select .bs-searchbox .form-control { background: var(--co-surface-muted); border: 1px solid var(--co-border); border-radius: 8px; font-size: 12px; min-height: 36px; }
    .warmup-composer-page .bootstrap-select .bs-actionsbox { padding: 2px 2px 7px; }
    .warmup-composer-page .bootstrap-select .bs-actionsbox .btn-group { display: flex; gap: 6px; width: 100%; }
    .warmup-composer-page .bootstrap-select .bs-actionsbox .btn { background: color-mix(in srgb, var(--co-purple) 7%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 22%, var(--co-border)); border-radius: 7px !important; color: var(--co-purple); flex: 1 1 0; font-size: 10px; font-weight: 760; min-height: 31px; }
    .warmup-composer-page .input-group { align-items: center; gap: 7px; }
    .warmup-composer-page .input-group > .bootstrap-select.form-control { min-height: 0; }
    .warmup-composer-page .campaign-header-library .input-group { gap: 7px; }
    .warmup-composer-page .input-group-append { align-items: center; display: flex; gap: 6px; }
    .warmup-composer-page .input-group-append .btn,
    .warmup-composer-page .campaign-icon-button,
    .warmup-composer-page #add-saved-email { border-radius: 9px; height: 40px; width: 40px; }
    .warmup-composer-page .btn { align-items: center; border-radius: 9px; display: inline-flex; font-size: 11px; font-weight: 760; gap: 7px; justify-content: center; line-height: 1.2; min-height: 38px; transition: background-color .16s ease, border-color .16s ease, box-shadow .16s ease, color .16s ease, transform .16s ease; }
    .warmup-composer-page .btn:focus-visible { box-shadow: 0 0 0 3px color-mix(in srgb, var(--co-purple) 15%, transparent); outline: 0; }
    .warmup-composer-page .btn:not(:disabled):hover { transform: translateY(-1px); }
    .warmup-composer-page .btn:disabled { cursor: not-allowed; opacity: .52; transform: none; }
    .warmup-composer-page .btn-link { align-items: center; background: color-mix(in srgb, var(--co-purple) 7%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 18%, var(--co-border)); border-radius: 8px; color: var(--co-purple); display: inline-flex; height: 28px; justify-content: center; margin: 0 0 0 4px; min-height: 28px; padding: 0; text-decoration: none; vertical-align: middle; width: 28px; }
    .warmup-composer-page .btn-link:hover { background: color-mix(in srgb, var(--co-purple) 13%, var(--co-surface)); color: var(--co-purple); }
    .warmup-composer-page .campaign-icon-button { box-shadow: 0 2px 7px color-mix(in srgb, var(--co-ink) 8%, transparent); }
    .warmup-composer-page #mailer-header-shuffle,
    .warmup-composer-page #mailer-insert-open-pixel,
    .warmup-composer-page #mailer-body-preview-open,
    .warmup-composer-page #reload-send-options { height: 29px; min-height: 29px; width: 29px; }
    .warmup-composer-page .mailer-ip-selector { background: linear-gradient(145deg, color-mix(in srgb, var(--co-purple) 4%, var(--co-surface)), var(--co-surface)); border-radius: 14px; box-shadow: inset 0 1px 0 rgb(255 255 255 / 65%); padding: 13px; }
    .warmup-composer-page .mailer-ip-selector select { height: 300px; min-height: 300px; padding: 8px; }
    .warmup-composer-page .mailer-ip-selector select option { border-radius: 5px; padding: 5px 6px; }
    .warmup-composer-page .mailer-ip-selector select option:checked { background: color-mix(in srgb, var(--co-purple) 16%, var(--co-surface)); color: var(--co-purple); }
    .warmup-composer-page .mailer-ip-selector-actions { gap: 7px; }
    .warmup-composer-page .mailer-ip-selector-actions .btn { background: var(--co-surface); border-color: var(--co-border); box-shadow: 0 2px 6px color-mix(in srgb, var(--co-ink) 7%, transparent); color: var(--co-purple); height: 36px; min-height: 36px; min-width: 38px; }
    .warmup-composer-page .warmup-composer-save { box-shadow: 0 6px 16px color-mix(in srgb, var(--co-purple) 25%, transparent); font-size: 12px; min-height: 42px; }
    .warmup-composer-page .warmup-composer-cancel { min-height: 40px; }
    .warmup-composer-page dialog { margin: auto; max-height: min(86vh, 760px); }
    .warmup-composer-page .mailer-preview-dialog { border: 1px solid var(--co-border); display: none; height: min(82vh, 760px); max-height: 86vh; max-width: min(1120px, calc(100vw - 28px)); overflow: hidden; width: min(1120px, calc(100vw - 28px)); }
    .warmup-composer-page .mailer-preview-dialog[open] { display: flex; flex-direction: column; }
    .warmup-composer-page .mailer-preview-header { background: linear-gradient(105deg, color-mix(in srgb, var(--co-purple) 7%, var(--co-surface)), var(--co-surface)); border-bottom: 1px solid var(--co-border); flex: 0 0 auto; min-height: 60px; padding: 12px 16px; }
    .warmup-composer-page .mailer-preview-header h4,
    .warmup-composer-page #mailer-tags-title { color: var(--co-ink); font-size: 15px; font-weight: 820; letter-spacing: -.02em; }
    .warmup-composer-page .mailer-preview-header .btn { background: color-mix(in srgb, var(--co-purple) 7%, var(--co-surface)); border: 1px solid var(--co-border); color: var(--co-ink); height: 34px; min-height: 34px; width: 36px; }
    .warmup-composer-page .mailer-preview-dialog iframe { flex: 1 1 auto; height: auto; min-height: 0; }
    .warmup-composer-page .mailer-tags-dialog { max-width: min(1140px, calc(100vw - 28px)); overflow: auto; padding: 0; width: min(1140px, calc(100vw - 28px)); }
    .warmup-composer-page .mailer-tags-dialog > .p-3 { padding: clamp(16px, 3vw, 28px) !important; }
    .warmup-composer-page .mailer-tags-dialog h4 { color: var(--co-ink); font-size: 12px; font-weight: 800; margin: 18px 0 8px; }
    .warmup-composer-page .mailer-tags-dialog p { color: var(--co-muted); font-size: 11px; line-height: 1.65; }
    .warmup-composer-page .mailer-tags-dialog code { background: color-mix(in srgb, var(--co-purple) 9%, var(--co-surface)); border: 1px solid color-mix(in srgb, var(--co-purple) 16%, var(--co-border)); border-radius: 5px; color: var(--co-purple); padding: 2px 4px; white-space: normal; }
    .warmup-composer-page .mailer-tags-dialog #mailer-tags-close { background: var(--co-surface); border: 1px solid var(--co-border); color: var(--co-ink); min-height: 34px; }
    html[data-command-theme='dark'] .warmup-composer-page .form-control,
    html[data-command-theme='dark'] .warmup-composer-page .bootstrap-select > .dropdown-toggle {
        background-color: color-mix(in srgb, var(--co-surface-muted) 54%, var(--co-surface)) !important;
        color: #e2e8f0 !important;
        border-color: rgba(139, 92, 246, 0.28) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .form-control:focus,
    html[data-command-theme='dark'] .warmup-composer-page .bootstrap-select > .dropdown-toggle:focus {
        background-color: var(--co-surface) !important;
        border-color: #8b5cf6 !important;
        box-shadow: 0 0 0 3px rgba(139, 92, 246, 0.25) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page textarea.form-control,
    html[data-command-theme='dark'] .warmup-composer-page textarea#mailer-header,
    html[data-command-theme='dark'] .warmup-composer-page textarea#mailer-body,
    html[data-command-theme='dark'] .warmup-composer-page textarea#warmup-seed-accounts,
    html[data-command-theme='dark'] .warmup-composer-page textarea#email-test-addresses {
        background: #090d1e !important;
        color: #f1f5f9 !important;
        border: 1px solid rgba(139, 92, 246, 0.3) !important;
        box-shadow: inset 0 2px 4px rgba(0, 0, 0, 0.45) !important;
        font-family: var(--co-font-mono, ui-monospace, SFMono-Regular, Consolas, monospace) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .mailer-ip-selector {
        background: linear-gradient(145deg, rgba(139, 92, 246, 0.05), rgba(15, 23, 42, 0.6)) !important;
        border-color: rgba(139, 92, 246, 0.25) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .mailer-ip-selector select {
        background: #090d1e !important;
        color: #e2e8f0 !important;
        border-color: rgba(139, 92, 246, 0.3) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .mailer-ip-selector select option:checked {
        background: rgba(139, 92, 246, 0.35) !important;
        color: #ffffff !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .mailer-ip-selector-actions .btn {
        background: #1e1b4b !important;
        border-color: rgba(139, 92, 246, 0.4) !important;
        color: #c4b5fd !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .mailer-ip-selector-actions .btn:hover {
        background: #8b5cf6 !important;
        border-color: #8b5cf6 !important;
        color: #ffffff !important;
    }

    /* Ace Code Editor Dark Mode */
    html[data-command-theme='dark'] .warmup-composer-page .mailer-ace-editor,
    html[data-command-theme='dark'] .warmup-composer-page .ace_editor,
    html[data-command-theme='dark'] .warmup-composer-page .ace-github {
        background-color: #090d1e !important;
        color: #f1f5f9 !important;
        border: 1px solid rgba(139, 92, 246, 0.35) !important;
        border-radius: 9px !important;
        box-shadow: inset 0 2px 6px rgba(0, 0, 0, 0.5) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_gutter {
        background: #0d1527 !important;
        color: #64748b !important;
        border-right: 1px solid rgba(139, 92, 246, 0.15) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_scroller,
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_content {
        background-color: #090d1e !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_cursor {
        color: #a78bfa !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_marker-layer .ace_selection {
        background: rgba(139, 92, 246, 0.38) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_marker-layer .ace_active-line {
        background: rgba(139, 92, 246, 0.08) !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_keyword,
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_meta {
        color: #c084fc !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_string {
        color: #38bdf8 !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_constant.ace_numeric {
        color: #fb923c !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_variable {
        color: #a78bfa !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_comment {
        color: #64748b !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_tag {
        color: #f43f5e !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_attribute-name {
        color: #38bdf8 !important;
    }
    html[data-command-theme='dark'] .warmup-composer-page .ace-github .ace_heading {
        color: #818cf8 !important;
    }
    @media (max-width: 1050px) {
        .warmup-composer-page .form-row.align-items-start > [class*="col-"] { flex: 0 0 100%; max-width: 100%; }
    }
    @media (max-width: 767.98px) {
        .warmup-composer-page > .warmup-composer-header { align-items: flex-start; flex-direction: column; padding: 14px; }
        .warmup-composer-page .block-options { flex: 1 1 auto; flex-wrap: wrap; justify-content: flex-start; width: 100%; }
        .warmup-composer-page > .block-content { padding: 12px; }
        .warmup-composer-section-nav { gap: 6px; grid-template-columns: minmax(0, 1fr); margin-bottom: 12px; }
        .warmup-composer-section-nav a { gap: 8px; min-height: 48px; padding: 7px 9px; }
        .warmup-composer-step-number { border-radius: 8px; flex-basis: 27px; height: 27px; font-size: 8px; }
        .warmup-composer-step-copy strong { font-size: 10px; }
        .warmup-composer-step-copy small { font-size: 8px; }
        .warmup-composer-section-nav a > i { display: block; }
        .warmup-composer-panel { padding: 11px 10px 5px; }
        .warmup-composer-panel-heading { margin: -11px -10px 11px; padding: 8px 10px; }
        .warmup-composer-page [data-campaign-placeholder-editor] > .block-header { align-items: flex-start; }
        .warmup-composer-page [data-campaign-placeholder-editor] .campaign-placeholder-heading { flex: 1 1 100%; }
        .warmup-composer-page .campaign-placeholder-toolbar { justify-content: flex-start; width: 100%; }
        .warmup-composer-page .campaign-placeholder-toolbar .campaign-mode-label { font-size: 8px; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table { min-width: 510px; }
        .warmup-composer-page .form-row > [class*="col-"] { min-width: 0; }
        .warmup-composer-page .form-row .form-group.col-sm-2 { flex: 0 0 50%; max-width: 50%; }
        .warmup-composer-page .form-row .form-group.col-sm-8 { flex: 0 0 100%; max-width: 100%; }
        .warmup-composer-page .form-row .form-group.col-sm-12 { flex-basis: 100%; max-width: 100%; }
        .warmup-composer-page .mailer-ip-selector select { min-height: 300px; }
        .warmup-composer-page .mailer-ip-selector-actions { flex-direction: row; padding: 8px 0; }
        .warmup-composer-page .mailer-ip-selector select { height: 300px; min-height: 300px; }
        .warmup-composer-page .input-group-append .btn,
        .warmup-composer-page .campaign-icon-button,
        .warmup-composer-page #add-saved-email { height: 38px; width: 38px; }
        .warmup-composer-page .mailer-tags-dialog .row > [class*="col-"] { flex: 0 0 100%; max-width: 100%; }
        .warmup-composer-page textarea[name="header"], .warmup-composer-page textarea[name="html_body"] { min-height: 190px; }
    }
    @media (max-width: 575.98px) {
        .warmup-composer-page [data-campaign-placeholder-editor] .table-responsive { overflow: visible; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table { display: block; min-width: 0; width: 100%; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table thead { display: none; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody { display: grid; gap: 9px; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody tr { display: grid; grid-template-columns: minmax(0, 1fr) minmax(90px, .55fr); gap: 9px; padding: 10px; border: 1px solid var(--co-border); border-radius: 10px; background: var(--co-surface); }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td { display: flex; flex-direction: column; gap: 5px; min-width: 0; padding: 0; border: 0 !important; background: transparent !important; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td::before { color: var(--co-muted); content: attr(data-label); font-size: 8px; font-weight: 800; letter-spacing: .045em; text-transform: uppercase; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td:first-child { grid-column: 1 / -1; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td:last-child { align-items: flex-end; justify-content: flex-end; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td:last-child::before { align-self: flex-start; }
        .warmup-composer-page [data-campaign-placeholder-editor] .table tbody td [data-placeholder-remove] { width: 38px; }
        .warmup-composer-page .campaign-placeholder-toolbar { gap: 6px; }
        .warmup-composer-page .campaign-placeholder-toolbar .campaign-mode-toggle { flex: 1 1 auto; justify-content: center; }
        .warmup-composer-page .campaign-placeholder-toolbar [data-placeholder-add] { flex: 1 1 100%; }
    }
    @media (max-width: 390px) {
        .warmup-composer-section-nav { gap: 5px; }
        .warmup-composer-section-nav a { align-items: center; flex-direction: row; min-height: 46px; }
        .warmup-composer-step-copy strong { font-size: 10px; }
        .warmup-composer-step-copy small { display: block; }
    }
    @media (prefers-reduced-motion: reduce) {
        .warmup-composer-shell *, .warmup-composer-shell *::before, .warmup-composer-shell *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; animation-duration: .01ms !important; }
    }
    @media (max-width: 767.98px) { .mailer-ip-selector-actions { flex-direction: row; padding: .5rem 0; } }
</style>
@endpush

@push('scripts')
<script src="{{ asset('console-assets/vendor/ace/ace.js') }}"></script>
<script src="{{ asset('console-assets/vendor/ace/ext-language_tools.js') }}"></script>
<script src="{{ asset('alphalink/campaign-header-library.js') }}" defer></script>
<script>
(() => {
    const root = document.getElementById('mailer-composer');
    const form = document.getElementById('mailer-draft-form');
    if (!root || !form) return;
    const isDrop = root.dataset.kind === 'drop';
    let submissionPending = false;
    const freshUuid = () => {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        const bytes = new Uint8Array(16);
        if (window.crypto?.getRandomValues) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let index = 0; index < bytes.length; index++) bytes[index] = Math.floor(Math.random() * 256);
        }
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    };
    form.addEventListener('submit', event => {
        if (submissionPending) {
            event.preventDefault();
            return;
        }
        submissionPending = true;
        const draftKey = form.querySelector('[name="idempotency_key"]');
        if (draftKey) draftKey.value = freshUuid();
        if (!isDrop && document.getElementById('warmup-submission-intent')?.value === 'create_send') {
            const sendKey = document.getElementById('warmup-send-idempotency-key');
            if (sendKey) sendKey.value = freshUuid();
        }
        const submitter = event.submitter || document.getElementById('save-mailer-draft');
        if (submitter) {
            submitter.dataset.originalMarkup ||= submitter.innerHTML;
            submitter.disabled = true;
            submitter.setAttribute('aria-busy', 'true');
            submitter.innerHTML = `<i class="fas fa-spinner fa-spin mr-1" aria-hidden="true"></i>${document.getElementById('warmup-submission-intent')?.value === 'create_send' ? 'SAVING & QUEUING…' : 'SAVING…'}`;
        }
    });
    window.addEventListener('pageshow', () => {
        submissionPending = false;
        const submitter = document.getElementById('save-mailer-draft');
        if (submitter) {
            submitter.disabled = false;
            submitter.removeAttribute('aria-busy');
            if (submitter.dataset.originalMarkup) submitter.innerHTML = submitter.dataset.originalMarkup;
        }
    });
    const byId = id => document.getElementById(id);
    form.addEventListener('invalid', () => {
        if (byId('warmup-submission-intent')) byId('warmup-submission-intent').value = 'save';
    }, true);
    const multiValues = element => Array.from(element?.selectedOptions || []).map(option => String(option.value));
    const pmtaAdminLink = document.querySelector('[data-pmta-admin-link]');
    const pmtaAdminBaseUrl = pmtaAdminLink?.getAttribute('href');
    const pmtaPanelLink = document.querySelector('[data-pmta-panel-link]');
    let pmtaPanelTargets = {};
    try {
        pmtaPanelTargets = JSON.parse(pmtaPanelLink?.dataset.pmtaPanelTargets || '{}');
    } catch (_) {
        pmtaPanelTargets = {};
    }
    const syncPmtaAdminUrl = () => {
        if (!pmtaAdminLink || !pmtaAdminBaseUrl) return;
        const url = new URL(pmtaAdminBaseUrl, window.location.href);
        Array.from(url.searchParams.keys())
            .filter(key => key === 'server_ids' || key.startsWith('server_ids['))
            .forEach(key => url.searchParams.delete(key));
        multiValues(byId('send-servers')).forEach(id => url.searchParams.append('server_ids[]', id));
        pmtaAdminLink.href = url.toString();
    };
    const syncPmtaPanelUrls = () => {
        if (!pmtaPanelLink) return;
        const urls = multiValues(byId('send-servers'))
            .map(id => pmtaPanelTargets[id])
            .filter(url => typeof url === 'string' && url.length > 0);
        pmtaPanelLink.href = urls[0] || '#';
        pmtaPanelLink.dataset.selectedPanelUrls = JSON.stringify(urls);
    };
    const openPmtaAdmin = () => {
        if (!pmtaAdminLink || multiValues(byId('send-servers')).length === 0) return;
        syncPmtaAdminUrl();
        window.open(pmtaAdminLink.href, '_blank', 'noopener,noreferrer');
    };
    const openPmtaPanels = () => {
        syncPmtaPanelUrls();
        const urls = JSON.parse(pmtaPanelLink?.dataset.selectedPanelUrls || '[]');
        urls.forEach(url => window.open(url, '_blank', 'noopener,noreferrer'));
    };
    pmtaAdminLink?.addEventListener('click', event => {
        event.preventDefault();
        openPmtaAdmin();
    });
    pmtaPanelLink?.addEventListener('click', event => {
        event.preventDefault();
        openPmtaPanels();
    });
    if (window.ace) {
        const aceBase = @json(asset('console-assets/vendor/ace'));
        window.ace.config.set('basePath', aceBase);
        window.ace.config.set('modePath', `${aceBase}/`);
        window.ace.config.set('themePath', `${aceBase}/`);
    }
    const createMailerEditor = (editorId, sourceId, mode, lines) => {
        const element = byId(editorId);
        const source = byId(sourceId);
        if (!window.ace || !element || !source) return null;
        const editor = window.ace.edit(element);
        editor.setTheme('ace/theme/github');
        editor.session.setMode(`ace/mode/${mode}`);
        editor.setAutoScrollEditorIntoView(false);
        editor.setShowPrintMargin(false);
        editor.$blockScrolling = Infinity;
        editor.setFontSize(13);
        editor.setOptions({
            minLines: lines,
            maxLines: lines,
            enableBasicAutocompletion: true,
            enableSnippets: mode === 'html',
            enableLiveAutocompletion: true,
            indentedSoftWrap: false,
            wrap: true,
            showGutter: false,
        });
        editor.session.setValue(source.value, -1);
        editor.on('change', () => { source.value = editor.session.getValue(); });
        source.addEventListener('input', () => {
            if (editor.getValue() !== source.value) editor.session.setValue(source.value, -1);
        });
        element.style.height = `${lines * 16}px`;
        element.style.display = 'block';
        source.hidden = true;
        return editor;
    };
    const headerEditor = createMailerEditor('mailer-header-editor', 'mailer-header', 'text', 30);
    const bodyEditor = createMailerEditor('mailer-body-editor', 'mailer-body', 'html', 30);
    const readEditor = (editor, source) => editor?.getValue() ?? source?.value ?? '';
    form.addEventListener('submit', () => {
        if (headerEditor) byId('mailer-header').value = headerEditor.getValue();
        if (bodyEditor) byId('mailer-body').value = bodyEditor.getValue();
    });
    form.addEventListener('reset', () => window.setTimeout(() => {
        if (headerEditor) headerEditor.session.setValue(byId('mailer-header').value, -1);
        if (bodyEditor) bodyEditor.session.setValue(byId('mailer-body').value, -1);
        syncSelectedSeedAccounts();
    }, 0));
    const syncSelectedSeedAccounts = async () => {
        const seedSelect = byId('warmup-seeds');
        const inboxPreview = byId('warmup-seed-accounts');
        const seedTotal = byId('warmup-seed-total');
        const inboxStatus = byId('warmup-seed-inbox-status');
        if (!seedSelect || !inboxPreview || !seedTotal || !inboxStatus) return;

        const selectedOptions = Array.from(seedSelect.selectedOptions || []);
        const selectedIds = selectedOptions.map(option => String(option.value)).filter(Boolean);
        const total = selectedOptions.reduce((sum, option) => sum + Number(option.dataset.count || 0), 0);
        seedTotal.textContent = `${total.toLocaleString()} seeds`;

        const requestId = (syncSelectedSeedAccounts.requestId || 0) + 1;
        syncSelectedSeedAccounts.requestId = requestId;
        if (selectedIds.length === 0) {
            inboxPreview.value = '';
            inboxStatus.textContent = 'Select seed lists to display their inbox addresses here.';
            return;
        }

        inboxStatus.textContent = `Loading inboxes from ${selectedIds.length.toLocaleString()} selected seed list(s)…`;
        const params = new URLSearchParams();
        selectedIds.forEach(id => params.append('ids[]', id));
        try {
            const response = await fetch(`${root.dataset.seedLoadUrl}?${params.toString()}`, {
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('Seed inbox request failed.');
            const emails = await response.json();
            if (requestId !== syncSelectedSeedAccounts.requestId) return;
            if (!Array.isArray(emails)) throw new Error('Seed inbox response was invalid.');

            const uniqueEmails = [...new Set(emails.map(email => String(email).trim()).filter(Boolean))];
            inboxPreview.value = uniqueEmails.join('\n');
            inboxStatus.textContent = `${uniqueEmails.length.toLocaleString()} unique inbox address(es) loaded from the selected seed lists.`;
        } catch (_) {
            if (requestId !== syncSelectedSeedAccounts.requestId) return;
            inboxPreview.value = '';
            inboxStatus.textContent = 'Could not load inboxes for the selected seed lists. Refresh the page and try again.';
        }
    };
    byId('warmup-seeds')?.addEventListener('change', syncSelectedSeedAccounts);
    const selectedSegmentValues = () => new Set(Array.from(byId('drop-segments')?.querySelectorAll('.drop-segment-option:checked') || []).map(input => String(input.value)));
    const syncSegmentCount = () => {
        const selected = Array.from(byId('drop-segments')?.querySelectorAll('.drop-segment-option:checked') || []);
        const recipients = selected.reduce((total, input) => total + Number(input.dataset.recipientCount || 0), 0);
        const count = byId('drop-list-selection-count');
        if (count) count.textContent = `${selected.length} List(s), ${recipients.toLocaleString()} Email(s) Selected`;
    };
    let latestSegments = [];
    const renderSegments = (rows, selected = selectedSegmentValues()) => {
        const container = byId('drop-segments');
        if (!container) return;
        container.replaceChildren();
        latestSegments = rows;
        if (!rows.length) {
            const empty = document.createElement('p');
            empty.className = 'text-muted mb-0';
            empty.textContent = 'No matching action lists are available.';
            container.append(empty);
            syncSegmentCount();
            return;
        }
        const countryFilter = new Set(multiValues(byId('drop-country')).map(country => country.toUpperCase()));
        const emailTypeFilter = new Set(multiValues(byId('drop-filter')));
        rows.forEach((row, index) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'custom-control custom-checkbox mb-1';
            wrapper.hidden = (countryFilter.size > 0 && !countryFilter.has(String(row.country || '').toUpperCase()))
                || (emailTypeFilter.size > 0 && !emailTypeFilter.has(String(row.email_type)));
            const input = document.createElement('input');
            input.className = 'custom-control-input drop-segment-option';
            input.type = 'checkbox';
            input.name = 'send_setup[audience_segments][]';
            input.value = String(row.id);
            input.id = `drop-segment-${index}`;
            input.dataset.country = String(row.country || '').toUpperCase();
            input.dataset.recipientCount = String(row.recipient_count || 0);
            input.checked = selected.has(String(row.id));
            const label = document.createElement('label');
            label.className = 'custom-control-label';
            label.htmlFor = input.id;
            label.textContent = `${row.name} — ${String(row.email_type).toUpperCase()} — ${row.country} · ${Number(row.recipient_count).toLocaleString()}`;
            wrapper.append(input, label);
            container.append(wrapper);
        });
        syncSegmentCount();
    };
    const selectFill = (element, rows, getValue, getLabel, selected = []) => {
        if (!element) return;
        const previous = new Set(selected.length ? selected.map(String) : multiValues(element));
        const first = element.options[0];
        const blank = first && first.value === '' ? first.cloneNode(true) : null;
        element.replaceChildren();
        if (blank) element.add(blank);
        for (const row of rows || []) {
            const option = new Option(getLabel(row), String(getValue(row)));
            option.selected = previous.has(String(option.value));
            if (row.server_id !== undefined) option.dataset.serverId = String(row.server_id);
            element.add(option);
        }
        if (window.jQuery?.fn?.selectpicker && element.classList.contains('selectpicker')) window.jQuery(element).selectpicker('refresh');
        if (element.id === 'send-servers') {
            syncPmtaAdminUrl();
            syncPmtaPanelUrls();
        }
    };
    const renderIpChoices = rows => {
        const values = byId('send-ips');
        const available = byId('available-send-ips');
        const selected = byId('selected-send-ips');
        if (!values || !available || !selected) return;
        const selectedIds = new Set(multiValues(values));
        values.replaceChildren();
        available.replaceChildren();
        selected.replaceChildren();
        (rows || []).forEach(row => {
            const id = String(row.id);
            const route = byId('send-route')?.value || 'ip';
            const label = route === 'domain'
                ? `${row.domain || row.dns} | ${row.ip} | ${row.server_name || `server ${row.server_id}`}`
                : `${row.ip} | ${String(row.type).toUpperCase()} | ${row.dns || 'no DNS'} — server ${row.server_id}`;
            const isSelected = selectedIds.has(id);
            const storedOption = new Option(label, id, false, isSelected);
            storedOption.dataset.serverId = String(row.server_id);
            values.add(storedOption);
            const visibleOption = new Option(label, id);
            visibleOption.dataset.serverId = String(row.server_id);
            (isSelected ? selected : available).add(visibleOption);
        });
        const count = byId('selected-send-ips-count');
        if (count) count.textContent = String(selected.options.length);
        const availCount = byId('available-send-ips-count');
        if (availCount) availCount.textContent = String(available.options.length);
        const empty = byId('send-ips-empty');
        if (empty) empty.hidden = (rows || []).length > 0;
    };
    const syncSelectedIpValues = () => {
        const selected = byId('selected-send-ips');
        const values = byId('send-ips');
        if (!selected || !values) return;
        const selectedIds = new Set(Array.from(selected.options).map(option => String(option.value)));
        Array.from(values.options).forEach(option => { option.selected = selectedIds.has(String(option.value)); });
        const count = byId('selected-send-ips-count');
        if (count) count.textContent = String(selected.options.length);
        const availCount = byId('available-send-ips-count');
        const available = byId('available-send-ips');
        if (availCount && available) availCount.textContent = String(available.options.length);
    };
    const moveIpOptions = (sourceId, targetId, moveAll = false) => {
        const source = byId(sourceId);
        const target = byId(targetId);
        if (!source || !target) return;
        const moving = moveAll ? Array.from(source.options) : Array.from(source.selectedOptions);
        moving.forEach(option => {
            const moved = new Option(option.textContent, option.value);
            moved.dataset.serverId = option.dataset.serverId || '';
            target.add(moved);
            option.remove();
        });
        syncSelectedIpValues();
    };
    const refresh = async (announce = false) => {
        const reloadButton = byId('reload-send-options');
        const reloadIcon = reloadButton?.querySelector('i');
        if (announce && reloadButton) {
            reloadButton.disabled = true;
            reloadButton.setAttribute('aria-busy', 'true');
            reloadIcon?.classList.add('fa-spin');
        }
        const params = new URLSearchParams();
        const sponsor = byId('drop-sponsor');
        const isp = byId('drop-isp');
        if (sponsor?.value) params.set('sponsor_id', sponsor.value);
        if (isp?.value) params.set('isp_id', isp.value);
        const route = byId('send-route')?.value || 'ip';
        params.set('route', route);
        params.set('ip_type', byId('send-ip-type')?.value || 'all');
        multiValues(byId('send-servers')).forEach(id => params.append('server_ids[]', id));
        try {
            const response = await fetch(`${root.dataset.optionsUrl}?${params}`, {headers: {'Accept': 'application/json'}, credentials: 'same-origin'});
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = (await response.json()).data;
            if (isDrop) {
                const countrySelect = byId('drop-offer-country');
                if (countrySelect) {
                    const current = countrySelect.value;
                    const countries = Array.from(new Set((data.offers || []).flatMap(row => row.geo_target || []).map(code => String(code).toUpperCase()))).sort();
                    countrySelect.replaceChildren(new Option('ALL', 'ALL'));
                    countries.forEach(code => countrySelect.add(new Option(code, code)));
                    countrySelect.value = countries.includes(current) ? current : 'ALL';
                    if (window.jQuery?.fn?.selectpicker) window.jQuery(countrySelect).selectpicker('refresh');
                }
                const listCountrySelect = byId('drop-country');
                if (listCountrySelect) {
                    const current = new Set(multiValues(listCountrySelect).map(code => code.toUpperCase()));
                    const countries = Array.from(new Set((data.segments || []).map(row => String(row.country || '').toUpperCase()).filter(Boolean))).sort();
                    listCountrySelect.replaceChildren();
                    countries.forEach(code => {
                        const option = new Option(code, code);
                        option.selected = current.has(code);
                        listCountrySelect.add(option);
                    });
                    if (window.jQuery?.fn?.selectpicker) window.jQuery(listCountrySelect).selectpicker('refresh');
                }
                const selectedOfferCountry = String(countrySelect?.value || 'ALL').toUpperCase();
                const visibleOffers = (data.offers || []).filter(row => selectedOfferCountry === 'ALL' || (row.geo_target || []).map(code => String(code).toUpperCase()).includes(selectedOfferCountry));
                selectFill(byId('drop-offer'), visibleOffers, row => row.id, row => `(${row.offer_id}) ${row.name} — ${row.vertical}`);
                selectFill(byId('drop-isp'), data.isps || [], row => row.id, row => row.name);
                renderSegments(data.segments || []);
                const offer = visibleOffers.find(row => String(row.id) === String(byId('drop-offer')?.value));
                const assets = offer?.assets || [];
                selectFill(byId('drop-from'), assets.filter(row => row.type === 'from'), row => row.id, row => row.value, multiValues(byId('drop-from')));
                selectFill(byId('drop-subject-values'), assets.filter(row => row.type === 'subject'), row => row.id, row => row.value, multiValues(byId('drop-subject-values')));
                const creative = byId('drop-creative');
                const selectedCreative = creative?.value;
                selectFill(creative, assets.filter(row => row.type === 'creative'), row => row.id, row => row.value, selectedCreative ? [selectedCreative] : []);
            }
            selectFill(byId('send-servers'), data.servers || [], row => row.id, row => `${row.name} | ${row.ip}`, multiValues(byId('send-servers')));
            renderIpChoices(data.ips || []);
            const domain = byId('mailer-domain');
            if (domain) {
                const current = domain.value;
                selectFill(domain, data.campaign_domains || [], row => row.value, row => `${row.name}${row.id ?? ''} - ${row.dns}`, current ? [current] : []);
            }
            const negative = byId('mailer-negative');
            if (negative) {
                const current = negative.value;
                selectFill(negative, data.negatives || [], row => row.id, row => row.name, current ? [current] : []);
            }
            if (announce) window.AlphaLinkToast?.show('Servers and routes refreshed.', 'success');
        } catch (error) {
            if (announce) window.AlphaLinkToast?.show(`Servers and routes could not be refreshed${error?.message ? ` (${error.message})` : ''}.`, 'danger');
        } finally {
            if (announce && reloadButton) {
                reloadButton.disabled = false;
                reloadButton.removeAttribute('aria-busy');
                reloadIcon?.classList.remove('fa-spin');
            }
        }
    };
    [byId('drop-offer-country'), byId('drop-isp'), byId('drop-country'), byId('send-route'), byId('send-ip-type')]
        .filter(Boolean).forEach(element => element.addEventListener('change', refresh));
    byId('drop-sponsor')?.addEventListener('change', () => {
        const country = byId('drop-offer-country');
        if (country) { country.value = 'ALL'; if (window.jQuery?.fn?.selectpicker) window.jQuery(country).selectpicker('refresh'); }
        refresh();
    });
    byId('drop-offer')?.addEventListener('change', () => {
        ['drop-from', 'drop-subject-values', 'drop-creative'].forEach(id => {
            const element = byId(id);
            if (!element) return;
            Array.from(element.options).forEach(option => { option.selected = false; });
            if (window.jQuery?.fn?.selectpicker && element.classList.contains('selectpicker')) window.jQuery(element).selectpicker('refresh');
        });
        refresh();
    });
    byId('reload-send-options')?.addEventListener('click', () => { void refresh(true); });
    byId('send-servers')?.addEventListener('change', () => {
        syncPmtaAdminUrl();
        syncPmtaPanelUrls();
        refresh();
    });
    byId('mailer-ip-add')?.addEventListener('click', () => moveIpOptions('available-send-ips', 'selected-send-ips'));
    byId('mailer-ip-add-all')?.addEventListener('click', () => moveIpOptions('available-send-ips', 'selected-send-ips', true));
    byId('mailer-ip-remove')?.addEventListener('click', () => moveIpOptions('selected-send-ips', 'available-send-ips'));
    byId('mailer-ip-remove-all')?.addEventListener('click', () => moveIpOptions('selected-send-ips', 'available-send-ips', true));
    byId('available-send-ips')?.addEventListener('dblclick', () => moveIpOptions('available-send-ips', 'selected-send-ips'));
    byId('selected-send-ips')?.addEventListener('dblclick', () => moveIpOptions('selected-send-ips', 'available-send-ips'));

    const filterSelectOptions = (filterInput, selectElement) => {
        if (!filterInput || !selectElement) return;
        filterInput.addEventListener('input', () => {
            const query = filterInput.value.toLowerCase().trim();
            Array.from(selectElement.options).forEach(opt => {
                const match = !query || opt.textContent.toLowerCase().includes(query);
                opt.style.display = match ? '' : 'none';
            });
        });
    };
    filterSelectOptions(byId('available-send-ips-filter'), byId('available-send-ips'));
    filterSelectOptions(byId('selected-send-ips-filter'), byId('selected-send-ips'));

    byId('copy-available-ips')?.addEventListener('click', () => {
        const text = Array.from(byId('available-send-ips')?.options || []).map(o => o.textContent).join('\n');
        navigator.clipboard?.writeText(text);
    });
    byId('copy-selected-ips')?.addEventListener('click', () => {
        const text = Array.from(byId('selected-send-ips')?.options || []).map(o => o.textContent).join('\n');
        navigator.clipboard?.writeText(text);
    });

    byId('send-route')?.addEventListener('change', () => {
        const heading = byId('send-route-choice-heading');
        const route = byId('send-route')?.value || 'ip';
        const routeLabel = ({ip: 'IPs', vmta: 'VMTAs', smtp: 'SMTP routes', domain: 'Sending domains'})[route] || 'IPs';
        if (heading) {
            heading.textContent = routeLabel;
        }
        const availLabel = byId('available-send-ips-label');
        if (availLabel) availLabel.textContent = `Available ${routeLabel}`;
        const selLabel = byId('selected-send-ips-label');
        if (selLabel) selLabel.textContent = `Selected ${routeLabel}`;
        const routeFilterName = route === 'domain' ? 'sending domains' : routeLabel.toLowerCase();
        byId('available-send-ips-filter')?.setAttribute('placeholder', `Filter available ${routeFilterName}`);
        byId('available-send-ips-filter')?.setAttribute('aria-label', `Filter available ${routeFilterName}`);
        byId('selected-send-ips-filter')?.setAttribute('placeholder', `Filter selected ${routeFilterName}`);
        byId('selected-send-ips-filter')?.setAttribute('aria-label', `Filter selected ${routeFilterName}`);
        byId('available-send-ips')?.setAttribute('aria-label', `Available ${routeLabel}`);
        byId('selected-send-ips')?.setAttribute('aria-label', `Selected ${routeLabel}`);
        const emptyRoutes = byId('send-ips-empty');
        if (emptyRoutes) {
            emptyRoutes.lastChild.textContent = route === 'domain'
                ? 'No ready sending-domain assignments are available for the selected servers.'
                : 'No IPs or MTAs are available for the selected servers and route.';
        }
    });
    byId('drop-segments')?.addEventListener('change', syncSegmentCount);
    byId('refresh-drop-lists')?.addEventListener('click', refresh);
    byId('drop-filter')?.addEventListener('change', () => renderSegments(latestSegments));
    byId('select-drop-lists')?.addEventListener('click', () => {
        byId('drop-segments')?.querySelectorAll('.drop-segment-option').forEach(input => { if (!input.closest('[hidden]')) input.checked = true; });
        syncSegmentCount();
    });
    byId('clear-drop-lists')?.addEventListener('click', () => {
        byId('drop-segments')?.querySelectorAll('.drop-segment-option').forEach(input => { input.checked = false; });
        syncSegmentCount();
    });
    if (window.jQuery?.fn?.selectpicker) window.jQuery(form).find('.selectpicker').selectpicker();
    syncPmtaAdminUrl();
    syncPmtaPanelUrls();
    syncSelectedSeedAccounts();
    refresh();

    const appendSelectedSavedEmails = () => {
        const selected = multiValues(byId('saved-emails'));
        const textarea = byId('email-test-addresses');
        if (!textarea) return;
        const existing = new Set((textarea.value || '').split(/[\r\n,;]+/).map(value => value.trim().toLowerCase()).filter(Boolean));
        selected.forEach(value => { if (!existing.has(value.toLowerCase())) { textarea.value += `${textarea.value.trim() ? '\n' : ''}${value}`; existing.add(value.toLowerCase()); } });
    };
    const savedEmailSelect = byId('saved-emails');
    savedEmailSelect?.addEventListener('change', appendSelectedSavedEmails);
    if (window.jQuery && savedEmailSelect) window.jQuery(savedEmailSelect).on('changed.bs.select', appendSelectedSavedEmails);
    byId('add-saved-email')?.addEventListener('click', () => {
        const dialog = byId('campaign-test-address-dialog');
        const addressInput = byId('campaign-test-address-email');
        const currentAddress = (byId('email-test-addresses')?.value || '').split(/[\r\n,;]+/).map(value => value.trim()).find(value => value.includes('@')) || '';
        if (addressInput) addressInput.value = currentAddress;
        const error = byId('campaign-test-address-error');
        if (error) { error.hidden = true; error.textContent = ''; }
        dialog?.showModal();
        addressInput?.focus();
    });
    const testAddressDialog = byId('campaign-test-address-dialog');
    const testAddressForm = byId('campaign-test-address-form');
    testAddressDialog?.querySelectorAll('[data-test-address-close]').forEach(button => button.addEventListener('click', () => testAddressDialog.close()));
    testAddressForm?.addEventListener('submit', async event => {
        event.preventDefault();
        const email = (byId('campaign-test-address-email')?.value || '').trim().toLowerCase();
        const error = byId('campaign-test-address-error');
        const submitButton = byId('campaign-test-address-save');
        if (error) { error.hidden = true; error.textContent = ''; }
        if (!email) return;
        if (submitButton) { submitButton.disabled = true; submitButton.setAttribute('aria-busy', 'true'); }
        try {
            const csrfToken = form.querySelector('[name="_token"]')?.value || '';
            const response = await fetch(testAddressDialog.dataset.storeUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ email }),
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.errors?.email?.[0] || result.message || 'The Email Test address could not be saved.');
            const savedEmail = result.data.email;
            const existingOption = Array.from(savedEmailSelect?.options || []).find(option => option.value.toLowerCase() === savedEmail.toLowerCase());
            const option = existingOption || new Option(savedEmail, savedEmail, true, true);
            if (!existingOption) savedEmailSelect?.add(option);
            option.selected = true;
            if (window.jQuery?.fn?.selectpicker && savedEmailSelect) {
                window.jQuery(savedEmailSelect).selectpicker('refresh');
                window.jQuery(savedEmailSelect).selectpicker('val', multiValues(savedEmailSelect));
            }
            const textarea = byId('email-test-addresses');
            const current = new Set((textarea?.value || '').split(/[\r\n,;]+/).map(value => value.trim().toLowerCase()).filter(Boolean));
            if (textarea && !current.has(savedEmail.toLowerCase())) textarea.value += `${textarea.value.trim() ? '\n' : ''}${savedEmail}`;
            testAddressDialog.close();
            byId('campaign-test-address-email').value = '';
        } catch (requestError) {
            if (error) { error.textContent = requestError.message || 'The Email Test address could not be saved.'; error.hidden = false; }
        } finally {
            if (submitButton) { submitButton.disabled = false; submitButton.removeAttribute('aria-busy'); }
        }
    });
    byId('mailer-header-shuffle')?.addEventListener('click', () => {
        const header = byId('mailer-header');
        const lines = readEditor(headerEditor, header).split(/\r?\n/);
        const fields = lines.filter(line => line.trim() && !/^(MIME-version|Content-type|To|Date):/i.test(line));
        for (let i = fields.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [fields[i], fields[j]] = [fields[j], fields[i]]; }
        let index = 0;
        const shuffled = lines.map(line => /^(from|subject):/i.test(line.trim()) ? (fields[index++] || line) : line).join('\n');
        if (headerEditor) headerEditor.session.setValue(shuffled);
        else header.value = shuffled;
    });
    byId('mailer-insert-open-pixel')?.addEventListener('click', () => {
        const body = byId('mailer-body');
        const pixel = '<img src="[domain]/[rndUN_20]o[token]" width="1" height="1" style="display:block;">';
        if (bodyEditor) {
            bodyEditor.insert(pixel);
            bodyEditor.focus();
            return;
        }
        const start = body.selectionStart ?? body.value.length;
        const end = body.selectionEnd ?? start;
        body.setRangeText(pixel, start, end, 'end');
        body.focus();
    });
    const preview = byId('mailer-body-preview');
    byId('mailer-body-preview-open')?.addEventListener('click', () => {
        byId('mailer-body-preview-frame').srcdoc = readEditor(bodyEditor, byId('mailer-body'));
        preview.showModal();
    });
    byId('mailer-body-preview-close')?.addEventListener('click', () => preview.close());
    const tagsDialog = byId('mailer-tags-dialog');
    byId('mailer-tags-help')?.addEventListener('click', () => tagsDialog?.showModal());
    byId('mailer-tags-close')?.addEventListener('click', () => tagsDialog?.close());
    tagsDialog?.addEventListener('click', event => { if (event.target === tagsDialog) tagsDialog.close(); });
    document.querySelectorAll('[aria-disabled="true"]').forEach(element => element.addEventListener('click', event => event.preventDefault()));
    byId('clear-mailer-params')?.addEventListener('click', event => { event.preventDefault(); form.reset(); if (window.jQuery?.fn?.selectpicker) window.jQuery(form).find('.selectpicker').selectpicker('refresh'); refresh(); });
    document.querySelector('[data-save-draft]')?.addEventListener('click', event => { event.preventDefault(); form.requestSubmit(); });
    const appendWarmupTestValue = (testForm, name, value) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = String(value ?? '');
        input.dataset.currentWarmupTest = 'true';
        testForm.appendChild(input);
    };
    const prepareWarmupTest = testForm => {
        testForm.querySelectorAll('[data-current-warmup-test]').forEach(input => input.remove());
        const emailAddresses = byId('email-test-addresses')?.value || '';
        appendWarmupTestValue(testForm, 'email_test_addresses', emailAddresses);
        appendWarmupTestValue(testForm, 'return_path', byId('return_path')?.value || '');
        appendWarmupTestValue(testForm, 'header', readEditor(headerEditor, byId('mailer-header')));
        appendWarmupTestValue(testForm, 'body', readEditor(bodyEditor, byId('mailer-body')));
        appendWarmupTestValue(testForm, 'html_body', readEditor(bodyEditor, byId('mailer-body')));
        appendWarmupTestValue(testForm, 'domain', byId('mailer-domain')?.value || '');
        const routeOption = byId('send-route')?.value || 'ip';
        const ipType = byId('send-ip-type')?.value || 'all';
        const sendType = byId('warmup-send-type')?.value || 'delay';
        appendWarmupTestValue(testForm, 'route_option', routeOption);
        appendWarmupTestValue(testForm, 'ip_type', ipType);
        appendWarmupTestValue(testForm, 'send_type', sendType);
        appendWarmupTestValue(testForm, 'send_setup[route_option]', routeOption);
        appendWarmupTestValue(testForm, 'send_setup[ip_type]', ipType);
        appendWarmupTestValue(testForm, 'send_setup[send_type]', sendType);
        multiValues(byId('send-servers')).forEach(value => {
            appendWarmupTestValue(testForm, 'server_ids[]', value);
            appendWarmupTestValue(testForm, 'send_setup[server_ids][]', value);
        });
        multiValues(byId('send-ips')).forEach(value => {
            appendWarmupTestValue(testForm, 'ip_ids[]', value);
            appendWarmupTestValue(testForm, 'send_setup[ip_ids][]', value);
        });
        appendWarmupTestValue(testForm, 'send_setup[negative_id]', byId('mailer-negative')?.value || '');
        appendWarmupTestValue(testForm, 'negative_id', byId('mailer-negative')?.value || '');
        appendWarmupTestValue(testForm, 'send_setup[placeholder_combination]', form.querySelector('[data-placeholder-combination]')?.checked ? '1' : '0');
        appendWarmupTestValue(testForm, 'send_setup[placeholder_all_combination]', form.querySelector('[data-placeholder-all-combination]')?.checked ? '1' : '0');
        form.querySelectorAll('[name^="placeholder_inputs["]').forEach(field => {
            appendWarmupTestValue(testForm, field.name, field.value);
            appendWarmupTestValue(testForm, field.name.replace(/^placeholder_inputs/, 'send_setup[placeholder_inputs]'), field.value);
        });
    };
    document.addEventListener('click', event => {
        const testAction = event.target.closest('[data-test-action]');
        if (!testAction) return;
        event.preventDefault();
        const testForm = byId('mailer-draft-test-action');
        if (!testForm) return;
        const testAddresses = testForm.querySelector('[name="email_test_addresses_text"]');
        if (testAddresses) testAddresses.value = byId('email-test-addresses')?.value || '';
        const key = testForm.querySelector('[name="idempotency_key"]');
        if (key && window.crypto?.randomUUID) key.value = window.crypto.randomUUID();
        if (!isDrop) prepareWarmupTest(testForm);
        testForm.requestSubmit();
    });
    document.addEventListener('click', event => {
        const sendAction = event.target.closest('[data-send-action]');
        if (!sendAction) return;
        event.preventDefault();
        if (!isDrop) {
            byId('warmup-submission-intent').value = 'create_send';
            form.requestSubmit(byId('save-mailer-draft'));
            return;
        }
        const sendForm = byId('mailer-draft-send-action');
        if (!sendForm) return;
        const key = sendForm.querySelector('[name="idempotency_key"]');
        if (key && window.crypto?.randomUUID) key.value = window.crypto.randomUUID();
        sendForm.requestSubmit();
    });

    const bindDraftNavigationFallback = () => {
        const quickNav = document.querySelector('.quick-nav');
        const trigger = quickNav?.querySelector('.quick-nav-trigger');
        const actionList = byId('mailer-page-actions');
        const overlay = document.querySelector('.quick-nav-overlay');
        const contextMenu = byId('mailer-draft-context-menu');
        if (!quickNav || !trigger || !actionList || !overlay || !contextMenu || quickNav.dataset.alphalinkNavigationBound === 'true') {
            return;
        }

        const setOpen = open => {
            contextMenu.hidden = true;
            contextMenu.replaceChildren();
            quickNav.classList.toggle('nav-is-visible', open);
            trigger.setAttribute('aria-expanded', String(open));
            trigger.setAttribute('aria-label', open ? 'Close page actions' : 'Open page actions');
            actionList.setAttribute('aria-hidden', String(!open));
        };
        actionList.querySelectorAll(':scope > li > a').forEach(link => {
            link.setAttribute('role', 'menuitem');
            link.tabIndex = -1;
        });
        trigger.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();
            setOpen(!quickNav.classList.contains('nav-is-visible'));
            if (quickNav.classList.contains('nav-is-visible')) {
                actionList.querySelector('[role="menuitem"]')?.focus({ preventScroll: true });
            }
        });
        overlay.addEventListener('click', () => setOpen(false));
        document.addEventListener('click', event => {
            if (!quickNav.contains(event.target) && !contextMenu.contains(event.target)) {
                setOpen(false);
            }
        });
        document.addEventListener('contextmenu', event => {
            if (!root.contains(event.target) || event.target.closest('input, textarea, select, button, a, [contenteditable="true"], .ace_editor, .bootstrap-select')) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            setOpen(false);
            const items = [...actionList.querySelectorAll(':scope > li > a')].map(source => {
                const link = source.cloneNode(true);
                const originalId = link.id;
                link.removeAttribute('id');
                link.setAttribute('role', 'menuitem');
                link.tabIndex = 0;
                if (originalId === 'clear-mailer-params') {
                    link.dataset.contextAction = 'clear-params';
                }
                return link;
            });
            const fragment = document.createDocumentFragment();
            items.forEach(link => {
                const item = document.createElement('li');
                item.append(link);
                fragment.append(item);
            });
            contextMenu.replaceChildren(fragment);
            contextMenu.hidden = false;
            const bounds = contextMenu.getBoundingClientRect();
            const maxX = Math.max(4, document.documentElement.clientWidth - bounds.width - 4);
            const maxY = Math.max(4, document.documentElement.clientHeight - bounds.height - 4);
            contextMenu.style.left = `${Math.max(4, Math.min(event.clientX, maxX))}px`;
            contextMenu.style.top = `${Math.max(4, Math.min(event.clientY, maxY))}px`;
            contextMenu.querySelector('[role="menuitem"]')?.focus({ preventScroll: true });
        });
        contextMenu.addEventListener('click', event => {
            const link = event.target.closest('a');
            if (!link) {
                return;
            }
            if (link.getAttribute('aria-disabled') === 'true') {
                event.preventDefault();
                return;
            }
            if (link.hasAttribute('data-save-draft')) {
                event.preventDefault();
                setOpen(false);
                actionList.querySelector('[data-save-draft]')?.click();
                return;
            }
            if (link.dataset.contextAction === 'clear-params') {
                event.preventDefault();
                setOpen(false);
                actionList.querySelector('#clear-mailer-params')?.click();
                return;
            }
            if (link.hasAttribute('data-pmta-admin-link')) {
                event.preventDefault();
                openPmtaAdmin();
                setOpen(false);
                return;
            }
            if (link.hasAttribute('data-pmta-panel-link')) {
                event.preventDefault();
                openPmtaPanels();
                setOpen(false);
                return;
            }
            setOpen(false);
        });
        document.addEventListener('keydown', event => {
            if (event.key !== 'Escape') {
                return;
            }
            if (!contextMenu.hidden) {
                setOpen(false);
                trigger.focus({ preventScroll: true });
            } else if (quickNav.classList.contains('nav-is-visible')) {
                setOpen(false);
                trigger.focus({ preventScroll: true });
            }
        });
        quickNav.dataset.alphalinkNavigationBound = 'true';
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindDraftNavigationFallback, { once: true });
    } else {
        bindDraftNavigationFallback();
    }
})();
</script>
<script src="{{ asset('alphalink/mailer-draft-navigation.js') }}?v={{ substr(sha1_file(public_path('alphalink/mailer-draft-navigation.js')), 0, 12) }}" defer></script>
@endpush

@push('styles')
    <style>
        .quick-nav-trigger { background: transparent; border: 0; cursor: pointer; padding: 0; }
        .quick-nav-trigger:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
        .mailer-draft-context-menu { background: #fff; border: 1px solid #d5dce1; border-radius: .2rem; box-shadow: 0 .25rem .8rem rgb(0 0 0 / 25%); list-style: none; margin: 0; max-height: calc(100vh - 8px); min-width: 13rem; overflow-y: auto; padding: .3rem 0; position: fixed; z-index: 10110; }
        .mailer-draft-context-menu[hidden] { display: none !important; }
        .mailer-draft-context-menu a { align-items: center; color: #253044; display: flex; justify-content: space-between; gap: 1rem; padding: .5rem .75rem; text-align: left; text-decoration: none; white-space: nowrap; }
        .mailer-draft-context-menu a:hover, .mailer-draft-context-menu a:focus-visible { background: #edf2ff; outline: 0; }
        .mailer-draft-context-menu a[aria-disabled="true"] { color: #8993a3; cursor: not-allowed; }
        .mailer-draft-context-menu i { color: #5179d6; }
    </style>
@endpush
