<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'product_id',
        'price',
        'manage_stock',
        'stock_status',
        'weight',
        'size',
        'stock',
        'is_available',
    ];

    protected $casts = [
        'price'        => 'float',
        'stock'        => 'integer',
        'is_available' => 'boolean',
        'manage_stock' => 'boolean',
    ];

    protected $appends = [
        'available_stock',
        'total_zone_stock',
        'calculated_stock_status',
        'effective_price',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function inventories()
    {
        return $this->hasMany(
            ZoneInventory::class,
            'product_variant_id'
        );
    }

    public function getTotalZoneStockAttribute()
    {
        if (!$this->manage_stock) {
            return null;
        }

        return (int) $this->inventories()->sum('stock');
    }

    public function getAvailableStockAttribute()
    {
        return $this->total_zone_stock;
    }

    public function getCalculatedStockStatusAttribute()
    {
        if (!$this->manage_stock) {
            return 'in_stock';
        }

        return $this->total_zone_stock > 0
            ? 'in_stock'
            : 'out_of_stock';
    }

    public function getEffectivePriceAttribute()
    {
        return (float) $this->price;
    }
}