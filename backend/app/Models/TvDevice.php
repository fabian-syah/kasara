<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TvDevice extends Model
{
    public const HEARTBEAT_TIMEOUT_SECONDS = 90;

    protected $fillable = [
        'device_uuid',
        'name',
        'branch_id',
        'pairing_code',
        'pairing_expires_at',
        'token_hash',
        'is_revoked',
        'app_version',
        'platform',
        'current_page',
        'online_since',
        'last_seen_at',
        'paired_at',
        'paired_by',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'pairing_expires_at' => 'datetime',
        'is_revoked' => 'boolean',
        'online_since' => 'datetime',
        'last_seen_at' => 'datetime',
        'paired_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function pairedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paired_by');
    }

    public function isOnline(): bool
    {
        if ($this->is_revoked || !$this->last_seen_at) {
            return false;
        }

        return $this->last_seen_at->utc()->greaterThanOrEqualTo(now()->utc()->subSeconds(self::HEARTBEAT_TIMEOUT_SECONDS));
    }

    public static function normalizePlatform(?string $platform, bool $hasPairedUser = false): string
    {
        $val = strtolower(trim((string) $platform));
        if ($val === 'web' || $val === 'flutter') {
            return $val;
        }
        return $hasPairedUser ? 'web' : 'flutter';
    }

    public static function nextAutoName(?int $branchId, ?string $branchName = null): string
    {
        $label = $branchName ? trim($branchName) : 'Pusat';
        $prefix = "TV {$label}";

        $query = self::query();
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        } else {
            $query->whereNull('branch_id');
        }

        $count = $query->count();
        return "{$prefix} " . ($count + 1);
    }
}
