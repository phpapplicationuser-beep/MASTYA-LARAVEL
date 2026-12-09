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
use Illuminate\Support\Facades\Log;
use App\Services\CartBillService;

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

            // Get the customer's default delivery address.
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
                $address->longitude === null
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'LOCATION_REQUIRED',
                    'message' => 'Please update your delivery address location before adding this product.',
                ], 422);
            }

            // Check delivery availability.
            $availability = app(DeliveryAvailabilityService::class)
                ->check(
                    $address->latitude,
                    $address->longitude
                );

            $availableZoneIds = collect(
                $availability['zone_ids'] ?? []
            )->map(fn($id) => (int) $id)->unique()->values();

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

            // Get product and selected variant.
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

            // Get available inventory for the customer's delivery zones.
            $zoneInventory = $variant->inventories()
                ->whereIn('delivery_zone_id', $availableZoneIds->all())
                ->where('stock_status', '!=', 'out_of_stock')
                ->orderByDesc('stock')
                ->first();

            if (
                !$zoneInventory ||
                (int) $zoneInventory->stock <= 0
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.',
                ], 422);
            }

            if (
                $variant->manage_stock &&
                (int) $request->quantity > (int) $zoneInventory->stock
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'INSUFFICIENT_STOCK',
                    'available_stock' => (int) $zoneInventory->stock,
                    'requested_quantity' => (int) $request->quantity,
                    'message' => 'Only ' . (int) $zoneInventory->stock
                        . ' item(s) are available in your selected delivery location.',
                ], 422);
            }

            // Create or retrieve the customer's cart.
            $cart = Cart::firstOrCreate(
                ['user_id' => $user->id],
                ['coupon_id' => null]
            );

            $price = $variant->price;

            // Find the existing regular item, not a free offer item.
            $itemQuery = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $product->id)
                ->where('weight_variant_id', $variant->id)
                ->where('is_free_offer', 0);

            if ($request->filled('cutting_style_id')) {
                $itemQuery->where(
                    'cutting_style_id',
                    $request->cutting_style_id
                );
            } else {
                $itemQuery->whereNull('cutting_style_id');
            }

            $item = $itemQuery->first();

            if ($item) {
                $newQuantity = (int) $item->quantity
                    + (int) $request->quantity;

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

                $item->quantity = $newQuantity;
                $item->price = $price;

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
                    'quantity' => (int) $request->quantity,
                    'size' => $request->size,
                    'price' => $price,
                    'note' => $request->note,
                    'is_free_offer' => 0,
                    'applied_offer_id' => null,
                ]);
            }

            /*
         * Synchronize automatic offers AFTER saving the regular item.
         *
         * The service creates a separate cart item for a qualifying
         * free product, with price = 0 and is_free_offer = 1.
         */
            $offerSync = app(CartOfferService::class)
                ->syncAutoFreeProducts(
                    $cart->fresh(),
                    $address,
                    $platform,
                    $availableZoneIds
                );

            $cart = Cart::where('id', $cart->id)
                ->where('user_id', $user->id)
                ->with('items')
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
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::error('Cart Add Error', [
                'user_id' => auth()->id(),
                'product_id' => $request->product_id,
                'variant_id' => $request->weight_variant_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to add product to cart.',
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }


    public function addold(Request $request)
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

    public function listing(Request $request)
    {
        $user = auth()->user();
        $platform = $request->input('platform', 'both');

        if (!in_array($platform, ['app', 'website', 'both'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid platform. Use app, website or both.',
            ], 422);
        }

        /*
    |--------------------------------------------------------------------------
    | GET CART
    |--------------------------------------------------------------------------
    */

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
            'delivery_fee' => 0,
            'delivery_distance' => null,
            'discount' => 0,
            'product_offer_savings' => 0,
            'taxes' => 0,
            'grand_total' => 0,
        ];

        if (!$cart || $cart->items->isEmpty()) {
            return response()->json([
                'status' => true,
                'deliver_to' => null,
                'delivery_available' => false,
                'delivery_message' => null,
                'delivery_location' => [
                    'latitude' => null,
                    'longitude' => null,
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
                'applied_offer' => null,
                'bill_summary' => $emptyBill,
                'total_amount' => 0,
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | SETTINGS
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
    | DEFAULT ADDRESS
    |--------------------------------------------------------------------------
    */

        $defaultAddress = CustomerAddress::where('user_id', $user->id)
            ->where('is_default', 1)
            ->first();

        /*
    |--------------------------------------------------------------------------
    | REGULAR CART ITEMS
    |--------------------------------------------------------------------------
    |
    | cart_product_offers links an offer to an existing cart item.
    | It does not create another item or change its quantity.
    |
    | Exclude any legacy offer-only rows to avoid double-counting them.
    |--------------------------------------------------------------------------
    */

        $regularItems = $cart->items
            ->filter(function ($item) {
                return !(bool) $item->is_free_offer
                    && empty($item->applied_offer_id);
            })
            ->values();

        $items = [];
        $itemTotal = 0;

        foreach ($regularItems as $item) {
            $weightVariant = $item->weightVariant;
            $cuttingStyle = $item->cuttingStyle;

            $subtotal = round(
                (float) $item->price * (int) $item->quantity,
                2
            );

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

                'quantity' => (int) $item->quantity,
                'price' => (float) $item->price,
                'subtotal' => $subtotal,
                'note' => $item->note,
            ];
        }

        $itemTotal = round($itemTotal, 2);

        /*
    |--------------------------------------------------------------------------
    | DELIVERY LOCATION AND CHARGE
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
            $deliveryLat = (float) $defaultAddress->latitude;
            $deliveryLng = (float) $defaultAddress->longitude;

            $result = $this->deliveryZoneService->checkLocation(
                $deliveryLat,
                $deliveryLng,
                $itemTotal
            );

            $deliveryAvailable = (bool) (
                $result['delivery_available'] ?? false
            );

            $deliveryMessage = $result['message'] ?? null;
            $deliveryZone = $result['zone'] ?? null;
            $deliveryDistance = $result['distance'] ?? null;
            $deliveryRule = $result['distance_rule'] ?? null;

            $minimumOrderAmount = (float) (
                $result['minimum_order_amount'] ?? 0
            );

            $minimumOrderMet = (bool) (
                $result['minimum_order_met'] ?? true
            );

            $deliveryFee = (float) (
                $result['delivery_charge'] ?? 0
            );

            if ($deliveryAvailable && $deliveryRule) {
                $ruleCharge = (float) (
                    $deliveryRule['delivery_charge'] ?? 0
                );

                $freeDeliveryAbove =
                    $deliveryRule['free_delivery_above'] ?? null;

                if (
                    $freeDeliveryAbove !== null &&
                    $itemTotal >= (float) $freeDeliveryAbove
                ) {
                    $deliveryFee = 0;
                } else {
                    $deliveryFee = $ruleCharge;
                }
            }
        }

        $deliveryFee = round($deliveryFee, 2);
        $deliveryZoneId = (int) data_get($deliveryZone, 'id', 0);

        /*
    |--------------------------------------------------------------------------
    | FETCH AVAILABLE PRODUCT OFFERS
    |--------------------------------------------------------------------------
    */

        $allowedPlatforms = $platform === 'both'
            ? ['app', 'website', 'both']
            : [$platform, 'both'];

        $productOffers = Coupon::with('deliveryZones')
            ->where('is_active', 1)
            ->where('offer_type', 'product')
            ->whereIn('platform', $allowedPlatforms)
            ->where(function ($query) {
                $query->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now());
            })
            ->get();

        /*
    |--------------------------------------------------------------------------
    | READ APPLIED OFFER MAPPINGS
    |--------------------------------------------------------------------------
    |
    | Example:
    | cart_id = 3
    | offer_id = 10
    | cart_item_id = 1634
    |--------------------------------------------------------------------------
    */

        $appliedMappings = CartProductOffer::with('offer')
            ->where('cart_id', $cart->id)
            ->get()
            ->filter(function ($mapping) use ($regularItems) {
                return $regularItems->contains(
                    'id',
                    (int) $mapping->cart_item_id
                );
            })
            ->values();

        $availableOffers = [];
        $offerDetails = [];

        /*
    |--------------------------------------------------------------------------
    | BUILD OFFER DETAILS
    |--------------------------------------------------------------------------
    |
    | Use coupon_offer_products as the primary configuration source.
    | Fall back to legacy fields on coupons when no configuration row exists.
    |--------------------------------------------------------------------------
    */

        foreach ($productOffers as $offer) {
            $restrictedZoneIds = $offer->deliveryZones
                ->pluck('id')
                ->map(fn($id) => (int) $id);

            if (
                $restrictedZoneIds->isNotEmpty() &&
                (
                    $deliveryZoneId === 0 ||
                    !$restrictedZoneIds->contains($deliveryZoneId)
                )
            ) {
                continue;
            }

            $configs = CouponOfferProduct::where(
                'coupon_id',
                $offer->id
            )->get();

            if ($configs->isEmpty() && $offer->product_id) {
                $configs = collect([
                    (object) [
                        'product_id' => $offer->product_id,
                        'product_variant_id' =>
                        $offer->product_variant_id,
                        'is_free_product' => $offer->is_free_product,
                        'offer_quantity' => $offer->offer_quantity,
                        'offer_unit' => $offer->offer_unit,
                        'offer_price' => $offer->offer_price,
                    ],
                ]);
            }

            foreach ($configs as $config) {
                $productId = (int) ($config->product_id ?? 0);

                if ($productId <= 0) {
                    continue;
                }

                $configuredVariantId =
                    $config->product_variant_id
                    ?? $offer->product_variant_id
                    ?? null;

                $matchingItems = $regularItems->filter(
                    function ($item) use (
                        $productId,
                        $configuredVariantId
                    ) {
                        if ((int) $item->product_id !== $productId) {
                            return false;
                        }

                        if (
                            $configuredVariantId !== null &&
                            (int) $item->weight_variant_id !==
                            (int) $configuredVariantId
                        ) {
                            return false;
                        }

                        return true;
                    }
                );

                if ($matchingItems->isEmpty()) {
                    continue;
                }

                $isFree = (bool) (
                    $config->is_free_product
                    ?? $offer->is_free_product
                    ?? false
                );

                $offerQuantity = max(
                    1,
                    (float) (
                        $config->offer_quantity
                        ?? $offer->offer_quantity
                        ?? 1
                    )
                );

                $offerPrice = (float) (
                    $config->offer_price
                    ?? $offer->offer_price
                    ?? 0
                );

                $minimumOfferOrder = (float) (
                    $offer->minimum_order_amount ?? 0
                );

                $isApplicable = $itemTotal >= $minimumOfferOrder;

                /*
             * Calculate the offer's benefit for the configured quantity.
             *
             * Example:
             * Existing quantity = 3
             * Unit price = ₹380
             * Free offer quantity = 1
             * Savings = ₹380, not ₹1,140.
             */
                $eligibleQuantity = 0;
                $originalAmount = 0;
                $offerAmount = 0;

                foreach ($matchingItems as $matchingItem) {
                    $eligibleQty = min(
                        (float) $matchingItem->quantity,
                        $offerQuantity
                    );

                    if ($eligibleQty <= 0) {
                        continue;
                    }

                    $eligibleQuantity += $eligibleQty;

                    $originalAmount +=
                        $eligibleQty * (float) $matchingItem->price;
                }

                if ($eligibleQuantity <= 0) {
                    continue;
                }

                $originalAmount = round($originalAmount, 2);

                // The configured offer price is the price for the offer quantity.
                $offerAmount = $isFree ? 0 : $offerPrice;

                $offerAmount = min($offerAmount, $originalAmount);

                $saving = round(
                    max(0, $originalAmount - $offerAmount),
                    2
                );

                $offerMessage = $isApplicable
                    ? 'Offer available'
                    : 'Add ₹' . number_format(
                        max(0, $minimumOfferOrder - $itemTotal),
                        2
                    ) . ' more to use this offer';

                $matchingCartItemIds = $matchingItems
                    ->pluck('id')
                    ->map(fn($id) => (int) $id)
                    ->all();

                $detailKey = $offer->id . ':' . $productId;

                $detail = [
                    'id' => $offer->id,
                    'offer_id' => $offer->id,

                    'title' => $isFree
                        ? 'Free product offer'
                        : 'Special product offer',

                    'name' => $isFree
                        ? 'Free product offer'
                        : 'Special product offer',

                    'product_id' => $productId,
                    'product_variant_id' => $configuredVariantId,

                    'product_name' => optional(
                        $matchingItems->first()->product
                    )->name,

                    'offer_type' => 'product',
                    'platform' => $offer->platform,

                    'offer_quantity' => $offerQuantity,
                    'offer_unit' => $config->offer_unit
                        ?? $offer->offer_unit,

                    'offer_price' => $isFree ? 0 : $offerPrice,
                    'is_free_product' => $isFree,

                    'minimum_order_amount' => $minimumOfferOrder,

                    'original_amount' => $originalAmount,
                    'offer_amount' => round($offerAmount, 2),
                    'savings' => $saving,

                    'eligible_quantity' => $eligibleQuantity,

                    'is_applicable' => $isApplicable,
                    'message' => $offerMessage,

                    // Useful for identifying which existing cart item matches.
                    'cart_item_ids' => $matchingCartItemIds,
                ];

                $offerDetails[$detailKey] = $detail;
                $availableOffers[] = $detail;
            }
        }

        /*
    |--------------------------------------------------------------------------
    | FIND ACTUALLY APPLIED OFFER
    |--------------------------------------------------------------------------
    |
    | Only offers with a cart_product_offers mapping are considered applied.
    | An offer appearing in product_offers alone does not reduce the bill.
    |--------------------------------------------------------------------------
    */

        $appliedOfferCandidates = [];
        $productOfferSavings = 0;

        foreach ($appliedMappings as $mapping) {
            $offer = $mapping->offer;

            if (!$offer || !$offer->is_active) {
                continue;
            }

            if (
                $offer->offer_type !== 'product' ||
                !in_array($offer->platform, $allowedPlatforms, true)
            ) {
                continue;
            }

            if (
                $offer->starts_at &&
                now()->lt($offer->starts_at)
            ) {
                continue;
            }

            if (
                $offer->expires_at &&
                now()->gt($offer->expires_at)
            ) {
                continue;
            }

            $mappingItem = $regularItems->firstWhere(
                'id',
                (int) $mapping->cart_item_id
            );

            if (!$mappingItem) {
                continue;
            }

            /*
         * Find the offer configuration for this mapped product/variant.
         */
            $configs = CouponOfferProduct::where(
                'coupon_id',
                $offer->id
            )->get();

            if ($configs->isEmpty() && $offer->product_id) {
                $configs = collect([
                    (object) [
                        'product_id' => $offer->product_id,
                        'product_variant_id' =>
                        $offer->product_variant_id,
                        'is_free_product' => $offer->is_free_product,
                        'offer_quantity' => $offer->offer_quantity,
                        'offer_unit' => $offer->offer_unit,
                        'offer_price' => $offer->offer_price,
                    ],
                ]);
            }

            $config = $configs->first(function ($config) use (
                $mappingItem,
                $offer
            ) {
                if (
                    (int) ($config->product_id ?? 0) !==
                    (int) $mappingItem->product_id
                ) {
                    return false;
                }

                $variantId = $config->product_variant_id
                    ?? $offer->product_variant_id
                    ?? null;

                return $variantId === null ||
                    (int) $variantId ===
                    (int) $mappingItem->weight_variant_id;
            });

            if (!$config) {
                continue;
            }

            /*
         * Check delivery-zone restrictions for the applied offer.
         */
            $restrictedZoneIds = $offer->deliveryZones()
                ->pluck('delivery_zones.id')
                ->map(fn($id) => (int) $id);

            if (
                $restrictedZoneIds->isNotEmpty() &&
                (
                    $deliveryZoneId === 0 ||
                    !$restrictedZoneIds->contains($deliveryZoneId)
                )
            ) {
                continue;
            }

            $minimumOfferOrder = (float) (
                $offer->minimum_order_amount ?? 0
            );

            if ($itemTotal < $minimumOfferOrder) {
                continue;
            }

            $isFree = (bool) (
                $config->is_free_product
                ?? $offer->is_free_product
                ?? false
            );

            $offerQuantity = max(
                1,
                (float) (
                    $config->offer_quantity
                    ?? $offer->offer_quantity
                    ?? 1
                )
            );

            $offerPrice = (float) (
                $config->offer_price
                ?? $offer->offer_price
                ?? 0
            );

            $eligibleQuantity = min(
                (float) $mappingItem->quantity,
                $offerQuantity
            );

            $originalAmount = round(
                $eligibleQuantity * (float) $mappingItem->price,
                2
            );

            $offerAmount = $isFree ? 0 : min(
                $offerPrice,
                $originalAmount
            );

            $saving = round(
                max(0, $originalAmount - $offerAmount),
                2
            );

            $detailKey = $offer->id . ':' . $mappingItem->product_id;

            $appliedDetail = $offerDetails[$detailKey] ?? [
                'id' => $offer->id,
                'offer_id' => $offer->id,
                'title' => $isFree
                    ? 'Free product offer'
                    : 'Special product offer',
                'name' => $isFree
                    ? 'Free product offer'
                    : 'Special product offer',
                'product_id' => $mappingItem->product_id,
                'product_variant_id' => $mappingItem->weight_variant_id,
                'product_name' => optional($mappingItem->product)->name,
                'offer_type' => 'product',
                'platform' => $offer->platform,
                'offer_quantity' => $offerQuantity,
                'offer_unit' => $config->offer_unit ?? $offer->offer_unit,
                'offer_price' => $isFree ? 0 : $offerPrice,
                'is_free_product' => $isFree,
                'minimum_order_amount' => $minimumOfferOrder,
                'original_amount' => $originalAmount,
                'offer_amount' => round($offerAmount, 2),
                'savings' => $saving,
                'eligible_quantity' => $eligibleQuantity,
                'is_applicable' => true,
                'message' => 'Offer applied',
                'cart_item_ids' => [(int) $mappingItem->id],
            ];

            // Include the specific mapping in the applied-offer response.
            $appliedDetail['cart_item_id'] = (int) $mappingItem->id;
            $appliedDetail['applied'] = true;
            $appliedDetail['message'] = 'Offer applied';

            $appliedOfferCandidates[] = $appliedDetail;
            $productOfferSavings += $saving;
        }

        $productOfferSavings = round($productOfferSavings, 2);

        /*
    |--------------------------------------------------------------------------
    | APPLIED OFFER RESPONSE
    |--------------------------------------------------------------------------
    |
    | The existing API uses a singular applied_offer field.
    | The savings total includes all valid mapped offers.
    |--------------------------------------------------------------------------
    */
        $appliedProductOffers = array_values($appliedOfferCandidates);
        /*
    |--------------------------------------------------------------------------
    | NORMAL COUPON DISCOUNT
    |--------------------------------------------------------------------------
    */

        /*
|--------------------------------------------------------------------------
| NORMAL COUPON DISCOUNT
|--------------------------------------------------------------------------
|
| Return coupon data only when offer_type = 'coupon'.
| Product offers are returned separately through applied_offer.
|--------------------------------------------------------------------------
*/

        $discount = 0;
        $couponData = null;

        if ($cart->coupon && $cart->coupon->offer_type === 'coupon') {
            $coupon = $cart->coupon;

            $couponPlatformValid = in_array(
                $coupon->platform,
                $allowedPlatforms,
                true
            );

            $couponValid =
                (bool) $coupon->is_active &&
                $couponPlatformValid &&
                (!$coupon->starts_at || now()->gte($coupon->starts_at)) &&
                (!$coupon->expires_at || now()->lte($coupon->expires_at));

            if ($couponValid) {
                if ($coupon->discount_type === 'percentage') {
                    $discount = (
                        $itemTotal * (float) $coupon->discount_value
                    ) / 100;

                    if ($coupon->maximum_discount_amount !== null) {
                        $discount = min(
                            $discount,
                            (float) $coupon->maximum_discount_amount
                        );
                    }
                } elseif ($coupon->discount_type === 'fixed') {
                    $discount = (float) $coupon->discount_value;
                }

                $discount = round(
                    min($discount, $itemTotal),
                    2
                );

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

        $taxableAmount = max(
            0,
            $itemTotal - $discount - $productOfferSavings
        );

        $tax = 0;

        if ((float) ($settings->tax_percentage ?? 0) > 0) {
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
                $itemTotal +
                    $deliveryFee +
                    $tax -
                    $discount -
                    $productOfferSavings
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
                'id' => $deliveryRule['id'] ?? null,
                'from_km' => (float) ($deliveryRule['from_km'] ?? 0),
                'to_km' => (float) ($deliveryRule['to_km'] ?? 0),

                'minimum_order_amount' => (float) (
                    $deliveryRule['minimum_order_amount'] ?? 0
                ),

                'delivery_charge' => (float) (
                    $deliveryRule['delivery_charge'] ?? 0
                ),

                'free_delivery_above' => ($deliveryRule['free_delivery_above'] ?? null) !== null
                    ? (float) $deliveryRule['free_delivery_above']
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

            'delivery_available' => $deliveryAvailable,
            'delivery_message' => $deliveryMessage,

            'delivery_location' => [
                'latitude' => $deliveryLat,
                'longitude' => $deliveryLng,
            ],

            'delivery_zone' => $deliveryZone,
            'delivery_distance' => $deliveryDistance,
            'delivery_rule' => $deliveryRuleResponse,

            'minimum_order' => [
                'amount' => round($minimumOrderAmount, 2),
                'cart_amount' => $itemTotal,
                'met' => $minimumOrderMet,
                'remaining' => round(
                    max(0, $minimumOrderAmount - $itemTotal),
                    2
                ),
            ],

            'minimum_order_amount' => round($minimumOrderAmount, 2),
            'minimum_order_met' => $minimumOrderMet,

            'coupon' => $couponData,

            'cart_items_count' => count($items),
            'cart_items' => $items,

            'product_offers' => $availableOffers,

            // Offer actually linked in cart_product_offers.
            // All offers actually linked in cart_product_offers.
            'applied_offer' => $appliedProductOffers,

            // Backward compatibility: keep the existing singular field.

            'bill_summary' => [
                'item_total' => $itemTotal,
                'delivery_fee' => $deliveryFee,
                'delivery_distance' => $deliveryDistance,
                'discount' => round($discount, 2),
                'product_offer_savings' => $productOfferSavings,
                'taxes' => $tax,
                'grand_total' => $grandTotal,
            ],

            'total_amount' => $grandTotal,
        ]);
    }

    public function listingold(Request $request)
    {
        $user = auth()->user();

        $platform = $request->input('platform', 'both');

        if (!in_array($platform, ['app', 'website', 'both'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid platform. Use app, website or both.',
            ], 422);
        }
        /*
|--------------------------------------------------------------------------
| DEFAULT DELIVERY VALUES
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

        $defaultAddress = CustomerAddress::where(
            'user_id',
            $user->id
        )
            ->where('is_default', 1)
            ->first();

        /*
    |--------------------------------------------------------------------------
    | CART ITEMS AND ITEM TOTAL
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

                'quantity' => (int) $item->quantity,
                'price' => (float) $item->price,
                'subtotal' => round($subtotal, 2),
                'note' => $item->note,
            ];
        }

        $itemTotal = round($itemTotal, 2);



        $productOffers = Coupon::with('deliveryZones')
            ->where('is_active', true)
            ->where('offer_type', 'product')
            ->where(function ($q) {
                $q->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now());
            })
            ->whereIn('platform', $platform === 'both'
                ? ['app', 'website', 'both']
                : [$platform, 'both'])
            ->get();


        $availableOffers = [];
        $productOfferSavings = 0;
        $appliedProductOffer = null;

        foreach ($productOffers as $offer) {
            $matchingItems = $cart->items->filter(function ($item) use ($offer) {
                return (int) $item->product_id === (int) $offer->product_id
                    && (
                        !$offer->product_variant_id ||
                        (int) $item->weight_variant_id ===
                        (int) $offer->product_variant_id
                    );
            });

            if ($matchingItems->isEmpty()) {
                continue;
            }

            $offerZones = $offer->deliveryZones->pluck('id')
                ->map(fn($id) => (int) $id);

            if (
                $offerZones->isNotEmpty() &&
                (!$deliveryZone ||
                    !$offerZones->contains((int) data_get($deliveryZone, 'id')))
            ) {
                continue;
            }

            $quantity = (float) $offer->offer_quantity;
            $offerPrice = (float) ($offer->offer_price ?? 0);

            $originalAmount = 0;
            $offerAmount = 0;

            foreach ($matchingItems as $item) {
                $itemQty = (int) $item->quantity;
                $unitPrice = (float) $item->price;

                // Offer quantity is measured in cart-item quantity units.
                $eligibleGroups = $quantity > 0
                    ? (int) floor($itemQty / $quantity)
                    : 0;

                $eligibleQty = $eligibleGroups * $quantity;

                $originalAmount += $eligibleQty * $unitPrice;

                if ($offer->is_free_product) {
                    $offerAmount += 0;
                } else {
                    $offerAmount += $eligibleGroups * $offerPrice;
                }
            }

            $saving = round(
                max(0, $originalAmount - $offerAmount),
                2
            );

            $availableOffers[] = [
                'offer_id' => $offer->id,
                'product_id' => $offer->product_id,
                'product_variant_id' => $offer->product_variant_id,
                'offer_quantity' => $quantity,
                'offer_unit' => $offer->offer_unit,
                'offer_price' => $offer->offer_price !== null
                    ? (float) $offer->offer_price
                    : null,
                'is_free_product' => (bool) $offer->is_free_product,
                'original_amount' => round($originalAmount, 2),
                'offer_amount' => round($offerAmount, 2),
                'savings' => $saving,
                'is_applicable' => $itemTotal >=
                    (float) $offer->minimum_order_amount,
                'message' => $itemTotal >=
                    (float) $offer->minimum_order_amount
                    ? 'Offer available'
                    : 'Add ₹' . number_format(
                        $offer->minimum_order_amount - $itemTotal,
                        2
                    ) . ' more to use this offer',
            ];
        }

        if (
            $cart->coupon &&
            $cart->coupon->offer_type === 'product'
        ) {
            $appliedProductOffer = collect($availableOffers)->firstWhere(
                'offer_id',
                $cart->coupon->id
            );
        }

        if ($appliedProductOffer) {
            $productOfferSavings = $appliedProductOffer['savings'];
        }

        /*
    |--------------------------------------------------------------------------
    | DEFAULT DELIVERY VALUES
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
        } else {
            /*
        |--------------------------------------------------------------------------
        | VALIDATE ADDRESS COORDINATES
        |--------------------------------------------------------------------------
        */

            if (
                $defaultAddress->latitude === null ||
                $defaultAddress->latitude === '' ||
                $defaultAddress->longitude === null ||
                $defaultAddress->longitude === ''
            ) {
                $deliveryMessage =
                    'Unable to determine delivery location.';

                $minimumOrderMet = false;
            } else {
                /*
            |--------------------------------------------------------------------------
            | CUSTOMER DELIVERY LOCATION
            |--------------------------------------------------------------------------
            */

                $deliveryLat = (float) $defaultAddress->latitude;
                $deliveryLng = (float) $defaultAddress->longitude;

                /*
            |--------------------------------------------------------------------------
            | REUSABLE DELIVERY AVAILABILITY SERVICE
            |--------------------------------------------------------------------------
            |
            | The service handles:
            | 1. Active delivery zones
            | 2. Paused zones
            | 3. Google driving distance
            | 4. Distance-rule matching
            | 5. Minimum order amount
            | 6. Delivery charges
            | 7. Free delivery threshold
            |
            */

                $result = $this->deliveryZoneService->checkLocation(
                    $deliveryLat,
                    $deliveryLng,
                    $itemTotal
                );
                // \Illuminate\Support\Facades\Log::info(
                //     'MASTYA DELIVERY CHECK RESULT',
                //     [
                //         'customer_latitude' => $deliveryLat,
                //         'customer_longitude' => $deliveryLng,
                //         'cart_total' => $itemTotal,
                //         'delivery_result' => $result,
                //     ]
                // );
                /*
            |--------------------------------------------------------------------------
            | APPLY SERVICE RESPONSE
            |--------------------------------------------------------------------------
            */

                /*
    |--------------------------------------------------------------------------
    | APPLY SERVICE RESPONSE
    |--------------------------------------------------------------------------
    */

                $deliveryAvailable = (bool) $result['delivery_available'];

                $deliveryMessage = $result['message'] ?? null;

                $deliveryZone = $result['zone'] ?? null;

                $deliveryDistance = $result['distance'] ?? null;

                $deliveryRule = $result['distance_rule'] ?? null;

                $minimumOrderAmount = (float) ($result['minimum_order_amount'] ?? 0);

                $minimumOrderMet = (bool) ($result['minimum_order_met'] ?? true);

                // Calculate delivery fee using the matched distance rule
                $deliveryFee = (float) ($result['delivery_charge'] ?? 0);

                if ($deliveryAvailable && $deliveryRule) {

                    $ruleCharge = (float) ($deliveryRule['delivery_charge'] ?? 0);

                    $freeDeliveryAbove = $deliveryRule['free_delivery_above'] ?? null;

                    if (
                        $freeDeliveryAbove !== null &&
                        $itemTotal >= (float) $freeDeliveryAbove
                    ) {
                        $deliveryFee = 0;
                    } else {
                        $deliveryFee = $ruleCharge;
                    }
                }
                // $deliveryAvailable =
                //     (bool) $result['delivery_available'];

                // $deliveryMessage =
                //     $result['message'];

                // $deliveryZone =
                //     $result['zone'];

                // $deliveryDistance =
                //     $result['distance'];

                // $deliveryRule =
                //     $result['distance_rule'];

                // $deliveryFee =
                //     (float) $result['delivery_charge'];

                // $minimumOrderAmount =
                //     (float) $result['minimum_order_amount'];

                // $minimumOrderMet =
                //     (bool) $result['minimum_order_met'];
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
                $coupon->is_active &&
                (
                    $platform === 'both' ||
                    in_array($coupon->platform, [$platform, 'both'], true)
                ) &&
                (!$coupon->starts_at || now()->gte($coupon->starts_at)) &&
                (!$coupon->expires_at || now()->lte($coupon->expires_at));

            if ($couponValid) {

                if ($coupon->offer_type === 'product') {
                    // Product offer savings are calculated separately.
                    $discount = 0;

                    if ($appliedProductOffer) {
                        $discount = $productOfferSavings;
                        $couponData = [
                            'offer_id' => $coupon->id,
                            'offer_type' => 'product',
                            'product_id' => $coupon->product_id,
                            'discount_amount' => $discount,
                            'offer_price' => $coupon->offer_price,
                            'is_free_product' => (bool) $coupon->is_free_product,
                        ];
                    }
                } else {
                    if ($coupon->discount_type === 'percentage') {
                        $discount = $itemTotal *
                            (float) $coupon->discount_value / 100;

                        if ($coupon->maximum_discount_amount !== null) {
                            $discount = min(
                                $discount,
                                (float) $coupon->maximum_discount_amount
                            );
                        }
                    } elseif ($coupon->discount_type === 'fixed') {
                        $discount = (float) $coupon->discount_value;
                    }

                    $discount = round(min($discount, $itemTotal), 2);

                    $couponData = [
                        'coupon_id' => $coupon->id,
                        'coupon_code' => $coupon->code,
                        'offer_type' => 'coupon',
                        'discount_type' => $coupon->discount_type,
                        'discount_value' => (float) $coupon->discount_value,
                        'discount_amount' => $discount,
                    ];
                }


                //     /*
                // |--------------------------------------------------------------------------
                // | PERCENTAGE DISCOUNT
                // |--------------------------------------------------------------------------
                // */

                //     if ($coupon->discount_type === 'percentage') {
                //         $discount = (
                //             $itemTotal *
                //             (float) $coupon->discount_value
                //         ) / 100;
                //     } elseif ($coupon->discount_type === 'fixed') {
                //         /*
                //     |--------------------------------------------------------------------------
                //     | FIXED DISCOUNT
                //     |--------------------------------------------------------------------------
                //     */

                //         $discount = (float) $coupon->discount_value;
                //     }

                //     /*
                // |--------------------------------------------------------------------------
                // | DISCOUNT CANNOT EXCEED ITEM TOTAL
                // |--------------------------------------------------------------------------
                // */

                //     $discount = min($discount, $itemTotal);
                //     $discount = round($discount, 2);

                //     $couponData = [
                //         'coupon_id' => $coupon->id,
                //         'coupon_code' => $coupon->code,
                //         'discount_type' => $coupon->discount_type,
                //         'discount_value' => $coupon->discount_value,
                //         'discount_amount' => $discount,
                //     ];
            }
        }

        /*
    |--------------------------------------------------------------------------
    | TAX
    |--------------------------------------------------------------------------
    */

        $tax = 0;

        $taxableAmount = max(
            0,
            $itemTotal - $discount
        );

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
                'id' => $deliveryRule['id'] ?? null,

                'from_km' => (float) $deliveryRule['from_km'],

                'to_km' => (float) $deliveryRule['to_km'],

                'minimum_order_amount' =>
                (float) $deliveryRule['minimum_order_amount'],

                'delivery_charge' =>
                (float) $deliveryRule['delivery_charge'],

                'free_delivery_above' =>
                $deliveryRule['free_delivery_above'] !== null
                    ? (float) $deliveryRule['free_delivery_above']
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
        | LEGACY TOP-LEVEL MINIMUM ORDER FIELDS
        |--------------------------------------------------------------------------
        */

            'minimum_order_amount' => round($minimumOrderAmount, 2),
            'minimum_order_met' => $minimumOrderMet,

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

            'product_offers' => $availableOffers,

            'applied_offer' => $appliedProductOffer,



            'bill_summary' => [
                'item_total' => round($itemTotal, 2),
                'delivery_fee' => round($deliveryFee, 2),
                'delivery_distance' => $deliveryDistance,
                'discount' => round($discount, 2),
                'product_offer_savings' => round($productOfferSavings, 2),
                'taxes' => round($tax, 2),
                'grand_total' => $grandTotal,
            ],

            // 'bill_summary' => [
            //     'item_total' => round($itemTotal, 2),
            //     'delivery_fee' => round($deliveryFee, 2),
            //     'delivery_distance' => $deliveryDistance,
            //     'discount' => round($discount, 2),
            //     'taxes' => round($tax, 2),
            //     'grand_total' => $grandTotal,
            // ],

            'total_amount' => $grandTotal,
        ]);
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

            // Get only the requested customer's cart item.
            $item = CartItem::whereHas('cart', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })->findOrFail($request->cart_item_id);

            // Customers cannot manually change the free item's quantity.
            if ((bool) $item->is_free_offer) {
                return response()->json([
                    'status' => false,
                    'code' => 'FREE_OFFER_ITEM',
                    'message' => 'Free offer product quantity is managed automatically.',
                ], 422);
            }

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
                $address->longitude === null
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'LOCATION_REQUIRED',
                    'message' => 'Please update your delivery address location before updating cart quantity.',
                ], 422);
            }

            // Check delivery availability.
            $availability = app(DeliveryAvailabilityService::class)
                ->check(
                    $address->latitude,
                    $address->longitude
                );

            $availableZoneIds = collect(
                $availability['zone_ids'] ?? []
            )->map(fn($id) => (int) $id)->unique()->values();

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

            // Get the item's selected variant.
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

            // Check stock in an available delivery zone.
            $zoneInventory = $variant->inventories()
                ->whereIn('delivery_zone_id', $availableZoneIds->all())
                ->where('stock_status', '!=', 'out_of_stock')
                ->orderByDesc('stock')
                ->first();

            if (
                !$zoneInventory ||
                (int) $zoneInventory->stock <= 0
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.',
                ], 422);
            }

            if (
                $variant->manage_stock &&
                (int) $request->quantity > (int) $zoneInventory->stock
            ) {
                return response()->json([
                    'status' => false,
                    'code' => 'INSUFFICIENT_STOCK',
                    'available_stock' => (int) $zoneInventory->stock,
                    'requested_quantity' => (int) $request->quantity,
                    'message' => 'Only ' . (int) $zoneInventory->stock
                        . ' item(s) are available in your selected delivery location.',
                ], 422);
            }

            /*
         * Update the existing regular item only.
         * Do not create a regular duplicate here.
         */
            $item->quantity = (int) $request->quantity;
            $item->save();

            $cart = Cart::where('user_id', $user->id)
                ->findOrFail($item->cart_id);

            /*
         * Synchronize automatic offers after updating the quantity.
         * The service manages separate free items priced at zero.
         */
            $offerSync = app(CartOfferService::class)
                ->syncAutoFreeProducts(
                    $cart,
                    $address,
                    $platform,
                    $availableZoneIds
                );

            $cart = Cart::where('id', $cart->id)
                ->where('user_id', $user->id)
                ->with('items')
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
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::error('Cart Quantity Update Error', [
                'user_id' => auth()->id(),
                'cart_item_id' => $request->cart_item_id,
                'quantity' => $request->quantity,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to update cart quantity.',
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }



    public function updateQuantityold(Request $request)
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
                ->whereIn('delivery_zone_id', $availableZoneIds->toArray())
                ->where('stock_status', '!=', 'out_of_stock')
                ->orderByDesc('stock')
                ->first();

            /*
|--------------------------------------------------------------------------
| CHECK INVENTORY
|--------------------------------------------------------------------------
*/

            if (!$zoneInventory || (int) $zoneInventory->stock <= 0) {
                return response()->json([
                    'status'  => false,
                    'code'    => 'OUT_OF_STOCK',
                    'message' => 'This product is now out of stock.'
                ], 422);
            }

            /*
|--------------------------------------------------------------------------
| CHECK REQUESTED QUANTITY
|--------------------------------------------------------------------------
*/

            if (
                $variant->manage_stock &&
                (int) $request->quantity > (int) $zoneInventory->stock
            ) {
                return response()->json([
                    'status'            => false,
                    'code'              => 'INSUFFICIENT_STOCK',
                    'available_stock'   => (int) $zoneInventory->stock,
                    'requested_quantity' => (int) $request->quantity,
                    'message'           => 'Only ' . (int) $zoneInventory->stock .
                        ' item(s) are available in your selected delivery location.'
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

    public function remove(Request $request, $id)
    {
        $item = CartItem::findOrFail($id);

        // Prevent deleting an item belonging to another user's cart
        $cart = Cart::with('items')->findOrFail($item->cart_id);

        // If authentication is required, verify cart ownership
        if (auth()->check() && $cart->user_id != auth()->id()) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized access to cart.',
            ], 403);
        }

        // Store details before deleting
        $isFreeOfferItem = (bool) $item->is_free_offer;

        // Delete selected cart item
        $item->delete();

        // Reload remaining items
        $cart->refresh();
        $cart->load('items');

        // If no items remain, clear coupon and offer items
        if (!$cart->items()->exists()) {
            $cart->update([
                'coupon_id' => null,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Item removed. Cart is empty.',
                'data' => [
                    'items' => [],
                    'coupon_id' => null,
                ],
            ]);
        }

        /*
     * Re-sync automatic free products after removal.
     * This removes free products if the cart no longer meets
     * the offer minimum amount and adds eligible free products.
     */
        try {
            $address = CustomerAddress::where('user_id', $cart->user_id)
                ->where('is_default', 1)
                ->first();

            if ($address) {
                $platform = $request->input('platform', 'both');

                if (!in_array($platform, ['app', 'website', 'both'], true)) {
                    $platform = 'both';
                }

                $availability = app(DeliveryAvailabilityService::class)
                    ->checkLocation(
                        $address->latitude,
                        $address->longitude
                    );

                $availableZoneIds = $availability['available_zone_ids'] ?? [];

                app(CartOfferService::class)->syncAutoFreeProducts(
                    $cart->fresh(),
                    $address,
                    $platform,
                    $availableZoneIds
                );
            }
        } catch (\Throwable $e) {
            \Log::error('Cart offer sync failed after item removal', [
                'cart_id' => $cart->id,
                'error' => $e->getMessage(),
            ]);
        }

        $cart->refresh();
        $cart->load('items');

        return response()->json([
            'status' => true,
            'message' => 'Item removed successfully.',
            'data' => [
                'cart_id' => $cart->id,
                'coupon_id' => $cart->coupon_id,
                'items' => $cart->items,
            ],
        ]);
    }

    public function removeOffer(Request $request)
    {
        $request->validate([
            'offer_id' => ['required', 'integer'],
            'cart_item_id' => ['nullable', 'integer'],
            'platform' => ['nullable', 'in:app,website,both'],
        ]);

        $user = $request->user();

        $cart = Cart::where('user_id', $user->id)
            ->with('items')
            ->latest('id')
            ->first();

        if (!$cart) {
            return response()->json([
                'status' => false,
                'message' => 'Cart not found.',
            ], 404);
        }
        $query = CartProductOffer::where('cart_id', $cart->id)
            ->where('offer_id', (int) $request->offer_id);

        if ($request->filled('cart_item_id')) {
            $query->where(
                'cart_item_id',
                (int) $request->cart_item_id
            );
        }

        $deleted = $query->delete();

        if (!$deleted) {
            return response()->json([
                'status' => false,
                'message' => 'Applied product offer not found.',
            ], 404);
        }
        $offerId = (int) $request->offer_id;
        $platform = $request->input('platform', 'website');

        /*
     * Remove the selected offer association here.
     *
     * Use your actual cart-offer relationship/table.
     * Do not delete the cart item itself.
     */

        try {
            $address = CustomerAddress::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            // Remove or detach the selected product offer using
            // your project's actual offer-storage implementation.
            // If it is stored in a pivot table, delete the matching
            // cart_id + offer_id (+ cart_item_id, if applicable).

            if ($address) {
                $availability = app(DeliveryAvailabilityService::class)
                    ->checkLocation(
                        $address->latitude,
                        $address->longitude
                    );

                $availableZoneIds =
                    $availability['available_zone_ids'] ?? [];

                app(CartOfferService::class)->syncAutoFreeProducts(
                    $cart->fresh(),
                    $address,
                    $platform,
                    $availableZoneIds
                );
            }
        } catch (\Throwable $e) {
            \Log::error('Product offer removal/sync failed', [
                'cart_id' => $cart->id,
                'offer_id' => $offerId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to remove product offer.',
            ], 500);
        }

        $cart->refresh();
        $cart->load('items');

        return response()->json([
            'status' => true,
            'message' => 'Product offer removed successfully.',
            'data' => [
                'cart_id' => $cart->id,
                'coupon_id' => $cart->coupon_id,
                'items' => $cart->items,
            ],
        ]);
    }



    public function applyCoupon(Request $request)
    {
        Log::info('Mastya applyCoupon: REQUEST RECEIVED', [
            'user_id' => auth()->id(),
            'offer_id' => $request->input('offer_id'),
            'coupon_code' => $request->input('coupon_code'),
            'platform' => $request->input('platform', 'app'),
        ]);

        $request->validate([
            'coupon_code' => 'required_without:offer_id|string|nullable',
            'offer_id' => 'required_without:coupon_code|integer|nullable',
            'platform' => 'sometimes|in:app,website',
        ]);

        $user = auth()->user();

        if (!$user) {
            Log::warning('Mastya applyCoupon: UNAUTHENTICATED');

            return response()->json([
                'status' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $platform = $request->input('platform', 'app');

        Log::info('Mastya applyCoupon: USER AUTHENTICATED', [
            'user_id' => $user->id,
            'platform' => $platform,
        ]);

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
        if ($coupon->offer_type === 'product') {
            Log::info('Mastya applyCoupon: ENTERED PRODUCT OFFER BRANCH', [
                'cart_id' => $cart->id,
                'offer_id' => $coupon->id,
            ]);

            $request->validate([
                'selected_product_ids' => 'sometimes|array|min:1',
                'selected_product_ids.*' => 'required|integer',
            ]);

            $offerProducts = DB::table('coupon_offer_products')
                ->where('coupon_id', $coupon->id)
                ->get();

            if ($offerProducts->isEmpty() && $coupon->product_id) {
                $offerProducts = collect([
                    (object) [
                        'product_id' => $coupon->product_id,
                        'product_variant_id' => $coupon->product_variant_id,
                        'is_free_product' => $coupon->is_free_product,
                        'offer_quantity' => $coupon->offer_quantity,
                        'offer_unit' => $coupon->offer_unit,
                        'offer_price' => $coupon->offer_price,
                    ],
                ]);
            }

            if ($offerProducts->isEmpty()) {
                Log::warning('Mastya applyCoupon: NO OFFER PRODUCTS CONFIGURED', [
                    'offer_id' => $coupon->id,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'No products are configured for this offer.',
                ], 422);
            }

            $selectionMode = $coupon->offer_selection_mode ?? 'single';

            $matchingConfigs = $offerProducts
                ->filter(function ($config) use ($regularItems) {
                    return $regularItems->contains(function ($item) use ($config) {
                        if ((int) $item->product_id !== (int) $config->product_id) {
                            return false;
                        }

                        return $config->product_variant_id === null
                            || (int) $item->weight_variant_id
                            === (int) $config->product_variant_id;
                    });
                })
                ->values();

            $eligibleProductIds = $offerProducts
                ->pluck('product_id')
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();

            $selectedProductIds = collect(
                $request->input('selected_product_ids', [])
            )
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();

            Log::info('Mastya applyCoupon: PRODUCT OFFER MATCHING', [
                'offer_id' => $coupon->id,
                'selection_mode' => $selectionMode,
                'eligible_product_ids' => $eligibleProductIds->all(),
                'matching_product_ids' => $matchingConfigs
                    ->pluck('product_id')->unique()->values()->all(),
                'requested_product_ids' => $selectedProductIds->all(),
            ]);

            if ($selectedProductIds->isEmpty()) {
                $matchingProductIds = $matchingConfigs
                    ->pluck('product_id')
                    ->map(fn($id) => (int) $id)
                    ->unique()
                    ->values();

                if (
                    $selectionMode === 'single' &&
                    $matchingProductIds->count() === 1
                ) {
                    $selectedProductIds = $matchingProductIds;
                } else {
                    Log::warning('Mastya applyCoupon: PRODUCT SELECTION REQUIRED', [
                        'offer_id' => $coupon->id,
                        'matching_product_ids' => $matchingProductIds->all(),
                    ]);

                    return response()->json([
                        'status' => false,
                        'message' => $matchingProductIds->isEmpty()
                            ? 'Add the eligible offer product to your cart first.'
                            : 'Please select product(s) for this offer.',
                        'data' => [
                            'offer_id' => $coupon->id,
                            'selection_mode' => $selectionMode,
                            'products' => $offerProducts->values(),
                            'eligible_cart_product_ids' => $matchingProductIds,
                        ],
                    ], 422);
                }
            }

            if ($selectedProductIds->diff($eligibleProductIds)->isNotEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'One or more selected products are invalid for this offer.',
                    'data' => [
                        'offer_id' => $coupon->id,
                        'eligible_product_ids' => $eligibleProductIds,
                    ],
                ], 422);
            }

            if (
                $selectionMode === 'single' &&
                $selectedProductIds->count() !== 1
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please select only one product for this offer.',
                ], 422);
            }

            if (
                $coupon->max_selectable_products !== null &&
                $selectedProductIds->count() > (int) $coupon->max_selectable_products
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'You can select a maximum of '
                        . (int) $coupon->max_selectable_products
                        . ' products for this offer.',
                ], 422);
            }

            $selectedCartItems = $regularItems
                ->filter(function ($item) use ($selectedProductIds, $offerProducts) {
                    if (!$selectedProductIds->contains((int) $item->product_id)) {
                        return false;
                    }

                    return $offerProducts->contains(function ($config) use ($item) {
                        if ((int) $config->product_id !== (int) $item->product_id) {
                            return false;
                        }

                        return $config->product_variant_id === null
                            || (int) $config->product_variant_id
                            === (int) $item->weight_variant_id;
                    });
                })
                ->values();

            $foundProductIds = $selectedCartItems
                ->pluck('product_id')
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();
/*
|--------------------------------------------------------------------------
| CHECK EXISTING PRODUCT OFFER SELECTION MODE
|--------------------------------------------------------------------------
|
| If an existing product offer has selection_mode = single,
| do not allow another product offer to be applied.
|--------------------------------------------------------------------------
*/

