<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Distributor extends Model
{
    use HasFactory;

    public const REPORT_CATEGORIES = [
        'hp',
        'apple_lux',
        'accessories',
        'apply',
        'debs',
        'arcis',
        'dokter_pstore',
        'laptop',
        'tv',
        'sim_card',
        'jaringan',
        'jasa',
        'inventaris_toko',
        'pspatu',
        'psshion',
        'icloud',
        'others',
    ];

    protected static function booted(): void
    {
        static::saved(function () {
            \Illuminate\Support\Facades\Cache::increment('audit_sales_cache_version');
        });
        static::deleted(function () {
            \Illuminate\Support\Facades\Cache::increment('audit_sales_cache_version');
        });
    }

    protected $fillable = [
        'name',
        'report_category',
        'code',
        'contact_person',
        'phone',
        'email',
        'address',
        'is_active',
        'allowed_brands',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'allowed_brands' => 'array',
    ];
}
