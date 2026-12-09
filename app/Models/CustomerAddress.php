<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerAddress extends Model
{
        protected $fillable = [
        'user_id',
        'name',
        'phone',
        'address',
        'landmark',
        'city',
        'state',
        'country',
        'pincode',
        'latitude',
        'longitude',
        'is_default',
        'type'
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

}
