<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Razorpay\Api\Api;
use Illuminate\Support\Str;
use App\Models\WebSetting;
use App\Models\Coupon;
use App\Models\Cart;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\CartItem;
use Illuminate\Support\Facades\DB;
use App\Models\ReviewImage;
use App\Models\Review;
use App\Models\DeliveryZoneSlotDay;
use App\Models\DeliveryZone;
use App\Models\DeliverySlotDay;
use App\Models\DeliverySlot;
use App\Models\Notification;
use App\Services\NotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\DeliveryAgentLocation;
use Illuminate\Validation\ValidationException;
use App\Services\DeliveryZoneService;
use App\Models\ZoneInventory;
use App\Models\ProductVariant;
use App\Models\DeliveryZoneDistanceRule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\InventoryLog;
use App\Services\CartOfferService;
use App\Models\CartProductOffer;
use App\Models\CouponOfferProduct;
use App\Models\OrderProductOffer;
use App\Models\OrderProductOfferItem;
use App\Services\CartBillService;

class OrderController extends Controller
{
    protected $deliveryZoneService;

    public function __construct(DeliveryZoneService $deliveryZoneService)
    {
        $this->deliveryZoneService = $deliveryZoneService;
    }

    public function createOrder(Request $request)
    {
        /*
    |--------------------------------------------------------------------------
    | Validate Request
    |--------------------------------------------------------------------------
    */

        $request->validate([
            'customer_address_id' => 'required|integer|exists:customer_addresses,id',
            'payment_method'      => 'required|in:online,cod',
            'delivery_slot'       => 'required|integer|exists:delivery_slots,id',
            'delivery_date'       => 'required|date_format:Y-m-d|after_or_equal:today',
            'delivery_day'        => 'required|string|max:20',
            'order_through'       => 'nullable|in:mobile,website',
        ]);

        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        try {
            /*
        |--------------------------------------------------------------------------
        | Validate Delivery Date and Actual Weekday
        |--------------------------------------------------------------------------
        */

            $deliveryDate = Carbon::createFromFormat(
                '!Y-m-d',
                $request->delivery_date
            );

            // Actual weekday, e.g. Tuesday.
            $expectedDeliveryDay = $deliveryDate->format('l');

            // Compare without case sensitivity or surrounding whitespace.
            if (
                strcasecmp(
                    trim($request->delivery_day),
                    $expectedDeliveryDay
                ) !== 0
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Delivery day does not match the selected date.',
                    'delivery_date' => $deliveryDate->format('Y-m-d'),
                    'delivery_day' => $expectedDeliveryDay,
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Website Settings
        |--------------------------------------------------------------------------
        */

            $settings = WebSetting::first();

            if (!$settings) {
                return response()->json([
                    'status' => false,
                    'message' => 'Website settings not configured.',
                ], 500);
            }

            /*
        |--------------------------------------------------------------------------
        | Get Cart
        |--------------------------------------------------------------------------
        */

            $cart = Cart::with([
                'coupon',
                'items.product',
                'items.weightVariant',
                'items.cuttingStyle',
            ])
                ->where('user_id', $user->id)
                ->first();

            if (!$cart || $cart->items->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cart is empty.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Delivery Address
        |--------------------------------------------------------------------------
        */

            $address = CustomerAddress::where(
                'id',
                $request->customer_address_id
            )
                ->where('user_id', $user->id)
                ->first();

            if (!$address) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid delivery address.',
                ], 422);
            }

            if (
                !is_numeric($address->latitude) ||
                !is_numeric($address->longitude)
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unable to determine delivery location. Please update your address.',
                ], 422);
            }

            $latitude = (float) $address->latitude;
            $longitude = (float) $address->longitude;

            if (
                $latitude < -90 || $latitude > 90 ||
                $longitude < -180 || $longitude > 180
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid delivery coordinates.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Calculate Subtotal
        |--------------------------------------------------------------------------
        */

            $subtotal = round(
                (float) $cart->items->sum(function ($item) {
                    return (float) $item->price * (int) $item->quantity;
                }),
                2
            );

            /*
        |--------------------------------------------------------------------------
        | Check Delivery Availability
        |--------------------------------------------------------------------------
        */

            $deliveryResult = $this->deliveryZoneService->checkLocation(
                $latitude,
                $longitude,
                $subtotal
            );

            if (
                empty($deliveryResult['success']) ||
                empty($deliveryResult['delivery_available'])
            ) {
                return response()->json([
                    'status' => false,
                    'message' => $deliveryResult['message']
                        ?? 'Delivery is not available for your location.',
                    'delivery_available' => false,
                ], 422);
            }

            $zone = $deliveryResult['zone'] ?? null;

            if (!$zone) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unable to determine the delivery zone.',
                ], 422);
            }

            $distance = (float) ($deliveryResult['distance'] ?? 0);

            $distanceRule = $deliveryResult['distance_rule'] ?? null;

            if (!$distanceRule) {
                return response()->json([
                    'status' => false,
                    'message' => 'Delivery is not available for this distance.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Minimum Order
        |--------------------------------------------------------------------------
        */

            $requiredMinimumOrder = (float) (
                $deliveryResult['minimum_order_amount']
                ?? $settings->minimum_order_amount
                ?? 0
            );

            $minimumOrderMet = (bool) (
                $deliveryResult['minimum_order_met']
                ?? ($subtotal >= $requiredMinimumOrder)
            );

            if (!$minimumOrderMet) {
                return response()->json([
                    'status' => false,
                    'message' => 'Minimum order amount for this delivery distance is ₹'
                        . number_format($requiredMinimumOrder, 2),
                    'subtotal' => $subtotal,
                    'minimum_order_amount' => $requiredMinimumOrder,
                    'distance' => $distance,
                    'distance_rule' => $distanceRule,
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Selected Delivery Slot
        |--------------------------------------------------------------------------
        */

            $slot = DeliverySlot::where('id', $request->delivery_slot)
                ->where('is_active', 1)
                ->first();

            if (
                !$slot ||
                !$slot->delivery_start_time ||
                !$slot->delivery_end_time
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Selected delivery slot is unavailable.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Delivery Window
        |--------------------------------------------------------------------------
        */

            $deliveryStart = Carbon::parse(
                $slot->delivery_start_time
            );

            $deliveryEnd = Carbon::parse(
                $slot->delivery_end_time
            );

            $deliveryStartDateTime = $deliveryDate->copy()->setTime(
                $deliveryStart->hour,
                $deliveryStart->minute,
                $deliveryStart->second
            );

            $deliveryEndDateTime = $deliveryDate->copy()->setTime(
                $deliveryEnd->hour,
                $deliveryEnd->minute,
                $deliveryEnd->second
            );

            // Support delivery windows that cross midnight.
            if ($deliveryEndDateTime->lte($deliveryStartDateTime)) {
                $deliveryEndDateTime->addDay();
            }

            if ($deliveryEndDateTime->lte(now())) {
                return response()->json([
                    'status' => false,
                    'message' => 'The selected delivery window has already ended.',
                    'delivery_date' => $deliveryDate->format('Y-m-d'),
                    'delivery_day' => $expectedDeliveryDay,
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Zone-Specific Holiday and Capacity
        |--------------------------------------------------------------------------
        |
        | Prefer delivery_zone_slot_days because holidays and max_orders
        | depend on the customer's selected delivery zone.
        |--------------------------------------------------------------------------
        */

            $deliveryDayName = $deliveryDate->format('l');

            $zoneSlotDay = DeliveryZoneSlotDay::where(
                'delivery_zone_id',
                $zone->id
            )
                ->where('delivery_slot_id', $slot->id)
                ->where('day', $deliveryDayName)
                ->first();

            if ($zoneSlotDay) {
                $isHoliday = (bool) $zoneSlotDay->is_holiday;
                $maxOrders = (int) $zoneSlotDay->max_orders;
            } else {
                // Fallback to the global slot-day configuration.
                $slotDay = DeliverySlotDay::where(
                    'delivery_slot_id',
                    $slot->id
                )
                    ->where('day', $deliveryDayName)
                    ->first();

                $isHoliday = $slotDay
                    ? (bool) $slotDay->is_holiday
                    : false;

                $maxOrders = (int) ($slot->max_orders ?? 0);
            }

            if ($isHoliday) {
                return response()->json([
                    'status' => false,
                    'message' => 'The selected delivery slot is a holiday for your delivery location.',
                    'delivery_date' => $deliveryDate->format('Y-m-d'),
                    'delivery_day' => $expectedDeliveryDay,
                    'delivery_zone_id' => $zone->id,
                    'delivery_slot' => $slot->id,
                ], 422);
            }

            if ($maxOrders <= 0) {
                return response()->json([
                    'status' => false,
                    'message' => 'The selected delivery slot is unavailable for your location.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Coupon Calculation
        |--------------------------------------------------------------------------
        */

            $discount = 0;

            if ($cart->coupon) {
                $coupon = $cart->coupon;

                if (
                    $coupon->expires_at &&
                    now()->greaterThan($coupon->expires_at)
                ) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Applied coupon has expired.',
                    ], 422);
                }

                if ($coupon->discount_type === 'percentage') {
                    $discount = (
                        $subtotal * (float) $coupon->discount_value
                    ) / 100;
                } elseif ($coupon->discount_type === 'fixed') {
                    $discount = (float) $coupon->discount_value;
                }

                $discount = min(max($discount, 0), $subtotal);
            }

            $discount = round($discount, 2);
            $productOfferSavings = 0;

            $appliedProductOffers = DB::table('cart_product_offers')
                ->join('coupons', 'coupons.id', '=', 'cart_product_offers.offer_id')
                ->where('cart_product_offers.cart_id', $cart->id)
                ->where('coupons.offer_type', 'product')
                ->where('coupons.is_active', 1)
                ->whereIn('coupons.platform', [
                    'both',
                    $request->input('order_through') === 'website'
                        ? 'website'
                        : 'app'
                ])
                ->where(function ($query) {
                    $query->whereNull('coupons.starts_at')
                        ->orWhere('coupons.starts_at', '<=', now());
                })
                ->where(function ($query) {
                    $query->whereNull('coupons.expires_at')
                        ->orWhere('coupons.expires_at', '>=', now());
                })
                ->select(
                    'cart_product_offers.offer_id',
                    'cart_product_offers.cart_item_id',
                    'coupons.offer_selection_mode'
                )
                ->get();

            $offerCalculations = [];

            foreach ($appliedProductOffers as $appliedOffer) {

                $cartItem = $cart->items->firstWhere(
                    'id',
                    $appliedOffer->cart_item_id
                );

                if (!$cartItem) {
                    continue;
                }

                $offerConfig = CouponOfferProduct::where(
                    'coupon_id',
                    $appliedOffer->offer_id
                )
                    ->where('product_id', $cartItem->product_id)
                    ->where(function ($query) use ($cartItem) {
                        $query->whereNull('product_variant_id')
                            ->orWhere(
                                'product_variant_id',
                                $cartItem->weight_variant_id
                            );
                    })
                    ->first();

                if (!$offerConfig) {
                    continue;
                }

                $eligibleQuantity = min(
                    (int) $cartItem->quantity,
                    (float) ($offerConfig->offer_quantity ?? 1)
                );

                $originalAmount = round(
                    $eligibleQuantity * (float) $cartItem->price,
                    2
                );

                $offerAmount = $offerConfig->is_free_product
                    ? 0
                    : min(
                        (float) ($offerConfig->offer_price ?? 0),
                        $originalAmount
                    );

                $saving = round(
                    max(0, $originalAmount - $offerAmount),
                    2
                );

                $productOfferSavings += $saving;

                $offerCalculations[] = [
                    'offer_id' => $appliedOffer->offer_id,
                    'cart_item_id' => $cartItem->id,
                    'config' => $offerConfig,
                    'cart_item' => $cartItem,
                    'eligible_quantity' => $eligibleQuantity,
                    'original_amount' => $originalAmount,
                    'offer_amount' => $offerAmount,
                    'discount_amount' => $saving,
                ];
            }

            $productOfferSavings = round($productOfferSavings, 2);
            /*
        |--------------------------------------------------------------------------
        | Delivery Charge
        |--------------------------------------------------------------------------
        */


            /*
|--------------------------------------------------------------------------
| Delivery Charge - Use Matched Distance Rule
|--------------------------------------------------------------------------
*/

            $deliveryCharge = max(
                (float) ($deliveryResult['delivery_charge'] ?? 0),
                0
            );

            $ruleCharge = max(
                (float) ($distanceRule['delivery_charge'] ?? 0),
                0
            );

            $freeDeliveryAbove = $distanceRule['free_delivery_above'] ?? null;

            if (
                $freeDeliveryAbove !== null &&
                $subtotal >= (float) $freeDeliveryAbove
            ) {
                $deliveryCharge = 0;
            } else {
                $deliveryCharge = $ruleCharge;
            }

            $deliveryCharge = round($deliveryCharge, 2);

            /*
        |--------------------------------------------------------------------------
        | Tax Calculation
        |--------------------------------------------------------------------------
        */

            $taxPercentage = (float) ($settings->tax_percentage ?? 0);
            $taxableAmount = max(
                $subtotal - $discount - $productOfferSavings,
                0
            );

            $taxAmount = round(
                ($taxableAmount * $taxPercentage) / 100,
                2
            );

            $totalAmount = round(
                max(
                    0,
                    $subtotal
                        - $discount
                        - $productOfferSavings
                        + $deliveryCharge
                        + $taxAmount
                ),
                2
            );

            // Total discount includes both normal coupon and product offers.
            $totalDiscount = round(
                $discount + $productOfferSavings,
                2
            );

            /*
        |--------------------------------------------------------------------------
        | Begin Transaction
        |--------------------------------------------------------------------------
        */

            DB::beginTransaction();
            /*
|--------------------------------------------------------------------------
| Recheck and Lock Stock Before Creating Order
|--------------------------------------------------------------------------
*/

            $stockError = $this->validateCartStock(
                $cart,
                $zone->id,
                true // Lock inventory rows during the transaction
            );

            if ($stockError) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'code' => $stockError['code'],
                    'message' => $stockError['message'],
                    'stock_error' => $stockError,
                ], 422);
            }
            /*
        |--------------------------------------------------------------------------
        | Lock Zone Slot-Day Configuration and Check Capacity
        |--------------------------------------------------------------------------
        */

            $lockedZoneSlotDay = DeliveryZoneSlotDay::where(
                'delivery_zone_id',
                $zone->id
            )
                ->where('delivery_slot_id', $slot->id)
                ->where('day', $deliveryDayName)
                ->lockForUpdate()
                ->first();

            // Refresh the capacity and holiday values while inside the transaction.
            if ($lockedZoneSlotDay) {
                $isHoliday = (bool) $lockedZoneSlotDay->is_holiday;
                $maxOrders = (int) $lockedZoneSlotDay->max_orders;
            }

            if ($isHoliday || $maxOrders <= 0) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => $isHoliday
                        ? 'The selected delivery slot is a holiday for your delivery location.'
                        : 'The selected delivery slot is unavailable for your location.',
                    'delivery_date' => $deliveryDate->format('Y-m-d'),
                    'delivery_day' => $expectedDeliveryDay,
                ], 422);
            }

            $bookedOrders = Order::where(
                'delivery_zone_id',
                $zone->id
            )
                ->where('delivery_slot_id', $slot->id)
                ->whereDate(
                    'delivery_date',
                    $deliveryDate->format('Y-m-d')
                )
                ->whereNotIn('status', ['cancelled'])
                ->count();

            if ($bookedOrders >= $maxOrders) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'The selected delivery slot is full. Please select another slot.',
                    'delivery_date' => $deliveryDate->format('Y-m-d'),
                    'delivery_day' => $expectedDeliveryDay,
                    'max_orders' => $maxOrders,
                    'booked_orders' => $bookedOrders,
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Create Order
        |--------------------------------------------------------------------------
        */

            $order = Order::create([
                'order_number' => 'ORD'
                    . now()->format('YmdHis')
                    . random_int(1000, 9999),

                'user_id' => $user->id,
                'delivery_zone_id' => $zone->id,
                'customer_address_id' => $address->id,
                'coupon_id' => $cart->coupon_id,

                'delivery_slot_id' => $slot->id,
                'delivery_date' => $deliveryDate->format('Y-m-d'),

                // Save the actual weekday, e.g. Tuesday.
                'delivery_day' => $expectedDeliveryDay,

                'delivery_agent_id' => null,

                'status' => 'pending',
                'payment_method' => $request->payment_method,
                'payment_status' => 'pending',

                'subtotal' => $subtotal,
                'discount_amount' => $totalDiscount,
                'delivery_distance_km' => $distance,
                'delivery_charge' => $deliveryCharge,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,

                'confirmed_at' => null,
                'out_for_delivery_at' => null,
                'delivered_at' => null,
                'cancelled_at' => null,
                'cancelled_reason' => null,

                'order_through' => $request->input(
                    'order_through',
                    'mobile'
                ),
            ]);

            /*
        |--------------------------------------------------------------------------
        | Order Status History
        |--------------------------------------------------------------------------
        */

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => 'pending',
                'remarks' => 'Order created',
                'updated_by_admin_id' => null,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Create Order Items
        |--------------------------------------------------------------------------
        */
            $orderItemMap = [];
            foreach ($cart->items as $item) {
                if (!$item->product) {
                    throw new \RuntimeException(
                        'A product in your cart is no longer available.'
                    );
                }
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $item->product_id,
                    'weight_variant_id' => $item->weight_variant_id,
                    'cutting_style_id' => $item->cutting_style_id,
                    'product_name' => $item->product->name,
                    'weight_label' => optional($item->weightVariant)->weight,
                    'cutting_style_name' => optional($item->cuttingStyle)->name,
                    'size' => $item->size,
                    'price' => $item->price,
                    'quantity' => $item->quantity,
                    'total' => round(
                        (float) $item->price * (int) $item->quantity,
                        2
                    ),
                    'note' => $item->note,
                ]);

                $orderItemMap[$item->id] = $orderItem->id;
                // OrderItem::create([
                //     'order_id' => $order->id,
                //     'product_id' => $item->product_id,
                //     'weight_variant_id' => $item->weight_variant_id,
                //     'cutting_style_id' => $item->cutting_style_id,

                //     'product_name' => $item->product->name,

                //     'weight_label' => optional(
                //         $item->weightVariant
                //     )->weight,

                //     'cutting_style_name' => optional(
                //         $item->cuttingStyle
                //     )->name,

                //     'size' => $item->size,
                //     'price' => $item->price,
                //     'quantity' => $item->quantity,

                //     'total' => round(
                //         (float) $item->price * (int) $item->quantity,
                //         2
                //     ),

                //     'note' => $item->note,
                // ]);
            }
            $offerGroups = collect($offerCalculations)->groupBy('offer_id');

            foreach ($offerGroups as $offerId => $offerItems) {

                $coupon = Coupon::find($offerId);

                if (!$coupon) {
                    throw new \RuntimeException(
                        "Product offer {$offerId} not found."
                    );
                }

                $orderOffer = OrderProductOffer::create([
                    'order_id' => $order->id,
                    'coupon_id' => $coupon->id,
                    'offer_name' => $coupon->code,
                    'offer_type' => 'product',
                    'offer_selection_mode' => $coupon->offer_selection_mode,
                ]);

                foreach ($offerItems as $offerItem) {

                    $cartItem = $offerItem['cart_item'];
                    $config = $offerItem['config'];

                    OrderProductOfferItem::create([
                        'order_product_offer_id' => $orderOffer->id,
                        'order_item_id' => $orderItemMap[$cartItem->id] ?? null,
                        'product_id' => $cartItem->product_id,
                        'product_variant_id' => $cartItem->weight_variant_id,
                        'cart_item_id' => $cartItem->id,
                        'product_name' => $cartItem->product->name ?? null,
                        'weight_label' => optional($cartItem->weightVariant)->weight,
                        'original_price' => $offerItem['original_amount'],
                        'offer_quantity' => $offerItem['eligible_quantity'],
                        'offer_unit' => $config->offer_unit,
                        'offer_price' => $offerItem['offer_amount'],
                        'is_free_product' => $config->is_free_product,
                        'discount_amount' => $offerItem['discount_amount'],
                    ]);
                }
            }
            Log::info('Order product offer calculation', [
                'cart_id' => $cart->id,
                'applied_offers' => $appliedProductOffers->toArray(),
                'offer_calculations' => $offerCalculations,
                'product_offer_savings' => $productOfferSavings,
            ]);
            /*
        |--------------------------------------------------------------------------
        | Create Payment
        |--------------------------------------------------------------------------
        */

            $razorpayOrder = null;

            if ($request->payment_method === 'online') {
                if (
                    empty($settings->razorpay_key) ||
                    empty($settings->razorpay_secret)
                ) {
                    throw new \RuntimeException(
                        'Online payment is not configured.'
                    );
                }

                $razorpayApi = new \Razorpay\Api\Api(
                    $settings->razorpay_key,
                    $settings->razorpay_secret
                );

                $razorpayOrder = $razorpayApi->order->create([
                    'receipt' => $order->order_number,
                    'amount' => (int) round($totalAmount * 100),
                    'currency' => 'INR',
                ]);

                Payment::create([
                    'order_id' => $order->id,
                    'transaction_id' => $razorpayOrder['id'] ?? null,
                    'gateway' => 'razorpay',
                    'payment_method' => 'online',
                    'status' => 'pending',
                    'amount' => $totalAmount,
                    'paid_amount' => 0,
                    'balance_amount' => $totalAmount,
                    'gateway_response' => json_decode(
                        json_encode($razorpayOrder),
                        true
                    ),
                ]);
            } else {
                Payment::create([
                    'order_id' => $order->id,
                    'transaction_id' => null,
                    'gateway' => 'cod',
                    'payment_method' => 'cod',
                    'status' => 'pending',
                    'amount' => $totalAmount,
                    'paid_amount' => 0,
                    'balance_amount' => $totalAmount,
                    'gateway_response' => null,
                ]);

                /*
            |--------------------------------------------------------------------------
            | COD Stock Reduction
            |--------------------------------------------------------------------------
            */

                $this->reduceOrderStock($order);

                /*
            |--------------------------------------------------------------------------
            | Clear Cart for COD
            |--------------------------------------------------------------------------
            */
                DB::table('cart_product_offers')
                    ->where('cart_id', $cart->id)
                    ->delete();

                CartItem::where('cart_id', $cart->id)->delete();

                $cart->update([
                    'coupon_id' => null,
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Commit Transaction
        |--------------------------------------------------------------------------
        */

            DB::commit();

            /*
        |--------------------------------------------------------------------------
        | Notifications - COD
        |--------------------------------------------------------------------------
        */

            if ($request->payment_method === 'cod') {
                try {
                    app(NotificationService::class)->sendToAdmins(
                        'order_created',
                        'New Order Received',
                        'Order #' . $order->order_number
                            . ' placed by ' . $user->name,
                        $order->id,
                        'order',
                        [
                            'order_id' => (string) $order->id,
                            'order_number' => $order->order_number,
                            'user_id' => (string) $user->id,
                            'customer_name' => $user->name,
                            'customer_email' => $user->email ?? '',
                            'customer_address_id' => (string) $address->id,
                            'delivery_zone_id' => (string) $zone->id,
                            'delivery_distance_km' => (string) $distance,
                            'delivery_slot_id' => (string) $slot->id,
                            'delivery_date' => $deliveryDate->format('Y-m-d'),
                            'delivery_day' => $expectedDeliveryDay,
                            'payment_method' => 'cod',
                            'payment_status' => $order->payment_status,
                            'order_status' => $order->status,
                            'subtotal' => (string) $order->subtotal,
                            'discount_amount' => (string) $order->discount_amount,
                            'delivery_charge' => (string) $order->delivery_charge,
                            'tax_amount' => (string) $order->tax_amount,
                            'total_amount' => (string) $order->total_amount,
                            'currency' => 'INR',
                        ],
                        $zone->id,
                        false
                    );

                    app(NotificationService::class)->send(
                        $user->id,
                        'customer',
                        'order_confirmed',
                        'Order Placed Successfully',
                        'Your order #'
                            . $order->order_number
                            . ' has been placed successfully.',
                        $order->id,
                        'order'
                    );
                } catch (\Throwable $notificationError) {
                    Log::error(
                        'Order created, but notification failed.',
                        [
                            'order_id' => $order->id,
                            'error' => $notificationError->getMessage(),
                        ]
                    );
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

            $response = [
                'status' => true,
                'message' => 'Order created successfully',

                'order_id' => $order->id,
                'order_number' => $order->order_number,

                'payment_method' => $request->payment_method,

                'delivery_slot' => [
                    'id' => $slot->id,
                    'title' => $slot->title,
                    'delivery_date' => $deliveryDate->format('Y-m-d'),
                    'delivery_day' => $expectedDeliveryDay,
                    'start_time' => $deliveryStartDateTime->format('g:i A'),
                    'end_time' => $deliveryEndDateTime->format('g:i A'),
                ],

                'amount' => $totalAmount,
                'currency' => 'INR',

                'delivery_zone_id' => $zone->id,
                'delivery_distance_km' => $distance,

                'breakdown' => [
                    'subtotal' => $subtotal,
                    'coupon_discount' => $discount,
                    'product_offer_savings' => $productOfferSavings,
                    'delivery_charge' => $deliveryCharge,
                    'tax' => $taxAmount,
                    'total' => $totalAmount,
                ],
            ];

            if ($request->payment_method === 'online') {
                $response['razorpay_order_id'] = $razorpayOrder['id'];
                $response['razorpay_key'] = $settings->razorpay_key;
            }

            return response()->json($response);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error('Create order failed.', [
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to create order. Please try again.' . $e->getMessage(),
            ], 500);
        }
    }
    public function createOrderold(Request $request)
    {
        /*
    |--------------------------------------------------------------------------
    | Validate Request
    |--------------------------------------------------------------------------
    */

        $request->validate([
            'customer_address_id' => 'required|exists:customer_addresses,id',
            'payment_method'      => 'required|in:online,cod',
        ]);

        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        try {

            /*
        |--------------------------------------------------------------------------
        | Website Settings
        |--------------------------------------------------------------------------
        */

            $settings = WebSetting::first();

            if (!$settings) {
                return response()->json([
                    'status' => false,
                    'message' => 'Website settings not configured.',
                ], 500);
            }

            /*
        |--------------------------------------------------------------------------
        | Get Cart
        |--------------------------------------------------------------------------
        */

            $cart = Cart::with([
                'coupon',
                'items.product',
                'items.weightVariant',
                'items.cuttingStyle',
            ])
                ->where('user_id', $user->id)
                ->first();

            if (!$cart || $cart->items->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cart is empty.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Delivery Address
        |--------------------------------------------------------------------------
        */

            $address = CustomerAddress::where('id', $request->customer_address_id)
                ->where('user_id', $user->id)
                ->first();

            if (!$address) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid delivery address.',
                ], 422);
            }

            if (
                $address->latitude === null ||
                $address->longitude === null ||
                $address->latitude === '' ||
                $address->longitude === '' ||
                !is_numeric($address->latitude) ||
                !is_numeric($address->longitude)
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unable to determine delivery location. Please update your address.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Calculate Subtotal
        |--------------------------------------------------------------------------
        */

            $subtotal = (float) $cart->items->sum(function ($item) {
                return (float) $item->price * (int) $item->quantity;
            });

            /*
        |--------------------------------------------------------------------------
        | Check Delivery Availability Using DeliveryZoneService
        |--------------------------------------------------------------------------
        |
        | The service handles:
        | - Active and non-paused delivery zones
        | - Driving distance where Google Maps is configured
        | - Distance-based delivery rules
        | - Distance-based minimum order amounts
        | - Delivery charges
        | - Free delivery thresholds
        |
        | Do not separately query max_distance_km or calculate
        | delivery charges from delivery_zones.
        |
        */

            $deliveryResult = $this->deliveryZoneService->checkLocation(
                (float) $address->latitude,
                (float) $address->longitude,
                $subtotal
            );

            if (empty($deliveryResult['delivery_available'])) {
                return response()->json([
                    'status' => false,
                    'message' => $deliveryResult['message']
                        ?? 'Delivery is not available for your location.',
                    'delivery_available' => false,
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Delivery Zone and Distance
        |--------------------------------------------------------------------------
        */

            $zone = $deliveryResult['zone'] ?? null;

            if (!$zone) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unable to determine the delivery zone.',
                ], 422);
            }

            $distance = (float) ($deliveryResult['distance'] ?? 0);

            $distanceRule = $deliveryResult['distance_rule'] ?? null;

            if (!$distanceRule) {
                return response()->json([
                    'status' => false,
                    'message' => 'Delivery is not available for this distance.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Minimum Order Validation
        |--------------------------------------------------------------------------
        */

            $requiredMinimumOrder = (float) (
                $deliveryResult['minimum_order_amount']
                ?? $settings->minimum_order_amount
                ?? 0
            );

            $minimumOrderMet = (bool) (
                $deliveryResult['minimum_order_met']
                ?? ($subtotal >= $requiredMinimumOrder)
            );

            if (!$minimumOrderMet) {
                return response()->json([
                    'status' => false,
                    'message' => 'Minimum order amount for this delivery distance is ₹'
                        . number_format($requiredMinimumOrder, 2),
                    'subtotal' => round($subtotal, 2),
                    'minimum_order_amount' => $requiredMinimumOrder,
                    'distance' => $distance,
                    'distance_rule' => $distanceRule,
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Coupon Calculation
        |--------------------------------------------------------------------------
        */

            $discount = 0;

            if ($cart->coupon) {
                $coupon = $cart->coupon;

                if (
                    $coupon->expires_at &&
                    now()->greaterThan($coupon->expires_at)
                ) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Applied coupon has expired.',
                    ], 422);
                }

                if ($coupon->discount_type === 'percentage') {
                    $discount = (
                        $subtotal * (float) $coupon->discount_value
                    ) / 100;
                } elseif ($coupon->discount_type === 'fixed') {
                    $discount = (float) $coupon->discount_value;
                }

                // A discount must not exceed the subtotal.
                $discount = min(max($discount, 0), $subtotal);
            }

            /*
        |--------------------------------------------------------------------------
        | Delivery Charge
        |--------------------------------------------------------------------------
        */

            $deliveryCharge = (float) (
                $deliveryResult['delivery_charge'] ?? 0
            );

            $deliveryCharge = round(max($deliveryCharge, 0), 2);

            /*
        |--------------------------------------------------------------------------
        | Tax Calculation
        |--------------------------------------------------------------------------
        */

            $taxPercentage = (float) ($settings->tax_percentage ?? 0);

            $taxableAmount = max($subtotal - $discount, 0);

            $taxAmount = round(
                ($taxableAmount * $taxPercentage) / 100,
                2
            );

            /*
        |--------------------------------------------------------------------------
        | Final Amount
        |--------------------------------------------------------------------------
        */

            $totalAmount = round(
                $subtotal - $discount + $deliveryCharge + $taxAmount,
                2
            );

            if ($totalAmount < 0) {
                $totalAmount = 0;
            }

            /*
        |--------------------------------------------------------------------------
        | Begin Transaction
        |--------------------------------------------------------------------------
        */

            DB::beginTransaction();

            /*
        |--------------------------------------------------------------------------
        | Create Order
        |--------------------------------------------------------------------------
        */

            $order = Order::create([
                'order_number' => 'ORD'
                    . now()->format('YmdHis')
                    . random_int(1000, 9999),

                'user_id' => $user->id,

                'delivery_zone_id' => $zone->id,

                'customer_address_id' => $address->id,

                'coupon_id' => $cart->coupon_id,

                'delivery_slot_id' => $request->filled('delivery_slot')
                    ? $request->delivery_slot
                    : null,

                'delivery_date' => $request->filled('delivery_date')
                    ? $request->delivery_date
                    : null,

                'delivery_day' => $request->filled('delivery_day')
                    ? $request->delivery_day
                    : null,

                'status' => 'pending',

                'payment_method' => $request->payment_method,

                'payment_status' => 'pending',

                'subtotal' => round($subtotal, 2),

                'discount_amount' => round($discount, 2),

                'delivery_distance_km' => $distance,

                'delivery_charge' => $deliveryCharge,

                'tax_amount' => $taxAmount,

                'total_amount' => $totalAmount,

                'order_through' => $request->input('order_through', 'mobile'),
            ]);

            /*
        |--------------------------------------------------------------------------
        | Order Status History
        |--------------------------------------------------------------------------
        */

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => 'pending',
                'remarks' => 'Order created',
                'updated_by_admin_id' => null,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Create Order Items
        |--------------------------------------------------------------------------
        */

            foreach ($cart->items as $item) {
                if (!$item->product) {
                    throw new \RuntimeException(
                        'A product in your cart is no longer available.'
                    );
                }

                OrderItem::create([
                    'order_id' => $order->id,

                    'product_id' => $item->product_id,

                    'weight_variant_id' => $item->weight_variant_id,

                    'cutting_style_id' => $item->cutting_style_id,

                    'product_name' => $item->product->name,

                    'weight_label' => optional($item->weightVariant)->weight,

                    'cutting_style_name' => optional($item->cuttingStyle)->name,

                    'size' => $item->size,

                    'price' => $item->price,

                    'quantity' => $item->quantity,

                    'total' => round(
                        (float) $item->price * (int) $item->quantity,
                        2
                    ),

                    'note' => $item->note,
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Create Payment
        |--------------------------------------------------------------------------
        */

            $razorpayOrder = null;

            if ($request->payment_method === 'online') {

                if (
                    empty($settings->razorpay_key) ||
                    empty($settings->razorpay_secret)
                ) {
                    throw new \RuntimeException(
                        'Online payment is not configured.'
                    );
                }

                $api = new \Razorpay\Api\Api(
                    $settings->razorpay_key,
                    $settings->razorpay_secret
                );

                $razorpayOrder = $api->order->create([
                    'receipt' => $order->order_number,
                    'amount' => (int) round($totalAmount * 100),
                    'currency' => 'INR',
                ]);

                Payment::create([
                    'order_id' => $order->id,

                    'transaction_id' => $razorpayOrder['id'] ?? null,

                    'gateway' => 'razorpay',

                    'payment_method' => 'online',

                    'status' => 'pending',

                    'amount' => $totalAmount,

                    'paid_amount' => 0,

                    'balance_amount' => $totalAmount,

                    'gateway_response' => json_decode(
                        json_encode($razorpayOrder),
                        true
                    ),
                ]);
            } else {

                Payment::create([
                    'order_id' => $order->id,

                    'transaction_id' => null,

                    'gateway' => 'cod',

                    'payment_method' => 'cod',

                    'status' => 'pending',

                    'amount' => $totalAmount,

                    'paid_amount' => 0,

                    'balance_amount' => $totalAmount,

                    'gateway_response' => null,
                ]);

                /*
            |--------------------------------------------------------------------------
            | COD: Reduce Stock
            |--------------------------------------------------------------------------
            |
            | Keep stock reduction inside the transaction so failures
            | can roll back the order and related database changes.
            |
            */

                $this->reduceOrderStock($order);

                /*
            |--------------------------------------------------------------------------
            | COD: Clear Cart
            |--------------------------------------------------------------------------
            */

                CartItem::where('cart_id', $cart->id)->delete();

                $cart->update([
                    'coupon_id' => null,
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Commit Transaction
        |--------------------------------------------------------------------------
        */

            DB::commit();

            /*
        |--------------------------------------------------------------------------
        | Notifications
        |--------------------------------------------------------------------------
        |
        | Send notifications after the transaction commits, so a notification
        | failure cannot roll back a successfully created order.
        |
        */

            if ($request->payment_method === 'cod') {
                try {
                    app(NotificationService::class)->sendToAdmins(
                        'order_created',
                        'New Order Received',
                        'Order #' . $order->order_number
                            . ' placed by ' . $user->name,
                        $order->id,
                        'order',
                        [
                            'order_id' => (string) $order->id,
                            'order_number' => $order->order_number,
                            'user_id' => (string) $user->id,
                            'customer_name' => $user->name,
                            'customer_email' => $user->email ?? '',
                            'customer_address_id' => (string) $address->id,
                            'delivery_zone_id' => (string) $zone->id,
                            'delivery_distance_km' => (string) $distance,
                            'delivery_slot_id' => $order->delivery_slot_id
                                ? (string) $order->delivery_slot_id
                                : '',
                            'delivery_date' => $order->delivery_date ?? '',
                            'delivery_day' => $order->delivery_day ?? '',
                            'payment_method' => 'cod',
                            'payment_status' => $order->payment_status,
                            'order_status' => $order->status,
                            'subtotal' => (string) $order->subtotal,
                            'discount_amount' => (string) $order->discount_amount,
                            'delivery_charge' => (string) $order->delivery_charge,
                            'tax_amount' => (string) $order->tax_amount,
                            'total_amount' => (string) $order->total_amount,
                            'currency' => 'INR',
                        ],
                        $zone->id,
                        false
                    );

                    app(NotificationService::class)->send(
                        $user->id,
                        'customer',
                        'order_confirmed',
                        'Order Placed Successfully',
                        'Your order #'
                            . $order->order_number
                            . ' has been placed successfully.',
                        $order->id,
                        'order'
                    );
                } catch (\Throwable $notificationError) {
                    \Illuminate\Support\Facades\Log::error(
                        'Order created, but notification failed.',
                        [
                            'order_id' => $order->id,
                            'error' => $notificationError->getMessage(),
                        ]
                    );
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

            $response = [
                'status' => true,

                'message' => 'Order created successfully',

                'order_id' => $order->id,

                'order_number' => $order->order_number,

                'payment_method' => $request->payment_method,

                'amount' => $totalAmount,

                'currency' => 'INR',

                'delivery_zone_id' => $zone->id,

                'delivery_distance_km' => $distance,

                'breakdown' => [
                    'subtotal' => round($subtotal, 2),
                    'discount' => round($discount, 2),
                    'delivery_charge' => $deliveryCharge,
                    'tax' => $taxAmount,
                    'total' => $totalAmount,
                ],
            ];

            if ($request->payment_method === 'online') {
                $response['razorpay_order_id'] = $razorpayOrder['id'];

                // Only expose the public key. Never send razorpay_secret to the app.
                $response['razorpay_key'] = $settings->razorpay_key;
            }

            return response()->json($response);
        } catch (\Throwable $e) {

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            \Illuminate\Support\Facades\Log::error(
                'Create order failed.',
                [
                    'user_id' => $user->id ?? null,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]
            );

            return response()->json([
                'status' => false,
                'message' => 'Unable to create order. Please try again.',
            ], 500);
        }
    }



    public function verifyPayment(Request $request)
    {
        DB::beginTransaction();

        try {

            $request->validate([
                'razorpay_order_id' => 'required|string',
                'razorpay_payment_id' => 'required|string',
            ]);

            $payment = Payment::with('order')
                ->where('transaction_id', $request->razorpay_order_id)
                ->first();

            if (!$payment) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment record not found'
                ], 404);
            }

            // Prevent duplicate verification
            if ($payment->status === 'paid') {
                return response()->json([
                    'status' => true,
                    'message' => 'Payment already verified'
                ]);
            }

            $paidAmount = round($payment->amount, 2);

            $payment->update([
                'status' => 'paid',
                'paid_amount' => $paidAmount,
                'balance_amount' => 0,
                'paid_at' => now()
            ]);

            $order = $payment->order;

            if (!$order) {
                throw new \Exception('Order not found');
            }

            $order->update([
                'payment_status' => 'paid',
                'status' => 'confirmed',
                'confirmed_at' => now()
            ]);

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => 'confirmed',
                'remarks' => 'Payment successfully verified and order confirmed',
                'updated_by_admin_id' => NULL,
            ]);
            /*
    |--------------------------------------------------------------------------
    | REDUCE STOCK AFTER SUCCESSFUL ONLINE PAYMENT
    |--------------------------------------------------------------------------
    |
    | Stock is reduced only after Razorpay payment
    | has been successfully verified.
    |
    */

            $this->reduceOrderStock(
                $order
            );
            PaymentTransaction::create([
                'payment_id' => $payment->id,
                'transaction_id' => $request->razorpay_payment_id,
                'amount' => $payment->amount,
                'status' => 'paid',
                'response' => $request->all()
            ]);
            // Customer
            app(NotificationService::class)->send(
                $order->user_id,
                'customer',
                'order_confirmed',
                'Order Placed Successfully',
                'Your order #' .
                    $order->order_number .
                    ' has been placed successfully.',
                $order->id,
                'order'
            );
            app(NotificationService::class)->send(
                $order->user_id,
                'customer',
                'payment_received',
                'Payment Successful',
                'Payment received for Order #' . $order->order_number,
                $order->id,
                'order'
            );

            // Admin
            app(NotificationService::class)->sendToAdmins(
                'payment_received',
                'Payment Received',
                'Payment received for Order #' . $order->order_number,
                $order->id,
                'order',
                [
                    'order_id' => (string) $order->id,
                    'order_number' => $order->order_number,
                    'user_id' => (string) $order->user_id,
                    'customer_name' => $order->user->name ?? '',
                    'customer_email' => $order->user->email ?? '',
                    'customer_address_id' => $order->customer_address_id
                        ? (string) $order->customer_address_id
                        : '',
                    'delivery_zone_id' => $order->delivery_zone_id
                        ? (string) $order->delivery_zone_id
                        : '',
                    'delivery_distance_km' => $order->delivery_distance_km !== null
                        ? (string) $order->delivery_distance_km
                        : '',
                    'delivery_slot_id' => $order->delivery_slot_id
                        ? (string) $order->delivery_slot_id
                        : '',
                    'delivery_date' => $order->delivery_date ?? '',
                    'delivery_day' => $order->delivery_day ?? '',
                    'payment_method' => 'online',
                    'payment_status' => $order->payment_status,
                    'order_status' => $order->status,
                    'payment_id' => (string) $payment->id,
                    'razorpay_order_id' => $payment->transaction_id ?? '',
                    'razorpay_payment_id' => $request->razorpay_payment_id,
                    'amount' => (string) $payment->amount,
                    'paid_amount' => (string) $payment->paid_amount,
                    'currency' => 'INR',
                ],
                $order->delivery_zone_id,
                false
            );
            // Clear user cart
            // Clear user cart items
            CartItem::whereHas('cart', function ($q) use ($order) {
                $q->where('user_id', $order->user_id);
            })->delete();

            // Remove applied coupon after successful payment
            Cart::where('user_id', $order->user_id)->update([
                'coupon_id' => null,
            ]);

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Payment successful',
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'payment_method' => $order->payment_method,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

public function checkout(Request $request)
{
    $user = auth()->user();

    /*
    |--------------------------------------------------------------------------
    | Get Cart
    |--------------------------------------------------------------------------
    */

    $cart = Cart::with([
        'items.product.images',
        'items.product',
        'items.weightVariant',
        'items.cuttingStyle',
    ])
        ->where('user_id', $user->id)
        ->first();

    if (!$cart || $cart->items->isEmpty()) {
        return response()->json([
            'status' => false,
            'message' => 'Cart empty',
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Website Settings
    |--------------------------------------------------------------------------
    */

    $settings = WebSetting::first();

    if (!$settings) {
        return response()->json([
            'status' => false,
            'message' => 'Website settings not configured',
        ], 500);
    }

    /*
    |--------------------------------------------------------------------------
    | Default Customer Address
    |--------------------------------------------------------------------------
    */

    $address = CustomerAddress::where('user_id', $user->id)
        ->where('is_default', 1)
        ->first();

    if (!$address) {
        return response()->json([
            'status' => false,
            'message' => 'Please add a delivery address.',
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Delivery Coordinates
    |--------------------------------------------------------------------------
    */

    if (
        !is_numeric($address->latitude) ||
        !is_numeric($address->longitude)
    ) {
        return response()->json([
            'status' => false,
            'message' => 'Unable to determine delivery location.',
        ], 422);
    }

    $deliveryLat = (float) $address->latitude;
    $deliveryLng = (float) $address->longitude;

    if (
        $deliveryLat < -90 ||
        $deliveryLat > 90 ||
        $deliveryLng < -180 ||
        $deliveryLng > 180
    ) {
        return response()->json([
            'status' => false,
            'message' => 'Invalid delivery coordinates.',
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Recalculate Cart Bill
    |--------------------------------------------------------------------------
    |
    | CartBillService handles:
    | - Item total
    | - Product offer savings
    | - Normal coupon discount
    | - Delivery charge
    | - Tax
    | - Grand total
    | - Delivery zone and distance
    |
    */

    $bill = app(CartBillService::class)->calculate(
        $cart,
        $address,
        'website'
    );

    // Reload calculated cart values and item offer details.
    $cart->refresh();

    $cart->load([
        'items.product.images',
        'items.product',
        'items.weightVariant',
        'items.cuttingStyle',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Validate Delivery Zone
    |--------------------------------------------------------------------------
    */

    if (!$cart->delivery_zone_id) {
        return response()->json([
            'status' => false,
            'message' => 'Unable to determine delivery zone.',
        ], 422);
    }

    $zone = DeliveryZone::find($cart->delivery_zone_id);

    if (!$zone) {
        return response()->json([
            'status' => false,
            'message' => 'Delivery zone not found.',
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Delivery Availability and Minimum Order
    |--------------------------------------------------------------------------
    */

    $deliveryResult = $this->deliveryZoneService->checkLocation(
        $deliveryLat,
        $deliveryLng,
        (float) $cart->item_total
    );

    if (
        empty($deliveryResult['success']) ||
        empty($deliveryResult['delivery_available'])
    ) {
        return response()->json([
            'status' => false,
            'message' => $deliveryResult['message']
                ?? 'Delivery is not available for your location.',
            'delivery_available' => false,
        ], 422);
    }

    $distance = $cart->delivery_distance_km !== null
        ? (float) $cart->delivery_distance_km
        : (float) ($deliveryResult['distance'] ?? 0);

    $distanceRule = $deliveryResult['distance_rule'] ?? null;

    $requiredMinimumOrder = (float) (
        $deliveryResult['minimum_order_amount'] ?? 0
    );

    $minimumOrderMet = (bool) (
        $deliveryResult['minimum_order_met'] ?? true
    );

    if (!$minimumOrderMet) {
        return response()->json([
            'status' => false,
            'message' => $deliveryResult['message']
                ?? (
                    'Minimum order amount for this delivery distance is ₹'
                    . number_format($requiredMinimumOrder, 2)
                ),
            'item_total' => (float) $cart->item_total,
            'minimum_order_amount' => $requiredMinimumOrder,
            'minimum_order_met' => false,
            'delivery_available' => true,
            'delivery_distance' => $distance,
            'delivery_zone' => [
                'id' => $zone->id,
                'name' => $zone->name,
            ],
            'distance_rule' => $distanceRule,
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Stock for Selected Delivery Zone
    |--------------------------------------------------------------------------
    */

    $stockError = $this->validateCartStock(
        $cart,
        $zone->id
    );

    if ($stockError) {
        return response()->json([
            'status' => false,
            'code' => $stockError['code'],
            'message' => $stockError['message'],
            'stock_error' => $stockError,
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Checkout Items
    |--------------------------------------------------------------------------
    |
    | Free offer items are included in the order summary.
    | They are excluded from the bill's item_total.
    |
    */

    $items = $cart->items->map(function ($item) {

        $isFreeOffer = (bool) $item->is_free_offer;

        $quantity = (float) $item->quantity;
        $unitPrice = (float) $item->price;

        $offerAppliedPrice = (float) (
            $item->offer_applied_price ?? $unitPrice
        );

        $lineTotal = $isFreeOffer
            ? 0
            : round($quantity * $offerAppliedPrice, 2);

        return [
            'cart_item_id' => $item->id,
            'product_id' => $item->product_id,

            'product_name' => optional($item->product)->name,
            'thumbnail' => optional($item->product)->thumbnail_url,

            'weight' => [
                'variant_id' => $item->weight_variant_id,
                'label' => optional($item->weightVariant)->weight,
                'price' => optional($item->weightVariant)->price,
            ],

            'cutting_style' => [
                'id' => $item->cutting_style_id,
                'label' => optional($item->cuttingStyle)->name,
            ],

            'quantity' => $item->quantity,
            'price' => $unitPrice,
            'offer_applied_price' => $offerAppliedPrice,
            'offer_discount_amount' => (float) $item->offer_discount_amount,
            'total' => $lineTotal,

            'applied_offer_id' => $item->applied_offer_id,
            'is_free_offer' => $isFreeOffer,

            'fresh_tag' => 'Fresh Catch',
            'cut_type' => optional($item->variant)->name,
            'instruction' => $item->note,
        ];
    })->values();

    /*
    |--------------------------------------------------------------------------
    | Delivery Slots Based on Selected Delivery Zone
    |--------------------------------------------------------------------------
    */

    $now = Carbon::now();

    $zoneId = $zone->id;

    $allSlots = DeliverySlot::where('is_active', 1)
        ->whereNotNull('delivery_start_time')
        ->whereNotNull('delivery_end_time')
        ->orderBy('delivery_start_time')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | Load Zone-Specific Slot Settings
    |--------------------------------------------------------------------------
    */

    $zoneSlotDays = DeliveryZoneSlotDay::where(
        'delivery_zone_id',
        $zoneId
    )
        ->get()
        ->keyBy(function ($item) {
            return $item->delivery_slot_id . '_' . $item->day;
        });

    /*
    |--------------------------------------------------------------------------
    | Generate Upcoming Delivery Occurrences
    |--------------------------------------------------------------------------
    */

    $deliveryOccurrences = collect();

    for ($dayOffset = 0; $dayOffset <= 14; $dayOffset++) {

        $bookingDate = $now->copy()
            ->startOfDay()
            ->addDays($dayOffset);

        foreach ($allSlots as $slot) {

            /*
            |--------------------------------------------------------------------------
            | Parse Booking Window
            |--------------------------------------------------------------------------
            */

            $start = Carbon::parse($slot->start_time);
            $end = Carbon::parse($slot->end_time);

            $startMinutes = ($start->hour * 60) + $start->minute;
            $endMinutes = ($end->hour * 60) + $end->minute;

            // Example: 19:59 to 08:30 crosses midnight.
            $isOvernight = $startMinutes >= $endMinutes;

            $bookingStart = $bookingDate->copy()->setTime(
                $start->hour,
                $start->minute,
                $start->second
            );

            $bookingEnd = $bookingDate->copy()->setTime(
                $end->hour,
                $end->minute,
                $end->second
            );

            if ($isOvernight) {
                $bookingEnd->addDay();
            }

            /*
            |--------------------------------------------------------------------------
            | Skip Expired Booking Windows
            |--------------------------------------------------------------------------
            */

            if ($bookingEnd->lte($now)) {
                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | Determine Actual Delivery Date
            |--------------------------------------------------------------------------
            */

            $deliveryDate = $bookingDate->copy();

            if ($isOvernight) {
                $deliveryDate->addDay();
            }

            /*
            |--------------------------------------------------------------------------
            | Check Holiday for Selected Zone
            |--------------------------------------------------------------------------
            |
            | Use the delivery day, not the booking day.
            | Zone-specific configuration takes precedence.
            |
            */

            $holidayChecks = 0;
            $slotAvailableForDate = true;

            while ($holidayChecks < 14) {

                $deliveryDayName = $deliveryDate->format('l');

                $zoneDayKey = $slot->id . '_' . $deliveryDayName;

                $zoneDay = $zoneSlotDays->get($zoneDayKey);

                /*
                 * No zone/day configuration:
                 * fall back to DeliverySlotDay.
                 */

                if ($zoneDay) {

                    $isHoliday = (bool) $zoneDay->is_holiday;
                    $maxOrders = (int) $zoneDay->max_orders;

                } else {

                    $slotDay = DeliverySlotDay::where(
                        'delivery_slot_id',
                        $slot->id
                    )
                        ->where('day', $deliveryDayName)
                        ->first();

                    $isHoliday = $slotDay
                        ? (bool) $slotDay->is_holiday
                        : false;

                    $maxOrders = (int) (
                        $slot->max_orders ?? 0
                    );
                }

                /*
                 * A holiday moves the delivery date forward.
                 * Recheck the next day's configuration.
                 */

                if ($isHoliday) {
                    $deliveryDate->addDay();
                    $holidayChecks++;
                    continue;
                }

                /*
                 * Do not offer slots whose configured capacity is zero.
                 */

                if ($maxOrders <= 0) {
                    $slotAvailableForDate = false;
                }

                break;
            }

            if (
                !$slotAvailableForDate ||
                $holidayChecks >= 14
            ) {
                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | Set Delivery Start and End
            |--------------------------------------------------------------------------
            */

            $deliveryStart = Carbon::parse(
                $slot->delivery_start_time
            );

            $deliveryEnd = Carbon::parse(
                $slot->delivery_end_time
            );

            $deliveryStartDateTime = $deliveryDate->copy()->setTime(
                $deliveryStart->hour,
                $deliveryStart->minute,
                $deliveryStart->second
            );

            $deliveryEndDateTime = $deliveryDate->copy()->setTime(
                $deliveryEnd->hour,
                $deliveryEnd->minute,
                $deliveryEnd->second
            );

            /*
             * Support delivery windows that cross midnight.
             */

            if ($deliveryEndDateTime->lte($deliveryStartDateTime)) {
                $deliveryEndDateTime->addDay();
            }

            /*
             * Do not offer a delivery window that has already ended.
             */

            if ($deliveryEndDateTime->lte($now)) {
                continue;
            }

            /*
             * Do not offer a delivery window that has already started
             * today, matching the existing checkout behavior.
             */

            if (
                $deliveryDate->isSameDay($now) &&
                $deliveryStartDateTime->lte($now)
            ) {
                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | Store Occurrence
            |--------------------------------------------------------------------------
            */

            $deliveryOccurrences->push([
                'slot' => $slot,
                'booking_date' => $bookingDate->copy(),
                'delivery_date' => $deliveryDate->copy(),
                'delivery_start' => $deliveryStartDateTime,
                'delivery_end' => $deliveryEndDateTime,
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Sort by Delivery Date and Time
    |--------------------------------------------------------------------------
    */

    $deliveryOccurrences = $deliveryOccurrences
        ->sortBy(function ($item) {
            return $item['delivery_start']->timestamp;
        })
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Remove Duplicate Slot / Delivery-Date Combinations
    |--------------------------------------------------------------------------
    */

    $uniqueOccurrences = collect();

    foreach ($deliveryOccurrences as $occurrence) {

        $key = $occurrence['slot']->id
            . '_'
            . $occurrence['delivery_date']->format('Y-m-d');

        if (!$uniqueOccurrences->has($key)) {
            $uniqueOccurrences->put($key, $occurrence);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Select Next Two Delivery Slots
    |--------------------------------------------------------------------------
    */

    $selectedOccurrences = $uniqueOccurrences
        ->sortBy(function ($item) {
            return $item['delivery_start']->timestamp;
        })
        ->values()
        ->take(2);

    /*
    |--------------------------------------------------------------------------
    | Format Delivery Slots
    |--------------------------------------------------------------------------
    */

    $deliverySlots = $selectedOccurrences
        ->map(function ($occurrence) {

            $slot = $occurrence['slot'];

            return [
                'id' => $slot->id,
                'title' => $slot->title,

                'delivery_date' => $occurrence['delivery_date']
                    ->format('Y-m-d'),

                'delivery_day' => $occurrence['delivery_date']
                    ->format('l'),

                'start_time' => $occurrence['delivery_start']
                    ->format('g:i A'),

                'end_time' => $occurrence['delivery_end']
                    ->format('g:i A'),

                'booking_date' => $occurrence['booking_date']
                    ->format('Y-m-d'),
            ];
        })
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Final Response
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'status' => true,

        'order_summary' => [
            'total_items' => $items->count(),
            'items' => $items,
        ],

        'delivery_slot' => [
            'title' => 'Choose your preferred delivery time',
            'slots' => $deliverySlots,
        ],

        'payment_methods' => [
            [
                'code' => 'cod',
                'title' => 'Cash on Delivery',
                'recommended' => true,
                'description' => 'Pay cash at your doorstep',
            ],
            [
                'code' => 'online',
                'title' => 'Razorpay',
                'recommended' => false,
                'description' => 'Pay online via UPI, cards',
            ],
        ],

        'delivery_address' => $address,

        'delivery_available' => true,
        'delivery_message' => $deliveryResult['message'] ?? null,

        'delivery_location' => [
            'latitude' => $deliveryLat,
            'longitude' => $deliveryLng,
        ],

        'delivery_zone' => [
            'id' => $zone->id,
            'name' => $zone->name,
        ],

        'delivery_distance' => $distance,
        'distance_rule' => $distanceRule,

        'minimum_order_amount' => $requiredMinimumOrder,
        'minimum_order_met' => true,

        'bill_summary' => [
            'item_total' => (float) $cart->item_total,
            'product_offer_savings' => (float) $cart->product_offer_savings,
            'coupon_discount' => (float) $cart->coupon_discount,
            'delivery_fee' => (float) $cart->delivery_charge,
            'taxes' => (float) $cart->tax_amount,
            'additional_charges' => (float) $cart->additional_charges,
            'grand_total' => (float) $cart->grand_total,
        ],

        'coupon' => $bill['coupon'] ?? null,
        'applied_offers' => $bill['applied_offers'] ?? [],

        'total_amount' => (float) $cart->grand_total,
    ]);
}



    public function checkoutOct11(Request $request)
    {
        $user = auth()->user();

        /*
            |--------------------------------------------------------------------------
            | Get Cart
            |--------------------------------------------------------------------------
            */

        $cart = Cart::with([
            'items.product.images',
            'items.product',
            'items.weightVariant',
            'items.cuttingStyle'
        ])
            ->where('user_id', $user->id)
            ->first();

        if (!$cart || $cart->items->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'Cart empty'
            ]);
        }

        /*
            |--------------------------------------------------------------------------
            | Website Settings
            |--------------------------------------------------------------------------
            */

        $settings = WebSetting::first();

        if (!$settings) {
            return response()->json([
                'status' => false,
                'message' => 'Website settings not configured'
            ], 500);
        }

        /*
            |--------------------------------------------------------------------------
            | Default Customer Address
            |--------------------------------------------------------------------------
            */

        $address = CustomerAddress::where('user_id', $user->id)
            ->where('is_default', 1)
            ->first();

        if (!$address) {
            return response()->json([
                'status' => false,
                'message' => 'Please add a delivery address.'
            ], 422);
        }

        /*
            |--------------------------------------------------------------------------
            | Validate Address Coordinates
            |--------------------------------------------------------------------------
            */

        if (
            $address->latitude === null ||
            $address->longitude === null ||
            $address->latitude === '' ||
            $address->longitude === ''
        ) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to determine delivery location.'
            ], 422);
        }

        /*
|--------------------------------------------------------------------------
| Delivery Coordinates — Use Saved Address
|--------------------------------------------------------------------------
*/

        $deliveryLat = (float) $address->latitude;
        $deliveryLng = (float) $address->longitude;

        if (
            $deliveryLat === null ||
            $deliveryLng === null ||
            $deliveryLat === '' ||
            $deliveryLng === ''
        ) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to determine delivery location.'
            ], 422);
        }

        $deliveryLat = (float) $deliveryLat;
        $deliveryLng = (float) $deliveryLng;

        /*
    |--------------------------------------------------------------------------
    | Find Delivery Zone
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | Use the same DeliveryZoneService as createOrder().
    |
    */

        $result = $this->deliveryZoneService->findZone(
            $deliveryLat,
            $deliveryLng
        );

        if (!$result) {
            return response()->json([
                'status' => false,
                'message' => 'Delivery is not available for your location.'
            ], 422);
        }
        $zone = $result['zone'];

        /*
|--------------------------------------------------------------------------
| Calculate Google Driving Distance
|--------------------------------------------------------------------------
|
| DeliveryZoneService gives the zone based on geographic distance.
| For billing/delivery rules we use Google road/driving distance.
|
*/

        $googleApiKey = $settings->google_map_api_key ?? null;

        if (!$googleApiKey) {
            return response()->json([
                'status' => false,
                'message' => 'Google Maps API key is not configured.'
            ], 500);
        }

        /*
|--------------------------------------------------------------------------
| IMPORTANT
|--------------------------------------------------------------------------
| The destination must be the actual store/dispatch location.
|
| Make sure delivery_zones.latitude / longitude contain the
| store/dispatch coordinates, not just an approximate area center.
|
*/

        $distance = $this->getGoogleDrivingDistance(
            $deliveryLat,
            $deliveryLng,
            (float) $zone->latitude,
            (float) $zone->longitude,
            $googleApiKey
        );

        if ($distance === null) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to calculate delivery distance. Please try again.'
            ], 422);
        }

        /*
|--------------------------------------------------------------------------
| Check Maximum Delivery Distance
|--------------------------------------------------------------------------
*/

        if ($distance > (float) $zone->max_distance_km) {
            return response()->json([
                'status' => false,
                'message' => 'Selected address is outside the delivery area.',
                'distance' => $distance,
                'maximum_distance' => (float) $zone->max_distance_km,
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Cart Items
    |--------------------------------------------------------------------------
    */

        $subtotal = 0;

        $items = $cart->items->map(function ($item) use (&$subtotal) {

            $lineTotal =
                (float) $item->quantity *
                (float) $item->price;

            $subtotal += $lineTotal;

            return [
                'cart_item_id' => $item->id,

                'product_id' => $item->product_id,

                'product_name' => optional(
                    $item->product
                )->name,

                'thumbnail' => optional(
                    $item->product
                )->thumbnail_url,

                'weight' => [
                    'variant_id' => $item->weight_variant_id,

                    'label' => optional(
                        $item->weightVariant
                    )->weight,

                    'price' => optional(
                        $item->weightVariant
                    )->price,
                ],

                'cutting_style' => [
                    'id' => $item->cutting_style_id,

                    'label' => optional(
                        $item->cuttingStyle
                    )->name,
                ],

                'quantity' => $item->quantity,

                'price' => (float) $item->price,

                'total' => (float) $lineTotal,

                'fresh_tag' => 'Fresh Catch',

                'cut_type' => optional(
                    $item->variant
                )->name,

                'instruction' => $item->note
            ];
        });

        $subtotal = round(
            $subtotal,
            2
        );

        /*
    |--------------------------------------------------------------------------
    | Find Distance Rule
    |--------------------------------------------------------------------------
    |
    | Example:
    |
    | 0 - 5 KM
    | 5 - 14 KM
    |
    | Normal rule:
    |
    | from_km <= distance
    | AND
    | to_km > distance
    |
    */

        $distanceRule = DB::table(
            'delivery_zone_distance_rules'
        )
            ->where(
                'delivery_zone_id',
                $zone->id
            )
            ->where(
                'from_km',
                '<=',
                $distance
            )
            ->where(
                'to_km',
                '>',
                $distance
            )
            ->orderBy(
                'from_km'
            )
            ->first();

        /*
    |--------------------------------------------------------------------------
    | Exact End Distance Fallback
    |--------------------------------------------------------------------------
    |
    | Example:
    | distance = exactly 5.00 KM
    |
    */

        if (!$distanceRule) {

            $distanceRule = DB::table(
                'delivery_zone_distance_rules'
            )
                ->where(
                    'delivery_zone_id',
                    $zone->id
                )
                ->where(
                    'from_km',
                    '<=',
                    $distance
                )
                ->where(
                    'to_km',
                    '>=',
                    $distance
                )
                ->orderByDesc(
                    'to_km'
                )
                ->first();
        }

        /*
    |--------------------------------------------------------------------------
    | Distance Rule Not Found
    |--------------------------------------------------------------------------
    */

        if (!$distanceRule) {
            return response()->json([
                'status' => false,
                'message' => 'Delivery is not available for this distance.'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Distance Rule Minimum Order
    |--------------------------------------------------------------------------
    */

        $distanceMinimumOrder = (float) (
            $distanceRule->minimum_order_amount ?? 0
        );

        /*
    |--------------------------------------------------------------------------
    | Global Minimum Order
    |--------------------------------------------------------------------------
    */

        $globalMinimumOrder = (float) (
            $settings->minimum_order_amount ?? 0
        );

        /*
    |--------------------------------------------------------------------------
    | Final Required Minimum Order
    |--------------------------------------------------------------------------
    |
    | The higher value is enforced.
    |
    */

        $requiredMinimumOrder = max(
            $globalMinimumOrder,
            $distanceMinimumOrder
        );

        /*
    |--------------------------------------------------------------------------
    | Check Minimum Order
    |--------------------------------------------------------------------------
    |
    | Keep checkout and createOrder() consistent.
    |
    */

        if (
            $requiredMinimumOrder > 0 &&
            $subtotal < $requiredMinimumOrder
        ) {
            return response()->json([
                'status' => false,

                'message' =>
                'Minimum order amount for this delivery distance is ₹' .
                    number_format(
                        $requiredMinimumOrder,
                        2
                    ),

                'subtotal' => $subtotal,

                'minimum_order_amount' =>
                $requiredMinimumOrder,

                'distance' => $distance,

                'distance_rule' => [
                    'from_km' =>
                    (float) $distanceRule->from_km,

                    'to_km' =>
                    (float) $distanceRule->to_km,

                    'minimum_order_amount' =>
                    (float) $distanceRule->minimum_order_amount,

                    'delivery_charge' =>
                    (float) $distanceRule->delivery_charge,
                ]
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Delivery Charge From Distance Rule
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | Do NOT use:
    |
    | $zone->delivery_charge
    |
    | Use the applicable distance rule.
    |
    */

        $deliveryCharge = (float) (
            $distanceRule->delivery_charge ?? 0
        );

        /*
    |--------------------------------------------------------------------------
    | Free Delivery Threshold
    |--------------------------------------------------------------------------
    */

        $freeDeliveryAbove = null;

        if (
            isset($distanceRule->free_delivery_above) &&
            $distanceRule->free_delivery_above !== null
        ) {
            $freeDeliveryAbove = (float)
            $distanceRule->free_delivery_above;
        }

        /*
    |--------------------------------------------------------------------------
    | Fallback To Website Setting
    |--------------------------------------------------------------------------
    */

        if ($freeDeliveryAbove === null) {
            $freeDeliveryAbove = (float) (
                $settings->free_delivery_above ?? 0
            );
        }

        /*
    |--------------------------------------------------------------------------
    | Apply Free Delivery
    |--------------------------------------------------------------------------
    */

        if (
            $freeDeliveryAbove > 0 &&
            $subtotal >= $freeDeliveryAbove
        ) {
            $deliveryCharge = 0;
        }

        $deliveryCharge = round(
            $deliveryCharge,
            2
        );

        /*
    |--------------------------------------------------------------------------
    | Coupon
    |--------------------------------------------------------------------------
    */

        $discount = 0;

        if ($cart->coupon_id) {

            $coupon = Coupon::find(
                $cart->coupon_id
            );

            if (
                $coupon &&
                (
                    !$coupon->expires_at ||
                    now()->lte($coupon->expires_at)
                )
            ) {

                /*
            |----------------------------------------------------------------------
            | Percentage Discount
            |----------------------------------------------------------------------
            */

                if (
                    $coupon->discount_type === 'percentage'
                ) {
                    $discount =
                        (
                            $subtotal *
                            (float) $coupon->discount_value
                        ) / 100;
                }

                /*
            |----------------------------------------------------------------------
            | Fixed Discount
            |----------------------------------------------------------------------
            */

                if (
                    $coupon->discount_type === 'fixed'
                ) {
                    $discount =
                        (float) $coupon->discount_value;
                }

                /*
            |----------------------------------------------------------------------
            | Never Allow Discount > Subtotal
            |----------------------------------------------------------------------
            */

                $discount = min(
                    $discount,
                    $subtotal
                );
            }
        }

        $discount = round(
            $discount,
            2
        );

        /*
    |--------------------------------------------------------------------------
    | Tax
    |--------------------------------------------------------------------------
    */

        $tax = 0;

        $taxableAmount = max(
            0,
            $subtotal - $discount
        );

        if (
            ($settings->tax_percentage ?? 0) > 0
        ) {
            $tax =
                (
                    $taxableAmount *
                    (float) $settings->tax_percentage
                ) / 100;
        }

        $tax = round(
            $tax,
            2
        );

        /*
    |--------------------------------------------------------------------------
    | Grand Total
    |--------------------------------------------------------------------------
    */

        $grandTotal =
            $subtotal +
            $deliveryCharge +
            $tax -
            $discount;

        $grandTotal = round(
            max(0, $grandTotal),
            2
        );

        /*
|--------------------------------------------------------------------------
| DELIVERY SLOTS
|--------------------------------------------------------------------------
|
| Slot booking time and delivery time are different.
|
| Example:
|
| Slot 1
| Booking  : 07:59 PM - 08:30 AM
| Delivery : 09:00 AM - 12:30 PM
|
| If user orders Sunday night:
|
| Sunday booking
|     ↓
| Monday delivery
|
| If Monday is holiday:
|
| Monday ❌
| Tuesday ✅
|
| Therefore Slot 1 will be shown for Tuesday.
|
*/

        /*
|--------------------------------------------------------------------------
| Get Active Slots
|--------------------------------------------------------------------------
|
| IMPORTANT:
| Sort by DELIVERY time, not booking start_time.
|
*/

        $allSlots = DeliverySlot::with('days')
            ->where('is_active', 1)
            ->get()
            ->sortBy(function ($slot) {

                return Carbon::createFromFormat(
                    'H:i:s',
                    $slot->delivery_start_time
                )->secondsSinceMidnight();
            })
            ->values();

        /*
|--------------------------------------------------------------------------
| Current Date / Time
|--------------------------------------------------------------------------
*/

        $now = Carbon::now();

        $currentMinutes =
            ($now->hour * 60) +
            $now->minute;

        /*
|--------------------------------------------------------------------------
| Helper: Check Whether Slot Is Overnight
|--------------------------------------------------------------------------
*/

        $isOvernightSlot = function ($slot) {

            $start = Carbon::createFromFormat(
                'H:i:s',
                $slot->start_time
            );

            $end = Carbon::createFromFormat(
                'H:i:s',
                $slot->end_time
            );

            return $start->secondsSinceMidnight()
                >= $end->secondsSinceMidnight();
        };

        /*
|--------------------------------------------------------------------------
| Helper: Check Holiday
|--------------------------------------------------------------------------
|
| Returns TRUE if this slot is holiday on the given delivery date.
|
*/

        $isSlotHoliday = function ($slot, Carbon $date) {

            $dayName = $date->format('l');

            $day = $slot->days
                ->firstWhere('day', $dayName);

            return $day && (bool) $day->is_holiday;
        };

        /*
|--------------------------------------------------------------------------
| Build Upcoming Delivery Occurrences
|--------------------------------------------------------------------------
|
| We check the next 14 days.
|
| This is important because:
|
| Sunday + Monday holiday
|       ↓
| Tuesday delivery
|
| If multiple consecutive days are holidays,
| it will continue searching for the next
| working day.
|
*/

        $deliveryOccurrences = collect();

        for ($dayOffset = 0; $dayOffset <= 14; $dayOffset++) {

            $bookingDate = $now->copy()->startOfDay()
                ->addDays($dayOffset);

            foreach ($allSlots as $slot) {

                $start = Carbon::createFromFormat(
                    'H:i:s',
                    $slot->start_time
                );

                $end = Carbon::createFromFormat(
                    'H:i:s',
                    $slot->end_time
                );

                $startMinutes =
                    $start->hour * 60 +
                    $start->minute;

                $endMinutes =
                    $end->hour * 60 +
                    $end->minute;

                /*
        |--------------------------------------------------------------------------
        | Determine Booking Start / End
        |--------------------------------------------------------------------------
        */

                $bookingStart = $bookingDate->copy()
                    ->setTime(
                        $start->hour,
                        $start->minute,
                        $start->second
                    );

                $bookingEnd = $bookingDate->copy()
                    ->setTime(
                        $end->hour,
                        $end->minute,
                        $end->second
                    );

                /*
        |--------------------------------------------------------------------------
        | Overnight Booking
        |--------------------------------------------------------------------------
        |
        | Example:
        |
        | Sunday 19:59
        | ->
        | Monday 08:30
        |
        */

                if ($startMinutes >= $endMinutes) {

                    $bookingEnd->addDay();
                }

                /*
        |--------------------------------------------------------------------------
        | Skip Expired Booking Slots
        |--------------------------------------------------------------------------
        |
        | We only need slots which are still available
        | from the current moment.
        |
        */

                if ($bookingEnd->lte($now)) {
                    continue;
                }

                /*
        |--------------------------------------------------------------------------
        | Determine Delivery Date
        |--------------------------------------------------------------------------
        |
        | Overnight booking:
        |
        | Sunday 19:59 -> Monday 08:30
        | Delivery = Monday
        |
        | Normal booking:
        |
        | Tuesday 08:31 -> 12:30
        | Delivery = Tuesday
        |
        */

                $deliveryDate = $bookingDate->copy();

                if ($startMinutes >= $endMinutes) {

                    $deliveryDate->addDay();
                }

                /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | If delivery day is holiday, move to next working day.
        |--------------------------------------------------------------------------
        */

                while (
                    $isSlotHoliday(
                        $slot,
                        $deliveryDate
                    )
                ) {

                    $deliveryDate->addDay();
                }

                /*
        |--------------------------------------------------------------------------
        | Delivery Time
        |--------------------------------------------------------------------------
        */

                $deliveryStart = Carbon::createFromFormat(
                    'H:i:s',
                    $slot->delivery_start_time
                );

                $deliveryEnd = Carbon::createFromFormat(
                    'H:i:s',
                    $slot->delivery_end_time
                );

                $deliveryStartDateTime = $deliveryDate->copy()
                    ->setTime(
                        $deliveryStart->hour,
                        $deliveryStart->minute,
                        $deliveryStart->second
                    );

                $deliveryEndDateTime = $deliveryDate->copy()
                    ->setTime(
                        $deliveryEnd->hour,
                        $deliveryEnd->minute,
                        $deliveryEnd->second
                    );

                /*
        |--------------------------------------------------------------------------
        | If the delivery time has already passed
        |--------------------------------------------------------------------------
        |
        | This can happen when booking/delivery dates are the same day.
        |
        */

                if (
                    $deliveryStartDateTime->lte($now)
                    &&
                    $deliveryDate->isSameDay($now)
                ) {
                    continue;
                }

                /*
        |--------------------------------------------------------------------------
        | Add Occurrence
        |--------------------------------------------------------------------------
        */

                $deliveryOccurrences->push([
                    'slot' => $slot,

                    'booking_date' =>
                    $bookingDate->copy(),

                    'delivery_date' =>
                    $deliveryDate->copy(),

                    'delivery_start' =>
                    $deliveryStartDateTime,

                    'delivery_end' =>
                    $deliveryEndDateTime,
                ]);
            }
        }

        /*
|--------------------------------------------------------------------------
| Sort By Actual Delivery Date + Delivery Time
|--------------------------------------------------------------------------
|
| This guarantees:
|
| Tuesday 09:00
| Tuesday 13:00
| Tuesday 16:00
| Tuesday 18:00
| Tuesday 20:30
| Wednesday 09:00
| ...
|
*/

        $deliveryOccurrences = $deliveryOccurrences
            ->sortBy(function ($item) {

                return $item['delivery_start']->timestamp;
            })
            ->values();

        /*
|--------------------------------------------------------------------------
| Remove Duplicate Slot Occurrences
|--------------------------------------------------------------------------
|
| Because we scan multiple booking dates, the same slot can
| potentially produce duplicate occurrences.
|
*/

        $uniqueOccurrences = collect();

        foreach ($deliveryOccurrences as $occurrence) {

            $key =
                $occurrence['slot']->id .
                '_' .
                $occurrence['delivery_date']->format('Y-m-d');

            if (!$uniqueOccurrences->has($key)) {

                $uniqueOccurrences->put(
                    $key,
                    $occurrence
                );
            }
        }

        /*
|--------------------------------------------------------------------------
| Select Next 2 Delivery Slots
|--------------------------------------------------------------------------
*/

        $selectedOccurrences = $uniqueOccurrences
            ->values()
            ->take(2);

        /*
|--------------------------------------------------------------------------
| Format Delivery Slots
|--------------------------------------------------------------------------
*/

        $deliverySlots = $selectedOccurrences
            ->map(function ($occurrence) {

                $slot = $occurrence['slot'];

                return [

                    'id' => $slot->id,

                    'title' => $slot->title,

                    /*
            |--------------------------------------------------------------------------
            | Actual delivery date
            |--------------------------------------------------------------------------
            */

                    'delivery_date' =>
                    $occurrence['delivery_date']
                        ->format('Y-m-d'),

                    'delivery_day' =>
                    $occurrence['delivery_date']
                        ->format('l'),

                    /*
            |--------------------------------------------------------------------------
            | Delivery time
            |--------------------------------------------------------------------------
            */

                    'start_time' =>
                    $occurrence['delivery_start']
                        ->format('g:i A'),

                    'end_time' =>
                    $occurrence['delivery_end']
                        ->format('g:i A'),

                    /*
            |--------------------------------------------------------------------------
            | Optional booking information
            |--------------------------------------------------------------------------
            */

                    'booking_date' =>
                    $occurrence['booking_date']
                        ->format('Y-m-d'),

                ];
            })
            ->values();

        /*
    |--------------------------------------------------------------------------
    | Final Response
    |--------------------------------------------------------------------------
    |
    | CURRENT RESPONSE STRUCTURE PRESERVED
    |
    */

        return response()->json([

            'status' => true,

            'order_summary' => [
                'total_items' => $items->count(),

                'items' => $items
            ],

            /*
        |--------------------------------------------------------------------------
        | DELIVERY SLOT
        |--------------------------------------------------------------------------
        */

            'delivery_slot' => [
                'title' =>
                'Choose your preferred delivery time',

                'slots' => $deliverySlots
            ],

            /*
        |--------------------------------------------------------------------------
        | PAYMENT METHODS
        |--------------------------------------------------------------------------
        */

            'payment_methods' => [

                [
                    'code' => 'cod',

                    'title' =>
                    'Cash on Delivery',

                    'recommended' => true,

                    'description' =>
                    'Pay cash at your doorstep'
                ],

                [
                    'code' => 'online',

                    'title' =>
                    'Razorpay',

                    'recommended' => false,

                    'description' =>
                    'Pay online via UPI, cards'
                ]
            ],

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ADDRESS
        |--------------------------------------------------------------------------
        */

            'delivery_address' => $address,

            /*
        |--------------------------------------------------------------------------
        | BILL SUMMARY
        |--------------------------------------------------------------------------
        */

            'bill_summary' => [

                'item_total' =>
                round(
                    $subtotal,
                    2
                ),

                'delivery_fee' =>
                round(
                    $deliveryCharge,
                    2
                ),

                'delivery_distance' =>
                $distance,

                'discount' =>
                round(
                    $discount,
                    2
                ),

                'taxes_and_charges' =>
                round(
                    $tax,
                    2
                ),

                'grand_total' =>
                round(
                    $grandTotal,
                    2
                ),
            ],

            'total_amount' =>
            round(
                $grandTotal,
                2
            ),
        ]);
    }



    public function cancelPayment(Request $request, $id)
    {
        DB::beginTransaction();

        try {

            $user = auth()->user();

            $order = Order::where('id', $id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return response()->json([
                    'status' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | Already Paid
        |--------------------------------------------------------------------------
        */

            if ($order->payment_status === 'paid') {

                return response()->json([
                    'status' => false,
                    'message' => 'Payment has already been completed. Order cannot be cancelled as unpaid.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Already Cancelled
        |--------------------------------------------------------------------------
        */

            if ($order->status === 'cancelled') {

                DB::commit();

                return response()->json([
                    'status' => true,
                    'message' => 'Order already cancelled',
                    'order_id' => $order->id
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Only Pending Online Orders
        |--------------------------------------------------------------------------
        */

            if (
                $order->payment_method !== 'online' ||
                $order->payment_status !== 'pending'
            ) {

                return response()->json([
                    'status' => false,
                    'message' => 'This order cannot be cancelled.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Cancel Order
        |--------------------------------------------------------------------------
        */

            $order->update([
                'status' => 'cancelled',
                'payment_status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_reason' => 'Razorpay payment cancelled by customer'
            ]);

            /*
        |--------------------------------------------------------------------------
        | Payment Record
        |--------------------------------------------------------------------------
        */

            Payment::where('order_id', $order->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled'
                ]);
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => 'cancelled',
                'remarks' => 'Razorpay payment cancelled by customer',
                'updated_by_admin_id' => $user->id,
            ]);
            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Order payment cancelled successfully',
                'order_id' => $order->id,
                'order_number' => $order->order_number
            ]);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function indexold(Request $request)
    {
        try {

            $user = auth()->user();

            $status = $request->status;

            $query = Order::with([
                'items',
                'address',
                'deliveryAgent',
            ])
                ->where('user_id', $user->id);

            switch ($status) {

                case 'placed':
                    $query->whereIn('status', [
                        'pending',
                        'confirmed'
                    ]);
                    break;

                case 'processing':
                    $query->where('status', 'processing');
                    break;
                case 'pickup':
                    $query->where('status', 'pickup');
                    break;

                case 'out_for_delivery':
                    $query->where('status', 'out_for_delivery');
                    break;

                case 'delivered':
                    $query->where('status', 'delivered');
                    break;

                case 'all':
                default:
                    break;
            }

            $orders = $query
                ->latest()
                ->get()
                ->map(function ($order) {

                    $item = $order->items->first();

                    return [
                        'id' => $order->id,
                        'order_number' => $order->order_number,

                        'status' => $order->status,

                        'amount' => (float) $order->total_amount,

                        'item_count' => $order->items->count(),

                        'product_name' => $item?->product_name,

                        'product_image' => $item?->product?->thumbnail_url,

                        'quantity' => $item?->quantity,

                        'delivery_address' => $order->address?->address,

                        'ordered_at' => $order->created_at?->format('d M Y h:i A'),

                        'delivery_agent' => $order->deliveryAgent ? [
                            'id' => $order->deliveryAgent->id,
                            'name' => $order->deliveryAgent->name,
                            'phone' => $order->deliveryAgent->phone,
                            'profile_image' => $order->deliveryAgent->profile_image,
                        ] : null,

                        'timeline' => [
                            'placed' => true,

                            'processing' => in_array(
                                $order->status,
                                [
                                    'processing',
                                    'out_for_delivery',
                                    'delivered'
                                ]
                            ),

                            'pickup' => in_array(
                                $order->status,
                                [
                                    'pickup',
                                ]
                            ),
                            'out_for_delivery' => in_array(
                                $order->status,
                                [
                                    'out_for_delivery',
                                    'delivered'
                                ]
                            ),

                            'delivered' => $order->status === 'delivered',
                        ],

                        'can_cancel' => in_array(
                            $order->status,
                            ['pending', 'confirmed']
                        ),

                        'can_call_delivery_boy' => in_array($order->status, [
                            'out_for_delivery',
                            'pickup',
                        ]),

                        'can_reorder' =>
                        $order->status === 'delivered',
                    ];
                });

            return response()->json([
                'success' => true,
                'message' => 'Orders fetched successfully',
                'count' => $orders->count(),
                'data' => $orders
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch orders',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function index(Request $request)
    {
        try {

            $user = auth()->user();

            $status = $request->status;

            $query = Order::with([
                'items.product',
                'address',
                'deliveryAgent',
                'statusHistories'
            ])
                ->where('user_id', $user->id);

            switch ($status) {

                case 'placed':
                    $query->whereIn('status', [
                        'pending',
                        'confirmed'
                    ]);
                    break;

                case 'processing':
                    $query->where('status', 'processing');
                    break;

                case 'pickup':
                    $query->where('status', 'pickup');
                    break;

                case 'out_for_delivery':
                    $query->where('status', 'out_for_delivery');
                    break;

                case 'delivered':
                    $query->where('status', 'delivered');
                    break;

                case 'cancelled':
                    $query->where('status', 'cancelled');
                    break;

                case 'all':
                default:
                    break;
            }

            $orders = $query
                ->latest()
                ->get()
                ->map(function ($order) {

                    $item = $order->items->first();

                    /*
                |--------------------------------------------------------------------------
                | Cancelled History
                |--------------------------------------------------------------------------
                */

                    $cancelledHistory = $order->statusHistories
                        ->where('status', 'cancelled')
                        ->sortByDesc('created_at')
                        ->first();

                    $isCancelled = $order->status === 'cancelled';

                    /*
                |--------------------------------------------------------------------------
                | Cancelled Time
                |--------------------------------------------------------------------------
                */

                    $cancelledAt = null;

                    if ($cancelledHistory?->created_at) {

                        $cancelledAt = \Carbon\Carbon::parse(
                            $cancelledHistory->created_at
                        )->format('d M Y h:i A');
                    } elseif ($order->cancelled_at) {

                        $cancelledAt = \Carbon\Carbon::parse(
                            $order->cancelled_at
                        )->format('d M Y h:i A');
                    }

                    /*
                |--------------------------------------------------------------------------
                | Timeline
                |--------------------------------------------------------------------------
                */

                    /*
|--------------------------------------------------------------------------
| Timeline
|--------------------------------------------------------------------------
|
| Use status history exactly like show().
|
| Normal order:
| pending      -> Order Placed
| confirmed    -> Confirmed
| processing   -> Processing
| pickup       -> Pickup
| out_for_delivery -> Out For Delivery
| delivered    -> Delivered
|
| Cancelled order:
| All normal stages are false.
| Cancelled is true.
|
*/

                    $isCancelled = $order->status === 'cancelled';

                    $pendingHistory = $order->statusHistories
                        ->where('status', 'pending')
                        ->sortBy('created_at')
                        ->first();

                    $confirmedHistory = $order->statusHistories
                        ->where('status', 'confirmed')
                        ->sortBy('created_at')
                        ->first();

                    $processingHistory = $order->statusHistories
                        ->where('status', 'processing')
                        ->sortBy('created_at')
                        ->first();

                    $pickupHistory = $order->statusHistories
                        ->where('status', 'pickup')
                        ->sortBy('created_at')
                        ->first();

                    $outForDeliveryHistory = $order->statusHistories
                        ->where('status', 'out_for_delivery')
                        ->sortBy('created_at')
                        ->first();

                    $deliveredHistory = $order->statusHistories
                        ->where('status', 'delivered')
                        ->sortBy('created_at')
                        ->first();

                    $cancelledHistory = $order->statusHistories
                        ->where('status', 'cancelled')
                        ->sortByDesc('created_at')
                        ->first();

                    $timeline = [

                        'placed' => [
                            'completed' => !$isCancelled && $pendingHistory !== null,

                            'time' => !$isCancelled && $pendingHistory
                                ? $pendingHistory->created_at?->format('h:i A')
                                : null,
                        ],

                        'confirmed' => [
                            'completed' => !$isCancelled && $confirmedHistory !== null,

                            'time' => !$isCancelled && $confirmedHistory
                                ? $confirmedHistory->created_at?->format('h:i A')
                                : null,
                        ],

                        'processing' => [
                            'completed' => !$isCancelled && $processingHistory !== null,

                            'time' => !$isCancelled && $processingHistory
                                ? $processingHistory->created_at?->format('h:i A')
                                : null,
                        ],

                        'pickup' => [
                            'completed' => !$isCancelled && $pickupHistory !== null,

                            'time' => !$isCancelled && $pickupHistory
                                ? $pickupHistory->created_at?->format('h:i A')
                                : null,
                        ],

                        'out_for_delivery' => [
                            'completed' => !$isCancelled && $outForDeliveryHistory !== null,

                            'time' => !$isCancelled && $outForDeliveryHistory
                                ? $outForDeliveryHistory->created_at?->format('h:i A')
                                : null,
                        ],

                        'delivered' => [
                            'completed' => !$isCancelled && $deliveredHistory !== null,

                            'time' => !$isCancelled && $deliveredHistory
                                ? $deliveredHistory->created_at?->format('h:i A')
                                : null,
                        ],

                        'cancelled' => [
                            'completed' => $isCancelled,

                            'time' => $isCancelled
                                ? (
                                    $cancelledHistory?->created_at
                                    ? $cancelledHistory->created_at->format('h:i A')
                                    : (
                                        $order->cancelled_at
                                        ? $order->cancelled_at->format('h:i A')
                                        : null
                                    )
                                )
                                : null,
                        ],
                    ];


                    return [
                        'id' => $order->id,

                        'order_number' => $order->order_number,

                        'status' => $order->status,

                        'status_label' => ucfirst(
                            str_replace('_', ' ', $order->status)
                        ),

                        'amount' => (float) $order->total_amount,

                        'item_count' => $order->items->count(),
                        'product_slug' => $item?->product?->slug,

                        'product_name' => $item?->product_name,

                        'product_image' => $item?->product?->thumbnail_url,

                        'quantity' => $item?->quantity,

                        'delivery_address' => $order->address?->address,

                        'ordered_at' => $order->created_at
                            ? \Carbon\Carbon::parse($order->created_at)
                            ->format('d M Y h:i A')
                            : null,

                        'cancelled_at' => $cancelledAt,

                        'cancelled_reason' => $order->cancelled_reason,

                        'delivery_agent' => $order->deliveryAgent ? [
                            'id' => $order->deliveryAgent->id,
                            'name' => $order->deliveryAgent->name,
                            'phone' => $order->deliveryAgent->phone,
                            'profile_image' => $order->deliveryAgent->profile_image,
                        ] : null,

                        'timeline' => $timeline,

                        'can_cancel' => in_array(
                            $order->status,
                            ['pending', 'confirmed']
                        ),

                        'can_call_delivery_boy' => in_array(
                            $order->status,
                            [
                                'out_for_delivery',
                                'pickup',
                            ]
                        ),

                        'can_reorder' =>
                        $order->status === 'delivered',
                    ];
                });

            return response()->json([
                'success' => true,
                'message' => 'Orders fetched successfully',
                'count' => $orders->count(),
                'data' => $orders
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch orders',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function show($id)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | LOAD ORDER
        |--------------------------------------------------------------------------
        */

            $order = Order::with([
                'items.product',
                'address',
                'payment',
                'deliveryAgent',
                'statusHistories'
            ])
                ->where('user_id', auth()->id())
                ->findOrFail($id);

            $address = $order->address;
            $agent = $order->deliveryAgent;

            /*
        |--------------------------------------------------------------------------
        | STATUS HISTORY
        |--------------------------------------------------------------------------
        |
        | Already loaded using eager loading above, so no additional queries
        | are required here.
        |
        */

            $processingHistory = $order->statusHistories
                ->where('status', 'processing')
                ->sortBy('created_at')
                ->first();

            $pickupHistory = $order->statusHistories
                ->where('status', 'pickup')
                ->sortBy('created_at')
                ->first();

            $outForDeliveryHistory = $order->statusHistories
                ->where('status', 'out_for_delivery')
                ->sortBy('created_at')
                ->first();

            $deliveredHistory = $order->statusHistories
                ->where('status', 'delivered')
                ->sortBy('created_at')
                ->first();

            $cancelledHistory = $order->statusHistories
                ->where('status', 'cancelled')
                ->sortBy('created_at')
                ->first();

            $confirmedHistory = $order->statusHistories
                ->where('status', 'confirmed')
                ->sortBy('created_at')
                ->first();

            /*
|--------------------------------------------------------------------------
| CURRENT STATUS
|--------------------------------------------------------------------------
*/

            $isCancelled = $order->status === 'cancelled';


            /*
|--------------------------------------------------------------------------
| TRACKING
|--------------------------------------------------------------------------
*/

            $tracking = [

                /*
    |--------------------------------------------------------------------------
    | ORDER PLACED
    |--------------------------------------------------------------------------
    */

                [
                    'status' => 'Order Placed',

                    'completed' =>
                    !$isCancelled &&
                        $order->statusHistories
                        ->where('status', 'pending')
                        ->isNotEmpty(),

                    'time' =>
                    !$isCancelled
                        ? optional(
                            $order->statusHistories
                                ->where('status', 'pending')
                                ->sortBy('created_at')
                                ->first()
                        )->created_at?->format('h:i A')
                        : null
                ],

                /*
    |--------------------------------------------------------------------------
    | CONFIRMED
    |--------------------------------------------------------------------------
    */

                [
                    'status' => 'Confirmed',

                    'completed' =>
                    !$isCancelled &&
                        $confirmedHistory !== null,

                    'time' =>
                    !$isCancelled && $confirmedHistory
                        ? $confirmedHistory->created_at->format('h:i A')
                        : null
                ],

                /*
    |--------------------------------------------------------------------------
    | PROCESSING
    |--------------------------------------------------------------------------
    */

                [
                    'status' => 'Processing',

                    'completed' =>
                    !$isCancelled &&
                        $processingHistory !== null,

                    'time' =>
                    !$isCancelled && $processingHistory
                        ? $processingHistory->created_at->format('h:i A')
                        : null
                ],

                /*
    |--------------------------------------------------------------------------
    | PICKUP
    |--------------------------------------------------------------------------
    */

                [
                    'status' => 'Pickup',

                    'completed' =>
                    !$isCancelled &&
                        $pickupHistory !== null,

                    'time' =>
                    !$isCancelled && $pickupHistory
                        ? $pickupHistory->created_at->format('h:i A')
                        : null
                ],

                /*
    |--------------------------------------------------------------------------
    | OUT FOR DELIVERY
    |--------------------------------------------------------------------------
    */

                [
                    'status' => 'Out For Delivery',

                    'completed' =>
                    !$isCancelled &&
                        $outForDeliveryHistory !== null,

                    'time' =>
                    !$isCancelled && $outForDeliveryHistory
                        ? $outForDeliveryHistory->created_at->format('h:i A')
                        : null
                ],

                /*
    |--------------------------------------------------------------------------
    | DELIVERED
    |--------------------------------------------------------------------------
    */

                [
                    'status' => 'Delivered',

                    'completed' =>
                    !$isCancelled &&
                        $deliveredHistory !== null,

                    'time' =>
                    !$isCancelled && $deliveredHistory
                        ? $deliveredHistory->created_at->format('h:i A')
                        : null
                ],
            ];


            /*
|--------------------------------------------------------------------------
| CANCELLED
|--------------------------------------------------------------------------
|
| For cancelled orders:
|
| Order Placed   -> false
| Confirmed      -> false
| Processing     -> false
| Pickup         -> false
| Out Delivery   -> false
| Delivered      -> false
| Cancelled      -> true
|
*/

            if ($isCancelled) {

                $tracking[] = [

                    'status' => 'Cancelled',

                    'completed' => true,

                    'time' =>
                    $cancelledHistory?->created_at
                        ? $cancelledHistory->created_at->format('h:i A')
                        : (
                            $order->cancelled_at
                            ? $order->cancelled_at->format('h:i A')
                            : null
                        )
                ];
            }
            /*
        |--------------------------------------------------------------------------
        | ITEMS
        |--------------------------------------------------------------------------
        */

            $items = $order->items;

            $totalDiscount = round(
                (float) $order->discount_amount,
                2
            );

            $itemCount = $items->count();

            $formattedItems = [];

            if ($itemCount > 0) {

                /*
            |--------------------------------------------------------------------------
            | Equal discount per item
            |--------------------------------------------------------------------------
            */

                $baseDiscount = round(
                    $totalDiscount / $itemCount,
                    2
                );

                $formattedItems = $items
                    ->values()
                    ->map(function ($item, $index) use (
                        $items,
                        $totalDiscount,
                        $baseDiscount,
                        $itemCount
                    ) {

                        /*
                    |--------------------------------------------------------------------------
                    | Original Item Total
                    |--------------------------------------------------------------------------
                    */

                        $originalTotal = round(
                            (float) $item->price *
                                (int) $item->quantity,
                            2
                        );

                        /*
                    |--------------------------------------------------------------------------
                    | Item Discount
                    |--------------------------------------------------------------------------
                    |
                    | Equal discount is applied to each item.
                    |
                    | The last item receives the rounding difference so
                    | that total item discounts exactly match order discount.
                    |
                    */

                        if ($index < $itemCount - 1) {

                            $itemDiscount = $baseDiscount;
                        } else {

                            $previousDiscount = round(
                                $baseDiscount *
                                    ($itemCount - 1),
                                2
                            );

                            $itemDiscount = round(
                                $totalDiscount -
                                    $previousDiscount,
                                2
                            );
                        }

                        /*
                    |--------------------------------------------------------------------------
                    | After Discount
                    |--------------------------------------------------------------------------
                    */

                        $afterDiscount = round(
                            max(
                                0,
                                $originalTotal -
                                    $itemDiscount
                            ),
                            2
                        );

                        /*
                    |--------------------------------------------------------------------------
                    | Review Status
                    |--------------------------------------------------------------------------
                    */

                        $reviewed = Review::where(
                            'product_id',
                            $item->product_id
                        )
                            ->where(
                                'user_id',
                                auth()->id()
                            )
                            ->exists();

                        return [

                            'id' =>
                            $item->id,

                            'product_id' =>
                            $item->product_id,
                            'product_slug' =>
                            optional($item->product)->slug,

                            'product_name' =>
                            $item->product_name,

                            'product_image' =>
                            optional(
                                $item->product
                            )->thumbnail_url,

                            'size' =>
                            $item->size,

                            /*
                        |--------------------------------------------------------------------------
                        | WEIGHT
                        |--------------------------------------------------------------------------
                        */

                            'weight' => [

                                'variant_id' =>
                                $item->weight_variant_id,

                                'label' =>
                                $item->weight_label,

                            ],

                            /*
                        |--------------------------------------------------------------------------
                        | CUTTING STYLE
                        |--------------------------------------------------------------------------
                        */

                            'cutting_style' => [

                                'id' =>
                                $item->cutting_style_id,

                                'label' =>
                                $item->cutting_style_name,

                            ],

                            'price' =>
                            $item->price,

                            'quantity' =>
                            $item->quantity,

                            'total' =>
                            $item->total,

                            /*
                        |--------------------------------------------------------------------------
                        | DISCOUNT BREAKDOWN
                        |--------------------------------------------------------------------------
                        */

                            'original_total' =>
                            number_format(
                                $originalTotal,
                                2,
                                '.',
                                ''
                            ),

                            'discount' =>
                            number_format(
                                $itemDiscount,
                                2,
                                '.',
                                ''
                            ),

                            'after_discount' =>
                            number_format(
                                $afterDiscount,
                                2,
                                '.',
                                ''
                            ),

                            'note' =>
                            $item->note,

                            'reviewed' =>
                            $reviewed,
                        ];
                    })
                    ->values();
            }

            /*
        |--------------------------------------------------------------------------
        | RESPONSE DATA
        |--------------------------------------------------------------------------
        */

            $data = [

                /*
            |--------------------------------------------------------------------------
            | ORDER
            |--------------------------------------------------------------------------
            */

                'id' =>
                $order->id,

                'order_number' =>
                $order->order_number,

                'status' =>
                $order->status,
                'payment_method' => $order->payment_method,
                'status_label' =>
                ucfirst(
                    str_replace(
                        '_',
                        ' ',
                        $order->status
                    )
                ),

                'created_date' =>
                $order->created_at
                    ? $order->created_at->format('d M Y')
                    : null,

                'created_time' =>
                $order->created_at
                    ? $order->created_at->format('h:i A')
                    : null,

                /*
            |--------------------------------------------------------------------------
            | CANCEL DETAILS
            |--------------------------------------------------------------------------
            */

                'cancelled' =>
                $isCancelled,

                'cancelled_at' =>
                $order->cancelled_at
                    ? $order->cancelled_at->format('d M Y h:i A')
                    : null,

                'cancelled_reason' =>
                $order->cancelled_reason,

                /*
            |--------------------------------------------------------------------------
            | SUMMARY
            |--------------------------------------------------------------------------
            */

                'summary' => [

                    'title' =>
                    $order->items->first()?->product_name,

                    'items_count' =>
                    $order->items->count(),

                    'total_amount' =>
                    $order->total_amount,
                ],

                /*
            |--------------------------------------------------------------------------
            | DELIVERY AGENT
            |--------------------------------------------------------------------------
            */

                'delivery_agent' => $agent ? [

                    'id' =>
                    $agent->id,

                    'name' =>
                    $agent->name,

                    'phone' =>
                    $agent->phone,

                    'email' =>
                    $agent->email,

                    'profile_image' =>
                    $agent->profile_image_url,

                    'vehicle_number' =>
                    $agent->vehicle_number,

                    'is_active' =>
                    (bool) $agent->is_active,

                    'is_available' =>
                    (bool) $agent->is_available,

                    'current_latitude' =>
                    $agent->current_latitude,

                    'current_longitude' =>
                    $agent->current_longitude,

                ] : null,

                /*
            |--------------------------------------------------------------------------
            | TRACKING
            |--------------------------------------------------------------------------
            */

                'tracking' =>
                $tracking,

                /*
            |--------------------------------------------------------------------------
            | ITEMS
            |--------------------------------------------------------------------------
            */

                'items' =>
                $formattedItems,

                /*
            |--------------------------------------------------------------------------
            | DELIVERY ADDRESS
            |--------------------------------------------------------------------------
            */

                'delivery_address' => [

                    'name' =>
                    $address?->name,

                    'phone' =>
                    $address?->phone,

                    'address' =>
                    $address?->address,

                    'landmark' =>
                    $address?->landmark,

                    'city' =>
                    $address?->city,

                    'state' =>
                    $address?->state,

                    'pincode' =>
                    $address?->pincode,

                ],

                /*
            |--------------------------------------------------------------------------
            | BILL SUMMARY
            |--------------------------------------------------------------------------
            */

                'bill_summary' => [

                    'subtotal' =>
                    $order->subtotal,

                    'delivery_charge' =>
                    $order->delivery_charge,

                    'discount' =>
                    $order->discount_amount,

                    'tax' =>
                    $order->tax_amount,

                    'grand_total' =>
                    $order->total_amount,

                ]
            ];

            /*
        |--------------------------------------------------------------------------
        | SUCCESS RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'success' => true,

                'data' => $data

            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {

            return response()->json([

                'success' => false,

                'message' => 'Order not found'

            ], 404);
        } catch (\Exception $e) {

            return response()->json([

                'success' => false,

                'message' => $e->getMessage()

            ], 500);
        }
    }
    public function store(Request $request)
    {
        try {
            $orderItem = OrderItem::where('order_id', $request->order_id)
                ->where('product_id', $request->product_id)
                ->first();

            // if (!$orderItem) {
            //     return response()->json([
            //         'success' => false,
            //         'message' => 'This product was not purchased in the selected order.'
            //     ], 422);
            // }

            $exists = Review::where('order_id', $request->order_id)
                ->where('product_id', $request->product_id)
                ->where('user_id', auth()->id())
                ->exists();

            if ($exists) {
                return response()->json([
                    'success' => false,
                    'message' => 'You have already reviewed this product.'
                ], 422);
            }
            $request->validate([
                'order_id' => 'nullable|exists:orders,id',
                'product_id' => 'required|exists:products,id',
                'rating' => 'required|integer|min:1|max:5',
                'review' => 'nullable|string|max:500',
                'likes' => 'nullable|array',
                'likes.*' => 'string|max:100',
                'photos.*' => 'image|mimes:jpg,jpeg,png,webp|max:4096'
            ]);

            $alreadyReviewed = Review::where(
                'product_id',
                $request->product_id
            )
                ->where('user_id', auth()->id())
                ->exists();

            if ($alreadyReviewed) {

                return response()->json([
                    'success' => false,
                    'message' => 'Already reviewed'
                ]);
            }

            $review = Review::create([
                'order_id'   => $request->order_id,
                'product_id' => $request->product_id,
                'user_id'    => auth()->id(),
                'rating'     => $request->rating,
                'review'     => $request->review,
                'likes'      => $request->likes,
            ]);
            if ($request->hasFile('photos')) {

                foreach ($request->file('photos') as $photo) {

                    $path = $photo->store(
                        'review-images',
                        'public'
                    );

                    ReviewImage::create([
                        'review_id' => $review->id,
                        'image' => $path
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Review submitted successfully'
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function cancelOrder(Request $request)
    {
        $request->validate([
            'order_id' => 'required|exists:orders,id',
            'reason' => 'nullable|string|max:500'
        ]);

        $user = auth()->user();

        $order = Order::where('id', $request->order_id)
            ->where('user_id', $user->id)
            ->first();

        if (!$order) {
            return response()->json([
                'status' => false,
                'message' => 'Order not found'
            ], 404);
        }

        if ($order->status == 'cancelled') {
            return response()->json([
                'status' => false,
                'message' => 'Order already cancelled'
            ], 422);
        }

        if (!in_array($order->status, ['pending', 'confirmed'])) {
            return response()->json([
                'status' => false,
                'message' => 'Order cannot be cancelled at this stage'
            ], 422);
        }

        DB::beginTransaction();

        try {

            $order->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_reason' => $request->reason
            ]);

            /*
        |--------------------------------------------------------------------------
        | Refund Handling
        |--------------------------------------------------------------------------
        */

            if (
                $order->payment_method == 'online' &&
                $order->payment_status == 'paid'
            ) {

                $order->update([
                    'payment_status' => 'refund_pending'
                ]);

                // Optional:
                // Create refund request record
                // Trigger Razorpay refund API
            }
            // Admin
            app(NotificationService::class)->sendToAdmins(
                'order_cancelled',
                'Order Cancelled',
                'Order #' . $order->order_number . ' was cancelled by customer.',
                $order->id,
                'order'
            );


            // Customer
            app(NotificationService::class)->send(
                $order->user_id,
                'customer',
                'general',
                'Order Cancelled',
                'Your order #' . $order->order_number . ' has been cancelled.',
                $order->id,
                'order'
            );

            if ($order->delivery_agent_id) {

                app(NotificationService::class)->send(
                    $order->delivery_agent_id,
                    'driver',
                    'general',
                    'Order Cancelled',
                    'Assigned order #' . $order->order_number . ' has been cancelled.',
                    $order->id,
                    'order'
                );
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Order cancelled successfully'
            ]);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    //       public function invoice(Order $order)
    //     {
    //         // if ($order->user_id != auth()->id()) {
    //         //     return response()->json([
    //         //         'success' => false,
    //         //         'message' => 'Unauthorized'
    //         //     ], 403);
    //         // }

    //         $order->load([
    //             'items',
    //             'user',
    //             'address',
    //             'slot',
    //             'payment'
    //         ]);
    // return view( 'invoice.order',
    //             compact('order'));
    //         $pdf = Pdf::loadView(
    //             'invoice.order',
    //             compact('order')
    //         )->setPaper('A4');

    //         return $pdf->download(
    //             'Invoice_'.$order->order_number.'.pdf'
    //         );
    //     }



    public function invoice(Order $order)
    {


        $order->load([
            'items',
            'user',
            'address',
            'slot',
            'deliveryAgent',
            'payment'
        ]);

        $settings = WebSetting::first();
        // return view( 'invoice.order',
        //             compact('order'));
        $pdf = Pdf::loadView(
            'invoice.order',
            compact('order', 'settings')
        );

        return $pdf->download(
            'Invoice_' . $order->order_number . '.pdf'
        );
    }

    private function calculateDistance($lat1, $lon1, $lat2, $lon2)
    {
        $earthRadius = 6371;

        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a =
            sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) *
            cos(deg2rad($lat2)) *
            sin($dLon / 2) *
            sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }



    public function trackOrder(Order $order)
    {
        if (!$order->delivery_agent_id) {
            return response()->json([
                'status' => false,
                'message' => 'Delivery agent not assigned'
            ]);
        }

        $location = DeliveryAgentLocation::where(
            'delivery_agent_id',
            $order->delivery_agent_id
        )
            ->latest()
            ->first();

        return response()->json([
            'status' => true,
            'data' => [
                'order_id' => $order->id,
                'delivery_agent_id' => $order->delivery_agent_id,
                'latitude' => $location?->latitude,
                'longitude' => $location?->longitude,
                'updated_at' => $location?->created_at,
                'customer_latitude' => $order->address?->latitude,
                'customer_longitude' => $order->address?->longitude
            ]
        ]);
    }
    public function updatePayment(Request $request, Order $order)
    {
        $request->validate([
            'payment_method' => 'required|in:cash,upi,card,online',
            'amount' => 'required|numeric|min:0.01',
            'remarks' => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();

        try {

            /*
        |--------------------------------------------------------------------------
        | Get / Create Payment
        |--------------------------------------------------------------------------
        */

            $payment = Payment::firstOrCreate(
                ['order_id' => $order->id],
                [
                    'gateway' => null,
                    'payment_method' => $order->payment_method,
                    'amount' => $order->total_amount,
                    'paid_amount' => 0,
                    'balance_amount' => $order->total_amount,
                    'status' => 'pending',
                ]
            );

            /*
        |--------------------------------------------------------------------------
        | Lock Payment Row
        |--------------------------------------------------------------------------
        */

            $payment = Payment::where('id', $payment->id)
                ->lockForUpdate()
                ->first();

            /*
        |--------------------------------------------------------------------------
        | Recalculate Current Paid / Balance
        |--------------------------------------------------------------------------
        */

            $alreadyPaid = PaymentTransaction::where(
                'payment_id',
                $payment->id
            )
                ->where('status', 'paid')
                ->sum('amount');

            $alreadyPaid = round($alreadyPaid, 2);

            $currentBalance = max(
                0,
                round($order->total_amount - $alreadyPaid, 2)
            );

            /*
        |--------------------------------------------------------------------------
        | Already Fully Paid
        |--------------------------------------------------------------------------
        */

            if ($currentBalance <= 0) {

                return response()->json([
                    'status' => false,
                    'message' => 'This order is already fully paid.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Collection Amount
        |--------------------------------------------------------------------------
        */

            $collectAmount = round($request->amount, 2);

            if ($collectAmount > $currentBalance) {

                return response()->json([
                    'status' => false,
                    'message' => 'Collected amount cannot exceed balance amount.',
                    'balance_amount' => $currentBalance
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Gateway
        |--------------------------------------------------------------------------
        */

            $gateway = match ($request->payment_method) {
                'cash' => 'cash',
                'upi' => 'upi',
                'card' => 'card',
                'online' => 'razorpay',
                default => 'manual',
            };

            /*
        |--------------------------------------------------------------------------
        | Create Payment Transaction
        |--------------------------------------------------------------------------
        */

            $transaction = PaymentTransaction::create([
                'payment_id' => $payment->id,

                'payment_method' => $request->payment_method,

                'gateway' => $gateway,

                'transaction_id' => null,

                'amount' => $collectAmount,

                'status' => 'paid',

                'remarks' => $request->remarks,

                'received_by' => auth()->id(),

                'received_at' => now(),

                'response' => null,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Calculate New Paid / Balance
        |--------------------------------------------------------------------------
        */

            $paid = PaymentTransaction::where(
                'payment_id',
                $payment->id
            )
                ->where('status', 'paid')
                ->sum('amount');

            $paid = round($paid, 2);

            $balance = max(
                0,
                round($order->total_amount - $paid, 2)
            );

            $status = $balance <= 0
                ? 'paid'
                : 'partial';

            /*
        |--------------------------------------------------------------------------
        | Update Payment
        |--------------------------------------------------------------------------
        */

            $payment->update([
                'gateway' => $gateway,

                'payment_method' => $request->payment_method,

                'paid_amount' => $paid,

                'balance_amount' => $balance,

                'status' => $status,

                'paid_at' => $balance <= 0
                    ? now()
                    : null,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Update Order Payment Status
        |--------------------------------------------------------------------------
        */

            $order->update([
                'payment_status' => $status
            ]);

            /*
        |--------------------------------------------------------------------------
        | FULL PAYMENT = DELIVERED
        |--------------------------------------------------------------------------
        |
        | When the complete order amount has been collected,
        | automatically mark the order as delivered.
        |
        */

            if ($balance <= 0) {

                /*
            |--------------------------------------------------------------------------
            | Update Order Status
            |--------------------------------------------------------------------------
            */

                $order->update([
                    'status' => 'delivered',
                    'delivered_at' => $order->delivered_at ?? now(),
                ]);

                /*
            |--------------------------------------------------------------------------
            | Order Status History
            |--------------------------------------------------------------------------
            */

                OrderStatusHistory::create([
                    'order_id' => $order->id,

                    'status' => 'delivered',

                    'remarks' => 'Order automatically marked as delivered after full payment was received.',

                    'updated_by_admin_id' => auth()->id(),
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => true,

                'message' => $balance <= 0
                    ? 'Payment collected successfully. Order marked as delivered.'
                    : 'Payment collected successfully.',

                'data' => [
                    'payment_id' => $payment->id,

                    'transaction_id' => $transaction->id,

                    'order_id' => $order->id,

                    'order_number' => $order->order_number,

                    'total_amount' => round($order->total_amount, 2),

                    'paid_amount' => $paid,

                    'balance_amount' => $balance,

                    'payment_method' => $request->payment_method,

                    'payment_status' => $status,

                    'order_status' => $order->status,
                ]
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            \Log::error('Update Payment Error', [
                'order_id' => $order->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], 500);
        }
    }


    public function updatePaymentold(Request $request, Order $order)
    {
        $request->validate([
            'payment_method' => 'required|in:cash,upi,card,online',
            'amount' => 'required|numeric|min:0.01',
            'remarks' => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();

        try {

            /*
        |--------------------------------------------------------------------------
        | Get / Create Payment
        |--------------------------------------------------------------------------
        */

            $payment = Payment::firstOrCreate(
                ['order_id' => $order->id],
                [
                    'gateway' => null,
                    'payment_method' => $order->payment_method,
                    'amount' => $order->total_amount,
                    'paid_amount' => 0,
                    'balance_amount' => $order->total_amount,
                    'status' => 'pending',
                ]
            );

            /*
        |--------------------------------------------------------------------------
        | Lock Payment Row
        |--------------------------------------------------------------------------
        */

            $payment = Payment::where('id', $payment->id)
                ->lockForUpdate()
                ->first();

            /*
        |--------------------------------------------------------------------------
        | Recalculate Current Paid / Balance
        |--------------------------------------------------------------------------
        |
        | This is important for old payment records where
        | balance_amount was incorrectly saved as 0.
        |
        */

            $alreadyPaid = PaymentTransaction::where(
                'payment_id',
                $payment->id
            )
                ->where('status', 'paid')
                ->sum('amount');

            $alreadyPaid = round($alreadyPaid, 2);

            $currentBalance = max(
                0,
                round($order->total_amount - $alreadyPaid, 2)
            );

            /*
        |--------------------------------------------------------------------------
        | Already Fully Paid
        |--------------------------------------------------------------------------
        */

            if ($currentBalance <= 0) {

                return response()->json([
                    'status' => false,
                    'message' => 'This order is already fully paid.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Validate Collection Amount
        |--------------------------------------------------------------------------
        */

            $collectAmount = round($request->amount, 2);

            if ($collectAmount > $currentBalance) {

                return response()->json([
                    'status' => false,
                    'message' => 'Collected amount cannot exceed balance amount.',
                    'balance_amount' => $currentBalance
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Gateway
        |--------------------------------------------------------------------------
        */

            $gateway = match ($request->payment_method) {
                'cash' => 'cash',
                'upi' => 'upi',
                'card' => 'card',
                'online' => 'razorpay',
                default => 'manual',
            };

            /*
        |--------------------------------------------------------------------------
        | Create Payment Transaction
        |--------------------------------------------------------------------------
        */

            $transaction = PaymentTransaction::create([
                'payment_id' => $payment->id,

                'payment_method' => $request->payment_method,

                'gateway' => $gateway,

                'transaction_id' => null,

                'amount' => $collectAmount,

                'status' => 'paid',

                'remarks' => $request->remarks,

                'received_by' => auth()->id(),

                'received_at' => now(),

                'response' => null,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Calculate New Paid / Balance
        |--------------------------------------------------------------------------
        */

            $paid = PaymentTransaction::where(
                'payment_id',
                $payment->id
            )
                ->where('status', 'paid')
                ->sum('amount');

            $paid = round($paid, 2);

            $balance = max(
                0,
                round($order->total_amount - $paid, 2)
            );

            $status = $balance <= 0
                ? 'paid'
                : 'partial';

            /*
        |--------------------------------------------------------------------------
        | Update Payment
        |--------------------------------------------------------------------------
        */

            $payment->update([
                'gateway' => $gateway,

                'payment_method' => $request->payment_method,

                'paid_amount' => $paid,

                'balance_amount' => $balance,

                'status' => $status,

                'paid_at' => $balance <= 0
                    ? now()
                    : null,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Update Order
        |--------------------------------------------------------------------------
        */

            $order->update([
                'payment_status' => $status
            ]);

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Payment collected successfully.',

                'data' => [
                    'payment_id' => $payment->id,
                    'transaction_id' => $transaction->id,

                    'order_id' => $order->id,
                    'order_number' => $order->order_number,

                    'total_amount' => round($order->total_amount, 2),

                    'paid_amount' => $paid,

                    'balance_amount' => $balance,

                    'payment_method' => $request->payment_method,

                    'payment_status' => $status
                ]
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            \Log::error('Update Payment Error', [
                'order_id' => $order->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], 500);
        }
    }

    public function paymentQr(Order $order)
    {
        $setting = WebSetting::first();

        if (!$setting || !$setting->upi_qr_image) {
            return response()->json([
                'status' => false,
                'message' => 'UPI QR not configured.'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data' => [
                'order_id' => $order->id,
                'amount' => $order->payment?->balance_amount ?? $order->total_amount,
                'upi_name' => $setting->upi_name,
                'upi_id' => $setting->upi_id,
                'qr_image' => asset('storage/' . $setting->upi_qr_image)
            ]
        ]);
    }


    /**
     * Reduce product variant stock from the order's delivery zone.
     *
     * This method:
     * - Locks zone inventory row
     * - Checks available stock
     * - Reduces zone stock
     * - Recalculates total variant stock
     * - Updates ProductVariant stock/status
     */


    public function reduceOrderStock(Order $order): void
    {
        DB::transaction(function () use ($order) {

            /*
        |--------------------------------------------------------------------------
        | 1. GET ORDER ITEMS
        |--------------------------------------------------------------------------
        */

            $orderItems = $order->items()->get();

            if ($orderItems->isEmpty()) {
                throw new \Exception('Order has no items.');
            }

            /*
        |--------------------------------------------------------------------------
        | 2. DELIVERY ZONE
        |--------------------------------------------------------------------------
        */

            $zoneId = $order->delivery_zone_id;

            if (!$zoneId) {
                throw new \Exception(
                    'Delivery zone not found for this order.'
                );
            }

            /*
        |--------------------------------------------------------------------------
        | 3. PROCESS EACH ORDER ITEM
        |--------------------------------------------------------------------------
        */

            foreach ($orderItems as $orderItem) {

                $variantId = $orderItem->weight_variant_id;
                $productId = $orderItem->product_id;
                $quantity = (int) $orderItem->quantity;

                if (!$variantId) {
                    throw new \Exception(
                        'Product variant not found for order item ID '
                            . $orderItem->id
                    );
                }

                if ($quantity <= 0) {
                    throw new \Exception(
                        'Invalid quantity for order item ID '
                            . $orderItem->id
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | 4. LOCK THE ORDERED ZONE INVENTORY
            |--------------------------------------------------------------------------
            | Only deduct stock from the zone assigned to this order.
            | Exclude soft-deleted inventory records.
            */

                $inventory = ZoneInventory::where(
                    'delivery_zone_id',
                    $zoneId
                )
                    ->where('product_id', $productId)
                    ->where('product_variant_id', $variantId)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if (!$inventory) {
                    throw new \Exception(
                        'Inventory not found for product ID '
                            . $productId
                            . ', variant ID '
                            . $variantId
                            . ', delivery zone ID '
                            . $zoneId
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | 5. CHECK ZONE STOCK
            |--------------------------------------------------------------------------
            */

                $currentStock = (int) $inventory->stock;

                if ($currentStock < $quantity) {
                    throw new \Exception(
                        'Insufficient stock for '
                            . ($orderItem->product_name ?? 'Product')
                            . ' ('
                            . ($orderItem->weight_label ?? 'Variant')
                            . '). Available stock: '
                            . $currentStock
                            . ', requested: '
                            . $quantity
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | 6. REDUCE ZONE INVENTORY STOCK
            |--------------------------------------------------------------------------
            */

                $newZoneStock = $currentStock - $quantity;

                $newZoneStockStatus = $newZoneStock > 0
                    ? 'in_stock'
                    : 'out_of_stock';

                $inventory->stock = $newZoneStock;
                $inventory->stock_status = $newZoneStockStatus;
                $inventory->save();
                // Record stock reduction for this order.
                InventoryLog::create([
                    'delivery_zone_id' => $zoneId,
                    'product_id' => $productId,
                    'product_variant_id' => $variantId,

                    'action' => 'stock_reduced',
                    'quantity' => $quantity,
                    'previous_stock' => $currentStock,
                    'new_stock' => $newZoneStock,

                    'reference_type' => 'order',
                    'reference_id' => $order->id,
                    'performed_by' => auth('admin-api')->id(),
                    'note' => 'Stock reduced for order #' . $order->id,
                ]);
                /*
            |--------------------------------------------------------------------------
            | 7. FIND AND LOCK PRODUCT VARIANT
            |--------------------------------------------------------------------------
            */

                $variant = ProductVariant::where('id', $variantId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();

                if (!$variant) {
                    throw new \Exception(
                        'Product variant not found: ' . $variantId
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | 8. RECALCULATE TOTAL STOCK ACROSS ALL ACTIVE ZONES
            |--------------------------------------------------------------------------
            | Exclude soft-deleted inventory records.
            */

                $totalStock = (int) ZoneInventory::where(
                    'product_variant_id',
                    $variantId
                )
                    ->where('product_id', $productId)
                    ->whereNull('deleted_at')
                    ->sum('stock');

                /*
            |--------------------------------------------------------------------------
            | 9. UPDATE GLOBAL VARIANT STOCK
            |--------------------------------------------------------------------------
            */

                $variant->stock = $totalStock;

                if ($totalStock > 0) {
                    $variant->stock_status = 'in_stock';
                    $variant->is_available = true;
                } else {
                    $variant->stock_status = 'out_of_stock';
                    $variant->is_available = false;
                }

                $variant->save();

                /*
            |--------------------------------------------------------------------------
            | 10. STOCK NOTIFICATION
            |--------------------------------------------------------------------------
            */

                $this->sendStockNotification(
                    $inventory,
                    $orderItem,
                    $currentStock,
                    $newZoneStock
                );
            }
        }, 3);
    }
    // public function reduceOrderStock(Order $order): void
    // {
    //     /*
    // |--------------------------------------------------------------------------
    // | Get order items
    // |--------------------------------------------------------------------------
    // */

    //     $orderItems = $order->items()->get();

    //     if ($orderItems->isEmpty()) {
    //         throw new \Exception(
    //             'Order has no items.'
    //         );
    //     }


    //     /*
    // |--------------------------------------------------------------------------
    // | Delivery zone
    // |--------------------------------------------------------------------------
    // */

    //     $zoneId = $order->delivery_zone_id;

    //     if (!$zoneId) {
    //         throw new \Exception(
    //             'Delivery zone not found for this order.'
    //         );
    //     }


    //     /*
    // |--------------------------------------------------------------------------
    // | Process every order item
    // |--------------------------------------------------------------------------
    // */

    //     foreach ($orderItems as $orderItem) {

    //         /*
    //     |--------------------------------------------------------------------------
    //     | Product variant
    //     |--------------------------------------------------------------------------
    //     */

    //         $variantId =
    //             $orderItem->weight_variant_id;

    //         if (!$variantId) {
    //             throw new \Exception(
    //                 'Product variant not found for order item ID ' .
    //                     $orderItem->id
    //             );
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Quantity ordered
    //     |--------------------------------------------------------------------------
    //     */

    //         $quantity =
    //             (int) $orderItem->quantity;

    //         if ($quantity <= 0) {
    //             throw new \Exception(
    //                 'Invalid quantity for order item ID ' .
    //                     $orderItem->id
    //             );
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Lock zone inventory
    //     |--------------------------------------------------------------------------
    //     |
    //     | IMPORTANT:
    //     |
    //     | lockForUpdate() prevents two simultaneous orders
    //     | from reducing the same stock incorrectly.
    //     |
    //     */

    //         $inventory = ZoneInventory::withTrashed()->where(
    //             'delivery_zone_id',
    //             $zoneId
    //         )
    //             ->where(
    //                 'product_id',
    //                 $orderItem->product_id
    //             )
    //             ->where(
    //                 'product_variant_id',
    //                 $variantId
    //             )
    //             ->lockForUpdate()
    //             ->first();


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Inventory record not found
    //     |--------------------------------------------------------------------------
    //     */

    //         if (!$inventory) {

    //             throw new \Exception(
    //                 'Inventory not found for ' .
    //                     'product ID ' .
    //                     $orderItem->product_id .
    //                     ', variant ID ' .
    //                     $variantId .
    //                     ', delivery zone ID ' .
    //                     $zoneId
    //             );
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Current stock
    //     |--------------------------------------------------------------------------
    //     */

    //         $currentStock =
    //             (int) $inventory->stock;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Check available stock
    //     |--------------------------------------------------------------------------
    //     */

    //         if (
    //             $currentStock <
    //             $quantity
    //         ) {

    //             throw new \Exception(
    //                 'Insufficient stock for ' .
    //                     $orderItem->product_name .
    //                     ' (' .
    //                     ($orderItem->weight_label ?? 'Variant') .
    //                     '). ' .
    //                     'Available stock: ' .
    //                     $currentStock .
    //                     ', requested: ' .
    //                     $quantity
    //             );
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Reduce zone stock
    //     |--------------------------------------------------------------------------
    //     */

    //         $newZoneStock =
    //             $currentStock -
    //             $quantity;


    //         $inventory->update([
    //             'stock' => $newZoneStock
    //         ]);

    //         $this->sendStockNotification(
    //             $inventory,
    //             $orderItem,
    //             $currentStock,
    //             $newZoneStock
    //         );
    //         /*
    //     |--------------------------------------------------------------------------
    //     | Recalculate total stock for this variant
    //     |--------------------------------------------------------------------------
    //     |
    //     | ProductVariant.stock represents the sum of stock
    //     | across all delivery zones.
    //     |
    //     */

    //         $totalStock =
    //             ZoneInventory::where(
    //                 'product_variant_id',
    //                 $variantId
    //             )->sum('stock');


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Find variant
    //     |--------------------------------------------------------------------------
    //     */

    //         $variant =
    //             ProductVariant::find(
    //                 $variantId
    //             );


    //         if (!$variant) {

    //             throw new \Exception(
    //                 'Product variant not found: ' .
    //                     $variantId
    //             );
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Update variant total stock
    //     |--------------------------------------------------------------------------
    //     */

    //         $variant->stock =
    //             (int) $totalStock;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | Update stock status
    //     |--------------------------------------------------------------------------
    //     |
    //     | If total stock becomes zero:
    //     |
    //     |     in_stock -> out_of_stock
    //     |
    //     | Otherwise:
    //     |
    //     |     out_of_stock -> in_stock
    //     |
    //     */

    //         if ($totalStock <= 0) {

    //             $variant->stock_status =
    //                 'out_of_stock';

    //             $variant->is_available =
    //                 false;
    //         } else {

    //             $variant->stock_status =
    //                 'in_stock';

    //             $variant->is_available =
    //                 true;
    //         }


    //         $variant->save();
    //     }
    // }
    private function sendStockNotification(
        ZoneInventory $inventory,
        OrderItem $orderItem,
        int $oldStock,
        int $newStock
    ): void {

        \Log::info('STOCK NOTIFICATION CHECK', [
            'order_item_id' => $orderItem->id,
            'product_id' => $inventory->product_id,
            'variant_id' => $inventory->product_variant_id,
            'zone_id' => $inventory->delivery_zone_id,
            'old_stock' => $oldStock,
            'new_stock' => $newStock,
        ]);


        /*
    |--------------------------------------------------------------------------
    | OUT OF STOCK
    |--------------------------------------------------------------------------
    */

        if ($newStock <= 0) {

            \Log::info('STOCK OUT NOTIFICATION TRIGGERED', [
                'product_id' => $inventory->product_id,
                'variant_id' => $inventory->product_variant_id,
                'zone_id' => $inventory->delivery_zone_id,
            ]);

            app(NotificationService::class)->sendToAdmins(
                'stock_out',
                'Product Out of Stock',
                $orderItem->product_name .
                    ' (' .
                    ($orderItem->weight_label ?? 'Variant') .
                    ') is now out of stock in store.',
                $inventory->product_id,
                'product',
                [
                    'product_id' => (string) $inventory->product_id,
                    'product_variant_id' => (string) $inventory->product_variant_id,
                    'delivery_zone_id' => (string) $inventory->delivery_zone_id,
                    'old_stock' => (string) $oldStock,
                    'new_stock' => (string) $newStock,
                ],
                $inventory->delivery_zone_id,
                false
            );

            return;
        }


        /*
    |--------------------------------------------------------------------------
    | LOW STOCK
    |--------------------------------------------------------------------------
    |
    | Any stock between 1 and 5 should create low_stock notification.
    |
    */

        if ($newStock >= 1 && $newStock <= 5) {

            \Log::info('LOW STOCK NOTIFICATION TRIGGERED', [
                'product_id' => $inventory->product_id,
                'variant_id' => $inventory->product_variant_id,
                'zone_id' => $inventory->delivery_zone_id,
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
            ]);

            app(NotificationService::class)->sendToAdmins(
                'low_stock',
                'Low Stock Alert',
                $orderItem->product_name .
                    ' (' .
                    ($orderItem->weight_label ?? 'Variant') .
                    ') has only ' .
                    $newStock .
                    ' item(s) left in stock.',
                $inventory->product_id,
                'product',
                [
                    'product_id' => (string) $inventory->product_id,
                    'product_variant_id' => (string) $inventory->product_variant_id,
                    'delivery_zone_id' => (string) $inventory->delivery_zone_id,
                    'old_stock' => (string) $oldStock,
                    'new_stock' => (string) $newStock,
                ],
                $inventory->delivery_zone_id,
                true
            );

            return;
        }
    }
    private function getGoogleDrivingDistance(
        float $originLat,
        float $originLng,
        float $destinationLat,
        float $destinationLng,
        string $apiKey
    ): ?float {
        try {

            /*
        |--------------------------------------------------------------------------
        | ORIGIN
        |--------------------------------------------------------------------------
        */

            $origin =
                $originLat . ',' . $originLng;

            /*
        |--------------------------------------------------------------------------
        | DESTINATION
        |--------------------------------------------------------------------------
        */

            $destination =
                $destinationLat . ',' . $destinationLng;

            /*
        |--------------------------------------------------------------------------
        | GOOGLE DIRECTIONS API
        |--------------------------------------------------------------------------
        */

            $response = \Illuminate\Support\Facades\Http
                ::timeout(20)
                ->get(
                    'https://maps.googleapis.com/maps/api/directions/json',
                    [
                        'origin' => $origin,
                        'destination' => $destination,
                        'mode' => 'driving',
                        'units' => 'metric',
                        'key' => trim($apiKey),
                    ]
                );

            /*
        |--------------------------------------------------------------------------
        | GOOGLE RESPONSE
        |--------------------------------------------------------------------------
        */

            $data = $response->json();

            /*
        |--------------------------------------------------------------------------
        | LOG FOR DEBUGGING
        |--------------------------------------------------------------------------
        */

            \Illuminate\Support\Facades\Log::info(
                'GOOGLE DRIVING DISTANCE',
                [
                    'http_status' =>
                    $response->status(),

                    'google_status' =>
                    $data['status'] ?? null,

                    'error_message' =>
                    $data['error_message'] ?? null,

                    'origin' =>
                    $origin,

                    'destination' =>
                    $destination,
                ]
            );

            /*
        |--------------------------------------------------------------------------
        | HTTP FAILURE
        |--------------------------------------------------------------------------
        */

            if (!$response->successful()) {

                return null;
            }

            /*
        |--------------------------------------------------------------------------
        | GOOGLE API FAILURE
        |--------------------------------------------------------------------------
        */

            if (
                ($data['status'] ?? null) !== 'OK'
            ) {

                \Illuminate\Support\Facades\Log::error(
                    'Google Directions API failed.',
                    [
                        'status' =>
                        $data['status'] ?? null,

                        'error_message' =>
                        $data['error_message'] ?? null,

                        'response' =>
                        $data,
                    ]
                );

                return null;
            }

            /*
        |--------------------------------------------------------------------------
        | ROUTE CHECK
        |--------------------------------------------------------------------------
        */

            if (
                empty($data['routes']) ||
                empty($data['routes'][0]['legs'])
            ) {

                return null;
            }

            /*
        |--------------------------------------------------------------------------
        | CALCULATE TOTAL ROAD DISTANCE
        |--------------------------------------------------------------------------
        |
        | A route can contain multiple legs.
        | Add all legs together.
        |
        */

            $totalMeters = 0;

            foreach (
                $data['routes'][0]['legs']
                as $leg
            ) {

                if (
                    isset(
                        $leg['distance']['value']
                    )
                ) {

                    $totalMeters +=
                        (float) $leg['distance']['value'];
                }
            }

            /*
        |--------------------------------------------------------------------------
        | NO DISTANCE
        |--------------------------------------------------------------------------
        */

            if ($totalMeters <= 0) {

                return null;
            }

            /*
        |--------------------------------------------------------------------------
        | METERS → KM
        |--------------------------------------------------------------------------
        */

            $totalKm =
                $totalMeters / 1000;

            return round(
                $totalKm,
                2
            );
        } catch (\Throwable $e) {

            \Illuminate\Support\Facades\Log::error(
                'Google driving distance exception.',
                [
                    'origin_lat' =>
                    $originLat,

                    'origin_lng' =>
                    $originLng,

                    'destination_lat' =>
                    $destinationLat,

                    'destination_lng' =>
                    $destinationLng,

                    'error' =>
                    $e->getMessage(),

                    'file' =>
                    $e->getFile(),

                    'line' =>
                    $e->getLine(),
                ]
            );

            return null;
        }
    }

    /**
     * Validate cart stock for a delivery zone.
     *
     * Returns null when all cart items are valid.
     * Returns an error array when any item fails validation.
     */
    private function validateCartStock($cart, $zoneId, $lock = false)
    {
        foreach ($cart->items as $item) {
            $product = $item->product;

            if (!$product) {
                return [
                    'code' => 'PRODUCT_UNAVAILABLE',
                    'message' => 'A product in your cart is no longer available.',
                ];
            }

            $variantQuery = ProductVariant::where('id', $item->weight_variant_id)
                ->where('product_id', $item->product_id);

            if ($lock) {
                $variantQuery->lockForUpdate();
            }

            $variant = $variantQuery->first();

            if (!$variant || !$variant->is_available) {
                return [
                    'code' => 'VARIANT_UNAVAILABLE',
                    'message' => $product->name
                        . ' is currently unavailable. Please update your cart.',
                ];
            }

            $inventoryQuery = $variant->inventories()
                ->where('delivery_zone_id', $zoneId);

            if ($lock) {
                $inventoryQuery->lockForUpdate();
            }

            $inventory = $inventoryQuery->first();

            if (
                !$inventory ||
                $inventory->stock_status === 'out_of_stock' ||
                (int) $inventory->stock <= 0
            ) {
                return [
                    'code' => 'OUT_OF_STOCK',
                    'message' => $product->name
                        . ' is currently out of stock in your delivery location.',
                    'product_id' => $item->product_id,
                    'variant_id' => $item->weight_variant_id,
                    'available_stock' => 0,
                ];
            }

            if (
                $variant->manage_stock &&
                (int) $inventory->stock < (int) $item->quantity
            ) {
                return [
                    'code' => 'INSUFFICIENT_STOCK',
                    'message' => $product->name
                        . ' has only ' . (int) $inventory->stock
                        . ' item(s) available. Please update your cart.',
                    'product_id' => $item->product_id,
                    'variant_id' => $item->weight_variant_id,
                    'requested_quantity' => (int) $item->quantity,
                    'available_stock' => (int) $inventory->stock,
                ];
            }
        }

        return null;
    }
}
