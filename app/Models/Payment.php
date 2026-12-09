<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $fillable = [
        'order_id',
        'transaction_id',
        'gateway',
        'payment_method',
        'status',
        'amount',
        'paid_amount',        // New
        'balance_amount',     // New
        'gateway_response',
        'paid_at'
    ];

    protected $casts = [
        'gateway_response' => 'array',
        'paid_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function transactions()
    {
        return $this->hasMany(
            PaymentTransaction::class,
            'payment_id'
        );
    }
    public function refunds()
{
    return $this->hasMany(Refund::class);
}
}