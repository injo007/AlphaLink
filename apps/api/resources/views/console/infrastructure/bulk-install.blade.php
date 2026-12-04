@extends('layouts.admin-shell')

@section('title', 'Bulk Install')

@push('styles')
    <style>
        .bulk-install-row-value { min-width: 8rem; }
        .bulk-install-row-value[readonly] { border-color: transparent; background: transparent; }
        .bulk-install-domain { min-width: 15rem; }
        .bulk-install-apply { white-space: nowrap; }
        .bulk-install-remove { margin-left: .35rem; }
        .bulk-install-ip-assignment-panel { padding: .75rem; background: #f8f9fc; }
    </style>
@endpush

@section('content')
    <div class="command-os-report-page">
        <!-- 1. Hero Header -->
        <header class="command-os-report-hero mb-4">
            <div class="command-os-report-hero-left">
                <div class="command-os-report-hero-icon" aria-hidden="true">
                    <i class="fas fa-tools"></i>
                </div>
                <div>
                    <div class="command-os-report-hero-eyebrow">BATCH PROVISIONING // MULTI-NODE CLUSTER</div>
                    <h1 class="command-os-report-hero-title">BULK INSTALL SERVERS</h1>
                    <p class="command-os-report-hero-desc">Parallel PowerMTA deployment and DNS orchestration across multiple uninstalled servers simultaneously.</p>
                </div>
            </div>
            <div class="command-os-report-hero-right">
                <a class="btn-command-action" href="{{ route('console.infrastructure.install-settings.edit', $workspace->id) }}">
                    <i class="fas fa-sliders-h mr-1"></i> INSTALLATION SETTINGS
                </a>
            </div>
        </header>

        <!-- 2. Table Card -->
        <div class="command-os-table-card p-4">
            <div class="command-trigger-bar mb-3">
                <div class="d-flex align-items-center" style="gap: 8px;">
                    <label class="mb-0 font-w600" for="pmta_version" style="font-size: 0.8125rem;">PowerMTA Engine:</label>
                    <div class="command-select-wrapper" style="width: 140px;">
                        <select id="pmta_version" class="command-form-control command-select" style="height: 34px; padding: 4px 8px; font-size: 0.8125rem;">
                            <option value="40">PMTA 4.0</option>
                            <option value="45" selected>PMTA 4.5</option>
                            <option value="50">PMTA 5.0</option>
                        </select>
                    </div>
                </div>
                <div class="command-trigger-group">
                    @foreach (['pmta' => 'PMTA', 'tracking' => 'TRACKING', 'proxy' => 'PROXY', 'imap' => 'IMAP', 'spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC', 'https' => 'HTTPS', 'clean_dns' => 'CLEAN CLOUDFLARE DNS', 'multi_domain_per_ip' => 'MULTI-DOMAIN PER IP'] as $option => $label)
                        <div class="d-inline-flex align-items-center mr-2">
                            <label class="command-switch mr-2">
                                <input type="checkbox" id="{{ $option }}" name="{{ $option }}" @checked(in_array($option, ['pmta', 'tracking', 'imap', 'spf', 'dkim', 'dmarc'], true))>
                                <span class="command-slider"></span>
                            </label>
                            <label class="command-form-label mb-0" for="{{ $option }}" style="cursor: pointer; font-size: 0.75rem; font-weight: 700; letter-spacing: 0.04em;">{{ $label }}</label>
                        </div>
                    @endforeach
                </div>
                <div class="command-form-group d-none mb-0 ml-2" style="min-width: 190px;" aria-live="polite">
                    <label class="command-form-label mb-1" for="bulk-domain-count" style="font-size: 0.7rem;">DOMAINS PER IP</label>
                    <input class="command-form-control" id="bulk-domain-count" type="number" value="2" min="2" max="33" inputmode="numeric" aria-describedby="bulk-domain-count-help">
                    <small class="text-muted" id="bulk-domain-count-help">Includes each IP’s primary domain.</small>
                </div>
            </div>

            <p class="small text-muted mb-3"><i class="fas fa-info-circle mr-1 text-purple"></i> DNS records are auto-generated for each selected domain: TRACKING generates A/AAAA, IMAP generates MX, and SPF, DKIM and DMARC generate TXT records.</p>
            <div class="alert alert-info d-none mt-2" id="bulk-multi-domain-help" role="status" style="border-radius: 10px; font-size: 0.78rem;">
                Multi-Domain per IP supports up to 100 sending-domain assignments per server because selected hostnames share one HTTPS certificate. HTTPS tracking uses each exact selected sending hostname, so no extra track-* DNS name is generated. AlphaLink writes DNS through a connected Cloudflare API when available; external-domain records stay manual and are listed for copying. Installation continues when A/AAAA or SPF, DKIM, and DMARC records are pending, and active domain assignments remain selectable for sending. Domain HTTPS is installed when selected A/AAAA records resolve to the server; click/open/unsubscribe tracking is enabled after its HTTPS check passes.
            </div>

            <div class="table-responsive">
                <table id="servers" class="table table-sm table-hover table-striped" data-load-ips-url="{{ route('console.infrastructure.install.load-ips', $workspace->id) }}">
                    <thead class="thead-light">
                        <tr>
                            <th>SERVER NAME</th>
                            <th>SERVER ID</th>
                            <th>SERVER IP</th>
                            <th>SELECTED DOMAIN</th>
                            <th>APPLY TO ALL</th>
                            <th aria-label="Row actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($servers as $server)
                            <tr data-server-row data-server-name="{{ $server->name }}" data-server-id="{{ $server->id }}" data-server-ip="{{ $server->ip_address }}">
                                <td><span style="font-weight: 700;">{{ $server->name }}</span></td>
                                <td><span class="command-mono-badge">#{{ $server->id }}</span></td>
                                <td>
                                    <div class="d-flex flex-column gap-1">
                                        <div class="d-flex align-items-center gap-2">
                                            <span style="font-family: monospace; font-weight: 700; color: #6366f1;">{{ $server->ip_address }}</span>
                                            <span class="badge" style="font-size: 0.65rem; background: rgba(99, 102, 241, 0.15); color: #6366f1; padding: 1px 5px; border-radius: 4px; text-transform: uppercase;">MAIN</span>
                                        </div>
                                        @php
                                            $allPublicIps = $server->publicIps();
                                            $additionalIps = array_values(array_diff($allPublicIps, [$server->ip_address]));
                                        @endphp
                                        @if (! empty($additionalIps))
                                            <div class="d-flex flex-wrap gap-1 mt-1" style="max-width: 340px;">
                                                @foreach ($additionalIps as $addIp)
                                                    <span class="badge" style="font-family: monospace; font-size: 0.72rem; background: rgba(147, 51, 234, 0.12); color: #a855f7; border: 1px solid rgba(147, 51, 234, 0.25); padding: 2px 6px; border-radius: 4px;" title="Additional Public IP">{{ $addIp }}</span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <div class="command-select-wrapper">
                                        <select class="command-form-control command-select bulk-install-domain" data-domain-select aria-label="Selected domain for {{ $server->name }}" style="height: 34px; padding: 4px 8px; font-size: 0.8125rem;">
                                            <option value="">Select Sending Domain...</option>
                                            @foreach ($domains as $domain)
                                                <option value="{{ $domain['id'] }}" data-domain-name="{{ $domain['name'] }}">{{ $domain['label'] }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </td>
                                <td class="bulk-install-apply text-center">
                                    <label class="command-table-checkbox-label d-inline-flex align-items-center justify-content-center mb-0" for="apply-domain-{{ $server->id }}" style="cursor: pointer;">
                                        <input type="checkbox" id="apply-domain-{{ $server->id }}" data-apply-domain aria-label="Apply this domain to all servers">
                                        <span class="command-checkbox-custom-box"></span>
                                    </label>
                                </td>
                                <td>
                                    <button type="button" class="command-action-btn d-none" data-configure-ip-assignments aria-label="Load IP domain assignments for {{ $server->name }}">LOAD IP MAP</button>
                                    <button type="button" class="command-action-btn action-danger bulk-install-remove" data-remove-row aria-label="Remove server from bulk installation"><i class="fa fa-times" aria-hidden="true"></i></button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-4">
                                    <p class="mb-1 font-w600">No active, uninstalled servers are available for bulk installation.</p>
                                    <span class="text-muted" style="font-size: 0.8125rem;">Only active, uninstalled servers appear as candidates. Provision a new server or restore one from the Servers index.</span>
                                    <div class="mt-3">
                                        <a class="btn-command-primary mr-2" href="{{ route('console.infrastructure.servers.create', $workspace->id) }}">
                                            <i class="fa fa-plus mr-1"></i> Add Server
                                        </a>
                                        <a class="btn-command-action" href="{{ route('console.infrastructure.servers.index', $workspace->id) }}">
                                            <i class="fas fa-server mr-1"></i> Open Servers
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="command-modal-actions mt-3 justify-content-end">
                <button type="button" class="btn-command-primary" id="install" @disabled($servers->isEmpty()) data-install-url="{{ route('console.infrastructure.bulk-install.runs.store', $workspace->id) }}" data-log-url="{{ route('console.infrastructure.bulk-install.logs', ['workspace' => $workspace->id, 'runId' => '__token__']) }}">
                    <i class="fas fa-play mr-1"></i> START BULK INSTALLATION
                </button>
            </div>

            <div class="d-none mt-4" id="container_log_result">
                <h4 class="mb-2 font-w700" style="font-size: 0.9375rem;"><i class="fas fa-terminal mr-1 text-purple"></i> BULK INSTALLATION LOGS</h4>
                <div style="background: #090d16; border: 1px solid rgba(99, 102, 241, 0.25); border-radius: 12px; padding: 1rem; max-height: 420px; overflow-y: auto;">
                    <code id="log_result" style="white-space: pre-wrap; font-family: 'JetBrains Mono', 'Fira Code', monospace; font-size: 0.8125rem; color: #4ade80; display: block;"></code>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script type="module" src="/alphalink/infrastructure/bulk-install.js?v={{ filemtime(public_path('alphalink/infrastructure/bulk-install.js')) }}"></script>
@endpush
