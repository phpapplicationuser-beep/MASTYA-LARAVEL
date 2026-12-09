<?php

namespace App\Http\Controllers\Api\DeliveryAgent;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\WebSetting;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\DeliverySlot;
use App\Models\DeliveryZone;
use App\Models\CartItem;
use Illuminate\Support\Facades\DB;
use App\Models\DeliveryAgent;
use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use App\Models\DeliveryProof;
use App\Models\DeliveryAgentLocation;
use Illuminate\Support\Facades\Storage;
use App\Services\FirebaseService;
use App\Models\OrderStatusHistory;
use App\Models\OrderDeliveryTracking;

class ProfileController extends Controller
{

    public function updateProfile(Request $request)
    {
        $agent = auth()->user();

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'nullable|email|max:255|unique:delivery_agents,email,' . $agent->id,
            'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
        ]);

        $data = [
            'name' => $request->name,
            'email' => $request->email,
        ];

        if ($request->hasFile('profile_image')) {

            if ($agent->profile_image && Storage::disk('public')->exists($agent->profile_image)) {
                Storage::disk('public')->delete($agent->profile_image);
            }

            $data['profile_image'] = $request
                ->file('profile_image')
                ->store('delivery-agents', 'public');
        }

        $agent->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => [
                'id' => $agent->id,
                'name' => $agent->name,
                'email' => $agent->email,
                'phone' => $agent->phone,
                'vehicle_number' => $agent->vehicle_number,
                'profile_image' => $agent->profile_image_url,
            ]
        ]);
    }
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

            $agent = DeliveryAgent::where('phone', $request->phone)
                ->where('is_active', 1)
                ->first();

            if (!$agent) {
                return response()->json([
                    'status' => false,
                    'message' => 'Delivery agent not found.'
                ], 404);
            }

            // Replace with SMS provider later
            $otp = '123456';

            Cache::put(
                'delivery_agent_otp_' . $request->phone,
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
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function verifyOtp(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'phone' => 'required',
                'otp' => 'required|digits:6',
                'fcm_token' => 'nullable|string'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }

            $cachedOtp = Cache::get(
                'delivery_agent_otp_' . $request->phone
            );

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
            $agent = DeliveryAgent::where('phone', $request->phone)
                ->where('is_active', 1)
                ->first();

            if (!$agent) {
                return response()->json([
                    'status' => false,
                    'message' => 'Delivery agent not found'
                ], 404);
            }

            Cache::forget(
                'delivery_agent_otp_' . $request->phone
            );

            // Remove old login sessions
            $agent->tokens()->delete();

            $token = $agent
                ->createToken('delivery-agent')
                ->plainTextToken;

            $agent->update([
                'fcm_token' => $request->fcm_token,
                'is_available' => 1
            ]);

            $activeOrders = Order::where(
                'delivery_agent_id',
                $agent->id
            )
                ->whereIn('status', [
                    'pending',
                    'confirmed',
                    'pickup',
                    'processing',
                    'out_for_delivery'
                ])
                ->count();

            $completedOrders = Order::where(
                'delivery_agent_id',
                $agent->id
            )
                ->where('status', 'delivered')
                ->count();

            return response()->json([
                'status' => true,
                'message' => 'Login successful',
                'token' => $token,
                'data' => [
                    'id' => $agent->id,
                    'name' => $agent->name,
                    'phone' => $agent->phone,
                    'email' => $agent->email,
                    'profile_image' => $agent->profile_image,
                    'vehicle_number' => $agent->vehicle_number,
                    'is_active' => (bool)$agent->is_active,
                    'is_available' => true,
                    'active_orders' => $activeOrders,
                    'completed_orders' => $completedOrders
                ]
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function login(Request $request, FirebaseService $firebase)
    {
        try {

            $request->validate([
                'firebase_token' => 'nullable|string',
                'phone'         => 'required_without:firebase_token|string',
                'fcm_token'     => 'nullable|string',
            ]);

            $phone = $request->phone;

            /*
        |--------------------------------------------------------------------------
        | VERIFY FIREBASE TOKEN
        |--------------------------------------------------------------------------
        */

            if ($request->filled('firebase_token')) {

                try {

                    $verifiedToken = $firebase->verifyIdToken(
                        $request->firebase_token
                    );

                    $firebasePhone = $verifiedToken
                        ->claims()
                        ->get('phone_number');

                    if ($firebasePhone) {
                        $phone = $firebasePhone;
                    }
                } catch (\Throwable $e) {

                    /*
                |--------------------------------------------------------------------------
                | If Firebase token is invalid but phone is provided,
                | continue using the phone number.
                |--------------------------------------------------------------------------
                */

                    if (!$request->filled('phone')) {

                        return response()->json([
                            'status' => false,
                            'message' => 'Invalid Firebase token.'
                        ], 401);
                    }
                }
            }

            /*
        |--------------------------------------------------------------------------
        | NORMALIZE PHONE NUMBER
        |--------------------------------------------------------------------------
        |
        | Accepted:
        |
        | 9876543210
        | 919876543210
        | +919876543210
        | +91 9876543210
        | +91-9876543210
        |
        | Final format:
        |
        | +919876543210
        |
        |--------------------------------------------------------------------------
        */

            // Remove spaces, hyphens, brackets, etc.
            $phone = preg_replace('/[\s\-\(\)]/', '', $phone);

            /*
        |--------------------------------------------------------------------------
        | Remove +91
        |--------------------------------------------------------------------------
        */

            if (str_starts_with($phone, '+91')) {

                $phone = substr($phone, 3);
            }

            /*
        |--------------------------------------------------------------------------
        | Remove 91 if number is 12 digits
        |--------------------------------------------------------------------------
        */ elseif (
                str_starts_with($phone, '91') &&
                strlen($phone) === 12
            ) {

                $phone = substr($phone, 2);
            }

            /*
        |--------------------------------------------------------------------------
        | VALIDATE 10 DIGIT INDIAN MOBILE NUMBER
        |--------------------------------------------------------------------------
        */

            if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {

                return response()->json([
                    'status' => false,
                    'message' => 'Please enter a valid 10-digit mobile number.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | ADD +91
        |--------------------------------------------------------------------------
        |
        | Final normalized format:
        | +919876543210
        |
        |--------------------------------------------------------------------------
        */

            $phone = '+91' . $phone;

            /*
        |--------------------------------------------------------------------------
        | FIND DELIVERY AGENT
        |--------------------------------------------------------------------------
        */

            $agent = DeliveryAgent::where('phone', $phone)
                ->where('is_active', 1)
                ->first();

            /*
        |--------------------------------------------------------------------------
        | OPTIONAL FALLBACK
        |--------------------------------------------------------------------------
        |
        | This protects against existing database records that may still
        | contain the phone number without +91.
        |
        | Example:
        | DB = 9876543210
        | Login = +919876543210
        |
        |--------------------------------------------------------------------------
        */

            if (!$agent) {

                $plainPhone = substr($phone, 3);

                $agent = DeliveryAgent::where('phone', $plainPhone)
                    ->where('is_active', 1)
                    ->first();

                /*
            |--------------------------------------------------------------------------
            | If old format was found, update it to the new standard format.
            |--------------------------------------------------------------------------
            */

                if ($agent) {

                    $agent->update([
                        'phone' => $phone
                    ]);
                }
            }

            /*
        |--------------------------------------------------------------------------
        | DELIVERY AGENT NOT FOUND
        |--------------------------------------------------------------------------
        */

            if (!$agent) {

                return response()->json([
                    'status' => false,
                    'message' => 'Delivery agent not found.'
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | REMOVE PREVIOUS LOGIN TOKENS
        |--------------------------------------------------------------------------
        */

            $agent->tokens()->delete();

            /*
        |--------------------------------------------------------------------------
        | CREATE SANCTUM TOKEN
        |--------------------------------------------------------------------------
        */

            $token = $agent
                ->createToken('delivery-agent')
                ->plainTextToken;

            /*
        |--------------------------------------------------------------------------
        | UPDATE FCM TOKEN + AVAILABILITY
        |--------------------------------------------------------------------------
        */

            $updateData = [
                'is_available' => 1,
            ];

            /*
        |--------------------------------------------------------------------------
        | Only update FCM token when provided
        |--------------------------------------------------------------------------
        */

            if ($request->filled('fcm_token')) {

                $updateData['fcm_token'] = $request->fcm_token;
            }

            $agent->update($updateData);

            /*
        |--------------------------------------------------------------------------
        | ORDER COUNTS
        |--------------------------------------------------------------------------
        */

            $activeOrders = Order::where(
                'delivery_agent_id',
                $agent->id
            )
                ->whereIn('status', [
                    'pending',
                    'confirmed',
                    'pickup',
                    'processing',
                    'out_for_delivery'
                ])
                ->count();

            $completedOrders = Order::where(
                'delivery_agent_id',
                $agent->id
            )
                ->where('status', 'delivered')
                ->count();

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' => true,

                'message' => 'Login successful',

                'token' => $token,

                'data' => [
                    'id' => $agent->id,
                    'name' => $agent->name,
                    'phone' => $agent->phone,
                    'email' => $agent->email,
                    'profile_image' => $agent->profile_image_url,
                    'vehicle_number' => $agent->vehicle_number,
                    'is_active' => (bool) $agent->is_active,
                    'is_available' => (bool) $agent->is_available,
                    'active_orders' => $activeOrders,
                    'completed_orders' => $completedOrders,
                ]

            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // public function login(Request $request, FirebaseService $firebase)
    // {
    //     try {

    //         $request->validate([
    //             'firebase_token' => 'nullable|string',
    //             'phone'          => 'required_without:firebase_token|string',
    //             'fcm_token'      => 'nullable|string',
    //         ]);

    //         $phone = $request->phone;

    //         /*
    //         |--------------------------------------------------------------------------
    //         | VERIFY FIREBASE TOKEN
    //         |--------------------------------------------------------------------------
    //         */

    //         if ($request->filled('firebase_token')) {

    //             try {

    //                 $verifiedToken = $firebase->verifyIdToken(
    //                     $request->firebase_token
    //                 );

    //                 $firebasePhone = $verifiedToken
    //                     ->claims()
    //                     ->get('phone_number');

    //                 if ($firebasePhone) {
    //                     $phone = $firebasePhone;
    //                 }

    //             } catch (\Throwable $e) {

    //                 if (!$request->filled('phone')) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => 'Invalid Firebase token.'
    //                     ], 401);
    //                 }
    //             }
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | NORMALIZE PHONE NUMBER
    //         |--------------------------------------------------------------------------
    //         |
    //         | Accept:
    //         | 9876543210
    //         | 919876543210
    //         | +919876543210
    //         |
    //         | Store/search using:
    //         | 9876543210
    //         |
    //         */

    //         $phone = preg_replace('/[\s\-\(\)]/', '', $phone);

    //         // Remove +91
    //         if (str_starts_with($phone, '+91')) {
    //             $phone = substr($phone, 3);
    //         }

    //         // Remove 91 if number is 12 digits
    //         elseif (str_starts_with($phone, '91') && strlen($phone) === 12) {
    //             $phone = substr($phone, 2);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | VALIDATE FINAL INDIAN MOBILE NUMBER
    //         |--------------------------------------------------------------------------
    //         */

    //         if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please enter a valid 10-digit mobile number.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | FIND DELIVERY AGENT
    //         |--------------------------------------------------------------------------
    //         */

    //         $agent = DeliveryAgent::where('phone', $phone)
    //             ->where('is_active', 1)
    //             ->first();

    //         if (!$agent) {

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Delivery agent not found.'
    //             ], 404);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | REMOVE PREVIOUS LOGIN TOKENS
    //         |--------------------------------------------------------------------------
    //         */

    //         $agent->tokens()->delete();

    //         /*
    //         |--------------------------------------------------------------------------
    //         | CREATE SANCTUM TOKEN
    //         |--------------------------------------------------------------------------
    //         */

    //         $token = $agent
    //             ->createToken('delivery-agent')
    //             ->plainTextToken;

    //         /*
    //         |--------------------------------------------------------------------------
    //         | UPDATE FCM TOKEN
    //         |--------------------------------------------------------------------------
    //         */

    //         $agent->update([
    //             'fcm_token'    => $request->fcm_token,
    //             'is_available' => 1,
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | ORDER COUNTS
    //         |--------------------------------------------------------------------------
    //         */

    //         $activeOrders = Order::where(
    //                 'delivery_agent_id',
    //                 $agent->id
    //             )
    //             ->whereIn('status', [
    //                 'confirmed',
    //                 'processing',
    //                 'out_for_delivery'
    //             ])
    //             ->count();

    //         $completedOrders = Order::where(
    //                 'delivery_agent_id',
    //                 $agent->id
    //             )
    //             ->where('status', 'delivered')
    //             ->count();

    //         /*
    //         |--------------------------------------------------------------------------
    //         | RESPONSE
    //         |--------------------------------------------------------------------------
    //         */

    //         return response()->json([

    //             'status' => true,

    //             'message' => 'Login successful',

    //             'token' => $token,

    //             'data' => [
    //                 'id' => $agent->id,
    //                 'name' => $agent->name,
    //                 'phone' => $agent->phone,
    //                 'email' => $agent->email,
    //                 'profile_image' => $agent->profile_image_url,
    //                 'vehicle_number' => $agent->vehicle_number,
    //                 'is_active' => (bool) $agent->is_active,
    //                 'is_available' => (bool) $agent->is_available,
    //                 'active_orders' => $activeOrders,
    //                 'completed_orders' => $completedOrders,
    //             ]

    //         ]);

    //     } catch (\Throwable $e) {

    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }
    public function updateFcmToken(Request $request)
    {
        $request->validate([
            'fcm_token' => 'required|string'
        ]);

        $user = auth()->user();

        $user->update([
            'device_tokens' => $request->fcm_token
        ]);

        return response()->json([
            'status' => true,
            'message' => 'FCM token updated successfully'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Profile
    |--------------------------------------------------------------------------
    */

    public function profile(Request $request)
    {
        $agent = auth()->user();

        $activeOrders = Order::where('delivery_agent_id', $agent->id)
            ->whereIn('status', [
                'pending',
                'confirmed',
                'pickup',
                'processing',
                'out_for_delivery'
            ])
            ->count();

        $completedOrders = Order::where('delivery_agent_id', $agent->id)
            ->where('status', 'delivered')
            ->count();

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $agent->id,
                'name' => $agent->name,
                'phone' => $agent->phone,
                'email' => $agent->email,
                'profile_image' => $agent->profile_image_url,
                'vehicle_number' => $agent->vehicle_number,
                'is_active' => (bool) $agent->is_active,
                'is_available' => (bool) $agent->is_available,
                'active_orders' => $activeOrders,
                'completed_orders' => $completedOrders
            ]
        ]);
    }

    public function updateAvailability(Request $request)
    {
        $request->validate([
            'is_available' => 'required|boolean'
        ]);

        $agent = auth()->user();

        $agent->update([
            'is_available' => $request->is_available
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Availability updated successfully'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Orders
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $status = $request->status ?? 'active';

        $query = Order::with([
            'user',
            'address',
            'items.product'
        ])
            ->where('delivery_agent_id', auth()->id());

        if ($status == 'active') {

            $query->whereIn('status', [
                'pending',
                'confirmed',
                'pickup',
                'processing',
                'out_for_delivery'
            ]);
        } elseif ($status == 'completed') {

            $query->where('status', 'delivered');
        } else {

            return response()->json([
                'status' => false,
                'message' => 'Invalid status'
            ], 422);
        }

        $orders = $query->latest()->get();

        $data = $orders->map(function ($order) {

            $firstItem = $order->items->first();

            $productNames = $order->items
                ->pluck('product_name')
                ->unique()
                ->take(2)
                ->implode(' · ');

            return [

                'id' => $order->id,

                'order_number' => $order->order_number,

                'status' => $order->status,

                'status_label' => match ($order->status) {
                    'pending' => 'Assigned',
                    'confirmed' => 'Confirmed',
                    'processing' => 'Picked Up',
                    'out_for_delivery' => 'Out for Delivery',
                    'delivered' => 'Delivered',
                    default => ucfirst($order->status),
                },

                'product_image' =>
                optional($firstItem?->product)->thumbnail_url,

                'product_names' => $productNames,

                'amount' => $order->total_amount,

                'items_count' => $order->items->sum('quantity'),

                'customer_name' =>
                optional($order->user)->name,

                'customer_phone' =>
                optional($order->user)->phone,

                'delivery_address' =>
                optional($order->address)->address,

                'payment_method' =>
                strtoupper($order->payment_method),

                'payment_status' =>
                $order->payment_status,

                'delivery_distance_km' =>
                $order->delivery_distance_km,

                'delivery_time' =>
                optional($order->slot)->start_time
                    ?? $order->created_at->format('h:i A'),
                'slot' => $order->slot,
                'created_at' =>
                $order->created_at->format('d M Y h:i A')
            ];
        });

        return response()->json([
            'status' => true,
            'data' => $data
        ]);
    }
    
public function updateStatus(Request $request, $id)
{
    $validated = $request->validate([
        'status' => 'required|in:processing,pickup,out_for_delivery,delivered,no_response,returned'
    ]);

    $order = Order::where('delivery_agent_id', auth()->id())
        ->findOrFail($id);

    $newStatus = $validated['status'];
    $oldStatus = $order->status;

    if ($oldStatus === $newStatus) {
        return response()->json([
            'status' => true,
            'message' => 'Order is already in this status.',
        ]);
    }

    DB::beginTransaction();

    try {

        $updateData = [
            'status' => $newStatus
        ];

        if ($newStatus === 'out_for_delivery') {
            $updateData['out_for_delivery_at'] = now();
        }

        if ($newStatus === 'delivered') {
            $updateData['delivered_at'] = now();
        }

        $order->update($updateData);

        /*
        |--------------------------------------------------------------------------
        | Update Order Tracking
        |--------------------------------------------------------------------------
        */

        $this->updateOrderTracking($order->fresh());

        /*
        |--------------------------------------------------------------------------
        | Status History
        |--------------------------------------------------------------------------
        */

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status' => $newStatus,
            'remarks' => 'Status updated by delivery agent',
            'updated_by_delivery_agent_id' => auth()->id(),
        ]);

        DB::commit();

    } catch (\Throwable $e) {

        DB::rollBack();

        \Log::error('Driver order status update failed', [
            'order_id' => $id,
            'error' => $e->getMessage(),
        ]);

        return response()->json([
            'status' => false,
            'message' => 'Failed to update order status.',
        ], 500);
    }

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */

    $notificationService = app(NotificationService::class);

    switch ($newStatus) {

        case 'processing':

            $notificationService->send(
                auth()->id(),
                'driver',
                'general',
                'Order Picked Up',
                'You have picked up Order #' . $order->order_number . '.',
                $order->id,
                'order'
            );

            break;

        case 'pickup':

            $notificationService->send(
                auth()->id(),
                'driver',
                'general',
                'Order Ready for Delivery',
                'Order #' . $order->order_number . ' is ready for delivery.',
                $order->id,
                'order'
            );

            break;

        case 'out_for_delivery':

            // Customer notification
            $notificationService->send(
                $order->user_id,
                'customer',
                'order_out_for_delivery',
                'Order Out For Delivery',
                'Your order #' . $order->order_number . ' is out for delivery.',
                $order->id,
                'order'
            );

            // Driver notification
            $notificationService->send(
                auth()->id(),
                'driver',
                'general',
                'Out For Delivery',
                'Order #' . $order->order_number . ' marked as out for delivery.',
                $order->id,
                'order'
            );

            break;

        case 'delivered':

            $notificationService->send(
                auth()->id(),
                'driver',
                'order_delivered',
                'Delivery Completed',
                'Order #' . $order->order_number . ' delivered successfully.',
                $order->id,
                'order'
            );

            break;

        case 'no_response':

            $notificationService->send(
                auth()->id(),
                'driver',
                'general',
                'Customer Not Responding',
                'Order #' . $order->order_number . ' marked as no response.',
                $order->id,
                'order'
            );

            break;

        case 'returned':

            $notificationService->send(
                auth()->id(),
                'driver',
                'general',
                'Order Returned',
                'Order #' . $order->order_number . ' marked as returned.',
                $order->id,
                'order'
            );

            break;
    }

    return response()->json([
        'status' => true,
        'message' => 'Order status updated successfully',

        'data' => [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $newStatus,

            'tracking_active' => OrderDeliveryTracking::where(
                'order_id',
                $order->id
            )->where('is_active', true)->exists(),

            'status_label' => match ($newStatus) {

                'pending' => 'Assigned',
                'confirmed' => 'Accepted',
                'processing' => 'Picked Up',
                'pickup' => 'Pickup',
                'out_for_delivery' => 'Out for Delivery',
                'delivered' => 'Delivered',
                'no_response' => 'No Response',
                'returned' => 'Returned from Delivery',
                'cancelled' => 'Cancelled',

                default => ucfirst(str_replace('_', ' ', $newStatus)),
            }
        ]
    ]);
}

    // public function updateStatus(Request $request, $id)
    // {
    //     /*
    // |--------------------------------------------------------------------------
    // | Validate Status
    // |--------------------------------------------------------------------------
    // |
    // | Delivery agent is allowed to update only delivery-related statuses.
    // |
    // */

    //     $request->validate([
    //         'status' => 'required|in:processing,pickup,out_for_delivery,delivered,no_response,returned'
    //     ]);

    //     /*
    // |--------------------------------------------------------------------------
    // | Get Order
    // |--------------------------------------------------------------------------
    // |
    // | Make sure the order belongs to the logged-in delivery agent.
    // |
    // */

    //     $order = Order::where('delivery_agent_id', auth()->id())
    //         ->findOrFail($id);

    //     $newStatus = $request->status;

    //     /*
    // |--------------------------------------------------------------------------
    // | Update Status
    // |--------------------------------------------------------------------------
    // */

    //     $updateData = [
    //         'status' => $newStatus
    //     ];

    //     /*
    // |--------------------------------------------------------------------------
    // | Status Timestamps
    // |--------------------------------------------------------------------------
    // */

    //     if ($newStatus === 'out_for_delivery') {
    //         $updateData['out_for_delivery_at'] = now();
    //     }

    //     if ($newStatus === 'delivered') {
    //         $updateData['delivered_at'] = now();
    //     }

    //     $order->update($updateData);
    //     OrderStatusHistory::create([
    //         'order_id' => $order->id,
    //         'status' => $newStatus,
    //         'remarks' => 'Status updated by delivery agent',
    //         'updated_by_delivery_agent_id' => auth()->id(),
    //     ]);
    //     /*
    // |--------------------------------------------------------------------------
    // | Notifications
    // |--------------------------------------------------------------------------
    // */

    //     $notificationService = app(NotificationService::class);

    //     /*
    // |--------------------------------------------------------------------------
    // | DRIVER NOTIFICATIONS
    // |--------------------------------------------------------------------------
    // |
    // | Driver can receive notifications for their own status updates.
    // |
    // */

    //     switch ($newStatus) {

    //         /*
    //     |--------------------------------------------------------------------------
    //     | PROCESSING / PICKED UP
    //     |--------------------------------------------------------------------------
    //     */

    //         case 'processing':

    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Order Picked Up',
    //                 'You have picked up Order #' . $order->order_number . '.',
    //                 $order->id,
    //                 'order'
    //             );

    //             /*
    //          * IMPORTANT:
    //          * No customer push notification here.
    //          */

    //             break;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | PICKUP
    //     |--------------------------------------------------------------------------
    //     */

    //         case 'pickup':

    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Order Ready for Delivery',
    //                 'Order #' . $order->order_number . ' is ready for delivery.',
    //                 $order->id,
    //                 'order'
    //             );

    //             /*
    //          * No customer notification.
    //          */

    //             break;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | OUT FOR DELIVERY
    //     |--------------------------------------------------------------------------
    //     |
    //     | CUSTOMER MUST RECEIVE NOTIFICATION HERE.
    //     |
    //     */

    //         case 'out_for_delivery':

    //             /*
    //          * Customer notification
    //          */

    //             $notificationService->send(
    //                 $order->user_id,
    //                 'customer',
    //                 'order_out_for_delivery',
    //                 'Order Out For Delivery',
    //                 'Your order #' . $order->order_number . ' is out for delivery.',
    //                 $order->id,
    //                 'order'
    //             );

    //             /*
    //          * Driver notification
    //          */

    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Out For Delivery',
    //                 'Order #' . $order->order_number . ' marked as out for delivery.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | DELIVERED
    //     |--------------------------------------------------------------------------
    //     */

    //         case 'delivered':

    //             /*
    //          * Driver notification only.
    //          *
    //          * No customer push notification.
    //          */

    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'order_delivered',
    //                 'Delivery Completed',
    //                 'Order #' . $order->order_number . ' delivered successfully.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | NO RESPONSE
    //     |--------------------------------------------------------------------------
    //     */

    //         case 'no_response':

    //             /*
    //          * Driver notification only.
    //          *
    //          * Customer does NOT receive push notification.
    //          */

    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Customer Not Responding',
    //                 'Order #' . $order->order_number . ' marked as no response.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | RETURNED
    //     |--------------------------------------------------------------------------
    //     */

    //         case 'returned':

    //             /*
    //          * Driver notification only.
    //          *
    //          * Customer does NOT receive push notification.
    //          */

    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Order Returned',
    //                 'Order #' . $order->order_number . ' marked as returned.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;
    //     }

    //     /*
    // |--------------------------------------------------------------------------
    // | Response
    // |--------------------------------------------------------------------------
    // */

    //     return response()->json([
    //         'status' => true,

    //         'message' => 'Order status updated successfully',

    //         'data' => [
    //             'order_id' => $order->id,

    //             'order_number' => $order->order_number,

    //             'status' => $newStatus,

    //             'status_label' => match ($newStatus) {

    //                 'pending' => 'Assigned',

    //                 'confirmed' => 'Accepted',

    //                 'processing' => 'Picked Up',

    //                 'pickup' => 'Pickup',

    //                 'out_for_delivery' => 'Out for Delivery',

    //                 'delivered' => 'Delivered',

    //                 'no_response' => 'No Response',

    //                 'returned' => 'Returned from Delivery',

    //                 'cancelled' => 'Cancelled',

    //                 default => ucfirst(
    //                     str_replace('_', ' ', $newStatus)
    //                 ),
    //             }
    //         ]
    //     ]);
    // }
    // public function updateStatus(Request $request, $id)
    // {
    //     $request->validate([
    //         'status' => 'required|in:processing,out_for_delivery,delivered,no_response,returned'
    //     ]);

    //     $order = Order::where('delivery_agent_id', auth()->id())
    //         ->findOrFail($id);

    //     $currentStatus = $order->status;
    //     $newStatus = $request->status;

    //     /*
    // |--------------------------------------------------------------------------
    // | Status Flow Validation
    // |--------------------------------------------------------------------------
    // */

    //     $allowedTransitions = [

    //         'pending' => [
    //             'confirmed'
    //         ],

    //         'confirmed' => [
    //             'processing'
    //         ],

    //         'processing' => [
    //             'out_for_delivery',
    //             'returned'
    //         ],

    //         'out_for_delivery' => [
    //             'delivered',
    //             'no_response',
    //             'returned'
    //         ],

    //         'no_response' => [
    //             'out_for_delivery',
    //             'returned'
    //         ]
    //     ];

    //     if (
    //         !isset($allowedTransitions[$currentStatus]) ||
    //         !in_array($newStatus, $allowedTransitions[$currentStatus])
    //     ) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => "Cannot change status from {$currentStatus} to {$newStatus}"
    //         ], 422);
    //     }

    //     $updateData = [
    //         'status' => $newStatus
    //     ];

    //     if ($newStatus == 'out_for_delivery') {
    //         $updateData['out_for_delivery_at'] = now();
    //     }

    //     if ($newStatus == 'delivered') {
    //         $updateData['delivered_at'] = now();
    //     }

    //     $order->update($updateData);


    //     $notificationService = app(NotificationService::class);

    //     switch ($newStatus) {

    //         case 'processing':

    //             // Customer
    //             $notificationService->send(
    //                 $order->user_id,
    //                 'customer',
    //                 'order_confirmed',
    //                 'Order Picked Up',
    //                 'Your order #' . $order->order_number . ' has been picked up and is being prepared for delivery.',
    //                 $order->id,
    //                 'order'
    //             );

    //             // Driver
    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Order Picked Up',
    //                 'You have picked up Order #' . $order->order_number . '.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;

    //         case 'out_for_delivery':

    //             // Customer
    //             $notificationService->send(
    //                 $order->user_id,
    //                 'customer',
    //                 'order_confirmed',
    //                 'Order Out For Delivery',
    //                 'Your order #' . $order->order_number . ' is out for delivery.',
    //                 $order->id,
    //                 'order'
    //             );

    //             // Driver
    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Out For Delivery',
    //                 'Order #' . $order->order_number . ' marked as out for delivery.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;

    //         case 'delivered':

    //             // Customer
    //             $notificationService->send(
    //                 $order->user_id,
    //                 'customer',
    //                 'order_delivered',
    //                 'Order Delivered',
    //                 'Your order #' . $order->order_number . ' has been delivered successfully.',
    //                 $order->id,
    //                 'order'
    //             );

    //             // Driver
    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'order_delivered',
    //                 'Delivery Completed',
    //                 'Order #' . $order->order_number . ' delivered successfully.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;

    //         case 'no_response':

    //             // Customer
    //             $notificationService->send(
    //                 $order->user_id,
    //                 'customer',
    //                 'general',
    //                 'Delivery Attempted',
    //                 'Our delivery partner could not reach you for Order #' . $order->order_number . '.',
    //                 $order->id,
    //                 'order'
    //             );

    //             // Driver
    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Customer Not Responding',
    //                 'Order #' . $order->order_number . ' marked as no response.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;

    //         case 'returned':

    //             // Customer
    //             $notificationService->send(
    //                 $order->user_id,
    //                 'customer',
    //                 'general',
    //                 'Order Returned',
    //                 'Order #' . $order->order_number . ' has been returned by the delivery partner.',
    //                 $order->id,
    //                 'order'
    //             );

    //             // Driver
    //             $notificationService->send(
    //                 auth()->id(),
    //                 'driver',
    //                 'general',
    //                 'Order Returned',
    //                 'Order #' . $order->order_number . ' marked as returned.',
    //                 $order->id,
    //                 'order'
    //             );

    //             break;
    //     }
    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Order status updated successfully',
    //         'data' => [
    //             'order_id' => $order->id,
    //             'order_number' => $order->order_number,
    //             'status' => $newStatus,
    //             'status_label' => match ($newStatus) {
    //                 'pending' => 'Assigned',
    //                 'confirmed' => 'Accepted',
    //                 'processing' => 'Picked Up',
    //                 'out_for_delivery' => 'Out for Delivery',
    //                 'delivered' => 'Delivered',
    //                 'no_response' => 'No Response',
    //                 'returned' => 'Returned from Delivery',
    //                 'cancelled' => 'Cancelled',
    //                 default => ucfirst($newStatus),
    //             }
    //         ]
    //     ]);
    // }
    public function startProcessing($id)
    {
        $order = Order::where('delivery_agent_id', auth()->id())
            ->findOrFail($id);

        if ($order->status != 'confirmed') {

            return response()->json([
                'status' => false,
                'message' => 'Only confirmed orders can be processed.'
            ], 422);
        }

        $order->update([
            'status' => 'processing'
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Order processing started.'
        ]);
    }
    public function show($id)
    {
        $order = Order::with([
            'user',
            'address',
            'slot',
            'items.product',
            'items.product.deliveryZones',
            'proof',
        ])
            ->where('delivery_agent_id', auth()->id())
            ->findOrFail($id);

        $firstItem = $order->items->first();

        // Pickup store from product delivery zone
        $pickupStore = null;

        if (
            $firstItem &&
            $firstItem->product &&
            $firstItem->product->deliveryZones->count()
        ) {
            $pickupStore = $firstItem
                ->product
                ->deliveryZones
                ->first()
                ->name;
        }

        $data = [

            'order_id' => $order->id,

            'order_number' => $order->order_number,

            'order_status' => $order->status,

            'order_status_label' => match ($order->status) {
                'pending' => 'Assigned',
                'confirmed' => 'Accepted',
                'processing' => 'Picked Up',
                'out_for_delivery' => 'Out for Delivery',
                'delivered' => 'Delivered',
                'no_response' => 'No Response',
                'returned' => 'Returned from Delivery',
                'cancelled' => 'Cancelled',
                default => ucfirst($order->status),
            },

            /*
        |--------------------------------------------------------------------------
        | Customer Details
        |--------------------------------------------------------------------------
        */
            'customer' => [
                'name' => $order->user?->name,
                'phone' => $order->user?->phone,
            ],

            /*
        |--------------------------------------------------------------------------
        | Delivery Information
        |--------------------------------------------------------------------------
        */
            'delivery_information' => [

                'full_address' =>
                trim(
                    ($order->address?->house_no ?? '') . ', ' .
                        ($order->address?->address ?? '') . ', ' .
                        ($order->address?->city ?? '') . ', ' .
                        ($order->address?->state ?? '') . ' - ' .
                        ($order->address?->pincode ?? '')
                ),

                'latitude' =>
                $order->address?->latitude,

                'longitude' =>
                $order->address?->longitude,

                'distance_km' =>
                $order->delivery_distance_km,

                'pickup_store' =>
                $pickupStore,

                'pickup_store_address' =>
                $pickupStore,
            ],

            /*
        |--------------------------------------------------------------------------
        | Order Items
        |--------------------------------------------------------------------------
        */
            'items' => $order->items->map(function ($item) {

                return [

                    'id' => $item->id,

                    'product_id' => $item->product_id,

                    'product_name' => $item->product_name,

                    'product_image' =>
                    optional($item->product)->thumbnail_url,

                    'variant' =>
                    $item->weight_label,

                    'quantity' =>
                    $item->quantity,

                    'unit_price' =>
                    $item->price,

                    'item_total' =>
                    $item->total,

                    'cutting_style' =>
                    $item->cutting_style_name,
                ];
            }),

            /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */
            'summary' => [

                'total_items' =>
                $order->items->count(),

                'subtotal' =>
                $order->subtotal,

                'delivery_charge' =>
                $order->delivery_charge,

                'discount_amount' =>
                $order->discount_amount,

                'tax_amount' =>
                $order->tax_amount,

                'order_total' =>
                $order->total_amount,
            ],

            /*
        |--------------------------------------------------------------------------
        | Payment
        |--------------------------------------------------------------------------
        */
            'payment' => [

                'payment_method' =>
                strtoupper($order->payment_method),

                'payment_status' =>
                $order->payment_status,

                'collection_status' =>
                $order->payment_method == 'cod'
                    ? (
                        $order->payment_status == 'paid'
                        ? 'Collected'
                        : 'Pending'
                    )
                    : 'Paid',
            ],

            /*
        |--------------------------------------------------------------------------
        | Delivery Proof
        |--------------------------------------------------------------------------
        */
            'delivery_proof' => $order->proof ? [
                'id' => $order->proof->id,
                'image' => $order->proof->image_url,
                'notes' => $order->proof->notes,
                'uploaded_at' => $order->proof->uploaded_at,
            ] : null,


        ];

        return response()->json([
            'status' => true,
            'data' => $data
        ]);
    }

public function outForDelivery($id)
{
    $order = Order::where('delivery_agent_id', auth()->id())
        ->findOrFail($id);

    if ($order->status === 'out_for_delivery') {
        return response()->json([
            'status' => true,
            'message' => 'Order is already out for delivery.',
        ]);
    }

    DB::beginTransaction();

    try {

        $order->update([
            'status' => 'out_for_delivery',
            'out_for_delivery_at' => now()
        ]);

        // Activate order tracking
        $this->updateOrderTracking($order->fresh());

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status' => 'out_for_delivery',
            'remarks' => 'Order marked out for delivery by delivery agent',
            'updated_by_delivery_agent_id' => auth()->id(),
        ]);

        DB::commit();

        return response()->json([
            'status' => true,
            'message' => 'Order marked as out for delivery. Tracking started.',
            'data' => [
                'order_id' => $order->id,
                'delivery_agent_id' => auth()->id(),
                'tracking_active' => true,
            ]
        ]);

    } catch (\Throwable $e) {

        DB::rollBack();

        \Log::error('Driver out for delivery failed', [
            'order_id' => $id,
            'error' => $e->getMessage(),
        ]);

        return response()->json([
            'status' => false,
            'message' => 'Failed to update order.',
        ], 500);
    }
}


private function updateOrderTracking(Order $order): void
{
    /*
    |--------------------------------------------------------------------------
    | Start Tracking
    |--------------------------------------------------------------------------
    */

    if (in_array($order->status, ['pickup', 'out_for_delivery'])) {

        if (!$order->delivery_agent_id) {
            return;
        }

        $tracking = OrderDeliveryTracking::firstOrNew([
            'order_id' => $order->id,
        ]);

        $isNewTracking = !$tracking->exists;

        $agentChanged = !$isNewTracking &&
            $tracking->delivery_agent_id != $order->delivery_agent_id;

        if (
            $isNewTracking ||
            !$tracking->is_active ||
            $agentChanged
        ) {
            $tracking->delivery_agent_id = $order->delivery_agent_id;
            $tracking->is_active = true;
            $tracking->started_at = now();
            $tracking->stopped_at = null;

            $tracking->save();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Stop Tracking
    |--------------------------------------------------------------------------
    */

    if (in_array($order->status, ['delivered', 'cancelled'])) {

        OrderDeliveryTracking::where('order_id', $order->id)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'stopped_at' => now(),
            ]);
    }
}

  
public function deliver(Request $request, $id)
{
    $request->validate([
        'image' => 'nullable|image|max:2048',
        'notes' => 'nullable|string'
    ]);

    $order = Order::where('delivery_agent_id', auth()->id())
        ->findOrFail($id);

    if ($order->status === 'delivered') {
        return response()->json([
            'status' => false,
            'message' => 'Order is already delivered.'
        ], 422);
    }

    DB::beginTransaction();

    try {

        $imagePath = null;

        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')
                ->store('delivery-proofs', 'public');
        }

        /*
        |--------------------------------------------------------------------------
        | Delivery Proof
        |--------------------------------------------------------------------------
        */

        DeliveryProof::create([
            'order_id' => $order->id,
            'delivery_agent_id' => auth()->id(),
            'image' => $imagePath,
            'notes' => $request->notes,
            'uploaded_at' => now()
        ]);

        /*
        |--------------------------------------------------------------------------
        | Update Order Status
        |--------------------------------------------------------------------------
        */

        $order->update([
            'status' => 'delivered',
            'delivered_at' => now()
        ]);

        /*
        |--------------------------------------------------------------------------
        | Stop Tracking For This Order Only
        |--------------------------------------------------------------------------
        */

        $this->updateOrderTracking($order->fresh());

        /*
        |--------------------------------------------------------------------------
        | Status History
        |--------------------------------------------------------------------------
        */

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status' => 'delivered',
            'remarks' => 'Order delivered successfully. Delivery proof uploaded.',
            'updated_by_delivery_agent_id' => auth()->id(),
        ]);

        DB::commit();

        /*
        |--------------------------------------------------------------------------
        | Driver Notification
        |--------------------------------------------------------------------------
        */

        app(NotificationService::class)->send(
            auth()->id(),
            'driver',
            'order_delivered',
            'Delivery Completed',
            'Order #' . $order->order_number . ' delivered successfully.',
            $order->id,
            'order'
        );

        return response()->json([
            'status' => true,
            'message' => 'Delivery completed successfully. Tracking stopped.',
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => 'delivered',
                'tracking_active' => false,
                'proof_image' => $imagePath
                    ? asset('storage/' . $imagePath)
                    : null,
            ]
        ]);

    } catch (\Throwable $e) {

        DB::rollBack();

        if ($imagePath && \Storage::disk('public')->exists($imagePath)) {
            \Storage::disk('public')->delete($imagePath);
        }

        \Log::error('Delivery proof upload failed', [
            'order_id' => $id,
            'error' => $e->getMessage(),
        ]);

        return response()->json([
            'status' => false,
            'message' => 'Failed to complete delivery.',
            'error' => $e->getMessage()
        ], 500);
    }
}


    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */

    public function notifications()
    {
        $notifications = Notification::where(
            'receiver_type',
            'driver'
        )
            ->where(
                'user_id',
                auth()->id()
            )
            ->latest()
            ->paginate(20);

        $unreadCount = Notification::where(
            'receiver_type',
            'driver'
        )
            ->where(
                'user_id',
                auth()->id()
            )
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'status' => true,
            'unread_count' => $unreadCount,
            'data' => $notifications
        ]);
    }

    public function markAsRead($id)
    {
        $notification = Notification::where(
            'receiver_type',
            'driver'
        )
            ->where(
                'user_id',
                auth()->id()
            )
            ->findOrFail($id);

        $notification->update([
            'read_at' => now()
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Notification marked as read'
        ]);
    }

    public function markAllAsRead()
    {
        Notification::where(
            'receiver_type',
            'driver'
        )
            ->where(
                'user_id',
                auth()->id()
            )
            ->whereNull('read_at')
            ->update([
                'read_at' => now()
            ]);

        return response()->json([
            'status' => true,
            'message' => 'All notifications marked as read'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Location
    |--------------------------------------------------------------------------
    */

    public function updateLocation(Request $request)
    {
        $request->validate([
            'latitude' => 'required',
            'longitude' => 'required'
        ]);

        $agent = auth()->user();

        $agent->update([
            'current_latitude' => $request->latitude,
            'current_longitude' => $request->longitude
        ]);

        DeliveryAgentLocation::create([
            'delivery_agent_id' => $agent->id,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Location updated'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Logout
    |--------------------------------------------------------------------------
    */

    public function logout(Request $request)
    {
        $agent = auth()->user();

        $agent->update([
            'fcm_token' => null,
            'is_available' => 0
        ]);

        $request->user()
            ->currentAccessToken()
            ->delete();

        return response()->json([
            'status' => true,
            'message' => 'Logged out successfully'
        ]);
    }
}
