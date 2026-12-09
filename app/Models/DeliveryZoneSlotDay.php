<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryZoneSlotDay extends Model
{
    protected $table = 'delivery_zone_slot_days';

    protected $fillable = [
        'delivery_zone_id',
        'delivery_slot_id',
        'day',
        'is_holiday',
        'max_orders',
    ];

    protected $casts = [
        'is_holiday' => 'boolean',
        'max_orders' => 'integer',
    ];

    public function deliveryZone()
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function deliverySlot()
    {
        return $this->belongsTo(DeliverySlot::class);
    }
}