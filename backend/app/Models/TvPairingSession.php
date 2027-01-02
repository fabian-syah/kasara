<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TvPairingSession extends Model
{
    protected $fillable = [
        'device_uuid',
        'platform',
        'app_version',
        'pairing_code',
        'pairing_secret_hash',
        'expires_at',
        'approved_at',
        'approved_by',
        'assigned_branch_id',
        'pending_token_encrypted',
        'consumed_at',
    ];

    protected $hidden = [
        'pairing_secret_hash',
        'pending_token_encrypted',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'approved_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'assigned_branch_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->utc()->isPast();
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }
}
