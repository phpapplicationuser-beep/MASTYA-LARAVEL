<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeliverySlotDay extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_slot_id',
        'day',
        'is_holiday',
    ];

    protected $casts = [
        'is_holiday' => 'boolean',
    ];

    /**
     * Parent Delivery Slot
     */
    public function deliverySlot()
    {
        return $this->belongsTo(DeliverySlot::class);
    }
}