$existingProductOffers = DB::table('cart_product_offers as cpo')
    ->join('coupons as c', 'c.id', '=', 'cpo.offer_id')
    ->where('cpo.cart_id', $cart->id)
    ->where('c.offer_type', 'product')
    ->where('cpo.offer_id', '!=', $coupon->id)
    ->select(
        'c.id',
        'c.offer_selection_mode',
        'c.platform'
    )
    ->distinct()
    ->get();

$singleOfferAlreadyApplied = $existingProductOffers->first(
    function ($existingOffer) use ($platform) {
        return $existingOffer->offer_selection_mode === 'single'
            && in_array(
                $existingOffer->platform,
                ['both', $platform],
                true
            );
    }
);

if ($singleOfferAlreadyApplied) {

    Log::warning('Mastya applyCoupon: ANOTHER SINGLE PRODUCT OFFER ALREADY APPLIED', [
        'cart_id' => $cart->id,
        'existing_offer_id' => $singleOfferAlreadyApplied->id,
        'existing_selection_mode' => $singleOfferAlreadyApplied->offer_selection_mode,
        'requested_offer_id' => $coupon->id,
    ]);

    return response()->json([
        'status' => false,
        'message' => 'You have already applied a single-selection product offer. Please remove the existing offer before applying another offer.',
        'data' => [
            'existing_offer_id' => $singleOfferAlreadyApplied->id,
            'requested_offer_id' => $coupon->id,
        ],
    ], 422);
}

            DB::transaction(function () use ($cart, $coupon, $selectedCartItems) {
                DB::table('cart_product_offers')
                    ->where('cart_id', $cart->id)
                    ->where('offer_id', $coupon->id)
                    ->delete();

                foreach ($selectedCartItems as $item) {
                    DB::table('cart_product_offers')->insert([
                        'cart_id' => $cart->id,
                        'offer_id' => $coupon->id,
                        'cart_item_id' => $item->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            $savedMappings = DB::table('cart_product_offers')
                ->where('cart_id', $cart->id)
                ->where('offer_id', $coupon->id)
                ->get();

            Log::info('Mastya applyCoupon: PRODUCT OFFER MAPPINGS SAVED', [
                'cart_id' => $cart->id,
                'offer_id' => $coupon->id,
                'saved_mapping_count' => $savedMappings->count(),
                'cart_item_ids' => $savedMappings->pluck('cart_item_id')->all(),
                'cart_coupon_id_unchanged' => DB::table('carts')
                    ->where('id', $cart->id)
                    ->value('coupon_id'),
            ]);

            if ($savedMappings->isEmpty()) {
                Log::error('Mastya applyCoupon: PRODUCT OFFER MAPPING NOT PERSISTED', [
                    'cart_id' => $cart->id,
                    'offer_id' => $coupon->id,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Unable to save the product offer. Please try again.',
                ], 500);
            }

            return response()->json([
                'status' => true,
                'message' => 'Product offer selected successfully.',
                'data' => [
                    'offer_id' => $coupon->id,
                    'offer_type' => 'product',
                    'selection_mode' => $selectionMode,
                    'selected_product_ids' => $selectedProductIds->values(),
                    'cart_item_ids' => $savedMappings->pluck('cart_item_id')->values(),
                    'minimum_order_amount' => $minimumOrderAmount,
                    'subtotal' => $subtotal,
                    'products' => $offerProducts
                        ->whereIn('product_id', $selectedProductIds->all())
                        ->values(),
                ],
            ]);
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



    public function applyCouponold(Request $request)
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
