@extends('layouts.admin-shell')

@section('title', 'Cloud Shell Accounts')

@section('content')
    <div class="command-os-report-page">
        <header class="command-os-report-hero mb-4">
            <div class="command-os-report-hero-left">
                <div class="command-os-report-hero-icon" aria-hidden="true"><i class="fab fa-google"></i></div>
                <div>
                    <div class="command-os-report-hero-eyebrow">GLOBAL TESTS // OPERATOR AUTHORIZATION</div>
                    <h1 class="command-os-report-hero-title">CLOUD SHELL ACCOUNTS</h1>
                    <p class="command-os-report-hero-desc">Manage your Google identities and their managed PMTA server associations for future authorized tests. Cloud Shell delivery remains disabled.</p>
                </div>
            </div>
            <div class="command-os-report-hero-right">
                <a class="btn-command-action" href="{{ route('console.global-tests.index', $workspace->getKey()) }}">
                    <i class="fas fa-arrow-left mr-1" aria-hidden="true"></i>GLOBAL TESTS
                </a>
            </div>
        </header>

        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-warning" role="alert">{{ session('error') }}</div>
        @endif

        @if ($configurationMessage)
            <div class="alert alert-info" role="status">
                <strong>Account authorization unavailable.</strong> {{ $configurationMessage }}
            </div>
        @endif

        <section class="command-os-table-card p-4 mb-4" aria-labelledby="cloud-shell-controls-title">
            <div class="d-flex flex-wrap align-items-center justify-content-between" style="gap: 12px;">
                <div>
                    <h2 id="cloud-shell-controls-title" class="h5 mb-1">Google identity access</h2>
                    <p class="text-muted mb-0">Each Google grant belongs to your user and this workspace. Tokens are encrypted and never shown.</p>
                </div>
                <a class="btn-command-primary {{ $oauthConfigured ? '' : 'disabled' }}"
                   @if ($oauthConfigured) href="{{ route('console.global-tests.cloud-shell-accounts.connect', $workspace->getKey()) }}" @else aria-disabled="true" tabindex="-1" @endif>
                    <i class="fas fa-link mr-1" aria-hidden="true"></i>CONNECT GOOGLE ACCOUNT
                </a>
            </div>
            <div class="mt-3 small text-muted">
                Environment checks use only the documented Cloud Shell environment read endpoint. AlphaLink does not start an environment, register SSH keys, open SSH, or send email from this screen.
            </div>
        </section>

        <section class="command-os-table-card p-4" aria-labelledby="cloud-shell-accounts-title">
            <h2 id="cloud-shell-accounts-title" class="h5 mb-3">Your authorized identities</h2>
            <div class="table-responsive">
                <table class="table table-sm table-hover command-os-table">
                    <caption class="sr-only">Google Cloud Shell accounts linked to your user and current workspace</caption>
                    <thead>
                        <tr>
                            <th scope="col">Google identity</th>
                            <th scope="col">Authorization</th>
                            <th scope="col">Managed PMTA server</th>
                            <th scope="col">Environment</th>
                            <th scope="col">Last observed</th>
                            <th scope="col">Latest event / history</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($accounts as $account)
                            @php($latestEvent = $account->events->first())
                            <tr>
                                <td><strong>{{ $account->email }}</strong><br><small class="text-muted">Linked only to your operator account</small></td>
                                <td><span class="badge badge-{{ $account->authorization_status === 'authorized' ? 'success' : ($account->authorization_status === 'needs_reauth' ? 'warning' : 'secondary') }}">{{ str_replace('_', ' ', strtoupper($account->authorization_status)) }}</span></td>
                                <td>
                                    <form method="post" action="{{ route('console.global-tests.cloud-shell-accounts.server', [$workspace->getKey(), $account->getKey()]) }}">
                                        @csrf
                                        @method('PUT')
                                        <label class="sr-only" for="cs-server-{{ $account->getKey() }}">PMTA server for {{ $account->email }}</label>
                                        <select id="cs-server-{{ $account->getKey() }}" name="managed_server_id" class="form-control form-control-sm mb-1">
                                            <option value="">No server assigned</option>
                                            @foreach ($servers as $server)
                                                <option value="{{ $server->getKey() }}" @selected((string) $account->managed_server_id === (string) $server->getKey())>{{ $server->name }} | {{ $server->ip_address }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn-command-action btn-sm">SAVE ASSOCIATION</button>
                                    </form>
                                    <small class="text-muted">Association only; no PMTA route is provisioned.</small>
                                </td>
                                <td>
                                    <span class="badge badge-light">{{ str_replace('_', ' ', strtoupper($account->environment_state)) }}</span>
                                    @if ($account->last_error_code)
                                        <br><small class="text-muted">{{ str_replace('_', ' ', $account->last_error_code) }}</small>
                                    @endif
                                </td>
                                <td>{{ $account->environment_observed_at?->format('Y-m-d H:i:s T') ?? 'Not checked' }}</td>
                                <td>
                                    @if ($latestEvent)
                                        {{ str_replace('_', ' ', strtoupper($latestEvent->event)) }}
                                        <br><small class="text-muted">{{ $latestEvent->created_at?->format('Y-m-d H:i:s T') }} · {{ str_replace('_', ' ', $latestEvent->status) }}</small>
                                        <details class="mt-1">
                                            <summary class="small">View last {{ $account->events->count() }} events</summary>
                                            <ul class="small mb-0 mt-1 pl-3">
                                                @foreach ($account->events as $event)
                                                    <li>{{ $event->created_at?->format('Y-m-d H:i:s T') }} · {{ str_replace('_', ' ', $event->event) }} · {{ str_replace('_', ' ', $event->status) }}@if ($event->error_code) ({{ str_replace('_', ' ', $event->error_code) }})@endif</li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @else
                                        <span class="text-muted">No events yet</span>
                                    @endif
                                </td>
                                <td class="text-nowrap">
                                    @if ($account->authorization_status === 'authorized')
                                        <form method="post" action="{{ route('console.global-tests.cloud-shell-accounts.inspect', [$workspace->getKey(), $account->getKey()]) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn-command-action btn-sm" {{ $oauthConfigured ? '' : 'disabled' }}>
                                                <i class="fas fa-sync-alt mr-1" aria-hidden="true"></i>INSPECT
                                            </button>
                                        </form>
                                    @else
                                        <a class="btn-command-action btn-sm {{ $oauthConfigured ? '' : 'disabled' }}"
                                           @if ($oauthConfigured) href="{{ route('console.global-tests.cloud-shell-accounts.connect', [$workspace->getKey(), 'account' => $account->getKey()]) }}" @else aria-disabled="true" tabindex="-1" @endif>
                                            <i class="fas fa-redo mr-1" aria-hidden="true"></i>REAUTHORIZE
                                        </a>
                                    @endif
                                    @if ($account->authorization_status !== 'disconnected')
                                        <form method="post" action="{{ route('console.global-tests.cloud-shell-accounts.disconnect', [$workspace->getKey(), $account->getKey()]) }}" class="d-inline" onsubmit="return confirm('Disconnect this Google account and clear AlphaLink tokens?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-command-action btn-sm"><i class="fas fa-unlink mr-1" aria-hidden="true"></i>DISCONNECT</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-5">No Google accounts are linked to your operator identity in this workspace.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
