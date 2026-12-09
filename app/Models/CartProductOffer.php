<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartProductOffer extends Model
{
    protected $table = 'cart_product_offers';

    protected $fillable = [
        'cart_id',
        'offer_id',
        'cart_item_id',
    ];

    public function cart()
    {
        return $this->belongsTo(Cart::class, 'cart_id');
    }

    public function offer()
    {
        return $this->belongsTo(Coupon::class, 'offer_id');
    }

    public function cartItem()
    {
        return $this->belongsTo(CartItem::class, 'cart_item_id');
    }
}
