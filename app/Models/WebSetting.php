<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebSetting extends Model
{
    protected $fillable = [

        'site_name',
        'site_logo',
        'site_favicon',

        'support_email',
        'support_phone',
        'address',

        'terms_conditions',
        'privacy_policy',
        'return_refund_policy',

        'instagram_url',
        'facebook_url',
        'youtube_url',

        'minimum_order_amount',
        'delivery_charge',
        'free_delivery_above',

        'tax_percentage',

        'razorpay_key',
        'razorpay_secret',

        'upi_id',
        'upi_name',
        'upi_qr_image',

        'google_map_api_key',

        'maintenance_mode',
    ];

    protected $appends = [
        'site_logo_url',
        'site_favicon_url',
        'upi_qr_image_url'
    ];

    public function getUpiQrImageUrlAttribute()
    {
        return $this->upi_qr_image
            ? asset('storage/' . $this->upi_qr_image)
            : null;
    }

    public function getSiteLogoUrlAttribute()
    {
        return $this->site_logo
            ? asset('storage/' . $this->site_logo)
            : null;
    }

    public function getSiteFaviconUrlAttribute()
    {
        return $this->site_favicon
            ? asset('storage/' . $this->site_favicon)
            : null;
    }
}
