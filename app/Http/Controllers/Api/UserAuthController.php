<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use App\Models\CustomerAddress;
use Illuminate\Support\Facades\Storage;
use App\Models\Order;
use App\Models\Coupon;
use Illuminate\Validation\Rule;
use App\Services\FirebaseService;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use App\Models\WebSetting;

class UserAuthController extends Controller
{
    public function sendOtp(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'phone' => 'required'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }

            $phone = $request->phone;

            // $otp = rand(100000, 999999);
            $otp = "123456";

            Cache::put(
                'otp_' . $phone,
                $otp,
                now()->addMinutes(5)
            );

            return response()->json([
                'status' => true,
                'message' => 'OTP sent successfully',
                'otp' => $otp, // Remove in production
                'expires_in' => 300
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function verifyOtp(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'phone' => 'required',
                'otp' => 'required|digits:6'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }

            $cachedOtp = Cache::get('otp_' . $request->phone);

            if (!$cachedOtp) {
                return response()->json([
                    'status' => false,
                    'message' => 'OTP expired'
                ], 422);
            }

            if ($cachedOtp != $request->otp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP'
                ], 422);
            }

            Cache::forget('otp_' . $request->phone);

            $user = User::where('phone', $request->phone)->first();

            $isNewUser = false;

            if (!$user) {

                $isNewUser = true;

                $user = User::create([
                    'name' => 'User ' . substr($request->phone, -4),
                    'phone' => $request->phone,
                    'login_provider' => 'phone',
                    'is_phone_verified' => true
                ]);
            } else {

                $user->update([
                    'is_phone_verified' => true
                ]);
            }

            // Optional: remove old tokens
            $user->tokens()->delete();

            $token = $user->createToken('mobile-app')->plainTextToken;

