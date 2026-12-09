<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Cart extends Model
{
    protected $fillable = [
        'user_id',
        'coupon_id',
        'item_total',
        'subtotal',
        'product_offer_savings',
        'coupon_discount',
        'tax_amount',
        'delivery_charge',
        'additional_charges',
        'grand_total',
        'delivery_zone_id',
        'delivery_distance_km',
    ];

    protected $casts = [
        'item_total' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'product_offer_savings' => 'decimal:2',
        'coupon_discount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'additional_charges' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'delivery_distance_km' => 'decimal:2',
    ];

    public function items()
    {
        return $this->hasMany(CartItem::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }
}
