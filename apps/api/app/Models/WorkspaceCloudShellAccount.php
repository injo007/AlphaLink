<?php

namespace App\Models;

use Database\Factories\WorkspaceCloudShellAccountFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkspaceCloudShellAccount extends Model
{
    /** @use HasFactory<WorkspaceCloudShellAccountFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'workspace_id', 'user_id', 'google_subject', 'email', 'access_token', 'refresh_token',
        'token_expires_at', 'authorization_status', 'environment_state', 'environment_observed_at',
        'last_error_code', 'managed_server_id',
    ];

    protected $hidden = ['google_subject', 'access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'immutable_datetime',
            'environment_observed_at' => 'immutable_datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function managedServer(): BelongsTo
    {
        return $this->belongsTo(ManagedServer::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(WorkspaceCloudShellAccountEvent::class, 'account_id');
    }
}
