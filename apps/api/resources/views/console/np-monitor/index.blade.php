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

        .np-stat-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 8px;
        }

        .np-stat-box {
            border: 1px solid var(--command-os-border, rgba(99, 102, 241, 0.14));
            border-radius: 8px;
            padding: 8px 10px;
            background: rgba(248, 250, 252, 0.6);
        }

        html[data-command-theme='dark'] .np-stat-box {
            background: rgba(15, 23, 42, 0.45);
        }

        .np-tab-btn.active {
            background: #7c3aed !important;
            color: #fff !important;
            border-color: #7c3aed !important;
        }
    </style>

    <div class="command-os-report-page">
        <header class="command-os-report-hero mb-4">
            <div class="command-os-report-hero-left">
                <div class="command-os-report-hero-icon" aria-hidden="true">
                    <i class="fas fa-desktop"></i>
                </div>
                <div>
                    <div class="command-os-report-hero-eyebrow">NO-PMTA MANAGEMENT // POSTFIX DAEMON MONITOR</div>
                    <h1 class="command-os-report-hero-title">NP CONTROLLER</h1>
                    <p class="command-os-report-hero-desc">Real-time Postfix &amp; OpenDKIM monitor, multi-server IN/OUT/Queue telemetry, domain pause/resume, and queue orchestration.</p>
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
                    <span class="badge-command-pill"><i class="fas fa-network-wired mr-1"></i>Proxy (NP Agent)</span>
                    <span style="font-size: 0.75rem; font-weight: 700; color: var(--command-os-text-muted, #64748b);">GRID:</span>
                    @foreach ([1, 2, 3] as $cols)
                        <label class="mb-0 d-inline-flex align-items-center" style="gap: 4px; font-size: 0.8125rem; font-weight: 600; cursor: pointer;">
                            <input type="radio" name="np-grid" value="{{ $cols }}" @checked($cols === 2)>
                            <span>x{{ $cols }}</span>
                        </label>
                    @endforeach
                    <button id="np-refresh-all" type="button" class="btn-command-primary" style="height: 34px; padding: 0 12px;">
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
            const tags = [];
            let gridCols = 2;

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

            function renderPanels() {
                if (!gridEl) return;
                const list = selectedServers();
                if (!list.length) {
                    gridEl.innerHTML = '<div class="col-12"><div class="np-admin-surface text-muted text-center">Select one or more NP servers above to open their live monitor.</div></div>';
                    return;
                }
                gridEl.innerHTML = list.map((s) => `
                    <div class="${colClass()}" data-np-panel="${s.id}">
                        <div class="np-admin-surface h-100">
                            <div class="d-flex align-items-center justify-content-between flex-wrap pb-2 mb-3 border-bottom" style="gap: 8px;">
                                <div>
                                    <div class="font-w700" style="font-size: 0.95rem;"><i class="fas fa-server mr-1 text-purple"></i>${s.name}</div>
                                    <div class="small text-muted" style="font-family: monospace;">${s.ip}:${s.port}</div>
                                </div>
                                <div class="d-flex align-items-center" style="gap: 6px;">
                                    <span class="badge badge-secondary" data-pf="${s.id}">POSTFIX: —</span>
                                    <span class="badge badge-secondary" data-dk="${s.id}">DKIM: —</span>
                                    <button type="button" class="btn-command-action" data-refresh-one="${s.id}" style="padding: 2px 8px; font-size: 0.72rem;"><i class="fas fa-sync-alt"></i></button>
                                </div>
                            </div>

                            <div class="np-stat-grid mb-3">
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">IN (RECEIVED)</div>
                                    <div class="h5 mb-0 font-w700 text-info" data-in="${s.id}">0</div>
                                </div>
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">OUT (SENT)</div>
                                    <div class="h5 mb-0 font-w700 text-success" data-out-sent="${s.id}">0</div>
                                </div>
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">DEFERRED</div>
                                    <div class="h5 mb-0 font-w700 text-warning" data-out-def="${s.id}">0</div>
                                </div>
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">BOUNCED</div>
                                    <div class="h5 mb-0 font-w700 text-danger" data-out-bnc="${s.id}">0</div>
                                </div>
                            </div>

                            <div class="np-stat-grid mb-3">
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">Q: ACTIVE</div>
                                    <div class="h6 mb-0 font-w700 text-primary" data-q-active="${s.id}">0</div>
                                </div>
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">Q: DEFERRED</div>
                                    <div class="h6 mb-0 font-w700 text-warning" data-q-def="${s.id}">0</div>
                                </div>
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">Q: HOLD</div>
                                    <div class="h6 mb-0 font-w700 text-danger" data-q-hold="${s.id}">0</div>
                                </div>
                                <div class="np-stat-box">
                                    <div class="small text-muted font-w700">Q: TOTAL</div>
                                    <div class="h6 mb-0 font-w700" data-q-total="${s.id}">0</div>
                                </div>
                            </div>

                            <div class="d-flex mb-2" style="gap: 6px;">
                                <button type="button" class="btn-command-action np-tab-btn active" data-tab-btn="${s.id}" data-tab="domains">DOMAINS (IN/OUT/Q)</button>
                                <button type="button" class="btn-command-action np-tab-btn" data-tab-btn="${s.id}" data-tab="queues">QUEUE ITEMS</button>
                                <button type="button" class="btn-command-action np-tab-btn" data-tab-btn="${s.id}" data-tab="logs">MAILLOG</button>
                            </div>

                            <div data-tab-pane="${s.id}:domains" class="table-responsive" style="max-height: 290px; overflow-y: auto;">
                                <table class="table table-sm table-hover mb-0">
                                    <thead><tr><th>DOMAIN</th><th>Q</th><th>SENT</th><th>DEF</th><th>BNC</th><th>CONTROL</th></tr></thead>
                                    <tbody data-domains-body="${s.id}"><tr><td colspan="6" class="text-muted text-center">Loading...</td></tr></tbody>
                                </table>
                            </div>

                            <div data-tab-pane="${s.id}:queues" class="table-responsive d-none" style="max-height: 290px; overflow-y: auto;">
                                <table class="table table-sm table-hover mb-0">
                                    <thead><tr><th>ID</th><th>QUEUE</th><th>RECIPIENT</th><th>ACTION</th></tr></thead>
                                    <tbody data-queues-body="${s.id}"><tr><td colspan="4" class="text-muted text-center">Loading...</td></tr></tbody>
                                </table>
                            </div>

                            <div data-tab-pane="${s.id}:logs" class="table-responsive d-none" style="max-height: 290px; overflow-y: auto;">
                                <table class="table table-sm table-hover mb-0">
                                    <thead><tr><th>TIME</th><th>STATUS</th><th>RECIPIENT</th><th>MESSAGE</th></tr></thead>
                                    <tbody data-logs-body="${s.id}"><tr><td colspan="4" class="text-muted text-center">Loading...</td></tr></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                `).join('');

                gridEl.querySelectorAll('[data-tab-btn]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const sid = btn.dataset.tabBtn;
                        const tab = btn.dataset.tab;
                        gridEl.querySelectorAll(`[data-tab-btn="${sid}"]`).forEach((b) => b.classList.toggle('active', b === btn));
                        ['domains', 'queues', 'logs'].forEach((t) => {
                            gridEl.querySelector(`[data-tab-pane="${sid}:${t}"]`)?.classList.toggle('d-none', t !== tab);
                        });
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
                        fetch(`${base}/logs?limit=100`).then((r) => r.json()),
                    ]);

                    if (stRes.ok && stRes.data) {
                        const d = stRes.data;
                        const pf = document.querySelector(`[data-pf="${serverId}"]`);
                        const dk = document.querySelector(`[data-dk="${serverId}"]`);
                        if (pf) {
                            pf.textContent = `POSTFIX: ${(d.postfix ?? 'unknown').toUpperCase()}`;
                            pf.className = `badge badge-${d.postfix === 'active' ? 'success' : 'danger'}`;
                        }
                        if (dk) {
                            dk.textContent = `DKIM: ${(d.opendkim ?? 'unknown').toUpperCase()}`;
                            dk.className = `badge badge-${d.opendkim === 'active' ? 'success' : 'secondary'}`;
                        }
                        document.querySelector(`[data-in="${serverId}"]`).textContent = d.traffic?.in ?? 0;
                        document.querySelector(`[data-out-sent="${serverId}"]`).textContent = d.traffic?.out_sent ?? 0;
                        document.querySelector(`[data-out-def="${serverId}"]`).textContent = d.traffic?.out_deferred ?? 0;
                        document.querySelector(`[data-out-bnc="${serverId}"]`).textContent = d.traffic?.out_bounced ?? 0;
                        document.querySelector(`[data-q-active="${serverId}"]`).textContent = d.queues?.active ?? 0;
                        document.querySelector(`[data-q-def="${serverId}"]`).textContent = d.queues?.deferred ?? 0;
                        document.querySelector(`[data-q-hold="${serverId}"]`).textContent = d.queues?.hold ?? 0;
                        document.querySelector(`[data-q-total="${serverId}"]`).textContent = d.queues?.total ?? 0;

                        const domBody = document.querySelector(`[data-domains-body="${serverId}"]`);
                        const domains = d.domains ?? [];
                        domBody.innerHTML = domains.length
                            ? domains.map((dm) => `
                                <tr>
                                    <td class="font-w600">${dm.domain} ${dm.paused ? '<span class="badge badge-danger">PAUSED</span>' : ''}</td>
                                    <td>${dm.queued}</td>
                                    <td class="text-success">${dm.sent}</td>
                                    <td class="text-warning">${dm.deferred_events}</td>
                                    <td class="text-danger">${dm.bounced}</td>
                                    <td class="d-flex" style="gap:4px;">
                                        <button type="button" class="btn-command-action" data-srv-act="${serverId}:${dm.paused ? 'resume_domain' : 'pause_domain'}:${dm.domain}" style="padding:1px 6px;font-size:0.7rem;">${dm.paused ? 'RESUME' : 'PAUSE'}</button>
                                        <button type="button" class="btn-command-action" data-srv-act="${serverId}:flush_domain:${dm.domain}" style="padding:1px 6px;font-size:0.7rem;">FLUSH</button>
                                    </td>
                                </tr>
                            `).join('')
                            : '<tr><td colspan="6" class="text-muted text-center">No domain traffic yet.</td></tr>';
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
                                    <button type="button" class="btn-command-action" data-srv-act="${serverId}:${it.queue_name === 'hold' ? 'release_id' : 'hold_id'}:${it.queue_id}" style="padding:1px 6px;font-size:0.7rem;">${it.queue_name === 'hold' ? 'RELEASE' : 'HOLD'}</button>
                                    <button type="button" class="btn-command-danger" data-srv-act="${serverId}:delete_id:${it.queue_id}" style="padding:1px 6px;font-size:0.7rem;">DEL</button>
                                </td>
                            </tr>
                        `).join('')
                        : '<tr><td colspan="4" class="text-muted text-center">Queue is empty.</td></tr>';

                    const lBody = document.querySelector(`[data-logs-body="${serverId}"]`);
                    const entries = lRes.data?.entries ?? [];
                    lBody.innerHTML = entries.length
                        ? entries.map((e) => `<tr><td class="small">${e.timestamp ?? ''}</td><td><span class="badge badge-${e.status === 'sent' ? 'success' : (e.status === 'bounced' ? 'danger' : 'warning')}">${e.status}</span></td><td class="small">${e.recipient ?? ''}</td><td class="small">${e.message ?? ''}</td></tr>`).join('')
                        : '<tr><td colspan="4" class="text-muted text-center">No recent maillog entries.</td></tr>';

                    document.querySelectorAll(`[data-np-panel="${serverId}"] [data-srv-act]`).forEach((btn) => {
                        btn.addEventListener('click', () => {
                            const [sid, act, tgt] = btn.dataset.srvAct.split(':');
                            serverAction(sid, act, tgt);
                        });
                    });
                } catch {
                    notify(`Failed to reach NP Monitor Agent for server ${serverId}.`, 'danger');
                }
            }

            document.querySelectorAll('input[name="np-grid"]').forEach((r) => {
                r.addEventListener('change', () => {
                    gridCols = Number(r.value);
                    renderPanels();
                });
            });

            document.querySelector('#np-refresh-all')?.addEventListener('click', renderPanels);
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
        })();
    </script>
@endpush
