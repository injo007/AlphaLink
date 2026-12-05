<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkspaceSeedBouncedEmail extends Model
{
    protected $fillable = [
        'workspace_id',
        'workspace_seed_list_id',
        'seed_list_name',
        'managed_server_id',
        'server_name',
        'email',
        'source',
        'reason',
        'bounced_at',
    ];

    protected function casts(): array
    {
        return [
            'bounced_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
