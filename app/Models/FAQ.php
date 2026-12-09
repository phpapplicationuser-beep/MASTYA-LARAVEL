<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FAQ extends Model
{
      protected $fillable = [
        'question',
        'answer',
        'sort_order',
        'is_active'
    ];
}
