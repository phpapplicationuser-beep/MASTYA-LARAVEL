<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationCampaign extends Model
{
    protected $fillable = [
        'admin_id',
        'title',
        'message',
        'image',
        'target_type',
        'latitude',
        'longitude',
        'radius_km'
    ];

    protected $appends = ['image_url'];

    public function users()
    {
        return $this->belongsToMany(
            User::class,
            'notification_campaign_users',
            'notification_campaign_id',
            'user_id'
        )->withTimestamps();
    }

    public function campaignUsers()
    {
        return $this->hasMany(NotificationCampaignUser::class);
    }

    public function getImageUrlAttribute()
    {
        return $this->image
            ? asset('storage/' . ltrim($this->image, '/'))
            : null;
    }
}