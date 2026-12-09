<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryAgentLocation extends Model
{
    protected $fillable = [
        'delivery_agent_id',
        'latitude',
        'longitude'
    ];

    public function deliveryAgent()
    {
        return $this->belongsTo(DeliveryAgent::class);
    }
}