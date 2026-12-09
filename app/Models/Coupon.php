<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Coupon extends Model
{
    protected $fillable = [
        'code',
        'offer_type',
        'platform',

        // Discount details
        'discount_type',
        'discount_value',
        'maximum_discount_amount',
        'minimum_order_amount',

        // Product offer settings
        'auto_apply',
        'offer_selection_mode',
        'max_selectable_products',

        // Legacy single-product fields
        'product_id',
        'product_variant_id',
        'is_free_product',
        'offer_quantity',
        'offer_unit',
        'offer_price',

        // Usage limits
        'usage_limit',
        'user_usage_limit',
        'used_count',
        'usage_cooldown_value',
        'usage_cooldown_unit',

        // Validity
        'starts_at',
        'expires_at',
        'is_active',
    ];


    protected $casts = [
        'discount_value' => 'decimal:2',
        'maximum_discount_amount' => 'decimal:2',
        'minimum_order_amount' => 'decimal:2',

        'offer_quantity' => 'decimal:2',
        'offer_price' => 'decimal:2',

        'is_free_product' => 'boolean',
        'is_active' => 'boolean',

        'usage_limit' => 'integer',
        'user_usage_limit' => 'integer',
        'used_count' => 'integer',
        'usage_cooldown_value' => 'decimal:2',

        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'coupon_id');
    }

    public function deliveryZones(): BelongsToMany
    {
        return $this->belongsToMany(
            DeliveryZone::class,
            'coupon_delivery_zones',
            'coupon_id',
            'delivery_zone_id'
        )->withTimestamps();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(
            ProductVariant::class,
            'product_variant_id'
        );
    }

    public function offerProducts(): HasMany
    {
        return $this->hasMany(
            CouponOfferProduct::class,
            'coupon_id'
        );
    }

    public function cartProductOffers(): HasMany
    {
        return $this->hasMany(
            CartProductOffer::class,
            'offer_id'
        );
    }

    public function isAvailable(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        $now = now();

        if ($this->starts_at && $now->lt($this->starts_at)) {
            return false;
        }

        if ($this->expires_at && $now->gt($this->expires_at)) {
            return false;
        }

        if (
            $this->usage_limit !== null &&
            $this->used_count >= $this->usage_limit
        ) {
            return false;
        }

        return true;
    }



    public function usages(): HasMany
    {
        return $this->hasMany(CouponUsage::class, 'coupon_id');
    }

    

public function productOfferOrders(): HasMany
{
    return $this->hasMany(OrderProductOffer::class, 'coupon_id');
}
}
