<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderProductOfferItem extends Model
{
    protected $table = 'order_product_offer_items';

    protected $fillable = [
        'order_product_offer_id',
        'order_item_id',
        'product_id',
        'product_variant_id',
        'cart_item_id',
        'product_name',
        'weight_label',
        'original_price',
        'offer_quantity',
        'offer_unit',
        'offer_price',
        'is_free_product',
        'discount_amount',
    ];

    protected $casts = [
        'original_price' => 'decimal:2',
        'offer_quantity' => 'decimal:2',
        'offer_price' => 'decimal:2',
        'is_free_product' => 'boolean',
        'discount_amount' => 'decimal:2',
    ];

    public function orderProductOffer(): BelongsTo
    {
        return $this->belongsTo(
            OrderProductOffer::class,
            'order_product_offer_id'
        );
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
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
}
