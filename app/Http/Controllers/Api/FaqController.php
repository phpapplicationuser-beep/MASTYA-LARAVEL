<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FAQ;
use App\Models\WebSetting;

class FaqController extends Controller
{
    public function index()
    {
        $faqs = FAQ::where('is_active', 1)
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'status' => true,
            'data' => $faqs
        ]);
    }



    public function cmsPage($type)
    {
        $setting = WebSetting::first();

        $pages = [
            'terms' => [
                'title' => 'Terms & Conditions',
                'content' => $setting->terms_conditions
            ],

            'privacy' => [
                'title' => 'Privacy Policy',
                'content' => $setting->privacy_policy
            ],

            'refund' => [
                'title' => 'Return & Refund Policy',
                'content' => $setting->return_refund_policy
            ]
        ];

        if (!isset($pages[$type])) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid page type'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $pages[$type]
        ]);
    }

    public function appSettings()
{
    $setting = WebSetting::first();

    return response()->json([
        'status' => true,
        'data' => [
            'support_email' => $setting->support_email,
            'support_phone' => $setting->support_phone,
            'address' => $setting->address,

            'terms_conditions' => $setting->terms_conditions,
            'privacy_policy' => $setting->privacy_policy,
            'return_refund_policy' => $setting->return_refund_policy,

            'social_links' => [
                'instagram' => $setting->instagram_url,
                'facebook' => $setting->facebook_url,
                'youtube' => $setting->youtube_url
            ]
        ]
    ]);
}
}
