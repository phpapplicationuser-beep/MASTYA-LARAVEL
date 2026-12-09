<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Models\HomeSection;
use Illuminate\Http\Request;
use App\Models\CuttingStyle;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\ZoneInventory;
use Illuminate\Support\Facades\Storage;
use App\Models\DeliveryZone;
use App\Services\DeliveryAvailabilityService;

class HomeController extends Controller
{
    public function index(Request $request)
    {
        /*
        |--------------------------------------------------------------------------
        | BANNERS
        |--------------------------------------------------------------------------
        */

        $banners = Banner::where('status', 1)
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
            'products' => function ($q) {
                $q->whereHas('weightVariants', function ($variant) {
                    $variant->where('is_available', 1);
                });
            }
        ])
            ->where('is_active', 1)
            ->whereHas('products', function ($q) {
                $q->whereHas('weightVariants', function ($variant) {
                    $variant->where('is_available', 1);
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
            'products' => function ($query) {

                $query->with([
                    'weightVariants',
                    'categories'
                ]);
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

            'message' => 'Home data fetched successfully',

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

    private function mobileProductData(Product $product)
    {
        /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

        $variants = $product->weightVariants;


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

        $totalStock = $variants->sum(function ($variant) {
            return (int) $variant->stock;
        });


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


            /*
            |--------------------------------------------------------------------------
            | CATEGORIES
            |--------------------------------------------------------------------------
            */

            'categories' => $product->categories
                ->map(function ($category) {

                    return [
                        'id' => $category->id,
                        'name' => $category->name,
                    ];
                })
                ->values(),


            /*
            |--------------------------------------------------------------------------
            | PRICE
            |--------------------------------------------------------------------------
            */

            'price' => $highestPrice,

            'lowest_price' => $lowestPrice,

            'discount_percentage' => $discountPercentage,


            /*
            |--------------------------------------------------------------------------
            | WEIGHT
            |--------------------------------------------------------------------------
            */

            'weight' => $variants
                ->pluck('weight')
                ->filter()
                ->unique()
                ->implode(', '),


            /*
            |--------------------------------------------------------------------------
            | VARIANTS
            |--------------------------------------------------------------------------
            */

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


                    return [

                        'id' => $variant->id,

                        'name' => $variant->name,

                        'size' => $variant->size,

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
                        | GLOBAL STOCK
                        |--------------------------------------------------------------------------
                        */

                        'stock' =>
                        (int) $variant->stock,

                        'is_available' =>
                        (bool) $variant->is_available,

                        'manage_stock' =>
                        (bool) $variant->manage_stock,

                        'stock_status' =>
                        $variant->stock_status,
                    ];
                })
                ->values(),


            /*
            |--------------------------------------------------------------------------
            | TOTAL STOCK
            |--------------------------------------------------------------------------
            */

            'stock' => $totalStock,


            /*
            |--------------------------------------------------------------------------
            | SOLD QUANTITY
            |--------------------------------------------------------------------------
            */

            'sold_quantity' =>
            (int) ($product->sold_quantity ?? 0),


            /*
            |--------------------------------------------------------------------------
            | THUMBNAIL
            |--------------------------------------------------------------------------
            */

            'thumbnail' =>
            $product->thumbnail_url,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | WEB PRODUCTS
    |--------------------------------------------------------------------------
    |
    | Location-independent product listing.
    |
    | Products are NOT filtered by delivery zone.
    | Products unavailable in the user's location are still displayed.
    |
    */
    public function webProducts(Request $request)
    {
        $request->validate([
            'latitude'        => 'nullable|numeric|between:-90,90',
            'longitude'       => 'nullable|numeric|between:-180,180',
            'availability'    => 'nullable|in:in_stock,out_of_stock',
            'sort_by'         => 'nullable|string',
            'search'          => 'nullable|string',
            'category'        => 'nullable|string',
            'category_id'     => 'nullable|integer',
            'home_section_id' => 'nullable|integer',
            'min_price'       => 'nullable|numeric|min:0',
            'max_price'       => 'nullable|numeric|min:0',
        ]);

        /*
    |--------------------------------------------------------------------------
    | DELIVERY AVAILABILITY
    |--------------------------------------------------------------------------
    |
    | Coordinates are optional for the web.
    |
    | Coordinates supplied + delivery available:
    |     Use inventory from matching zones.
    |
    | Coordinates missing or delivery unavailable:
    |     Still display products using global variant information.
    |
    */

        $deliveryAvailable = false;
        $availableZoneIds = collect();
        $deliveryMessage = null;
        $availableSlots = [];

        if (
            $request->filled('latitude') &&
            $request->filled('longitude')
        ) {
            $deliveryResult = app(DeliveryAvailabilityService::class)
                ->check(
                    $request->latitude,
                    $request->longitude
                );

            $deliveryAvailable = (bool) (
                $deliveryResult['success'] ?? false
            );

            $availableZoneIds = collect(
                $deliveryResult['zone_ids'] ?? []
            )
                ->filter()
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values();

            $deliveryMessage = $deliveryResult['message'] ?? null;
            $availableSlots = $deliveryResult['slots'] ?? [];
        }

        // Only use zone-based inventory when matching zones exist.
        $useZoneInventory = $deliveryAvailable
            && $availableZoneIds->isNotEmpty();

        $zoneIds = $availableZoneIds->all();
        $stockAvailability = $request->availability;

        /*
    |--------------------------------------------------------------------------
    | BASE QUERY
    |--------------------------------------------------------------------------
    */

        $query = Product::query()
            ->with([
                'categories',
                'weightVariants' => function ($variantQuery) use (
                    $useZoneInventory,
                    $zoneIds
                ) {
                    $variantQuery->select(
                        'id',
                        'product_id',
                        'size',
                        'weight',
                        'price',
                        'stock',
                        'is_available',
                        'manage_stock',
                        'stock_status'
                    );

                    if ($useZoneInventory) {
                        $variantQuery->with([
                            'inventories' => function ($inventoryQuery) use (
                                $zoneIds
                            ) {
                                $inventoryQuery
                                    ->whereIn(
                                        'delivery_zone_id',
                                        $zoneIds
                                    )
                                    ->whereHas(
                                        'deliveryZone',
                                        function ($zoneQuery) {
                                            $zoneQuery
                                                ->where('is_active', true)
                                                ->where('pause_orders', false);
                                        }
                                    )
                                    ->select(
                                        'id',
                                        'delivery_zone_id',
                                        'product_variant_id',
                                        'stock',
                                        'stock_status'
                                    );
                            },
                        ]);
                    }
                },
            ])
            ->withSum(
                'orderItems as sold_quantity',
                'quantity'
            );

        /*
    |--------------------------------------------------------------------------
    | AVAILABILITY FILTER
    |--------------------------------------------------------------------------
    |
    | With matching delivery zones:
    |     Check zone_inventory.
    |
    | Without matching delivery zones:
    |     Use global variant stock, but do not exclude products just because
    |     the customer's location is outside a delivery zone.
    |
    */

        if ($stockAvailability) {
            $query->whereHas(
                'weightVariants',
                function ($variantQuery) use (
                    $stockAvailability,
                    $useZoneInventory,
                    $zoneIds
                ) {
                    if ($useZoneInventory) {
                        $variantQuery->whereHas(
                            'inventories',
                            function ($inventoryQuery) use (
                                $stockAvailability,
                                $zoneIds
                            ) {
                                $inventoryQuery
                                    ->whereIn(
                                        'delivery_zone_id',
                                        $zoneIds
                                    )
                                    ->whereHas(
                                        'deliveryZone',
                                        function ($zoneQuery) {
                                            $zoneQuery
                                                ->where('is_active', true)
                                                ->where('pause_orders', false);
                                        }
                                    )
                                    ->where(
                                        'stock_status',
                                        $stockAvailability
                                    );

                                if ($stockAvailability === 'in_stock') {
                                    $inventoryQuery->where('stock', '>', 0);
                                }
                            }
                        );
                    } else {
                        $variantQuery->where(
                            'stock_status',
                            $stockAvailability
                        );

                        if ($stockAvailability === 'in_stock') {
                            $variantQuery->where(function ($q) {
                                $q->where('manage_stock', false)
                                    ->orWhere('stock', '>', 0);
                            });
                        }
                    }
                }
            );
        }

        /*
    |--------------------------------------------------------------------------
    | SEARCH
    |--------------------------------------------------------------------------
    */

        if ($request->filled('search')) {
            $search = trim($request->search);

            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhereHas(
                        'categories',
                        function ($categoryQuery) use ($search) {
                            $categoryQuery->where(
                                'name',
                                'LIKE',
                                "%{$search}%"
                            );
                        }
                    );
            });
        }

        /*
    |--------------------------------------------------------------------------
    | CATEGORY SLUG
    |--------------------------------------------------------------------------
    */

        if (
            $request->filled('category') &&
            $request->category !== 'all'
        ) {
            $categoryId = Category::where(
                'slug',
                $request->category
            )->value('id');

            if ($categoryId) {
                $query->whereHas(
                    'categories',
                    function ($categoryQuery) use ($categoryId) {
                        $categoryQuery->where(
                            'categories.id',
                            $categoryId
                        );
                    }
                );
            }
        }

        /*
    |--------------------------------------------------------------------------
    | CATEGORY ID
    |--------------------------------------------------------------------------
    */

        if ($request->filled('category_id')) {
            $query->whereHas(
                'categories',
                function ($categoryQuery) use ($request) {
                    $categoryQuery->where(
                        'categories.id',
                        $request->category_id
                    );
                }
            );
        }

        /*
    |--------------------------------------------------------------------------
    | HOME SECTION
    |--------------------------------------------------------------------------
    */

        if ($request->filled('home_section_id')) {
            $query->whereHas(
                'homeSections',
                function ($sectionQuery) use ($request) {
                    $sectionQuery->where(
                        'home_sections.id',
                        $request->home_section_id
                    );
                }
            );
        }

        /*
    |--------------------------------------------------------------------------
    | MINIMUM PRICE
    |--------------------------------------------------------------------------
    */

        if ($request->filled('min_price')) {
            $query->whereHas(
                'weightVariants',
                function ($variantQuery) use ($request) {
                    $variantQuery->where(
                        'price',
                        '>=',
                        $request->min_price
                    );
                }
            );
        }

        /*
    |--------------------------------------------------------------------------
    | MAXIMUM PRICE
    |--------------------------------------------------------------------------
    */

        if ($request->filled('max_price')) {
            $query->whereHas(
                'weightVariants',
                function ($variantQuery) use ($request) {
                    $variantQuery->where(
                        'price',
                        '<=',
                        $request->max_price
                    );
                }
            );
        }

        /*
    |--------------------------------------------------------------------------
    | DEFAULT STOCK PRIORITY
    |--------------------------------------------------------------------------
    |
    | When no availability filter is selected:
    |     1. In-stock products first.
    |     2. Other products afterward.
    |
    */

        if (!$stockAvailability) {
            if ($useZoneInventory) {
                $query->orderByRaw(
                    'CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM product_variants pv
                        INNER JOIN zone_inventory zi
                            ON zi.product_variant_id = pv.id
                        INNER JOIN delivery_zones dz
                            ON dz.id = zi.delivery_zone_id
                        WHERE pv.product_id = products.id
                            AND pv.deleted_at IS NULL
                            AND zi.delivery_zone_id IN (' .
                        implode(',', array_map('intval', $zoneIds)) .
                        ')
                            AND dz.is_active = 1
                            AND dz.pause_orders = 0
                            AND zi.stock_status = "in_stock"
                            AND zi.stock > 0
                    )
                    THEN 0
                    ELSE 1
                END ASC'
                );
            } else {
                $query->orderByRaw(
                    'CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM product_variants pv
                        WHERE pv.product_id = products.id
                            AND pv.deleted_at IS NULL
                            AND (
                                pv.stock_status = "in_stock"
                                AND (
                                    pv.manage_stock = 0
                                    OR pv.stock > 0
                                )
                            )
                    )
                    THEN 0
                    ELSE 1
                END ASC'
                );
            }
        }

        /*
    |--------------------------------------------------------------------------
    | SORTING
    |--------------------------------------------------------------------------
    */

        switch ($request->sort_by) {
            case 'a_to_z':
            case 'az':
            case 'name_asc':
                $query->orderBy('name', 'ASC');
                break;

            case 'z_to_a':
            case 'za':
            case 'name_desc':
                $query->orderBy('name', 'DESC');
                break;

            case 'price_low_high':
                $query->orderByRaw(
                    'COALESCE(
                    (
                        SELECT MIN(pv.price)
                        FROM product_variants pv
                        WHERE pv.product_id = products.id
                            AND pv.deleted_at IS NULL
                    ),
                    0
                ) ASC'
                );
                break;

            case 'price_high_low':
                $query->orderByRaw(
                    'COALESCE(
                    (
                        SELECT MAX(pv.price)
                        FROM product_variants pv
                        WHERE pv.product_id = products.id
                            AND pv.deleted_at IS NULL
                    ),
                    0
                ) DESC'
                );
                break;

            case 'popular':
            case 'popularity':
                $query->orderByDesc('sold_quantity');
                break;

            case 'newest':
            default:
                $query->latest();
                break;
        }

        /*
    |--------------------------------------------------------------------------
    | FETCH PRODUCTS
    |--------------------------------------------------------------------------
    */

        $products = $query->get();

        /*
    |--------------------------------------------------------------------------
    | APPLY ZONE STOCK TO MANAGED VARIANTS
    |--------------------------------------------------------------------------
    |
    | Keep all variants in the response.
    |
    | For managed-stock variants, use the matching zone's inventory when
    | available. If no matching inventory exists, report zero stock.
    |
    | For non-managed variants, preserve the variant's own availability.
    |
    */

        if ($useZoneInventory) {
            $products->each(function ($product) {
                $product->weightVariants->each(function ($variant) {
                    if (!$variant->manage_stock) {
                        return;
                    }

                    $inventories = $variant->inventories ?? collect();

                    $selectedInventory = $inventories->first(
                        function ($inventory) {
                            return $inventory->stock_status === 'in_stock'
                                && (int) $inventory->stock > 0;
                        }
                    );

                    if (!$selectedInventory) {
                        $selectedInventory = $inventories->first();
                    }

                    if ($selectedInventory) {
                        $variant->setAttribute(
                            'stock',
                            (int) $selectedInventory->stock
                        );

                        $variant->setAttribute(
                            'stock_status',
                            $selectedInventory->stock_status
                        );

                        $variant->setAttribute(
                            'is_available',
                            $selectedInventory->stock_status === 'in_stock'
                                && (int) $selectedInventory->stock > 0
                        );
                    } else {
                        $variant->setAttribute('stock', 0);
                        $variant->setAttribute(
                            'stock_status',
                            'out_of_stock'
                        );
                        $variant->setAttribute('is_available', false);
                    }
                });
            });
        }

        /*
    |--------------------------------------------------------------------------
    | FORMAT PRODUCTS
    |--------------------------------------------------------------------------
    */

        $data = $products->map(function ($product) {
            return $this->webProductData($product);
        })->values();

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([
            'success'            => true,
            'message'             => 'Web products fetched successfully',
            'count'               => $data->count(),
            'delivery_available'  => $deliveryAvailable,
            'available_zone_ids'  => $availableZoneIds->all(),
            'delivery_message'    => $deliveryMessage,
            'available_slots'     => $availableSlots,
            'data'                => $data,
        ]);
    }
    public function webProductsold(Request $request)
    {
        $request->validate([
            'availability' => 'nullable|in:in_stock,out_of_stock',
            'sort_by'       => 'nullable|string',
            'search'        => 'nullable|string',
            'category'      => 'nullable|string',
            'category_id'   => 'nullable|integer',
            'home_section_id' => 'nullable|integer',
            'min_price'     => 'nullable|numeric',
            'max_price'     => 'nullable|numeric',
        ]);

        /*
        |--------------------------------------------------------------------------
        | AVAILABILITY FILTER
        |--------------------------------------------------------------------------
        */

        $stockAvailability = $request->availability;

        /*
        |--------------------------------------------------------------------------
        | BASE QUERY
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | No deliveryZones filter here.
        | No latitude / longitude required.
        |
        */

        $query = Product::query()
            ->with([
                'categories',
            ])
            ->withSum(
                'orderItems as sold_quantity',
                'quantity'
            );

        /*
        |--------------------------------------------------------------------------
        | LOAD VARIANTS
        |--------------------------------------------------------------------------
        |
        | For web:
        |
        | - Return ALL variants
        | - Return global product variant stock
        | - Do not filter using zone_inventory
        |
        */

        $query->with([
            'weightVariants' => function ($variantQuery) {
                $variantQuery->select(
                    'id',
                    'product_id',
                    'size',
                    'weight',
                    'price',
                    'stock',
                    'is_available',
                    'manage_stock',
                    'stock_status'
                );
            },
            'categories',
        ]);

        /*
        |--------------------------------------------------------------------------
        | AVAILABILITY FILTER
        |--------------------------------------------------------------------------
        |
        | Web availability is based on product_variants.
        |
        */

        if ($stockAvailability) {

            $query->whereHas(
                'weightVariants',
                function ($variantQuery) use ($stockAvailability) {

                    $variantQuery->where(
                        'stock_status',
                        $stockAvailability
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | SEARCH
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = trim($request->search);

            $query->where(function ($q) use ($search) {

                $q->where(
                    'name',
                    'LIKE',
                    "%{$search}%"
                )

                    ->orWhereHas(
                        'categories',
                        function ($categoryQuery) use ($search) {

                            $categoryQuery->where(
                                'name',
                                'LIKE',
                                "%{$search}%"
                            );
                        }
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | CATEGORY SLUG
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled('category') &&
            $request->category !== 'all'
        ) {

            $categoryId = Category::where(
                'slug',
                $request->category
            )->value('id');

            if ($categoryId) {

                $query->whereHas(
                    'categories',
                    function ($q) use ($categoryId) {

                        $q->where(
                            'categories.id',
                            $categoryId
                        );
                    }
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | CATEGORY ID
        |--------------------------------------------------------------------------
        */

        if ($request->filled('category_id')) {

            $query->whereHas(
                'categories',
                function ($q) use ($request) {

                    $q->where(
                        'categories.id',
                        $request->category_id
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | HOME SECTION
        |--------------------------------------------------------------------------
        */

        if ($request->filled('home_section_id')) {

            $query->whereHas(
                'homeSections',
                function ($q) use ($request) {

                    $q->where(
                        'home_sections.id',
                        $request->home_section_id
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | MIN PRICE
        |--------------------------------------------------------------------------
        */

        if ($request->filled('min_price')) {

            $query->whereHas(
                'weightVariants',
                function ($q) use ($request) {

                    $q->where(
                        'price',
                        '>=',
                        $request->min_price
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | MAX PRICE
        |--------------------------------------------------------------------------
        */

        if ($request->filled('max_price')) {

            $query->whereHas(
                'weightVariants',
                function ($q) use ($request) {

                    $q->where(
                        'price',
                        '<=',
                        $request->max_price
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | DEFAULT STOCK PRIORITY
        |--------------------------------------------------------------------------
        |
        | When no availability filter:
        |
        | 1. Products with at least one available variant
        | 2. Out-of-stock products
        |
        */

        if (!$stockAvailability) {

            $query->orderByRaw(
                'CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM product_variants pv
                        WHERE pv.product_id = products.id
                        AND pv.deleted_at IS NULL
                        AND (
                            pv.stock_status = "in_stock"
                            OR (
                                pv.manage_stock = 1
                                AND pv.stock > 0
                            )
                        )
                    )
                    THEN 0
                    ELSE 1
                END ASC'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | SORT
        |--------------------------------------------------------------------------
        */

        switch ($request->sort_by) {

            /*
            |--------------------------------------------------------------------------
            | A TO Z
            |--------------------------------------------------------------------------
            */

            case 'a_to_z':
            case 'az':
            case 'name_asc':

                $query->orderBy(
                    'name',
                    'ASC'
                );

                break;

            /*
            |--------------------------------------------------------------------------
            | Z TO A
            |--------------------------------------------------------------------------
            */

            case 'z_to_a':
            case 'za':
            case 'name_desc':

                $query->orderBy(
                    'name',
                    'DESC'
                );

                break;

            /*
            |--------------------------------------------------------------------------
            | PRICE LOW TO HIGH
            |--------------------------------------------------------------------------
            */

            case 'price_low_high':

                $query->orderByRaw(
                    'COALESCE(
                        (
                            SELECT MIN(pv.price)
                            FROM product_variants pv
                            WHERE pv.product_id = products.id
                            AND pv.deleted_at IS NULL
                        ),
                        0
                    ) ASC'
                );

                break;

            /*
            |--------------------------------------------------------------------------
            | PRICE HIGH TO LOW
            |--------------------------------------------------------------------------
            */

            case 'price_high_low':

                $query->orderByRaw(
                    'COALESCE(
                        (
                            SELECT MAX(pv.price)
                            FROM product_variants pv
                            WHERE pv.product_id = products.id
                            AND pv.deleted_at IS NULL
                        ),
                        0
                    ) DESC'
                );

                break;

            /*
            |--------------------------------------------------------------------------
            | POPULAR
            |--------------------------------------------------------------------------
            */

            case 'popular':
            case 'popularity':

                $query->orderByDesc(
                    'sold_quantity'
                );

                break;

            /*
            |--------------------------------------------------------------------------
            | NEWEST
            |--------------------------------------------------------------------------
            */

            case 'newest':

                $query->latest();

                break;

            /*
            |--------------------------------------------------------------------------
            | DEFAULT
            |--------------------------------------------------------------------------
            */

            default:

                $query->latest();

                break;
        }

        /*
        |--------------------------------------------------------------------------
        | GET PRODUCTS
        |--------------------------------------------------------------------------
        */

        $products = $query->get();

        /*
        |--------------------------------------------------------------------------
        | FORMAT PRODUCTS
        |--------------------------------------------------------------------------
        |
        | Do NOT call mobileProductData() because that method currently
        | expects location/zone information.
        |
        */

        $data = $products->map(function ($product) {

            return $this->webProductData($product);
        })->values();

        /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,
            'message' => 'Web products fetched successfully',
            'count'   => $data->count(),
            'data'    => $data,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | WEB PRODUCT OPTIONS
    |--------------------------------------------------------------------------
    |
    | Location-independent product options.
    |
    | This allows web users to open a product and see:
    |
    | - All sizes
    | - All weights
    | - All variants
    | - Global stock
    | - Cutting styles
    |
    | Even if the product is not currently deliverable to their location.
    |
    */

    public function webProductOptions(Product $product, Request $request)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | VALIDATE LOCATION
        |--------------------------------------------------------------------------
        */

            $request->validate([
                'latitude'  => 'required|numeric',
                'longitude' => 'required|numeric',
            ]);

            /*
        |--------------------------------------------------------------------------
        | CHECK DELIVERY AVAILABILITY
        |--------------------------------------------------------------------------
        */

            $availability = app(DeliveryAvailabilityService::class)
                ->check(
                    $request->latitude,
                    $request->longitude
                );

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONE IDS
        |--------------------------------------------------------------------------
        |
        | If delivery is available:
        |     Show variants from matching delivery zones.
        |
        | If delivery is NOT available:
        |     Show all variants and all configured locations.
        |
        */

            $deliveryAvailable = (bool) ($availability['success'] ?? false);

            $availableZoneIds = collect(
                $availability['zone_ids'] ?? []
            )
                ->filter()
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

            /*
        |--------------------------------------------------------------------------
        | LOAD VARIANTS
        |--------------------------------------------------------------------------
        |
        | We load ALL variants first.
        |
        | Then:
        |
        | 1. Delivery available
        |    -> use only matching zone inventory
        |
        | 2. Delivery unavailable
        |    -> use all zone inventory
        |
        */

            $product->load([
                'weightVariants' => function ($query) {

                    $query->select(
                        'id',
                        'product_id',
                        'size',
                        'weight',
                        'price',
                        'stock',
                        'is_available',
                        'manage_stock',
                        'stock_status'
                    )
                        ->with([
                            'inventories' => function ($inventoryQuery) {

                                $inventoryQuery
                                    ->select(
                                        'id',
                                        'delivery_zone_id',
                                        'product_variant_id',
                                        'stock',
                                        'stock_status'
                                    )
                                    ->with([
                                        'deliveryZone:id,name,pincode,address,is_active,pause_orders'
                                    ]);
                            }
                        ]);
                }
            ]);

            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            $cuttingStyles = CuttingStyle::select(
                'id',
                'name'
            )
                ->orderBy('name')
                ->get();

            /*
        |--------------------------------------------------------------------------
        | FORMAT WEIGHT VARIANTS
        |--------------------------------------------------------------------------
        */

            $weightVariants = $product->weightVariants
                ->map(function ($variant) use (
                    $deliveryAvailable,
                    $availableZoneIds
                ) {

                    /*
                |--------------------------------------------------------------------------
                | ALL INVENTORIES
                |--------------------------------------------------------------------------
                */

                    $allInventories = $variant->inventories
                        ->filter(function ($inventory) {

                            return $inventory->deliveryZone
                                && $inventory->deliveryZone->is_active
                                && !$inventory->deliveryZone->pause_orders;
                        })
                        ->values();

                    /*
                |--------------------------------------------------------------------------
                | MATCHING INVENTORIES
                |--------------------------------------------------------------------------
                |
                | If delivery is available:
                |     Only inventories belonging to the matching zones.
                |
                | If delivery is NOT available:
                |     Use all inventories.
                |
                */

                    if ($deliveryAvailable && !empty($availableZoneIds)) {

                        $matchingInventories = $allInventories
                            ->filter(function ($inventory) use (
                                $availableZoneIds
                            ) {

                                return in_array(
                                    (int) $inventory->delivery_zone_id,
                                    $availableZoneIds,
                                    true
                                );
                            })
                            ->values();
                    } else {

                        /*
                    |--------------------------------------------------------------------------
                    | NO DELIVERY LOCATION
                    |--------------------------------------------------------------------------
                    |
                    | Show all configured locations.
                    |
                    */

                        $matchingInventories = $allInventories;
                    }

                    /*
                |--------------------------------------------------------------------------
                | DELIVERY LOCATIONS
                |--------------------------------------------------------------------------
                |
                | This tells frontend exactly where this variant is available.
                |
                */

                    $deliveryLocations = $matchingInventories
                        ->map(function ($inventory) {

                            $zone = $inventory->deliveryZone;

                            if (!$zone) {
                                return null;
                            }

                            return [
                                'id' =>
                                (int) $zone->id,

                                'name' =>
                                $zone->name,

                                'pincode' =>
                                $zone->pincode,

                                'address' =>
                                $zone->address,

                                'stock' =>
                                (int) $inventory->stock,

                                'stock_status' =>
                                $inventory->stock_status,

                                'is_available' =>
                                $inventory->stock_status === 'in_stock'
                                    && (int) $inventory->stock > 0,
                            ];
                        })
                        ->filter()
                        ->values();

                    /*
                |--------------------------------------------------------------------------
                | SELECT INVENTORY FOR THIS REQUEST
                |--------------------------------------------------------------------------
                |
                | When delivery is available:
                |     Prefer an in-stock matching location.
                |
                | Otherwise:
                |     Use first matching location.
                |
                */

                    $selectedInventory = $matchingInventories
                        ->first(function ($inventory) {

                            return $inventory->stock_status === 'in_stock'
                                && (int) $inventory->stock > 0;
                        });

                    /*
                |--------------------------------------------------------------------------
                | FALLBACK TO FIRST INVENTORY
                |--------------------------------------------------------------------------
                */

                    if (!$selectedInventory) {
                        $selectedInventory =
                            $matchingInventories->first();
                    }

                    /*
                |--------------------------------------------------------------------------
                | MANAGE STOCK
                |--------------------------------------------------------------------------
                */

                    if ($variant->manage_stock) {

                        /*
                    |--------------------------------------------------------------------------
                    | ZONE BASED STOCK
                    |--------------------------------------------------------------------------
                    */

                        if ($selectedInventory) {

                            $stock =
                                (int) $selectedInventory->stock;

                            $stockStatus =
                                $selectedInventory->stock_status;

                            $isAvailable =
                                $stock > 0
                                && $stockStatus === 'in_stock';
                        } else {

                            /*
                        |--------------------------------------------------------------------------
                        | NO INVENTORY FOR THIS LOCATION
                        |--------------------------------------------------------------------------
                        */

                            $stock = 0;

                            $stockStatus =
                                'out_of_stock';

                            $isAvailable = false;
                        }
                    } else {

                        /*
                    |--------------------------------------------------------------------------
                    | NON MANAGED STOCK
                    |--------------------------------------------------------------------------
                    |
                    | For variants where stock is not managed,
                    | use product variant availability.
                    |
                    */

                        $stock =
                            $selectedInventory
                            ? (int) $selectedInventory->stock
                            : (int) $variant->stock;

                        $isAvailable =
                            (bool) $variant->is_available;

                        $stockStatus =
                            $isAvailable
                            ? 'in_stock'
                            : 'out_of_stock';
                    }

                    /*
                |--------------------------------------------------------------------------
                | SELECTED DELIVERY LOCATION
                |--------------------------------------------------------------------------
                */

                    $selectedLocation = null;

                    if ($selectedInventory && $selectedInventory->deliveryZone) {

                        $zone =
                            $selectedInventory->deliveryZone;

                        $selectedLocation = [

                            'id' =>
                            (int) $zone->id,

                            'name' =>
                            $zone->name,

                            'pincode' =>
                            $zone->pincode,

                            'address' =>
                            $zone->address,

                        ];
                    }

                    /*
                |--------------------------------------------------------------------------
                | RETURN VARIANT
                |--------------------------------------------------------------------------
                */

                    return [

                        'id' =>
                        (int) $variant->id,

                        'size' =>
                        $variant->size,

                        'weight' =>
                        $variant->weight,

                        'price' =>
                        $variant->price !== null
                            ? (float) $variant->price
                            : null,

                        /*
                    |--------------------------------------------------------------------------
                    | STOCK
                    |--------------------------------------------------------------------------
                    */

                        'stock' =>
                        $stock,

                        'is_available' =>
                        $isAvailable,

                        'manage_stock' =>
                        (bool) $variant->manage_stock,

                        'stock_status' =>
                        $stockStatus,

                        /*
                    |--------------------------------------------------------------------------
                    | SELECTED LOCATION
                    |--------------------------------------------------------------------------
                    |
                    | The location actually supplying this variant
                    | for the current request.
                    |
                    */

                        'delivery_location' =>
                        $selectedLocation,

                        /*
                    |--------------------------------------------------------------------------
                    | ALL AVAILABLE LOCATIONS
                    |--------------------------------------------------------------------------
                    |
                    | Useful when frontend needs to display:
                    |
                    | "Available from Bangalore Store"
                    |
                    | or:
                    |
                    | "Available from Bangalore Store, Haralur"
                    |
                    */

                        'delivery_locations' =>
                        $deliveryLocations,

                        /*
                    |--------------------------------------------------------------------------
                    | LOCATION IDS
                    |--------------------------------------------------------------------------
                    */

                        'delivery_zone_ids' =>
                        $matchingInventories
                            ->pluck('delivery_zone_id')
                            ->map(fn($id) => (int) $id)
                            ->unique()
                            ->values(),
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' => true,

                'message' =>
                'Product options fetched successfully',

                'data' => [

                    'product_id' =>
                    $product->id,

                    'product_name' =>
                    $product->name,

                    /*
                |--------------------------------------------------------------------------
                | LOCATION INFORMATION
                |--------------------------------------------------------------------------
                */

                    'delivery_available' =>
                    $deliveryAvailable,

                    'available_zone_ids' =>
                    $availableZoneIds,

                    /*
                |--------------------------------------------------------------------------
                | AVAILABLE DELIVERY ZONES
                |--------------------------------------------------------------------------
                */

                    'delivery_zones' =>
                    $deliveryAvailable && !empty($availableZoneIds)
                        ? DeliveryZone::select(
                            'id',
                            'name',
                            'pincode',
                            'address',
                            'delivery_charge',
                            'max_distance_km'
                        )
                        ->whereIn(
                            'id',
                            $availableZoneIds
                        )
                        ->where('is_active', true)
                        ->where('pause_orders', false)
                        ->get()
                        : DeliveryZone::select(
                            'id',
                            'name',
                            'pincode',
                            'address',
                            'delivery_charge',
                            'max_distance_km'
                        )
                        ->where('is_active', true)
                        ->where('pause_orders', false)
                        ->get(),

                    /*
                |--------------------------------------------------------------------------
                | VARIANTS
                |--------------------------------------------------------------------------
                */

                    'weight_variants' =>
                    $weightVariants,

                    /*
                |--------------------------------------------------------------------------
                | CUTTING STYLES
                |--------------------------------------------------------------------------
                */

                    'cutting_styles' =>
                    $cuttingStyles,
                ]
            ]);
        } catch (\Throwable $e) {

            /*
        |--------------------------------------------------------------------------
        | LOG ERROR
        |--------------------------------------------------------------------------
        */

            \Log::error(
                'Web product options error',
                [

                    'product_id' =>
                    $product->id ?? null,

                    'latitude' =>
                    $request->latitude ?? null,

                    'longitude' =>
                    $request->longitude ?? null,

                    'error' =>
                    $e->getMessage(),

                    'file' =>
                    $e->getFile(),

                    'line' =>
                    $e->getLine(),
                ]
            );

            /*
        |--------------------------------------------------------------------------
        | ERROR RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' =>
                false,

                'message' =>
                'Something went wrong.',

                'error' =>
                $e->getMessage(),

            ], 500);
        }
    }


    /*
    |--------------------------------------------------------------------------
    | WEB PRODUCT DATA
    |--------------------------------------------------------------------------
    |
    | Location-independent product response.
    |
    */

    /*
|--------------------------------------------------------------------------
| WEB PRODUCT DATA
|--------------------------------------------------------------------------
|
| Location-independent product response.
|
*/
    /*
|--------------------------------------------------------------------------
| WEB PRODUCT DATA
|--------------------------------------------------------------------------
|
| Location-independent product response.
|
| Same response structure as mobileProductData(),
| but without zone inventory / delivery location logic.
|
*/

    private function webProductData(Product $product)
    {
        /*
    |--------------------------------------------------------------------------
    | LOAD VARIANTS
    |--------------------------------------------------------------------------
    */

        $variants = $product->weightVariants ?? collect();

        /*
    |--------------------------------------------------------------------------
    | LOWEST / HIGHEST VARIANT
    |--------------------------------------------------------------------------
    */

        $lowestVariant = $variants
            ->filter(function ($variant) {
                return $variant->price !== null;
            })
            ->sortBy(function ($variant) {

                return $variant->effective_price
                    ?? $variant->price;
            })
            ->first();

        $highestVariant = $variants
            ->filter(function ($variant) {
                return $variant->price !== null;
            })
            ->sortByDesc(function ($variant) {

                return $variant->effective_price
                    ?? $variant->price;
            })
            ->first();

        /*
    |--------------------------------------------------------------------------
    | LOWEST / HIGHEST PRICE
    |--------------------------------------------------------------------------
    */

        $lowestPrice = null;
        $highestPrice = null;

        if ($lowestVariant) {

            $lowestPrice = (float) (
                $lowestVariant->effective_price
                ?? $lowestVariant->price
            );
        }

        if ($highestVariant) {

            $highestPrice = (float) (
                $highestVariant->effective_price
                ?? $highestVariant->price
            );
        }

        /*
    |--------------------------------------------------------------------------
    | DISCOUNT
    |--------------------------------------------------------------------------
    */

        $discountPercentage = 0;

        if (
            $lowestVariant &&
            $lowestVariant->price !== null
        ) {

            $effectivePrice =
                $lowestVariant->effective_price
                ?? $lowestVariant->price;

            if (
                $effectivePrice <
                $lowestVariant->price
            ) {

                $discountPercentage = round(
                    (
                        (
                            $lowestVariant->price -
                            $effectivePrice
                        )
                        /
                        $lowestVariant->price
                    ) * 100
                );
            }
        }

        /*
    |--------------------------------------------------------------------------
    | TOTAL STOCK
    |--------------------------------------------------------------------------
    |
    | WEB DOES NOT USE ZONE INVENTORY.
    | Use global product variant stock.
    |
    */

        $totalStock = $variants->sum(
            function ($variant) {

                if ($variant->manage_stock) {

                    return (int) $variant->stock;
                }

                return $variant->is_available
                    ? 1
                    : 0;
            }
        );

        /*
    |--------------------------------------------------------------------------
    | PRODUCT AVAILABILITY
    |--------------------------------------------------------------------------
    */

        $hasAvailableVariant = $variants->contains(
            function ($variant) {

                if ($variant->manage_stock) {

                    return
                        $variant->stock_status === 'in_stock'
                        &&
                        (int) $variant->stock > 0;
                }

                return (bool) $variant->is_available;
            }
        );

        /*
    |--------------------------------------------------------------------------
    | VARIANTS
    |--------------------------------------------------------------------------
    */

        $formattedVariants = $variants
            ->map(function ($variant) {

                /*
            |--------------------------------------------------------------------------
            | EFFECTIVE PRICE
            |--------------------------------------------------------------------------
            */

                $effectivePrice =
                    $variant->effective_price
                    ?? $variant->price;

                /*
            |--------------------------------------------------------------------------
            | DISCOUNT
            |--------------------------------------------------------------------------
            */

                $discount = 0;

                if (
                    $variant->price !== null &&
                    $effectivePrice !== null &&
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
            | AVAILABILITY
            |--------------------------------------------------------------------------
            */

                if ($variant->manage_stock) {

                    $isAvailable =
                        $variant->stock_status === 'in_stock'
                        &&
                        (int) $variant->stock > 0;
                } else {

                    $isAvailable =
                        (bool) $variant->is_available;
                }

                /*
            |--------------------------------------------------------------------------
            | RESPONSE
            |--------------------------------------------------------------------------
            */

                return [

                    'id' =>
                    $variant->id,

                    'name' =>
                    $variant->name,

                    'weight' =>
                    $variant->weight,

                    'price' =>
                    $variant->price !== null
                        ? (float) $variant->price
                        : null,

                    'effective_price' =>
                    $effectivePrice !== null
                        ? (float) $effectivePrice
                        : null,

                    'discount_percentage' =>
                    $discount,

                    /*
                |--------------------------------------------------------------------------
                | GLOBAL STOCK
                |--------------------------------------------------------------------------
                */

                    'stock' =>
                    (int) $variant->stock,

                    'is_available' =>
                    $isAvailable,

                    'manage_stock' =>
                    (bool) $variant->manage_stock,

                    'stock_status' =>
                    $isAvailable
                        ? 'in_stock'
                        : 'out_of_stock',
                ];
            })
            ->values();

        /*
    |--------------------------------------------------------------------------
    | IMAGE
    |--------------------------------------------------------------------------
    |
    | Use the same product thumbnail/image accessor.
    |
    */

        $image = null;

        if (!empty($product->thumbnail_url)) {

            $image = $product->thumbnail_url;
        } elseif (!empty($product->image)) {

            $image = $product->image;
        }

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return [

            'id' =>
            $product->id,

            'slug' =>
            $product->slug,

            'name' =>
            $product->name,

            'description' =>
            $product->description,

            /*
        |--------------------------------------------------------------------------
        | CATEGORIES
        |--------------------------------------------------------------------------
        */

            'categories' =>
            $product->categories
                ->map(function ($category) {

                    return [

                        'id' =>
                        $category->id,

                        'name' =>
                        $category->name,

                        'slug' =>
                        $category->slug,
                    ];
                })
                ->values(),

            /*
        |--------------------------------------------------------------------------
        | PRICE
        |--------------------------------------------------------------------------
        */

            'price' =>
            $highestPrice,

            'lowest_price' =>
            $lowestPrice,

            'discount_percentage' =>
            $discountPercentage,

            /*
        |--------------------------------------------------------------------------
        | WEIGHT
        |--------------------------------------------------------------------------
        */

            'weight' =>
            $variants
                ->pluck('weight')
                ->filter()
                ->unique()
                ->implode(', '),

            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            'variants' =>
            $formattedVariants,

            /*
        |--------------------------------------------------------------------------
        | PRODUCT STOCK
        |--------------------------------------------------------------------------
        */

            'stock' =>
            $totalStock,

            'sold_quantity' =>
            (int) ($product->sold_quantity ?? 0),

            /*
        |--------------------------------------------------------------------------
        | PRODUCT AVAILABILITY
        |--------------------------------------------------------------------------
        */

            'is_available' =>
            $hasAvailableVariant,

            'stock_status' =>
            $hasAvailableVariant
                ? 'in_stock'
                : 'out_of_stock',

            /*
        |--------------------------------------------------------------------------
        | IMAGE
        |--------------------------------------------------------------------------
        */

            'image' =>
            $image,

            'thumbnail' =>
            $product->thumbnail_url,
        ];
    }

    public function productDetails(Request $request, $id)
    {
        try {
            /*
        |--------------------------------------------------------------------------
        | 1. CHECK WHETHER COORDINATES ARE AVAILABLE
        |--------------------------------------------------------------------------
        | Coordinates are optional for product details.
        | Without coordinates, show all variants and active delivery locations.
        */

            $hasCoordinates =
                $request->filled('latitude') &&
                $request->filled('longitude') &&
                is_numeric($request->latitude) &&
                is_numeric($request->longitude);

            $deliveryAvailable = false;
            $availableZoneIds = [];

            if ($hasCoordinates) {
                $availability = app(DeliveryAvailabilityService::class)->check(
                    (float) $request->latitude,
                    (float) $request->longitude
                );

                $availableZoneIds = collect($availability['zone_ids'] ?? [])
                    ->filter(fn($zoneId) => is_numeric($zoneId))
                    ->map(fn($zoneId) => (int) $zoneId)
                    ->unique()
                    ->values()
                    ->all();

                $deliveryAvailable =
                    (bool) ($availability['success'] ?? false)
                    && !empty($availableZoneIds);
            }

            /*
        |--------------------------------------------------------------------------
        | 2. LOAD PRODUCT
        |--------------------------------------------------------------------------
        | Load every variant and its inventory.
        | Do not filter variants by zone or stock here.
        */

            $product = Product::with([
                'categories',
                'images',
                'weightVariants.inventories.deliveryZone',
                'reviews.user',
                'cuttingStyles',
            ])
                ->where(function ($query) use ($id) {
                    $query->where('id', $id)
                        ->orWhere('slug', $id);
                })
                ->first();

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product not found.',
                    'data' => null,
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | 3. LOAD RELATED PRODUCTS
        |--------------------------------------------------------------------------
        */

            $currentCategoryIds = $product->categories
                ->pluck('id')
                ->values();

            $youMayLike = Product::with([
                'categories',
                'images',
                'weightVariants',
            ])
                ->where('id', '!=', $product->id)
                ->whereHas('categories', function ($query) use ($currentCategoryIds) {
                    $query->whereIn('categories.id', $currentCategoryIds);
                })
                ->latest()
                ->limit(10)
                ->get();

            /*
        |--------------------------------------------------------------------------
        | 4. FORMAT RELATED PRODUCTS
        |--------------------------------------------------------------------------
        */

            $youMayLikeData = $youMayLike
                ->map(function ($relatedProduct) {
                    $availableVariants = $relatedProduct->weightVariants
                        ->filter(fn($variant) => (bool) $variant->is_available);

                    $lowestVariant = $availableVariants
                        ->filter(fn($variant) => $variant->price !== null)
                        ->sortBy(fn($variant) => $variant->effective_price)
                        ->first();

                    if (!$lowestVariant) {
                        return null;
                    }

                    $price = (float) $lowestVariant->effective_price;
                    $originalPrice = (float) $lowestVariant->price;

                    $discountPercentage = (
                        $originalPrice > 0 && $price < $originalPrice
                    )
                        ? (int) round(
                            (($originalPrice - $price) / $originalPrice) * 100
                        )
                        : 0;

                    return [
                        'id' => $relatedProduct->id,
                        'slug' => $relatedProduct->slug,
                        'name' => $relatedProduct->name,
                        'description' => $relatedProduct->description,

                        'categories' => $relatedProduct->categories
                            ->map(fn($category) => [
                                'id' => $category->id,
                                'name' => $category->name,
                            ])
                            ->values(),

                        'price' => $price,
                        'lowest_price' => $price,
                        'discount_percentage' => $discountPercentage,
                        'weight' => $lowestVariant->weight,

                        'variants' => $availableVariants
                            ->map(function ($variant) {
                                $effectivePrice = (float) $variant->effective_price;
                                $originalPrice = (float) ($variant->price ?? 0);

                                $discount = (
                                    $originalPrice > 0 &&
                                    $effectivePrice < $originalPrice
                                )
                                    ? (int) round(
                                        (($originalPrice - $effectivePrice)
                                            / $originalPrice) * 100
                                    )
                                    : 0;

                                return [
                                    'id' => $variant->id,
                                    'name' => $variant->name,
                                    'weight' => $variant->weight,
                                    'price' => $variant->price !== null
                                        ? (float) $variant->price
                                        : null,
                                    'effective_price' => $effectivePrice,
                                    'discount_percentage' => $discount,
                                    'stock' => (int) ($variant->stock ?? 0),
                                    'is_available' => (bool) $variant->is_available,
                                    'manage_stock' => (bool) $variant->manage_stock,
                                    'stock_status' => $variant->stock_status
                                        ?? (
                                            ($variant->stock ?? 0) > 0
                                            ? 'in_stock'
                                            : 'out_of_stock'
                                        ),
                                ];
                            })
                            ->values(),

                        'stock' => (int) $availableVariants->sum(
                            fn($variant) => (int) ($variant->stock ?? 0)
                        ),

                        'sold_quantity' => (int) ($relatedProduct->sold_quantity ?? 0),
                        'thumbnail' => $relatedProduct->thumbnail_url,
                    ];
                })
                ->filter()
                ->values();

            /*
        |--------------------------------------------------------------------------
        | 5. GET ALL PRODUCT VARIANTS
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | Never remove a variant because it is outside the delivery range.
        | Inventory determines its location-specific stock and availability.
        */

            $variants = $product->weightVariants->values();

            if ($variants->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sorry, this product is currently unavailable.',
                    'data' => null,
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | 6. FORMAT VARIANTS AND DELIVERY LOCATIONS
        |--------------------------------------------------------------------------
        */

            $variantData = $variants->map(function ($variant) use (
                $deliveryAvailable,
                $availableZoneIds
            ) {
                /*
            |--------------------------------------------------------------------------
            | ALL ACTIVE, UNPAUSED INVENTORIES
            |--------------------------------------------------------------------------
            */

                $allInventories = $variant->inventories
                    ->filter(function ($inventory) {
                        $zone = $inventory->deliveryZone;

                        return $zone
                            && (bool) $zone->is_active
                            && !(bool) $zone->pause_orders;
                    })
                    ->values();

                /*
            |--------------------------------------------------------------------------
            | CHOOSE INVENTORIES BASED ON DELIVERY AVAILABILITY
            |--------------------------------------------------------------------------
            |
            | Delivery available:
            |     Only matching delivery zones.
            |
            | Delivery unavailable / no coordinates:
            |     All active delivery zones.
            */

                if ($deliveryAvailable) {
                    $matchingInventories = $allInventories
                        ->filter(function ($inventory) use ($availableZoneIds) {
                            return in_array(
                                (int) $inventory->delivery_zone_id,
                                $availableZoneIds,
                                true
                            );
                        })
                        ->values();
                } else {
                    $matchingInventories = $allInventories;
                }

                /*
            |--------------------------------------------------------------------------
            | ALL LOCATIONS FOR THIS VARIANT
            |--------------------------------------------------------------------------
            */

                $deliveryLocations = $matchingInventories
                    ->map(function ($inventory) {
                        $zone = $inventory->deliveryZone;

                        if (!$zone) {
                            return null;
                        }

                        $stock = (int) ($inventory->stock ?? 0);
                        $stockStatus = $inventory->stock_status
                            ?? ($stock > 0 ? 'in_stock' : 'out_of_stock');

                        return [
                            'id' => (int) $zone->id,
                            'name' => $zone->name,
                            'pincode' => $zone->pincode,
                            'address' => $zone->address,
                            'stock' => $stock,
                            'stock_status' => $stockStatus,
                            'is_available' => $stock > 0
                                && $stockStatus === 'in_stock',
                        ];
                    })
                    ->filter()
                    ->values();

                /*
            |--------------------------------------------------------------------------
            | SELECT AN INVENTORY
            |--------------------------------------------------------------------------
            | Prefer an in-stock location, otherwise use the first location.
            */

                $selectedInventory = $matchingInventories
                    ->first(function ($inventory) {
                        return $inventory->stock_status === 'in_stock'
                            && (int) $inventory->stock > 0;
                    });

                if (!$selectedInventory) {
                    $selectedInventory = $matchingInventories->first();
                }

                /*
            |--------------------------------------------------------------------------
            | STOCK AND AVAILABILITY
            |--------------------------------------------------------------------------
            */

                if ((bool) $variant->manage_stock) {
                    if ($selectedInventory) {
                        $stock = (int) ($selectedInventory->stock ?? 0);

                        $stockStatus = $selectedInventory->stock_status
                            ?? ($stock > 0 ? 'in_stock' : 'out_of_stock');

                        $isAvailable = $stock > 0
                            && $stockStatus === 'in_stock';
                    } else {
                        /*
                     * No inventory exists in the locations being considered.
                     * Keep the variant in the response, but mark it unavailable.
                     */
                        $stock = 0;
                        $stockStatus = 'out_of_stock';
                        $isAvailable = false;
                    }
                } else {
                    /*
                 * Stock is not managed per zone.
                 * Use the variant's global availability.
                 */
                    $stock = $selectedInventory
                        ? (int) ($selectedInventory->stock ?? 0)
                        : (int) ($variant->stock ?? 0);

                    $isAvailable = (bool) $variant->is_available;

                    $stockStatus = $isAvailable
                        ? 'in_stock'
                        : 'out_of_stock';
                }

                /*
            |--------------------------------------------------------------------------
            | SELECTED DELIVERY LOCATION
            |--------------------------------------------------------------------------
            */

                $selectedLocation = null;

                if ($selectedInventory && $selectedInventory->deliveryZone) {
                    $zone = $selectedInventory->deliveryZone;

                    $selectedLocation = [
                        'id' => (int) $zone->id,
                        'name' => $zone->name,
                        'pincode' => $zone->pincode,
                        'address' => $zone->address,
                    ];
                }

                /*
            |--------------------------------------------------------------------------
            | PRICE AND DISCOUNT
            |--------------------------------------------------------------------------
            */

                $effectivePrice = (float) $variant->effective_price;
                $originalPrice = (float) ($variant->price ?? 0);

                $discount = (
                    $originalPrice > 0 &&
                    $effectivePrice < $originalPrice
                )
                    ? (int) round(
                        (($originalPrice - $effectivePrice) / $originalPrice) * 100
                    )
                    : 0;

                /*
            |--------------------------------------------------------------------------
            | RETURN VARIANT
            |--------------------------------------------------------------------------
            */

                return [
                    'id' => (int) $variant->id,
                    'name' => $variant->name,
                    'size' => $variant->size,
                    'weight' => $variant->weight,

                    'price' => $variant->price !== null
                        ? (float) $variant->price
                        : null,

                    'effective_price' => $effectivePrice,
                    'discount_percentage' => $discount,

                    'stock' => $stock,
                    'available_stock' => $stock,
                    'is_available' => $isAvailable,
                    'manage_stock' => (bool) $variant->manage_stock,
                    'stock_status' => $stockStatus,

                    'delivery_location' => $selectedLocation,
                    'delivery_locations' => $deliveryLocations,

                    'delivery_zone_ids' => $matchingInventories
                        ->pluck('delivery_zone_id')
                        ->map(fn($zoneId) => (int) $zoneId)
                        ->unique()
                        ->values(),
                ];
            })->values();

            /*
        |--------------------------------------------------------------------------
        | 7. LOWEST AND HIGHEST VARIANT PRICES
        |--------------------------------------------------------------------------
        */

            $pricedVariants = $variants
                ->filter(fn($variant) => $variant->price !== null);

            $lowestVariant = $pricedVariants
                ->sortBy(fn($variant) => $variant->effective_price)
                ->first();

            $highestVariant = $pricedVariants
                ->sortByDesc(fn($variant) => $variant->effective_price)
                ->first();

            /*
        |--------------------------------------------------------------------------
        | 8. APPROVED REVIEWS
        |--------------------------------------------------------------------------
        */

            $approvedReviews = $product->reviews
                ->filter(fn($review) => (int) $review->status === 1)
                ->values();

            $averageRating = round(
                $approvedReviews->avg('rating') ?? 0,
                1
            );

            $reviewsData = $approvedReviews
                ->map(function ($review) {
                    $customerName = (bool) $review->is_promotional
                        ? ($review->reviewer_name ?: 'Customer')
                        : (
                            $review->user?->name
                            ?: $review->reviewer_name
                            ?: 'Customer'
                        );

                    return [
                        'id' => $review->id,
                        'customer_name' => $customerName,
                        'reviewer_name' => $review->reviewer_name,
                        'is_promotional' => (bool) $review->is_promotional,
                        'rating' => (int) $review->rating,
                        'review' => $review->review,
                        'order_id' => $review->order_id,
                        'created_at' => $review->created_at
                            ? $review->created_at->format('d M Y')
                            : null,
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | 9. WEIGHT AND STOCK TOTALS
        |--------------------------------------------------------------------------
        */

            $weights = $variants
                ->pluck('weight')
                ->filter()
                ->unique()
                ->implode(', ');

            /*
         * Sum the stock values returned for the current location context.
         * When delivery is unavailable, these values are based on the
         * selected inventory from all active, unpaused zones.
         */
            $totalStock = $variantData->sum(
                fn($variant) => (int) $variant['stock']
            );

            /*
        |--------------------------------------------------------------------------
        | 10. DELIVERY ZONES FOR THE RESPONSE
        |--------------------------------------------------------------------------
        | If delivery is available, return matching zones.
        | Otherwise, return all active, unpaused zones.
        */

            $deliveryZonesQuery = DeliveryZone::query()
                ->select([
                    'id',
                    'name',
                    'pincode',
                    'address',
                    'is_active',
                    'pause_orders',
                ])
                ->where('is_active', true)
                ->where('pause_orders', false);

            if ($deliveryAvailable) {
                $deliveryZonesQuery->whereIn('id', $availableZoneIds);
            }

            $deliveryZones = $deliveryZonesQuery->get();

            /*
        |--------------------------------------------------------------------------
        | 11. PRODUCT RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([
                'success' => true,
                'message' => 'Product details fetched successfully.',

                'data' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'description' => $product->description,

                    'price' => $highestVariant
                        ? (float) $highestVariant->effective_price
                        : null,

                    'lowest_price' => $lowestVariant
                        ? (float) $lowestVariant->effective_price
                        : null,

                    'weight' => $weights,
                    'unit' => $product->unit,

                    /*
                |--------------------------------------------------------------------------
                | DELIVERY STATUS
                |--------------------------------------------------------------------------
                */

                    'delivery_available' => $deliveryAvailable,
                    'has_location' => $hasCoordinates,
                    'available_zone_ids' => $availableZoneIds,
                    'delivery_zones' => $deliveryZones,

                    /*
                |--------------------------------------------------------------------------
                | ALL VARIANTS
                |--------------------------------------------------------------------------
                */

                    'variants' => $variantData,

                    /*
                |--------------------------------------------------------------------------
                | CATEGORIES
                |--------------------------------------------------------------------------
                */

                    'categories' => $product->categories
                        ->pluck('name')
                        ->values(),

                    /*
                |--------------------------------------------------------------------------
                | GALLERY IMAGES
                |--------------------------------------------------------------------------
                */

                    'gallery_images' => $product->images
                        ->map(function ($image) {
                            return $image->image
                                ? asset(
                                    'storage/' .
                                        ltrim(
                                            str_replace('storage/', '', $image->image),
                                            '/'
                                        )
                                )
                                : null;
                        })
                        ->filter()
                        ->values(),

                    'thumbnail' => $product->thumbnail_url,
                    'stock' => (int) $totalStock,

                    /*
                |--------------------------------------------------------------------------
                | CUTTING STYLES
                |--------------------------------------------------------------------------
                */

                    'cutting_styles' => $product->cuttingStyles
                        ->map(function ($style) {
                            return [
                                'id' => $style->id,
                                'name' => $style->name,
                                'extra_charge' => (float) (
                                    $style->pivot->extra_charge ?? 0
                                ),
                            ];
                        })
                        ->values(),

                    /*
                |--------------------------------------------------------------------------
                | REVIEWS
                |--------------------------------------------------------------------------
                */

                    'average_rating' => $averageRating,
                    'review_count' => $approvedReviews->count(),
                    'reviews' => $reviewsData,

                    /*
                |--------------------------------------------------------------------------
                | RELATED PRODUCTS
                |--------------------------------------------------------------------------
                */

                    'you_may_like' => $youMayLikeData,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Web product details error', [
                'product_id' => $id,
                'latitude' => $request->latitude,
                'longitude' => $request->longitude,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function productDetailsold(Request $request, $id)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | PRODUCT
        |--------------------------------------------------------------------------
        |
        | WEB PRODUCT DETAILS
        |
        | No latitude / longitude required.
        | No delivery-zone checking.
        | No DeliveryAvailabilityService.
        | No zone inventory.
        |
        */

            $product = Product::with([
                'categories',
                'images',
                'weightVariants',
                'reviews.user',
                'cuttingStyles',
            ])
                ->where(function ($query) use ($id) {
                    $query->where('id', $id)
                        ->orWhere('slug', $id);
                })
                ->first();

            /*
        |--------------------------------------------------------------------------
        | PRODUCT NOT FOUND
        |--------------------------------------------------------------------------
        */

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product not found.',
                    'data' => null
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | YOU MAY ALSO LIKE
        |--------------------------------------------------------------------------
        */

            $currentCategoryIds = $product->categories
                ->pluck('id')
                ->values();

            $youMayLike = Product::with([
                'categories',
                'images',
                'weightVariants',
            ])
                ->where('id', '!=', $product->id)
                ->whereHas('categories', function ($query) use ($currentCategoryIds) {
                    $query->whereIn(
                        'categories.id',
                        $currentCategoryIds
                    );
                })
                ->latest()
                ->limit(10)
                ->get();

            /*
        |--------------------------------------------------------------------------
        | FORMAT YOU MAY ALSO LIKE
        |--------------------------------------------------------------------------
        */

            $youMayLikeData = $youMayLike
                ->map(function ($relatedProduct) {

                    $variants = $relatedProduct->weightVariants;

                    /*
                |--------------------------------------------------------------------------
                | AVAILABLE GLOBAL VARIANTS
                |--------------------------------------------------------------------------
                */

                    $availableVariants = $variants
                        ->filter(function ($variant) {

                            return (bool) $variant->is_available;
                        });

                    /*
                |--------------------------------------------------------------------------
                | LOWEST PRICE
                |--------------------------------------------------------------------------
                */

                    $lowestVariant = $availableVariants
                        ->filter(function ($variant) {

                            return $variant->price !== null;
                        })
                        ->sortBy(function ($variant) {

                            return $variant->effective_price;
                        })
                        ->first();

                    /*
                |--------------------------------------------------------------------------
                | IF NO AVAILABLE VARIANT
                |--------------------------------------------------------------------------
                */

                    if (!$lowestVariant) {
                        return null;
                    }

                    $price =
                        (float) $lowestVariant->effective_price;

                    $originalPrice =
                        (float) $lowestVariant->price;

                    $discountPercentage = 0;

                    if (
                        $originalPrice > 0 &&
                        $price < $originalPrice
                    ) {
                        $discountPercentage = round(
                            (
                                ($originalPrice - $price)
                                / $originalPrice
                            ) * 100
                        );
                    }

                    return [

                        'id' =>
                        $relatedProduct->id,

                        'slug' =>
                        $relatedProduct->slug,

                        'name' =>
                        $relatedProduct->name,

                        'description' =>
                        $relatedProduct->description,

                        'categories' =>
                        $relatedProduct->categories
                            ->map(function ($category) {

                                return [
                                    'id' =>
                                    $category->id,

                                    'name' =>
                                    $category->name,
                                ];
                            })
                            ->values(),

                        'price' =>
                        $price,

                        'lowest_price' =>
                        $price,

                        'discount_percentage' =>
                        $discountPercentage,

                        'weight' =>
                        $lowestVariant->weight,

                        'variants' =>
                        $availableVariants
                            ->map(function ($variant) {

                                $effectivePrice =
                                    (float) $variant->effective_price;

                                $discount = 0;

                                if (
                                    $variant->price !== null &&
                                    $variant->price > 0 &&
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

                                return [

                                    'id' =>
                                    $variant->id,

                                    'name' =>
                                    $variant->name,

                                    'weight' =>
                                    $variant->weight,

                                    'price' =>
                                    $variant->price !== null
                                        ? (float) $variant->price
                                        : null,

                                    'effective_price' =>
                                    $effectivePrice,

                                    'discount_percentage' =>
                                    $discount,

                                    'stock' =>
                                    (int) ($variant->stock ?? 0),

                                    'is_available' =>
                                    (bool) $variant->is_available,

                                    'manage_stock' =>
                                    (bool) $variant->manage_stock,

                                    'stock_status' =>
                                    $variant->stock_status ?? (
                                        ($variant->stock ?? 0) > 0
                                        ? 'in_stock'
                                        : 'out_of_stock'
                                    ),
                                ];
                            })
                            ->values(),

                        'stock' =>
                        (int) $availableVariants->sum(function ($variant) {

                            return (int) ($variant->stock ?? 0);
                        }),

                        'sold_quantity' =>
                        (int) ($relatedProduct->sold_quantity ?? 0),

                        'thumbnail' =>
                        $relatedProduct->thumbnail_url,
                    ];
                })
                ->filter()
                ->values();

            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            $variants = $product->weightVariants
                ->values();

            /*
        |--------------------------------------------------------------------------
        | NO VARIANTS
        |--------------------------------------------------------------------------
        */

            if ($variants->isEmpty()) {

                return response()->json([
                    'success' => false,
                    'message' =>
                    'Sorry, this product is currently unavailable.',
                    'data' => null
                ], 404);
            }

            /*
        |--------------------------------------------------------------------------
        | LOWEST PRICE VARIANT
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

            /*
        |--------------------------------------------------------------------------
        | HIGHEST PRICE VARIANT
        |--------------------------------------------------------------------------
        */

            $highestVariant = $variants
                ->filter(function ($variant) {

                    return $variant->price !== null;
                })
                ->sortByDesc(function ($variant) {

                    return $variant->effective_price;
                })
                ->first();

            /*
        |--------------------------------------------------------------------------
        | APPROVED REVIEWS
        |--------------------------------------------------------------------------
        |
        | Only approved reviews are shown to customers.
        |
        */

            $approvedReviews = $product->reviews
                ->filter(function ($review) {
                    return (int) $review->status === 1;
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | AVERAGE RATING
        |--------------------------------------------------------------------------
        */

            $averageRating = round(
                $approvedReviews->avg('rating') ?? 0,
                1
            );

            /*
        |--------------------------------------------------------------------------
        | VARIANT RESPONSE
        |--------------------------------------------------------------------------
        */

            $variantData = $variants
                ->map(function ($variant) {

                    $effectivePrice =
                        (float) $variant->effective_price;

                    $discount = 0;

                    if (
                        $variant->price !== null &&
                        $variant->price > 0 &&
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

                    $stock =
                        (int) ($variant->stock ?? 0);

                    /*
                |--------------------------------------------------------------------------
                | GLOBAL STOCK STATUS
                |--------------------------------------------------------------------------
                */

                    $stockStatus =
                        $variant->stock_status ??
                        (
                            $stock > 0
                            ? 'in_stock'
                            : 'out_of_stock'
                        );

                    return [

                        'id' =>
                        $variant->id,

                        'name' =>
                        $variant->name,

                        'weight' =>
                        $variant->weight,

                        'size' =>
                        $variant->size,

                        'price' =>
                        $variant->price !== null
                            ? (float) $variant->price
                            : null,

                        'effective_price' =>
                        $effectivePrice,

                        'discount_percentage' =>
                        $discount,

                        /*
                    |--------------------------------------------------------------------------
                    | GLOBAL STOCK
                    |--------------------------------------------------------------------------
                    */

                        'stock' =>
                        $stock,

                        'available_stock' =>
                        $stock,

                        /*
                    |--------------------------------------------------------------------------
                    | GLOBAL AVAILABILITY
                    |--------------------------------------------------------------------------
                    */

                        'is_available' =>
                        (bool) $variant->is_available,

                        'manage_stock' =>
                        (bool) $variant->manage_stock,

                        'stock_status' =>
                        $stockStatus,
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | ALL WEIGHTS
        |--------------------------------------------------------------------------
        */

            $weights = $variants
                ->pluck('weight')
                ->filter()
                ->unique()
                ->implode(', ');

            /*
        |--------------------------------------------------------------------------
        | TOTAL STOCK
        |--------------------------------------------------------------------------
        */

            $totalStock = $variants->sum(function ($variant) {

                return (int) ($variant->stock ?? 0);
            });

            /*
        |--------------------------------------------------------------------------
        | REVIEWS RESPONSE
        |--------------------------------------------------------------------------
        |
        | Customer Review:
        |     user.name
        |
        | Promotional Review:
        |     reviewer_name
        |
        | Both are returned as:
        |     customer_name
        |
        */

            $reviewsData = $approvedReviews
                ->map(function ($review) {

                    /*
                |--------------------------------------------------------------------------
                | REVIEWER NAME
                |--------------------------------------------------------------------------
                |
                | Promotional review:
                | reviewer_name
                |
                | Normal customer review:
                | user.name
                |
                | Fallback:
                | reviewer_name
                |
                */

                    $customerName = '';

                    if ((bool) $review->is_promotional) {

                        $customerName =
                            $review->reviewer_name
                            ?: 'Customer';
                    } else {

                        $customerName =
                            $review->user?->name
                            ?: $review->reviewer_name
                            ?: 'Customer';
                    }

                    return [

                        'id' =>
                        $review->id,

                        /*
                    |--------------------------------------------------------------------------
                    | CUSTOMER NAME
                    |--------------------------------------------------------------------------
                    */

                        'customer_name' =>
                        $customerName,

                        /*
                    |--------------------------------------------------------------------------
                    | REVIEWER NAME
                    |--------------------------------------------------------------------------
                    |
                    | Included also so frontend can identify
                    | promotional reviews if needed.
                    |
                    */

                        'reviewer_name' =>
                        $review->reviewer_name,

                        /*
                    |--------------------------------------------------------------------------
                    | REVIEW TYPE
                    |--------------------------------------------------------------------------
                    */

                        'is_promotional' =>
                        (bool) $review->is_promotional,

                        /*
                    |--------------------------------------------------------------------------
                    | RATING
                    |--------------------------------------------------------------------------
                    */

                        'rating' =>
                        (int) $review->rating,

                        /*
                    |--------------------------------------------------------------------------
                    | REVIEW
                    |--------------------------------------------------------------------------
                    */

                        'review' =>
                        $review->review,

                        /*
                    |--------------------------------------------------------------------------
                    | ORDER
                    |--------------------------------------------------------------------------
                    |
                    | Promotional reviews have no order.
                    |
                    */

                        'order_id' =>
                        $review->order_id,

                        /*
                    |--------------------------------------------------------------------------
                    | CREATED DATE
                    |--------------------------------------------------------------------------
                    */

                        'created_at' =>
                        $review->created_at
                            ? $review->created_at
                            ->format('d M Y')
                            : null,
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'success' => true,

                'message' =>
                'Product details fetched successfully.',

                'data' => [

                    'id' =>
                    $product->id,

                    'name' =>
                    $product->name,

                    'slug' =>
                    $product->slug,

                    'description' =>
                    $product->description,

                    /*
                |--------------------------------------------------------------------------
                | HIGHEST PRICE
                |--------------------------------------------------------------------------
                */

                    'price' =>
                    $highestVariant
                        ? (float) $highestVariant->effective_price
                        : null,

                    /*
                |--------------------------------------------------------------------------
                | LOWEST PRICE
                |--------------------------------------------------------------------------
                */

                    'lowest_price' =>
                    $lowestVariant
                        ? (float) $lowestVariant->effective_price
                        : null,

                    /*
                |--------------------------------------------------------------------------
                | ALL WEIGHTS
                |--------------------------------------------------------------------------
                */

                    'weight' =>
                    $weights,

                    /*
                |--------------------------------------------------------------------------
                | UNIT
                |--------------------------------------------------------------------------
                */

                    'unit' =>
                    $product->unit,

                    /*
                |--------------------------------------------------------------------------
                | VARIANTS
                |--------------------------------------------------------------------------
                */

                    'variants' =>
                    $variantData,

                    /*
                |--------------------------------------------------------------------------
                | CATEGORIES
                |--------------------------------------------------------------------------
                */

                    'categories' =>
                    $product->categories
                        ->pluck('name')
                        ->values(),

                    /*
                |--------------------------------------------------------------------------
                | IMAGES
                |--------------------------------------------------------------------------
                */

                    'gallery_images' =>
                    $product->images
                        ->map(function ($image) {

                            return $image->image
                                ? asset(
                                    'storage/' .
                                        ltrim(
                                            str_replace(
                                                'storage/',
                                                '',
                                                $image->image
                                            ),
                                            '/'
                                        )
                                )
                                : null;
                        })
                        ->filter()
                        ->values(),

                    /*
                |--------------------------------------------------------------------------
                | THUMBNAIL
                |--------------------------------------------------------------------------
                */

                    'thumbnail' =>
                    $product->thumbnail_url,

                    /*
                |--------------------------------------------------------------------------
                | TOTAL STOCK
                |--------------------------------------------------------------------------
                */

                    'stock' =>
                    $totalStock,

                    /*
                |--------------------------------------------------------------------------
                | CUTTING STYLES
                |--------------------------------------------------------------------------
                */

                    'cutting_styles' =>
                    $product->cuttingStyles
                        ->map(function ($style) {

                            return [
                                'id' =>
                                $style->id,

                                'name' =>
                                $style->name,

                                'extra_charge' =>
                                (float) (
                                    $style->pivot->extra_charge ?? 0
                                ),
                            ];
                        })
                        ->values(),

                    /*
                |--------------------------------------------------------------------------
                | REVIEWS
                |--------------------------------------------------------------------------
                */

                    'average_rating' =>
                    $averageRating,

                    'review_count' =>
                    $approvedReviews->count(),

                    'reviews' =>
                    $reviewsData,

                    /*
                |--------------------------------------------------------------------------
                | YOU MAY ALSO LIKE
                |--------------------------------------------------------------------------
                */

                    'you_may_like' =>
                    $youMayLikeData,
                ]
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
}
