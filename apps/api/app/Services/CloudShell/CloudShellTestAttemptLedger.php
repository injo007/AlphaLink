<?php

namespace App\Services\CloudShell;

use App\Models\ManagedServer;
use App\Models\User;
use App\Models\WorkspaceCloudShellAccount;
use App\Models\WorkspaceCloudShellTestAttempt as Attempt;
use App\Services\Authorization\WorkspaceAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Durable, non-replayable reservation. This service performs no network I/O. */
class CloudShellTestAttemptLedger
{
    public function __construct(private readonly WorkspaceAccess $access) {}

    public function reserve(User $actor, string $workspaceId, string $accountId, string $serverId, string $recipientDigest, string $messageDigest, string $idempotencyKey): Attempt
    {
        abort_unless(Str::isUuid($idempotencyKey), 422);
        $this->assertDigest($recipientDigest);
        $this->assertDigest($messageDigest);
        $workspace = $this->access->find($actor, $workspaceId);
        $role = (string) $workspace->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin', 'operator'], true), 403);

        return DB::transaction(function () use ($actor, $workspaceId, $accountId, $serverId, $recipientDigest, $messageDigest, $idempotencyKey, $role): Attempt {
            $account = WorkspaceCloudShellAccount::query()->where('workspace_id', $workspaceId)
                ->where('user_id', $actor->getKey())->whereKey($accountId)->lockForUpdate()->firstOrFail();
            abort_unless($account->authorization_status === 'authorized' && $account->managed_server_id === $serverId, 409);
            $server = ManagedServer::query()->where('workspace_id', $workspaceId)->whereKey($serverId)
                ->where('is_active', true)->where('is_installed', true)
                ->when($role === 'operator', fn ($query) => $query->whereHas('allowedUsers', fn ($users) => $users->whereKey($actor->getKey())))
                ->firstOrFail();
            abort_unless($server->getKey() === $account->managed_server_id, 409);

            $keyHash = hash('sha256', $workspaceId.':'.$idempotencyKey);
            $existing = Attempt::query()->where('idempotency_key_hash', $keyHash)->first();
            if ($existing) {
                abort_unless($existing->workspace_id === $workspaceId && $existing->account_id === $accountId
                    && $existing->managed_server_id === $serverId && $existing->actor_user_id === $actor->getKey()
                    && $existing->recipient_sha256 === $recipientDigest && $existing->message_sha256 === $messageDigest, 409);

                return $existing;
            }
            $unresolved = Attempt::query()->where('workspace_id', $workspaceId)
                ->where('account_id', $accountId)->where('recipient_sha256', $recipientDigest)
                ->whereIn('status', [Attempt::STATUS_RESERVED, Attempt::STATUS_FORWARDING, Attempt::STATUS_DEFERRED, Attempt::STATUS_UNKNOWN])->exists();
            abort_if($unresolved, 409, 'A CS attempt for this account and recipient is unresolved; outbound replay is not permitted.');

            return Attempt::query()->create([
                'workspace_id' => $workspaceId, 'account_id' => $accountId, 'managed_server_id' => $serverId,
                'actor_user_id' => $actor->getKey(), 'recipient_sha256' => $recipientDigest,
                'message_sha256' => $messageDigest, 'idempotency_key_hash' => $keyHash,
                'status' => Attempt::STATUS_RESERVED,
            ]);
        });
    }

    /** A crashed claimant is never made claimable again. */
    public function claimOutbound(string $workspaceId, string $accountId, int $actorId, string $attemptId, string $messageDigest): bool
    {
        $this->assertDigest($messageDigest);

        return Attempt::query()->whereKey($attemptId)->where('workspace_id', $workspaceId)
            ->where('account_id', $accountId)->where('actor_user_id', $actorId)->where('message_sha256', $messageDigest)
            ->where('status', Attempt::STATUS_RESERVED)
            ->whereHas('account', fn ($query) => $query->where('authorization_status', 'authorized')
                ->whereColumn('managed_server_id', 'workspace_cloud_shell_test_attempts.managed_server_id'))
            ->whereHas('managedServer', fn ($query) => $query->where('is_active', true)->where('is_installed', true))
            ->update(['status' => Attempt::STATUS_FORWARDING, 'outbound_claimed_at' => now()]) === 1;
    }

    public function finish(string $workspaceId, string $attemptId, string $outcome, ?int $smtpReplyCode): bool
    {
        $valid = match ($outcome) {
            Attempt::STATUS_ACCEPTED => $smtpReplyCode !== null && $smtpReplyCode >= 200 && $smtpReplyCode < 300,
            Attempt::STATUS_REJECTED => $smtpReplyCode !== null && $smtpReplyCode >= 500 && $smtpReplyCode < 600,
            Attempt::STATUS_DEFERRED => $smtpReplyCode !== null && $smtpReplyCode >= 400 && $smtpReplyCode < 500,
            Attempt::STATUS_UNKNOWN => $smtpReplyCode === null,
            default => false,
        };
        abort_unless($valid, 422);

        return Attempt::query()->whereKey($attemptId)->where('workspace_id', $workspaceId)
            ->where('status', Attempt::STATUS_FORWARDING)
            ->update(['status' => $outcome, 'smtp_reply_code' => $smtpReplyCode, 'resolved_at' => now()]) === 1;
    }

    public function expireStaleClaims(string $workspaceId, int $ageSeconds): int
    {
        abort_unless($ageSeconds >= 1, 422);

        return Attempt::query()->where('workspace_id', $workspaceId)
            ->where('status', Attempt::STATUS_FORWARDING)
            ->where('outbound_claimed_at', '<=', now()->subSeconds($ageSeconds))
            ->update(['status' => Attempt::STATUS_UNKNOWN, 'resolved_at' => now()]);
    }

    private function assertDigest(string $digest): void
    {
        abort_unless((bool) preg_match('/^[0-9a-f]{64}$/D', $digest), 422);
    }
}
