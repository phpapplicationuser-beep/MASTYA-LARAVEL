<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Models\OrderStatusHistory;
use App\Models\Coupon;
use App\Models\Cart;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\DeliveryAgentLocation;
use Illuminate\Support\Facades\DB;
use App\Models\ReviewImage;
use App\Models\Review;
use App\Models\DeliverySlot;
use App\Models\Notification;
use App\Services\NotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use App\Models\CuttingStyle;
use App\Models\DeliveryAgent;
use App\Models\Category;
use App\Models\DeliveryZone;
use App\Exports\OrdersExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Refund;
use App\Models\WebSetting;
use Razorpay\Api\Api;
use App\Models\OrderDeliveryTracking;
use Illuminate\Support\Facades\Log;

class ManageOrdersController extends Controller
{

public function index(Request $request)
{
    $query = Order::with([
        'user',
        'deliveryAgent',
        'address',
        'deliveryZone',
        'slot',
        'items.product',
        'items.weightVariant',
        'items.cuttingStyle',
        'payment',

        // Product offer details
        'productOffers.items.product',
        'productOffers.items.productVariant',
    ]);

    /*
    |--------------------------------------------------------------------------
    | DELIVERY ZONE
    |--------------------------------------------------------------------------
    */

    if ($request->filled('delivery_zone_id')) {
        $query->where('delivery_zone_id', $request->delivery_zone_id);
    }

    /*
    |--------------------------------------------------------------------------
    | PINCODE
    |--------------------------------------------------------------------------
    */

    if ($request->filled('pincode')) {
        $query->whereHas('address', function ($q) use ($request) {
            $q->where('pincode', $request->pincode);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | DISTANCE FILTER
    |--------------------------------------------------------------------------
    */

    if ($request->filled('min_distance')) {
        $query->where('delivery_distance_km', '>=', $request->min_distance);
    }

    if ($request->filled('max_distance')) {
        $query->where('delivery_distance_km', '<=', $request->max_distance);
    }

    /*
    |--------------------------------------------------------------------------
    | STATUS
    |--------------------------------------------------------------------------
    */

    if ($request->filled('status')) {
        $statuses = is_array($request->status)
            ? $request->status
            : [$request->status];

        $query->whereIn('status', $statuses);
    }

    /*
    |--------------------------------------------------------------------------
    | PAYMENT STATUS
    |--------------------------------------------------------------------------
    */

    if ($request->filled('payment_status')) {
        $query->where('payment_status', $request->payment_status);
    }

    /*
    |--------------------------------------------------------------------------
    | SLOT
    |--------------------------------------------------------------------------
    */

    if ($request->filled('slot_id')) {
        $query->where('delivery_slot_id', $request->slot_id);
    }

    /*
    |--------------------------------------------------------------------------
    | DATE RANGE
    |--------------------------------------------------------------------------
    */

    if ($request->filled('from_date') && $request->filled('to_date')) {
        $query->whereBetween('created_at', [
            $request->from_date . ' 00:00:00',
            $request->to_date . ' 23:59:59',
        ]);
    } elseif ($request->filled('from_date')) {
        $query->whereDate('created_at', '>=', $request->from_date);
    } elseif ($request->filled('to_date')) {
        $query->whereDate('created_at', '<=', $request->to_date);
    }

    /*
    |--------------------------------------------------------------------------
    | PAYMENT METHOD
    |--------------------------------------------------------------------------
    */

    if ($request->filled('payment_method')) {
        $query->where('payment_method', $request->payment_method);
    }

    /*
    |--------------------------------------------------------------------------
    | ORDER THROUGH
    |--------------------------------------------------------------------------
    */

    if ($request->filled('order_through')) {
        $query->where('order_through', $request->order_through);
    }

    /*
    |--------------------------------------------------------------------------
    | SEARCH ORDER / CUSTOMER
    |--------------------------------------------------------------------------
    */

    if ($request->filled('search')) {
        $search = $request->search;

        $query->where(function ($q) use ($search) {
            $q->where('order_number', 'like', "%{$search}%")

                ->orWhereHas('user', function ($userQuery) use ($search) {
                    $userQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                })

                ->orWhereHas('address', function ($addressQuery) use ($search) {
                    $addressQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('pincode', 'like', "%{$search}%");
                });
        });
    }

    /*
    |--------------------------------------------------------------------------
    | SORTING
    |--------------------------------------------------------------------------
    */

    switch ($request->get('sort_by')) {

        case 'distance_high_low':
            $query
                ->orderByDesc('delivery_distance_km')
                ->orderByDesc('created_at');
            break;

        case 'distance_low_high':
            $query
                ->orderBy('delivery_distance_km')
                ->orderByDesc('created_at');
            break;

        case 'slot_low_high':
            $query
                ->leftJoin(
                    'delivery_slots',
                    'orders.delivery_slot_id',
                    '=',
                    'delivery_slots.id'
                )
                ->select('orders.*')
                ->orderByRaw("
                    CASE WHEN orders.delivery_date IS NULL
                    THEN 1 ELSE 0 END ASC
                ")
                ->orderBy('orders.delivery_date', 'asc')
                ->orderBy('delivery_slots.delivery_start_time', 'asc')
                ->orderBy('delivery_slots.delivery_end_time', 'asc')
                ->orderBy('orders.created_at', 'desc');
            break;

        case 'slot_high_low':
            $query
                ->leftJoin(
                    'delivery_slots',
                    'orders.delivery_slot_id',
                    '=',
                    'delivery_slots.id'
                )
                ->select('orders.*')
                ->orderByRaw("
                    CASE WHEN orders.delivery_date IS NULL
                    THEN 1 ELSE 0 END ASC
                ")
                ->orderBy('orders.delivery_date', 'desc')
                ->orderBy('delivery_slots.delivery_start_time', 'desc')
                ->orderBy('delivery_slots.delivery_end_time', 'desc')
                ->orderBy('orders.created_at', 'desc');
            break;

        default:
            $query->latest('created_at');
            break;
    }

    /*
    |--------------------------------------------------------------------------
    | PAGINATION
    |--------------------------------------------------------------------------
    */

    $orders = $query->paginate(20);

    /*
    |--------------------------------------------------------------------------
    | FORMAT RESPONSE
    |--------------------------------------------------------------------------
    */

    $orders->getCollection()->transform(function ($order) {

        /*
        |--------------------------------------------------------------------------
        | SLOT TIME FORMATTING
        |--------------------------------------------------------------------------
        */

        if ($order->slot) {
            $order->slot->start_time = $this->formatSlotTime(
                $order->slot->start_time
            );

            $order->slot->end_time = $this->formatSlotTime(
                $order->slot->end_time
            );

            $order->slot->delivery_start_time = $this->formatSlotTime(
                $order->slot->delivery_start_time
            );

            $order->slot->delivery_end_time = $this->formatSlotTime(
                $order->slot->delivery_end_time
            );
        }

        /*
        |--------------------------------------------------------------------------
        | BILL SUMMARY
        |--------------------------------------------------------------------------
        */

        $order->bill_summary = [
            'item_total' => (float) $order->item_total,
            'product_offer_savings' => (float) $order->product_offer_savings,
            'coupon_discount' => (float) $order->coupon_discount,
            'discount_amount' => (float) $order->discount_amount,
            'subtotal' => (float) $order->subtotal,
            'tax_amount' => (float) $order->tax_amount,
            'delivery_charge' => (float) $order->delivery_charge,
            'additional_charges' => (float) $order->additional_charges,
            'grand_total' => (float) $order->total_amount,
        ];

        /*
        |--------------------------------------------------------------------------
        | PRODUCT OFFERS
        |--------------------------------------------------------------------------
        */

        $order->product_offers = $order->productOffers->map(function ($offer) {

            return [
                'id' => $offer->id,
                'coupon_id' => $offer->coupon_id,
                'offer_name' => $offer->offer_name,
                'offer_type' => $offer->offer_type,
                'offer_selection_mode' => $offer->offer_selection_mode,

                'items' => $offer->items->map(function ($offerItem) {

                    return [
                        'id' => $offerItem->id,
                        'order_item_id' => $offerItem->order_item_id,
                        'product_id' => $offerItem->product_id,
                        'product_variant_id' => $offerItem->product_variant_id,
                        'product_name' => $offerItem->product_name,
                        'weight_label' => $offerItem->weight_label,
                        'original_price' => (float) $offerItem->original_price,
                        'offer_quantity' => (float) $offerItem->offer_quantity,
                        'offer_unit' => $offerItem->offer_unit,
                        'offer_price' => (float) $offerItem->offer_price,
                        'is_free_product' => (bool) $offerItem->is_free_product,
                        'discount_amount' => (float) $offerItem->discount_amount,

                        'product' => $offerItem->product,
                        'product_variant' => $offerItem->productVariant,
                    ];
                })->values(),
            ];
        })->values();

        // Remove original relationship key to avoid duplicate response data.
        $order->unsetRelation('productOffers');

        return $order;
    });

    return response()->json([
        'status' => true,
        'data' => $orders,
    ]);
}

    public function refund(Request $request, $id)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'refund_method' => 'required|in:razorpay,cash,upi,card,bank_transfer,other',
            'transaction_id' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:1000',
        ]);

        DB::beginTransaction();

        try {

            $order = Order::with('payment')->findOrFail($id);

            $amount = round((float) $request->amount, 2);

            /*
        |--------------------------------------------------------------------------
        | Find payment
        |--------------------------------------------------------------------------
        */

            $payment = Payment::where('order_id', $order->id)
                ->where('status', 'paid')
                ->latest()
                ->first();

            if (!$payment) {
                throw new \Exception('No paid payment found for this order.');
            }

            /*
        |--------------------------------------------------------------------------
        | Check already refunded amount
        |--------------------------------------------------------------------------
        */

            $alreadyRefunded = Refund::where('order_id', $order->id)
                ->whereIn('status', ['pending', 'processed'])
                ->sum('amount');

            $alreadyRefunded = round((float) $alreadyRefunded, 2);

            $paidAmount = round((float) $payment->paid_amount, 2);

            $remainingRefundable = round(
                $paidAmount - $alreadyRefunded,
                2
            );

            if ($amount > $remainingRefundable) {
                throw new \Exception(
                    "Refund amount cannot exceed remaining refundable amount of ₹{$remainingRefundable}."
                );
            }

            /*
        |--------------------------------------------------------------------------
        | ONLINE / RAZORPAY REFUND
        |--------------------------------------------------------------------------
        */

            if ($request->refund_method === 'razorpay') {

                if ($order->payment_method !== 'online') {
                    throw new \Exception(
                        'Razorpay refund is only available for online payments.'
                    );
                }

                if ($payment->gateway !== 'razorpay') {
                    throw new \Exception(
                        'Payment gateway is not Razorpay.'
                    );
                }

                $settings = WebSetting::first();

                if (!$settings) {
                    throw new \Exception(
                        'Website payment settings are not configured.'
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | Get actual Razorpay payment ID
            |--------------------------------------------------------------------------
            |
            | payment->transaction_id contains order_xxx.
            | The actual pay_xxx is stored in payment_transactions
            | after successful verification.
            |
            */

                $paymentTransaction = PaymentTransaction::where(
                    'payment_id',
                    $payment->id
                )
                    ->where('status', 'paid')
                    ->latest()
                    ->first();

                if (!$paymentTransaction) {
                    throw new \Exception(
                        'Razorpay payment ID not found.'
                    );
                }

                $razorpayPaymentId = $paymentTransaction->transaction_id;

                if (!str_starts_with($razorpayPaymentId, 'pay_')) {
                    throw new \Exception(
                        'Invalid Razorpay payment ID.'
                    );
                }

                $api = new Api(
                    $settings->razorpay_key,
                    $settings->razorpay_secret
                );

                /*
            |--------------------------------------------------------------------------
            | Razorpay amount is in paise
            |--------------------------------------------------------------------------
            */

                $razorpayPayment = $api
                    ->payment
                    ->fetch($razorpayPaymentId);

                $razorpayRefund = $razorpayPayment->refund([
                    'amount' => (int) round($amount * 100)
                ]);
                $refund = Refund::create([
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'refund_method' => 'razorpay',
                    'amount' => $amount,
                    'status' => 'processed',
                    'gateway_refund_id' => $razorpayRefund['id'] ?? null,
                    'transaction_id' => $razorpayPaymentId,
                    'note' => $request->note,
                    'gateway_response' => json_decode(
                        json_encode($razorpayRefund),
                        true
                    ),
                    'refunded_at' => now(),
                    'created_by' => auth()->id(),
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | COD / MANUAL REFUND
        |--------------------------------------------------------------------------
        */ else {

                if ($order->payment_method !== 'cod') {
                    throw new \Exception(
                        'Manual refund methods are only available for COD orders.'
                    );
                }

                $refund = Refund::create([
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'refund_method' => $request->refund_method,
                    'amount' => $amount,
                    'status' => 'processed',
                    'gateway_refund_id' => null,
                    'transaction_id' => $request->transaction_id,
                    'note' => $request->note,
                    'gateway_response' => null,
                    'refunded_at' => now(),
                    'created_by' => auth()->id(),
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Update payment balance
        |--------------------------------------------------------------------------
        */

            $totalRefunded = Refund::where('payment_id', $payment->id)
                ->whereIn('status', ['pending', 'processed'])
                ->sum('amount');

            $totalRefunded = round((float) $totalRefunded, 2);

            $newPaidAmount = max(
                0,
                round($paidAmount - $totalRefunded, 2)
            );

            $payment->update([
                'paid_amount' => $newPaidAmount,
                'balance_amount' => 0,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Order payment status
        |--------------------------------------------------------------------------
        */

            if ($totalRefunded >= $paidAmount) {

                $order->update([
                    'payment_status' => 'refunded',
                ]);
            } else {

                $order->update([
                    'payment_status' => 'partially_refunded',
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Refund processed successfully.',
                'refund' => $refund,
                'payment' => [
                    'paid_amount' => $newPaidAmount,
                    'refunded_amount' => $totalRefunded,
                    'remaining_refundable' => max(
                        0,
                        round($paidAmount - $totalRefunded, 2)
                    ),
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {

            DB::rollBack();

            throw $e;
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    public function bulkUpdateStatus(Request $request)
    {
        $validated = $request->validate([
            'order_ids' => 'required|array|min:1',
            'order_ids.*' => 'required|integer|exists:orders,id',

            'status' => [
                'required',
                'in:pending,confirmed,processing,pickup,out_for_delivery,delivered,cancelled,no_response,returned',
            ],

            'cancelled_reason' => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();

        try {

            $orders = Order::whereIn('id', $validated['order_ids'])
                ->get();

            if ($orders->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No valid orders found.',
                ], 404);
            }

            $updated = [];

            foreach ($orders as $order) {

                $oldStatus = $order->status;
                $newStatus = $validated['status'];

                /*
            |--------------------------------------------------------------------------
            | Skip if already same status
            |--------------------------------------------------------------------------
            */

                if ($oldStatus === $newStatus) {
                    continue;
                }

                /*
            |--------------------------------------------------------------------------
            | Update timestamps
            |--------------------------------------------------------------------------
            */

                $updateData = [
                    'status' => $newStatus,
                ];

                switch ($newStatus) {

                    case 'confirmed':
                        $updateData['confirmed_at'] = now();
                        break;

                    case 'out_for_delivery':
                        $updateData['out_for_delivery_at'] = now();
                        break;

                    case 'delivered':
                        $updateData['delivered_at'] = now();
                        break;

                    case 'cancelled':
                        $updateData['cancelled_at'] = now();
                        $updateData['cancelled_reason'] =
                            $validated['cancelled_reason'] ?? 'Cancelled by admin';
                        break;
                }

                $order->update($updateData);
   /*
            |--------------------------------------------------------------------------
            | Update Order Tracking
            |--------------------------------------------------------------------------
            */

            $this->updateOrderTracking($order);

                /*
            |--------------------------------------------------------------------------
            | Status History
            |--------------------------------------------------------------------------
            */

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status' => $newStatus,
                    'remarks' => 'Status updated by admin (bulk update)',
                    'updated_by_admin_id' => auth()->id(),
                ]);
                $updated[] = [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                ];
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => count($updated) . ' order(s) updated successfully.',
                'updated_count' => count($updated),
                'orders' => $updated,
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Failed to update orders.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
    /*
|--------------------------------------------------------------------------
| FORMAT SLOT TIME
|--------------------------------------------------------------------------
|
| Supports:
|
| 08:30
| 08:30:00
| 19:59
| 19:59:00
|
| Returns:
|
| 08:30 AM
| 07:59 PM
|
|--------------------------------------------------------------------------
*/

    private function formatSlotTime($time)
    {
        if (!$time) {
            return null;
        }

        try {

            $time = trim($time);

            // HH:mm:ss
            if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {

                return \Carbon\Carbon::createFromFormat(
                    'H:i:s',
                    $time
                )->format('h:i A');
            }

            // HH:mm
            if (preg_match('/^\d{2}:\d{2}$/', $time)) {

                return \Carbon\Carbon::createFromFormat(
                    'H:i',
                    $time
                )->format('h:i A');
            }

            // Fallback
            return \Carbon\Carbon::parse($time)
                ->format('h:i A');
        } catch (\Exception $e) {

            // Don't break the whole order API
            // if one bad time value exists.
            return $time;
        }
    }

    public function pincodes()
    {
        $pincodes = CustomerAddress::query()
            ->whereNotNull('pincode')
            ->where('pincode', '!=', '')
            ->distinct()
            ->orderBy('pincode')
            ->pluck('pincode')
            ->map(fn($pincode) => (string) $pincode)
            ->values();

        return response()->json([
            'status' => true,
            'data' => $pincodes,
        ]);
    }
    public function deliverySlots()
    {
        $slots = DeliverySlot::query()
            ->where('is_active', true)
            ->with('days')
            ->orderBy('start_time')
            ->get()
            ->map(function ($slot) {

                return [
                    'id' => $slot->id,
                    'name' => $slot->title,
                    'start_time' => $slot->start_time,
                    'end_time' => $slot->end_time,
                    'max_orders' => $slot->max_orders,
                    'is_active' => $slot->is_active,
                ];
            });

        return response()->json([
            'status' => true,
            'data' => $slots,
        ]);
    }
    public function deliveryPartners()
    {
        $partners = DeliveryAgent::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'phone',
                'email',
                'profile_image',
                'vehicle_number',
                'is_active',
                'is_available',
                'current_latitude',
                'current_longitude',
            ]);

        return response()->json([
            'status' => true,
            'data' => $partners,
        ]);
    }

    public function stats()
    {
        return response()->json([
            'status' => true,
            'data' => [
                'today_orders' => Order::whereDate('created_at', today())->count(),
                'revenue' => Order::where('payment_status', 'paid')->sum('total_amount'),
                'pending_orders' => Order::where('status', 'pending')->count(),
            ]
        ]);
    }
    /*
|--------------------------------------------------------------------------
| SHOW ORDER
|--------------------------------------------------------------------------
*/

    public function show($id)
    {
        /*
    |--------------------------------------------------------------------------
    | LOAD ORDER WITH RELATIONSHIPS
    |--------------------------------------------------------------------------
    */

        $order = Order::with([
            'user',
            'items.product',
            'items.weightVariant',
            'deliveryAgent',
            'payment.transactions',
            'statusHistories',
            'address',
            'coupon',
            'slot',
            'refunds',
            'proof',
            'deliveryZone',
            'productOffers'
        ])->findOrFail($id);



        /*
        |--------------------------------------------------------------------------
        | FORMAT DELIVERY SLOT TIME
        |--------------------------------------------------------------------------
        */

        if ($order->slot) {

            $timeFields = [
                'start_time',
                'end_time',
                'delivery_start_time',
                'delivery_end_time',
            ];

            foreach ($timeFields as $field) {

                if (!empty($order->slot->{$field})) {

                    $order->slot->{$field} = \Carbon\Carbon::parse(
                        $order->slot->{$field}
                    )->format('h:i A');
                }
            }
        }



        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([
            'status' => true,
            'data' => $order
        ]);
    }

    public function updateOrder(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        $validated = $request->validate([

            'customer_name' => 'required',

            'customer_phone' => 'required',

            'delivery_date' => 'nullable',

            'delivery_slot_id' => 'nullable',

            'admin_note' => 'nullable'

        ]);

        $order->update($validated);

        return response()->json([
            'status' => true,
            'message' => 'Order updated'
        ]);
    }

    public function assignAgent(Request $request, $id)
    {
        $request->validate([
            'delivery_agent_id' => 'required|exists:delivery_agents,id'
        ]);

        $order = Order::findOrFail($id);

        $oldAgentId = $order->delivery_agent_id;
        $newAgentId = $request->delivery_agent_id;

        $order->update([
            'delivery_agent_id' => $newAgentId
        ]);

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status'   => 'agent_assigned',
            'remarks'  => 'Delivery agent assigned by admin'
        ]);

        /*
    |--------------------------------------------------------------------------
    | New Driver Notification
    |--------------------------------------------------------------------------
    */

        app(NotificationService::class)->send(
            $newAgentId,
            'driver',
            'order_assigned',
            'New Order Assigned',
            'Order #' . $order->order_number . ' has been assigned to you.',
            $order->id,
            'order'
        );

        /*
    |--------------------------------------------------------------------------
    | Customer Notification
    |--------------------------------------------------------------------------
    */

        // app(NotificationService::class)->send(
        //     $order->user_id,
        //     'customer',
        //     'delivery_agent_assigned',
        //     'Delivery Partner Assigned',
        //     'A delivery partner has been assigned to your order #' .
        //         $order->order_number . '.',
        //     $order->id,
        //     'order'
        // );

        /*
    |--------------------------------------------------------------------------
    | Admin Notification
    |--------------------------------------------------------------------------
    */

        app(NotificationService::class)->sendToAdmins(
            'delivery_agent_assigned',
            'Delivery Agent Assigned',
            'A delivery agent has been assigned to order #' .
                $order->order_number . '.',
            $order->id,
            'order'
        );

        /*
    |--------------------------------------------------------------------------
    | Notify Previous Driver if Reassigned
    |--------------------------------------------------------------------------
    */

        if ($oldAgentId && $oldAgentId != $newAgentId) {

            app(NotificationService::class)->send(
                $oldAgentId,
                'driver',
                'order_unassigned',
                'Order Reassigned',
                'Order #' . $order->order_number .
                    ' has been reassigned to another delivery agent.',
                $order->id,
                'order'
            );
        }

        return response()->json([
            'status'  => true,
            'message' => 'Agent Assigned'
        ]);
    }

    public function getAgentLocation($id)
    {
        $order = Order::findOrFail($id);

        $location = DeliveryAgentLocation::where(
            'delivery_agent_id',
            $order->delivery_agent_id
        )->latest()->first();

        return response()->json([
            'status' => true,
            'data' => $location
        ]);
    }

    // public function changeStatus(Request $request, $id)
    // {
    //     $request->validate([
    //         'status' => 'required',
    //         'remarks' => 'nullable|string',
    //     ]);

    //     $order = Order::findOrFail($id);

    //     $oldStatus = $order->status;
    //     $newStatus = $request->status;

    //     // Update order
    //     $order->update([
    //         'status' => $newStatus
    //     ]);

    //     // Status history
    //     OrderStatusHistory::create([
    //         'order_id' => $order->id,
    //         'status' => $newStatus,
    //         'remarks' => $request->remarks,
    //         'updated_by_admin_id' => auth()->id(),
    //     ]);

    //     /*
    // |--------------------------------------------------------------------------
    // | Customer Notifications
    // |--------------------------------------------------------------------------
    // */

    //             /*
    //     |--------------------------------------------------------------------------
    //     | Customer Notifications
    //     |--------------------------------------------------------------------------
    //     | Customer push notifications are required only for:
    //     |
    //     | - Order Confirmed
    //     | - Order Cancelled
    //     | - Order Out For Delivery
    //     |--------------------------------------------------------------------------
    //     */

    //     $customerNotifications = [

    //         'confirmed' => [
    //             'type'    => 'order_confirmed',
    //             'title'   => 'Order Confirmed',
    //             'message' => 'Your order #' . $order->order_number . ' has been confirmed.',
    //         ],

    //         'cancelled' => [
    //             'type'    => 'order_cancelled',
    //             'title'   => 'Order Cancelled',
    //             'message' => 'Your order #' . $order->order_number . ' has been cancelled.',
    //         ],

    //         'out_for_delivery' => [
    //             'type'    => 'order_out_for_delivery',
    //             'title'   => 'Out For Delivery',
    //             'message' => 'Your order #' . $order->order_number . ' is on the way.',
    //         ],
    //     ];

    //     if (isset($customerNotifications[$newStatus])) {

    //         $notification = $customerNotifications[$newStatus];

    //         app(NotificationService::class)->send(
    //             $order->user_id,
    //             'customer',
    //             $notification['type'],
    //             $notification['title'],
    //             $notification['message'],
    //             $order->id,
    //             'order'
    //         );
    //     }

    //     /*
    // |--------------------------------------------------------------------------
    // | Driver Notifications
    // |--------------------------------------------------------------------------
    // */

    //     if ($order->delivery_agent_id) {

    //         $driverNotifications = [

    //             'out_for_delivery' => [
    //                 'type'    => 'order_out_for_delivery',
    //                 'title'   => 'Start Delivery',
    //                 'message' => 'Start delivery for order #' . $order->order_number . '.',
    //             ],

    //             'delivered' => [
    //                 'type'    => 'order_delivered',
    //                 'title'   => 'Delivery Completed',
    //                 'message' => 'Order #' . $order->order_number . ' has been delivered successfully.',
    //             ],

    //             'cancelled' => [
    //                 'type'    => 'order_cancelled',
    //                 'title'   => 'Order Cancelled',
    //                 'message' => 'Assigned order #' . $order->order_number . ' has been cancelled.',
    //             ],

    //             'returned' => [
    //                 'type'    => 'order_returned',
    //                 'title'   => 'Order Returned',
    //                 'message' => 'Order #' . $order->order_number . ' has been returned.',
    //             ],
    //         ];

    //         if (isset($driverNotifications[$newStatus])) {

    //             $notification = $driverNotifications[$newStatus];

    //             app(NotificationService::class)->send(
    //                 $order->delivery_agent_id,
    //                 'driver',
    //                 $notification['type'],
    //                 $notification['title'],
    //                 $notification['message'],
    //                 $order->id,
    //                 'order'
    //             );
    //         }
    //     }

    //     /*
    // |--------------------------------------------------------------------------
    // | Admin Notifications
    // |--------------------------------------------------------------------------
    // */

    //     app(NotificationService::class)->sendToAdmins(
    //         'order_status_changed',
    //         'Order Status Updated',
    //         'Order #' . $order->order_number .
    //             ' status changed from ' . $oldStatus .
    //             ' to ' . $newStatus . '.',
    //         $order->id,
    //         'order'
    //     );

    //     return response()->json([
    //         'status'  => true,
    //         'message' => 'Status Updated',
    //         'data'    => [
    //             'order_id' => $order->id,
    //             'old_status' => $oldStatus,
    //             'status' => $newStatus,
    //         ]
    //     ]);
    // }


public function changeStatus(Request $request, $id)
{
    $validated = $request->validate([
        'status' => [
            'required',
            'in:pending,confirmed,processing,pickup,out_for_delivery,delivered,cancelled,no_response,returned',
        ],
        'remarks' => 'nullable|string',
        'cancelled_reason' => 'nullable|string|max:500',
    ]);

    try {

        $order = Order::findOrFail($id);

        $oldStatus = $order->status;
        $newStatus = $validated['status'];

        /*
        |--------------------------------------------------------------------------
        | Update Order + Tracking + History
        |--------------------------------------------------------------------------
        */

        DB::transaction(function () use (
            $order,
            $oldStatus,
            $newStatus,
            $validated
        ) {

            if ($oldStatus !== $newStatus) {

                $updateData = [
                    'status' => $newStatus,
                ];

                switch ($newStatus) {

                    case 'confirmed':
                        $updateData['confirmed_at'] = now();
                        break;

                    case 'out_for_delivery':
                        $updateData['out_for_delivery_at'] = now();
                        break;

                    case 'delivered':
                        $updateData['delivered_at'] = now();
                        break;

                    case 'cancelled':
                        $updateData['cancelled_at'] = now();
                        $updateData['cancelled_reason'] =
                            $validated['cancelled_reason']
                            ?? 'Cancelled by admin';
                        break;
                }

                $order->update($updateData);

                /*
                |--------------------------------------------------------------------------
                | Status History
                |--------------------------------------------------------------------------
                */

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status' => $newStatus,
                    'remarks' => $validated['remarks'] ?? null,
                    'updated_by_admin_id' => auth()->id(),
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Order Delivery Tracking
            |--------------------------------------------------------------------------
            */

            $this->updateOrderTracking($order->fresh());
        });

        // No duplicate notifications if status has not changed.
        if ($oldStatus === $newStatus) {
            return response()->json([
                'status' => true,
                'message' => 'Order status is already ' . $newStatus,
                'data' => [
                    'order_id' => $order->id,
                    'old_status' => $oldStatus,
                    'status' => $newStatus,
                ]
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Customer Notifications
        |--------------------------------------------------------------------------
        */

        $customerNotifications = [

            'confirmed' => [
                'type' => 'order_confirmed',
                'title' => 'Order Confirmed',
                'message' => 'Your order #' . $order->order_number . ' has been confirmed.',
            ],

            'cancelled' => [
                'type' => 'order_cancelled',
                'title' => 'Order Cancelled',
                'message' => 'Your order #' . $order->order_number . ' has been cancelled.',
            ],

            'out_for_delivery' => [
                'type' => 'order_out_for_delivery',
                'title' => 'Out For Delivery',
                'message' => 'Your order #' . $order->order_number . ' is on the way.',
            ],
        ];

        if (isset($customerNotifications[$newStatus])) {

            $notification = $customerNotifications[$newStatus];

            app(NotificationService::class)->send(
                $order->user_id,
                'customer',
                $notification['type'],
                $notification['title'],
                $notification['message'],
                $order->id,
                'order'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Driver Notifications
        |--------------------------------------------------------------------------
        */

        if ($order->delivery_agent_id) {

            $driverNotifications = [

                'out_for_delivery' => [
                    'type' => 'order_out_for_delivery',
                    'title' => 'Start Delivery',
                    'message' => 'Start delivery for order #' . $order->order_number . '.',
                ],

                'delivered' => [
                    'type' => 'order_delivered',
                    'title' => 'Delivery Completed',
                    'message' => 'Order #' . $order->order_number . ' has been delivered successfully.',
                ],

                'cancelled' => [
                    'type' => 'order_cancelled',
                    'title' => 'Order Cancelled',
                    'message' => 'Assigned order #' . $order->order_number . ' has been cancelled.',
                ],

                'returned' => [
                    'type' => 'order_returned',
                    'title' => 'Order Returned',
                    'message' => 'Order #' . $order->order_number . ' has been returned.',
                ],
            ];

            if (isset($driverNotifications[$newStatus])) {

                $notification = $driverNotifications[$newStatus];

                app(NotificationService::class)->send(
                    $order->delivery_agent_id,
                    'driver',
                    $notification['type'],
                    $notification['title'],
                    $notification['message'],
                    $order->id,
                    'order'
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Admin Notifications
        |--------------------------------------------------------------------------
        */

        app(NotificationService::class)->sendToAdmins(
            'order_status_changed',
            'Order Status Updated',
            'Order #' . $order->order_number .
                ' status changed from ' . $oldStatus .
                ' to ' . $newStatus . '.',
            $order->id,
            'order'
        );

        return response()->json([
            'status' => true,
            'message' => 'Status Updated',
            'data' => [
                'order_id' => $order->id,
                'old_status' => $oldStatus,
                'status' => $newStatus,
            ]
        ]);

    } catch (\Throwable $e) {

        \Log::error('Order status update failed', [
            'order_id' => $id,
            'error' => $e->getMessage(),
        ]);

        return response()->json([
            'status' => false,
            'message' => 'Failed to update order status.',
            'error' => $e->getMessage(),
        ], 500);
    }
}


private function updateOrderTracking(Order $order): void
{
    // Start tracking when order is picked up or out for delivery
    if (in_array($order->status, ['pickup', 'out_for_delivery'])) {

        if (!$order->delivery_agent_id) {
            return;
        }

        OrderDeliveryTracking::updateOrCreate(
            [
                'order_id' => $order->id,
            ],
            [
                'delivery_agent_id' => $order->delivery_agent_id,
                'is_active' => true,
                'started_at' => now(),
                'stopped_at' => null,
            ]
        );
    }

    // Stop tracking when delivered or cancelled
    if (in_array($order->status, ['delivered', 'cancelled'])) {

        OrderDeliveryTracking::where('order_id', $order->id)
            ->update([
                'is_active' => false,
                'stopped_at' => now(),
            ]);
    }
}
    public function updateAddress(Request $request, $id)
    {
        $order = Order::findOrFail($id);

        $request->validate([
            'address'   => 'required|string',
            'latitude'  => 'nullable',
            'longitude' => 'nullable'
        ]);

        $order->address()->update([
            'address'   => $request->address,
            'latitude'  => $request->latitude,
            'longitude' => $request->longitude
        ]);

        app(NotificationService::class)->send(
            $order->user_id,
            'customer',
            'order_address_updated',
            'Delivery Address Updated',
            'The delivery address for order #' .
                $order->order_number . ' has been updated.',
            $order->id,
            'order'
        );

        return response()->json([
            'status'  => true,
            'message' => 'Address Updated'
        ]);
    }

    public function updateItem(Request $request)
    {
        $id = $request->id;

        $item = OrderItem::with('order')->findOrFail($id);

        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
            'price'    => 'required|numeric|min:0'
        ]);

        $total = $validated['quantity'] * $validated['price'];

        $item->update([
            'quantity' => $validated['quantity'],
            'price'    => $validated['price'],
            'total'    => $total
        ]);

        $this->recalculateOrder($item->order_id);

        $order = $item->order->fresh();

        app(NotificationService::class)->send(
            $order->user_id,
            'customer',
            'order_updated',
            'Order Updated',
            'Your order #' . $order->order_number .
                ' has been updated.',
            $order->id,
            'order'
        );

        return response()->json([
            'status'  => true,
            'message' => 'Item updated successfully',
            'data'    => $item->fresh()
        ]);
    }
    public function addProduct(Request $request, $id)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity'   => 'required|numeric|min:1',
            'price'      => 'required|numeric|min:0'
        ]);

        $order = Order::findOrFail($id);

        $product = Product::findOrFail($request->product_id);

        $total = $request->quantity * $request->price;

        OrderItem::create([
            'order_id'            => $order->id,
            'product_id'          => $product->id,
            'weight_variant_id'   => null,
            'cutting_style_id'    => null,

            'product_name'        => $product->name,
            'weight_label'        => '',
            'cutting_style_name'  => '',

            'price'               => $request->price,
            'quantity'            => $request->quantity,
            'total'               => $total,
            'note'                => null
        ]);

        $this->recalculateOrder($order->id);

        return response()->json([
            'status'  => true,
            'message' => 'Product Added Successfully'
        ]);
    }
    public function removeItem($itemId)
    {
        $item = OrderItem::findOrFail($itemId);

        $orderId = $item->order_id;

        $item->delete();

        $this->recalculateOrder($orderId);

        return response()->json([
            'status' => true,
            'message' => 'Removed'
        ]);
    }
    private function recalculateOrder($orderId)
    {
        $order = Order::findOrFail($orderId);

        $subtotal = OrderItem::where('order_id', $orderId)->sum('total');

        $grandTotal =
            $subtotal +
            ($order->tax_amount ?? 0) +
            ($order->delivery_charge ?? 0) +
            ($order->packing_charge ?? 0) +
            ($order->extra_charge ?? 0) -
            ($order->discount_amount ?? 0);

        $order->subtotal = $subtotal;
        $order->total_amount = $grandTotal;
        $order->save();

        $payment = Payment::where('order_id', $orderId)->first();

        if ($payment) {

            $paid = $payment->transactions()
                ->where('status', 'paid')
                ->sum('amount');

            $balance = max(0, $grandTotal - $paid);

            $payment->update([
                'amount' => $grandTotal,
                'paid_amount' => $paid,
                'balance_amount' => $balance,
                'status' => $balance == 0 ? 'paid' : ($paid > 0 ? 'partial' : 'pending')
            ]);

            $order->update([
                'payment_status' => $payment->status
            ]);
        }
    }

    public function paymentDetails($id)
    {
        $order = Order::with([
            'payment',
            'payment.transactions'
        ])->findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $order
        ]);
    }

    public function timeline($id)
    {
        return response()->json([
            'status' => true,
            'data' => OrderStatusHistory::where(
                'order_id',
                $id
            )->latest()
                ->get()
        ]);
    }

    public function invoice($id)
    {
        $order = Order::with([
            'items.product',
            'user'
        ])->findOrFail($id);

        $pdf = PDF::loadView(
            'invoice',
            compact('order')
        );

        return $pdf->download(
            "invoice-{$order->order_number}.pdf"
        );
    }
    public function orderFormData()
    {
        $agents = DeliveryAgent::select(
            'id',
            'name',
            'phone',
            'vehicle_number',
            'is_available'
        )
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        $categories = Category::select(
            'id',
            'name'
        )
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        $products = Product::select(
            'id',
            'name',
            'price',
            'stock',
            'thumbnail'
        )
            ->where('is_available', 1)
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'delivery_agents' => $agents,
                'categories' => $categories,
                'products' => $products
            ]
        ]);
    }
    public function deliveryAgentsList()
    {
        $agents = DeliveryAgent::select(
            'id',
            'name',
            'phone',
            'vehicle_number',
            'is_available'
        )
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $agents
        ]);
    }
    public function categoriesList()
    {
        $categories = Category::select(
            'id',
            'name'
        )
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $categories
        ]);
    }
    public function productsList()
    {
        /*
    |--------------------------------------------------------------------------
    | PRODUCTS LIST
    |--------------------------------------------------------------------------
    |
    | Product stock is maintained in zone_inventory.
    | There is no stock / is_available column in products table.
    |
    */

        $products = Product::select(
            'id',
            'name',
            'price',
            'thumbnail'
        )
            ->withSum('inventories', 'stock')
            ->with([
                'weightVariants' => function ($query) {
                    $query->select(
                        'id',
                        'product_id',
                        'price',
                        'stock_status',
                        'manage_stock'
                    );
                }
            ])
            ->orderBy('name')
            ->get();


        /*
    |--------------------------------------------------------------------------
    | FORMAT PRODUCT DATA
    |--------------------------------------------------------------------------
    */

        $products->transform(function ($product) {

            /*
        |--------------------------------------------------------------------------
        | TOTAL STOCK
        |--------------------------------------------------------------------------
        */

            $product->stock = (int) ($product->inventories_sum_stock ?? 0);


            /*
        |--------------------------------------------------------------------------
        | AVAILABILITY
        |--------------------------------------------------------------------------
        |
        | Product is available when:
        | - It has stock in zone_inventory
        | OR
        | - It has a variant that does not manage stock
        |
        */

            $hasUnlimitedVariant = $product->weightVariants
                ->contains(function ($variant) {
                    return !$variant->manage_stock;
                });

            $product->is_available =
                $product->stock > 0 ||
                $hasUnlimitedVariant;


            /*
        |--------------------------------------------------------------------------
        | REMOVE INTERNAL SUM FIELD
        |--------------------------------------------------------------------------
        */

            unset($product->inventories_sum_stock);

            return $product;
        });


        /*
    |--------------------------------------------------------------------------
    | ONLY AVAILABLE PRODUCTS
    |--------------------------------------------------------------------------
    */

        $products = $products
            ->filter(function ($product) {
                return $product->is_available;
            })
            ->values();


        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([
            'success' => true,
            'data' => $products
        ]);
    }
    public function productsByCategory($id)
    {
        $products = Product::whereHas('categories', function ($q) use ($id) {
            $q->where('categories.id', $id);
        })
            ->where('is_available', 1)
            ->select(
                'id',
                'name',
                'price',
                'stock',
                'thumbnail'
            )
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $products
        ]);
    }

    private function orderQuery($request)
    {
        $query = Order::query();

        if ($request->status) {
            $query->where('status', $request->status);
        }

        if ($request->payment_status) {
            $query->where('payment_status', $request->payment_status);
        }

        if ($request->search) {
            $query->where('order_number', 'like', "%{$request->search}%");
        }

        if ($request->from_date && $request->to_date) {
            $query->whereBetween('created_at', [
                $request->from_date . ' 00:00:00',
                $request->to_date . ' 23:59:59'
            ]);
        }

        return $query;
    }

    public function exportExcel(Request $request)
    {
        $query = $this->orderQuery($request);

        return Excel::download(
            new OrdersExport($query),
            'mastya-mart-orders-' . now()->format('Y-m-d-His') . '.xlsx'
        );
    }
    public function exportPdf(Request $request)
    {
        $orders = $this->orderQuery($request)->get();

        $pdf = Pdf::loadView('exports.orders-pdf', compact('orders'));

        return $pdf->download('orders.pdf');
    }






    public function updatePayment(Request $request, Order $order)
    {
        $request->validate([
            'payment_method' => 'required|in:cash,upi,card,online',
            'amount' => 'required|numeric|min:1',
            'transaction_id' => 'nullable|string|max:255',
            'remarks' => 'nullable|string',
            'payment_status' => 'required|in:pending,paid,failed,refund_pending,refunded,partial'
        ]);

        DB::transaction(function () use ($request, $order) {

            $payment = Payment::firstOrCreate(
                ['order_id' => $order->id],
                [
                    'payment_method' => $request->payment_method,
                    'amount' => $order->total_amount,
                    'paid_amount' => 0,
                    'balance_amount' => $order->total_amount,
                    'status' => 'pending'
                ]
            );

            $payment->transactions()->create([
                'payment_method' => $request->payment_method,
                'gateway' => $request->payment_method == 'cash' ? 'cash' : 'manual',
                'transaction_id' => $request->transaction_id,
                'amount' => $request->amount,
                'status' => 'paid',
                'remarks' => $request->remarks,
                'received_by' => auth()->id(),
                'received_at' => now()
            ]);

            $paidAmount = $payment->transactions()
                ->where('status', 'paid')
                ->sum('amount');

            $balance = max(0, $order->total_amount - $paidAmount);

            $payment->update([
                'payment_method' => $request->payment_method,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balance,
                'status' => $request->payment_status,
                'paid_at' => $request->payment_status == 'paid' ? now() : null
            ]);

            $order->payment_status = $request->payment_status;

            $order->save();
        });

        return response()->json([
            'status' => true,
            'message' => 'Order payment updated successfully.'
        ]);
    }


    public function updateTimeSlot(Request $request, $orderId)
    {
        $request->validate([
            'time_slot_id' => [
                'required',
                'integer',
                'exists:delivery_slots,id',
            ],
        ]);

        $order = Order::find($orderId);

        if (!$order) {
            return response()->json([
                'status' => false,
                'message' => 'Order not found.',
            ], 404);
        }

        $timeSlot = DeliverySlot::where('id', $request->time_slot_id)
            ->where('is_active', true)
            ->first();

        if (!$timeSlot) {
            return response()->json([
                'status' => false,
                'message' => 'Selected time slot is not active.',
            ], 422);
        }

        $order->delivery_slot_id = $timeSlot->id;
        $order->save();

        // Optional: reload relationship
        $order->load('slot');

        return response()->json([
            'status' => true,
            'message' => 'Delivery time slot updated successfully.',
            'data' => [
                'order_id' => $order->id,
                'time_slot_id' => $timeSlot->id,
                'time_slot' => [
                    'id' => $timeSlot->id,
                    'name' => $timeSlot->title,
                    'start_time' => $timeSlot->start_time,
                    'end_time' => $timeSlot->end_time,
                    'max_orders' => $timeSlot->max_orders,
                    'is_active' => $timeSlot->is_active,
                ],
            ],
        ]);
    }
}
