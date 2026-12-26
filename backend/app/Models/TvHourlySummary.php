<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TvHourlySummary extends Model
{
    protected $fillable = [
        'business_date',
        'hour',
        'location_type',
        'location_id',
        'branch_id',
        'online_shop_id',
        'sales_omset',
        'omset_bersih',
        'transaction_count',
        'unit_count',
        'dp_amount',
        'pelunasan_dp_amount',
        'refund_amount',
        'refund_count',
        'ab_amount',
        'ab_count',
        'computed_at',
    ];

    protected $casts = [
        'business_date' => 'date:Y-m-d',
        'hour' => 'integer',
        'location_id' => 'integer',
        'branch_id' => 'integer',
        'online_shop_id' => 'integer',
        'sales_omset' => 'float',
        'omset_bersih' => 'float',
        'transaction_count' => 'integer',
        'unit_count' => 'integer',
        'dp_amount' => 'float',
        'pelunasan_dp_amount' => 'float',
        'refund_amount' => 'float',
        'refund_count' => 'integer',
        'ab_amount' => 'float',
        'ab_count' => 'integer',
        'computed_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function onlineShop(): BelongsTo
    {
        return $this->belongsTo(OnlineShop::class);
    }
}
