<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryZoneDistanceRule extends Model
{
    protected $fillable = [
        'delivery_zone_id',
        'from_km',
        'to_km',
        'delivery_charge',
        'minimum_order_amount',
        'free_delivery_above',
    ];

    protected $casts = [
        'delivery_zone_id' => 'integer',
        'from_km' => 'float',
        'to_km' => 'float',
        'delivery_charge' => 'float',
        'minimum_order_amount' => 'float',
        'free_delivery_above' => 'float',
    ];

    public function zone()
    {
        return $this->belongsTo(
            DeliveryZone::class,
            'delivery_zone_id'
        );
    }
}