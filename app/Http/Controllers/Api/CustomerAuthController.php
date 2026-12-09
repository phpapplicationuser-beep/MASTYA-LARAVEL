<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CallbackRequest;
use App\Models\Complaint;
use App\Models\Notification;
use App\Services\NotificationService;
use App\Models\Order;
class CustomerAuthController extends Controller
{
    /**
     * Display a listing of the resource.
     */
  
public function complaints(Request $request)
{
    $request->validate([
        'order_id' => [
            'required'
        ],

        'subject' => [
            'required',
            'string',
            'max:255',
        ],

        'description' => [
            'required',
            'string',
        ],
    ]);

    $user = auth()->user();

    /*
    |--------------------------------------------------------------------------
    | FIND CUSTOMER ORDER
    |--------------------------------------------------------------------------
    | Accept either:
    |
    | 94
    |
    | OR
    |
    | ORD202610011423342178
    |--------------------------------------------------------------------------
    */

    $orderValue = trim($request->order_id);

    $order = Order::where('user_id', $user->id)
        ->where(function ($query) use ($orderValue) {

            /*
             * Numeric order ID
             */
            if (is_numeric($orderValue)) {
                $query->where('id', (int) $orderValue);
            }

            /*
             * Order number
             */
            $query->orWhere(
                'order_number',
                $orderValue
            );
        })
        ->first();

    /*
    |--------------------------------------------------------------------------
    | ORDER NOT FOUND
    |--------------------------------------------------------------------------
    */

    if (!$order) {
        return response()->json([
            'success' => false,
            'message' => 'Order not found. Please check your order number.',
        ], 404);
    }

    /*
    |--------------------------------------------------------------------------
    | CREATE COMPLAINT
    |--------------------------------------------------------------------------
    */

    $complaint = Complaint::create([
        'user_id' => $user->id,
        'order_id' => $order->id,
        'delivery_zone_id' => $order->delivery_zone_id,
        'subject' => $request->subject,
        'description' => $request->description,
        'status' => 'open',
    ]);

    /*
    |--------------------------------------------------------------------------
    | NOTIFY ADMIN
    |--------------------------------------------------------------------------
    */

    Notification::create([
        'user_id' => $user->id,
        'delivery_zone_id' => $order->delivery_zone_id,
        'receiver_type' => 'admin',
        'type' => 'complaint_created',
        'title' => 'New Complaint',
        'message' => 'Complaint received against Order #' .
            $order->order_number,
        'reference_id' => $complaint->id,
        'reference_type' => 'complaint',
    ]);

    /*
    |--------------------------------------------------------------------------
    | ADMIN PUSH NOTIFICATION
    |--------------------------------------------------------------------------
    */

    app(NotificationService::class)->sendToAdmins(
        'complaint_created',
        'New Complaint',
        'Complaint received for Order #' .
            $order->order_number,
        $complaint->id,
        'complaint'
    );

    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    return response()->json([
        'success' => true,
        'message' => 'Complaint submitted successfully',
        'data' => [
            'id' => $complaint->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $complaint->status,
        ],
    ]);
}


public function store(Request $request)
{
    $request->validate([
        'order_id' => [
            'required',
        ],

        'phone' => [
            'required',
            'string',
            'max:15',
        ],

        'remarks' => [
            'nullable',
            'string',
            'max:1000',
        ],
    ]);

    $user = auth()->user();

    /*
    |--------------------------------------------------------------------------
    | FIND CUSTOMER ORDER
    |--------------------------------------------------------------------------
    | Accept either:
    |
    | 94
    |
    | OR
    |
    | ORD202610011423342178
    |--------------------------------------------------------------------------
    */

    $orderValue = trim($request->order_id);

    $order = Order::where('user_id', $user->id)
        ->where(function ($query) use ($orderValue) {

            /*
             * Numeric database order ID
             */
            if (is_numeric($orderValue)) {
                $query->where('id', (int) $orderValue);
            }

            /*
             * Customer-facing order number
             */
            $query->orWhere(
                'order_number',
                $orderValue
            );
        })
        ->first();

    /*
    |--------------------------------------------------------------------------
    | ORDER NOT FOUND
    |--------------------------------------------------------------------------
    */

    if (!$order) {
        return response()->json([
            'success' => false,
            'message' => 'Order not found. Please check your order number.',
        ], 404);
    }

    /*
    |--------------------------------------------------------------------------
    | CREATE CALLBACK REQUEST
    |--------------------------------------------------------------------------
    */

    $callback = CallbackRequest::create([
        'user_id' => $user->id,
        'order_id' => $order->id,
        'delivery_zone_id' => $order->delivery_zone_id,
        'name' => $user->name,
        'phone' => $request->phone,
        'remarks' => $request->remarks,
        'status' => 'pending',
    ]);

    /*
    |--------------------------------------------------------------------------
    | NOTIFY ADMIN
    |--------------------------------------------------------------------------
    */

    Notification::create([
        'user_id' => $user->id,
        'delivery_zone_id' => $order->delivery_zone_id,
        'receiver_type' => 'admin',
        'type' => 'callback_request',
        'title' => 'New Call Back Request',
        'message' => $user->name .
            ' requested a call back for Order #' .
            $order->order_number,
        'reference_id' => $callback->id,
        'reference_type' => 'callback_request',
    ]);

    /*
    |--------------------------------------------------------------------------
    | ADMIN PUSH NOTIFICATION
    |--------------------------------------------------------------------------
    */

    app(NotificationService::class)->sendToAdmins(
        'callback_request',
        'New Call Back Request',
        $user->name .
            ' requested a call back for Order #' .
            $order->order_number,
        $callback->id,
        'callback_request'
    );

    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    return response()->json([
        'success' => true,
        'message' => 'Call back request submitted successfully',
        'data' => [
            'id' => $callback->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $callback->status,
        ],
    ]);
}



    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
