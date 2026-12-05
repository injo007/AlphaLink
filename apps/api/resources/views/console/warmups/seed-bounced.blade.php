@extends('layouts.admin-shell')

@section('title', 'Bounced Seed Emails')

@section('content')
<div class="command-os-report-page">
    <header class="command-os-report-hero mb-4">
        <div class="command-os-report-hero-left">
            <div class="command-os-report-hero-icon" aria-hidden="true">
                <i class="fas fa-ban"></i>
            </div>
            <div>
                <div class="command-os-report-hero-eyebrow">WARMUP // SEED HYGIENE &amp; BOUNCE SHIELD</div>
                <h1 class="command-os-report-hero-title">BOUNCED SEED EMAILS</h1>
                <p class="command-os-report-hero-desc">Collected bounced seed addresses. Emails saved here are removed from active seed lists and automatically blocked from future seed uploads to protect your servers.</p>
            </div>
        </div>
        <div class="command-os-report-hero-right d-flex align-items-center" style="gap: 8px;">
            <a href="{{ route('console.warmups.seeds.bounced.export', $workspace->id) }}" class="btn-command-action" style="text-decoration: none;">
                <i class="fas fa-download mr-1"></i> EXPORT TXT
            </a>
            <a href="{{ route('console.warmups.seeds.index', $workspace->id) }}" class="btn-command-primary" style="text-decoration: none;">
                <i class="fas fa-arrow-left mr-1"></i> BACK TO SEEDS
            </a>
        </div>
    </header>

    <div id="bounced-alert" class="alert d-none mb-3" style="border-radius: 10px;"></div>

    <div class="row mb-4">
        <div class="col-lg-6 mb-3 mb-lg-0">
            <div class="command-os-table-card p-3 h-100">
                <h3 class="h6 font-w700 text-uppercase mb-2"><i class="fas fa-server mr-1 text-purple"></i> Collect Bounces from Server (PMTA / NP)</h3>
                <div class="form-row align-items-end">
                    <div class="col-md-6 mb-2 mb-md-0">
                        <label class="small font-w700 mb-1" for="collect-server">Server</label>
                        <select id="collect-server" class="form-control form-control-sm">
                            <option value="">Select server...</option>
                            @foreach ($servers as $srv)
                                <option value="{{ $srv->id }}">{{ $srv->name }} ({{ $srv->ip_address }} · {{ strtoupper($srv->mta_engine ?? 'pmta') }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3 mb-2 mb-md-0">
                        <label class="small font-w700 mb-1" for="collect-date">Archive Date</label>
                        <input id="collect-date" type="date" class="form-control form-control-sm" value="{{ now()->format('Y-m-d') }}">
                    </div>
                    <div class="col-md-3">
                        <button id="collect-btn" type="button" class="btn-command-primary w-100" style="height: 31px;">
                            <i class="fas fa-broom mr-1"></i> COLLECT
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="command-os-table-card p-3 h-100">
                <h3 class="h6 font-w700 text-uppercase mb-2"><i class="fas fa-plus-circle mr-1 text-danger"></i> Add Bounced Email(s) Manually</h3>
                <div class="d-flex" style="gap: 8px;">
                    <textarea id="manual-bounced-emails" rows="2" class="form-control form-control-sm" placeholder="Paste bounced emails (one per line or comma-separated)..."></textarea>
                    <button id="manual-add-btn" type="button" class="btn-command-danger" style="white-space: nowrap;">
                        <i class="fas fa-ban mr-1"></i> BLOCK &amp; SAVE
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div class="command-os-table-card p-4">
        <div class="d-flex align-items-center justify-content-between flex-wrap mb-3" style="gap: 10px;">
            <div class="d-flex align-items-center" style="gap: 10px;">
                <h3 class="h6 font-w700 text-uppercase mb-0">Collected Bounced Addresses (<span id="bounced-count">0</span>)</h3>
                <input id="bounced-search" type="text" class="form-control form-control-sm" placeholder="Search email, seed list, server..." style="width: 240px;">
            </div>
            <div class="d-flex" style="gap: 8px;">
                <button id="bounced-del-selected" type="button" class="btn-command-action"><i class="fas fa-trash mr-1"></i> REMOVE SELECTED</button>
                <button id="bounced-clear-all" type="button" class="btn-command-danger"><i class="fas fa-broom mr-1"></i> CLEAR ALL</button>
            </div>
        </div>
        <div class="table-responsive" style="max-height: 460px; overflow-y: auto;">
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th style="width: 30px;"><input type="checkbox" id="bounced-check-all"></th>
                        <th>EMAIL</th>
                        <th>SEED LIST</th>
                        <th>SERVER</th>
                        <th>SOURCE</th>
                        <th>REASON</th>
                        <th>COLLECTED AT</th>
                    </tr>
                </thead>
                <tbody id="bounced-tbody">
                    <tr><td colspan="7" class="text-muted text-center">Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('scripts')
@php
    $bouncedRowsUrl = route('console.warmups.seeds.bounced.index', $workspace->id);
    $bouncedStoreUrl = route('console.warmups.seeds.bounced.store', $workspace->id);
    $bouncedDestroyUrl = route('console.warmups.seeds.bounced.destroy', $workspace->id);
    $bouncedCleanUrl = route('console.warmups.seeds.clean', $workspace->id);
@endphp
<script>
(() => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const rowsUrl = @json($bouncedRowsUrl);
    const storeUrl = @json($bouncedStoreUrl);
    const destroyUrl = @json($bouncedDestroyUrl);
    const cleanUrl = @json($bouncedCleanUrl);
    let rows = [];

    function notify(msg, type = 'info') {
        const el = document.querySelector('#bounced-alert');
        if (!el) return;
        el.className = `alert alert-${type} mb-3`;
        el.textContent = msg;
    }

    function render() {
        const q = (document.querySelector('#bounced-search')?.value ?? '').trim().toLowerCase();
        const filtered = rows.filter((r) => !q || `${r.email} ${r.seed_list_name} ${r.server_name} ${r.reason}`.toLowerCase().includes(q));
        document.querySelector('#bounced-count').textContent = filtered.length;
        const tbody = document.querySelector('#bounced-tbody');
        tbody.innerHTML = filtered.length
            ? filtered.map((r) => `
                <tr>
                    <td><input type="checkbox" class="bounced-chk" value="${r.id}"></td>
                    <td class="font-w600"><code>${r.email}</code></td>
                    <td>${r.seed_list_name}</td>
                    <td>${r.server_name}</td>
                    <td><span class="badge badge-secondary">${r.source}</span></td>
                    <td class="small text-muted">${r.reason}</td>
                    <td class="small">${r.bounced_at}</td>
                </tr>
            `).join('')
            : '<tr><td colspan="7" class="text-muted text-center">No bounced seed emails collected yet.</td></tr>';
    }

    async function load() {
        const res = await fetch(rowsUrl, { headers: { Accept: 'application/json' } });
        const body = await res.json();
        rows = body.data ?? [];
        render();
    }

    document.querySelector('#bounced-search')?.addEventListener('input', render);
    document.querySelector('#bounced-check-all')?.addEventListener('change', (e) => {
        document.querySelectorAll('.bounced-chk').forEach((c) => { c.checked = e.target.checked; });
    });

    document.querySelector('#collect-btn')?.addEventListener('click', async () => {
        const server = document.querySelector('#collect-server')?.value;
        const date = document.querySelector('#collect-date')?.value;
        if (!server || !date) return notify('Select a server and archive date.', 'warning');
        const res = await fetch(cleanUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ server, date }),
        });
        const body = await res.json().catch(() => ({}));
        notify(body.data ?? body.message ?? `HTTP ${res.status}`, res.ok ? 'success' : 'danger');
        load();
    });

    document.querySelector('#manual-add-btn')?.addEventListener('click', async () => {
        const emails = document.querySelector('#manual-bounced-emails')?.value ?? '';
        if (!emails.trim()) return notify('Paste at least one email address.', 'warning');
        const res = await fetch(storeUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ emails }),
        });
        const body = await res.json().catch(() => ({}));
        notify(body.data ?? body.message ?? `HTTP ${res.status}`, res.ok ? 'success' : 'danger');
        if (res.ok) document.querySelector('#manual-bounced-emails').value = '';
        load();
    });

    document.querySelector('#bounced-del-selected')?.addEventListener('click', async () => {
        const ids = Array.from(document.querySelectorAll('.bounced-chk:checked')).map((c) => Number(c.value));
        if (!ids.length) return notify('Select at least one bounced email.', 'warning');
        const res = await fetch(destroyUrl, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ ids }),
        });
        const body = await res.json().catch(() => ({}));
        notify(body.data ?? body.message ?? `HTTP ${res.status}`, res.ok ? 'success' : 'danger');
        load();
    });

    document.querySelector('#bounced-clear-all')?.addEventListener('click', async () => {
        if (!confirm('Clear all collected bounced seed emails?')) return;
        const res = await fetch(destroyUrl, {
            method: 'DELETE',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify({ all: true }),
        });
        const body = await res.json().catch(() => ({}));
        notify(body.data ?? body.message ?? `HTTP ${res.status}`, res.ok ? 'success' : 'danger');
        load();
    });

    load();
})();
</script>
@endpush
