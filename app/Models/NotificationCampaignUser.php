<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationCampaignUser extends Model
{
    protected $fillable = [
        'notification_campaign_id',
        'user_id',
    ];

    public function campaign()
    {
        return $this->belongsTo(NotificationCampaign::class, 'notification_campaign_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
