<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Models\HomeSection;
use App\Services\DeliveryAvailabilityService;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $latitude = (float) $request->latitude;
        $longitude = (float) $request->longitude;

        /*
        |--------------------------------------------------------------------------
        | CHECK DELIVERY ONLY ONCE
        |--------------------------------------------------------------------------
        */

        $availability = app(DeliveryAvailabilityService::class)
            ->check($latitude, $longitude);

        if (!$availability['success']) {
            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' => $availability['message'],
                'available_slots' => $availability['slots'] ?? [],
                'data' => [
                    'banners' => [],
                    'categories' => [],
                    'popular_products' => [],
                    'home_sections' => [],
                ],
            ]);
        }

        $availableZoneIds = $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' => 'No delivery zone available for your location.',
                'data' => [
                    'banners' => [],
                    'categories' => [],
                    'popular_products' => [],
                    'home_sections' => [],
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | LOAD ALL HOME DATA
        |--------------------------------------------------------------------------
        */

        /*
        |--------------------------------------------------------------------------
        | BANNERS
        |--------------------------------------------------------------------------
        */

        $banners = Banner::where('status', 1)
            ->where(function ($query) use ($availableZoneIds) {

                $query->whereHas('product.deliveryZones', function ($q) use ($availableZoneIds) {
                    $q->whereIn('delivery_zones.id', $availableZoneIds);
                });

                $query->orWhereHas(
                    'category.products.deliveryZones',
                    function ($q) use ($availableZoneIds) {
                        $q->whereIn('delivery_zones.id', $availableZoneIds);
                    }
                );
            })
            ->orderBy('display_order')
            ->get()
            ->map(function ($banner) {
                return [
                    'id' => $banner->id,
                    'title' => $banner->title,
                    'image' => $banner->image_url,
                    'category_id' => $banner->category_id,
                    'product_id' => $banner->product_id,
                ];
            })
            ->values();


        /*
        |--------------------------------------------------------------------------
        | CATEGORIES
        |--------------------------------------------------------------------------
        */

        $categories = Category::withCount([
            'products' => function ($q) use ($availableZoneIds) {

                $q->whereHas('weightVariants', function ($variant) {
                    $variant->where('is_available', 1);
                })
                ->whereHas('deliveryZones', function ($zone) use ($availableZoneIds) {
                    $zone->whereIn(
                        'delivery_zones.id',
                        $availableZoneIds
                    );
                });
            }
        ])
        ->where('is_active', 1)
        ->whereHas('products', function ($q) use ($availableZoneIds) {

            $q->whereHas('weightVariants', function ($variant) {
                $variant->where('is_available', 1);
            })
            ->whereHas('deliveryZones', function ($zone) use ($availableZoneIds) {
                $zone->whereIn(
                    'delivery_zones.id',
                    $availableZoneIds
                );
            });
        })
        ->orderBy('sort_order')
        ->get();

        $defaultImage = asset('mastya.png');

        $categories = $categories->map(function ($category) use ($defaultImage) {

            return [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,

                'image' => $category->image
                    ? asset('storage/' . ltrim($category->image, '/'))
                    : $defaultImage,

                'product_count' => $category->products_count,
            ];
        })->values();


        /*
        |--------------------------------------------------------------------------
        | POPULAR PRODUCTS
        |--------------------------------------------------------------------------
        */

        $limit = 6;

        $orderedProducts = Product::with([
            'categories',
            'weightVariants'
        ])
        ->withSum(
            'orderItems as total_sold',
            'quantity'
        )
        ->whereHas('weightVariants', function ($variant) {
            $variant->where('is_available', 1);
        })
        ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
            $q->whereIn(
                'delivery_zones.id',
                $availableZoneIds
            );
        })
        ->orderByDesc('total_sold')
        ->limit($limit)
        ->get();


        /*
        |--------------------------------------------------------------------------
        | FILL REMAINING POPULAR PRODUCTS
        |--------------------------------------------------------------------------
        */

        if ($orderedProducts->count() < $limit) {

            $remaining = $limit - $orderedProducts->count();

            $randomProducts = Product::with([
                'categories',
                'weightVariants'
            ])
            ->whereHas('weightVariants', function ($variant) {
                $variant->where('is_available', 1);
            })
            ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
                $q->whereIn(
                    'delivery_zones.id',
                    $availableZoneIds
                );
            })
            ->whereNotIn(
                'id',
                $orderedProducts->pluck('id')
            )
            ->inRandomOrder()
            ->limit($remaining)
            ->get();

            $popularProducts = $orderedProducts->concat(
                $randomProducts
            );

        } else {

            $popularProducts = $orderedProducts;
        }

        $popularProducts = $popularProducts
            ->map(function ($product) {
                return $this->mobileProductData($product);
            })
            ->values();


        /*
        |--------------------------------------------------------------------------
        | HOME SECTIONS
        |--------------------------------------------------------------------------
        */

        $sections = HomeSection::with([
            'products' => function ($query) use ($availableZoneIds) {

                $query
                    ->with([
                        'weightVariants',
                        'categories'
                    ])
                    ->whereHas(
                        'deliveryZones',
                        function ($q) use ($availableZoneIds) {

                            $q->whereIn(
                                'delivery_zones.id',
                                $availableZoneIds
                            );
                        }
                    );
            }
        ])
        ->where('is_active', 1)
        ->orderBy('sort_order')
        ->get();

        $homeSections = $sections
            ->map(function ($section) {

                return [
                    'id' => $section->id,
                    'title' => $section->title,
                    'sub_title' => $section->sub_title,

                    'products' => $section->products
                        ->values()
                        ->map(function ($product) {
                            return $this->mobileProductData($product);
                        }),
                ];
            })
            ->filter(function ($section) {
                return $section['products']->count() > 0;
            })
            ->values();


        /*
        |--------------------------------------------------------------------------
        | FINAL RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,

            'delivery_available' => true,

            'message' => 'Home data fetched successfully',

            'available_slots' =>
                $availability['slots'] ?? [],

            'data' => [
                'banners' => $banners,

                'categories' => $categories,

                'popular_products' => $popularProducts,

                'home_sections' => $homeSections,
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | MOBILE PRODUCT FORMAT
    |--------------------------------------------------------------------------
    */

    private function mobileProductData(
        Product $product,
        $availableZoneIds = null
    ) {
        $variants = $product->weightVariants;

        /*
    |--------------------------------------------------------------------------
    | APPLY ZONE INVENTORY STATUS
    |--------------------------------------------------------------------------
    */

        $variants = $variants->map(
            function ($variant) {

                /*
            |--------------------------------------------------------------------------
            | Get zone inventory for this variant
            |--------------------------------------------------------------------------
            */

                $zoneInventory = $variant->inventories
                    ->first();

                if ($zoneInventory) {

                    /*
                |--------------------------------------------------------------------------
                | IMPORTANT:
                | Use zone_inventory status
                |--------------------------------------------------------------------------
                */

                    $variant->zone_stock_status =
                        $zoneInventory->stock_status;

                    $variant->zone_stock =
                        (int) $zoneInventory->stock;
                } else {

                    /*
                |--------------------------------------------------------------------------
                | No zone inventory record
                |--------------------------------------------------------------------------
                */

                    $variant->zone_stock_status = null;
                    $variant->zone_stock = 0;
                }

                return $variant;
            }
        );

        /*
    |--------------------------------------------------------------------------
    | LOWEST VARIANT
    |--------------------------------------------------------------------------
    */

        /*
|--------------------------------------------------------------------------
| LOWEST / HIGHEST PRICE
|--------------------------------------------------------------------------
*/

        $lowestVariant = $variants
            ->filter(function ($variant) {
                return $variant->price !== null;
            })
            ->sortBy(function ($variant) {
                return $variant->effective_price;
            })
            ->first();

        $highestVariant = $variants
            ->filter(function ($variant) {
                return $variant->price !== null;
            })
            ->sortByDesc(function ($variant) {
                return $variant->effective_price;
            })
            ->first();

        $lowestPrice = null;
        $highestPrice = null;

        if ($lowestVariant) {
            $lowestPrice = (float) $lowestVariant->effective_price;
        }

        if ($highestVariant) {
            $highestPrice = (float) $highestVariant->effective_price;
        }

        /*
    |--------------------------------------------------------------------------
    | DISCOUNT
    |--------------------------------------------------------------------------
    */

        $discountPercentage = 0;

        if (
            $lowestVariant &&
            $lowestVariant->price !== null &&
            $lowestVariant->effective_price < $lowestVariant->price
        ) {

            $discountPercentage = round(
                (
                    (
                        $lowestVariant->price -
                        $lowestVariant->effective_price
                    )
                    /
                    $lowestVariant->price
                ) * 100
            );
        }

        /*
    |--------------------------------------------------------------------------
    | TOTAL STOCK
    |--------------------------------------------------------------------------
    */

        $totalStock = $variants->sum(
            function ($variant) {

                if (
                    isset($variant->zone_stock)
                ) {
                    return (int) $variant->zone_stock;
                }

                return (int) $variant->stock;
            }
        );

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'name' => $product->name,

            'description' => $product->description,

            'categories' => $product->categories
                ->map(function ($category) {

                    return [
                        'id' => $category->id,
                        'name' => $category->name,
                    ];
                })
                ->values(),

            'price' => $highestPrice,
            'lowest_price' => $lowestPrice,

            'discount_percentage' => $discountPercentage,

            'weight' => $variants
                ->pluck('weight')
                ->filter()
                ->unique()
                ->implode(', '),

            'variants' => $variants
                ->map(function ($variant) {

                    $effectivePrice =
                        $variant->effective_price;

                    $discount = 0;

                    if (
                        $variant->price !== null &&
                        $effectivePrice < $variant->price
                    ) {

                        $discount = round(
                            (
                                (
                                    $variant->price -
                                    $effectivePrice
                                )
                                /
                                $variant->price
                            ) * 100
                        );
                    }

                    /*
                |--------------------------------------------------------------------------
                | ZONE STATUS
                |--------------------------------------------------------------------------
                */

                    $zoneStatus =
                        $variant->zone_stock_status
                        ?? $variant->stock_status;

                    $zoneStock =
                        isset($variant->zone_stock)
                        ? (int) $variant->zone_stock
                        : (int) $variant->stock;

                    return [

                        'id' => $variant->id,

                        'name' => $variant->name,

                        'weight' => $variant->weight,

                        'price' =>
                        $variant->price !== null
                            ? (float) $variant->price
                            : null,

                        'effective_price' =>
                        (float) $effectivePrice,

                        'discount_percentage' =>
                        $discount,

                        /*
                    |--------------------------------------------------------------------------
                    | ZONE INVENTORY STOCK
                    |--------------------------------------------------------------------------
                    */

                        'stock' =>
                        $zoneStock,

                        'is_available' =>
                        (bool) $variant->is_available,

                        'manage_stock' =>
                        (bool) $variant->manage_stock,

                        /*
                    |--------------------------------------------------------------------------
                    | IMPORTANT:
                    | Return zone_inventory.stock_status
                    |--------------------------------------------------------------------------
                    */

                        'stock_status' =>
                        $zoneStatus,
                    ];
                })
                ->values(),

            'stock' => $totalStock,

            'sold_quantity' =>
            (int) ($product->sold_quantity ?? 0),

            'thumbnail' =>
            $product->thumbnail_url,
        ];
    }

}