<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartProductOffer;
use App\Models\Coupon;
use App\Models\CouponOfferProduct;
use App\Models\CustomerAddress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Throwable;

class CartOfferService
{
    private const LOG_PREFIX = 'CART_OFFER_FLOW';

    /**
     * Validate a coupon by code.
     *
     * Use this when the customer enters a coupon code.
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

    /**
     * Validate a coupon or product offer against all common restrictions.
     */
    public function validateCoupon(
        Coupon $coupon,
        int $userId,
        float $subtotal,
        string $platform,
        $availableZoneIds = []
    ): array {
        $zoneIds = $this->normalizeZoneIds($availableZoneIds);

        $validation = $this->checkEligibility(
            $coupon,
            $userId,
            $subtotal,
            $platform,
            $zoneIds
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

    /**
     * Check all coupon restrictions.
     */
    private function checkEligibility(
        Coupon $coupon,
        int $userId,
        float $subtotal,
        string $platform,
        Collection $zoneIds
    ): array {
        $now = now();

        // 1. Active status
        if (!(bool) $coupon->is_active) {
            return $this->failed('This coupon is inactive.');
        }

        // 2. Start date
        if (
            $coupon->starts_at
            && Carbon::parse($coupon->starts_at)->gt($now)
        ) {
            return $this->failed('This coupon is not available yet.');
        }

        // 3. Expiry date
        if (
            $coupon->expires_at
            && Carbon::parse($coupon->expires_at)->lt($now)
        ) {
            return $this->failed('This coupon has expired.');
        }

        // 4. Platform
        $allowedPlatforms = match ($platform) {
            'app' => ['app', 'both'],
            'website' => ['website', 'both'],
            'both' => ['app', 'website', 'both'],
            default => [$platform, 'both'],
        };

        if (!in_array($coupon->platform, $allowedPlatforms, true)) {
            return $this->failed(
                'This coupon is not available on this platform.'
            );
        }

        // 5. Minimum order amount
        if (
            $subtotal < (float) $coupon->minimum_order_amount
        ) {
            return $this->failed(
                'Minimum order amount for this coupon is ₹'
                . number_format(
                    (float) $coupon->minimum_order_amount,
                    2
                )
                . '.'
            );
        }

        // 6. Delivery-zone restriction
        $restrictedZoneIds = $coupon->deliveryZones()
            ->pluck('delivery_zones.id')
            ->map(fn ($id) => (int) $id);

        if (
            $restrictedZoneIds->isNotEmpty()
            && (
                $zoneIds->isEmpty()
                || $restrictedZoneIds->intersect($zoneIds)->isEmpty()
            )
        ) {
            return $this->failed(
                'This coupon is not available in your delivery area.'
            );
        }

        // 7. Overall usage limit
        // Use the greater value to avoid undercounting if the counter
        // and usage records are temporarily out of sync.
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
                    'This coupon usage limit has been reached.'
                );
            }
        }

        // 8. Per-user usage limit
        if ($coupon->user_usage_limit !== null) {
            $userUsageCount = DB::table('coupon_usages')
                ->where('coupon_id', $coupon->id)
                ->where('user_id', $userId)
                ->count();

            if ($userUsageCount >= (int) $coupon->user_usage_limit) {
                return $this->failed(
                    'You have already used this coupon the maximum allowed number of times.'
                );
            }
        }

