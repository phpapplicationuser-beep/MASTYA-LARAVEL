<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartProductOffer;
use App\Models\Coupon;
use App\Models\CouponOfferProduct;
use App\Models\CustomerAddress;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CartOfferService
{
    private const LOG_PREFIX = 'CART_OFFER_FLOW';

    /*
    |--------------------------------------------------------------------------
    | Coupon validation
    |--------------------------------------------------------------------------
    */

    public function validateCouponCode(
        string $code,
        int $userId,
        float $subtotal,
        string $platform,
        $availableZoneIds = []
    ): array {
        $coupon = Coupon::query()
            ->where('code', trim($code))
            ->where('offer_type', 'coupon')
            ->first();

        if (!$coupon) {
            return [
                'success' => false,
                'message' => 'Invalid coupon code.',
                'coupon' => null,
            ];
        }

        return $this->validateCoupon(
            $coupon,
            $userId,
            $subtotal,
            $platform,
            $availableZoneIds
        );
    }

    public function validateCoupon(
        Coupon $coupon,
        int $userId,
        float $subtotal,
        string $platform,
        $availableZoneIds = []
    ): array {
        $validation = $this->checkEligibility(
            $coupon,
            $userId,
            $subtotal,
            $platform,
            $this->normalizeZoneIds($availableZoneIds)
        );

        return [
            'success' => $validation['eligible'],
            'message' => $validation['message'],
            'coupon' => $validation['eligible'] ? $coupon : null,
            'coupon_id' => $coupon->id,
            'discount_type' => $coupon->discount_type,
            'discount_value' => $coupon->discount_value,
            'maximum_discount_amount' => $coupon->maximum_discount_amount,
            'minimum_order_amount' => $coupon->minimum_order_amount,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Common eligibility validation
    |--------------------------------------------------------------------------
    */

    private function checkEligibility(
        Coupon $coupon,
        int $userId,
        float $subtotal,
        string $platform,
        Collection $zoneIds
    ): array {
        $now = now();

        if (!(bool) $coupon->is_active) {
            return $this->failed('This offer is inactive.');
        }

        if (
            $coupon->starts_at &&
            Carbon::parse($coupon->starts_at)->gt($now)
        ) {
            return $this->failed('This offer is not available yet.');
        }

        if (
            $coupon->expires_at &&
            Carbon::parse($coupon->expires_at)->lt($now)
        ) {
            return $this->failed('This offer has expired.');
        }

        $allowedPlatforms = $this->allowedPlatforms($platform);

        if (
            !in_array(
                strtolower((string) $coupon->platform),
                $allowedPlatforms,
                true
            )
        ) {
            return $this->failed(
                'This offer is not available on this platform.'
            );
        }

        if ($subtotal < (float) $coupon->minimum_order_amount) {
            return $this->failed(
                'Minimum order amount for this offer is ₹'
                . number_format(
                    (float) $coupon->minimum_order_amount,
                    2
                )
                . '.'
            );
        }

        /*
         * If the offer has configured delivery zones, the customer's
         * available delivery zone must match at least one of them.
         */
        $restrictedZoneIds = $coupon->deliveryZones()
            ->pluck('delivery_zones.id')
            ->map(fn ($id) => (int) $id);

        if (
            $restrictedZoneIds->isNotEmpty() &&
            (
                $zoneIds->isEmpty() ||
                $restrictedZoneIds->intersect($zoneIds)->isEmpty()
            )
        ) {
            return $this->failed(
                'This offer is not available in your delivery area.'
            );
        }

        /*
         * Overall usage limit.
         */
        if ($coupon->usage_limit !== null) {
            $actualUsageCount = DB::table('coupon_usages')
                ->where('coupon_id', $coupon->id)
                ->count();

            $totalUsed = max(
                (int) $coupon->used_count,
                (int) $actualUsageCount
            );

            if ($totalUsed >= (int) $coupon->usage_limit) {
                return $this->failed(
                    'This offer usage limit has been reached.'
                );
            }
        }

        /*
         * Per-user usage limit.
         */
        if ($coupon->user_usage_limit !== null) {
            $userUsageCount = DB::table('coupon_usages')
                ->where('coupon_id', $coupon->id)
                ->where('user_id', $userId)
                ->count();

            if ($userUsageCount >= (int) $coupon->user_usage_limit) {
                return $this->failed(
                    'You have already used this offer the maximum allowed number of times.'
                );
            }
        }

        /*
         * Cooldown validation.
         */
        if (
            (float) $coupon->usage_cooldown_value > 0 &&
            !empty($coupon->usage_cooldown_unit)
        ) {
            $lastUsage = DB::table('coupon_usages')
                ->where('coupon_id', $coupon->id)
                ->where('user_id', $userId)
                ->latest('created_at')
                ->first();

            if ($lastUsage && $lastUsage->created_at) {
                $lastUsedAt = Carbon::parse($lastUsage->created_at);

                $cooldownValue = (float) $coupon->usage_cooldown_value;

                $nextAllowedAt = match (
                    strtolower($coupon->usage_cooldown_unit)
                ) {
                    'minute', 'minutes' =>
                        $lastUsedAt->copy()->addMinutes($cooldownValue),

                    'hour', 'hours' =>
                        $lastUsedAt->copy()->addMinutes(
                            (int) round($cooldownValue * 60)
                        ),

                    'day', 'days' =>
                        $lastUsedAt->copy()->addDays(
                            (int) $cooldownValue
                        ),

                    default => null,
                };

                if ($nextAllowedAt && $now->lt($nextAllowedAt)) {
                    return $this->failed(
                        'You can use this offer again after '
                        . $nextAllowedAt->format('d M Y, h:i A')
                        . '.'
                    );
                }
            }
        }

        return [
            'eligible' => true,
            'message' => 'Offer is valid.',
        ];
    }

    private function allowedPlatforms(string $platform): array
    {
        return match (strtolower($platform)) {
            'app' => ['app', 'both'],
            'website' => ['website', 'both'],
            'both' => ['app', 'website', 'both'],
            default => [strtolower($platform), 'both'],
        };
    }

    private function failed(string $message): array
    {
        return [
            'eligible' => false,
            'message' => $message,
        ];
    }

    private function normalizeZoneIds($availableZoneIds): Collection
    {
        return collect($availableZoneIds)
            ->flatten()
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Calculate regular cart subtotal
    |--------------------------------------------------------------------------
    |
    | Offer rows must never count towards the minimum order amount.
    |
    */

    public function getRegularCartItems(Cart $cart): Collection
    {
        $cart->loadMissing('items');

        return $cart->items->filter(
            fn ($item) =>
                empty($item->applied_offer_id) &&
                !(bool) $item->is_free_offer
        )->values();
    }

    public function getRegularCartSubtotal(Cart $cart): float
    {
        return (float) $this->getRegularCartItems($cart)->sum(
            fn ($item) =>
                (float) $item->price * (int) $item->quantity
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Get configured offer products
    |--------------------------------------------------------------------------
    */

    private function getOfferProducts(
        Coupon $offer,
        ?string $traceId = null
    ): Collection {
       $products = CouponOfferProduct::query()
    ->with([
        'product' => function ($query) {
            $query->select('id', 'name', 'thumbnail');
        },
        'variant'
    ])
    ->where('coupon_id', $offer->id)
    ->get();
        if ($products->isNotEmpty()) {
            return $products;
        }

        /*
         * Backward compatibility with old coupon product fields.
         */
        if (!$offer->product_id) {
            return collect();
        }

$product = \App\Models\Product::query()
    ->select('id', 'name', 'thumbnail')
    ->find($offer->product_id);

return collect([
    (object) [
        'id' => null,
        'coupon_id' => $offer->id,
        'product_id' => $offer->product_id,
        'product_variant_id' => $offer->product_variant_id,
        'is_free_product' => $offer->is_free_product,
        'offer_quantity' => $offer->offer_quantity,
        'offer_unit' => $offer->offer_unit,
        'offer_price' => $offer->offer_price,
        'product' => $product,
    ],
]);
    }

    /*
    |--------------------------------------------------------------------------
    | Get eligible product offers
    |--------------------------------------------------------------------------
    |
    | Used by the API to show selectable offer products when auto_apply=0.
    |
    */

    public function getEligibleProductOffers(
        Cart $cart,
        CustomerAddress $address,
        string $platform,
        $availableZoneIds
    ): array {
        $zoneIds = $this->normalizeZoneIds($availableZoneIds);

        $subtotal = $this->getRegularCartSubtotal($cart);

        $offers = Coupon::query()
            ->where('is_active', 1)
            ->where('offer_type', 'product')
            ->whereIn('platform', $this->allowedPlatforms($platform))
            ->orderBy('id')
            ->get();

        $result = [];

        foreach ($offers as $offer) {
            $validation = $this->checkEligibility(
                $offer,
                (int) $cart->user_id,
                $subtotal,
                $platform,
                $zoneIds
            );

            if (!$validation['eligible']) {
                continue;
            }

            $configuredProducts = $this->getOfferProducts($offer);

            if ($configuredProducts->isEmpty()) {
                continue;
            }

            $result[] = [
                'offer_id' => (int) $offer->id,
                'code' => $offer->code,
                'minimum_order_amount' => (float) $offer->minimum_order_amount,
                'auto_apply' => (bool) $offer->auto_apply,
                'offer_selection_mode' => $offer->offer_selection_mode,
                'max_selectable_products' => $offer->max_selectable_products
                    ? (int) $offer->max_selectable_products
                    : null,
                'eligible' => true,
                'message' => 'You are eligible for this offer.',
            'products' => $configuredProducts->map(function ($item) {

    // Get product safely (also supports legacy coupon products)
    $product = $item->product ?? null;

    $thumbnail = $product->thumbnail ?? null;

    return [
        'offer_product_id' => $item->id ?? null,

        'product_id' => (int) $item->product_id,

        'product_name' => $product->name ?? null,

        'image' => $thumbnail,
'image_url' => $thumbnail
    ? asset('storage/' . ltrim($thumbnail, '/'))
    : null,

        'product_variant_id' => !empty($item->product_variant_id)
            ? (int) $item->product_variant_id
            : null,

        'is_free_product' => (bool) $item->is_free_product,

        'offer_quantity' => (float) $item->offer_quantity,

        'offer_unit' => $item->offer_unit,

        'offer_price' => (float) $item->offer_price,
    ];
})->values(),
            ];
        }

        return [
            'success' => true,
            'regular_subtotal' => $subtotal,
            'offers' => $result,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Add one configured offer product as a separate cart item
    |--------------------------------------------------------------------------
    */

    private function createOfferCartItem(
        Cart $cart,
        Coupon $offer,
        $offerProduct
    ): int {
        $isFree = (bool) (
            $offerProduct->is_free_product
            ?? $offer->is_free_product
            ?? false
        );

        /*
         * offer_price is treated as the total price for one offer package.
         * Free offer products always have zero price.
         */
        $offerPrice = $isFree
            ? 0
            : (float) ($offerProduct->offer_price ?? 0);

        $now = now();

        $cartItemId = DB::table('cart_items')->insertGetId([
            'cart_id' => $cart->id,
            'product_id' => $offerProduct->product_id,
            'weight_variant_id' => $offerProduct->product_variant_id ?? null,
            'cutting_style_id' => null,

            // One configured offer package per cart row.
            'quantity' =>  $offerProduct->offer_quantity,

            'size' => trim(
                (string) ($offerProduct->offer_quantity ?? '')
                . ' '
                . (string) ($offerProduct->offer_unit ?? '')
            ),

            'price' => $offerPrice,
            'note' => null,

            'applied_offer_id' => $offer->id,
            'is_free_offer' => $isFree ? 1 : 0,

            'offer_discount_amount' => 0,
            'offer_applied_price' => $offerPrice,

            // Requires the migration given above.
            'offer_quantity' => $offerProduct->offer_quantity ?? null,
            'offer_unit' => $offerProduct->offer_unit ?? null,

            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $cartItemId;
    }

    /*
    |--------------------------------------------------------------------------
    | Apply manually selected product offer
    |--------------------------------------------------------------------------
    |
    | Call this when auto_apply=0 and the customer submits selected
    | coupon_offer_products.product_id values.
    |
    */

public function applySelectedProductOffer(
    Cart $cart,
    int $offerId,
    array $selectedProductIds,
    string $platform,
    $availableZoneIds
): array {
    $traceId = uniqid('manual_offer_', true);

    try {
        return DB::transaction(function () use (
            $cart,
            $offerId,
            $selectedProductIds,
            $platform,
            $availableZoneIds,
            $traceId
        ) {
            $cart = Cart::query()
                ->whereKey($cart->id)
                ->lockForUpdate()
                ->firstOrFail();

            $offer = Coupon::query()
                ->whereKey($offerId)
                ->where('offer_type', 'product')
                ->lockForUpdate()
                ->first();

            if (!$offer) {
                return [
                    'success' => false,
                    'message' => 'Invalid product offer.',
                ];
            }

            if (!(bool) $offer->is_active) {
                return [
                    'success' => false,
                    'message' => 'This offer is inactive.',
                ];
            }

            if ((bool) $offer->auto_apply) {
                return [
                    'success' => false,
                    'message' => 'This offer is applied automatically.',
                ];
            }

            // Normalize selected product IDs.
            $selectedProductIds = collect($selectedProductIds)
                ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($selectedProductIds->isEmpty()) {
                return [
                    'success' => false,
                    'message' => 'Please select at least one offer product.',
                ];
            }

            // Validate cart subtotal (exclude offer products).
            $subtotal = $this->getRegularCartSubtotal($cart);

            $validation = $this->checkEligibility(
                $offer,
                (int) $cart->user_id,
                $subtotal,
                $platform,
                $this->normalizeZoneIds($availableZoneIds)
            );

            if (!$validation['eligible']) {
                return [
                    'success' => false,
                    'message' => $validation['message'],
                ];
            }

            // Get configured offer products.
            $configuredProducts = $this->getOfferProducts($offer);

            if ($configuredProducts->isEmpty()) {
                return [
                    'success' => false,
                    'message' => 'No products are configured for this offer.',
                ];
            }

            // Validate selection mode.
            $selectionMode = strtolower(
                (string) $offer->offer_selection_mode
            );

            $maxSelectable = $offer->max_selectable_products !== null
                ? (int) $offer->max_selectable_products
                : null;

            if (
                $selectionMode === 'single' &&
                $selectedProductIds->count() > 1
            ) {
                return [
                    'success' => false,
                    'message' => 'You can select only one product for this offer.',
                ];
            }

            if (
                $maxSelectable !== null &&
                $maxSelectable > 0 &&
                $selectedProductIds->count() > $maxSelectable
            ) {
                return [
                    'success' => false,
                    'message' => 'You can select a maximum of '
                        . $maxSelectable
                        . ' products for this offer.',
                ];
            }

            /*
             * Match selected IDs against configured offer products.
             */
            $selectedConfigurations = $configuredProducts
                ->filter(function ($item) use ($selectedProductIds) {
                    return $selectedProductIds->contains(
                        (int) $item->product_id
                    );
                })
                ->values();

            if (
                $selectedConfigurations->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->count() !== $selectedProductIds->count()
            ) {
                return [
                    'success' => false,
                    'message' => 'One or more selected products are not available in this offer.',
                ];
            }

            /*
             * Remove previous selections for this offer.
             * Do not touch other offers or regular cart items.
             */
            $oldMappings = CartProductOffer::query()
                ->where('cart_id', $cart->id)
                ->where('offer_id', $offer->id)
                ->lockForUpdate()
                ->get();

            foreach ($oldMappings as $mapping) {
                $this->deleteOfferMappingAndItem($mapping);
            }

            $added = [];

            /*
             * Insert cart_items and cart_product_offers.
             */
            foreach ($selectedConfigurations as $configuration) {

                // Validate product configuration.
                if (empty($configuration->product_id)) {
                    continue;
                }

                // Insert separate offer cart item.
                $cartItemId = $this->createOfferCartItem(
                    $cart,
                    $offer,
                    $configuration
                );

                // Insert cart-product-offer mapping.
                $mapping = CartProductOffer::create([
                    'cart_id' => $cart->id,
                    'offer_id' => $offer->id,
                    'cart_item_id' => $cartItemId,
                ]);

                $added[] = [
                    'mapping_id' => $mapping->id,
                    'cart_item_id' => $cartItemId,
                    'product_id' => (int) $configuration->product_id,
                    'product_variant_id' => $configuration->product_variant_id
                        ? (int) $configuration->product_variant_id
                        : null,
                    'quantity' => (float) $configuration->offer_quantity,
                    'price' => (bool) $configuration->is_free_product
                        ? 0
                        : (float) $configuration->offer_price,
                ];
            }

            Log::info(self::LOG_PREFIX . ' MANUAL_OFFER_APPLIED', [
                'trace_id' => $traceId,
                'cart_id' => $cart->id,
                'offer_id' => $offer->id,
                'selected_product_ids' => $selectedProductIds->all(),
                'added' => $added,
            ]);

            return [
                'success' => true,
                'message' => 'Offer products added to your cart successfully.',
                'cart_id' => (int) $cart->id,
                'offer_id' => (int) $offer->id,
                'selected_product_ids' => $selectedProductIds->all(),
                'added_count' => count($added),
                'added' => $added,
            ];
        });

    } catch (Throwable $e) {
        Log::error(self::LOG_PREFIX . ' MANUAL_OFFER_FAILED', [
            'trace_id' => $traceId,
            'cart_id' => $cart->id,
            'offer_id' => $offerId,
            'selected_product_ids' => $selectedProductIds,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        throw $e;
    }
}



    public function applySelectedProductOfferold(
        Cart $cart,
        int $offerId,
        array $selectedProductIds,
        string $platform,
        $availableZoneIds
    ): array {
        $traceId = uniqid('manual_offer_', true);

        try {
            return DB::transaction(function () use (
                $cart,
                $offerId,
                $selectedProductIds,
                $platform,
                $availableZoneIds,
                $traceId
            ) {
                $cart = Cart::query()
                    ->whereKey($cart->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $offer = Coupon::query()
                    ->whereKey($offerId)
                    ->where('offer_type', 'product')
                    ->first();

                if (!$offer) {
                    return [
                        'success' => false,
                        'message' => 'Invalid product offer.',
                    ];
                }

                if ((bool) $offer->auto_apply) {
                    return [
                        'success' => false,
                        'message' => 'This offer is applied automatically.',
                    ];
                }

                $subtotal = $this->getRegularCartSubtotal($cart);

                $validation = $this->checkEligibility(
                    $offer,
                    (int) $cart->user_id,
                    $subtotal,
                    $platform,
                    $this->normalizeZoneIds($availableZoneIds)
                );

                if (!$validation['eligible']) {
                    return [
                        'success' => false,
                        'message' => $validation['message'],
                    ];
                }

                $configuredProducts = $this->getOfferProducts($offer);

                if ($configuredProducts->isEmpty()) {
                    return [
                        'success' => false,
                        'message' => 'No products are configured for this offer.',
                    ];
                }

                $selectedProductIds = collect($selectedProductIds)
                    ->filter(fn ($id) => is_numeric($id))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                if ($selectedProductIds->isEmpty()) {
                    return [
                        'success' => false,
                        'message' => 'Please select at least one offer product.',
                    ];
                }

                $selectionMode = strtolower(
                    (string) $offer->offer_selection_mode
                );

                $maxSelectable = $offer->max_selectable_products !== null
                    ? (int) $offer->max_selectable_products
                    : null;

                if ($selectionMode === 'single' && $selectedProductIds->count() > 1) {
                    return [
                        'success' => false,
                        'message' => 'You can select only one product for this offer.',
                    ];
                }

                if (
                    $maxSelectable !== null &&
                    $maxSelectable > 0 &&
                    $selectedProductIds->count() > $maxSelectable
                ) {
                    return [
                        'success' => false,
                        'message' => 'You can select a maximum of '
                            . $maxSelectable
                            . ' products for this offer.',
                    ];
                }

                /*
                 * Match the customer's selected product IDs against
                 * coupon_offer_products, not against regular cart items.
                 */
                $selectedConfigurations = $configuredProducts
                    ->filter(
                        fn ($item) => $selectedProductIds->contains(
                            (int) $item->product_id
                        )
                    )
                    ->values();

                if (
                    $selectedConfigurations->count()
                    !== $selectedProductIds->count()
                ) {
                    return [
                        'success' => false,
                        'message' => 'One or more selected products are not available in this offer.',
                    ];
                }

                /*
                 * Remove previous selections for this offer only.
                 */
                $oldMappings = CartProductOffer::query()
                    ->where('cart_id', $cart->id)
                    ->where('offer_id', $offer->id)
                    ->get();

                foreach ($oldMappings as $mapping) {
                    DB::table('cart_items')
                        ->where('id', $mapping->cart_item_id)
                        ->where('cart_id', $cart->id)
                        ->where('applied_offer_id', $offer->id)
                        ->delete();

                    $mapping->delete();
                }

                $added = [];

                foreach ($selectedConfigurations as $configuration) {
                    $cartItemId = $this->createOfferCartItem(
                        $cart,
                        $offer,
                        $configuration
                    );

                    CartProductOffer::create([
                        'cart_id' => $cart->id,
                        'offer_id' => $offer->id,
                        'cart_item_id' => $cartItemId,
                    ]);

                    $added[] = [
                        'cart_item_id' => $cartItemId,
                        'product_id' => (int) $configuration->product_id,
                    ];
                }

                Log::info(self::LOG_PREFIX . ' MANUAL_OFFER_APPLIED', [
                    'trace_id' => $traceId,
                    'cart_id' => $cart->id,
                    'offer_id' => $offer->id,
                    'selected_product_ids' => $selectedProductIds->all(),
                    'added' => $added,
                ]);

                return [
                    'success' => true,
                    'message' => 'Offer products added to your cart successfully.',
                    'offer_id' => (int) $offer->id,
                    'added' => $added,
                ];
            });
        } catch (Throwable $e) {
            Log::error(self::LOG_PREFIX . ' MANUAL_OFFER_FAILED', [
                'trace_id' => $traceId,
                'cart_id' => $cart->id,
                'offer_id' => $offerId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Automatically synchronize product offers
    |--------------------------------------------------------------------------
    |
    | Called after adding, updating, or removing a regular cart item.
    |
    | auto_apply=1:
    |   - Creates separate offer cart items.
    |   - Single mode: adds one configured product.
    |   - Multiple mode: adds all configured products, limited by
    |     max_selectable_products when configured.
    |
    | auto_apply=0:
    |   - Does not add products automatically.
    |   - Products are returned by getEligibleProductOffers().
    |
    */

    public function syncAutoFreeProducts(
        Cart $cart,
        CustomerAddress $address,
        string $platform,
        $availableZoneIds,
        array $excludedOfferIds = []
    ): array {
        $traceId = uniqid('offer_', true);

        try {
            $zoneIds = $this->normalizeZoneIds($availableZoneIds);

            Log::info(self::LOG_PREFIX . ' START', [
                'trace_id' => $traceId,
                'cart_id' => $cart->id,
                'user_id' => $cart->user_id,
                'address_id' => $address->id,
                'platform' => $platform,
                'zone_ids' => $zoneIds->all(),
            ]);

            if ($zoneIds->isEmpty()) {
                return [
                    'success' => false,
                    'added' => 0,
                    'removed' => 0,
                    'updated' => 0,
                    'message' => 'No available delivery zones.',
                ];
            }

            $cart->load('items');

            /*
             * IMPORTANT:
             * Only regular cart items determine the minimum order amount.
             */
            $subtotal = $this->getRegularCartSubtotal($cart);

            $offers = Coupon::query()
                ->where('is_active', 1)
                ->where('offer_type', 'product')
                ->where('auto_apply', 1)
                ->whereIn('platform', $this->allowedPlatforms($platform))
                ->orderBy('id')
                ->get();

            $desiredOffers = [];
            $eligibleOfferIds = [];

            foreach ($offers as $offer) {
                if (in_array((int) $offer->id, $excludedOfferIds, true)) {
                    continue;
                }

                $validation = $this->checkEligibility(
                    $offer,
                    (int) $cart->user_id,
                    $subtotal,
                    $platform,
                    $zoneIds
                );

                if (!$validation['eligible']) {
                    Log::info(self::LOG_PREFIX . ' OFFER_SKIPPED', [
                        'trace_id' => $traceId,
                        'offer_id' => $offer->id,
                        'reason' => $validation['message'],
                    ]);

                    continue;
                }

                $eligibleOfferIds[] = (int) $offer->id;

                $configuredProducts = $this->getOfferProducts(
                    $offer,
                    $traceId
                );

                if ($configuredProducts->isEmpty()) {
                    continue;
                }

                /*
                 * Selection mode.
                 */
                $selectionMode = strtolower(
                    (string) $offer->offer_selection_mode
                );

                if ($selectionMode === 'single') {
                    $configuredProducts = $configuredProducts->take(1);
                } else {
                    /*
                     * Multiple mode:
                     * Add all configured products unless max_selectable_products
                     * is configured.
                     */
                    if (
                        $offer->max_selectable_products !== null &&
                        (int) $offer->max_selectable_products > 0
                    ) {
                        $configuredProducts = $configuredProducts->take(
                            (int) $offer->max_selectable_products
                        );
                    }
                }

                foreach ($configuredProducts as $offerProduct) {
                    if (empty($offerProduct->product_id)) {
                        continue;
                    }

                    $key = $offer->id . ':' . $offerProduct->product_id
                        . ':' . ($offerProduct->product_variant_id ?? 'null');

                    $desiredOffers[$key] = [
                        'offer' => $offer,
                        'product' => $offerProduct,
                    ];
                }
            }

            $added = 0;
            $removed = 0;

            DB::transaction(function () use (
                $cart,
                $desiredOffers,
                $eligibleOfferIds,
                $traceId,
                &$added,
                &$removed
            ) {
                $existingMappings = CartProductOffer::query()
                    ->where('cart_id', $cart->id)
                    ->lockForUpdate()
                    ->get();

                /*
                 * Keep existing rows that still match the desired offer
                 * configuration. Remove obsolete automatic offer rows.
                 */
                $existingKeys = [];

                foreach ($existingMappings as $mapping) {
                    $offer = Coupon::find($mapping->offer_id);

                    if (!$offer) {
                        $this->deleteOfferMappingAndItem($mapping);
                        $removed++;
                        continue;
                    }

                    /*
                     * If the offer is no longer eligible, remove its
                     * associated offer cart rows.
                     */
                    if (!in_array((int) $offer->id, $eligibleOfferIds, true)) {
                        $this->deleteOfferMappingAndItem($mapping);
                        $removed++;
                        continue;
                    }

                    /*
                     * This method only automatically manages auto_apply=1.
                     * Manual offers are preserved while still eligible.
                     */
                    if (!(bool) $offer->auto_apply) {
                        continue;
                    }

                    $cartItem = DB::table('cart_items')
                        ->where('id', $mapping->cart_item_id)
                        ->where('cart_id', $cart->id)
                        ->where('applied_offer_id', $offer->id)
                        ->first();

                    if (!$cartItem) {
                        $mapping->delete();
                        $removed++;
                        continue;
                    }

                    $key = $offer->id . ':' . $cartItem->product_id
                        . ':' . ($cartItem->weight_variant_id ?? 'null');

                    if (!isset($desiredOffers[$key])) {
                        $this->deleteOfferMappingAndItem($mapping);
                        $removed++;
                        continue;
                    }

                    $existingKeys[$key] = true;
                }

                /*
                 * Create only missing offer cart rows.
                 */
                foreach ($desiredOffers as $key => $desired) {
                    if (isset($existingKeys[$key])) {
                        continue;
                    }

                    $cartItemId = $this->createOfferCartItem(
                        $cart,
                        $desired['offer'],
                        $desired['product']
                    );

                    CartProductOffer::create([
                        'cart_id' => $cart->id,
                        'offer_id' => $desired['offer']->id,
                        'cart_item_id' => $cartItemId,
                    ]);

                    $added++;

                    Log::info(self::LOG_PREFIX . ' OFFER_ITEM_CREATED', [
                        'trace_id' => $traceId,
                        'cart_id' => $cart->id,
                        'offer_id' => $desired['offer']->id,
                        'cart_item_id' => $cartItemId,
                        'product_id' => $desired['product']->product_id,
                    ]);
                }
            });

            $result = [
                'success' => true,
                'added' => $added,
                'removed' => $removed,
                'updated' => 0,
                'regular_subtotal' => $subtotal,
                'message' => 'Automatic product offers synchronized successfully.',
            ];

            Log::info(self::LOG_PREFIX . ' FINISHED', [
                'trace_id' => $traceId,
                'cart_id' => $cart->id,
                'result' => $result,
            ]);

            return $result;

        } catch (Throwable $e) {
            Log::error(self::LOG_PREFIX . ' FAILED', [
                'trace_id' => $traceId,
                'cart_id' => $cart->id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Delete offer mapping and its separate cart item
    |--------------------------------------------------------------------------
    */

    private function deleteOfferMappingAndItem(
        CartProductOffer $mapping
    ): void {
        DB::table('cart_items')
            ->where('id', $mapping->cart_item_id)
            ->where('cart_id', $mapping->cart_id)
            ->where('applied_offer_id', $mapping->offer_id)
            ->delete();

        $mapping->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Remove a specific product offer from cart
    |--------------------------------------------------------------------------
    */

    public function removeProductOffer(
        Cart $cart,
        int $offerId
    ): array {
        $removed = 0;

        DB::transaction(function () use ($cart, $offerId, &$removed) {
            $mappings = CartProductOffer::query()
                ->where('cart_id', $cart->id)
                ->where('offer_id', $offerId)
                ->lockForUpdate()
                ->get();

            foreach ($mappings as $mapping) {
                $this->deleteOfferMappingAndItem($mapping);
                $removed++;
            }
        });

        return [
            'success' => true,
            'removed' => $removed,
            'message' => 'Offer removed from cart.',
        ];
    }
}
