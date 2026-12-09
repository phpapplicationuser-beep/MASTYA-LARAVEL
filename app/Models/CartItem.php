<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartItem extends Model
{
    protected $fillable = [
        'cart_id',
        'product_id',
        'weight_variant_id',
        'cutting_style_id',
        'quantity',
        'price',
        'note',
        'size',
        'offer_discount_amount',
        'offer_applied_price',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'price' => 'decimal:2',
        'offer_discount_amount' => 'decimal:2',
        'offer_applied_price' => 'decimal:2',
        'is_free_offer' => 'boolean',
    ];

    public function cart()
    {
        return $this->belongsTo(Cart::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function weightVariant()
    {
        return $this->belongsTo(
            ProductVariant::class,
            'weight_variant_id'
        );
    }

    public function cuttingStyle()
    {
        return $this->belongsTo(CuttingStyle::class);
    }
}
