<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CustomerAddress;
use App\Models\WebSetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CartBillService
{
    protected DeliveryZoneService $deliveryZoneService;

    public function __construct(DeliveryZoneService $deliveryZoneService)
    {
        $this->deliveryZoneService = $deliveryZoneService;
    }

    /**
     * Calculate the complete cart bill and save the calculated values.
     *
     * Regular cart items:
     * - Used for minimum order eligibility.
     * - Used for normal coupon calculation.
     *
     * Product offer items:
     * - Stored as separate cart_items rows.
     * - Identified by applied_offer_id.
     * - Their offer price is included in the payable amount.
     * - Their offer_discount_amount is included in product_offer_savings.
     *
     * @return array
     */
    public function calculate(
        Cart $cart,
        ?CustomerAddress $address = null,
        string $platform = 'both'
    ): array {
        return DB::transaction(function () use ($cart, $address, $platform) {

            $cart = Cart::with(['items', 'coupon'])
                ->where('id', $cart->id)
                ->lockForUpdate()
                ->firstOrFail();

            /*
            |--------------------------------------------------------------------------
            | 1. CUSTOMER ADDRESS
            |--------------------------------------------------------------------------
            */

            if (!$address) {
                $address = CustomerAddress::where('user_id', $cart->user_id)
                    ->where('is_default', 1)
                    ->first();
            }

            /*
            |--------------------------------------------------------------------------
            | 2. SEPARATE REGULAR ITEMS AND PRODUCT OFFER ITEMS
            |--------------------------------------------------------------------------
            |
            | Regular items:
            |   applied_offer_id IS NULL
            |   is_free_offer = 0
            |
            | Product offer items:
            |   applied_offer_id IS NOT NULL
            |
            | Offer items must not be included in regular minimum-order
            | eligibility or normal coupon calculation.
            |
            */

            $allItems = $cart->items;

            $regularItems = $allItems
                ->filter(function ($item) {
                    return empty($item->applied_offer_id)
                        && !(bool) $item->is_free_offer;
                })
                ->values();

            $offerItems = $allItems
                ->filter(function ($item) {
                    return !empty($item->applied_offer_id);
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | 3. REGULAR ITEM TOTAL
            |--------------------------------------------------------------------------
            |
            | This amount is used for:
            | - Product offer minimum order eligibility.
            | - Normal coupon minimum order eligibility.
            | - Delivery minimum order eligibility.
            |
            */

            $regularItemTotal = 0;

            foreach ($regularItems as $item) {
                $regularItemTotal +=
                    (float) $item->price * (int) $item->quantity;
            }

            $regularItemTotal = round($regularItemTotal, 2);

            /*
            |--------------------------------------------------------------------------
            | 4. DELIVERY ZONE AND DELIVERY CHARGE
            |--------------------------------------------------------------------------
            */

            $deliveryAvailable = false;
            $deliveryMessage = null;

            $deliveryZone = null;
            $deliveryRule = null;
            $deliveryDistance = null;

            $deliveryCharge = 0;
            $minimumOrderAmount = 0;
            $minimumOrderMet = true;

            $deliveryLatitude = null;
            $deliveryLongitude = null;

            if (!$address) {

                $deliveryMessage = 'Please add a delivery address.';
                $minimumOrderMet = false;

            } elseif (
                $address->latitude === null ||
                $address->latitude === '' ||
                $address->longitude === null ||
                $address->longitude === ''
            ) {

                $deliveryMessage = 'Unable to determine delivery location.';
                $minimumOrderMet = false;

            } else {

                $deliveryLatitude = (float) $address->latitude;
                $deliveryLongitude = (float) $address->longitude;

                /*
                 * Use the existing delivery-zone service.
                 * This calculates Google driving distance and matches
                 * delivery_zone_distance_rules.
                 *
                 * Important: regularItemTotal is used here, not the
                 * total including product offer items.
                 */
                $deliveryResult = $this->deliveryZoneService->checkLocation(
                    $deliveryLatitude,
                    $deliveryLongitude,
                    $regularItemTotal
                );

                $deliveryAvailable = (bool) (
                    $deliveryResult['delivery_available'] ?? false
                );

                $deliveryMessage = $deliveryResult['message'] ?? null;

                $deliveryZone = $deliveryResult['zone'] ?? null;
                $deliveryRule = $deliveryResult['distance_rule'] ?? null;
                $deliveryDistance = $deliveryResult['distance'] ?? null;

                $minimumOrderAmount = (float) (
                    $deliveryResult['minimum_order_amount'] ?? 0
                );

                $minimumOrderMet = (bool) (
                    $deliveryResult['minimum_order_met'] ?? true
                );

                $deliveryCharge = (float) (
                    $deliveryResult['delivery_charge'] ?? 0
                );

                /*
                 * Apply free delivery threshold from the matched rule.
                 */
                if ($deliveryAvailable && $deliveryRule) {

                    $ruleCharge = (float) (
                        $deliveryRule['delivery_charge'] ?? 0
                    );

                    $freeDeliveryAbove = $deliveryRule['free_delivery_above']
                        ?? null;

                    if (
                        $freeDeliveryAbove !== null &&
                        $regularItemTotal >= (float) $freeDeliveryAbove
                    ) {
                        $deliveryCharge = 0;
                    } else {
                        $deliveryCharge = $ruleCharge;
                    }
                }
            }

            $deliveryCharge = round($deliveryCharge, 2);

            $deliveryZoneId = data_get($deliveryZone, 'id');

            /*
            |--------------------------------------------------------------------------
            | 5. RESET REGULAR ITEM OFFER SAVINGS
            |--------------------------------------------------------------------------
            |
            | Product offers are now separate cart rows.
            | Do not calculate their savings against regular cart items.
            |
            | Reset regular item discount values to avoid old discounts
            | remaining after an offer is removed.
            |
            */

            foreach ($regularItems as $item) {

                $item->forceFill([
                    'offer_discount_amount' => 0,
                    'offer_applied_price' => round(
                        (float) $item->price,
                        2
                    ),
                ])->save();
            }

            /*
            |--------------------------------------------------------------------------
            | 6. LOAD APPLIED PRODUCT OFFERS
            |--------------------------------------------------------------------------
            |
            | The applied_offer_id column identifies separate offer rows.
            | cart_product_offers provides the offer-to-cart-item mapping.
            |
            */

            $offerIds = $offerItems
                ->pluck('applied_offer_id')
                ->filter()
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values();

            $offers = collect();

            if ($offerIds->isNotEmpty()) {
                $offers = Coupon::query()
                    ->whereIn('id', $offerIds)
                    ->get()
                    ->keyBy('id');
            }
/*
|--------------------------------------------------------------------------
| Validate cart product offer mappings
|--------------------------------------------------------------------------
|
| An offer is considered applied only when a matching record exists
| in cart_product_offers for this cart, offer and cart item.
|
*/

$validOfferMappings = DB::table('cart_product_offers')
    ->where('cart_id', $cart->id)
    ->whereIn('cart_item_id', $offerItems->pluck('id')->all())
    ->whereIn('offer_id', $offerIds->all())
    ->get()
    ->keyBy(function ($mapping) {
        return $mapping->offer_id . '_' . $mapping->cart_item_id;
    });
            /*
            |--------------------------------------------------------------------------
            | 7. CALCULATE APPLIED PRODUCT OFFER ITEMS
            |--------------------------------------------------------------------------
            |
            | Offer row price:
            |   The configured offer package price.
            |
            | offer_discount_amount:
            |   The actual saving against the normal product price.
            |
            | offer_applied_price:
            |   The effective payable unit/package price.
            |
            */

            $productOfferSavings = 0;
            $offerItemsPayable = 0;

            $appliedOffers = [];

            foreach ($offerItems as $item) {

                $offerId = (int) $item->applied_offer_id;
                $offer = $offers->get($offerId);

                /*
                 * Do not include invalid or deleted offer references
                 * as active applied offers.
                 *
                 * The cart row is still included in payable amount
                 * using its stored price to avoid losing cart value.
                 */
                $quantity = max(1, (int) $item->quantity);

                $payableUnitPrice = $item->offer_applied_price !== null
                    ? (float) $item->offer_applied_price
                    : (float) $item->price;

                $payableAmount = round(
                    max(0, $payableUnitPrice * $quantity),
                    2
                );

                $saving = round(
                    max(0, (float) $item->offer_discount_amount),
                    2
                );

                /*
                 * Ignore an inactive, expired, not-yet-started or
                 * platform-invalid offer for the applied offer response.
                 *
                 * Existing offer cart row price remains payable.
                 */
               $mappingKey = $offerId . '_' . $item->id;

$mappingExists = $validOfferMappings->has($mappingKey);

$offerValid = $offer !== null && $mappingExists;

                if ($offerValid) {

                    $allowedPlatforms = $this->allowedPlatforms($platform);

                    if (
                        !(bool) $offer->is_active ||
                        $offer->offer_type !== 'product' ||
                        !in_array(
                            strtolower((string) $offer->platform),
                            $allowedPlatforms,
                            true
                        )
                    ) {
                        $offerValid = false;
                    }

                    if (
                        $offer->starts_at &&
                        now()->lt($offer->starts_at)
                    ) {
                        $offerValid = false;
                    }

                    if (
                        $offer->expires_at &&
                        now()->gt($offer->expires_at)
                    ) {
                        $offerValid = false;
                    }

                    /*
                     * Offer minimum order is based on regular items only.
                     */
                    if (
                        $regularItemTotal <
                        (float) ($offer->minimum_order_amount ?? 0)
                    ) {
                        $offerValid = false;
                    }

                    /*
                     * Check delivery-zone restrictions.
                     */
                    $restrictedZoneIds = $offer->deliveryZones()
                        ->pluck('delivery_zones.id')
                        ->map(fn ($id) => (int) $id);

                    if (
                        $restrictedZoneIds->isNotEmpty() &&
                        (
                            !$deliveryZoneId ||
                            !$restrictedZoneIds->contains(
                                (int) $deliveryZoneId
                            )
                        )
                    ) {
                        $offerValid = false;
                    }
                }

                /*
                 * Invalid offer rows are not counted as applied discounts.
                 * Their stored item price remains payable until the
                 * offer synchronization/removal process removes them.
                 */
                if (!$offerValid) {

                    $offerItemsPayable += $payableAmount;

                    continue;
                }

                /*
                 * Free offers should always have zero payable amount.
                 */
                $isFreeProduct = (bool) $item->is_free_offer;

                if ($isFreeProduct) {
                    $payableAmount = 0;
                    $payableUnitPrice = 0;
                    $saving = round(
                        max(0, (float) $item->offer_discount_amount),
                        2
                    );
                }

                $offerQuantity = $item->offer_quantity !== null
                    ? (float) $item->offer_quantity
                    : null;

                $offerUnit = $item->offer_unit ?? null;

                /*
                 * The stored discount amount is the source of truth.
                 * Do not calculate an assumed normal retail price.
                 */
                $originalAmount = round(
                    $payableAmount + $saving,
                    2
                );

                $productOfferSavings += $saving;
                $offerItemsPayable += $payableAmount;

                $appliedOffers[] = [
                    'offer_id' => (int) $offer->id,
                    'offer_code' => $offer->code,
                    'offer_title' => data_get($offer, 'title'),
                    'offer_subtitle' => data_get($offer, 'subtitle'),

                    'cart_item_id' => (int) $item->id,
                    'product_id' => (int) $item->product_id,
                    'product_variant_id' => $item->weight_variant_id
                        ? (int) $item->weight_variant_id
                        : null,

                    'quantity' => $quantity,

                    'offer_quantity' => $offerQuantity,
                    'eligible_quantity' => $offerQuantity,
                    'offer_unit' => $offerUnit,

                    'is_free_product' => $isFreeProduct,

                    'original_amount' => $originalAmount,
                    'offer_amount' => $payableAmount,
                    'savings' => $saving,
                    'payable_amount' => $payableAmount,

                    'cart_item_type' => 'offer',
                ];
            }

            $productOfferSavings = round($productOfferSavings, 2);
            $offerItemsPayable = round($offerItemsPayable, 2);

            /*
            |--------------------------------------------------------------------------
            | 8. TOTAL ITEM AMOUNT
            |--------------------------------------------------------------------------
            |
            | Includes:
            | - Regular cart items.
            | - Paid product offer items.
            |
            | Free offer rows contribute zero.
            |
            */

            $itemTotal = round(
                $regularItemTotal + $offerItemsPayable,
                2
            );

            /*
            |--------------------------------------------------------------------------
            | 9. NORMAL COUPON DISCOUNT
            |--------------------------------------------------------------------------
            |
            | Normal coupons are stored in carts.coupon_id.
            |
            | Coupon minimum order is checked against regularItemTotal.
            | Coupon discount is calculated against regularItemTotal.
            | Product offer items are not used to qualify for coupons.
            |
            */

            $couponDiscount = 0;
            $couponData = null;

            $coupon = $cart->coupon;

            if (
                $coupon &&
                $coupon->offer_type === 'coupon' &&
                (bool) $coupon->is_active
            ) {

                $allowedPlatforms = $this->allowedPlatforms($platform);

                $couponValid =
                    in_array(
                        strtolower((string) $coupon->platform),
                        $allowedPlatforms,
                        true
                    ) &&
                    (!$coupon->starts_at || now()->gte($coupon->starts_at)) &&
                    (!$coupon->expires_at || now()->lte($coupon->expires_at));

                /*
                 * Coupon minimum order amount.
                 */
                $couponMinimumOrder = (float) (
                    $coupon->minimum_order_amount ?? 0
                );

                if ($regularItemTotal < $couponMinimumOrder) {
                    $couponValid = false;
                }

                /*
                 * Coupon delivery-zone restrictions.
                 */
                $couponZoneIds = $coupon->deliveryZones()
                    ->pluck('delivery_zones.id')
                    ->map(fn ($id) => (int) $id);

                if (
                    $couponZoneIds->isNotEmpty() &&
                    (
                        !$deliveryZoneId ||
                        !$couponZoneIds->contains((int) $deliveryZoneId)
                    )
                ) {
                    $couponValid = false;
                }

                if ($couponValid) {

                    if ($coupon->discount_type === 'percentage') {

                        $couponDiscount = (
                            $regularItemTotal *
                            (float) $coupon->discount_value
                        ) / 100;

                        if ($coupon->maximum_discount_amount !== null) {

                            $couponDiscount = min(
                                $couponDiscount,
                                (float) $coupon->maximum_discount_amount
                            );
                        }

                    } elseif ($coupon->discount_type === 'fixed') {

                        $couponDiscount = (float) $coupon->discount_value;
                    }

                    /*
                     * Do not allow the coupon to discount more than
                     * the regular cart amount.
                     *
                     * Product offer rows are not coupon-discounted.
                     */
                    $couponDiscount = round(
                        min(
                            max(0, $couponDiscount),
                            $regularItemTotal
                        ),
                        2
                    );

                    $couponData = [
                        'coupon_id' => (int) $coupon->id,
                        'coupon_code' => $coupon->code,
                        'discount_type' => $coupon->discount_type,
                        'discount_value' => (float) $coupon->discount_value,
                        'discount_amount' => $couponDiscount,
                    ];
                }
            }

            /*
            |--------------------------------------------------------------------------
            | 10. SUBTOTAL AFTER DISCOUNTS
            |--------------------------------------------------------------------------
            |
            | Formula:
            |
            | Regular item total
            | + Paid offer item total
            | - Product offer savings
            | - Normal coupon discount
            |
            */

            $subtotal = round(
                max(
                    0,
                    $itemTotal -
                    $productOfferSavings -
                    $couponDiscount
                ),
                2
            );

            /*
            |--------------------------------------------------------------------------
            | 11. TAX
            |--------------------------------------------------------------------------
            |
            | Tax is calculated after product offer savings and
            | normal coupon discount.
            |
            */

            $settings = WebSetting::first();

            $taxPercentage = (float) (
                $settings->tax_percentage ?? 0
            );

            $taxAmount = 0;

            if ($taxPercentage > 0) {
                $taxAmount = (
                    $subtotal * $taxPercentage
                ) / 100;
            }

            $taxAmount = round($taxAmount, 2);

            /*
            |--------------------------------------------------------------------------
            | 12. ADDITIONAL CHARGES
            |--------------------------------------------------------------------------
            */

            $additionalCharges = 0;

            /*
            |--------------------------------------------------------------------------
            | 13. GRAND TOTAL
            |--------------------------------------------------------------------------
            */

            $grandTotal = round(
                max(
                    0,
                    $subtotal +
                    $taxAmount +
                    $deliveryCharge +
                    $additionalCharges
                ),
                2
            );

            /*
            |--------------------------------------------------------------------------
            | 14. SAVE CART BILL SUMMARY
            |--------------------------------------------------------------------------
            */

            $cart->forceFill([
                'item_total' => $itemTotal,
                'subtotal' => $subtotal,
                'product_offer_savings' => $productOfferSavings,
                'coupon_discount' => $couponDiscount,
                'tax_amount' => $taxAmount,
                'delivery_charge' => $deliveryCharge,
                'additional_charges' => $additionalCharges,
                'grand_total' => $grandTotal,
                'delivery_zone_id' => $deliveryZoneId ?: null,
                'delivery_distance_km' => $deliveryDistance,
            ])->save();

            /*
            |--------------------------------------------------------------------------
            | 15. BILL SUMMARY
            |--------------------------------------------------------------------------
            */

            $billSummary = [
                'item_total' => $itemTotal,
                'product_offer_savings' => $productOfferSavings,
                'coupon_discount' => $couponDiscount,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'delivery_charge' => $deliveryCharge,
                'additional_charges' => $additionalCharges,
                'grand_total' => $grandTotal,

                // Existing API compatibility fields.
                'discount' => round(
                    $productOfferSavings + $couponDiscount,
                    2
                ),

                'taxes' => $taxAmount,
                'delivery_fee' => $deliveryCharge,
                'delivery_distance' => $deliveryDistance,
                'total_amount' => $grandTotal,
            ];

            /*
            |--------------------------------------------------------------------------
            | 16. RETURN COMPLETE BILL DATA
            |--------------------------------------------------------------------------
            */

            return [
                'cart_id' => $cart->id,

                'bill_summary' => $billSummary,

                'item_total' => $itemTotal,
                'product_offer_savings' => $productOfferSavings,
                'coupon_discount' => $couponDiscount,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'delivery_charge' => $deliveryCharge,
                'additional_charges' => $additionalCharges,
                'grand_total' => $grandTotal,

                'coupon' => $couponData,

                /*
                 * New key requested by the frontend.
                 */
                'applied_offer' => $appliedOffers,

                /*
                 * Keep the old key for API compatibility.
                 */
                'applied_offers' => $appliedOffers,

                'delivery_available' => $deliveryAvailable,
                'delivery_message' => $deliveryMessage,

                'delivery_zone' => $deliveryZone,
                'delivery_zone_id' => $deliveryZoneId,
                'delivery_distance' => $deliveryDistance,
                'delivery_rule' => $deliveryRule,

                'delivery_location' => [
                    'latitude' => $deliveryLatitude,
                    'longitude' => $deliveryLongitude,
                ],

                'minimum_order' => [
                    'amount' => round($minimumOrderAmount, 2),
                    'cart_amount' => $regularItemTotal,
                    'met' => $minimumOrderMet,
                    'remaining' => round(
                        max(0, $minimumOrderAmount - $regularItemTotal),
                        2
                    ),
                ],

                'minimum_order_amount' => round(
                    $minimumOrderAmount,
                    2
                ),

                'minimum_order_met' => $minimumOrderMet,
            ];
        });
    }

    /**
     * Return the platforms allowed for the requested platform.
     */
    protected function allowedPlatforms(string $platform): array
    {
        return match (strtolower($platform)) {
            'app' => ['app', 'both'],
            'website' => ['website', 'both'],
            'both' => ['app', 'website', 'both'],
            default => [strtolower($platform), 'both'],
        };
    }

    /**
     * Return only the bill summary.
     */
    public function getBillSummary(
        Cart $cart,
        ?CustomerAddress $address = null,
        string $platform = 'both'
    ): array {
        $result = $this->calculate($cart, $address, $platform);

        return $result['bill_summary'];
    }
}