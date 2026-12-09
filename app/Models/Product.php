<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;


class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'price',
        'sale_price',
        'weight',
        'unit',

        // 'is_available',
        'is_featured',
        'thumbnail',

        // 'manage_stock',
        // 'stock_status',
    ];

    public function categories()
    {
        return $this->belongsToMany(
            Category::class,
            'category_product'
        );
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }
    public function weightVariants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function banners()
    {
        return $this->hasMany(Banner::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function favourites()
    {
        return $this->hasMany(Favourite::class);
    }


    protected $appends = [
        'thumbnail_url',
        'total_stock'
    ];

    public function getThumbnailUrlAttribute()
    {
        $defaultImage = asset('mastya.png');

        // No image in database
        if (empty($this->thumbnail)) {
            return $defaultImage;
        }

        // Already a full URL
        if (filter_var($this->thumbnail, FILTER_VALIDATE_URL)) {
            return $this->thumbnail;
        }

        // Remove "storage/" if stored accidentally
        $path = ltrim(str_replace('storage/', '', $this->thumbnail), '/');

        // File doesn't exist
        if (!Storage::disk('public')->exists($path)) {
            return $defaultImage;
        }

        return asset('storage/' . $path);
    }

    public function homeSections()
    {
        return $this->belongsToMany(
            HomeSection::class,
            'home_section_product'
        );
    }
    public function deliveryZones()
    {
        return $this->belongsToMany(
            DeliveryZone::class,
            'delivery_zone_product'
        );
    }

    public function cuttingStyles()
    {
        return $this->belongsToMany(
            CuttingStyle::class,
            'product_cutting_style'
        )->withPivot('extra_charge');
    }

    public function inventories()
    {
        return $this->hasMany(ZoneInventory::class);
    }

    public function getTotalStockAttribute()
    {
        return $this->weightVariants()
            ->sum('stock');
    }
}
