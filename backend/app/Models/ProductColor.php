<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductColor extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_type_id',
        'condition',
        'ram',
        'storage',
        'color',
    ];

    public function productType()
    {
        return $this->belongsTo(ProductType::class);
    }
}
