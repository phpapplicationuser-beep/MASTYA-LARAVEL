<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderProductOffer extends Model
{
    protected $table = 'order_product_offers';

    protected $fillable = [
        'order_id',
        'coupon_id',
        'offer_name',
        'offer_type',
        'offer_selection_mode',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(
            OrderProductOfferItem::class,
            'order_product_offer_id'
        );
    }
}
