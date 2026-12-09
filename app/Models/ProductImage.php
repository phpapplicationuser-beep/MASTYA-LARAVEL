<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class ProductImage extends Model
{
    protected $fillable = [
        'product_id',
        'image',
        'is_primary'
    ];

    protected $appends = ['image_url'];

    public function getImageUrlAttribute()
    {
        if (
            !$this->image ||
            !Storage::disk('public')->exists($this->image)
        ) {
            return asset('mastya.png');
        }

        return asset('storage/' . $this->image);
    }
}