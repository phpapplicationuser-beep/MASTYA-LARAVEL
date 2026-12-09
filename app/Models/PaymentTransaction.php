<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentTransaction extends Model
{
    protected $fillable = [
        'payment_id',
        'payment_method',   // New
        'gateway',          // New
        'transaction_id',
        'amount',
        'status',
        'remarks',          // New
        'received_by',      // New
        'received_at',      // New
        'response'
    ];

    protected $casts = [
        'response' => 'array'
    ];

    public function payment()
    {
        return $this->belongsTo(
            Payment::class,
            'payment_id'
        );
    }
}