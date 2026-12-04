@extends('layouts.admin-shell')

@section('title', 'NP Monitor (No-PMTA)')

@section('content')
    <div class="command-surface">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
            <div>
                <div class="text-uppercase text-muted" style="font-size: 0.72rem; font-weight: 700; letter-spacing: 0.08em;">
                    POSTFIX // OPENDKIM // NP MONITOR
                </div>
                <h2 class="mb-0 font-w700">NP (No-PMTA) Delivery Monitor</h2>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <select id="np-server-select" class="command-form-control" style="min-width: 260px;">
                    @forelse ($servers as $server)
                        <option value="{{ $server->getKey() }}" @selected((string) $server->getKey() === $selectedServerId)>
                            {{ $server->name }} ({{ $server->ip_address }}:{{ $server->np_monitor_port ?? 8090 }})
                        </option>
                    @empty
                        <option value="">No NP-configured servers yet</option>
                    @endforelse
                </select>
                <button id="np-refresh-btn" type="button" class="btn-command-primary">
                    <i class="fas fa-sync-alt mr-1"></i> REFRESH
                </button>
            </div>
        </div>

        @if ($servers->isEmpty())
            <div class="alert alert-info" style="border-radius: 12px;">
                <strong>No NP (No-PMTA) servers installed yet.</strong>
                To provision a server with the NP stack (Postfix + OpenDKIM + NP Monitor), uncheck <strong>PMTA</strong> during Install or Reinstall.
            </div>
        @else
            <div id="np-alert" class="alert d-none mb-3" style="border-radius: 12px;"></div>

            <div class="row mb-4">
                <div class="col-md-2 col-sm-6 mb-3">
                    <div class="command-card p-3">
                        <div class="text-muted small font-w700">POSTFIX</div>
                        <div id="np-kpi-postfix" class="h4 mb-0 font-w700">—</div>
                    </div>
                </div>
                <div class="col-md-2 col-sm-6 mb-3">
                    <div class="command-card p-3">
                        <div class="text-muted small font-w700">OPENDKIM</div>
                        <div id="np-kpi-opendkim" class="h4 mb-0 font-w700">—</div>
                    </div>
                </div>
                <div class="col-md-2 col-sm-6 mb-3">
                    <div class="command-card p-3">
                        <div class="text-muted small font-w700">ACTIVE</div>
                        <div id="np-kpi-active" class="h4 mb-0 font-w700 text-primary">0</div>
                    </div>
                </div>
                <div class="col-md-2 col-sm-6 mb-3">
                    <div class="command-card p-3">
                        <div class="text-muted small font-w700">DEFERRED</div>
                        <div id="np-kpi-deferred" class="h4 mb-0 font-w700 text-warning">0</div>
                    </div>
                </div>
                <div class="col-md-2 col-sm-6 mb-3">
                    <div class="command-card p-3">
                        <div class="text-muted small font-w700">ON HOLD</div>
                        <div id="np-kpi-hold" class="h4 mb-0 font-w700 text-danger">0</div>
                    </div>
                </div>
                <div class="col-md-2 col-sm-6 mb-3">
                    <div class="command-card p-3">
                        <div class="text-muted small font-w700">TOTAL QUEUED</div>
                        <div id="np-kpi-total" class="h4 mb-0 font-w700">0</div>
                    </div>
                </div>
            </div>

            <div class="command-card p-3 mb-4">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <h5 class="mb-0 font-w700"><i class="fas fa-sliders-h mr-1 text-purple"></i> QUEUE & MTA CONTROLS</h5>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn-command-action np-action-btn" data-action="flush"><i class="fas fa-bolt mr-1"></i> FLUSH QUEUE</button>
                        <button type="button" class="btn-command-action np-action-btn" data-action="pause_all"><i class="fas fa-pause mr-1"></i> PAUSE ALL</button>
                        <button type="button" class="btn-command-action np-action-btn" data-action="resume_all"><i class="fas fa-play mr-1"></i> RESUME ALL</button>
                        <button type="button" class="btn-command-action np-action-btn" data-action="delete_deferred"><i class="fas fa-trash mr-1"></i> PURGE DEFERRED</button>
                        <button type="button" class="btn-command-action np-action-btn text-danger" data-action="delete_all"><i class="fas fa-skull-crossbones mr-1"></i> CLEAR ALL</button>
                        <button type="button" class="btn-command-action np-action-btn" data-action="restart"><i class="fas fa-redo mr-1"></i> RESTART POSTFIX/DKIM</button>
                    </div>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <input id="np-domain-target" type="text" class="command-form-control" placeholder="Domain to pause/resume (e.g. gmail.com)" style="max-width: 300px;">
                    <button type="button" class="btn-command-action" id="np-pause-domain"><i class="fas fa-pause-circle mr-1"></i> PAUSE DOMAIN</button>
                    <button type="button" class="btn-command-action" id="np-resume-domain"><i class="fas fa-play-circle mr-1"></i> RESUME DOMAIN</button>
                    <span class="text-muted small ml-2">Paused domains: <strong id="np-paused-domains">none</strong></span>
                </div>
            </div>

            <div class="row">
                <div class="col-lg-6 mb-4">
                    <div class="command-card p-3 h-100">
                        <h5 class="mb-3 font-w700"><i class="fas fa-list mr-1 text-purple"></i> LIVE POSTFIX QUEUE</h5>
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

                <div class="col-lg-6 mb-4">
                    <div class="command-card p-3 h-100">
                        <h5 class="mb-3 font-w700"><i class="fas fa-terminal mr-1 text-purple"></i> LIVE MAILLOG TELEMETRY</h5>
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

        <div class="command-card p-3">
            <h5 class="mb-3 font-w700"><i class="fas fa-paper-plane mr-1 text-purple"></i> ACTIVE / SCHEDULED SENDS CONTROL</h5>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th>CAMPAIGN / WARMUP</th>
                            <th>KIND</th>
                            <th>STATUS</th>
                            <th>PROGRESS</th>
                            <th>SCHEDULED</th>
                            <th>ACTIONS</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sends as $send)
                            <tr>
                                <td class="font-w600">{{ $send->name }}</td>
                                <td><span class="badge badge-secondary text-uppercase">{{ $send->kind }}</span></td>
                                <td><span class="badge badge-info text-uppercase" data-send-status="{{ $send->getKey() }}">{{ $send->status }}</span></td>
                                <td>{{ (int) $send->sent_count }} / {{ (int) $send->total_recipients }}</td>
                                <td>{{ $send->scheduled_for?->format('Y-m-d H:i') ?? '—' }}</td>
                                <td class="d-flex gap-1">
                                    <button type="button" class="btn-command-action np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="pause">PAUSE</button>
                                    <button type="button" class="btn-command-action np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="resume">RESUME</button>
                                    <button type="button" class="btn-command-action np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="schedule">SCHEDULE +5m</button>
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
