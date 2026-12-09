<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class DeliveryAgent extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'profile_image',
        'vehicle_number',
        'is_active',
        'is_available',
        'current_latitude',
        'current_longitude',
        'fcm_token'
    ];

    protected $hidden = [
        'password'
    ];

    public function orders()
    {
        return $this->hasMany(
            Order::class,
            'delivery_agent_id'
        );
    }

    protected $appends = ['profile_image_url'];

    public function getProfileImageUrlAttribute()
    {
        $default = asset('user.png');

        if (empty($this->profile_image)) {
            return $default;
        }

        if (filter_var($this->profile_image, FILTER_VALIDATE_URL)) {
            return $this->profile_image;
        }

        return asset('storage/' . ltrim($this->profile_image, '/'));
    }

    public function locations()
    {
        return $this->hasMany(DeliveryAgentLocation::class)
            ->latest();
    }

    public function latestLocation()
    {
        return $this->hasOne(DeliveryAgentLocation::class)
            ->latestOfMany();
    }
}
