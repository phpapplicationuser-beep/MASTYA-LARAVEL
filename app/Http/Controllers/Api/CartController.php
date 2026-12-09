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
use App\Services\CartOfferService;
use App\Models\CartProductOffer;
use App\Models\CouponOfferProduct;
use Illuminate\Support\FacadesLog;
use App\Services\CartBillService;
use Illuminate\Support\Facades\Log;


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
            'product_id'        => 'required|exists:products,id',
            'weight_variant_id' => 'required|exists:product_variants,id',
            'cutting_style_id'  => 'nullable|exists:cutting_styles,id',
            'quantity'          => 'required|integer|min:1',
            'size'              => 'nullable|string',
            'note'              => 'nullable|string',
            'platform'          => 'sometimes|in:app,website,both',
        ]);

        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            $platform = $request->input('platform', 'both');

            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            if (!$address) {
                return response()->json([
                    'status' => false,
                    'code' => 'ADDRESS_REQUIRED',
                    'message' => 'Please select a delivery address before adding products to cart.',
                ], 422);
            }

            if (
                $address->latitude === null ||
                $address->latitude === '' ||
                $address->longitude === null ||
                $address->longitude === ''
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'LOCATION_REQUIRED',
                    'message' => 'Please update your delivery address location before adding this product.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 1. CHECK DELIVERY AVAILABILITY
        |--------------------------------------------------------------------------
        */

            $availability = app(DeliveryAvailabilityService::class)->check(
                $address->latitude,
                $address->longitude
            );

            $availableZoneIds = collect($availability['zone_ids'] ?? [])
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();

            if (
                !($availability['success'] ?? false) ||
                $availableZoneIds->isEmpty()
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'DELIVERY_UNAVAILABLE',
                    'message' => $availability['message']
                        ?? 'Delivery is not available at your selected location.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 2. GET PRODUCT AND VARIANT
        |--------------------------------------------------------------------------
        */

            $product = Product::findOrFail($request->product_id);

            $variant = ProductVariant::where('id', $request->weight_variant_id)
                ->where('product_id', $product->id)
                ->first();

            if (!$variant) {
                return response()->json([
                    'status' => false,
                    'code' => 'INVALID_VARIANT',
                    'message' => 'Selected product variant is not available.',
                ], 422);
            }

            if (!$variant->is_available) {
                return response()->json([
                    'status' => false,
                    'code' => 'VARIANT_UNAVAILABLE',
                    'message' => 'This product variant is currently unavailable.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 3. CHECK ZONE INVENTORY
        |--------------------------------------------------------------------------
        */

            $zoneInventory = $variant->inventories()
                ->whereIn('delivery_zone_id', $availableZoneIds->all())
                ->where('stock_status', '!=', 'out_of_stock')
                ->orderByDesc('stock')
                ->first();

            if (!$zoneInventory || (int) $zoneInventory->stock <= 0) {
                return response()->json([
                    'status' => false,
                    'code' => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 4. CREATE OR GET CART
        |--------------------------------------------------------------------------
        */

            $cart = Cart::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'coupon_id' => null,
                    'item_total' => 0,
                    'subtotal' => 0,
                    'product_offer_savings' => 0,
                    'coupon_discount' => 0,
                    'tax_amount' => 0,
                    'delivery_charge' => 0,
                    'additional_charges' => 0,
                    'grand_total' => 0,
                ]
            );

            /*
        |--------------------------------------------------------------------------
        | 5. FIND EXISTING REGULAR CART ITEM
        |--------------------------------------------------------------------------
        */

            $itemQuery = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $product->id)
                ->where('weight_variant_id', $variant->id)
                ->where('is_free_offer', 0)
                ->whereNull('applied_offer_id');

            if ($request->filled('cutting_style_id')) {
                $itemQuery->where(
                    'cutting_style_id',
                    $request->cutting_style_id
                );
            } else {
                $itemQuery->whereNull('cutting_style_id');
            }

            $item = $itemQuery->first();

            $newQuantity = (int) $request->quantity;

            if ($item) {
                $newQuantity += (int) $item->quantity;
            }

            /*
        |--------------------------------------------------------------------------
        | 6. CHECK STOCK FOR FINAL QUANTITY
        |--------------------------------------------------------------------------
        */

            if (
                $variant->manage_stock &&
                $newQuantity > (int) $zoneInventory->stock
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'INSUFFICIENT_STOCK',
                    'available_stock' => (int) $zoneInventory->stock,
                    'requested_quantity' => $newQuantity,
                    'message' => 'Only ' . (int) $zoneInventory->stock
                        . ' item(s) are available in your selected delivery location.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 7. SAVE CART ITEM
        |--------------------------------------------------------------------------
        */

            if ($item) {
                $item->quantity = $newQuantity;
                $item->price = $variant->price;

                if ($request->filled('size')) {
                    $item->size = $request->size;
                }

                if ($request->filled('note')) {
                    $item->note = $request->note;
                }

                $item->save();
            } else {
                $item = CartItem::create([
                    'cart_id' => $cart->id,
                    'product_id' => $product->id,
                    'weight_variant_id' => $variant->id,
                    'cutting_style_id' => $request->cutting_style_id,
                    'quantity' => $newQuantity,
                    'size' => $request->size,
                    'price' => $variant->price,
                    'note' => $request->note,

                    'is_free_offer' => 0,
                    'applied_offer_id' => null,

                    // New offer calculation fields.
                    'offer_discount_amount' => 0,
                    'offer_applied_price' => $variant->price,
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | 8. SYNCHRONIZE AUTOMATIC FREE PRODUCT OFFERS
        |--------------------------------------------------------------------------
        */
            // $cart = $cart->fresh();

            // $offerSync = app(CartOfferService::class)->syncAutoFreeProducts(
            //     $cart,
            //     $address,
            //     $platform,
            //     $availableZoneIds
            // );

            /*
        |--------------------------------------------------------------------------
        | 9. RECALCULATE AND SAVE COMPLETE CART BILL
        |--------------------------------------------------------------------------
        |
        | This updates:
        | item_total
        | subtotal
        | product_offer_savings
        | coupon_discount
        | tax_amount
        | delivery_charge
        | additional_charges
        | grand_total
        | delivery_zone_id
        | delivery_distance_km
        |
        */

            /*
|--------------------------------------------------------------------------
| 8. SYNCHRONIZE AUTOMATIC PRODUCT OFFERS
|--------------------------------------------------------------------------
*/

            $cart->refresh();

            $offerService = app(CartOfferService::class);

            $offerSync = $offerService->syncAutoFreeProducts(
                $cart,
                $address,
                $platform,
                $availableZoneIds
            );

            /*
|--------------------------------------------------------------------------
| 9. SYNCHRONIZE AUTOMATIC COUPON
|--------------------------------------------------------------------------
*/

            $cart->refresh();

            $autoCouponSync = $offerService->syncAutoCoupon(
                $cart,
                $platform,
                $availableZoneIds
            );

            $cart->refresh();

            // Calculate updated cart bill after coupon application.
            $bill = app(CartBillService::class)->calculate(
                $cart,
                $address,
                $platform
            );


            /*
        |--------------------------------------------------------------------------
        | 10. REFRESH CART ITEMS
        |--------------------------------------------------------------------------
        */

            $cart = Cart::with([
                'items.product.images',
                'items.weightVariant',
                'items.cuttingStyle',
            ])
                ->where('id', $cart->id)
                ->where('user_id', $user->id)
                ->firstOrFail();

            $item->refresh();

            return response()->json([
                'status' => true,
                'message' => 'Product added to cart successfully.',
                'data' => [
                    'cart_id' => $cart->id,
                    'cart_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'quantity' => (int) $item->quantity,
                    'platform' => $platform,

                    'auto_offer_sync' => $offerSync,

                    'items' => $cart->items,

                    'bill_summary' => $bill['bill_summary'],
                    'coupon' => $bill['coupon'],
                    'applied_offer' => $bill['applied_offers'],

                    'delivery_available' => $bill['delivery_available'],
                    'delivery_message' => $bill['delivery_message'],
                    'delivery_zone' => $bill['delivery_zone'],
                    'delivery_distance' => $bill['delivery_distance'],
                    'delivery_rule' => $bill['delivery_rule'],

                    'minimum_order' => $bill['minimum_order'],
                    'minimum_order_amount' => $bill['minimum_order_amount'],
                    'minimum_order_met' => $bill['minimum_order_met'],

                    'total_amount' => $bill['grand_total'],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Cart Add Error', [
                'user_id' => auth()->id(),
                'product_id' => $request->product_id,
                'variant_id' => $request->weight_variant_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to add product to cart.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
    public function updateQuantity(Request $request)
    {
        $request->validate([
            'cart_item_id' => 'required|exists:cart_items,id',
            'quantity'     => 'required|integer|min:1',
            'platform'     => 'sometimes|in:app,website,both',
        ]);

        try {
            $user = auth()->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            $platform = $request->input('platform', 'both');

            /*
        |--------------------------------------------------------------------------
        | 1. GET CUSTOMER CART ITEM
        |--------------------------------------------------------------------------
        */

            $item = CartItem::whereHas('cart', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })->findOrFail($request->cart_item_id);

            if ((bool) $item->is_free_offer) {
                return response()->json([
                    'status' => false,
                    'code' => 'FREE_OFFER_ITEM',
                    'message' => 'Free offer product quantity is managed automatically.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 2. GET CUSTOMER ADDRESS
        |--------------------------------------------------------------------------
        */

            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            if (!$address) {
                return response()->json([
                    'status' => false,
                    'code' => 'ADDRESS_REQUIRED',
                    'message' => 'Please select a delivery address before updating cart quantity.',
                ], 422);
            }

            if (
                $address->latitude === null ||
                $address->latitude === '' ||
                $address->longitude === null ||
                $address->longitude === ''
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'LOCATION_REQUIRED',
                    'message' => 'Please update your delivery address location before updating cart quantity.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 3. CHECK DELIVERY AVAILABILITY
        |--------------------------------------------------------------------------
        */

            $availability = app(DeliveryAvailabilityService::class)->check(
                $address->latitude,
                $address->longitude
            );

            $availableZoneIds = collect($availability['zone_ids'] ?? [])
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();

            if (
                !($availability['success'] ?? false) ||
                $availableZoneIds->isEmpty()
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'DELIVERY_UNAVAILABLE',
                    'message' => $availability['message']
                        ?? 'Delivery is not available at your selected location.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 4. GET PRODUCT VARIANT
        |--------------------------------------------------------------------------
        */

            $variant = ProductVariant::where('id', $item->weight_variant_id)
                ->where('product_id', $item->product_id)
                ->first();

            if (!$variant) {
                return response()->json([
                    'status' => false,
                    'code' => 'INVALID_VARIANT',
                    'message' => 'Selected product variant is no longer available.',
                ], 422);
            }

            if (!$variant->is_available) {
                return response()->json([
                    'status' => false,
                    'code' => 'VARIANT_UNAVAILABLE',
                    'message' => 'This product variant is currently unavailable.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 5. CHECK ZONE INVENTORY
        |--------------------------------------------------------------------------
        */

            $zoneInventory = $variant->inventories()
                ->whereIn('delivery_zone_id', $availableZoneIds->all())
                ->where('stock_status', '!=', 'out_of_stock')
                ->orderByDesc('stock')
                ->first();

            if (!$zoneInventory || (int) $zoneInventory->stock <= 0) {
                return response()->json([
                    'status' => false,
                    'code' => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.',
                ], 422);
            }

            $newQuantity = (int) $request->quantity;

            if (
                $variant->manage_stock &&
                $newQuantity > (int) $zoneInventory->stock
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'INSUFFICIENT_STOCK',
                    'available_stock' => (int) $zoneInventory->stock,
                    'requested_quantity' => $newQuantity,
                    'message' => 'Only ' . (int) $zoneInventory->stock
                        . ' item(s) are available in your selected delivery location.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | 6. UPDATE EXISTING CART ITEM
        |--------------------------------------------------------------------------
        */

            $item->quantity = $newQuantity;
            $item->price = $variant->price;
            $item->save();


            /*
        |--------------------------------------------------------------------------
        | 7. SYNCHRONIZE AUTOMATIC OFFERS
        |--------------------------------------------------------------------------
        */

            /*
|--------------------------------------------------------------------------
| 7. SYNCHRONIZE AUTOMATIC PRODUCT OFFERS
|--------------------------------------------------------------------------
*/

            $cart = Cart::where('id', $item->cart_id)
                ->where('user_id', $user->id)
                ->firstOrFail();

            $offerService = app(CartOfferService::class);


            $offerService = app(CartOfferService::class);

            $offerSync = $offerService->syncAutoFreeProducts(
                $cart,
                $address,
                $platform,
                $availableZoneIds
            );

            /*
|--------------------------------------------------------------------------
| AUTOMATIC COUPON SYNCHRONIZATION
|--------------------------------------------------------------------------
*/

            $cart->refresh();

            $autoCouponSync = $offerService->syncAutoCoupon(
                $cart,
                $platform,
                $availableZoneIds
            );

            $cart->refresh();

            $bill = app(CartBillService::class)->calculate(
                $cart,
                $address,
                $platform
            );


            /*
        |--------------------------------------------------------------------------
        | 9. REFRESH CART
        |--------------------------------------------------------------------------
        */

            $cart = Cart::with([
                'items.product.images',
                'items.weightVariant',
                'items.cuttingStyle',
            ])
                ->where('id', $cart->id)
                ->where('user_id', $user->id)
                ->firstOrFail();

            $item->refresh();

            return response()->json([
                'status' => true,
                'message' => 'Quantity updated successfully.',
                'data' => [
                    'cart_id' => $cart->id,
                    'cart_item_id' => $item->id,
                    'quantity' => (int) $item->quantity,
                    'platform' => $platform,

                    'auto_offer_sync' => $offerSync,

                    'items' => $cart->items,

                    'bill_summary' => $bill['bill_summary'],
                    'coupon' => $bill['coupon'],
                    'applied_offer' => $bill['applied_offers'],

                    'delivery_available' => $bill['delivery_available'],
                    'delivery_message' => $bill['delivery_message'],
                    'delivery_zone' => $bill['delivery_zone'],
                    'delivery_distance' => $bill['delivery_distance'],
                    'delivery_rule' => $bill['delivery_rule'],

                    'minimum_order' => $bill['minimum_order'],
                    'minimum_order_amount' => $bill['minimum_order_amount'],
                    'minimum_order_met' => $bill['minimum_order_met'],

                    'total_amount' => $bill['grand_total'],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Cart Quantity Update Error', [
                'user_id' => auth()->id(),
                'cart_item_id' => $request->cart_item_id,
                'quantity' => $request->quantity,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to update cart quantity.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }


    /**
     * Display the specified resource.
     */
    public function listing(Request $request)
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $request->validate([
            'platform' => 'sometimes|in:app,website,both',
        ]);

        $platform = $request->input('platform', 'both');

        $defaultAddress = CustomerAddress::where('user_id', $user->id)
            ->where('is_default', 1)
            ->first();

        $cart = Cart::with([
            'coupon',
            'items.product.images',
            'items.weightVariant',
            'items.cuttingStyle',
        ])
            ->where('user_id', $user->id)
            ->first();

        $emptyBill = [
            'item_total' => 0,
            'product_offer_savings' => 0,
            'coupon_discount' => 0,
            'subtotal' => 0,
            'tax_amount' => 0,
            'delivery_charge' => 0,
            'additional_charges' => 0,
            'grand_total' => 0,

            // Backward-compatible fields.
            'discount' => 0,
            'taxes' => 0,
            'delivery_fee' => 0,
            'total_amount' => 0,
            'delivery_distance' => null,
        ];

        if (!$cart || $cart->items->isEmpty()) {
            return response()->json([
                'status' => true,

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

                'delivery_available' => false,
                'delivery_message' => null,

                'delivery_location' => [
                    'latitude' => $defaultAddress?->latitude,
                    'longitude' => $defaultAddress?->longitude,
                ],

                'delivery_zone' => null,
                'delivery_distance' => null,
                'delivery_rule' => null,

                'minimum_order' => [
                    'amount' => 0,
                    'cart_amount' => 0,
                    'met' => true,
                    'remaining' => 0,
                ],

                'minimum_order_amount' => 0,
                'minimum_order_met' => true,

                'coupon' => null,
                'cart_items_count' => 0,
                'cart_items' => [],

                'product_offers' => [],
                'applied_offer' => [],

                'bill_summary' => $emptyBill,
                'total_amount' => 0,
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | RECALCULATE CART BILL
    |--------------------------------------------------------------------------
    |
    | Always calculate again using the latest address, delivery zone,
    | coupon and applied product-offer mappings.
    |
    */

        $bill = app(\App\Services\CartBillService::class)->calculate(
            $cart,
            $defaultAddress,
            $platform
        );

        /*
    |--------------------------------------------------------------------------
    | REFRESH CART ITEMS AFTER BILL CALCULATION
    |--------------------------------------------------------------------------
    */

        $cart = Cart::with([
            'coupon',
            'items.product.images',
            'items.weightVariant',
            'items.cuttingStyle',
        ])
            ->where('id', $cart->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        /*
    |--------------------------------------------------------------------------
    | REGULAR CART ITEMS
    |--------------------------------------------------------------------------
    */

        $regularItems = $cart->items
            ->filter(function ($item) {
                return !(bool) $item->is_free_offer
                    && empty($item->applied_offer_id);
            })
            ->values();

        $cartItems = [];

        foreach ($regularItems as $item) {
            $weightVariant = $item->weightVariant;
            $cuttingStyle = $item->cuttingStyle;

            $lineTotal = round(
                (float) $item->price * (int) $item->quantity,
                2
            );

            $cartItems[] = [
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

                'quantity' => (int) $item->quantity,
                'price' => (float) $item->price,
                'subtotal' => $lineTotal,
                'note' => $item->note,

                // New offer-related cart item fields.
                'offer_discount_amount' => (float) $item->offer_discount_amount,
                'offer_applied_price' => (float) $item->offer_applied_price,
            ];
        }

        /*
    |--------------------------------------------------------------------------
    | FREE OFFER CART ITEMS
    |--------------------------------------------------------------------------
    |
    | Return these separately so the customer can see free products.
    | They are not included in the original item total.
    |
    */

        $freeOfferItems = $cart->items
            ->filter(fn($item) => (bool) $item->is_free_offer)
            ->values()
            ->map(function ($item) {
                return [
                    'cart_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'name' => optional($item->product)->name,
                    'image' => optional($item->product)->thumbnail_url,
                    'quantity' => (int) $item->quantity,
                    'price' => (float) $item->price,
                    'subtotal' => 0,
                    'is_free_offer' => true,
                    'applied_offer_id' => $item->applied_offer_id,
                ];
            })
            ->values();
        /*
|--------------------------------------------------------------------------
| AVAILABLE PRODUCT OFFERS
|--------------------------------------------------------------------------
*/
        // =====================================================
        // AVAILABLE PRODUCT OFFERS
        // =====================================================

        $offerService = app(CartOfferService::class);

        $availableZoneIds = collect();

        if (
            $defaultAddress &&
            $defaultAddress->latitude !== null &&
            $defaultAddress->longitude !== null
        ) {
            $availability = app(DeliveryAvailabilityService::class)->check(
                $defaultAddress->latitude,
                $defaultAddress->longitude
            );

            if ($availability['success'] ?? false) {
                $availableZoneIds = collect($availability['zone_ids'] ?? [])
                    ->map(fn($id) => (int) $id)
                    ->unique()
                    ->values();
            }
        }

        $productOffers = [];

        if ($defaultAddress && $availableZoneIds->isNotEmpty()) {

            $offerResponse = $offerService->getEligibleProductOffers(
                $cart,
                $defaultAddress,
                $platform,
                $availableZoneIds
            );

            $productOffers = $offerResponse['offers'] ?? [];

            // Add full product image URLs
            $productOffers = collect($productOffers)->map(function ($offer) {
                // Generate offer super title from coupon fields
                $offer['title'] = match (true) {
                    !empty($offer['code']) =>
                    'Special Offer - ' . $offer['code'],

                    !empty($offer['minimum_order_amount']) =>
                    'Special Offer on orders above ₹'
                        . number_format((float) $offer['minimum_order_amount'], 0),

                    default => 'Exclusive Product Offer',
                };

                // Optional descriptive subtitle
                $offer['subtitle'] = !empty($offer['minimum_order_amount'])
                    ? 'Shop for ₹' . number_format((float) $offer['minimum_order_amount'], 0)
                    . ' or more to unlock this offer.'
                    : 'Choose your special offer product.';


                $offer['products'] = collect($offer['products'] ?? [])
                    ->map(function ($item) {

                        $image = $item['image'] ?? null;

                        $item['image_url'] = $image
                            ? asset('storage/' . ltrim($image, '/'))
                            : null;

                        return $item;
                    })
                    ->values()
                    ->toArray();

                return $offer;
            })->values()->toArray();
        }
        /*
    |--------------------------------------------------------------------------
    | FINAL RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([
            'status' => true,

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

            'delivery_available' => $bill['delivery_available'],
            'delivery_message' => $bill['delivery_message'],

            'delivery_location' => $bill['delivery_location'],

            'delivery_zone' => $bill['delivery_zone'],
            'delivery_distance' => $bill['delivery_distance'],
            'delivery_rule' => $bill['delivery_rule'],

            'minimum_order' => $bill['minimum_order'],
            'minimum_order_amount' => $bill['minimum_order_amount'],
            'minimum_order_met' => $bill['minimum_order_met'],

            'coupon' => $bill['coupon'],

            'cart_items_count' => count($cartItems),
            'cart_items' => $cartItems,

            'free_offer_items' => $freeOfferItems,

            'product_offers' => $productOffers,

            // All product offers actually applied to cart items.
            'applied_offer' => $bill['applied_offers'],

            'bill_summary' => [
                'item_total' => $bill['item_total'],
                'product_offer_savings' => $bill['product_offer_savings'],
                'coupon_discount' => $bill['coupon_discount'],
                'subtotal' => $bill['subtotal'],
                'tax_amount' => $bill['tax_amount'],
                'delivery_charge' => $bill['delivery_charge'],
                'additional_charges' => $bill['additional_charges'],
                'grand_total' => $bill['grand_total'],

                // Backward-compatible fields.
                'discount' => $bill['coupon_discount'],
                'taxes' => $bill['tax_amount'],
                'delivery_fee' => $bill['delivery_charge'],
                'delivery_distance' => $bill['delivery_distance'],
                'total_amount' => $bill['grand_total'],
            ],

            'total_amount' => $bill['grand_total'],
        ]);
    }





    /**
     * Remove the specified resource from storage.
     */

    public function remove(Request $request, $id)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        try {
            $item = CartItem::whereHas('cart', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })->findOrFail($id);

            $cart = Cart::where('id', $item->cart_id)
                ->where('user_id', $user->id)
                ->firstOrFail();
            $cart->update([
                'coupon_id' => null
            ]);

            // Delete only the selected cart item.
            $item->delete();

            $cart->refresh();

            // If cart is empty, clear coupon and offer mappings.
            if (!$cart->items()->exists()) {
                CartProductOffer::where('cart_id', $cart->id)->delete();

                $cart->update([
                    'coupon_id' => null,
                    'item_total' => 0,
                    'subtotal' => 0,
                    'product_offer_savings' => 0,
                    'coupon_discount' => 0,
                    'tax_amount' => 0,
                    'delivery_charge' => 0,
                    'additional_charges' => 0,
                    'grand_total' => 0,
                ]);

                return response()->json([
                    'status' => true,
                    'message' => 'Item removed. Cart is empty.',
                    'data' => [
                        'cart_id' => $cart->id,
                        'items' => [],
                        'coupon_id' => null,
                    ],
                ]);
            }

            $platform = $request->input('platform', 'both');

            if (!in_array($platform, ['app', 'website', 'both'], true)) {
                $platform = 'both';
            }

            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            $offerSync = null;
            $bill = null;

            if ($address) {
                $availability = app(DeliveryAvailabilityService::class)->check(
                    $address->latitude,
                    $address->longitude
                );

                $availableZoneIds = collect(
                    $availability['zone_ids'] ?? []
                )
                    ->map(fn($id) => (int) $id)
                    ->unique()
                    ->values();

                if (
                    ($availability['success'] ?? false)
                    && $availableZoneIds->isNotEmpty()
                ) {
                    // Synchronize offers for the remaining cart items.
                    $offerSync = app(CartOfferService::class)
                        ->syncAutoFreeProducts(
                            $cart->fresh(),
                            $address,
                            $platform,
                            $availableZoneIds
                        );
                }

                $cart->refresh();

                $bill = app(CartBillService::class)->calculate(
                    $cart,
                    $address,
                    $platform
                );
            }

            $cart = Cart::with([
                'items.product.images',
                'items.weightVariant',
                'items.cuttingStyle',
            ])
                ->where('id', $cart->id)
                ->where('user_id', $user->id)
                ->firstOrFail();

            return response()->json([
                'status' => true,
                'message' => 'Item removed successfully.',
                'data' => [
                    'cart_id' => $cart->id,
                    'coupon_id' => $cart->coupon_id,
                    'auto_offer_sync' => $offerSync,
                    'items' => $cart->items,
                    'bill_summary' => $bill['bill_summary'] ?? null,
                    'coupon' => $bill['coupon'] ?? null,
                    'applied_offer' => $bill['applied_offers'] ?? [],
                    'total_amount' => $bill['grand_total'] ?? $cart->grand_total,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Cart Item Remove Error', [
                'user_id' => $user->id,
                'cart_item_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to remove cart item.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function removeOffer(Request $request)
    {
        $request->validate([
            'offer_id' => ['required', 'integer'],
            'cart_item_id' => ['nullable', 'integer'],
            'cart_item_ids' => ['nullable', 'array', 'min:1'],
            'cart_item_ids.*' => ['integer'],
            'platform' => ['nullable', 'in:app,website,both'],
        ]);

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        try {
            $cart = Cart::where('user_id', $user->id)
                ->latest('id')
                ->first();

            if (!$cart) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cart not found.',
                ], 404);
            }

            $offerId = (int) $request->offer_id;

            $platform = $request->input('platform', 'website');

            $deletedCartItems = 0;
            $deletedOfferRecords = 0;

            DB::transaction(function () use (
                $request,
                $cart,
                $offerId,
                &$deletedCartItems,
                &$deletedOfferRecords
            ) {
                /*
             * Find applied offer records.
             */
                $offerQuery = CartProductOffer::where('cart_id', $cart->id)
                    ->where('offer_id', $offerId);

                /*
             * Remove only selected cart items if IDs are provided.
             */
                if ($request->filled('cart_item_ids')) {
                    $offerQuery->whereIn(
                        'cart_item_id',
                        array_unique($request->input('cart_item_ids'))
                    );
                } elseif ($request->filled('cart_item_id')) {
                    $offerQuery->where(
                        'cart_item_id',
                        (int) $request->cart_item_id
                    );
                }

                $offerRecords = $offerQuery->get();

                if ($offerRecords->isEmpty()) {
                    throw new \RuntimeException(
                        'Applied product offer not found.'
                    );
                }

                /*
             * Get associated cart item IDs.
             */
                $cartItemIds = $offerRecords
                    ->pluck('cart_item_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();

                /*
             * Delete cart_product_offers records.
             */
                $deletedOfferRecords = CartProductOffer::where(
                    'cart_id',
                    $cart->id
                )
                    ->where('offer_id', $offerId)
                    ->whereIn('cart_item_id', $cartItemIds)
                    ->delete();

                /*
             * Delete corresponding cart items.
             *
             * applied_offer_id contains the offer ID.
             */
                if (!empty($cartItemIds)) {
                    $deletedCartItems = $cart->items()
                        ->whereIn('id', $cartItemIds)
                        ->where('applied_offer_id', $offerId)
                        ->delete();
                }
            });

            /*
         * Recalculate cart totals.
         */
            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            $bill = null;

            $cart->refresh();

            if ($address) {
                // Do not call syncAutoFreeProducts() here.
                // Otherwise, the removed offer could be added again.

                $bill = app(CartBillService::class)->calculate(
                    $cart,
                    $address,
                    $platform
                );
            }

            $cart->refresh();

            $cart->load([
                'items.product.images',
                'items.weightVariant',
                'items.cuttingStyle',
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Product offer removed successfully.',
                'data' => [
                    'cart_id' => $cart->id,
                    'offer_id' => $offerId,
                    'deleted_offer_records' => $deletedOfferRecords,
                    'deleted_cart_items' => $deletedCartItems,
                    'items' => $cart->items,
                    'bill_summary' => $bill['bill_summary'] ?? null,
                    'coupon' => $bill['coupon'] ?? null,
                    'applied_offer' => $bill['applied_offers'] ?? [],
                    'total_amount' => $bill['grand_total']
                        ?? $cart->grand_total,
                ],
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('Remove Product Offer Error', [
                'user_id' => $user->id,
                'offer_id' => $request->offer_id,
                'cart_item_id' => $request->cart_item_id,
                'cart_item_ids' => $request->cart_item_ids,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to remove product offer.',
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }


    public function applyCoupon(Request $request)
    {
        // Log::info('Mastya applyCoupon: REQUEST RECEIVED', [
        //     'user_id' => auth()->id(),
        //     'offer_id' => $request->input('offer_id'),
        //     'coupon_code' => $request->input('coupon_code'),
        //     'platform' => $request->input('platform', 'app'),
        // ]);

        $request->validate([
            'coupon_code' => 'required_without:offer_id|string|nullable',
            'offer_id' => 'required_without:coupon_code|integer|nullable',
            'platform' => 'sometimes|in:app,website',
        ]);

        $user = auth()->user();

        if (!$user) {
            //  Log::warning('Mastya applyCoupon: UNAUTHENTICATED');

            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $platform = $request->input('platform', 'app');

        // Log::info('Mastya applyCoupon: USER AUTHENTICATED', [
        //     'user_id' => $user->id,
        //     'platform' => $platform,
        // ]);

        /*
    |--------------------------------------------------------------------------
    | 1. Get authenticated user's cart
    |--------------------------------------------------------------------------
    */
        $cart = Cart::with('items.product', 'items.weightVariant')
            ->where('user_id', $user->id)
            ->first();

        if (!$cart) {
            Log::warning('Mastya applyCoupon: CART NOT FOUND', [
                'user_id' => $user->id,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Your cart was not found.',
            ], 422);
        }

        Log::info('Mastya applyCoupon: CART LOADED', [
            'cart_id' => $cart->id,
            'user_id' => $user->id,
            'current_coupon_id' => $cart->coupon_id,
            'items_count' => $cart->items->count(),
        ]);

        if ($cart->items->isEmpty()) {
            Log::warning('Mastya applyCoupon: EMPTY CART', [
                'cart_id' => $cart->id,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Your cart is empty.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 2. Calculate eligible cart subtotal
    |--------------------------------------------------------------------------
    */
        $regularItems = $cart->items
            ->filter(function ($item) {
                return !(bool) $item->is_free_offer
                    && empty($item->applied_offer_id);
            })
            ->values();

        Log::info('Mastya applyCoupon: ELIGIBLE CART ITEMS', [
            'cart_id' => $cart->id,
            'eligible_items_count' => $regularItems->count(),
            'items' => $regularItems->map(function ($item) {
                return [
                    'cart_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'variant_id' => $item->weight_variant_id,
                    'quantity' => $item->quantity,
                    'price' => $item->price,
                ];
            })->all(),
        ]);

        if ($regularItems->isEmpty()) {
            Log::warning('Mastya applyCoupon: NO ELIGIBLE PRODUCTS', [
                'cart_id' => $cart->id,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Your cart has no eligible products.',
            ], 422);
        }

        $subtotal = round(
            $regularItems->sum(
                fn($item) => (float) $item->price * (int) $item->quantity
            ),
            2
        );

        Log::info('Mastya applyCoupon: SUBTOTAL CALCULATED', [
            'cart_id' => $cart->id,
            'subtotal' => $subtotal,
        ]);

        if ($subtotal <= 0) {
            Log::warning('Mastya applyCoupon: INVALID SUBTOTAL', [
                'cart_id' => $cart->id,
                'subtotal' => $subtotal,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Invalid cart amount.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 3. Validate delivery address and zone
    |--------------------------------------------------------------------------
    */
        $address = CustomerAddress::where('user_id', $user->id)
            ->where('is_default', 1)
            ->first();

        if (
            !$address ||
            $address->latitude === null ||
            $address->latitude === '' ||
            $address->longitude === null ||
            $address->longitude === ''
        ) {
            Log::warning('Mastya applyCoupon: INVALID DEFAULT ADDRESS', [
                'user_id' => $user->id,
                'address_found' => (bool) $address,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Please select a valid delivery address.',
            ], 422);
        }

        Log::info('Mastya applyCoupon: ADDRESS FOUND', [
            'address_id' => $address->id,
            'user_id' => $user->id,
        ]);

        $zoneResult = $this->deliveryZoneService->checkLocation(
            (float) $address->latitude,
            (float) $address->longitude,
            $subtotal
        );

        Log::info('Mastya applyCoupon: DELIVERY ZONE CHECK', [
            'delivery_available' => $zoneResult['delivery_available'] ?? false,
            'zone_id' => data_get($zoneResult, 'zone.id'),
            'message' => $zoneResult['message'] ?? null,
        ]);

        if (!($zoneResult['delivery_available'] ?? false)) {
            return response()->json([
                'status' => false,
                'message' => $zoneResult['message']
                    ?? 'Delivery is not available at your location.',
            ], 422);
        }

        $zoneId = (int) data_get($zoneResult, 'zone.id', 0);

        if ($zoneId <= 0) {
            Log::error('Mastya applyCoupon: DELIVERY ZONE ID MISSING', [
                'zone_result' => $zoneResult,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to determine your delivery zone.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 4. Find normal coupon OR product offer
    |--------------------------------------------------------------------------
    */
        $query = Coupon::with('deliveryZones')
            ->where('is_active', 1);

        if ($request->filled('offer_id')) {
            $query->where('id', $request->integer('offer_id'))
                ->where('offer_type', 'product');
        } else {
            $query->where('code', $request->input('coupon_code'))
                ->where('offer_type', 'coupon');
        }

        $coupon = $query->first();

        Log::info('Mastya applyCoupon: OFFER LOOKUP', [
            'cart_id' => $cart->id,
            'offer_id_requested' => $request->input('offer_id'),
            'coupon_code_requested' => $request->input('coupon_code'),
            'found' => (bool) $coupon,
            'coupon_id' => $coupon?->id,
            'offer_type' => $coupon?->offer_type,
            'coupon_platform' => $coupon?->platform,
        ]);

        if (!$coupon) {
            Log::warning('Mastya applyCoupon: INVALID COUPON OR OFFER', [
                'offer_id' => $request->input('offer_id'),
                'coupon_code' => $request->input('coupon_code'),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Invalid coupon or offer.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 5. Validate platform and offer dates
    |--------------------------------------------------------------------------
    */
        if (!in_array($coupon->platform, ['both', $platform], true)) {
            Log::warning('Mastya applyCoupon: PLATFORM MISMATCH', [
                'coupon_id' => $coupon->id,
                'coupon_platform' => $coupon->platform,
                'request_platform' => $platform,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'This offer is not available on this platform.',
            ], 422);
        }

        if ($coupon->starts_at && now()->lt($coupon->starts_at)) {
            Log::warning('Mastya applyCoupon: OFFER NOT STARTED', [
                'coupon_id' => $coupon->id,
                'starts_at' => $coupon->starts_at,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'This offer is not yet active.',
            ], 422);
        }

        if ($coupon->expires_at && now()->gt($coupon->expires_at)) {
            Log::warning('Mastya applyCoupon: OFFER EXPIRED', [
                'coupon_id' => $coupon->id,
                'expires_at' => $coupon->expires_at,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'This offer has expired.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 6. Validate delivery-zone restriction
    |--------------------------------------------------------------------------
    */
        $restrictedZoneIds = $coupon->deliveryZones
            ->pluck('id')
            ->map(fn($id) => (int) $id);

        Log::info('Mastya applyCoupon: OFFER ZONE CHECK', [
            'coupon_id' => $coupon->id,
            'customer_zone_id' => $zoneId,
            'restricted_zone_ids' => $restrictedZoneIds->all(),
        ]);

        if (
            $restrictedZoneIds->isNotEmpty() &&
            !$restrictedZoneIds->contains($zoneId)
        ) {
            Log::warning('Mastya applyCoupon: ZONE NOT ALLOWED', [
                'coupon_id' => $coupon->id,
                'zone_id' => $zoneId,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'This offer is not available in your delivery zone.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 7. Validate minimum order amount
    |--------------------------------------------------------------------------
    */
        $minimumOrderAmount = (float) $coupon->minimum_order_amount;

        if ($subtotal < $minimumOrderAmount) {
            Log::warning('Mastya applyCoupon: MINIMUM ORDER NOT MET', [
                'coupon_id' => $coupon->id,
                'subtotal' => $subtotal,
                'minimum_order_amount' => $minimumOrderAmount,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Minimum order amount of ₹'
                    . number_format($minimumOrderAmount, 2)
                    . ' required.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | 8. Validate usage limits
    |--------------------------------------------------------------------------
    */
        if (
            $coupon->usage_limit !== null &&
            (int) $coupon->used_count >= (int) $coupon->usage_limit
        ) {
            Log::warning('Mastya applyCoupon: GLOBAL USAGE LIMIT REACHED', [
                'coupon_id' => $coupon->id,
                'used_count' => $coupon->used_count,
                'usage_limit' => $coupon->usage_limit,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Offer usage limit has been reached.',
            ], 422);
        }

        if ($coupon->user_usage_limit !== null) {
            $used = Order::where('user_id', $user->id)
                ->where('coupon_id', $coupon->id)
                ->whereNotIn('status', ['cancelled', 'returned'])
                ->count();

            Log::info('Mastya applyCoupon: USER USAGE CHECK', [
                'user_id' => $user->id,
                'coupon_id' => $coupon->id,
                'used_count' => $used,
                'user_usage_limit' => $coupon->user_usage_limit,
            ]);

            if ($used >= (int) $coupon->user_usage_limit) {
                return response()->json([
                    'status' => false,
                    'message' => 'You have reached the usage limit for this offer.',
                ], 422);
            }
        }

        /*
    |--------------------------------------------------------------------------
    | 9. PRODUCT OFFER: Save in cart_product_offers only
    |--------------------------------------------------------------------------
    */


        /*
|--------------------------------------------------------------------------
| 9. PRODUCT OFFER: Apply selected offer products separately
|--------------------------------------------------------------------------
*/

        if ($coupon->offer_type === 'product') {

            Log::info('Mastya applyCoupon: ENTERED PRODUCT OFFER BRANCH', [
                'cart_id' => $cart->id,
                'offer_id' => $coupon->id,
            ]);

            // Product offers must be manually selectable.
            if ((bool) $coupon->auto_apply) {
                return response()->json([
                    'status' => false,
                    'message' => 'This product offer is applied automatically.',
                ], 422);
            }

            $request->validate([
                'selected_product_ids' => 'required|array|min:1',
                'selected_product_ids.*' => 'required|integer',
            ]);

            $selectedProductIds = collect(
                $request->input('selected_product_ids')
            )
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            Log::info('Mastya applyCoupon: SELECTED OFFER PRODUCTS', [
                'cart_id' => $cart->id,
                'offer_id' => $coupon->id,
                'selected_product_ids' => $selectedProductIds,
                'regular_subtotal' => $subtotal,
                'zone_id' => $zoneId,
            ]);

            /*
     * Apply the offer using CartOfferService.
     *
     * This creates separate cart_items for offer products
     * and saves their mappings in cart_product_offers.
     *
     * Offer products do NOT need to exist in regularItems.
     */
            try {

                $offerResult = app(\App\Services\CartOfferService::class)
                    ->applySelectedProductOffer(
                        $cart,
                        (int) $coupon->id,
                        $selectedProductIds,
                        $platform,
                        [$zoneId]
                    );

                Log::info('Mastya applyCoupon: PRODUCT OFFER SERVICE RESULT', [
                    'cart_id' => $cart->id,
                    'offer_id' => $coupon->id,
                    'result' => $offerResult,
                ]);

                if (!($offerResult['success'] ?? false)) {
                    return response()->json([
                        'status' => false,
                        'message' => $offerResult['message']
                            ?? 'Unable to apply product offer.',
                    ], 422);
                }

                // Verify saved mappings.
                $savedMappings = DB::table('cart_product_offers')
                    ->where('cart_id', $cart->id)
                    ->where('offer_id', $coupon->id)
                    ->get();

                if ($savedMappings->isEmpty()) {
                    Log::error('Mastya applyCoupon: PRODUCT OFFER MAPPING NOT FOUND', [
                        'cart_id' => $cart->id,
                        'offer_id' => $coupon->id,
                    ]);

                    return response()->json([
                        'status' => false,
                        'message' => 'Unable to save the product offer. Please try again.',
                    ], 500);
                }

                // Refresh cart after adding offer items.
                $cart->refresh();
                $cart->load('items.product', 'items.weightVariant');

                Log::info('Mastya applyCoupon: PRODUCT OFFER APPLIED SUCCESSFULLY', [
                    'cart_id' => $cart->id,
                    'offer_id' => $coupon->id,
                    'saved_mapping_count' => $savedMappings->count(),
                    'cart_item_ids' => $savedMappings
                        ->pluck('cart_item_id')
                        ->values()
                        ->all(),
                ]);

                return response()->json([
                    'status' => true,
                    'message' => $offerResult['message']
                        ?? 'Product offer selected successfully.',
                    'data' => [
                        'cart_id' => $cart->id,
                        'offer_id' => (int) $coupon->id,
                        'offer_type' => 'product',
                        'selection_mode' => $coupon->offer_selection_mode,
                        'selected_product_ids' => $selectedProductIds,
                        'cart_item_ids' => $savedMappings
                            ->pluck('cart_item_id')
                            ->values(),
                        'minimum_order_amount' => $minimumOrderAmount,
                        'regular_subtotal' => $subtotal,
                        'added' => $offerResult['added'] ?? [],
                    ],
                ]);
            } catch (\Throwable $e) {

                Log::error('Mastya applyCoupon: PRODUCT OFFER SAVE EXCEPTION', [
                    'cart_id' => $cart->id,
                    'offer_id' => $coupon->id,
                    'user_id' => $user->id,
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Unable to save the product offer. Please try again.',
                ], 500);
            }
        }


        /*
    |--------------------------------------------------------------------------
    | 10. NORMAL COUPON: Save in carts.coupon_id
    |--------------------------------------------------------------------------
    */
        Log::info('Mastya applyCoupon: ENTERED NORMAL COUPON BRANCH', [
            'cart_id' => $cart->id,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'current_coupon_id' => $cart->coupon_id,
        ]);

        $discount = 0;

        if ($coupon->discount_type === 'percentage') {
            $discount = $subtotal * (float) $coupon->discount_value / 100;

            if ($coupon->maximum_discount_amount !== null) {
                $discount = min(
                    $discount,
                    (float) $coupon->maximum_discount_amount
                );
            }
        } elseif ($coupon->discount_type === 'fixed') {
            $discount = (float) $coupon->discount_value;
        }

        $discount = round(min($discount, $subtotal), 2);

        Log::info('Mastya applyCoupon: DISCOUNT CALCULATED', [
            'cart_id' => $cart->id,
            'coupon_id' => $coupon->id,
            'discount_type' => $coupon->discount_type,
            'discount_value' => $coupon->discount_value,
            'subtotal' => $subtotal,
            'discount' => $discount,
        ]);

        /*
     * IMPORTANT:
     * Update the database table directly. This avoids a model $fillable
     * configuration silently preventing coupon_id from being updated.
     */
        try {
            DB::beginTransaction();

            Log::info('Mastya applyCoupon: SAVING carts.coupon_id', [
                'cart_id' => $cart->id,
                'coupon_id_to_save' => $coupon->id,
            ]);

            $updatedRows = DB::table('carts')
                ->where('id', $cart->id)
                ->where('user_id', $user->id)
                ->update([
                    'coupon_id' => $coupon->id,
                    'updated_at' => now(),
                ]);

            Log::info('Mastya applyCoupon: CART UPDATE QUERY EXECUTED', [
                'cart_id' => $cart->id,
                'coupon_id' => $coupon->id,
                'updated_rows' => $updatedRows,
            ]);

            /*
         * Read back from the database before committing.
         */
            $savedCouponId = DB::table('carts')
                ->where('id', $cart->id)
                ->where('user_id', $user->id)
                ->value('coupon_id');

            Log::info('Mastya applyCoupon: VERIFY SAVED COUPON', [
                'cart_id' => $cart->id,
                'expected_coupon_id' => (int) $coupon->id,
                'actual_coupon_id' => $savedCouponId,
            ]);

            if ((int) $savedCouponId !== (int) $coupon->id) {
                DB::rollBack();

                Log::error('Mastya applyCoupon: COUPON ID VERIFICATION FAILED', [
                    'cart_id' => $cart->id,
                    'expected_coupon_id' => (int) $coupon->id,
                    'actual_coupon_id' => $savedCouponId,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Coupon could not be saved to your cart.',
                    'data' => [
                        'cart_id' => $cart->id,
                        'expected_coupon_id' => (int) $coupon->id,
                        'saved_coupon_id' => $savedCouponId,
                    ],
                ], 500);
            }

            DB::commit();

            Log::info('Mastya applyCoupon: NORMAL COUPON APPLIED SUCCESSFULLY', [
                'cart_id' => $cart->id,
                'user_id' => $user->id,
                'coupon_id' => $coupon->id,
                'saved_coupon_id' => $savedCouponId,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Coupon applied successfully.',
                'data' => [
                    'cart_id' => $cart->id,
                    'coupon_id' => (int) $savedCouponId,
                    'coupon_code' => $coupon->code,
                    'offer_type' => 'coupon',
                    'discount_type' => $coupon->discount_type,
                    'discount_value' => (float) $coupon->discount_value,
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'final_amount' => round($subtotal - $discount, 2),
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Mastya applyCoupon: DATABASE SAVE EXCEPTION', [
                'cart_id' => $cart->id,
                'user_id' => $user->id,
                'coupon_id' => $coupon->id,
                'exception' => get_class($e),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to apply coupon. Please try again.',
            ], 500);
        }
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




    public function coupons(Request $request)
    {
        $platform = $request->input('platform', 'app');

        if (!in_array($platform, ['app', 'website', 'both'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid platform. Use app, website or both.',
            ], 422);
        }

        $cart = Cart::with('items')
            ->where('user_id', auth()->id())
            ->first();

        // Exclude legacy offer-only cart items from the cart total.
        $cartTotal = $cart
            ? $cart->items
            ->filter(function ($item) {
                return !(bool) $item->is_free_offer
                    && empty($item->applied_offer_id);
            })
            ->sum(fn($item) => (float) $item->price * (int) $item->quantity)
            : 0;

        $allowedPlatforms = $platform === 'both'
            ? ['app', 'website', 'both']
            : [$platform, 'both'];

        $coupons = Coupon::with([
            'product',
            'productVariant',
            'deliveryZones',
        ])
            ->where('is_active', true)
            ->where('offer_type', 'coupon')
            ->whereIn('platform', $allowedPlatforms)
            ->where(function ($q) {
                $q->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now());
            })
            ->get()
            ->map(function ($coupon) use ($cartTotal) {
                $minimumOrderAmount = (float) (
                    $coupon->minimum_order_amount ?? 0
                );

                $isApplicable = $cartTotal >= $minimumOrderAmount;

                return [
                    'id' => $coupon->id,
                    'code' => $coupon->code,

                    'offer_type' => $coupon->offer_type,
                    'platform' => $coupon->platform,

                    'discount_type' => $coupon->discount_type,
                    'discount_value' => (float) $coupon->discount_value,
                    'maximum_discount_amount' =>
                    $coupon->maximum_discount_amount !== null
                        ? (float) $coupon->maximum_discount_amount
                        : null,

                    'minimum_order_amount' => $minimumOrderAmount,
                    'expires_at' => $coupon->expires_at,

                    'is_applicable' => $isApplicable,
                    'message' => $isApplicable
                        ? 'Coupon applicable'
                        : 'Add ₹' . number_format(
                            max(0, $minimumOrderAmount - $cartTotal),
                            2
                        ) . ' more to use this coupon',

                    'product_id' => $coupon->product_id,
                    'product_name' => optional($coupon->product)->name,
                    'product_variant_id' => $coupon->product_variant_id,

                    'offer_quantity' => $coupon->offer_quantity !== null
                        ? (float) $coupon->offer_quantity
                        : null,

                    'offer_unit' => $coupon->offer_unit,

                    'offer_price' => $coupon->offer_price !== null
                        ? (float) $coupon->offer_price
                        : null,

                    'is_free_product' => (bool) $coupon->is_free_product,

                    'delivery_zone_ids' => $coupon->deliveryZones
                        ->pluck('id')
                        ->map(fn($id) => (int) $id)
                        ->values(),
                ];
            })
            ->values();

        return response()->json([
            'status' => true,
            'message' => 'Coupons fetched successfully',
            'data' => [
                'platform' => $platform,
                'cart_total' => round($cartTotal, 2),
                'coupons' => $coupons,
            ],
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

            Log::error('Cart count error', [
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

            Log::info(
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

                Log::error(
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

            Log::error(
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
