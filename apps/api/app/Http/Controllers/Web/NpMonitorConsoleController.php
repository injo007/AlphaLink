<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Campaign;
use App\Models\ManagedServer;
use App\Models\Workspace;
use App\Services\Authorization\WorkspaceAccess;
use App\Services\Infrastructure\AlphaLinkNpMonitorClient;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

class NpMonitorConsoleController extends Controller
{
    public function index(Request $request, string $workspaceId): View
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId);

        $servers = $workspace->managedServers()
            ->where('is_active', true)
            ->where('is_installed', true)
            ->where('mta_engine', 'np')
            ->orderBy('name')
            ->get(['id', 'name', 'ip_address', 'np_monitor_port', 'mta_engine', 'updated_at']);

        $selectedServerId = (string) $request->query('server_id', (string) ($servers->first()?->getKey() ?? ''));

        $sends = Campaign::query()
            ->where('workspace_id', $workspace->getKey())
            ->whereIn('status', ['running', 'queued', 'paused', 'scheduled'])
            ->latest('updated_at')
            ->limit(25)
            ->get(['id', 'name', 'kind', 'status', 'send_progress', 'updated_at']);

        return view('console.np-monitor.index', [
            'workspace' => $workspace,
            'servers' => $servers,
            'selectedServerId' => $selectedServerId,
            'sends' => $sends,
        ]);
    }

    public function status(Request $request, string $workspaceId, string $serverId, AlphaLinkNpMonitorClient $client): JsonResponse
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId);
        $server = $this->npServer($workspace, $serverId);

        try {
            return response()->json(['ok' => true, 'data' => $client->status($server)]);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 502);
        }
    }

    public function queues(Request $request, string $workspaceId, string $serverId, AlphaLinkNpMonitorClient $client): JsonResponse
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId);
        $server = $this->npServer($workspace, $serverId);

        try {
            return response()->json(['ok' => true, 'data' => $client->queues($server)]);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 502);
        }
    }

    public function logs(Request $request, string $workspaceId, string $serverId, AlphaLinkNpMonitorClient $client): JsonResponse
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId);
        $server = $this->npServer($workspace, $serverId);

        try {
            $limit = (int) $request->query('limit', 150);

            return response()->json(['ok' => true, 'data' => $client->logs($server, $limit)]);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 502);
        }
    }

    public function action(Request $request, string $workspaceId, string $serverId, AlphaLinkNpMonitorClient $client): JsonResponse
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId, ['owner', 'admin', 'operator']);
        $server = $this->npServer($workspace, $serverId);

        $data = $request->validate([
            'action' => ['required', 'string', Rule::in([
                'flush', 'pause_all', 'resume_all', 'delete_deferred', 'delete_all',
                'delete_id', 'hold_id', 'release_id', 'pause_domain', 'resume_domain', 'flush_domain', 'delete_domain', 'reset', 'restart',
            ])],
            'target' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $client->action($server, $data['action'], $data['target'] ?? null);

            AuditEvent::query()->create([
                'workspace_id' => $workspace->getKey(),
                'actor_user_id' => $request->user()->getKey(),
                'action' => 'np_monitor.'.$data['action'],
                'subject_type' => 'managed_server',
                'subject_id' => (string) $server->getKey(),
                'request_id' => $request->attributes->get('request_id'),
                'properties' => ['target' => $data['target'] ?? null, 'result' => $result],
                'occurred_at' => now(),
            ]);

            return response()->json(['ok' => true, 'data' => $result]);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 502);
        }
    }

    public function controlSend(Request $request, string $workspaceId): JsonResponse
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId, ['owner', 'admin', 'operator']);

        $data = $request->validate([
            'campaign_id' => ['required', 'string'],
            'action' => ['required', 'string', Rule::in(['pause', 'resume', 'schedule'])],
            'scheduled_for' => ['nullable', 'date'],
        ]);

        $campaign = Campaign::query()
            ->where('workspace_id', $workspace->getKey())
            ->whereKey($data['campaign_id'])
            ->firstOrFail();

        if ($data['action'] === 'pause') {
            $campaign->forceFill(['status' => 'paused'])->saveOrFail();
        } elseif ($data['action'] === 'resume') {
            $campaign->forceFill(['status' => 'running'])->saveOrFail();
        } elseif ($data['action'] === 'schedule') {
            $campaign->forceFill(['status' => 'scheduled'])->saveOrFail();
        }

        AuditEvent::query()->create([
            'workspace_id' => $workspace->getKey(),
            'actor_user_id' => $request->user()->getKey(),
            'action' => 'np_monitor.send_'.$data['action'],
            'subject_type' => 'campaign',
            'subject_id' => (string) $campaign->getKey(),
            'request_id' => $request->attributes->get('request_id'),
            'properties' => ['status' => $campaign->status],
            'occurred_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'message' => sprintf('Campaign %s updated to %s.', $campaign->name, $campaign->status),
            'status' => $campaign->status,
        ]);
    }

    public function bulkAction(Request $request, string $workspaceId, AlphaLinkNpMonitorClient $client): JsonResponse
    {
        $workspace = app(WorkspaceAccess::class)->find($request->user(), $workspaceId, ['owner', 'admin', 'operator']);

        $data = $request->validate([
            'server_ids' => ['required', 'array', 'min:1'],
            'server_ids.*' => ['required', 'uuid'],
            'action' => ['required', 'string', Rule::in(['pause', 'resume', 'flush', 'delete', 'clear', 'reset', 'restart'])],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:255'],
        ]);

        $servers = $workspace->managedServers()
            ->where('is_active', true)
            ->where('mta_engine', 'np')
            ->whereIn('id', $data['server_ids'])
            ->get();

        $tags = array_values(array_filter(
            array_map('trim', (array) ($data['tags'] ?? [])),
            static fn (string $t): bool => $t !== '' && $t !== '*/*' && $t !== '*',
        ));
        $results = [];

        foreach ($servers as $server) {
            try {
                if ($tags === []) {
                    $mapped = match ($data['action']) {
                        'pause' => 'pause_all',
                        'resume' => 'resume_all',
                        'flush' => 'flush',
                        'delete' => 'delete_deferred',
                        'clear' => 'delete_all',
                        'reset' => 'reset',
                        'restart' => 'restart',
                    };
                    $res = $client->action($server, $mapped);
                    $results[] = ['server' => $server->name, 'ok' => true, 'message' => $res['message'] ?? 'OK'];
                } else {
                    foreach ($tags as $tag) {
                        $mapped = match ($data['action']) {
                            'pause' => 'pause_domain',
                            'resume' => 'resume_domain',
                            'flush' => 'flush_domain',
                            'delete', 'clear' => 'delete_domain',
                            'reset' => 'reset',
                            'restart' => 'restart',
                        };
                        $res = $client->action($server, $mapped, $tag);
                        $results[] = ['server' => $server->name, 'target' => $tag, 'ok' => true, 'message' => $res['message'] ?? 'OK'];
                    }
                }
            } catch (Throwable $exception) {
                $results[] = ['server' => $server->name, 'ok' => false, 'message' => $exception->getMessage()];
            }
        }

        return response()->json([
            'ok' => collect($results)->every(fn (array $r): bool => $r['ok']),
            'results' => $results,
            'message' => collect($results)->map(fn (array $r): string => "{$r['server']}: {$r['message']}")->implode(' | '),
        ]);
    }

    private function npServer(Workspace $workspace, string $serverId): ManagedServer
    {
        return $workspace->managedServers()
            ->where('is_active', true)
            ->where('mta_engine', 'np')
            ->whereKey($serverId)
            ->firstOrFail();
    }
}
