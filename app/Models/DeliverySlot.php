<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class DeliverySlot extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'start_time',
        'end_time',
        'delivery_start_time',
        'delivery_end_time',
        'max_orders',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected $appends = [
        'formatted_start_time',
        'formatted_end_time',
        'formatted_delivery_start_time',
        'formatted_delivery_end_time',
    ];

    /**
     * Days assigned to this slot
     */
    public function days()
    {
        return $this->hasMany(DeliverySlotDay::class)
            ->orderByRaw(
                "FIELD(day,'Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday')"
            );
    }

    public function orders()
    {
        return $this->hasMany(
            Order::class,
            'delivery_slot_id'
        );
    }
public function zoneDays()
{
    return $this->hasMany(
        \App\Models\DeliveryZoneSlotDay::class,
        'delivery_slot_id'
    );
}

    /**
     * Format time safely as 12-hour AM/PM.
     */
    private function formatTime($time)
    {
        if (!$time) {
            return null;
        }

        try {
            // Already contains seconds
            if (strlen($time) === 8) {
                return Carbon::createFromFormat('H:i:s', $time)
                    ->format('h:i A');
            }

            // HH:mm
            if (strlen($time) === 5) {
                return Carbon::createFromFormat('H:i', $time)
                    ->format('h:i A');
            }

            // Fallback
            return Carbon::parse($time)->format('h:i A');

        } catch (\Exception $e) {
            return $time;
        }
    }

    public function getFormattedStartTimeAttribute()
    {
        return $this->formatTime($this->start_time);
    }

    public function getFormattedEndTimeAttribute()
    {
        return $this->formatTime($this->end_time);
    }

    public function getFormattedDeliveryStartTimeAttribute()
    {
        return $this->formatTime($this->delivery_start_time);
    }

    public function getFormattedDeliveryEndTimeAttribute()
    {
        return $this->formatTime($this->delivery_end_time);
    }
}