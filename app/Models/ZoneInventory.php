<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ZoneInventory extends Model
{
    use SoftDeletes;

    protected $table = 'zone_inventory';

    protected $fillable = [
        'delivery_zone_id',
        'product_id',
        'product_variant_id',
        'stock',
        'stock_status',
    ];

    protected $casts = [
        'stock' => 'integer',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(
            ProductVariant::class,
            'product_variant_id'
        )->withTrashed();
    }

    public function deliveryZone()
    {
        return $this->belongsTo(
            DeliveryZone::class,
            'delivery_zone_id'
        );
    }
    
    public function zone()
    {
        return $this->belongsTo(
            DeliveryZone::class,
            'delivery_zone_id'
        );
    }
}