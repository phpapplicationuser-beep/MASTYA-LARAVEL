<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number',
        'user_id',
        'delivery_zone_id',
        'customer_address_id',
        'coupon_id',
        'delivery_slot_id',
        'delivery_date',
        'delivery_day',
        'delivery_agent_id',

        'status',
        'payment_method',
        'payment_status',

        // Bill details
        'item_total',
        'subtotal',
        'product_offer_savings',
        'coupon_discount',
        'tax_amount',
        'delivery_charge',
        'additional_charges',
        'discount_amount',
        'total_amount',
        'delivery_distance_km',

        'confirmed_at',
        'out_for_delivery_at',
        'delivered_at',
        'cancelled_at',
        'cancelled_reason',
        'order_through',
    ];

    protected $casts = [
        'delivery_date' => 'date:Y-m-d',
        'cancelled_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'out_for_delivery_at' => 'datetime',
        'delivered_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',

        'item_total' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'product_offer_savings' => 'decimal:2',
        'coupon_discount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'additional_charges' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'delivery_distance_km' => 'decimal:2',
    ];

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function address()
    {
        return $this->belongsTo(
            CustomerAddress::class,
            'customer_address_id'
        );
    }

    public function customerAddress()
    {
        return $this->belongsTo(
            CustomerAddress::class,
            'customer_address_id'
        );
    }

    public function deliveryAgent()
    {
        return $this->belongsTo(DeliveryAgent::class);
    }

    public function slot()
    {
        return $this->belongsTo(
            DeliverySlot::class,
            'delivery_slot_id'
        );
    }

    public function deliverySlot()
    {
        return $this->belongsTo(
            DeliverySlot::class,
            'delivery_slot_id'
        );
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function coupon()
    {
        return $this->belongsTo(
            Coupon::class,
            'coupon_id'
        );
    }

    public function proof()
    {
        return $this->hasOne(DeliveryProof::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(
            OrderStatusHistory::class,
            'order_id'
        )->latest();
    }

    public function deliveryZone()
    {
        return $this->belongsTo(
            DeliveryZone::class,
            'delivery_zone_id'
        );
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    public function paymentTransactions()
    {
        return $this->hasManyThrough(
            PaymentTransaction::class,
            Payment::class
        );
    }
public function couponUsage(): HasOne
{
    return $this->hasOne(CouponUsage::class, 'order_id');
}
    public function complaints()
    {
        return $this->hasMany(Complaint::class);
    }

    public function callbackRequests()
    {
        return $this->hasMany(CallbackRequest::class);
    }

    public function productOffers()
    {
        return $this->hasMany(
            OrderProductOffer::class,
            'order_id'
        );
    }


public function deliveryTracking()
{
    return $this->hasOne(
        OrderDeliveryTracking::class,
        'order_id'
    );
}

}
