<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HomeSection extends Model
{
    protected $fillable = [
        'title',
        'sub_title',
        'is_active',
        'sort_order'
    ];

    public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'home_section_product'
        )->withPivot('sort_order')
            ->orderBy('home_section_product.sort_order');
    }
}
