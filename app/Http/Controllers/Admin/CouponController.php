<?php

namespace App\Http\Controllers\Admin;

use App\Models\Coupon;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CouponController extends BaseCrudController
{
    protected $model = Coupon::class;

    private function rules(?int $id = null): array
    {
        return [
            // Basic details
            'offer_type' => [
                'required',
                Rule::in(['coupon', 'product']),
            ],

            'platform' => [
                'required',
                Rule::in(['app', 'website', 'both']),
            ],
            // Product offer settings
            'auto_apply' => [
                'nullable',
                'boolean',
            ],

            'offer_selection_mode' => [
                'nullable',
                Rule::in(['single', 'multiple']),
            ],

            'max_selectable_products' => [
                'nullable',
                'integer',
                'min:1',
                'required_if:offer_selection_mode,multiple',
            ],
            'code' => [
                'nullable',
                'required_if:offer_type,coupon',
                'string',
                'max:100',
                Rule::unique('coupons', 'code')->ignore($id),
            ],

            // Coupon discount fields
            'discount_type' => [
                'nullable',
                'required_if:offer_type,coupon',
                Rule::in(['percentage', 'fixed', 'bogo']),
            ],

            'discount_value' => [
                'nullable',
                'required_if:offer_type,coupon',
                'numeric',
                'min:0',
            ],

            'maximum_discount_amount' => [
                'nullable',
                'numeric',
                'min:0',
                'required_if:discount_type,percentage',
            ],

            'minimum_order_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            // Legacy single-product fields
            'product_id' => [
                'nullable',
                'integer',
                'exists:products,id',
            ],

            'product_variant_id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')
                    ->whereNull('deleted_at'),
            ],

            'is_free_product' => [
                'nullable',
                'boolean',
            ],

            'offer_quantity' => [
                'nullable',
                'numeric',
                'gt:0',
            ],

            'offer_unit' => [
                'nullable',
                Rule::in(['g', 'kg', 'piece', 'pack']),
            ],

            'offer_price' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            // Multiple product offers
            // Multiple product offers
            'offer_products' => [
                'exclude_unless:offer_type,product',
                'nullable',
                'array',
                'min:1',
            ],

            'offer_products.*.product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'offer_products.*.product_variant_id' => [
                'nullable',
                'integer',
                Rule::exists('product_variants', 'id')
                    ->whereNull('deleted_at'),
            ],

            'offer_products.*.is_free_product' => [
                'required',
                'boolean',
            ],

            'offer_products.*.offer_quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'offer_products.*.offer_unit' => [
                'required',
                Rule::in(['g', 'kg', 'piece', 'pack']),
            ],

            'offer_products.*.offer_price' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            // Usage limits
            'usage_limit' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'user_usage_limit' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'usage_cooldown_value' => [
                'nullable',
                'numeric',
                'gt:0',
            ],

            'usage_cooldown_unit' => [
                'nullable',
                Rule::in(['minutes', 'hours', 'days']),
            ],

            // Validity
            'starts_at' => [
                'nullable',
                'date',
            ],

            'expires_at' => [
                'nullable',
                'date',
                'after_or_equal:starts_at',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            // Delivery zones
            'delivery_zone_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'delivery_zone_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:delivery_zones,id',
            ],
        ];
    }

    /**
     * Validate and prepare coupon data.
     */
    private function validatedData(
        Request $request,
        ?int $id = null
    ): array {
        $data = $request->validate($this->rules($id));

        /*
    |--------------------------------------------------------------------------
    | Common fields and defaults
    |--------------------------------------------------------------------------
    */

        /*
|--------------------------------------------------------------------------
| Common fields and defaults
|--------------------------------------------------------------------------
*/

        $data['offer_type'] = $data['offer_type'] ?? 'coupon';
        $data['platform'] = $data['platform'] ?? 'both';

        $data['auto_apply'] = (bool) ($data['auto_apply'] ?? false);

        $data['offer_selection_mode'] =
            $data['offer_selection_mode'] ?? 'single';

        $data['max_selectable_products'] =
            $data['max_selectable_products'] !== null
            ? (int) $data['max_selectable_products']
            : null;

        $data['minimum_order_amount'] =
            $data['minimum_order_amount'] ?? 0;

        $data['usage_limit'] = $data['usage_limit'] ?? null;
        $data['user_usage_limit'] = $data['user_usage_limit'] ?? null;

        $data['usage_cooldown_value'] =
            $data['usage_cooldown_value'] ?? null;

        $data['usage_cooldown_unit'] =
            $data['usage_cooldown_unit'] ?? null;

        $data['starts_at'] = $data['starts_at'] ?? null;
        $data['expires_at'] = $data['expires_at'] ?? null;

        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        /*
    |--------------------------------------------------------------------------
    | Normalize product offer data
    |--------------------------------------------------------------------------
    */

        $offerProducts = $data['offer_products'] ?? [];

        // Backward compatibility: old single-product request.
        if (
            $data['offer_type'] === 'product' &&
            empty($offerProducts) &&
            !empty($data['product_id'])
        ) {
            $offerProducts = [[
                'product_id' => $data['product_id'],
                'product_variant_id' => $data['product_variant_id'] ?? null,
                'is_free_product' => $data['is_free_product'] ?? false,
                'offer_quantity' => $data['offer_quantity'] ?? null,
                'offer_unit' => $data['offer_unit'] ?? null,
                'offer_price' => $data['offer_price'] ?? null,
            ]];
        }

        if (
            $data['offer_type'] === 'product' &&
            empty($offerProducts)
        ) {
            throw ValidationException::withMessages([
                'offer_products' =>
                'At least one product is required for a product offer.',
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | Validate offer product details
    |--------------------------------------------------------------------------
    */

        if ($data['offer_type'] === 'product') {

            foreach ($offerProducts as $index => &$product) {

                $isFree = (bool) ($product['is_free_product'] ?? false);

                $product['is_free_product'] = $isFree;

                if ($isFree) {
                    $product['offer_price'] = 0;
                } else {
                    if (
                        !isset($product['offer_price']) ||
                        !is_numeric($product['offer_price']) ||
                        (float) $product['offer_price'] < 0
                    ) {
                        throw ValidationException::withMessages([
                            "offer_products.$index.offer_price" =>
                            'A valid offer price is required for a paid product offer.',
                        ]);
                    }

                    $product['offer_price'] =
                        (float) $product['offer_price'];
                }

                // Validate selected variant belongs to selected product.
                if (!empty($product['product_variant_id'])) {

                    $variant = ProductVariant::query()
                        ->where('id', $product['product_variant_id'])
                        ->where('product_id', $product['product_id'])
                        ->whereNull('deleted_at')
                        ->exists();

                    if (!$variant) {
                        throw ValidationException::withMessages([
                            "offer_products.$index.product_variant_id" =>
                            'The selected variant does not belong to this product.',
                        ]);
                    }
                }

                $product['offer_quantity'] =
                    (float) ($product['offer_quantity'] ?? 1);

                $product['product_variant_id'] =
                    $product['product_variant_id'] ?: null;
            }

            unset($product);
        }

        /*
    |--------------------------------------------------------------------------
    | Coupon offer
    |--------------------------------------------------------------------------
    */

        if ($data['offer_type'] === 'coupon') {

            if (
                $data['discount_type'] === 'percentage' &&
                (float) $data['discount_value'] > 100
            ) {
                throw ValidationException::withMessages([
                    'discount_value' =>
                    'Percentage discount cannot exceed 100%.',
                ]);
            }

            if ($data['discount_type'] === 'fixed') {
                $data['maximum_discount_amount'] = null;
            }

            $data['product_id'] = null;
            $data['product_variant_id'] = null;
            $data['is_free_product'] = false;
            $data['offer_quantity'] = null;
            $data['offer_unit'] = null;
            $data['offer_price'] = null;

            // Product-specific settings are not applicable.
            // Product-specific settings are not applicable.
            $data['auto_apply'] = (bool) ($data['auto_apply'] ?? false);
            $data['offer_selection_mode'] = 'single';
            $data['max_selectable_products'] = null;

            $offerProducts = [];
        }

        /*
    |--------------------------------------------------------------------------
    | Product offer
    |--------------------------------------------------------------------------
    */

        if ($data['offer_type'] === 'product') {

            $data['code'] = null;
            $data['discount_type'] = 'fixed';
            $data['discount_value'] = 0;
            $data['maximum_discount_amount'] = null;

            // Validate selection mode.
            if (
                $data['offer_selection_mode'] === 'single'
            ) {
                $data['max_selectable_products'] = 1;
            }

            if (
                $data['offer_selection_mode'] === 'multiple' &&
                $data['max_selectable_products'] !== null
            ) {
                $data['max_selectable_products'] =
                    (int) $data['max_selectable_products'];
            }

            // Retain first product in legacy columns for compatibility.
            $firstProduct = $offerProducts[0];

            $data['product_id'] = $firstProduct['product_id'];

            $data['product_variant_id'] =
                $firstProduct['product_variant_id'];

            $data['is_free_product'] =
                $firstProduct['is_free_product'];

            $data['offer_quantity'] =
                $firstProduct['offer_quantity'];

            $data['offer_unit'] =
                $firstProduct['offer_unit'];

            $data['offer_price'] =
                $firstProduct['offer_price'];
        }

        /*
    |--------------------------------------------------------------------------
    | Separate related data from coupons table data
    |--------------------------------------------------------------------------
    */

        unset(
            $data['delivery_zone_ids'],
            $data['offer_products']
        );

        return [
            'coupon_data' => $data,
            'offer_products' => $offerProducts,
        ];
    }

    /**
     * Create offer.
     */
    public function store(Request $request)
    {
        $validated = $this->validatedData($request);

        $data = $validated['coupon_data'];
        $offerProducts = $validated['offer_products'];

        $zoneIds = $request->input('delivery_zone_ids', []);

        $coupon = DB::transaction(function () use (
            $data,
            $offerProducts,
            $zoneIds
        ) {
            $coupon = Coupon::create($data);

            // Save delivery zones.
            $coupon->deliveryZones()->sync($zoneIds);

            // Save multiple product offers.
            if ($coupon->offer_type === 'product') {
                $coupon->offerProducts()->createMany($offerProducts);
            }

            return $coupon;
        });

        $coupon->load([
            'deliveryZones',
            'product',
            'productVariant',
            'offerProducts.product',
            'offerProducts.variant',
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Offer created successfully.',
            'data' => $coupon,
        ], 201);
    }

    /**
     * Update offer.
     */
    public function update(Request $request, $id)
    {
        $coupon = Coupon::findOrFail($id);

        $validated = $this->validatedData(
            $request,
            (int) $coupon->id
        );

        $data = $validated['coupon_data'];
        $offerProducts = $validated['offer_products'];

        $zoneIds = $request->input('delivery_zone_ids', []);

        DB::transaction(function () use (
            $coupon,
            $data,
            $offerProducts,
            $zoneIds
        ) {
            $coupon->update($data);

            // Update delivery zones.
            $coupon->deliveryZones()->sync($zoneIds);

            // Replace existing product offers.
            $coupon->offerProducts()->delete();

            if ($coupon->offer_type === 'product') {
                $coupon->offerProducts()->createMany($offerProducts);
            }
        });

        $coupon->refresh();

        $coupon->load([
            'deliveryZones',
            'product',
            'productVariant',
            'offerProducts.product',
            'offerProducts.variant',
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Offer updated successfully.',
            'data' => $coupon,
        ]);
    }

    /**
     * List offers.
     */
    public function index()
    {
        $coupons = Coupon::with([
            'deliveryZones:id,name,pincode',
            'product:id,name',
            'productVariant:id,product_id,weight,size',
            'offerProducts.product:id,name',
            'offerProducts.variant:id,product_id,weight,size',
        ])
            ->withCount([
                'orders as coupon_usage_count',
                'productOfferOrders as product_usage_count',
            ])
            ->latest()
            ->paginate(15);

        $coupons->getCollection()->transform(function ($coupon) {

            // Calculate usage based on offer type
            $usageCount = $coupon->offer_type === 'coupon'
                ? $coupon->coupon_usage_count
                : $coupon->product_usage_count;

            $coupon->usage_count = $usageCount;

            // Calculate remaining usage
            $coupon->remaining_usage = $coupon->usage_limit !== null
                ? max(0, $coupon->usage_limit - $usageCount)
                : null;

            // Remove intermediate count fields
            unset(
                $coupon->coupon_usage_count,
                $coupon->product_usage_count
            );

            return $coupon;
        });

        return response()->json([
            'status' => true,
            'data' => $coupons,
        ]);
    }

    /**
     * Show one offer.
     */
    public function show($id)
    {
        $coupon = Coupon::with([
            'deliveryZones:id,name,pincode',
            'product:id,name',
            'productVariant:id,product_id,weight,size',
            'offerProducts.product:id,name',
            'offerProducts.variant:id,product_id,weight,size',
        ])->findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $coupon,
        ]);
    }
}
