@extends('layouts.admin-shell')

@section('title', 'NP Monitor (No-PMTA)')

@section('content')
    <style>
        .np-admin-surface {
            background: var(--command-os-card-bg, #ffffff);
            border: 1px solid var(--command-os-border, rgba(99, 102, 241, 0.16));
            border-radius: 12px;
            padding: 1rem 1.25rem;
            box-shadow: 0 4px 14px rgba(99, 102, 241, 0.04);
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
            height: 36px;
            padding: 0 14px;
            border-radius: 8px;
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.03em;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin: 0 !important;
        }

        .np-tag-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(124, 58, 237, 0.14);
            color: #7c3aed;
            border: 1px solid rgba(124, 58, 237, 0.28);
            border-radius: 999px;
            padding: 2px 10px;
            font-size: 0.75rem;
            font-weight: 700;
        }

        .pmta-frame-card {
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            overflow: hidden;
            background: #ffffff;
            box-shadow: 0 6px 18px rgba(15, 23, 42, 0.08);
        }

        html[data-command-theme='dark'] .pmta-frame-card {
            border-color: rgba(139, 92, 246, 0.35);
            background: #0f172a;
        }

        .pmta-frame-header {
            background: linear-gradient(90deg, #1e293b 0%, #0f172a 100%);
            color: #f8fafc;
            padding: 10px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            border-bottom: 2px solid #7c3aed;
        }

        .pmta-traffic-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.78rem;
        }

        .pmta-traffic-table th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 5px 8px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.7rem;
        }

        .pmta-traffic-table td {
            padding: 6px 8px;
            border-bottom: 1px solid #f1f5f9;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-weight: 700;
            font-size: 0.85rem;
        }

        html[data-command-theme='dark'] .pmta-traffic-table th {
            background: #1e293b;
            color: #94a3b8;
            border-color: #334155;
        }

        html[data-command-theme='dark'] .pmta-traffic-table td {
            border-color: #1e293b;
        }

        .np-tab-btn {
            font-size: 0.72rem !important;
            padding: 4px 10px !important;
            border-radius: 6px !important;
            font-weight: 700 !important;
        }

        .np-tab-btn.active {
            background: #7c3aed !important;
            color: #fff !important;
            border-color: #7c3aed !important;
        }

        .np-live-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 0 3px rgba(34, 197, 94, 0.25);
        }

        .np-live-dot.paused {
            background: #94a3b8;
            box-shadow: none;
        }
    </style>

    <div class="command-os-report-page">
        <header class="command-os-report-hero mb-4">
            <div class="command-os-report-hero-left">
                <div class="command-os-report-hero-icon" aria-hidden="true">
                    <i class="fas fa-desktop"></i>
                </div>
                <div>
                    <div class="command-os-report-hero-eyebrow">NO-PMTA MANAGEMENT // LIVE DAEMON MONITOR</div>
                    <h1 class="command-os-report-hero-title">NP CONTROLLER</h1>
                    <p class="command-os-report-hero-desc">Live PowerMTA-style Postfix &amp; OpenDKIM monitor, multi-server IN/OUT/Queue telemetry, Virtual MTAs, domain pause/resume, and queue orchestration.</p>
                </div>
            </div>
            <div class="command-os-report-hero-right">
                <div class="command-os-report-hero-meta">
                    <span class="command-os-report-badge">DAEMON ORCHESTRATION</span>
                </div>
            </div>
        </header>

        <div class="command-os-table-card p-4 mb-4">
            <div class="d-flex align-items-center justify-content-between flex-wrap mb-3 pb-2 border-bottom" style="gap: 10px;">
                <h3 style="font-size: 0.9375rem; font-weight: 700; color: var(--command-os-text, #1e293b); margin: 0; text-transform: uppercase; letter-spacing: 0.04em;">
                    <i class="fas fa-terminal mr-1 text-purple"></i> NP Queue &amp; Daemon Controls
                </h3>
                <div class="d-flex align-items-center flex-wrap" style="gap: 12px;">
                    <button id="np-live-toggle" type="button" class="btn-command-action d-inline-flex align-items-center" style="height: 32px; padding: 0 12px; gap: 6px; font-size: 0.75rem; font-weight: 700;">
                        <span class="np-live-dot" id="np-live-dot"></span>
                        <span id="np-live-label">LIVE (3s)</span>
                    </button>
                    <span style="font-size: 0.75rem; font-weight: 700; color: var(--command-os-text-muted, #64748b);">GRID:</span>
                    @foreach ([1, 2, 3] as $cols)
                        <label class="mb-0 d-inline-flex align-items-center" style="gap: 4px; font-size: 0.8125rem; font-weight: 600; cursor: pointer;">
                            <input type="radio" name="np-grid" value="{{ $cols }}" @checked($cols === 2)>
                            <span>x{{ $cols }}</span>
                        </label>
                    @endforeach
                    <button id="np-refresh-all" type="button" class="btn-command-primary" style="height: 32px; padding: 0 12px; font-size: 0.75rem;">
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
                        <label class="command-form-label mb-2" for="np-servers-select">
                            <i class="fas fa-server mr-1 text-purple"></i> SERVERS:
                        </label>
                        <select id="np-servers-select" class="form-control selectpicker" multiple data-live-search="true" data-actions-box="true" data-size="6" data-selected-text-format="count > 4" title="Select NP Servers">
                            @foreach ($servers as $server)
                                <option value="{{ $server->getKey() }}"
                                        data-name="{{ $server->name }}"
                                        data-ip="{{ $server->ip_address }}"
                                        data-port="{{ $server->np_monitor_port ?? 1213 }}"
                                        @selected((string) $server->getKey() === $selectedServerId || $selectedServerId === '')>
                                    {{ $server->name }} | {{ $server->ip_address }}:{{ $server->np_monitor_port ?? 1213 }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-lg-6">
                        <label class="command-form-label mb-2" for="np-tag-entry">
                            <i class="fas fa-filter mr-1 text-purple"></i> QUEUE TARGET (DOMAINS):
                        </label>
                        <div class="form-control d-flex flex-wrap align-items-center" id="np-tag-box" style="min-height: 40px; height: auto; gap: .35rem; padding: .35rem .65rem; border-radius: 10px;">
                            <div class="d-flex flex-wrap align-items-center" id="np-tags"></div>
                            <input id="np-tag-entry" type="text" class="border-0 flex-grow-1" style="width: 0; min-width: 140px; outline: none; background: transparent; font-size: 0.8125rem;" placeholder="Type domain (e.g. gmail.com) + Enter, or leave empty for all..." autocomplete="off">
                        </div>
                    </div>
                </div>

                <div class="np-admin-surface mb-4">
                    <div class="np-admin-action-bar">
                        <span class="font-w700 d-inline-flex align-items-center" style="font-size: 0.75rem; letter-spacing: 0.05em; color: var(--command-os-text-muted, #64748b); text-transform: uppercase;">
                            <i class="fas fa-tasks mr-1 text-purple"></i> Queue Controls
                        </span>
                        <div class="np-admin-action-group">
                            <button type="button" class="btn-command-primary np-bulk-action" data-action="pause"><i class="fas fa-pause mr-1"></i> PAUSE</button>
                            <button type="button" class="btn-command-primary np-bulk-action" data-action="resume"><i class="fas fa-play mr-1"></i> RESUME</button>
                            <button type="button" class="btn-command-primary np-bulk-action" data-action="flush"><i class="fas fa-bolt mr-1"></i> SCHEDULE / FLUSH</button>
                            <button type="button" class="btn-command-action np-bulk-action" data-action="delete"><i class="fas fa-trash-alt mr-1"></i> DELETE DEFERRED</button>
                            <button type="button" class="btn-command-danger np-bulk-action" data-action="clear"><i class="fas fa-broom mr-1"></i> CLEAR ALL</button>
                            <button type="button" class="btn-command-action np-bulk-action" data-action="restart"><i class="fas fa-redo mr-1"></i> RESTART MTA</button>
                        </div>
                    </div>
                </div>

                <div id="np-panels-grid" class="row"></div>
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
            const workspaceId = @json($workspace->getKey());
            const serverSelect = document.querySelector('#np-servers-select');
            const gridEl = document.querySelector('#np-panels-grid');
            const alertBox = document.querySelector('#np-alert');
            const tagEntry = document.querySelector('#np-tag-entry');
            const tagsBox = document.querySelector('#np-tags');
            const liveToggle = document.querySelector('#np-live-toggle');
            const liveDot = document.querySelector('#np-live-dot');
            const liveLabel = document.querySelector('#np-live-label');
            const tags = [];
            const activeTabs = {};
            const domainFilter = {};
            let gridCols = 2;
            let liveEnabled = true;
            let pollTimer = null;

            function notify(msg, type = 'info') {
                if (!alertBox) return;
                alertBox.className = `alert alert-${type} mb-3`;
                alertBox.textContent = msg;
            }

            function renderTags() {
                if (!tagsBox) return;
                tagsBox.innerHTML = tags.map((t, i) => `
                    <span class="np-tag-pill">${t}
                        <button type="button" class="border-0 bg-transparent p-0 text-danger font-w700" data-rm-tag="${i}" style="cursor:pointer;">&times;</button>
                    </span>
                `).join('');
                tagsBox.querySelectorAll('[data-rm-tag]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        tags.splice(Number(btn.dataset.rmTag), 1);
                        renderTags();
                    });
                });
            }

            tagEntry?.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ',') {
                    e.preventDefault();
                    const v = tagEntry.value.trim().replace(/,$/, '');
                    if (v && !tags.includes(v)) {
                        tags.push(v);
                        renderTags();
                    }
                    tagEntry.value = '';
                }
            });

            function selectedServers() {
                if (!serverSelect) return [];
                return Array.from(serverSelect.selectedOptions).map((opt) => ({
                    id: opt.value,
                    name: opt.dataset.name,
                    ip: opt.dataset.ip,
                    port: opt.dataset.port,
                }));
            }

            function colClass() {
                return gridCols === 1 ? 'col-12 mb-4' : (gridCols === 3 ? 'col-xl-4 col-lg-6 mb-4' : 'col-lg-6 mb-4');
            }

            function switchTab(sid, tab) {
                activeTabs[sid] = tab;
                gridEl?.querySelectorAll(`[data-tab-btn="${sid}"]`).forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
                ['domains', 'vmtas', 'queues', 'logs'].forEach((t) => {
                    gridEl?.querySelector(`[data-tab-pane="${sid}:${t}"]`)?.classList.toggle('d-none', t !== tab);
                });
            }

            function renderPanels() {
                if (!gridEl) return;
                const list = selectedServers();
                if (!list.length) {
                    gridEl.innerHTML = '<div class="col-12"><div class="np-admin-surface text-muted text-center">Select one or more NP servers above to open their live monitor.</div></div>';
                    return;
                }
                gridEl.innerHTML = list.map((s) => {
                    const currentTab = activeTabs[s.id] ?? 'domains';
                    return `
                    <div class="${colClass()}" data-np-panel="${s.id}">
                        <div class="pmta-frame-card h-100">
                            <div class="pmta-frame-header">
                                <div>
                                    <div class="font-w700" style="font-size: 0.92rem;">
                                        <span class="np-live-dot mr-1" data-dot="${s.id}"></span>
                                        ${s.name} <span class="text-muted" style="font-size: 0.78rem;">(${s.ip}:${s.port})</span>
                                    </div>
                                    <div class="small" style="color: #94a3b8; font-size: 0.72rem;" data-meta="${s.id}">Postfix // OpenDKIM Monitor</div>
                                </div>
                                <div class="d-flex align-items-center" style="gap: 6px;">
                                    <span class="badge badge-secondary" data-pf="${s.id}">POSTFIX: —</span>
                                    <span class="badge badge-secondary" data-dk="${s.id}">DKIM: —</span>
                                    <span class="small" style="color: #cbd5e1; font-family: monospace; font-size: 0.7rem;" data-ts="${s.id}">--:--:--</span>
                                    <button type="button" class="btn btn-sm btn-outline-light" data-refresh-one="${s.id}" style="padding: 1px 7px; font-size: 0.7rem;"><i class="fas fa-sync-alt"></i></button>
                                </div>
                            </div>

                            <div class="p-3">
                                <table class="pmta-traffic-table mb-2">
                                    <thead>
                                        <tr>
                                            <th>IN (RCVD)</th>
                                            <th>OUT (SENT)</th>
                                            <th>DEFERRED</th>
                                            <th>BOUNCED</th>
                                            <th>Q: ACTIVE</th>
                                            <th>Q: DEF</th>
                                            <th>Q: HOLD</th>
                                            <th>Q: TOTAL</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td class="text-info" data-in="${s.id}">0</td>
                                            <td class="text-success" data-out-sent="${s.id}">0</td>
                                            <td class="text-warning" data-out-def="${s.id}">0</td>
                                            <td class="text-danger" data-out-bnc="${s.id}">0</td>
                                            <td class="text-primary" data-q-active="${s.id}">0</td>
                                            <td class="text-warning" data-q-def="${s.id}">0</td>
                                            <td class="text-danger" data-q-hold="${s.id}">0</td>
                                            <td data-q-total="${s.id}">0</td>
                                        </tr>
                                    </tbody>
                                </table>

                                <div class="d-flex align-items-center justify-content-between flex-wrap mb-2" style="gap: 6px;">
                                    <div class="d-flex flex-wrap" style="gap: 4px;">
                                        <button type="button" class="btn-command-action np-tab-btn ${currentTab === 'domains' ? 'active' : ''}" data-tab-btn="${s.id}" data-tab="domains">DOMAINS</button>
                                        <button type="button" class="btn-command-action np-tab-btn ${currentTab === 'vmtas' ? 'active' : ''}" data-tab-btn="${s.id}" data-tab="vmtas">VIRTUAL MTAs</button>
                                        <button type="button" class="btn-command-action np-tab-btn ${currentTab === 'queues' ? 'active' : ''}" data-tab-btn="${s.id}" data-tab="queues">QUEUE ITEMS</button>
                                        <button type="button" class="btn-command-action np-tab-btn ${currentTab === 'logs' ? 'active' : ''}" data-tab-btn="${s.id}" data-tab="logs">MAILLOG</button>
                                    </div>
                                    <input type="text" class="form-control form-control-sm" data-dom-filter="${s.id}" value="${domainFilter[s.id] ?? ''}" placeholder="Filter domain..." style="width: 150px; height: 28px; font-size: 0.74rem;">
                                </div>

                                <div data-tab-pane="${s.id}:domains" class="table-responsive ${currentTab === 'domains' ? '' : 'd-none'}" style="max-height: 290px; overflow-y: auto;">
                                    <table class="table table-sm table-hover mb-0" style="font-size: 0.78rem;">
                                        <thead><tr><th>DOMAIN</th><th>STATUS</th><th>Q</th><th>SENT</th><th>DEF</th><th>BNC</th><th>CONTROL</th></tr></thead>
                                        <tbody data-domains-body="${s.id}"><tr><td colspan="7" class="text-muted text-center">Loading...</td></tr></tbody>
                                    </table>
                                </div>

                                <div data-tab-pane="${s.id}:vmtas" class="table-responsive ${currentTab === 'vmtas' ? '' : 'd-none'}" style="max-height: 290px; overflow-y: auto;">
                                    <table class="table table-sm table-hover mb-0" style="font-size: 0.78rem;">
                                        <thead><tr><th>VMTA / ROUTE</th><th>TYPE</th><th>HELO</th><th>TARGET</th></tr></thead>
                                        <tbody data-vmtas-body="${s.id}"><tr><td colspan="4" class="text-muted text-center">Loading...</td></tr></tbody>
                                    </table>
                                </div>

                                <div data-tab-pane="${s.id}:queues" class="table-responsive ${currentTab === 'queues' ? '' : 'd-none'}" style="max-height: 290px; overflow-y: auto;">
                                    <table class="table table-sm table-hover mb-0" style="font-size: 0.78rem;">
                                        <thead><tr><th>ID</th><th>QUEUE</th><th>RECIPIENT</th><th>ACTION</th></tr></thead>
                                        <tbody data-queues-body="${s.id}"><tr><td colspan="4" class="text-muted text-center">Loading...</td></tr></tbody>
                                    </table>
                                </div>

                                <div data-tab-pane="${s.id}:logs" class="table-responsive ${currentTab === 'logs' ? '' : 'd-none'}" style="max-height: 290px; overflow-y: auto;">
                                    <table class="table table-sm table-hover mb-0" style="font-size: 0.76rem;">
                                        <thead><tr><th>TIME</th><th>STATUS</th><th>RECIPIENT</th><th>RELAY</th><th>MESSAGE</th></tr></thead>
                                        <tbody data-logs-body="${s.id}"><tr><td colspan="5" class="text-muted text-center">Loading...</td></tr></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>`;
                }).join('');

                gridEl.querySelectorAll('[data-tab-btn]').forEach((btn) => {
                    btn.addEventListener('click', () => switchTab(btn.dataset.tabBtn, btn.dataset.tab));
                });

                gridEl.querySelectorAll('[data-dom-filter]').forEach((inp) => {
                    inp.addEventListener('input', () => {
                        domainFilter[inp.dataset.domFilter] = inp.value.trim().toLowerCase();
                        loadServer(inp.dataset.domFilter);
                    });
                });

                gridEl.querySelectorAll('[data-refresh-one]').forEach((btn) => {
                    btn.addEventListener('click', () => loadServer(btn.dataset.refreshOne));
                });

                list.forEach((s) => loadServer(s.id));
            }

            async function serverAction(serverId, action, target = '') {
                const res = await fetch(`/app/workspaces/${workspaceId}/np-monitor/servers/${serverId}/action`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ action, target }),
                });
                const body = await res.json();
                notify(body.data?.message ?? body.message ?? 'Action executed.', body.ok ? 'success' : 'danger');
                loadServer(serverId);
            }

            async function loadServer(serverId) {
                const base = `/app/workspaces/${workspaceId}/np-monitor/servers/${serverId}`;
                try {
                    const [stRes, qRes, lRes] = await Promise.all([
                        fetch(`${base}/status`).then((r) => r.json()),
                        fetch(`${base}/queues`).then((r) => r.json()),
                        fetch(`${base}/logs?limit=120`).then((r) => r.json()),
                    ]);

                    if (stRes.ok && stRes.data) {
                        const d = stRes.data;
                        const pf = document.querySelector(`[data-pf="${serverId}"]`);
                        const dk = document.querySelector(`[data-dk="${serverId}"]`);
                        const meta = document.querySelector(`[data-meta="${serverId}"]`);
                        const ts = document.querySelector(`[data-ts="${serverId}"]`);
                        const dot = document.querySelector(`[data-dot="${serverId}"]`);
                        if (pf) {
                            pf.textContent = `POSTFIX: ${(d.postfix ?? 'unknown').toUpperCase()}`;
                            pf.className = `badge badge-${d.postfix === 'active' ? 'success' : 'danger'}`;
                        }
                        if (dk) {
                            dk.textContent = `DKIM: ${(d.opendkim ?? 'unknown').toUpperCase()}`;
                            dk.className = `badge badge-${d.opendkim === 'active' ? 'success' : 'secondary'}`;
                        }
                        if (meta) {
                            const pausedCount = (d.paused_domains ?? []).length;
                            meta.textContent = `Postfix ${d.version ?? ''} // Paused domains: ${pausedCount}`;
                        }
                        if (ts) ts.textContent = new Date().toLocaleTimeString();
                        if (dot) dot.classList.toggle('paused', d.postfix !== 'active');

                        document.querySelector(`[data-in="${serverId}"]`).textContent = d.traffic?.in ?? 0;
                        document.querySelector(`[data-out-sent="${serverId}"]`).textContent = d.traffic?.out_sent ?? 0;
                        document.querySelector(`[data-out-def="${serverId}"]`).textContent = d.traffic?.out_deferred ?? 0;
                        document.querySelector(`[data-out-bnc="${serverId}"]`).textContent = d.traffic?.out_bounced ?? 0;
                        document.querySelector(`[data-q-active="${serverId}"]`).textContent = d.queues?.active ?? 0;
                        document.querySelector(`[data-q-def="${serverId}"]`).textContent = d.queues?.deferred ?? 0;
                        document.querySelector(`[data-q-hold="${serverId}"]`).textContent = d.queues?.hold ?? 0;
                        document.querySelector(`[data-q-total="${serverId}"]`).textContent = d.queues?.total ?? 0;

                        const filter = domainFilter[serverId] ?? '';
                        const domBody = document.querySelector(`[data-domains-body="${serverId}"]`);
                        const domains = (d.domains ?? []).filter((dm) => !filter || dm.domain.toLowerCase().includes(filter));
                        domBody.innerHTML = domains.length
                            ? domains.map((dm) => `
                                <tr>
                                    <td class="font-w600">${dm.domain}</td>
                                    <td><span class="badge badge-${dm.paused ? 'danger' : 'success'}">${dm.paused ? 'PAUSED' : 'ACTIVE'}</span></td>
                                    <td>${dm.queued}</td>
                                    <td class="text-success font-w600">${dm.sent}</td>
                                    <td class="text-warning">${dm.deferred_events}</td>
                                    <td class="text-danger">${dm.bounced}</td>
                                    <td class="d-flex" style="gap:4px;">
                                        <button type="button" class="btn-command-action" data-srv-act="${serverId}:${dm.paused ? 'resume_domain' : 'pause_domain'}:${dm.domain}" style="padding:1px 6px;font-size:0.68rem;">${dm.paused ? 'RESUME' : 'PAUSE'}</button>
                                        <button type="button" class="btn-command-action" data-srv-act="${serverId}:flush_domain:${dm.domain}" style="padding:1px 6px;font-size:0.68rem;">FLUSH</button>
                                        <button type="button" class="btn-command-danger" data-srv-act="${serverId}:delete_domain:${dm.domain}" style="padding:1px 6px;font-size:0.68rem;">DEL</button>
                                    </td>
                                </tr>
                            `).join('')
                            : '<tr><td colspan="7" class="text-muted text-center">No domain traffic yet.</td></tr>';

                        const vmtaBody = document.querySelector(`[data-vmtas-body="${serverId}"]`);
                        const vmtas = d.vmtas ?? [];
                        vmtaBody.innerHTML = vmtas.length
                            ? vmtas.map((v) => `
                                <tr>
                                    <td><code>${v.name}</code></td>
                                    <td><span class="badge badge-${v.type === 'Workspace SMTP' ? 'info' : 'secondary'}">${v.type}</span></td>
                                    <td class="small">${v.helo || '—'}</td>
                                    <td class="small"><code>${v.target}</code></td>
                                </tr>
                            `).join('')
                            : '<tr><td colspan="4" class="text-muted text-center">No Virtual MTAs configured.</td></tr>';
                    }

                    const qBody = document.querySelector(`[data-queues-body="${serverId}"]`);
                    const items = qRes.data?.items ?? [];
                    qBody.innerHTML = items.length
                        ? items.slice(0, 100).map((it) => `
                            <tr>
                                <td><code>${it.queue_id ?? ''}</code></td>
                                <td>${it.queue_name ?? ''}</td>
                                <td class="small">${(it.recipients ?? []).map((r) => r.address).join(', ')}</td>
                                <td class="d-flex" style="gap:4px;">
                                    <button type="button" class="btn-command-action" data-srv-act="${serverId}:${it.queue_name === 'hold' ? 'release_id' : 'hold_id'}:${it.queue_id}" style="padding:1px 6px;font-size:0.68rem;">${it.queue_name === 'hold' ? 'RELEASE' : 'HOLD'}</button>
                                    <button type="button" class="btn-command-danger" data-srv-act="${serverId}:delete_id:${it.queue_id}" style="padding:1px 6px;font-size:0.68rem;">DEL</button>
                                </td>
                            </tr>
                        `).join('')
                        : '<tr><td colspan="4" class="text-muted text-center">Queue is empty.</td></tr>';

                    const lBody = document.querySelector(`[data-logs-body="${serverId}"]`);
                    const entries = lRes.data?.entries ?? [];
                    lBody.innerHTML = entries.length
                        ? entries.map((e) => `<tr><td class="small">${e.timestamp ?? ''}</td><td><span class="badge badge-${e.status === 'sent' ? 'success' : (e.status === 'bounced' ? 'danger' : 'warning')}">${e.status}</span></td><td class="small">${e.recipient ?? ''}</td><td class="small"><code>${e.relay ?? ''}</code></td><td class="small">${e.message ?? ''}</td></tr>`).join('')
                        : '<tr><td colspan="5" class="text-muted text-center">No recent maillog entries.</td></tr>';

                    document.querySelectorAll(`[data-np-panel="${serverId}"] [data-srv-act]`).forEach((btn) => {
                        btn.addEventListener('click', () => {
                            const [sid, act, tgt] = btn.dataset.srvAct.split(':');
                            serverAction(sid, act, tgt);
                        });
                    });
                } catch {
                    const dot = document.querySelector(`[data-dot="${serverId}"]`);
                    if (dot) dot.classList.add('paused');
                }
            }

            function pollAll() {
                if (!liveEnabled) return;
                selectedServers().forEach((s) => loadServer(s.id));
            }

            function startPolling() {
                if (pollTimer) clearInterval(pollTimer);
                pollTimer = setInterval(pollAll, 3000);
            }

            liveToggle?.addEventListener('click', () => {
                liveEnabled = !liveEnabled;
                liveDot?.classList.toggle('paused', !liveEnabled);
                if (liveLabel) liveLabel.textContent = liveEnabled ? 'LIVE (3s)' : 'PAUSED';
                if (liveEnabled) pollAll();
            });

            document.querySelectorAll('input[name="np-grid"]').forEach((r) => {
                r.addEventListener('change', () => {
                    gridCols = Number(r.value);
                    renderPanels();
                });
            });

            document.querySelector('#np-refresh-all')?.addEventListener('click', () => selectedServers().forEach((s) => loadServer(s.id)));
            serverSelect?.addEventListener('change', renderPanels);

            document.querySelectorAll('.np-bulk-action').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const ids = selectedServers().map((s) => s.id);
                    if (!ids.length) return notify('Select at least one NP server.', 'warning');
                    const res = await fetch(`/app/workspaces/${workspaceId}/np-monitor/action`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ server_ids: ids, action: btn.dataset.action, tags }),
                    });
                    const body = await res.json();
                    notify(body.message ?? 'Done.', body.ok ? 'success' : 'danger');
                    ids.forEach(loadServer);
                });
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

            renderPanels();
            startPolling();
        })();
    </script>
@endpush
