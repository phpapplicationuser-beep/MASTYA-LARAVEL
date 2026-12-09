<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryProof extends Model
{
    protected $fillable = [
        'order_id',
        'delivery_agent_id',
        'image',
        'notes',
        'uploaded_at',
    ];

    protected $appends = [
        'image_url',
    ];

    protected $casts = [
        'uploaded_at' => 'datetime',
    ];

    public function getImageUrlAttribute()
    {
        if (!$this->image) {
            return null;
        }

        return asset('storage/' . $this->image);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function deliveryAgent()
    {
        return $this->belongsTo(DeliveryAgent::class);
    }
}