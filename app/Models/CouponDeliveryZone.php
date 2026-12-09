<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CouponDeliveryZone extends Model
{
    protected $table = 'coupon_delivery_zones';

    protected $fillable = [
        'coupon_id',
        'delivery_zone_id',
    ];

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(
            DeliveryZone::class,
            'delivery_zone_id'
        );
    }
}
