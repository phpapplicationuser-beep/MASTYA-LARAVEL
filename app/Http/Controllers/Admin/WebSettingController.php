<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WebSetting;
use Illuminate\Http\Request;

class WebSettingController extends Controller
{
    /**
     * Display settings
     */
    public function show()
    {
        $setting = WebSetting::first();

        if (!$setting) {

            $setting = WebSetting::create([]);
        }

        return response()->json([
            'status' => true,
            'data' => $setting
        ]);
    }
    public function googglemapkey()
    {
        $setting = WebSetting::first('google_map_api_key');

        return response()->json([
            'status' => true,
            'google_map_api_key' => $setting->google_map_api_key
        ]);
    }
    /**
     * Update settings
     */
    public function update(Request $request)
    {
        $setting = WebSetting::first();

        if (!$setting) {

            $setting = WebSetting::create([]);
        }

       $data = $request->validate([
    'site_name' => 'nullable|string|max:255',

    'support_email' => 'nullable|email|max:255',
    'support_phone' => 'nullable|string|max:50',
    'address' => 'nullable|string',

    'minimum_order_amount' => 'nullable|numeric',
    'delivery_charge' => 'nullable|numeric',
    'free_delivery_above' => 'nullable|numeric',
    'tax_percentage' => 'nullable|numeric',

    'razorpay_key' => 'nullable|string',
    'razorpay_secret' => 'nullable|string',

    'google_map_api_key' => 'nullable|string',

    'terms_conditions' => 'nullable|string',
    'privacy_policy' => 'nullable|string',
    'return_refund_policy' => 'nullable|string',

    'instagram_url' => 'nullable|url',
    'facebook_url' => 'nullable|url',
    'youtube_url' => 'nullable|url',

    // UPI
    'upi_id' => 'nullable|string|max:255',
    'upi_name' => 'nullable|string|max:255',

    // Images
    'site_logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
    'site_favicon' => 'nullable|image|mimes:jpg,jpeg,png,ico,webp|max:2048',
    'upi_qr_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
]);

        // Upload Logo
        if ($request->hasFile('site_logo')) {

            $data['site_logo'] = $request
                ->file('site_logo')
                ->store('settings', 'public');
        }

        // Upload Favicon
        if ($request->hasFile('site_favicon')) {

            $data['site_favicon'] = $request
                ->file('site_favicon')
                ->store('settings', 'public');
        }
// Upload UPI QR
if ($request->hasFile('upi_qr_image')) {

    $data['upi_qr_image'] = $request
        ->file('upi_qr_image')
        ->store('settings', 'public');
}
        $setting->update($data);

        return response()->json([
            'status' => true,
            'message' => 'Settings updated successfully',
            'data' => $setting->fresh()
        ]);
    }
}
