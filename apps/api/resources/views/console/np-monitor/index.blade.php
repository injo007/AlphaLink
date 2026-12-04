@extends('layouts.admin-shell')

@section('title', 'NP Monitor (No-PMTA)')

@section('content')
    <style>
        .np-admin-surface {
            background: var(--command-os-card-bg, #ffffff);
            border: 1px solid var(--command-os-border, rgba(99, 102, 241, 0.16));
            border-radius: 12px;
            padding: 1.1rem 1.25rem;
            box-shadow: 0 4px 14px rgba(99, 102, 241, 0.04);
            transition: all 0.2s ease;
        }

        html[data-command-theme='dark'] .np-admin-surface {
            background: rgba(15, 23, 42, 0.65);
            border-color: rgba(139, 92, 246, 0.25);
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.25);
        }

        .np-admin-action-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .np-admin-action-group {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .np-admin-action-group .btn-command-primary,
        .np-admin-action-group .btn-command-danger,
        .np-admin-action-group .btn-command-action {
            height: 38px;
            padding: 0 16px;
            border-radius: 8px;
            font-size: 0.8125rem;
            font-weight: 700;
            letter-spacing: 0.03em;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin: 0 !important;
        }

        .np-kpi-value {
            font-size: 1.5rem;
            font-weight: 800;
            line-height: 1.2;
            margin-top: 4px;
            color: var(--command-os-text, #0f172a);
        }

        html[data-command-theme='dark'] .np-kpi-value {
            color: #f8fafc;
        }
    </style>

    <div class="command-os-report-page">
        <header class="command-os-report-hero mb-4">
            <div class="command-os-report-hero-left">
                <div class="command-os-report-hero-icon" aria-hidden="true">
                    <i class="fas fa-shield-alt"></i>
                </div>
                <div>
                    <div class="command-os-report-hero-eyebrow">NO-PMTA MANAGEMENT // POSTFIX &amp; OPENDKIM MONITOR</div>
                    <h1 class="command-os-report-hero-title">NP CONTROLLER</h1>
                    <p class="command-os-report-hero-desc">Real-time Postfix &amp; OpenDKIM daemon management, live queue controls, domain pause/resume, and maillog telemetry.</p>
                </div>
            </div>
            <div class="command-os-report-hero-right">
                <div class="command-os-report-hero-meta">
                    <span class="command-os-report-badge">NP ORCHESTRATION</span>
                </div>
            </div>
        </header>

        <div class="command-os-table-card p-4 mb-4">
            <div class="d-flex align-items-center justify-content-between flex-wrap mb-3 pb-2 border-bottom" style="gap: 10px;">
                <h3 style="font-size: 0.9375rem; font-weight: 700; color: var(--command-os-text, #1e293b); margin: 0; text-transform: uppercase; letter-spacing: 0.04em;">
                    <i class="fas fa-terminal mr-1 text-purple"></i> NP Queue &amp; Daemon Controls
                </h3>
                <div class="d-flex align-items-center flex-wrap" style="gap: 10px;">
                    <span class="badge-command-pill"><i class="fas fa-network-wired mr-1"></i>Proxy Relay</span>
                    <button id="np-refresh-btn" type="button" class="btn-command-primary" style="height: 36px; padding: 0 14px;">
                        <i class="fas fa-sync-alt mr-1"></i> REFRESH
                    </button>
                </div>
            </div>

            @if ($servers->isEmpty())
                <div class="alert alert-info mb-0" style="border-radius: 10px;">
                    <strong>No NP (No-PMTA) servers installed yet.</strong>
                    Uncheck <strong>PMTA</strong> during server Install or Reinstall to provision Postfix + OpenDKIM + NP Monitor.
                </div>
            @else
                <div id="np-alert" class="alert d-none mb-3" style="border-radius: 10px;"></div>

                <div class="row mb-3">
                    <div class="col-lg-6 mb-3 mb-lg-0">
                        <label class="command-form-label mb-2" for="np-server-select">
                            <i class="fas fa-server mr-1 text-purple"></i> SERVER:
                        </label>
                        <select id="np-server-select" class="command-form-control">
                            @foreach ($servers as $server)
                                <option value="{{ $server->getKey() }}" @selected((string) $server->getKey() === $selectedServerId)>
                                    {{ $server->name }} | {{ $server->ip_address }}:{{ $server->np_monitor_port ?? 8090 }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-lg-6">
                        <label class="command-form-label mb-2" for="np-domain-target">
                            <i class="fas fa-filter mr-1 text-purple"></i> DOMAIN TARGET (PAUSE / RESUME):
                        </label>
                        <div class="d-flex align-items-center" style="gap: 8px;">
                            <input id="np-domain-target" type="text" class="command-form-control" placeholder="e.g. gmail.com">
                            <button type="button" class="btn-command-primary" id="np-pause-domain" style="white-space: nowrap; height: 40px;">
                                <i class="fas fa-pause mr-1"></i> PAUSE
                            </button>
                            <button type="button" class="btn-command-action" id="np-resume-domain" style="white-space: nowrap; height: 40px;">
                                <i class="fas fa-play mr-1"></i> RESUME
                            </button>
                        </div>
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-md-2 col-sm-6 mb-2">
                        <div class="np-admin-surface">
                            <div class="text-muted small font-w700">POSTFIX</div>
                            <div id="np-kpi-postfix" class="np-kpi-value">—</div>
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-6 mb-2">
                        <div class="np-admin-surface">
                            <div class="text-muted small font-w700">OPENDKIM</div>
                            <div id="np-kpi-opendkim" class="np-kpi-value">—</div>
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-6 mb-2">
                        <div class="np-admin-surface">
                            <div class="text-muted small font-w700">ACTIVE</div>
                            <div id="np-kpi-active" class="np-kpi-value text-primary">0</div>
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-6 mb-2">
                        <div class="np-admin-surface">
                            <div class="text-muted small font-w700">DEFERRED</div>
                            <div id="np-kpi-deferred" class="np-kpi-value text-warning">0</div>
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-6 mb-2">
                        <div class="np-admin-surface">
                            <div class="text-muted small font-w700">ON HOLD</div>
                            <div id="np-kpi-hold" class="np-kpi-value text-danger">0</div>
                        </div>
                    </div>
                    <div class="col-md-2 col-sm-6 mb-2">
                        <div class="np-admin-surface">
                            <div class="text-muted small font-w700">TOTAL QUEUED</div>
                            <div id="np-kpi-total" class="np-kpi-value">0</div>
                        </div>
                    </div>
                </div>

                <div class="np-admin-surface mb-3">
                    <div class="np-admin-action-bar">
                        <span class="font-w700 d-inline-flex align-items-center" style="font-size: 0.75rem; letter-spacing: 0.05em; color: var(--command-os-text-muted, #64748b); text-transform: uppercase;">
                            <i class="fas fa-tasks mr-1 text-purple"></i> Queue Controls
                            <span class="ml-3 text-muted" style="text-transform: none;">Paused domains: <strong id="np-paused-domains">none</strong></span>
                        </span>
                        <div class="np-admin-action-group">
                            <button type="button" class="btn-command-primary np-action-btn" data-action="flush"><i class="fas fa-bolt mr-1"></i> FLUSH</button>
                            <button type="button" class="btn-command-primary np-action-btn" data-action="pause_all"><i class="fas fa-pause mr-1"></i> PAUSE ALL</button>
                            <button type="button" class="btn-command-primary np-action-btn" data-action="resume_all"><i class="fas fa-play mr-1"></i> RESUME ALL</button>
                            <button type="button" class="btn-command-action np-action-btn" data-action="delete_deferred"><i class="fas fa-trash-alt mr-1"></i> PURGE DEFERRED</button>
                            <button type="button" class="btn-command-danger np-action-btn" data-action="delete_all"><i class="fas fa-broom mr-1"></i> CLEAR ALL</button>
                            <button type="button" class="btn-command-action np-action-btn" data-action="restart"><i class="fas fa-redo mr-1"></i> RESTART MTA</button>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-6 mb-3 mb-lg-0">
                        <div class="np-admin-surface h-100">
                            <h4 class="mb-3 font-w700" style="font-size: 0.875rem; text-transform: uppercase; letter-spacing: 0.04em;">
                                <i class="fas fa-list mr-1 text-purple"></i> Live Postfix Queue
                            </h4>
                            <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                                <table class="table table-sm table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th>QUEUE ID</th>
                                            <th>QUEUE</th>
                                            <th>RECIPIENT</th>
                                            <th>REASON</th>
                                        </tr>
                                    </thead>
                                    <tbody id="np-queues-body">
                                        <tr><td colspan="4" class="text-muted text-center">Loading queue...</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div class="np-admin-surface h-100">
                            <h4 class="mb-3 font-w700" style="font-size: 0.875rem; text-transform: uppercase; letter-spacing: 0.04em;">
                                <i class="fas fa-terminal mr-1 text-purple"></i> Live Maillog Telemetry
                            </h4>
                            <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                                <table class="table table-sm table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th>TIME</th>
                                            <th>STATUS</th>
                                            <th>RECIPIENT</th>
                                            <th>MESSAGE</th>
                                        </tr>
                                    </thead>
                                    <tbody id="np-logs-body">
                                        <tr><td colspan="4" class="text-muted text-center">Loading logs...</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        </div>

        <div class="command-os-table-card p-4">
            <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
                <h3 style="font-size: 0.9375rem; font-weight: 700; color: var(--command-os-text, #1e293b); margin: 0; text-transform: uppercase; letter-spacing: 0.04em;">
                    <i class="fas fa-paper-plane mr-1 text-purple"></i> Active &amp; Scheduled Sends Control
                </h3>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th>CAMPAIGN / WARMUP</th>
                            <th>KIND</th>
                            <th>STATUS</th>
                            <th>PROGRESS</th>
                            <th>UPDATED</th>
                            <th>ACTIONS</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sends as $send)
                            <tr>
                                <td class="font-w600">{{ $send->name }}</td>
                                <td><span class="badge badge-secondary text-uppercase">{{ $send->kind }}</span></td>
                                <td><span class="badge badge-info text-uppercase" data-send-status="{{ $send->getKey() }}">{{ $send->status }}</span></td>
                                <td>{{ (int) $send->send_progress }}%</td>
                                <td>{{ $send->updated_at?->format('Y-m-d H:i') ?? '—' }}</td>
                                <td class="d-flex" style="gap: 6px;">
                                    <button type="button" class="btn-command-action np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="pause">PAUSE</button>
                                    <button type="button" class="btn-command-primary np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="resume">RESUME</button>
                                    <button type="button" class="btn-command-action np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="schedule">SCHEDULE</button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-muted text-center">No active, paused, or scheduled sends.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
            const serverSelect = document.querySelector('#np-server-select');
            const alertBox = document.querySelector('#np-alert');
            const workspaceId = @json($workspace->getKey());

            function notify(msg, type = 'info') {
                if (!alertBox) return;
                alertBox.className = `alert alert-${type} mb-3`;
                alertBox.textContent = msg;
            }

            async function loadMonitor() {
                const serverId = serverSelect?.value;
                if (!serverId) return;
                const base = `/app/workspaces/${workspaceId}/np-monitor/servers/${serverId}`;
                try {
                    const [stRes, qRes, lRes] = await Promise.all([
                        fetch(`${base}/status`).then((r) => r.json()),
                        fetch(`${base}/queues`).then((r) => r.json()),
                        fetch(`${base}/logs?limit=100`).then((r) => r.json()),
                    ]);

                    if (stRes.ok && stRes.data) {
                        const d = stRes.data;
                        document.querySelector('#np-kpi-postfix').textContent = (d.postfix ?? 'unknown').toUpperCase();
                        document.querySelector('#np-kpi-opendkim').textContent = (d.opendkim ?? 'unknown').toUpperCase();
                        document.querySelector('#np-kpi-active').textContent = d.queues?.active ?? 0;
                        document.querySelector('#np-kpi-deferred').textContent = d.queues?.deferred ?? 0;
                        document.querySelector('#np-kpi-hold').textContent = d.queues?.hold ?? 0;
                        document.querySelector('#np-kpi-total').textContent = d.queues?.total ?? 0;
                        document.querySelector('#np-paused-domains').textContent = (d.paused_domains?.length ? d.paused_domains.join(', ') : 'none');
                    } else {
                        notify(stRes.message ?? 'Could not reach NP Monitor Agent.', 'danger');
                    }

                    const qBody = document.querySelector('#np-queues-body');
                    const items = qRes.data?.items ?? [];
                    qBody.innerHTML = items.length
                        ? items.slice(0, 100).map((it) => `<tr><td><code>${it.queue_id ?? ''}</code></td><td>${it.queue_name ?? ''}</td><td>${(it.recipients ?? []).map((r) => r.address).join(', ')}</td><td class="small">${(it.recipients ?? []).map((r) => r.delay_reason ?? '').join(' ')}</td></tr>`).join('')
                        : '<tr><td colspan="4" class="text-muted text-center">Queue is empty.</td></tr>';

                    const lBody = document.querySelector('#np-logs-body');
                    const entries = lRes.data?.entries ?? [];
                    lBody.innerHTML = entries.length
                        ? entries.map((e) => `<tr><td class="small">${e.timestamp ?? ''}</td><td><span class="badge badge-${e.status === 'sent' ? 'success' : (e.status === 'bounced' ? 'danger' : 'warning')}">${e.status}</span></td><td>${e.recipient ?? ''}</td><td class="small">${e.message ?? ''}</td></tr>`).join('')
                        : '<tr><td colspan="4" class="text-muted text-center">No recent maillog entries.</td></tr>';
                } catch {
                    notify('Failed to load NP Monitor telemetry.', 'danger');
                }
            }

            async function sendAction(action, target = '') {
                const serverId = serverSelect?.value;
                if (!serverId) return;
                const res = await fetch(`/app/workspaces/${workspaceId}/np-monitor/servers/${serverId}/action`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ action, target }),
                });
                const body = await res.json();
                notify(body.data?.message ?? body.message ?? 'Action completed.', body.ok ? 'success' : 'danger');
                loadMonitor();
            }

            document.querySelector('#np-refresh-btn')?.addEventListener('click', loadMonitor);
            serverSelect?.addEventListener('change', loadMonitor);
            document.querySelectorAll('.np-action-btn').forEach((btn) => {
                btn.addEventListener('click', () => sendAction(btn.dataset.action));
            });
            document.querySelector('#np-pause-domain')?.addEventListener('click', () => {
                const target = document.querySelector('#np-domain-target')?.value?.trim() ?? '';
                if (target) sendAction('pause_domain', target);
            });
            document.querySelector('#np-resume-domain')?.addEventListener('click', () => {
                const target = document.querySelector('#np-domain-target')?.value?.trim() ?? '';
                if (target) sendAction('resume_domain', target);
            });

            document.querySelectorAll('.np-send-ctrl').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const res = await fetch(`/app/workspaces/${workspaceId}/np-monitor/sends/control`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ campaign_id: btn.dataset.id, action: btn.dataset.action }),
                    });
                    const body = await res.json();
                    if (body.ok) {
                        const badge = document.querySelector(`[data-send-status="${btn.dataset.id}"]`);
                        if (badge) badge.textContent = body.status;
                    }
                    notify(body.message ?? 'Send updated.', body.ok ? 'success' : 'danger');
                });
            });

            if (serverSelect?.value) loadMonitor();
        })();
    </script>
@endpush
