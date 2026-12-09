<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    protected $fillable = [
        'user_id',
        'delivery_zone_id',
        'receiver_type',
        'notification_scope',
        'type',
        'title',
        'message',
        'reference_id',
        'reference_type',
        'push_sent',
        'is_low_stock',
        'read_at'
    ];

    protected $casts = [
        'push_sent' => 'boolean',
        'is_low_stock' => 'boolean',
    ];

    
public function deliveryZone()
{
    return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
}
}