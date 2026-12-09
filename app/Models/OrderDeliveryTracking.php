<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderDeliveryTracking extends Model
{
    protected $fillable = [
        'order_id',
        'delivery_agent_id',
        'is_active',
        'started_at',
        'stopped_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'started_at' => 'datetime',
        'stopped_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function deliveryAgent()
    {
        return $this->belongsTo(DeliveryAgent::class);
    }
}
