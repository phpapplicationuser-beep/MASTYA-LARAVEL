<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'weight_variant_id',
        'cutting_style_id',
        'product_name',
        'weight_label',
        'cutting_style_name',
        'price',
        'quantity',
        'total',
        'note',
        'size',

        // Product offer details
        'applied_offer_id',
        'is_free_offer',
        'offer_discount_amount',
        'offer_applied_price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'quantity' => 'integer',
        'total' => 'decimal:2',
        'is_free_offer' => 'boolean',
        'offer_discount_amount' => 'decimal:2',
        'offer_applied_price' => 'decimal:2',
    ];

    public function weightVariant()
    {
        return $this->belongsTo(
            ProductVariant::class,
            'weight_variant_id'
        )->withTrashed();
    }

    public function cuttingStyle()
    {
        return $this->belongsTo(CuttingStyle::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
    public function productOfferItem()
{
    return $this->hasOne(
        OrderProductOfferItem::class,
        'order_item_id'
    );
}

public function productOfferItems()
{
    return $this->hasMany(
        OrderProductOfferItem::class,
        'order_item_id'
    );
}
}
