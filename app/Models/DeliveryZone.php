<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
class DeliveryZone extends Model
{
    protected $fillable = [
        'name',
        'pincode',
        'latitude',
        'longitude',
        'address',
        'max_distance_km',
        'delivery_charge',
        'is_active',
        'pause_orders',
    ];
    protected $casts = [
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'max_distance_km' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'is_active' => 'boolean',
        'pause_orders' => 'boolean',
    ];

    public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'delivery_zone_product'
        );
    }

    public function inventories()
    {
        return $this->hasMany(ZoneInventory::class);
    }

    public function distanceRules()
    {
        return $this->hasMany(
            DeliveryZoneDistanceRule::class,
            'delivery_zone_id'
        )->orderBy('from_km');
    }


    public function coupons(): BelongsToMany
    {
        return $this->belongsToMany(
            Coupon::class,
            'coupon_delivery_zones',
            'delivery_zone_id',
            'coupon_id'
        )->withTimestamps();
    }
}