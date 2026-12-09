<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Coupon;
use App\Models\CustomerAddress;
use Carbon\Carbon;
use App\Models\WebSetting;
use Razorpay\Api\Api;
use Illuminate\Support\Str;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\DeliveryAvailabilityService;
use Illuminate\Support\Facades\DB;
use App\Models\ReviewImage;
use App\Models\Review;
use App\Models\DeliveryZone;
use App\Models\DeliverySlot;
use App\Models\Notification;
use App\Services\NotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\DeliveryAgentLocation;
use Illuminate\Validation\ValidationException;
use App\Services\DeliveryZoneService;
use App\Models\ZoneInventory;
use App\Models\DeliveryZoneDistanceRule;

class CartController extends Controller
{
    protected DeliveryZoneService $deliveryZoneService;

    public function __construct(DeliveryZoneService $deliveryZoneService)
    {
        $this->deliveryZoneService = $deliveryZoneService;
    }
    /**
     * Display a listing of the resource.
     */

    /**
     * Store a newly created resource in storage.
     */
    public function add(Request $request)
    {
        $request->validate([
            'product_id'       => 'required|exists:products,id',
            'weight_variant_id' => 'required|exists:product_variants,id',
            'cutting_style_id' => 'nullable|exists:cutting_styles,id',
            'quantity'         => 'required|integer|min:1',
            'size'             => 'nullable|string',
            'note'             => 'nullable|string',
        ]);

        try {

            $user = auth()->user();

            /*
        |--------------------------------------------------------------------------
        | GET CURRENT DEFAULT ADDRESS
        |--------------------------------------------------------------------------
        */

            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            if (!$address) {

                return response()->json([
                    'status' => false,
                    'code'   => 'ADDRESS_REQUIRED',
                    'message' => 'Please select a delivery address before adding products to cart.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | CHECK ADDRESS LOCATION
        |--------------------------------------------------------------------------
        */

            if (
                is_null($address->latitude) ||
                is_null($address->longitude)
            ) {

                return response()->json([
                    'status' => false,
                    'code'   => 'LOCATION_REQUIRED',
                    'message' => 'Please update your delivery address location before adding this product.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | FIND DELIVERY ZONES FOR CUSTOMER LOCATION
        |--------------------------------------------------------------------------
        */

            $availability = app(DeliveryAvailabilityService::class)
                ->check(
                    $address->latitude,
                    $address->longitude
                );

            if (
                !$availability['success'] ||
                empty($availability['zone_ids']) ||
                $availability['zone_ids']->isEmpty()
            ) {

                return response()->json([
                    'status' => false,
                    'code'   => 'DELIVERY_UNAVAILABLE',
                    'message' =>
                    $availability['message']
                        ?? 'Delivery is not available at your selected location.'
                ], 422);
            }

            $availableZoneIds = $availability['zone_ids'];

            /*
        |--------------------------------------------------------------------------
        | GET PRODUCT
        |--------------------------------------------------------------------------
        */

            $product = Product::findOrFail(
                $request->product_id
            );

            /*
        |--------------------------------------------------------------------------
        | GET SELECTED VARIANT
        |--------------------------------------------------------------------------
        */

            $variant = ProductVariant::where('id', $request->weight_variant_id)
                ->where('product_id', $product->id)
                ->first();

            if (!$variant) {

                return response()->json([
                    'status' => false,
                    'code'   => 'INVALID_VARIANT',
                    'message' => 'Selected product variant is not available.'
                ], 422);
            }
            /* 
|--------------------------------------------------------------------------
| CHECK VARIANT AVAILABILITY / ZONE STOCK
|--------------------------------------------------------------------------
*/

            // Get inventory for customer's delivery zones
            $zoneInventory = $variant->inventories()
                ->whereIn(
                    'delivery_zone_id',
                    $availableZoneIds->toArray()
                )
                ->orderByDesc('stock')
                ->first();

            /*
|--------------------------------------------------------------------------
| OUT OF STOCK
|--------------------------------------------------------------------------
*/

            if (
                !$zoneInventory ||
                $zoneInventory->stock_status === 'out_of_stock' ||
                (int) $zoneInventory->stock <= 0
            ) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.'
                ], 422);
            }

            /*
|--------------------------------------------------------------------------
| CHECK VARIANT AVAILABILITY
|--------------------------------------------------------------------------
*/

            if (!$variant->is_available) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'VARIANT_UNAVAILABLE',
                    'message' => 'This product variant is currently unavailable.'
                ], 422);
            }

            /*
|--------------------------------------------------------------------------
| CHECK REQUESTED QUANTITY
|--------------------------------------------------------------------------
*/

            if (
                $variant->manage_stock &&
                $zoneInventory->stock < $request->quantity
            ) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'INSUFFICIENT_STOCK',
                    'message' =>
                    'Only ' . $zoneInventory->stock .
                        ' item(s) are available in your selected delivery location.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | CART
        |--------------------------------------------------------------------------
        */

            $cart = Cart::firstOrCreate(
                [
                    'user_id' => $user->id,
                ],
                [
                    'coupon_id' => null,
                ]
            );

            /*
        |--------------------------------------------------------------------------
        | PRICE
        |--------------------------------------------------------------------------
        */

            $price = $product->sale_price ?: $product->price;

            if ($variant) {
                $price = $variant->price;
            }

            /*
        |--------------------------------------------------------------------------
        | EXISTING CART ITEM
        |--------------------------------------------------------------------------
        */

            $item = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $request->product_id)
                ->where('weight_variant_id', $request->weight_variant_id)
                ->where('cutting_style_id', $request->cutting_style_id)
                ->first();

            if ($item) {

                $newQuantity =
                    $item->quantity + $request->quantity;

                /*
            |--------------------------------------------------------------------------
            | CHECK TOTAL CART QUANTITY AGAINST LOCATION STOCK
            |--------------------------------------------------------------------------
            */

                if (
                    $variant->manage_stock &&
                    $zoneInventory->stock < $newQuantity
                ) {

                    return response()->json([
                        'status' => false,
                        'code'   => 'INSUFFICIENT_STOCK',
                        'message' =>
                        'Only ' . $zoneInventory->stock .
                            ' item(s) are available in your selected delivery location.'
                    ], 422);
                }

                $item->quantity = $newQuantity;

                $item->price = $price;

                $item->save();
            } else {

                CartItem::create([
                    'cart_id'          => $cart->id,
                    'product_id'       => $request->product_id,
                    'weight_variant_id' => $request->weight_variant_id,
                    'cutting_style_id' => $request->cutting_style_id,
                    'quantity'         => $request->quantity,
                    'size'             => $request->size,
                    'price'            => $price,
                    'note'             => $request->note
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Product added to cart'
            ]);
        } catch (\Throwable $e) {

            \Log::error('Cart Add Error', [
                'user_id' => auth()->id(),
                'product_id' => $request->product_id,
                'variant_id' => $request->weight_variant_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to add product to cart.',
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : null
            ], 500);
        }
    }
    /**
     * Display the specified resource.
     */
   
public function listing()
{
    $user = auth()->user();

    /*
    |--------------------------------------------------------------------------
    | GET CART
    |--------------------------------------------------------------------------
    */

    $cart = Cart::with([
        'coupon',
        'items.product.images',
        'items.weightVariant',
        'items.cuttingStyle'
    ])
        ->where('user_id', $user->id)
        ->first();

    /*
    |--------------------------------------------------------------------------
    | EMPTY CART
    |--------------------------------------------------------------------------
    */

    if (!$cart || $cart->items->isEmpty()) {
        return response()->json([
            'status' => true,
            'cart_items' => [],
            'summary' => null,
            'delivery_available' => false,
            'delivery_message' => null,
            'delivery_zone' => null,
            'delivery_distance' => null,
            'delivery_rule' => null,
            'minimum_order_amount' => 0,
            'minimum_order_met' => true,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | WEBSITE SETTINGS
    |--------------------------------------------------------------------------
    */

    $settings = WebSetting::first();

    if (!$settings) {
        return response()->json([
            'status' => false,
            'message' => 'Website settings not configured.'
        ], 500);
    }

    /*
    |--------------------------------------------------------------------------
    | DEFAULT ADDRESS
    |--------------------------------------------------------------------------
    */

    $defaultAddress = CustomerAddress::where('user_id', $user->id)
        ->where('is_default', 1)
        ->first();

    /*
    |--------------------------------------------------------------------------
    | CART ITEMS
    |--------------------------------------------------------------------------
    */

    $items = [];
    $itemTotal = 0;

    foreach ($cart->items as $item) {

        $weightVariant = $item->weightVariant;
        $cuttingStyle = $item->cuttingStyle;

        $subtotal = (float) $item->price * (int) $item->quantity;

        $itemTotal += $subtotal;

        $items[] = [
            'cart_item_id' => $item->id,
            'product_id' => $item->product_id,
            'name' => optional($item->product)->name,
            'slug' => optional($item->product)->slug,
            'image' => optional($item->product)->thumbnail_url,
            'size' => $item->size,

            'weight' => $weightVariant ? [
                'variant_id' => $weightVariant->id,
                'label' => $weightVariant->weight,
                'price' => (float) $weightVariant->price,
            ] : null,

            'cutting_style' => $cuttingStyle ? [
                'id' => $cuttingStyle->id,
                'label' => $cuttingStyle->name,
            ] : null,

            'quantity' => $item->quantity,
            'price' => (float) $item->price,
            'subtotal' => round($subtotal, 2),
            'note' => $item->note,
        ];
    }

    $itemTotal = round($itemTotal, 2);

    /*
    |--------------------------------------------------------------------------
    | DELIVERY VARIABLES
    |--------------------------------------------------------------------------
    */

    $deliveryFee = 0;
    $deliveryDistance = null;
    $deliveryZone = null;
    $deliveryRule = null;
    $deliveryAvailable = false;
    $deliveryMessage = null;
    $minimumOrderAmount = 0;
    $minimumOrderMet = true;
    $deliveryLat = null;
    $deliveryLng = null;

    /*
    |--------------------------------------------------------------------------
    | CHECK DEFAULT ADDRESS
    |--------------------------------------------------------------------------
    */

    if (!$defaultAddress) {

        $deliveryMessage = 'Please add a delivery address.';
        $minimumOrderMet = false;

    } elseif (
        $defaultAddress->latitude === null ||
        $defaultAddress->latitude === '' ||
        $defaultAddress->longitude === null ||
        $defaultAddress->longitude === ''
    ) {

        $deliveryMessage = 'Unable to determine delivery location.';
        $minimumOrderMet = false;

    } else {

        /*
        |--------------------------------------------------------------------------
        | CUSTOMER DELIVERY COORDINATES
        |--------------------------------------------------------------------------
        */

        $deliveryLat = (float) $defaultAddress->latitude;
        $deliveryLng = (float) $defaultAddress->longitude;

        /*
        |--------------------------------------------------------------------------
        | FIND DELIVERY ZONE
        |--------------------------------------------------------------------------
        */

        $result = $this->deliveryZoneService->findZone(
            $deliveryLat,
            $deliveryLng
        );

        if (!$result) {

            $deliveryMessage =
                'Delivery is not available for your location.';

            $minimumOrderMet = false;

        } else {

            $zone = $result['zone'];
            $deliveryZone = $zone;

            /*
            |--------------------------------------------------------------------------
            | GOOGLE MAPS API KEY
            |--------------------------------------------------------------------------
            */

            $googleApiKey = $settings->google_map_api_key ?? null;

            if (!$googleApiKey) {

                $deliveryMessage =
                    'Google Maps API key is not configured.';

                $minimumOrderMet = false;

            } else {

                /*
                |--------------------------------------------------------------------------
                | GOOGLE DRIVING DISTANCE
                |--------------------------------------------------------------------------
                */

                $googleDistance = $this->getGoogleDrivingDistance(
                    $deliveryLat,
                    $deliveryLng,
                    (float) $zone->latitude,
                    (float) $zone->longitude,
                    $googleApiKey
                );

                if ($googleDistance === null) {

                    $deliveryMessage =
                        'Unable to calculate delivery distance. Please try again.';

                    $minimumOrderMet = false;

                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | USE GOOGLE ROAD DISTANCE
                    |--------------------------------------------------------------------------
                    */

                    $deliveryDistance = round(
                        (float) $googleDistance,
                        2
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | FIND DISTANCE RULE
                    |--------------------------------------------------------------------------
                    |
                    | IMPORTANT:
                    | Do not check $zone->max_distance_km here.
                    |
                    | Delivery availability is determined by whether
                    | a matching delivery_zone_distance_rules record exists.
                    |
                    */

                    $deliveryRule = DB::table(
                        'delivery_zone_distance_rules'
                    )
                        ->where('delivery_zone_id', $zone->id)
                        ->where('from_km', '<=', $deliveryDistance)
                        ->where('to_km', '>', $deliveryDistance)
                        ->orderBy('from_km')
                        ->first();

                    /*
                    |--------------------------------------------------------------------------
                    | EXACT END DISTANCE FALLBACK
                    |--------------------------------------------------------------------------
                    */

                    if (!$deliveryRule) {

                        $deliveryRule = DB::table(
                            'delivery_zone_distance_rules'
                        )
                            ->where('delivery_zone_id', $zone->id)
                            ->where('from_km', '<=', $deliveryDistance)
                            ->where('to_km', '>=', $deliveryDistance)
                            ->orderByDesc('to_km')
                            ->first();
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | DISTANCE RULE NOT FOUND
                    |--------------------------------------------------------------------------
                    */

                    if (!$deliveryRule) {

                        $deliveryAvailable = false;
                        $minimumOrderMet = false;

                        $deliveryMessage =
                            'Delivery is not available for this distance.';

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | DELIVERY AVAILABLE
                        |--------------------------------------------------------------------------
                        */

                        $deliveryAvailable = true;

                        /*
                        |--------------------------------------------------------------------------
                        | MINIMUM ORDER AMOUNT
                        |--------------------------------------------------------------------------
                        */

                        $distanceMinimumOrder = (float) (
                            $deliveryRule->minimum_order_amount ?? 0
                        );

                        $globalMinimumOrder = (float) (
                            $settings->minimum_order_amount ?? 0
                        );

                        $minimumOrderAmount = max(
                            $globalMinimumOrder,
                            $distanceMinimumOrder
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | CHECK MINIMUM ORDER
                        |--------------------------------------------------------------------------
                        */

                        if (
                            $minimumOrderAmount > 0 &&
                            $itemTotal < $minimumOrderAmount
                        ) {

                            $minimumOrderMet = false;

                            $remainingAmount = round(
                                $minimumOrderAmount - $itemTotal,
                                2
                            );

                            $deliveryMessage =
                                'Minimum order amount for this delivery distance is ₹' .
                                number_format($minimumOrderAmount, 2) .
                                '. Add ₹' .
                                number_format($remainingAmount, 2) .
                                ' more to continue.';

                        } else {

                            $minimumOrderMet = true;
                            $deliveryMessage = null;
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | DELIVERY CHARGE FROM DISTANCE RULE
                        |--------------------------------------------------------------------------
                        */

                        $deliveryFee = (float) (
                            $deliveryRule->delivery_charge ?? 0
                        );

                        /*
                        |--------------------------------------------------------------------------
                        | FREE DELIVERY
                        |--------------------------------------------------------------------------
                        */

                        $freeDeliveryAbove = null;

                        if (
                            isset($deliveryRule->free_delivery_above) &&
                            $deliveryRule->free_delivery_above !== null
                        ) {

                            $freeDeliveryAbove = (float)
                                $deliveryRule->free_delivery_above;
                        }

                        if ($freeDeliveryAbove === null) {

                            $freeDeliveryAbove = (float) (
                                $settings->free_delivery_above ?? 0
                            );
                        }

                        if (
                            $freeDeliveryAbove > 0 &&
                            $itemTotal >= $freeDeliveryAbove
                        ) {

                            $deliveryFee = 0;
                        }
                    }
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | ROUND DELIVERY FEE
    |--------------------------------------------------------------------------
    */

    $deliveryFee = round($deliveryFee, 2);

    /*
    |--------------------------------------------------------------------------
    | COUPON
    |--------------------------------------------------------------------------
    */

    $discount = 0;
    $couponData = null;

    if ($cart->coupon) {

        $coupon = $cart->coupon;

        $couponValid =
            !$coupon->expires_at ||
            now()->lte($coupon->expires_at);

        if ($couponValid) {

            if ($coupon->discount_type === 'percentage') {

                $discount = (
                    $itemTotal *
                    (float) $coupon->discount_value
                ) / 100;

            } elseif ($coupon->discount_type === 'fixed') {

                $discount = (float) $coupon->discount_value;
            }

            $discount = min($discount, $itemTotal);
            $discount = round($discount, 2);

            $couponData = [
                'coupon_id' => $coupon->id,
                'coupon_code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => $coupon->discount_value,
                'discount_amount' => $discount,
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | TAX
    |--------------------------------------------------------------------------
    */

    $tax = 0;

    $taxableAmount = max(0, $itemTotal - $discount);

    if (($settings->tax_percentage ?? 0) > 0) {

        $tax = (
            $taxableAmount *
            (float) $settings->tax_percentage
        ) / 100;
    }

    $tax = round($tax, 2);

    /*
    |--------------------------------------------------------------------------
    | GRAND TOTAL
    |--------------------------------------------------------------------------
    */

    $grandTotal = round(
        max(
            0,
            $itemTotal + $deliveryFee + $tax - $discount
        ),
        2
    );

    /*
    |--------------------------------------------------------------------------
    | DELIVERY RULE RESPONSE
    |--------------------------------------------------------------------------
    */

    $deliveryRuleResponse = null;

    if ($deliveryRule) {

        $deliveryRuleResponse = [
            'id' => $deliveryRule->id ?? null,
            'from_km' => (float) $deliveryRule->from_km,
            'to_km' => (float) $deliveryRule->to_km,

            'minimum_order_amount' => (float) (
                $deliveryRule->minimum_order_amount ?? 0
            ),

            'delivery_charge' => (float) (
                $deliveryRule->delivery_charge ?? 0
            ),

            'free_delivery_above' =>
                isset($deliveryRule->free_delivery_above)
                    ? (float) $deliveryRule->free_delivery_above
                    : null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'status' => true,

        /*
        |--------------------------------------------------------------------------
        | DELIVERY ADDRESS
        |--------------------------------------------------------------------------
        */

        'deliver_to' => $defaultAddress ? [
            'address_id' => $defaultAddress->id,
            'name' => $defaultAddress->name,
            'phone' => $defaultAddress->phone,
            'address' => $defaultAddress->address,
            'landmark' => $defaultAddress->landmark,
            'city' => $defaultAddress->city,
            'state' => $defaultAddress->state,
            'country' => $defaultAddress->country,
            'pincode' => $defaultAddress->pincode,
            'latitude' => $defaultAddress->latitude,
            'longitude' => $defaultAddress->longitude,
        ] : null,

        /*
        |--------------------------------------------------------------------------
        | DELIVERY INFORMATION
        |--------------------------------------------------------------------------
        */

        'delivery_available' => $deliveryAvailable,
        'delivery_message' => $deliveryMessage,

        'delivery_location' => [
            'latitude' => $deliveryLat,
            'longitude' => $deliveryLng,
        ],

        'delivery_zone' => $deliveryZone,
        'delivery_distance' => $deliveryDistance,
        'delivery_rule' => $deliveryRuleResponse,

        /*
        |--------------------------------------------------------------------------
        | MINIMUM ORDER
        |--------------------------------------------------------------------------
        */

        'minimum_order' => [
            'amount' => round($minimumOrderAmount, 2),
            'cart_amount' => round($itemTotal, 2),
            'met' => $minimumOrderMet,

            'remaining' => round(
                max(0, $minimumOrderAmount - $itemTotal),
                2
            ),
        ],

        /*
        |--------------------------------------------------------------------------
        | COUPON
        |--------------------------------------------------------------------------
        */

        'coupon' => $couponData,

        /*
        |--------------------------------------------------------------------------
        | CART ITEMS
        |--------------------------------------------------------------------------
        */

        'cart_items_count' => count($items),
        'cart_items' => $items,

        /*
        |--------------------------------------------------------------------------
        | BILL SUMMARY
        |--------------------------------------------------------------------------
        */

        'bill_summary' => [
            'item_total' => round($itemTotal, 2),
            'delivery_fee' => round($deliveryFee, 2),
            'delivery_distance' => $deliveryDistance,
            'discount' => round($discount, 2),
            'taxes' => round($tax, 2),
            'grand_total' => round($grandTotal, 2),
        ],

        'total_amount' => round($grandTotal, 2),
    ]);
}
    public function listingold()
    {
        $user = auth()->user();

        /*
    |--------------------------------------------------------------------------
    | GET CART
    |--------------------------------------------------------------------------
    */

        $cart = Cart::with([
            'coupon',
            'items.product.images',
            'items.weightVariant',
            'items.cuttingStyle'
        ])
            ->where('user_id', $user->id)
            ->first();

        /*
    |--------------------------------------------------------------------------
    | EMPTY CART
    |--------------------------------------------------------------------------
    */

        if (!$cart || $cart->items->isEmpty()) {

            return response()->json([
                'status' => true,
                'cart_items' => [],
                'summary' => null
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | DEFAULT ADDRESS
    |--------------------------------------------------------------------------
    */

        $defaultAddress = CustomerAddress::where(
            'user_id',
            $user->id
        )
            ->where('is_default', 1)
            ->first();

        /*
    |--------------------------------------------------------------------------
    | CART ITEMS
    |--------------------------------------------------------------------------
    */

        $items = [];

        $itemTotal = 0;

        foreach ($cart->items as $item) {

            $weightVariant = $item->weightVariant;

            $cuttingStyle = $item->cuttingStyle;

            $subtotal =
                (float) $item->price *
                (int) $item->quantity;

            $itemTotal += $subtotal;

            $items[] = [

                'cart_item_id' =>
                $item->id,

                'product_id' =>
                $item->product_id,

                'name' =>
                optional($item->product)->name,

                'image' =>
                optional($item->product)->thumbnail_url,

                'size' =>
                $item->size,

                'weight' =>
                $weightVariant
                    ? [
                        'variant_id' =>
                        $weightVariant->id,

                        'label' =>
                        $weightVariant->weight,

                        'price' =>
                        (float) $weightVariant->price,
                    ]
                    : null,

                'cutting_style' =>
                $cuttingStyle
                    ? [
                        'id' =>
                        $cuttingStyle->id,

                        'label' =>
                        $cuttingStyle->name,
                    ]
                    : null,

                'quantity' =>
                $item->quantity,

                'price' =>
                (float) $item->price,

                'subtotal' =>
                round($subtotal, 2),

                'note' =>
                $item->note,
            ];
        }

        $itemTotal = round(
            $itemTotal,
            2
        );

        /*
    |--------------------------------------------------------------------------
    | WEBSITE SETTINGS
    |--------------------------------------------------------------------------
    */

        $settings = WebSetting::first();

        /*
    |--------------------------------------------------------------------------
    | DELIVERY
    |--------------------------------------------------------------------------
    |
    | Use exactly the same delivery calculation as checkout.
    |
    */

        $deliveryFee = 0;

        $deliveryDistance = null;

        $deliveryZone = null;

        $deliveryRule = null;

        $deliveryAvailable = false;

        $deliveryMessage = null;

        /*
    |--------------------------------------------------------------------------
    | DELIVERY LOCATION
    |--------------------------------------------------------------------------
    */

        if ($defaultAddress) {

            $deliveryLat =
                $user->latitude
                ?: $defaultAddress->latitude;

            $deliveryLng =
                $user->longitude
                ?: $defaultAddress->longitude;

            /*
        |--------------------------------------------------------------------------
        | VALID LOCATION
        |--------------------------------------------------------------------------
        */

            if (
                $deliveryLat !== null &&
                $deliveryLat !== '' &&
                $deliveryLng !== null &&
                $deliveryLng !== ''
            ) {

                /*
            |--------------------------------------------------------------------------
            | DELIVERY AVAILABILITY SERVICE
            |--------------------------------------------------------------------------
            */

                $availability =
                    app(DeliveryAvailabilityService::class)
                    ->check(
                        (float) $deliveryLat,
                        (float) $deliveryLng,
                        $itemTotal
                    );

                /*
            |--------------------------------------------------------------------------
            | DELIVERY AVAILABLE
            |--------------------------------------------------------------------------
            */

                if (
                    ($availability['success'] ?? false)
                ) {

                    $deliveryAvailable = true;

                    /*
                |--------------------------------------------------------------------------
                | DELIVERY FEE
                |--------------------------------------------------------------------------
                */

                    $deliveryFee =
                        (float) (
                            $availability['delivery_charge']
                            ?? 0
                        );

                    /*
                |--------------------------------------------------------------------------
                | DISTANCE
                |--------------------------------------------------------------------------
                */

                    $deliveryDistance =
                        isset($availability['distance'])
                        ? (float) $availability['distance']
                        : null;

                    /*
                |--------------------------------------------------------------------------
                | ZONE
                |--------------------------------------------------------------------------
                */

                    $deliveryZone =
                        $availability['zone']
                        ?? null;

                    /*
                |--------------------------------------------------------------------------
                | DISTANCE RULE
                |--------------------------------------------------------------------------
                */

                    $deliveryRule =
                        $availability['distance_rule']
                        ?? null;
                } else {

                    $deliveryMessage =
                        $availability['message']
                        ?? 'Delivery is not available for this address.';
                }
            } else {

                $deliveryMessage =
                    'Unable to determine delivery location.';
            }
        }

        /*
    |--------------------------------------------------------------------------
    | FREE DELIVERY
    |--------------------------------------------------------------------------
    |
    | Keep the same free-delivery rule used in checkout.
    |
    */

        if (
            $deliveryAvailable &&
            ($settings->free_delivery_above ?? 0) > 0 &&
            $itemTotal >=
            (float) $settings->free_delivery_above
        ) {

            $deliveryFee = 0;
        }

        $deliveryFee = round(
            $deliveryFee,
            2
        );

        /*
    |--------------------------------------------------------------------------
    | COUPON
    |--------------------------------------------------------------------------
    */

        $discount = 0;

        $couponData = null;

        if ($cart->coupon) {

            $coupon = $cart->coupon;

            /*
        |--------------------------------------------------------------------------
        | CHECK COUPON EXPIRY
        |--------------------------------------------------------------------------
        */

            $couponValid =
                !$coupon->expires_at ||
                now()->lte($coupon->expires_at);

            if ($couponValid) {

                /*
            |--------------------------------------------------------------------------
            | PERCENTAGE
            |--------------------------------------------------------------------------
            */

                if (
                    $coupon->discount_type ===
                    'percentage'
                ) {

                    $discount =
                        (
                            $itemTotal *
                            (float) $coupon->discount_value
                        ) / 100;
                }

                /*
            |--------------------------------------------------------------------------
            | FIXED
            |--------------------------------------------------------------------------
            */ elseif (
                    $coupon->discount_type ===
                    'fixed'
                ) {

                    $discount =
                        (float) $coupon->discount_value;
                }

                /*
            |--------------------------------------------------------------------------
            | NEVER EXCEED ITEM TOTAL
            |--------------------------------------------------------------------------
            */

                $discount = min(
                    $discount,
                    $itemTotal
                );

                $discount = round(
                    $discount,
                    2
                );

                $couponData = [

                    'coupon_id' =>
                    $coupon->id,

                    'coupon_code' =>
                    $coupon->code,

                    'discount_type' =>
                    $coupon->discount_type,

                    'discount_value' =>
                    $coupon->discount_value,

                    'discount_amount' =>
                    $discount,
                ];
            }
        }

        /*
    |--------------------------------------------------------------------------
    | TAX
    |--------------------------------------------------------------------------
    |
    | Same tax calculation as checkout.
    |
    */

        $tax = 0;

        $taxableAmount = max(
            0,
            $itemTotal - $discount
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
    | GRAND TOTAL
    |--------------------------------------------------------------------------
    */

        $grandTotal =
            $itemTotal +
            $deliveryFee +
            $tax -
            $discount;

        $grandTotal = round(
            max(0, $grandTotal),
            2
        );

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([

            'status' => true,

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ADDRESS
        |--------------------------------------------------------------------------
        */

            'deliver_to' =>
            $defaultAddress
                ? [
                    'address_id' =>
                    $defaultAddress->id,

                    'name' =>
                    $defaultAddress->name,

                    'phone' =>
                    $defaultAddress->phone,

                    'address' =>
                    $defaultAddress->address,

                    'landmark' =>
                    $defaultAddress->landmark,

                    'city' =>
                    $defaultAddress->city,

                    'state' =>
                    $defaultAddress->state,

                    'country' =>
                    $defaultAddress->country,

                    'pincode' =>
                    $defaultAddress->pincode,
                ]
                : null,

            /*
        |--------------------------------------------------------------------------
        | DELIVERY INFORMATION
        |--------------------------------------------------------------------------
        |
        | These are additional fields; existing response fields remain.
        |
        */

            'delivery_available' =>
            $deliveryAvailable,

            'delivery_message' =>
            $deliveryMessage,

            'delivery_zone' =>
            $deliveryZone,

            'delivery_distance' =>
            $deliveryDistance,

            'delivery_rule' =>
            $deliveryRule,

            /*
        |--------------------------------------------------------------------------
        | COUPON
        |--------------------------------------------------------------------------
        */

            'coupon' =>
            $couponData,

            /*
        |--------------------------------------------------------------------------
        | CART ITEMS
        |--------------------------------------------------------------------------
        */

            'cart_items_count' =>
            count($items),

            'cart_items' =>
            $items,

            /*
        |--------------------------------------------------------------------------
        | BILL SUMMARY
        |--------------------------------------------------------------------------
        */

            'bill_summary' => [

                'item_total' =>
                round(
                    $itemTotal,
                    2
                ),

                'delivery_fee' =>
                round(
                    $deliveryFee,
                    2
                ),

                'discount' =>
                round(
                    $discount,
                    2
                ),

                'taxes' =>
                round(
                    $tax,
                    2
                ),

                'grand_total' =>
                round(
                    $grandTotal,
                    2
                ),
            ]
        ]);
    }
    public function updateQuantity(Request $request)
    {
        $request->validate([
            'cart_item_id' => 'required|exists:cart_items,id',
            'quantity'     => 'required|integer|min:1'
        ]);

        try {

            $user = auth()->user();

            /*
        |--------------------------------------------------------------------------
        | GET CART ITEM
        |--------------------------------------------------------------------------
        */

            $item = CartItem::whereHas('cart', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
                ->findOrFail($request->cart_item_id);

            /*
        |--------------------------------------------------------------------------
        | GET CURRENT DEFAULT ADDRESS
        |--------------------------------------------------------------------------
        */

            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            if (!$address) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'ADDRESS_REQUIRED',
                    'message' => 'Please select a delivery address before updating cart quantity.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | CHECK ADDRESS LOCATION
        |--------------------------------------------------------------------------
        */

            if (
                is_null($address->latitude) ||
                is_null($address->longitude)
            ) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'LOCATION_REQUIRED',
                    'message' => 'Please update your delivery address location before updating cart quantity.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | FIND DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $availability = app(DeliveryAvailabilityService::class)
                ->check(
                    $address->latitude,
                    $address->longitude
                );

            if (
                !$availability['success'] ||
                empty($availability['zone_ids']) ||
                $availability['zone_ids']->isEmpty()
            ) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'DELIVERY_UNAVAILABLE',
                    'message' =>
                    $availability['message']
                        ?? 'Delivery is not available at your selected location.'
                ], 422);
            }

            $availableZoneIds = $availability['zone_ids'];

            /*
        |--------------------------------------------------------------------------
        | GET PRODUCT VARIANT
        |--------------------------------------------------------------------------
        */

            $variant = ProductVariant::where('id', $item->weight_variant_id)
                ->where('product_id', $item->product_id)
                ->first();

            if (!$variant) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'INVALID_VARIANT',
                    'message' => 'Selected product variant is no longer available.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | CHECK VARIANT AVAILABILITY
        |--------------------------------------------------------------------------
        */

            if (!$variant->is_available) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'VARIANT_UNAVAILABLE',
                    'message' => 'This product variant is currently unavailable.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | GET ZONE INVENTORY
        |--------------------------------------------------------------------------
        */

            $zoneInventory = $variant->inventories()
                ->whereIn(
                    'delivery_zone_id',
                    $availableZoneIds->toArray()
                )
                ->orderByDesc('stock')
                ->first();

            /*
        |--------------------------------------------------------------------------
        | CHECK STOCK
        |--------------------------------------------------------------------------
        */

            if (
                !$zoneInventory ||
                $zoneInventory->stock_status === 'out_of_stock' ||
                (int) $zoneInventory->stock <= 0
            ) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | CHECK REQUESTED QUANTITY AGAINST STOCK
        |--------------------------------------------------------------------------
        */

            if (
                $variant->manage_stock &&
                (int) $zoneInventory->stock < (int) $request->quantity
            ) {

                return response()->json([
                    'status'  => false,
                    'code'    => 'INSUFFICIENT_STOCK',
                    'available_stock' => (int) $zoneInventory->stock,
                    'requested_quantity' => (int) $request->quantity,
                    'message' =>
                    'Only ' . $zoneInventory->stock .
                        ' item(s) are available in your selected delivery location.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | UPDATE QUANTITY
        |--------------------------------------------------------------------------
        */

            $item->update([
                'quantity' => $request->quantity
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Quantity updated',
                'data' => [
                    'cart_item_id' => $item->id,
                    'quantity'     => $item->quantity
                ]
            ]);
        } catch (\Throwable $e) {

            \Log::error('Cart Quantity Update Error', [
                'user_id'       => auth()->id(),
                'cart_item_id'  => $request->cart_item_id,
                'quantity'      => $request->quantity,
                'error'         => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Unable to update cart quantity.',
                'error'   => config('app.debug')
                    ? $e->getMessage()
                    : null
            ], 500);
        }
    }


    /**
     * Update the specified resource in storage.
     */
    // public function updateQuantity(Request $request)
    // {

    //     $request->validate([
    //         'cart_item_id' => 'required|exists:cart_items,id',
    //         'quantity' => 'required|integer|min:1'
    //     ]);

    //     $item = CartItem::findOrFail(
    //         $request->cart_item_id
    //     );

    //     $item->update([
    //         'quantity' => $request->quantity
    //     ]);

    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Quantity updated'
    //     ]);
    // }

    /**
     * Remove the specified resource from storage.
     */

    public function remove($id)
    {
        $item = CartItem::findOrFail($id);

        // Get cart before deleting the item
        $cart = Cart::find($item->cart_id);

        // Delete cart item
        $item->delete();

        // If no items remain in this cart, remove the coupon
        if ($cart && !$cart->items()->exists()) {
            $cart->update([
                'coupon_id' => null,
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Item removed',
        ]);
    }

    public function applyCoupon(Request $request)
    {
        $request->validate([
            'coupon_code' => 'required|string'
        ]);

        $coupon = Coupon::where('code', $request->coupon_code)
            ->where('is_active', true)
            ->first();

        if (!$coupon) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid coupon code'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Coupon Expiry
    |--------------------------------------------------------------------------
    */
        if ($coupon->expires_at && now()->gt($coupon->expires_at)) {
            return response()->json([
                'status' => false,
                'message' => 'Coupon has expired'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Overall Coupon Usage Limit
    |--------------------------------------------------------------------------
    */
        if (
            !is_null($coupon->usage_limit) &&
            $coupon->used_count >= $coupon->usage_limit
        ) {
            return response()->json([
                'status' => false,
                'message' => 'Coupon usage limit has been reached'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Per User Usage Limit
    |--------------------------------------------------------------------------
    */
        if (!is_null($coupon->user_usage_limit)) {

            $userUsageCount = Order::where('user_id', auth()->id())
                ->where('coupon_id', $coupon->id)
                ->whereNotIn('status', ['cancelled', 'returned'])
                ->count();

            if ($userUsageCount >= $coupon->user_usage_limit) {
                return response()->json([
                    'status' => false,
                    'message' => 'You have already used this coupon the maximum allowed number of times'
                ], 422);
            }
        }

        /*
    |--------------------------------------------------------------------------
    | Get Cart
    |--------------------------------------------------------------------------
    */
        $cart = Cart::with('items')
            ->where('user_id', auth()->id())
            ->first();

        if (!$cart) {
            return response()->json([
                'status' => false,
                'message' => 'Cart not found'
            ], 422);
        }

        if ($cart->items->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'Your cart is empty'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Calculate Subtotal
    |--------------------------------------------------------------------------
    */
        $subtotal = $cart->items->sum(function ($item) {
            return $item->price * $item->quantity;
        });

        if ($subtotal <= 0) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid cart amount'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Minimum Order Amount
    |--------------------------------------------------------------------------
    */
        if (
            !is_null($coupon->minimum_order_amount) &&
            $subtotal < $coupon->minimum_order_amount
        ) {
            return response()->json([
                'status' => false,
                'message' => 'Minimum order amount of ₹' .
                    number_format($coupon->minimum_order_amount, 2) .
                    ' required for this coupon'
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | Calculate Discount
    |--------------------------------------------------------------------------
    */
        $discount = 0;

        if ($coupon->discount_type === 'percentage') {

            $discount = ($subtotal * $coupon->discount_value) / 100;

            /*
        |--------------------------------------------------------------------------
        | Maximum Discount Cap
        |--------------------------------------------------------------------------
        */
            if (
                !is_null($coupon->maximum_discount_amount) &&
                $coupon->maximum_discount_amount > 0
            ) {
                $discount = min(
                    $discount,
                    $coupon->maximum_discount_amount
                );
            }
        } elseif ($coupon->discount_type === 'fixed') {

            $discount = $coupon->discount_value;
        }

        /*
    |--------------------------------------------------------------------------
    | Discount Cannot Exceed Subtotal
    |--------------------------------------------------------------------------
    */
        $discount = min($discount, $subtotal);

        $finalAmount = $subtotal - $discount;

        /*
    |--------------------------------------------------------------------------
    | Save Coupon to Cart
    |--------------------------------------------------------------------------
    */
        $cart->update([
            'coupon_id' => $coupon->id
        ]);
        return response()->json([
            'status' => true,
            'message' => 'Coupon applied successfully',
            'data' => [
                'coupon_id' => $coupon->id,
                'coupon_code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => $coupon->discount_value,
                'subtotal' => round($subtotal, 2),
                'discount' => round($discount, 2),
                'final_amount' => round($finalAmount, 2)
            ]
        ]);
        // return response()->json([
        //     'status' => true,
        //     'message' => 'Coupon applied successfully',

        //     'data' => [
        //         'coupon_id' => $coupon->id,
        //         'coupon_code' => $coupon->code,

        //         'discount_type' => $coupon->discount_type,

        //         'discount_value' => (float) $coupon->discount_value,

        //         'maximum_discount_amount' =>
        //             !is_null($coupon->maximum_discount_amount)
        //                 ? (float) $coupon->maximum_discount_amount
        //                 : null,

        //         'minimum_order_amount' =>
        //             !is_null($coupon->minimum_order_amount)
        //                 ? (float) $coupon->minimum_order_amount
        //                 : null,

        //         'usage_limit' => $coupon->usage_limit,

        //         'used_count' => $coupon->used_count,

        //         'user_usage_limit' => $coupon->user_usage_limit,

        //         'subtotal' => round($subtotal, 2),

        //         'discount' => round($discount, 2),

        //         'final_amount' => round($finalAmount, 2)
        //     ]
        // ]);
    }
    public function removeCoupon()
    {
        $cart = Cart::where('user_id', auth()->id())->first();

        if (!$cart) {
            return response()->json([
                'status' => false,
                'message' => 'Cart not found'
            ], 404);
        }

        if (!$cart->coupon_id) {
            return response()->json([
                'status' => false,
                'message' => 'No coupon applied'
            ], 422);
        }

        $cart->update([
            'coupon_id' => null
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Coupon removed successfully'
        ]);
    }



    public function coupons()
    {
        $cart = Cart::with('items')
            ->where('user_id', auth()->id())
            ->first();

        $cartTotal = $cart
            ? $cart->items->sum(fn($item) => $item->price * $item->quantity)
            : 0;

        $coupons = Coupon::where('is_active', true)
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now());
            })
            ->get()
            ->map(function ($coupon) use ($cartTotal) {

                $isApplicable = $cartTotal >= $coupon->minimum_order_amount;

                return [
                    'id' => $coupon->id,
                    'code' => $coupon->code,
                    'discount_type' => $coupon->discount_type,
                    'discount_value' => (float) $coupon->discount_value,
                    'minimum_order_amount' => (float) $coupon->minimum_order_amount,
                    'expires_at' => $coupon->expires_at,
                    'is_applicable' => $isApplicable,
                    'message' => $isApplicable
                        ? 'Coupon applicable'
                        : 'Add ₹' . number_format(
                            $coupon->minimum_order_amount - $cartTotal,
                            2
                        ) . ' more to use this coupon'
                ];
            });

        return response()->json([
            'status' => true,
            'message' => 'Coupons fetched successfully',
            'data' => [
                'cart_total' => $cartTotal,
                'coupons' => $coupons
            ]
        ]);
    }



    public function updateCartNote(Request $request)
    {
        try {

            $request->validate([
                'cart_item_id' => 'required|exists:cart_items,id',
                'note' => 'nullable|string|max:500'
            ]);

            $cartItem = CartItem::where('id', $request->cart_item_id)
                ->whereHas('cart', function ($query) {
                    $query->where('user_id', auth()->id());
                })
                ->first();

            if (!$cartItem) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cart item not found.'
                ], 404);
            }

            $cartItem->update([
                'note' => $request->note
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Cart note updated successfully.',
                'data' => [
                    'cart_item_id' => $cartItem->id,
                    'note' => $cartItem->note
                ]
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }



    public function updateCartItem(Request $request)
    {
        try {

            $request->validate([
                'cart_item_id'      => 'required|exists:cart_items,id',
                'weight_variant_id' => 'nullable|exists:product_variants,id',
                'cutting_style_id'  => 'nullable|exists:cutting_styles,id',
                'note'              => 'nullable|string|max:500',
            ]);

            $cartItem = CartItem::where('id', $request->cart_item_id)
                ->whereHas('cart', function ($query) {
                    $query->where('user_id', auth()->id());
                })
                ->first();

            if (!$cartItem) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cart item not found.'
                ], 404);
            }

            $updateData = [
                'cutting_style_id' => $request->cutting_style_id,
                'note' => $request->note,
            ];

            if ($request->filled('weight_variant_id')) {

                $variant = ProductVariant::find($request->weight_variant_id);

                $updateData['weight_variant_id'] = $variant->id;
                $updateData['price'] = $variant->price; // Update price
            }

            $cartItem->update($updateData);

            return response()->json([
                'status' => true,
                'message' => 'Cart item updated successfully.',
                'data' => $cartItem->fresh([
                    'weightVariant',
                    'cuttingStyle'
                ])
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function count(Request $request)
    {
        try {

            $userId = auth()->id();

            if (!$userId) {
                return response()->json([
                    'status' => true,
                    'count' => 0,
                    'cart_count' => 0,
                ]);
            }

            $cart = Cart::where('user_id', $userId)
                ->first();

            if (!$cart) {
                return response()->json([
                    'status' => true,
                    'count' => 0,
                    'cart_count' => 0,
                ]);
            }

            $count = (int) CartItem::where('cart_id', $cart->id)
                ->sum('quantity');

            return response()->json([
                'status' => true,
                'count' => $count,
                'cart_count' => $count,
            ]);
        } catch (\Throwable $e) {

            \Log::error('Cart count error', [
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to get cart count.',
                'count' => 0,
                'cart_count' => 0,
            ], 500);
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
}
