<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Review extends Model
{
    protected $fillable = [
        'product_id',
        'user_id',
        'reviewer_name',
        'order_id',
        'rating',
        'review',
        'status',
        'is_promotional',
        'likes',
    ];

    protected $casts = [
        'rating' => 'integer',
        'status' => 'boolean',
        'is_promotional' => 'boolean',
        'likes' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function images()
    {
        return $this->hasMany(ReviewImage::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}