            return response()->json([
                'status' => true,
                'message' => 'Login successful',
                'is_new_user' => $isNewUser,
                'token' => $token,
                'user' => $user
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function save(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                // 'name' => 'required',
                // 'phone' => 'required',
                'address' => 'required',
                'city' => 'required',
                'state' => 'required',
                'pincode' => 'required',
                'latitude' => 'numeric',
                'longitude' => 'numeric',
                'is_default' => 'nullable|boolean'
            ]);

            if ($validator->fails()) {

                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }

            $user = auth()->user();

            if ($request->is_default) {

                CustomerAddress::where(
                    'user_id',
                    $user->id
                )->update([
                    'is_default' => false
                ]);
            }

            $address = CustomerAddress::create([
                'user_id' => $user->id,
                // 'name' => $request->name,
                // 'phone' => $request->phone,
                'address' => $request->address,
                'landmark' => $request->landmark,
                'city' => $request->city,
                'state' => $request->state,
                'country' => $request->country ?? 'India',
                'pincode' => $request->pincode,
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'is_default' => $request->is_default ?? false
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Address saved successfully',
                'data' => $address
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    // ===================  ADDRESS ============================ 

    public function saveLocation(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'current_address' => 'nullable|string|max:500',
        ]);

        $user = auth()->user();

        $user->update([
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'current_address' => $request->current_address,
        ]);

        // Get Google Map API Key
        $settings = WebSetting::first();

        $city = '';
        $state = '';
        $country = 'India';
        $pincode = '';
        $landmark = '';

        if ($settings && $settings->google_map_api_key) {

            $response = Http::get(
                'https://maps.googleapis.com/maps/api/geocode/json',
                [
                    'latlng' => $request->latitude . ',' . $request->longitude,
                    'key' => $settings->google_map_api_key
                ]
            );

            if ($response->successful()) {

                $result = $response->json()['results'][0] ?? null;

                if ($result) {

                    foreach ($result['address_components'] as $component) {

                        $types = $component['types'];

                        if (in_array('locality', $types)) {
                            $city = $component['long_name'];
                        }

                        if (in_array('administrative_area_level_1', $types)) {
                            $state = $component['long_name'];
                        }

                        if (in_array('country', $types)) {
                            $country = $component['long_name'];
                        }

                        if (in_array('postal_code', $types)) {
                            $pincode = $component['long_name'];
                        }

                        if (in_array('sublocality', $types)) {
                            $landmark = $component['long_name'];
                        }
                    }

                    if (!$request->current_address) {
                        $request->merge([
                            'current_address' => $result['formatted_address']
                        ]);
                    }
                }
            }
        }

        // Remove previous default
        CustomerAddress::where('user_id', $user->id)
            ->update(['is_default' => 0]);

        // Create or update Home address
        CustomerAddress::updateOrCreate(
            [
                'user_id' => $user->id,
                'type' => 'Home',
            ],
            [
                'name' => $user->name,
                'phone' => $user->phone,
                'address' => $request->current_address,
                'landmark' => $landmark,
                'city' => $city,
                'state' => $state,
                'country' => $country,
                'pincode' => $pincode,
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'is_default' => 1,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Location saved successfully.',
            'data' => [
                'latitude' => $user->latitude,
                'longitude' => $user->longitude,
                'current_address' => $request->current_address,
            ]
        ]);
    }
    // public function saveLocation(Request $request)
    // {
    //     $request->validate([
    //         'latitude' => 'required|numeric|between:-90,90',
    //         'longitude' => 'required|numeric|between:-180,180',
    //         'current_address' => 'nullable|string|max:500',
    //     ]);

    //     $user = auth()->user();
    //     $user->update([
    //         'latitude' => $request->latitude,
    //         'longitude' => $request->longitude,
    //         'current_address' => $request->current_address,
    //     ]);

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Location saved successfully.',
    //         'data' => [
    //             'user_id' => $user->id,
    //             'latitude' => $user->latitude,
    //             'longitude' => $user->longitude,
    //             'current_address' => $user->current_address,
    //         ]
    //     ]);
    // }
    public function saveAddress(Request $request)
    {
        $request->validate([
            'name'      => 'required|string|max:255',
            'phone'     => 'required|string|max:20',
            'address'   => 'required|string',
            'city'      => 'required|string',
            'state'     => 'required|string',
            'pincode'   => 'required|string|max:10',
            'type'      => 'required',
            'id'        => 'nullable|exists:customer_addresses,id',
        ]);

        // If setting this address as default, remove default from others
        if ($request->boolean('is_default')) {
            CustomerAddress::where('user_id', auth()->id())
                ->update(['is_default' => 0]);
        }

        if ($request->filled('id')) {

            // Update existing address
            $address = CustomerAddress::where('id', $request->id)
                ->where('user_id', auth()->id())
                ->firstOrFail();

            $address->update([
                'name'       => $request->name,
                'phone'      => $request->phone,
                'address'    => $request->address,
                'landmark'   => $request->landmark,
                'city'       => $request->city,
                'state'      => $request->state,
                'country'    => 'India',
                'pincode'    => $request->pincode,
                'latitude'   => $request->latitude,
                'longitude'  => $request->longitude,
                'is_default' => $request->boolean('is_default'),
                'type'       => $request->type,
            ]);

            $message = 'Address updated successfully.';
        } else {

            // Create new address
            $address = CustomerAddress::create([
                'user_id'    => auth()->id(),
                'name'       => $request->name,
                'phone'      => $request->phone,
                'address'    => $request->address,
                'landmark'   => $request->landmark,
                'city'       => $request->city,
                'state'      => $request->state,
                'country'    => 'India',
                'pincode'    => $request->pincode,
                'latitude'   => $request->latitude,
                'longitude'  => $request->longitude,
                'is_default' => $request->boolean('is_default'),
                'type'       => $request->type,
            ]);

            $message = 'Address added successfully.';
        }

        return response()->json([
            'status'  => true,
            'message' => $message,
            'data'    => $address
        ]);
    }

    public function listAddress()
    {
        $addresses = CustomerAddress::where('user_id', auth()->id())
            ->latest()
            ->get()
            ->map(function ($address) {
                return [
                    'id' => $address->id,
                    'type' => $address->type,
                    'is_default' => (bool) $address->is_default,
                    'name' => $address->name,
                    'phone' => $address->phone,
                    'address' => $address->address,
                    'landmark' => $address->landmark,
                    'city' => $address->city,
                    'state' => $address->state,
                    'pincode' => $address->pincode,
                    'latitude' => $address->latitude,
                    'longitude' => $address->longitude,
                ];
            });

        return response()->json([
            'status' => true,
            'message' => 'Addresses fetched successfully',
            'data' => $addresses
        ]);
    }

    public function setDefault(Request $request)
    {
        $request->validate([
            'address_id' => 'required|exists:customer_addresses,id'
        ]);

        $address = CustomerAddress::where('id', $request->address_id)
            ->where('user_id', auth()->id())
            ->first();

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Address not found'
            ], 404);
        }

        CustomerAddress::where('user_id', auth()->id())
            ->update([
                'is_default' => 0
            ]);

        $address->update([
            'is_default' => 1
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Default address updated successfully'
        ]);
    }

    public function show($id)
    {
        $address = CustomerAddress::where('id', $id)
            ->where('user_id', auth()->id())
            ->first();

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Address not found'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $address
        ]);
    }


    public function profile()
    {
        $user = auth()->user();

        $totalOrders = Order::where('user_id', $user->id)->count();

        $savedAddresses = CustomerAddress::where('user_id', $user->id)->count();

        $activeCoupons = Coupon::where('is_active', 1)
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhereDate('expires_at', '>=', now());
            })
            ->count();

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'email' => $user->email,
                'gender' => $user->gender,
                'date_of_birth' => $user->date_of_birth,
                'profile_image' => $user->profile_image_url,
                'wallet_balance' => (float) $user->wallet_balance,

                'total_orders' => $totalOrders,
                'saved_addresses' => $savedAddresses,
                'active_coupons' => $activeCoupons,
                'latitude' => $user->latitude,
                'longitude' => $user->longitude,
                'current_address' => $user->current_address
            ]
        ]);
    }



    public function updateProfile(Request $request)
    {

        try {

            $user = auth()->user();

            $request->validate([
                'name' => 'required|string|max:255',
                'email' => [
                    'nullable',
                    'email',
                    'max:255',
                    Rule::unique('users', 'email')->ignore($user->id),
                ],
                'gender' => 'nullable|in:male,female,other',
                'date_of_birth' => 'nullable|date',
                'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120'
            ]);

            if ($request->hasFile('profile_image')) {

                if (
                    $user->profile_image &&
                    Storage::disk('public')->exists($user->profile_image)
                ) {
                    Storage::disk('public')->delete($user->profile_image);
                }

                $user->profile_image = $request
                    ->file('profile_image')
                    ->store('profile-images', 'public');
            }

            $user->name = $request->name;
            $user->email = $request->email;
            $user->gender = $request->gender;
            $user->date_of_birth = $request->date_of_birth;

            $user->save();

            return response()->json([
                'status' => true,
                'message' => 'Profile updated successfully',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'phone' => $user->phone,
                    'email' => $user->email,
                    'gender' => $user->gender,
                    'date_of_birth' => $user->date_of_birth,
                    'profile_image' => $user->profile_image_url
                ]
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {

            Log::error('Profile Update Error', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Failed to update profile',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    public function login(Request $request, FirebaseService $firebase)
    {
        $request->validate([
            'firebase_token' => 'nullable|string',
            'phone'          => 'nullable|string',
            'fcm_token'      => 'nullable|string',
        ]);

        $user = null;

        /*
    |--------------------------------------------------------------------------
    | Firebase Login
    |--------------------------------------------------------------------------
    */

        if ($request->filled('firebase_token')) {

            try {

                $verifiedToken = $firebase->verifyIdToken(
                    $request->firebase_token
                );

                $firebaseUid = $verifiedToken
                    ->claims()
                    ->get('sub');

                $phone = $verifiedToken
                    ->claims()
                    ->get('phone_number');

                $user = User::firstOrCreate(
                    ['phone' => $phone],
                    [
                        'user_type' => 'customer',
                        'status'    => 'Active',
                    ]
                );
            } catch (
                \Kreait\Firebase\Exception\FirebaseException |
                \Kreait\Firebase\Exception\Auth\FailedToVerifyToken $e
            ) {

                /*
            |--------------------------------------------------------------------------
            | Firebase Failed - Fallback To Phone
            |--------------------------------------------------------------------------
            */

                if (!$request->filled('phone')) {

                    return response()->json([
                        'status'  => false,
                        'message' => 'Invalid Firebase token and phone not provided',
                    ], 401);
                }
            }
        }


        /*
    |--------------------------------------------------------------------------
    | Phone Login Fallback
    |--------------------------------------------------------------------------
    */

        if (!$user && $request->filled('phone')) {

            $phone = $request->phone;

            $user = User::firstOrCreate(
                ['phone' => $phone],
                [
                    'user_type' => 'customer',
                    'status'    => 'Active',
                ]
            );
        }


        /*
    |--------------------------------------------------------------------------
    | User Not Found
    |--------------------------------------------------------------------------
    */

        if (!$user) {

            return response()->json([
                'status'  => false,
                'message' => 'Unable to login. Phone or Firebase token is required.',
            ], 401);
        }


        /*
    |--------------------------------------------------------------------------
    | Save FCM Token
    |--------------------------------------------------------------------------
    |
    | device_tokens is stored as JSON/array.
    | Keep existing device tokens and add the new one only
    | if it does not already exist.
    |
    */

        if ($request->filled('fcm_token')) {

            $tokens = $user->device_tokens ?? [];

            /*
        | Handle case where old value is stored as JSON string
        */
            if (is_string($tokens)) {

                $decodedTokens = json_decode(
                    $tokens,
                    true
                );

                $tokens = is_array($decodedTokens)
                    ? $decodedTokens
                    : [];
            }

            /*
        | Make sure it is an array
        */
            if (!is_array($tokens)) {
                $tokens = [];
            }

            /*
        | Add new FCM token and remove duplicates
        */
            $tokens = array_values(
                array_unique(
                    array_merge(
                        $tokens,
                        [$request->fcm_token]
                    )
                )
            );

            $user->update([
                'device_tokens' => $tokens
            ]);
        }


        /*
    |--------------------------------------------------------------------------
    | Create Sanctum Token
    |--------------------------------------------------------------------------
    */

        $token = $user
            ->createToken('mobile-login')
            ->plainTextToken;


        /*
    |--------------------------------------------------------------------------
    | Profile Completion
    |--------------------------------------------------------------------------
    */

        $isProfileComplete =
            !empty($user->name) &&
            !empty($user->email);


        /*
    |--------------------------------------------------------------------------
    | Last Login
    |--------------------------------------------------------------------------
    */

        $user->update([
            'last_login_at' => now()
        ]);


        /*
    |--------------------------------------------------------------------------
    | Response
    |--------------------------------------------------------------------------
    */

        return response()->json([

            'status' => true,

            'message' => 'Login successful',

            'token' => $token,

            'is_new_user' => !$isProfileComplete,

            'next_screen' => $isProfileComplete
                ? 'home'
                : 'profile',

            'user' => [
                'id' => $user->id,
                'phone' => $user->phone,
                'user_type' => $user->user_type,
            ]

        ]);
    }
    public function logout(Request $request)
    {
        try {

            $request->validate([
                'fcm_token' => 'required|string'
            ]);

            $user = auth()->user();

            // Get existing tokens
            $tokens = $user->device_tokens ?? [];

            // Remove current device token
            $tokens = array_values(array_filter($tokens, function ($token) use ($request) {
                return $token !== $request->fcm_token;
            }));

            // Save updated token list
            $user->update([
                'device_tokens' => $tokens,
                'latitude' => NULL,
                'longitude' => NULL,
                'current_address' => NULL
            ]);

            // Delete current Sanctum access token
            $user->currentAccessToken()->delete();

            return response()->json([
                'status' => true,
                'message' => 'Logged out successfully'
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => 'Logout failed',
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }
    public function updateFcmToken(Request $request)
    {
        $request->validate([
            'fcm_token' => 'required|string'
        ]);

        $user = auth()->user();

        $tokens = $user->device_tokens ?? [];

        // Remove duplicate if already exists
        $tokens = array_values(array_unique(array_merge($tokens, [
            $request->fcm_token
        ])));

        $user->update([
            'device_tokens' => $tokens
        ]);

        return response()->json([
            'status' => true,
            'message' => 'FCM token updated successfully'
        ]);
    }
}
