<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CuttingStyle extends Model
{
    protected $fillable = [
        'name',
         'extra_charge',
        'is_active'
    ];

     public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'product_cutting_style'
        )->withPivot('extra_charge');
    }
}