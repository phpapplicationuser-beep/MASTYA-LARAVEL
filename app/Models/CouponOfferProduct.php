<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CouponOfferProduct extends Model
{
    protected $table = 'coupon_offer_products';

    protected $fillable = [
        'coupon_id',
        'product_id',
        'product_variant_id',
        'is_free_product',
        'offer_quantity',
        'offer_unit',
        'offer_price',
    ];

    protected $casts = [
        'is_free_product' => 'boolean',
        'offer_quantity' => 'decimal:2',
        'offer_price' => 'decimal:2',
    ];

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(
            ProductVariant::class,
            'product_variant_id'
        );
    }
}