        // 9. Cooldown period
        if (
            $coupon->usage_cooldown_value
            && $coupon->usage_cooldown_unit
        ) {
            $lastUsage = DB::table('coupon_usages')
                ->where('coupon_id', $coupon->id)
                ->where('user_id', $userId)
                ->latest('created_at')
                ->first();

            if ($lastUsage) {
                $lastUsedAt = Carbon::parse($lastUsage->created_at);

                $nextAllowedAt = match ($coupon->usage_cooldown_unit) {
                    'minutes' => $lastUsedAt->copy()->addMinutes(
                        (int) $coupon->usage_cooldown_value
                    ),
                    'hours' => $lastUsedAt->copy()->addHours(
                        (int) $coupon->usage_cooldown_value
                    ),
                    'days' => $lastUsedAt->copy()->addDays(
                        (int) $coupon->usage_cooldown_value
                    ),
                    default => null,
                };

                if ($nextAllowedAt && $now->lt($nextAllowedAt)) {
                    return $this->failed(
                        'You can use this coupon again after '
                        . $nextAllowedAt->format('d M Y, h:i A')
                        . '.'
                    );
                }
            }
        }

        return [
            'eligible' => true,
            'message' => 'Coupon is valid.',
        ];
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

    /**
     * Automatically associate eligible product offers with existing
     * regular cart items using cart_product_offers.
     *
     * This method never creates, deletes, reprices, or changes
     * the quantity of cart_items.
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

            // Regular cart items only.
            $regularItems = $cart->items->filter(
                fn ($item) =>
                    !(bool) $item->is_free_offer
                    && empty($item->applied_offer_id)
            );

            $subtotal = (float) $regularItems->sum(
                fn ($item) =>
                    (float) $item->price * (int) $item->quantity
            );

            Log::info(self::LOG_PREFIX . ' CART_SUMMARY', [
                'trace_id' => $traceId,
                'cart_id' => $cart->id,
                'regular_subtotal' => $subtotal,
                'regular_item_count' => $regularItems->count(),
            ]);

            $platforms = match ($platform) {
                'app' => ['app', 'both'],
                'website' => ['website', 'both'],
                'both' => ['app', 'website', 'both'],
                default => [$platform, 'both'],
            };

            $offers = Coupon::query()
                ->where('is_active', 1)
                ->where('offer_type', 'product')
                ->where('auto_apply', 1)
                ->whereIn('platform', $platforms)
                ->orderByDesc('is_free_product')
                ->orderBy('id')
                ->get();

            Log::info(self::LOG_PREFIX . ' OFFERS_FOUND', [
                'trace_id' => $traceId,
                'subtotal' => $subtotal,
                'offer_ids' => $offers->pluck('id')->all(),
            ]);

            $selectedProducts = [];
            $desiredMappings = [];

            foreach ($offers as $offer) {
                    if (in_array((int) $offer->id, $excludedOfferIds, true)) {
        continue;
    }
                // Apply all restrictions, including usage limits.
                $validation = $this->checkEligibility(
                    $offer,
                    (int) $cart->user_id,
                    $subtotal,
                    $platform,
                    $zoneIds
                );

                if (!$validation['eligible']) {
                    Log::info(
                        self::LOG_PREFIX . ' OFFER_SKIPPED',
                        [
                            'trace_id' => $traceId,
                            'offer_id' => $offer->id,
                            'reason' => $validation['message'],
                        ]
                    );

                    continue;
                }

                $offerProducts = $this->getOfferProducts(
                    $offer,
                    $traceId
                );

                foreach ($offerProducts as $offerProduct) {
                    $productId = (int) ($offerProduct->product_id ?? 0);

                    if ($productId <= 0) {
                        continue;
                    }

                    // Only one automatic offer per product.
                    if (isset($selectedProducts[$productId])) {
                        continue;
                    }

                    $matchingItems = $regularItems->filter(
                        function ($item) use ($productId, $offerProduct, $offer) {
                            if ((int) $item->product_id !== $productId) {
                                return false;
                            }

                            $configuredVariantId =
                                $offerProduct->product_variant_id
                                ?? $offer->product_variant_id
                                ?? null;

                            if (
                                $configuredVariantId !== null
                                && (int) $item->weight_variant_id
                                    !== (int) $configuredVariantId
                            ) {
                                return false;
                            }

                            return true;
                        }
                    );

                    if ($matchingItems->isEmpty()) {
                        continue;
                    }

                    // Attach the offer to the largest matching cart row.
                    $targetItem = $matchingItems
                        ->sortByDesc(
                            fn ($item) =>
                                (float) $item->price * (int) $item->quantity
                        )
                        ->first();

                    $selectedProducts[$productId] = (int) $offer->id;

                    $mappingKey = $offer->id . ':' . $targetItem->id;

                    $desiredMappings[$mappingKey] = [
                        'cart_id' => (int) $cart->id,
                        'offer_id' => (int) $offer->id,
                        'cart_item_id' => (int) $targetItem->id,
                        'product_id' => $productId,
                        'is_free_product' => (bool) (
                            $offerProduct->is_free_product
                            ?? $offer->is_free_product
                            ?? false
                        ),
                    ];
                }
            }

            $added = 0;
            $removed = 0;

            DB::transaction(function () use (
                $cart,
                $desiredMappings,
                $traceId,
                &$added,
                &$removed
            ) {
                $existingMappings = CartProductOffer::query()
                    ->where('cart_id', $cart->id)
                    ->lockForUpdate()
                    ->get();

                $desiredKeys = array_fill_keys(
                    array_keys($desiredMappings),
                    true
                );

                // Remove obsolete mappings only, never cart items.
                foreach ($existingMappings as $mapping) {
                    $key = $mapping->offer_id
                        . ':'
                        . $mapping->cart_item_id;

                    if (!isset($desiredKeys[$key])) {
                        $mapping->delete();
                        $removed++;

                        Log::info(
                            self::LOG_PREFIX . ' MAPPING_REMOVED',
                            [
                                'trace_id' => $traceId,
                                'mapping_id' => $mapping->id,
                                'offer_id' => $mapping->offer_id,
                                'cart_item_id' => $mapping->cart_item_id,
                            ]
                        );
                    }
                }

                // Insert missing mappings.
                foreach ($desiredMappings as $desired) {
                    $exists = CartProductOffer::query()
                        ->where('cart_id', $cart->id)
                        ->where('offer_id', $desired['offer_id'])
                        ->where('cart_item_id', $desired['cart_item_id'])
                        ->exists();

                    if ($exists) {
                        continue;
                    }

                    CartProductOffer::create([
                        'cart_id' => $desired['cart_id'],
                        'offer_id' => $desired['offer_id'],
                        'cart_item_id' => $desired['cart_item_id'],
                    ]);

                    $added++;

                    Log::info(
                        self::LOG_PREFIX . ' MAPPING_CREATED',
                        [
                            'trace_id' => $traceId,
                            'cart_id' => $desired['cart_id'],
                            'offer_id' => $desired['offer_id'],
                            'cart_item_id' => $desired['cart_item_id'],
                            'product_id' => $desired['product_id'],
                        ]
                    );
                }
            });

            $result = [
                'success' => true,
                'added' => $added,
                'removed' => $removed,
                'updated' => 0,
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

    /**
     * Read coupon_offer_products first.
     * Fall back to legacy product configuration on coupons.
     */
    private function getOfferProducts(
        Coupon $offer,
        string $traceId
    ): Collection {
        $configuredProducts = CouponOfferProduct::query()
            ->where('coupon_id', $offer->id)
            ->get();

        Log::info(self::LOG_PREFIX . ' OFFER_CONFIG_TABLE_CHECK', [
            'trace_id' => $traceId,
            'offer_id' => $offer->id,
            'rows_found' => $configuredProducts->count(),
        ]);

        if ($configuredProducts->isNotEmpty()) {
            return $configuredProducts;
        }

        if (!$offer->product_id) {
            return collect();
        }

        return collect([
            (object) [
                'product_id' => $offer->product_id,
                'product_variant_id' => $offer->product_variant_id,
                'is_free_product' => $offer->is_free_product,
                'offer_quantity' => $offer->offer_quantity,
                'offer_unit' => $offer->offer_unit,
                'offer_price' => $offer->offer_price,
            ],
        ]);
    }
}
