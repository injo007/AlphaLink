@extends('layouts.admin-shell')

@section('title', 'NP Controller (No-PMTA)')

@section('content')
    <style>
        .pmta-shell {
            background: #eef2f6;
            border-radius: 12px;
            padding: 0 0 18px 0;
            color: #1e293b;
        }
        html[data-command-theme='dark'] .pmta-shell {
            background: #0b1120;
            color: #e2e8f0;
        }
        .pmta-topbar {
            background: linear-gradient(90deg, #16243b 0%, #1e314f 60%, #16243b 100%);
            color: #ffffff;
            border-radius: 12px 12px 0 0;
            padding: 12px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            border-bottom: 2px solid #2b4268;
        }
        .pmta-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .pmta-brand-icon {
            width: 38px;
            height: 38px;
            border-radius: 8px;
            background: rgba(59, 130, 246, 0.22);
            border: 1px solid rgba(96, 165, 250, 0.45);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            color: #60a5fa;
        }
        .pmta-ver-badge {
            background: #dc2626;
            color: #fff;
            font-size: 0.7rem;
            font-weight: 800;
            padding: 2px 8px;
            border-radius: 4px;
            letter-spacing: 0.03em;
        }
        .pmta-top-nav {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 4px;
        }
        .pmta-top-nav button {
            background: transparent;
            border: 0;
            color: #cbd5e1;
            font-size: 0.8rem;
            font-weight: 600;
            padding: 7px 12px;
            border-radius: 6px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .pmta-top-nav button:hover {
            background: rgba(255, 255, 255, 0.08);
            color: #fff;
        }
        .pmta-top-nav button.active {
            background: #dc2626;
            color: #fff;
        }
        .pmta-kpi-row {
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr)) auto;
            gap: 10px;
            padding: 14px 16px 0 16px;
        }
        @media (max-width: 1200px) {
            .pmta-kpi-row {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }
        @media (max-width: 640px) {
            .pmta-kpi-row {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        .pmta-kpi-card {
            background: #ffffff;
            border: 1px solid #d8e0ea;
            border-radius: 8px;
            padding: 10px 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            box-shadow: 0 2px 5px rgba(15, 23, 42, 0.04);
        }
        html[data-command-theme='dark'] .pmta-kpi-card,
        html[data-command-theme='dark'] .pmta-panel,
        html[data-command-theme='dark'] .pmta-subcard {
            background: #111c33;
            border-color: #24344d;
            color: #e2e8f0;
        }
        .pmta-kpi-icon {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1rem;
            flex-shrink: 0;
        }
        .pmta-kpi-val {
            font-size: 1.25rem;
            font-weight: 800;
            line-height: 1.15;
            color: #0f172a;
        }
        html[data-command-theme='dark'] .pmta-kpi-val {
            color: #f8fafc;
        }
        .pmta-panel {
            background: #ffffff;
            border: 1px solid #d8e0ea;
            border-radius: 8px;
            margin: 14px 16px 0 16px;
            overflow: hidden;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
        }
        .pmta-panel-head {
            background: linear-gradient(90deg, #1d2d44 0%, #263b59 100%);
            color: #fff;
            padding: 9px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .pmta-srv-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.8rem;
        }
        .pmta-srv-table th {
            background: #f4f7fa;
            color: #475569;
            font-weight: 700;
            padding: 7px 10px;
            border-bottom: 1px solid #dce4ee;
            white-space: nowrap;
        }
        .pmta-srv-table td {
            padding: 7px 10px;
            border-bottom: 1px solid #eef2f6;
            vertical-align: middle;
        }
        .pmta-srv-table tbody tr {
            cursor: pointer;
        }
        .pmta-srv-table tbody tr:hover {
            background: #f8fafc;
        }
        .pmta-srv-table tbody tr.selected-row {
            background: #fef2f2;
        }
        html[data-command-theme='dark'] .pmta-srv-table th {
            background: #17253d;
            color: #94a3b8;
            border-color: #24344d;
        }
        html[data-command-theme='dark'] .pmta-srv-table td {
            border-color: #1e293b;
        }
        html[data-command-theme='dark'] .pmta-srv-table tbody tr.selected-row {
            background: rgba(220, 38, 38, 0.16);
        }
        .pmta-bulk-bar {
            background: #f8fafc;
            border-bottom: 1px solid #dce4ee;
            padding: 8px 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        html[data-command-theme='dark'] .pmta-bulk-bar {
            background: #152238;
            border-color: #24344d;
        }
        .pmta-btn {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            color: #1e293b;
            border-radius: 5px;
            padding: 4px 10px;
            font-size: 0.75rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
        }
        .pmta-btn:hover {
            background: #f1f5f9;
        }
        .pmta-btn-red {
            background: #dc2626;
            border-color: #dc2626;
            color: #fff;
        }
        .pmta-btn-red:hover {
            background: #b91c1c;
            color: #fff;
        }
        .pmta-subtabs {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            padding: 8px 14px 0 14px;
            border-bottom: 1px solid #dce4ee;
            background: #f8fafc;
        }
        html[data-command-theme='dark'] .pmta-subtabs {
            background: #152238;
            border-color: #24344d;
        }
        .pmta-subtab {
            border: 1px solid transparent;
            background: transparent;
            color: #475569;
            font-size: 0.78rem;
            font-weight: 700;
            padding: 6px 12px;
            border-radius: 6px 6px 0 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .pmta-subtab.active {
            background: #dc2626;
            color: #fff;
        }
        .pmta-subcard {
            background: #ffffff;
            border: 1px solid #dce4ee;
            border-radius: 7px;
            overflow: hidden;
        }
        .pmta-subcard-head {
            background: linear-gradient(90deg, #1d2d44 0%, #2b4162 100%);
            color: #fff;
            padding: 6px 10px;
            font-size: 0.78rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .pmta-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            margin-right: 5px;
        }
        .pmta-dot-on { background: #16a34a; }
        .pmta-dot-off { background: #dc2626; }
        .np-tag-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: #e0e7ff;
            color: #3730a3;
            border-radius: 999px;
            padding: 1px 8px;
            font-size: 0.72rem;
            font-weight: 700;
        }
    </style>

    <div class="pmta-shell">
        {{-- Top Dark Navy Bar --}}
        <div class="pmta-topbar">
            <div class="pmta-brand">
                <div class="pmta-brand-icon"><i class="fas fa-envelope-open-text"></i></div>
                <div>
                    <div class="d-flex align-items-center" style="gap: 8px;">
                        <span style="font-size: 1.05rem; font-weight: 800; letter-spacing: 0.03em;">NP CONTROLLER</span>
                        <span class="pmta-ver-badge">POSTFIX / NO-PMTA</span>
                    </div>
                    <div style="font-size: 0.72rem; color: #94a3b8;">Multi-Server Postfix &amp; OpenDKIM Management &amp; Monitoring</div>
                </div>
            </div>
            <div class="pmta-top-nav" id="np-top-nav">
                <button type="button" class="active" data-nav="overview"><i class="fas fa-chart-line"></i> Dashboard</button>
                <button type="button" data-nav="servers"><i class="fas fa-server"></i> Servers</button>
                <button type="button" data-nav="queues"><i class="fas fa-layer-group"></i> Queues</button>
                <button type="button" data-nav="domains"><i class="fas fa-globe"></i> Domains</button>
                <button type="button" data-nav="vmtas"><i class="fas fa-paper-plane"></i> Virtual MTAs</button>
                <button type="button" data-nav="jobs"><i class="fas fa-tasks"></i> Jobs</button>
                <button type="button" data-nav="logs"><i class="fas fa-file-alt"></i> Logs</button>
            </div>
        </div>

        <div id="np-alert" class="alert d-none mx-3 mt-3 mb-0" style="border-radius: 8px;"></div>

        {{-- KPI Summary Strip --}}
        <div class="pmta-kpi-row">
            <div class="pmta-kpi-card">
                <div class="pmta-kpi-icon" style="background: #f1f5f9; color: #334155;"><i class="fas fa-server"></i></div>
                <div>
                    <div class="small text-muted font-w600">Servers</div>
                    <div class="pmta-kpi-val" id="kpi-srv-total">{{ $servers->count() }}</div>
                    <div style="font-size: 0.7rem;"><span class="text-success font-w700" id="kpi-srv-on">0 Online</span> / <span class="text-danger font-w700" id="kpi-srv-off">0 Offline</span></div>
                </div>
            </div>
            <div class="pmta-kpi-card">
                <div class="pmta-kpi-icon" style="background: #dcfce7; color: #16a34a;"><i class="fas fa-envelope"></i></div>
                <div>
                    <div class="small text-muted font-w600">Total IN (Received)</div>
                    <div class="pmta-kpi-val" id="kpi-in">0</div>
                    <div style="font-size: 0.7rem;" class="text-success font-w600">Live maillog</div>
                </div>
            </div>
            <div class="pmta-kpi-card">
                <div class="pmta-kpi-icon" style="background: #dbeafe; color: #2563eb;"><i class="fas fa-paper-plane"></i></div>
                <div>
                    <div class="small text-muted font-w600">Total OUT (Sent)</div>
                    <div class="pmta-kpi-val" id="kpi-out">0</div>
                    <div style="font-size: 0.7rem;" class="text-success font-w600">Delivered</div>
                </div>
            </div>
            <div class="pmta-kpi-card">
                <div class="pmta-kpi-icon" style="background: #ede9fe; color: #7c3aed;"><i class="fas fa-layer-group"></i></div>
                <div>
                    <div class="small text-muted font-w600">In Queue</div>
                    <div class="pmta-kpi-val" id="kpi-queue">0</div>
                    <div style="font-size: 0.7rem;" class="text-warning font-w600" id="kpi-queue-def">0 Deferred</div>
                </div>
            </div>
            <div class="pmta-kpi-card">
                <div class="pmta-kpi-icon" style="background: #dcfce7; color: #16a34a;"><i class="fas fa-check-circle"></i></div>
                <div>
                    <div class="small text-muted font-w600">Delivery Rate</div>
                    <div class="pmta-kpi-val" id="kpi-deliv-rate">100%</div>
                    <div style="font-size: 0.7rem;" class="text-muted">Sent / Total</div>
                </div>
            </div>
            <div class="pmta-kpi-card">
                <div class="pmta-kpi-icon" style="background: #fee2e2; color: #dc2626;"><i class="fas fa-exclamation-triangle"></i></div>
                <div>
                    <div class="small text-muted font-w600">Bounce Rate</div>
                    <div class="pmta-kpi-val" id="kpi-bnc-rate">0.00%</div>
                    <div style="font-size: 0.7rem;" class="text-danger" id="kpi-bnc-count">0 Bounced</div>
                </div>
            </div>
            <div class="pmta-kpi-card justify-content-center" style="flex-direction: column; gap: 6px;">
                <button type="button" id="np-live-toggle" class="pmta-btn w-100 justify-content-center">
                    <span class="pmta-dot pmta-dot-on" id="np-live-dot"></span>
                    <span id="np-live-label">LIVE (3s)</span>
                </button>
                <button type="button" id="np-refresh-all" class="pmta-btn pmta-btn-red w-100 justify-content-center">
                    <i class="fas fa-sync-alt"></i> Refresh
                </button>
            </div>
        </div>

        @if ($servers->isEmpty())
            <div class="pmta-panel p-4">
                <strong>No NP (No-PMTA) servers installed yet.</strong>
                Uncheck <strong>PMTA</strong> during server Install or Reinstall to provision Postfix + OpenDKIM + NP Monitor.
            </div>
        @else
            {{-- Servers Table + Bulk Controls --}}
            <div class="pmta-panel" id="np-servers-panel">
                <div class="pmta-panel-head">
                    <div class="font-w700" style="font-size: 0.9rem;">
                        <i class="fas fa-server mr-1"></i> Servers (<span id="srv-count-label">{{ $servers->count() }}</span>)
                    </div>
                    <div class="d-flex align-items-center flex-wrap" style="gap: 8px;">
                        <input id="np-server-search" type="text" class="form-control form-control-sm" placeholder="Search server (hostname, IP, domain)..." style="width: 220px; height: 28px; font-size: 0.76rem;">
                        <a href="{{ route('console.infrastructure.servers.index', ['workspace' => $workspace->getKey()], false) }}" class="pmta-btn pmta-btn-red" style="text-decoration: none;"><i class="fas fa-plus"></i> Add Server</a>
                    </div>
                </div>

                {{-- Bulk Actions Bar (for checked servers + optional domain tags) --}}
                <div class="pmta-bulk-bar">
                    <div class="d-flex align-items-center flex-wrap" style="gap: 6px; flex: 1 1 280px;">
                        <span class="small font-w700 text-muted text-uppercase"><i class="fas fa-filter mr-1"></i>Target Domains:</span>
                        <div class="d-flex flex-wrap align-items-center bg-white border rounded px-2" style="min-height: 28px; gap: 4px; flex: 1 1 200px;">
                            <div id="np-tags" class="d-flex flex-wrap" style="gap: 4px;"></div>
                            <input id="np-tag-entry" type="text" class="border-0 flex-grow-1" style="outline: none; font-size: 0.75rem; min-width: 120px; background: transparent;" placeholder="Type domain + Enter (empty = all)...">
                        </div>
                    </div>
                    <div class="d-flex align-items-center flex-wrap" style="gap: 5px;">
                        <span class="small font-w700 text-muted mr-1">BULK:</span>
                        <button type="button" class="pmta-btn np-bulk-action" data-action="pause"><i class="fas fa-pause"></i> Pause</button>
                        <button type="button" class="pmta-btn np-bulk-action" data-action="resume"><i class="fas fa-play"></i> Resume</button>
                        <div class="d-inline-flex align-items-center border rounded bg-white px-1" style="gap: 4px; height: 28px;">
                            <input type="number" id="np-bulk-sched-sec" value="5" min="1" max="300" style="width: 42px; border: 0; outline: none; font-size: 0.74rem; text-align: center;" title="Schedule interval in seconds">
                            <span class="small text-muted" style="font-size: 0.7rem;">s</span>
                            <button type="button" class="pmta-btn border-0" id="np-bulk-sched-btn" style="padding: 2px 6px;"><i class="fas fa-bolt"></i> Schedule</button>
                        </div>
                        <button type="button" class="pmta-btn np-bulk-action" data-action="delete"><i class="fas fa-trash-alt"></i> Delete Def</button>
                        <button type="button" class="pmta-btn np-bulk-action" data-action="reset"><i class="fas fa-undo"></i> Reset</button>
                        <button type="button" class="pmta-btn pmta-btn-red np-bulk-action" data-action="clear"><i class="fas fa-broom"></i> Clear All</button>
                        <button type="button" class="pmta-btn np-bulk-action" data-action="restart"><i class="fas fa-redo"></i> Restart</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="pmta-srv-table">
                        <thead>
                            <tr>
                                <th style="width: 30px;"><input type="checkbox" id="np-check-all" checked></th>
                                <th>#</th>
                                <th>Server / Hostname</th>
                                <th>IP Address</th>
                                <th>Status</th>
                                <th>IN (Received)</th>
                                <th>OUT (Sent)</th>
                                <th>Queue</th>
                                <th>Delivery %</th>
                                <th>Bounce %</th>
                                <th>Uptime</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody id="np-servers-tbody">
                            @foreach ($servers as $idx => $server)
                                <tr data-srv-row="{{ $server->getKey() }}" class="{{ ($selectedServerId === (string) $server->getKey() || ($selectedServerId === '' && $idx === 0)) ? 'selected-row' : '' }}">
                                    <td onclick="event.stopPropagation();"><input type="checkbox" class="np-srv-check" value="{{ $server->getKey() }}" checked></td>
                                    <td class="text-muted font-w700">{{ str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT) }}</td>
                                    <td class="font-w700">{{ $server->name }}</td>
                                    <td><code>{{ $server->ip_address }}</code></td>
                                    <td data-col-status="{{ $server->getKey() }}"><span class="pmta-dot pmta-dot-off"></span>Checking...</td>
                                    <td class="font-w700" data-col-in="{{ $server->getKey() }}">0</td>
                                    <td class="font-w700" data-col-out="{{ $server->getKey() }}">0</td>
                                    <td class="font-w700" data-col-q="{{ $server->getKey() }}">0</td>
                                    <td class="text-success font-w700" data-col-deliv="{{ $server->getKey() }}">—</td>
                                    <td class="text-danger font-w700" data-col-bnc="{{ $server->getKey() }}">—</td>
                                    <td data-col-uptime="{{ $server->getKey() }}">—</td>
                                    <td onclick="event.stopPropagation();">
                                        <div class="d-flex" style="gap: 4px;">
                                            <button type="button" class="pmta-btn" title="Overview" data-row-inspect="{{ $server->getKey() }}:overview"><i class="fas fa-chart-bar"></i></button>
                                            <button type="button" class="pmta-btn" title="Logs" data-row-inspect="{{ $server->getKey() }}:logs"><i class="fas fa-terminal"></i></button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Per-Server Live Traffic Totals Grid --}}
            <div class="pmta-panel" id="np-all-traffic-panel">
                <div class="pmta-panel-head">
                    <div class="font-w700" style="font-size: 0.88rem;">
                        <i class="fas fa-exchange-alt mr-1"></i> Live Traffic Totals (Per Server)
                    </div>
                    <span class="small" style="color: #cbd5e1;">Auto-refreshes every 3s</span>
                </div>
                <div class="p-3">
                    <div class="row" id="np-all-traffic-grid">
                        @foreach ($servers as $server)
                            <div class="col-xl-6 col-lg-12 mb-3" data-srv-traffic-card="{{ $server->getKey() }}">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head" style="cursor: pointer;" data-tc-select-srv="{{ $server->getKey() }}">
                                        <span><i class="fas fa-server mr-1"></i>{{ $server->name }} <small style="opacity:0.75;">({{ $server->ip_address }})</small></span>
                                        <span class="badge badge-secondary" data-tc-status="{{ $server->getKey() }}">...</span>
                                    </div>
                                    <div class="row no-gutters">
                                        <div class="col-md-6 border-right">
                                            <table class="table table-sm mb-0" style="font-size: 0.76rem;">
                                                <thead><tr><th>Traffic Totals</th><th class="text-right">IN</th><th class="text-right">OUT</th></tr></thead>
                                                <tbody>
                                                    <tr><td>Total</td><td class="text-right text-primary font-w700" data-tc-in="{{ $server->getKey() }}">0</td><td class="text-right text-success font-w700" data-tc-out="{{ $server->getKey() }}">0</td></tr>
                                                    <tr><td>Last Hour</td><td class="text-right text-primary font-w700" data-tc-lh-in="{{ $server->getKey() }}">0</td><td class="text-right text-success font-w700" data-tc-lh-out="{{ $server->getKey() }}">0</td></tr>
                                                    <tr><td>Top / Hour</td><td class="text-right text-primary font-w700" data-tc-th-in="{{ $server->getKey() }}">0</td><td class="text-right text-success font-w700" data-tc-th-out="{{ $server->getKey() }}">0</td></tr>
                                                    <tr><td>Last Minute</td><td class="text-right text-primary font-w700" data-tc-lm-in="{{ $server->getKey() }}">0</td><td class="text-right text-success font-w700" data-tc-lm-out="{{ $server->getKey() }}">0</td></tr>
                                                    <tr><td>Top / Minute</td><td class="text-right text-primary font-w700" data-tc-tm-in="{{ $server->getKey() }}">0</td><td class="text-right text-success font-w700" data-tc-tm-out="{{ $server->getKey() }}">0</td></tr>
                                                </tbody>
                                            </table>
                                        </div>
                                        <div class="col-md-6 d-flex flex-column justify-content-between">
                                            <table class="table table-sm table-hover mb-0" style="font-size: 0.74rem;">
                                                <thead><tr><th>Top Domains in Queue</th><th class="text-right">Q</th><th class="text-right">%</th></tr></thead>
                                                <tbody data-tc-doms="{{ $server->getKey() }}"><tr><td colspan="3" class="text-muted text-center">Queue empty</td></tr></tbody>
                                            </table>
                                            <div class="px-2 py-2 border-top d-flex justify-content-between small font-w700" style="background: rgba(148,163,184,0.08); font-size: 0.72rem;">
                                                <span>Queue: <span data-tc-q="{{ $server->getKey() }}">0</span></span>
                                                <span class="text-warning">Def: <span data-tc-def="{{ $server->getKey() }}">0</span></span>
                                                <span class="text-danger">Bnc: <span data-tc-bnc="{{ $server->getKey() }}">0</span></span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Selected Server Detail Panel --}}
            <div class="pmta-panel" id="np-detail-panel">
                <div class="p-3 d-flex align-items-center justify-content-between flex-wrap" style="gap: 10px; border-bottom: 1px solid #dce4ee;">
                    <div class="d-flex align-items-center" style="gap: 10px;">
                        <i class="fas fa-server fa-lg text-secondary"></i>
                        <div>
                            <div class="d-flex align-items-center" style="gap: 8px;">
                                <span id="det-name" style="font-size: 1.05rem; font-weight: 800;">—</span>
                                <span id="det-badge" class="badge badge-secondary">Checking...</span>
                                <span id="det-dkim" class="badge badge-secondary">DKIM: —</span>
                            </div>
                            <div id="det-sub" class="small text-muted">IP: — | Postfix — | OS: —</div>
                        </div>
                    </div>
                    <div class="d-flex align-items-center flex-wrap" style="gap: 6px;">
                        <button type="button" class="pmta-btn np-det-action" id="det-btn-pause" data-action="pause_all"><i class="fas fa-pause"></i> Pause</button>
                        <button type="button" class="pmta-btn np-det-action" id="det-btn-resume" data-action="resume_all"><i class="fas fa-play"></i> Resume</button>
                        <div class="d-inline-flex align-items-center border rounded bg-white px-1" style="gap: 4px; height: 28px;">
                            <input type="number" id="det-sched-sec" value="5" min="1" max="300" style="width: 42px; border: 0; outline: none; font-size: 0.74rem; text-align: center;" title="Schedule interval in seconds">
                            <span class="small text-muted" style="font-size: 0.7rem;">s</span>
                            <button type="button" class="pmta-btn border-0" id="det-sched-btn" style="padding: 2px 6px;"><i class="fas fa-bolt"></i> Schedule</button>
                        </div>
                        <button type="button" class="pmta-btn np-det-action" data-action="delete_deferred"><i class="fas fa-trash-alt"></i> Delete Deferred</button>
                        <button type="button" class="pmta-btn np-det-action" data-action="reset"><i class="fas fa-undo"></i> Reset</button>
                        <button type="button" class="pmta-btn pmta-btn-red np-det-action" data-action="delete_all"><i class="fas fa-broom"></i> Clear All</button>
                        <button type="button" class="pmta-btn np-det-action" data-action="restart"><i class="fas fa-redo"></i> Restart MTA</button>
                    </div>
                </div>
                <div id="det-paused-banner" class="d-none px-3 py-2 font-w700 small" style="background: #fef08a; color: #854d0e; border-bottom: 1px solid #eab308;">
                    <i class="fas fa-pause-circle mr-1"></i> DELIVERY PAUSED — All outbound mail on this server is held. Click <strong>Resume</strong> to release and deliver.
                </div>
                <div id="det-action-msg" class="d-none px-3 py-2 small font-w700" style="border-bottom: 1px solid #dce4ee;"></div>

                <div class="pmta-subtabs" id="np-subtabs">
                    <button type="button" class="pmta-subtab active" data-tab="overview"><i class="fas fa-chart-bar"></i> Overview</button>
                    <button type="button" class="pmta-subtab" data-tab="queues"><i class="fas fa-layer-group"></i> Queues</button>
                    <button type="button" class="pmta-subtab" data-tab="domains"><i class="fas fa-globe"></i> Domains</button>
                    <button type="button" class="pmta-subtab" data-tab="vmtas"><i class="fas fa-paper-plane"></i> Virtual MTAs</button>
                    <button type="button" class="pmta-subtab" data-tab="jobs"><i class="fas fa-tasks"></i> Jobs</button>
                    <button type="button" class="pmta-subtab" data-tab="logs"><i class="fas fa-file-alt"></i> Logs</button>
                </div>

                <div class="p-3">
                    {{-- TAB: OVERVIEW --}}
                    <div data-pane="overview">
                        <div class="row mb-3">
                            <div class="col-lg-3 mb-3 mb-lg-0">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head"><span><i class="fas fa-exchange-alt mr-1"></i> Traffic Totals</span></div>
                                    <table class="table table-sm mb-0" style="font-size: 0.78rem;">
                                        <thead><tr><th>Metric</th><th class="text-right">IN</th><th class="text-right">OUT</th></tr></thead>
                                        <tbody>
                                            <tr><td>Total</td><td class="text-right text-primary font-w700" id="ov-in">0</td><td class="text-right text-success font-w700" id="ov-out">0</td></tr>
                                            <tr><td>Last Hour</td><td class="text-right text-primary font-w700" id="ov-lh-in">0</td><td class="text-right text-success font-w700" id="ov-lh-out">0</td></tr>
                                            <tr><td>Top / Hour</td><td class="text-right text-primary font-w700" id="ov-th-in">0</td><td class="text-right text-success font-w700" id="ov-th-out">0</td></tr>
                                            <tr><td>Last Minute</td><td class="text-right text-primary font-w700" id="ov-lm-in">0</td><td class="text-right text-success font-w700" id="ov-lm-out">0</td></tr>
                                            <tr><td>Top / Minute</td><td class="text-right text-primary font-w700" id="ov-tm-in">0</td><td class="text-right text-success font-w700" id="ov-tm-out">0</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-lg-6 mb-3 mb-lg-0">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head">
                                        <span><i class="fas fa-wave-square mr-1"></i> Traffic (IN / OUT)</span>
                                        <span style="font-size: 0.68rem;"><span style="color:#60a5fa;">● IN</span> &nbsp; <span style="color:#4ade80;">● OUT</span></span>
                                    </div>
                                    <div class="p-2" id="ov-chart-wrap" style="height: 145px;">
                                        <svg id="ov-chart" viewBox="0 0 600 120" style="width:100%; height:100%;"></svg>
                                    </div>
                                </div>
                            </div>
                            <div class="col-lg-3">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head"><span><i class="fas fa-inbox mr-1"></i> Queue Totals</span></div>
                                    <table class="table table-sm mb-0" style="font-size: 0.78rem;">
                                        <tbody>
                                            <tr><td>Active</td><td class="text-right font-w700 text-primary" id="ov-q-active">0</td></tr>
                                            <tr><td>Deferred (Q / Log)</td><td class="text-right font-w700 text-warning"><span id="ov-q-def">0</span> / <span id="ov-def">0</span></td></tr>
                                            <tr><td>Bounced (Log)</td><td class="text-right font-w700 text-danger" id="ov-bnc">0</td></tr>
                                            <tr><td>On Hold</td><td class="text-right font-w700 text-danger" id="ov-q-hold">0</td></tr>
                                            <tr><td class="font-w700">Total Queued</td><td class="text-right font-w700" id="ov-q-total">0</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-lg-3 mb-3 mb-lg-0">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head"><span><i class="fas fa-plug mr-1"></i> Active Listeners</span></div>
                                    <table class="table table-sm mb-0" style="font-size: 0.78rem;">
                                        <tbody>
                                            <tr><td>Postfix SMTP (:1212)</td><td class="text-right font-w700" id="ov-svc-pf">—</td></tr>
                                            <tr><td>OpenDKIM (:8891)</td><td class="text-right font-w700" id="ov-svc-dk">—</td></tr>
                                            <tr><td>Paused Domains</td><td class="text-right font-w700 text-danger" id="ov-paused-cnt">0</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-lg-3 mb-3 mb-lg-0">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head"><span><i class="fas fa-globe mr-1"></i> Top Domains</span></div>
                                    <table class="table table-sm mb-0" style="font-size: 0.76rem;">
                                        <thead><tr><th>Domain</th><th class="text-right">Q</th><th class="text-right">Sent</th></tr></thead>
                                        <tbody id="ov-top-domains"><tr><td colspan="3" class="text-muted text-center">No data</td></tr></tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-lg-3 mb-3 mb-lg-0">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head"><span><i class="fas fa-microchip mr-1"></i> Server Resources</span></div>
                                    <div class="p-2" style="font-size: 0.78rem;">
                                        <div class="d-flex justify-content-between"><span>CPU</span><span id="ov-cpu" class="font-w700">0%</span></div>
                                        <div class="progress mb-2" style="height: 6px;"><div id="ov-cpu-bar" class="progress-bar bg-success" style="width: 0%;"></div></div>
                                        <div class="d-flex justify-content-between"><span>Memory</span><span id="ov-mem" class="font-w700">0%</span></div>
                                        <div class="progress mb-2" style="height: 6px;"><div id="ov-mem-bar" class="progress-bar bg-primary" style="width: 0%;"></div></div>
                                        <div class="d-flex justify-content-between"><span>Disk (/)</span><span id="ov-disk" class="font-w700">0%</span></div>
                                        <div class="progress" style="height: 6px;"><div id="ov-disk-bar" class="progress-bar bg-info" style="width: 0%;"></div></div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-lg-3">
                                <div class="pmta-subcard h-100">
                                    <div class="pmta-subcard-head"><span><i class="fas fa-clipboard-check mr-1"></i> Delivery Statistics</span></div>
                                    <table class="table table-sm mb-0" style="font-size: 0.78rem;">
                                        <tbody>
                                            <tr><td><i class="fas fa-check-circle text-success mr-1"></i>Delivered</td><td class="text-right font-w700 text-success" id="ov-st-deliv">0</td></tr>
                                            <tr><td><i class="fas fa-times-circle text-danger mr-1"></i>Bounced</td><td class="text-right font-w700 text-danger" id="ov-st-bnc">0</td></tr>
                                            <tr><td><i class="fas fa-clock text-warning mr-1"></i>Deferred</td><td class="text-right font-w700 text-warning" id="ov-st-def">0</td></tr>
                                            <tr><td><i class="fas fa-pause-circle text-secondary mr-1"></i>Held</td><td class="text-right font-w700" id="ov-st-hold">0</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- TAB: QUEUES --}}
                    <div data-pane="queues" class="d-none">
                        <div class="d-flex justify-content-between align-items-center mb-2" style="gap: 8px;">
                            <input id="tab-queue-filter" type="text" class="form-control form-control-sm" placeholder="Filter queue by domain, recipient, or error..." style="width: 280px;">
                            <button type="button" class="pmta-btn" onclick="document.querySelector('#tab-queue-filter').value=''; document.querySelector('#tab-queue-filter').dispatchEvent(new Event('input'));">Clear Filter</button>
                        </div>
                        <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.8rem;">
                                <thead><tr><th>Queue ID</th><th>Queue</th><th>Recipient(s)</th><th>Error / Delay Reason</th><th>Actions</th></tr></thead>
                                <tbody id="tab-queues-body"><tr><td colspan="5" class="text-muted text-center">Loading...</td></tr></tbody>
                            </table>
                        </div>
                    </div>

                    {{-- TAB: DOMAINS --}}
                    <div data-pane="domains" class="d-none">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <input id="tab-dom-filter" type="text" class="form-control form-control-sm" placeholder="Filter domain..." style="width: 220px;">
                        </div>
                        <div class="table-responsive" style="max-height: 340px; overflow-y: auto;">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.8rem;">
                                <thead><tr><th>Domain</th><th>Status</th><th>Queued</th><th>Sent</th><th>Deferred</th><th>Bounced</th><th>Actions</th></tr></thead>
                                <tbody id="tab-domains-body"><tr><td colspan="7" class="text-muted text-center">Loading...</td></tr></tbody>
                            </table>
                        </div>
                    </div>

                    {{-- TAB: VIRTUAL MTAs --}}
                    <div data-pane="vmtas" class="d-none">
                        <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.8rem;">
                                <thead><tr><th>VMTA / Route</th><th>Type</th><th>HELO</th><th>Target / Bind IP</th></tr></thead>
                                <tbody id="tab-vmtas-body"><tr><td colspan="4" class="text-muted text-center">Loading...</td></tr></tbody>
                            </table>
                        </div>
                    </div>

                    {{-- TAB: JOBS --}}
                    <div data-pane="jobs" class="d-none">
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.8rem;">
                                <thead><tr><th>Campaign / Warmup</th><th>Kind</th><th>Status</th><th>Progress</th><th>Updated</th><th>Actions</th></tr></thead>
                                <tbody>
                                    @forelse ($sends as $send)
                                        <tr>
                                            <td class="font-w600">{{ $send->name }}</td>
                                            <td><span class="badge badge-secondary text-uppercase">{{ $send->kind }}</span></td>
                                            <td><span class="badge badge-info text-uppercase" data-send-status="{{ $send->getKey() }}">{{ $send->status }}</span></td>
                                            <td>{{ (int) $send->send_progress }}%</td>
                                            <td>{{ $send->updated_at?->format('Y-m-d H:i') ?? '—' }}</td>
                                            <td class="d-flex" style="gap: 4px;">
                                                <button type="button" class="pmta-btn np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="pause">Pause</button>
                                                <button type="button" class="pmta-btn pmta-btn-red np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="resume">Resume</button>
                                                <button type="button" class="pmta-btn np-send-ctrl" data-id="{{ $send->getKey() }}" data-action="schedule">Schedule</button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="6" class="text-muted text-center">No active, paused, or scheduled sends.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {{-- TAB: LOGS --}}
                    <div data-pane="logs" class="d-none">
                        <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.78rem;">
                                <thead><tr><th>Time</th><th>Status</th><th>Recipient</th><th>Relay</th><th>Message</th></tr></thead>
                                <tbody id="tab-logs-body"><tr><td colspan="5" class="text-muted text-center">Loading...</td></tr></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@push('scripts')
    @php
        $npWorkspaceId = $workspace->getKey();
        $npServerList = $servers->map(fn ($s) => [
            'id' => (string) $s->getKey(),
            'name' => $s->name,
            'ip' => $s->ip_address,
            'port' => $s->np_monitor_port ?? 1213,
        ])->values()->all();
        $npInitialSelectedId = $selectedServerId !== '' ? $selectedServerId : (string) ($servers->first()?->getKey() ?? '');
    @endphp
    <script>
        (() => {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
            const workspaceId = @json($npWorkspaceId);
            const servers = @json($npServerList);
            let selectedId = @json($npInitialSelectedId);
            let activeTab = 'overview';
            let liveEnabled = true;
            let pollTimer = null;
            const cache = {};
            const tags = ['*/*'];

            const alertBox = document.querySelector('#np-alert');
            const tagsBox = document.querySelector('#np-tags');
            const tagEntry = document.querySelector('#np-tag-entry');

            function notify(msg, type = 'info') {
                if (!alertBox) return;
                alertBox.className = `alert alert-${type} mx-3 mt-3 mb-0`;
                alertBox.textContent = msg;
            }

            function renderTags() {
                if (!tagsBox) return;
                tagsBox.innerHTML = tags.map((t, i) => `
                    <span class="np-tag-pill">${t}
                        <button type="button" class="border-0 bg-transparent p-0 text-danger font-w700" data-rm-tag="${i}" style="cursor:pointer;">&times;</button>
                    </span>
                `).join('');
                tagsBox.querySelectorAll('[data-rm-tag]').forEach((b) => b.addEventListener('click', () => {
                    tags.splice(Number(b.dataset.rmTag), 1);
                    renderTags();
                }));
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

            renderTags();

            function setTab(tab) {
                activeTab = tab;
                document.querySelectorAll('#np-subtabs [data-tab]').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
                document.querySelectorAll('[data-pane]').forEach((p) => p.classList.toggle('d-none', p.dataset.pane !== tab));
                document.querySelectorAll('#np-top-nav [data-nav]').forEach((b) => {
                    const m = b.dataset.nav === 'dashboard' ? 'overview' : b.dataset.nav;
                    b.classList.toggle('active', m === tab);
                });
            }

            document.querySelectorAll('#np-subtabs [data-tab]').forEach((b) => b.addEventListener('click', () => setTab(b.dataset.tab)));
            document.querySelectorAll('#np-top-nav [data-nav]').forEach((b) => b.addEventListener('click', () => {
                const n = b.dataset.nav;
                if (n === 'servers') {
                    document.querySelector('#np-servers-panel')?.scrollIntoView({ behavior: 'smooth' });
                } else {
                    setTab(n === 'dashboard' ? 'overview' : n);
                    document.querySelector('#np-detail-panel')?.scrollIntoView({ behavior: 'smooth' });
                }
            }));

            function drawChart(series) {
                const svg = document.querySelector('#ov-chart');
                if (!svg) return;
                const pts = (series && series.length) ? series : Array.from({ length: 12 }, (_, i) => ({ label: `${i * 2}:00`, in: 0, out: 0 }));
                const maxVal = Math.max(10, ...pts.map((p) => Math.max(p.in, p.out)));
                const w = 560, h = 90, x0 = 30, y0 = 10;
                const step = pts.length > 1 ? w / (pts.length - 1) : w;
                const toPts = (key) => pts.map((p, i) => `${(x0 + i * step).toFixed(1)},${(y0 + h - (p[key] / maxVal) * h).toFixed(1)}`).join(' ');
                const inPts = toPts('in');
                const outPts = toPts('out');
                const inArea = `${x0},${y0 + h} ${inPts} ${x0 + (pts.length - 1) * step},${y0 + h}`;
                const outArea = `${x0},${y0 + h} ${outPts} ${x0 + (pts.length - 1) * step},${y0 + h}`;
                svg.innerHTML = `
                    <line x1="${x0}" y1="${y0}" x2="${x0 + w}" y2="${y0}" stroke="#e2e8f0" stroke-width="1"/>
                    <line x1="${x0}" y1="${y0 + h / 2}" x2="${x0 + w}" y2="${y0 + h / 2}" stroke="#e2e8f0" stroke-width="1"/>
                    <line x1="${x0}" y1="${y0 + h}" x2="${x0 + w}" y2="${y0 + h}" stroke="#cbd5e1" stroke-width="1"/>
                    <text x="4" y="${y0 + 8}" font-size="9" fill="#64748b">${maxVal}</text>
                    <text x="4" y="${y0 + h}" font-size="9" fill="#64748b">0</text>
                    <polygon points="${inArea}" fill="rgba(37,99,235,0.14)"/>
                    <polygon points="${outArea}" fill="rgba(22,163,74,0.14)"/>
                    <polyline fill="none" stroke="#2563eb" stroke-width="2" points="${inPts}"/>
                    <polyline fill="none" stroke="#16a34a" stroke-width="2" points="${outPts}"/>
                `;
            }

            function renderDetail() {
                const srv = servers.find((s) => s.id === selectedId);
                if (!srv) return;
                const data = cache[selectedId];
                document.querySelector('#det-name').textContent = srv.name;
                if (!data || !data.online) {
                    document.querySelector('#det-badge').textContent = 'Offline';
                    document.querySelector('#det-badge').className = 'badge badge-danger';
                    document.querySelector('#det-sub').textContent = `IP: ${srv.ip} | Monitor unreachable`;
                    return;
                }
                const st = data.status;
                const online = st.postfix === 'active';
                const paused = Boolean(st.all_paused);
                document.querySelector('#det-badge').textContent = !online ? 'STOPPED' : (paused ? 'PAUSED' : 'ONLINE');
                document.querySelector('#det-badge').className = `badge badge-${!online ? 'danger' : (paused ? 'warning text-dark' : 'success')}`;
                document.querySelector('#det-paused-banner')?.classList.toggle('d-none', !paused);
                const pBtn = document.querySelector('#det-btn-pause');
                const rBtn = document.querySelector('#det-btn-resume');
                if (pBtn) {
                    pBtn.style.background = paused ? '#fef08a' : '';
                    pBtn.style.borderColor = paused ? '#eab308' : '';
                    pBtn.style.color = paused ? '#854d0e' : '';
                }
                if (rBtn) {
                    rBtn.style.background = paused ? '#16a34a' : '';
                    rBtn.style.borderColor = paused ? '#16a34a' : '';
                    rBtn.style.color = paused ? '#ffffff' : '';
                }
                document.querySelector('#det-dkim').textContent = `DKIM: ${(st.opendkim ?? 'unknown').toUpperCase()}`;
                document.querySelector('#det-dkim').className = `badge badge-${st.opendkim === 'active' ? 'success' : 'secondary'}`;
                document.querySelector('#det-sub').textContent = `IP: ${srv.ip} | Postfix ${st.version ?? ''} | OS: ${st.os ?? 'Linux'} | Uptime: ${st.uptime ?? '—'}`;

                const tr = st.traffic ?? {};
                const q = st.queues ?? {};
                document.querySelector('#ov-in').textContent = (tr.in ?? 0).toLocaleString();
                document.querySelector('#ov-out').textContent = (tr.out_sent ?? 0).toLocaleString();
                document.querySelector('#ov-lh-in').textContent = (tr.last_hour_in ?? 0).toLocaleString();
                document.querySelector('#ov-lh-out').textContent = (tr.last_hour_out ?? 0).toLocaleString();
                document.querySelector('#ov-th-in').textContent = (tr.top_hour_in ?? 0).toLocaleString();
                document.querySelector('#ov-th-out').textContent = (tr.top_hour_out ?? 0).toLocaleString();
                document.querySelector('#ov-lm-in').textContent = (tr.last_min_in ?? 0).toLocaleString();
                document.querySelector('#ov-lm-out').textContent = (tr.last_min_out ?? 0).toLocaleString();
                document.querySelector('#ov-tm-in').textContent = (tr.top_min_in ?? 0).toLocaleString();
                document.querySelector('#ov-tm-out').textContent = (tr.top_min_out ?? 0).toLocaleString();
                document.querySelector('#ov-def').textContent = (tr.out_deferred ?? 0).toLocaleString();
                document.querySelector('#ov-bnc').textContent = (tr.out_bounced ?? 0).toLocaleString();

                document.querySelector('#ov-q-active').textContent = (q.active ?? 0).toLocaleString();
                document.querySelector('#ov-q-def').textContent = (q.deferred ?? 0).toLocaleString();
                document.querySelector('#ov-q-hold').textContent = (q.hold ?? 0).toLocaleString();
                document.querySelector('#ov-q-total').textContent = (q.total ?? 0).toLocaleString();

                document.querySelector('#ov-svc-pf').textContent = (st.postfix ?? '—').toUpperCase();
                document.querySelector('#ov-svc-dk').textContent = (st.opendkim ?? '—').toUpperCase();
                document.querySelector('#ov-paused-cnt').textContent = (st.paused_domains ?? []).length;

                const res = st.resources ?? {};
                const cpu = res.cpu_pct ?? 0, mem = res.mem_pct ?? 0, disk = res.disk_pct ?? 0;
                document.querySelector('#ov-cpu').textContent = `${cpu}%`;
                document.querySelector('#ov-cpu-bar').style.width = `${cpu}%`;
                document.querySelector('#ov-mem').textContent = `${mem}%`;
                document.querySelector('#ov-mem-bar').style.width = `${mem}%`;
                document.querySelector('#ov-disk').textContent = `${disk}%`;
                document.querySelector('#ov-disk-bar').style.width = `${disk}%`;

                document.querySelector('#ov-st-deliv').textContent = (tr.out_sent ?? 0).toLocaleString();
                document.querySelector('#ov-st-bnc').textContent = (tr.out_bounced ?? 0).toLocaleString();
                document.querySelector('#ov-st-def').textContent = (tr.out_deferred ?? 0).toLocaleString();
                document.querySelector('#ov-st-hold').textContent = (q.hold ?? 0).toLocaleString();

                drawChart(st.series ?? []);

                const doms = st.domains ?? [];
                document.querySelector('#ov-top-domains').innerHTML = doms.length
                    ? doms.slice(0, 5).map((d) => `<tr><td>${d.domain}</td><td class="text-right font-w700">${d.queued}</td><td class="text-right text-success font-w700">${d.sent}</td></tr>`).join('')
                    : '<tr><td colspan="3" class="text-muted text-center">No traffic</td></tr>';

                const filter = (document.querySelector('#tab-dom-filter')?.value ?? '').trim().toLowerCase();
                const filteredDoms = doms.filter((d) => !filter || d.domain.toLowerCase().includes(filter));
                document.querySelector('#tab-domains-body').innerHTML = filteredDoms.length
                    ? filteredDoms.map((d) => `
                        <tr>
                            <td class="font-w600">${d.domain}</td>
                            <td><span class="badge badge-${d.paused ? 'danger' : 'success'}">${d.paused ? 'PAUSED' : 'ACTIVE'}</span></td>
                            <td>${d.queued}</td>
                            <td class="text-success font-w700">${d.sent}</td>
                            <td class="text-warning">${d.deferred_events}</td>
                            <td class="text-danger">${d.bounced}</td>
                            <td class="d-flex" style="gap: 4px;">
                                <button type="button" class="pmta-btn" data-srv-act="${selectedId}:${d.paused ? 'resume_domain' : 'pause_domain'}:${d.domain}">${d.paused ? 'Resume' : 'Pause'}</button>
                                <button type="button" class="pmta-btn" data-srv-act="${selectedId}:flush_domain:${d.domain}">Schedule</button>
                                <button type="button" class="pmta-btn pmta-btn-red" data-srv-act="${selectedId}:delete_domain:${d.domain}">Delete</button>
                            </td>
                        </tr>
                    `).join('')
                    : '<tr><td colspan="7" class="text-muted text-center">No domain traffic yet.</td></tr>';

                const vmtas = st.vmtas ?? [];
                document.querySelector('#tab-vmtas-body').innerHTML = vmtas.length
                    ? vmtas.map((v) => `<tr><td><code>${v.name}</code></td><td><span class="badge badge-${v.type === 'Workspace SMTP' ? 'info' : 'secondary'}">${v.type}</span></td><td>${v.helo || '—'}</td><td><code>${v.target}</code></td></tr>`).join('')
                    : '<tr><td colspan="4" class="text-muted text-center">No Virtual MTAs configured.</td></tr>';

                const qFilter = (document.querySelector('#tab-queue-filter')?.value ?? '').trim().toLowerCase();
                const items = (data.queues ?? []).filter((it) => {
                    if (!qFilter) return true;
                    const recips = (it.recipients ?? []).map((r) => `${r.address ?? ''} ${r.delay_reason ?? ''}`).join(' ').toLowerCase();
                    return recips.includes(qFilter) || String(it.queue_id ?? '').toLowerCase().includes(qFilter);
                });
                document.querySelector('#tab-queues-body').innerHTML = items.length
                    ? items.slice(0, 150).map((it) => {
                        const recips = (it.recipients ?? []).map((r) => r.address).join(', ');
                        const reasons = (it.recipients ?? []).map((r) => r.delay_reason).filter(Boolean).join(' | ');
                        return `
                        <tr>
                            <td><code>${it.queue_id ?? ''}</code></td>
                            <td><span class="badge badge-${it.queue_name === 'hold' ? 'warning text-dark' : (it.queue_name === 'deferred' ? 'danger' : 'info')}">${it.queue_name ?? ''}</span></td>
                            <td>${recips}</td>
                            <td class="small text-danger">${reasons || '—'}</td>
                            <td class="d-flex" style="gap: 4px;">
                                <button type="button" class="pmta-btn" data-srv-act="${selectedId}:${it.queue_name === 'hold' ? 'release_id' : 'hold_id'}:${it.queue_id}">${it.queue_name === 'hold' ? 'Resume' : 'Pause'}</button>
                                <button type="button" class="pmta-btn pmta-btn-red" data-srv-act="${selectedId}:delete_id:${it.queue_id}">Delete</button>
                            </td>
                        </tr>`;
                    }).join('')
                    : '<tr><td colspan="5" class="text-muted text-center">Queue is empty.</td></tr>';

                const logs = data.logs ?? [];
                document.querySelector('#tab-logs-body').innerHTML = logs.length
                    ? logs.map((e) => `<tr><td>${e.timestamp ?? ''}</td><td><span class="badge badge-${e.status === 'sent' ? 'success' : (e.status === 'bounced' ? 'danger' : 'warning')}">${e.status}</span></td><td>${e.recipient ?? ''}</td><td><code>${e.relay ?? ''}</code></td><td>${e.message ?? ''}</td></tr>`).join('')
                    : '<tr><td colspan="5" class="text-muted text-center">No recent maillog entries.</td></tr>';

                document.querySelectorAll('#np-detail-panel [data-srv-act]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const [sid, act, tgt] = btn.dataset.srvAct.split(':');
                        serverAction(sid, act, tgt);
                    });
                });
            }

            function updateKpis() {
                let on = 0, off = 0, totIn = 0, totOut = 0, totQ = 0, totQDef = 0, totBnc = 0;
                servers.forEach((s) => {
                    const d = cache[s.id];
                    if (d && d.online && d.status?.postfix === 'active') on++; else off++;
                    if (d && d.online && d.status) {
                        const tr = d.status.traffic ?? {};
                        const q = d.status.queues ?? {};
                        totIn += tr.in ?? 0;
                        totOut += tr.out_sent ?? 0;
                        totBnc += tr.out_bounced ?? 0;
                        totQ += q.total ?? 0;
                        totQDef += q.deferred ?? 0;
                    }
                });
                const denom = totOut + totBnc;
                const delivPct = denom > 0 ? ((totOut / denom) * 100).toFixed(2) : '100.00';
                const bncPct = denom > 0 ? ((totBnc / denom) * 100).toFixed(2) : '0.00';
                document.querySelector('#kpi-srv-on').textContent = `${on} Online`;
                document.querySelector('#kpi-srv-off').textContent = `${off} Offline`;
                document.querySelector('#kpi-in').textContent = totIn.toLocaleString();
                document.querySelector('#kpi-out').textContent = totOut.toLocaleString();
                document.querySelector('#kpi-queue').textContent = totQ.toLocaleString();
                document.querySelector('#kpi-queue-def').textContent = `${totQDef.toLocaleString()} Deferred`;
                document.querySelector('#kpi-deliv-rate').textContent = `${delivPct}%`;
                document.querySelector('#kpi-bnc-rate').textContent = `${bncPct}%`;
                document.querySelector('#kpi-bnc-count').textContent = `${totBnc.toLocaleString()} Bounced`;
            }

            async function loadServer(serverId) {
                const base = `/app/workspaces/${workspaceId}/np-monitor/servers/${serverId}`;
                try {
                    const [stRes, qRes, lRes] = await Promise.all([
                        fetch(`${base}/status`).then((r) => r.json()),
                        fetch(`${base}/queues`).then((r) => r.json()),
                        fetch(`${base}/logs?limit=120`).then((r) => r.json()),
                    ]);
                    if (!stRes.ok || !stRes.data) throw new Error('offline');
                    const st = stRes.data;
                    cache[serverId] = { online: true, status: st, queues: qRes.data?.items ?? [], logs: lRes.data?.entries ?? [] };

                    const tr = st.traffic ?? {};
                    const q = st.queues ?? {};
                    const sent = tr.out_sent ?? 0, bnc = tr.out_bounced ?? 0, denom = sent + bnc;
                    const online = st.postfix === 'active';
                    const paused = Boolean(st.all_paused);
                    document.querySelector(`[data-col-status="${serverId}"]`).innerHTML = !online
                        ? `<span class="badge badge-danger">STOPPED</span>`
                        : (paused ? `<span class="badge badge-warning text-dark font-w700">PAUSED</span>` : `<span class="badge badge-success">ONLINE</span>`);
                    document.querySelector(`[data-col-in="${serverId}"]`).textContent = (tr.in ?? 0).toLocaleString();
                    document.querySelector(`[data-col-out="${serverId}"]`).textContent = sent.toLocaleString();
                    document.querySelector(`[data-col-q="${serverId}"]`).textContent = (q.total ?? 0).toLocaleString();
                    document.querySelector(`[data-col-deliv="${serverId}"]`).textContent = denom > 0 ? `${((sent / denom) * 100).toFixed(2)}%` : '100%';
                    document.querySelector(`[data-col-bnc="${serverId}"]`).textContent = denom > 0 ? `${((bnc / denom) * 100).toFixed(2)}%` : '0.00%';
                    document.querySelector(`[data-col-uptime="${serverId}"]`).textContent = st.uptime ?? '—';

                    const tcStatus = document.querySelector(`[data-tc-status="${serverId}"]`);
                    if (tcStatus) {
                        tcStatus.textContent = !online ? 'STOPPED' : (paused ? 'PAUSED' : 'ONLINE');
                        tcStatus.className = `badge badge-${!online ? 'danger' : (paused ? 'warning text-dark' : 'success')}`;
                    }
                    const setTc = (attr, val) => {
                        const el = document.querySelector(`[data-tc-${attr}="${serverId}"]`);
                        if (el) el.textContent = (val ?? 0).toLocaleString();
                    };
                    setTc('in', tr.in);
                    setTc('out', sent);
                    setTc('lh-in', tr.last_hour_in);
                    setTc('lh-out', tr.last_hour_out);
                    setTc('th-in', tr.top_hour_in);
                    setTc('th-out', tr.top_hour_out);
                    setTc('lm-in', tr.last_min_in);
                    setTc('lm-out', tr.last_min_out);
                    setTc('tm-in', tr.top_min_in);
                    setTc('tm-out', tr.top_min_out);
                    setTc('q', q.total);
                    setTc('def', (q.deferred ?? 0) + (tr.out_deferred ?? 0));
                    setTc('bnc', bnc);
                    const tcDomsEl = document.querySelector(`[data-tc-doms="${serverId}"]`);
                    if (tcDomsEl) {
                        const qTotal = Math.max(1, q.total ?? 0);
                        const qDoms = (st.domains ?? []).filter((d) => (d.queued ?? 0) > 0);
                        tcDomsEl.innerHTML = qDoms.length
                            ? qDoms.slice(0, 6).map((d) => `<tr style="cursor:pointer;" data-tc-jump-domain="${serverId}:${d.domain}" title="Click to inspect ${d.domain} queue errors"><td><span class="text-primary font-w700" style="text-decoration: underline;">${d.domain}</span></td><td class="text-right font-w700">${d.queued}</td><td class="text-right text-muted">${((d.queued / qTotal) * 100).toFixed(1)}%</td></tr>`).join('')
                            : '<tr><td colspan="3" class="text-muted text-center">Queue empty</td></tr>';
                        tcDomsEl.querySelectorAll('[data-tc-jump-domain]').forEach((row) => {
                            row.addEventListener('click', (ev) => {
                                ev.stopPropagation();
                                const [sid, dom] = row.dataset.tcJumpDomain.split(':');
                                selectedId = sid;
                                document.querySelectorAll('[data-srv-row]').forEach((r) => r.classList.toggle('selected-row', r.dataset.srvRow === sid));
                                const qf = document.querySelector('#tab-queue-filter');
                                if (qf) qf.value = dom;
                                setTab('queues');
                                renderDetail();
                                document.querySelector('#np-detail-panel')?.scrollIntoView({ behavior: 'smooth' });
                            });
                        });
                    }
                } catch {
                    cache[serverId] = { online: false };
                    const cell = document.querySelector(`[data-col-status="${serverId}"]`);
                    if (cell) cell.innerHTML = `<span class="badge badge-danger">OFFLINE</span>`;
                    const tcStatus = document.querySelector(`[data-tc-status="${serverId}"]`);
                    if (tcStatus) {
                        tcStatus.textContent = 'OFFLINE';
                        tcStatus.className = 'badge badge-danger';
                    }
                }
                updateKpis();
                if (serverId === selectedId) renderDetail();
            }

            async function serverAction(serverId, action, target = '') {
                const detMsg = document.querySelector('#det-action-msg');
                const setDetMsg = (msg, ok) => {
                    if (!detMsg) return;
                    detMsg.className = `px-3 py-2 small font-w700 alert-${ok === null ? 'info' : (ok ? 'success' : 'danger')}`;
                    detMsg.textContent = msg;
                };
                try {
                    notify(`Executing ${action}...`, 'info');
                    setDetMsg(`Executing ${action}...`, null);
                    const res = await fetch(`/app/workspaces/${workspaceId}/np-monitor/servers/${serverId}/action`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ action, target }),
                    });
                    const body = await res.json().catch(() => ({ ok: false, message: `HTTP ${res.status}` }));
                    const msg = body.data?.message ?? body.message ?? `HTTP ${res.status}`;
                    const ok = Boolean(res.ok && body.ok);
                    notify(msg, ok ? 'success' : 'danger');
                    setDetMsg(msg, ok);
                    await loadServer(serverId);
                } catch (err) {
                    const msg = `Action failed: ${err?.message ?? 'Network error'}`;
                    notify(msg, 'danger');
                    setDetMsg(msg, false);
                }
            }

            document.querySelectorAll('[data-srv-row]').forEach((row) => {
                row.addEventListener('click', () => {
                    selectedId = row.dataset.srvRow;
                    document.querySelectorAll('[data-srv-row]').forEach((r) => r.classList.toggle('selected-row', r === row));
                    renderDetail();
                });
            });

            document.querySelectorAll('[data-row-inspect]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const [sid, tab] = btn.dataset.rowInspect.split(':');
                    selectedId = sid;
                    document.querySelectorAll('[data-srv-row]').forEach((r) => r.classList.toggle('selected-row', r.dataset.srvRow === sid));
                    setTab(tab);
                    renderDetail();
                    document.querySelector('#np-detail-panel')?.scrollIntoView({ behavior: 'smooth' });
                });
            });

            document.querySelectorAll('.np-det-action').forEach((btn) => {
                btn.addEventListener('click', () => {
                    if (!selectedId) return;
                    serverAction(selectedId, btn.dataset.action);
                });
            });

            function syncSelectionVisibility() {
                const checkedIds = Array.from(document.querySelectorAll('.np-srv-check:checked')).map((c) => c.value);
                document.querySelectorAll('[data-srv-traffic-card]').forEach((card) => {
                    card.classList.toggle('d-none', !checkedIds.includes(card.dataset.srvTrafficCard));
                });
                document.querySelector('#np-all-traffic-panel')?.classList.toggle('d-none', checkedIds.length === 0);
                document.querySelector('#np-detail-panel')?.classList.toggle('d-none', checkedIds.length === 0);
                if (checkedIds.length > 0 && !checkedIds.includes(selectedId)) {
                    selectedId = checkedIds[0];
                    document.querySelectorAll('[data-srv-row]').forEach((r) => r.classList.toggle('selected-row', r.dataset.srvRow === selectedId));
                    renderDetail();
                }
            }

            document.querySelectorAll('.np-srv-check').forEach((chk) => {
                chk.addEventListener('change', syncSelectionVisibility);
            });

            document.querySelector('#np-check-all')?.addEventListener('change', (e) => {
                document.querySelectorAll('.np-srv-check').forEach((c) => { c.checked = e.target.checked; });
                syncSelectionVisibility();
            });

            syncSelectionVisibility();

            document.querySelectorAll('[data-tc-select-srv]').forEach((head) => {
                head.addEventListener('click', () => {
                    selectedId = head.dataset.tcSelectSrv;
                    document.querySelectorAll('[data-srv-row]').forEach((r) => r.classList.toggle('selected-row', r.dataset.srvRow === selectedId));
                    renderDetail();
                    document.querySelector('#np-detail-panel')?.scrollIntoView({ behavior: 'smooth' });
                });
            });
            document.querySelector('#tab-queue-filter')?.addEventListener('input', renderDetail);

            let detSchedTimer = null;
            let bulkSchedTimer = null;

            async function runBulkAction(action) {
                const ids = Array.from(document.querySelectorAll('.np-srv-check:checked')).map((c) => c.value);
                if (!ids.length) {
                    notify('Check at least one server in the table.', 'warning');
                    return false;
                }
                const res = await fetch(`/app/workspaces/${workspaceId}/np-monitor/action`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ server_ids: ids, action, tags }),
                });
                const body = await res.json().catch(() => ({ ok: false, message: `HTTP ${res.status}` }));
                notify(body.message ?? `HTTP ${res.status}`, (res.ok && body.ok) ? 'success' : 'danger');
                ids.forEach(loadServer);
                return true;
            }

            document.querySelector('#det-sched-btn')?.addEventListener('click', () => {
                const btn = document.querySelector('#det-sched-btn');
                if (detSchedTimer) {
                    clearInterval(detSchedTimer);
                    detSchedTimer = null;
                    btn.classList.remove('pmta-btn-red');
                    btn.innerHTML = '<i class="fas fa-bolt"></i> Schedule';
                    notify('Server schedule loop stopped.', 'info');
                    return;
                }
                if (!selectedId) return;
                const sec = Math.max(1, Math.min(300, Number(document.querySelector('#det-sched-sec')?.value || 5)));
                btn.classList.add('pmta-btn-red');
                btn.innerHTML = `<i class="fas fa-stop"></i> Stop (${sec}s)`;
                serverAction(selectedId, 'flush');
                detSchedTimer = setInterval(() => {
                    if (selectedId) serverAction(selectedId, 'flush');
                }, sec * 1000);
            });

            document.querySelector('#np-bulk-sched-btn')?.addEventListener('click', () => {
                const btn = document.querySelector('#np-bulk-sched-btn');
                if (bulkSchedTimer) {
                    clearInterval(bulkSchedTimer);
                    bulkSchedTimer = null;
                    btn.classList.remove('pmta-btn-red');
                    btn.innerHTML = '<i class="fas fa-bolt"></i> Schedule';
                    notify('Bulk schedule loop stopped.', 'info');
                    return;
                }
                const sec = Math.max(1, Math.min(300, Number(document.querySelector('#np-bulk-sched-sec')?.value || 5)));
                btn.classList.add('pmta-btn-red');
                btn.innerHTML = `<i class="fas fa-stop"></i> Stop (${sec}s)`;
                runBulkAction('flush');
                bulkSchedTimer = setInterval(() => { runBulkAction('flush'); }, sec * 1000);
            });

            document.querySelectorAll('.np-bulk-action').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    btn.disabled = true;
                    try {
                        notify(`Executing bulk ${btn.dataset.action}...`, 'info');
                        await runBulkAction(btn.dataset.action);
                    } catch (err) {
                        notify(`Bulk action failed: ${err?.message ?? 'Network error'}`, 'danger');
                    } finally {
                        btn.disabled = false;
                    }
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

            document.querySelector('#np-server-search')?.addEventListener('input', (e) => {
                const q = e.target.value.trim().toLowerCase();
                document.querySelectorAll('[data-srv-row]').forEach((r) => {
                    r.classList.toggle('d-none', q !== '' && !r.textContent.toLowerCase().includes(q));
                });
            });

            document.querySelector('#tab-dom-filter')?.addEventListener('input', renderDetail);
            document.querySelector('#np-refresh-all')?.addEventListener('click', () => servers.forEach((s) => loadServer(s.id)));

            document.querySelector('#np-live-toggle')?.addEventListener('click', () => {
                liveEnabled = !liveEnabled;
                document.querySelector('#np-live-dot')?.classList.toggle('pmta-dot-on', liveEnabled);
                document.querySelector('#np-live-dot')?.classList.toggle('pmta-dot-off', !liveEnabled);
                document.querySelector('#np-live-label').textContent = liveEnabled ? 'LIVE (3s)' : 'PAUSED';
                if (liveEnabled) servers.forEach((s) => loadServer(s.id));
            });

            function poll() {
                if (liveEnabled) servers.forEach((s) => loadServer(s.id));
            }
            servers.forEach((s) => loadServer(s.id));
            pollTimer = setInterval(poll, 3000);
        })();
    </script>
@endpush
