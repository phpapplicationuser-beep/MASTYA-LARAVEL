<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    public function referrerUser()
{
    return $this->belongsTo(
        User::class,
        'referrer_user_id'
    );
}

public function referredUser()
{
    return $this->belongsTo(
        User::class,
        'referred_user_id'
    );
}
}
