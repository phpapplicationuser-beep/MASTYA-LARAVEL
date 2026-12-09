<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'profile_image',
        'login_provider',
        'provider_id',
        'is_phone_verified',
        'is_active',
        'wallet_balance',
        'gender',
        'date_of_birth',
        'device_tokens',
        'latitude',
        'longitude',
        'current_address',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $appends = [
        'profile_image_url',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'device_tokens' => 'array',
            'wallet_balance' => 'decimal:2',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Customer relationships
    |--------------------------------------------------------------------------
    */

    public function addresses()
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function cart()
    {
        return $this->hasOne(Cart::class);
    }

    public function supportRequests()
    {
        return $this->hasMany(CustomerSupportRequest::class);
    }

    public function favourites()
    {
        return $this->hasMany(Favourite::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function complaints()
    {
        return $this->hasMany(Complaint::class);
    }

    public function callbackRequests()
    {
        return $this->hasMany(CallbackRequest::class);
    }

    public function referrals()
    {
        return $this->hasMany(
            Referral::class,
            'referrer_user_id'
        );
    }
public function couponUsages()
{
    return $this->hasMany(CouponUsage::class);
}

public function devices()
{
    return $this->hasMany(Device::class);
}
    public function referredBy()
    {
        return $this->hasMany(
            Referral::class,
            'referred_user_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Profile image
    |--------------------------------------------------------------------------
    */

    public function getProfileImageUrlAttribute()
    {
        $defaultImage = asset('user.png');

        if (empty($this->profile_image)) {
            return $defaultImage;
        }

        if (filter_var($this->profile_image, FILTER_VALIDATE_URL)) {
            return $this->profile_image;
        }

        return asset(
            'storage/' . ltrim($this->profile_image, '/')
        );
    }
}