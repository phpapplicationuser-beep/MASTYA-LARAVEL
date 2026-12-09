<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderStatusHistory extends Model
{
    protected $fillable = [
        'order_id',
        'status',
        'remarks',
        'updated_by_admin_id',
        'updated_by_delivery_agent_id',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'updated_by_admin_id');
    }

    public function deliveryAgent()
    {
        return $this->belongsTo(User::class, 'updated_by_delivery_agent_id');
    }
}