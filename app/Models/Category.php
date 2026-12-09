<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Category extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'image',
        'is_active',
        'sort_order'
    ];

    protected $appends = [
        'image_url'
    ];

    public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'category_product'
        );
    }

    public function banners()
    {
        return $this->hasMany(Banner::class);
    }

    public function getImageUrlAttribute()
    {
        if (!$this->image) {
            return null;
        }

        return asset('storage/' . $this->image);
    }
}