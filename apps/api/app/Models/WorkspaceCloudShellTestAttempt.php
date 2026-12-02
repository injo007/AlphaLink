<?php

namespace App\Models;

use Database\Factories\WorkspaceCloudShellTestAttemptFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkspaceCloudShellTestAttempt extends Model
{
    /** @use HasFactory<WorkspaceCloudShellTestAttemptFactory> */
    use HasFactory, HasUuids;

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_FORWARDING = 'forwarding';

    public const STATUS_ACCEPTED = 'downstream_accepted';

    public const STATUS_REJECTED = 'downstream_rejected';

    public const STATUS_DEFERRED = 'downstream_deferred';

    public const STATUS_UNKNOWN = 'outcome_unknown';

    protected $fillable = [
        'workspace_id', 'account_id', 'managed_server_id', 'actor_user_id',
        'recipient_sha256', 'message_sha256', 'idempotency_key_hash',
        'status', 'smtp_reply_code', 'outbound_claimed_at', 'resolved_at',
    ];

    protected $hidden = ['recipient_sha256', 'message_sha256', 'idempotency_key_hash'];

    protected function casts(): array
    {
        return [
            'outbound_claimed_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WorkspaceCloudShellAccount::class, 'account_id');
    }

    public function managedServer(): BelongsTo
    {
        return $this->belongsTo(ManagedServer::class);
    }
}
