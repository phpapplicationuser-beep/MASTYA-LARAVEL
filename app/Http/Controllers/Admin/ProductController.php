<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\ZoneInventory;
use Illuminate\Support\Facades\Storage;
use App\Models\CuttingStyle;
use App\Models\HomeSection;
use App\Models\Category;
use App\Models\DeliveryZone;
use App\Services\DeliveryAvailabilityService;
use App\Exports\ProductsExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\InventoryLog;

class ProductController extends Controller
{



    private function logInventoryChange(
        int $zoneId,
        int $productId,
        ?int $variantId,
        int $oldStock,
        int $newStock,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $note = null
    ): void {
        if ($oldStock === $newStock) {
            return;
        }

        InventoryLog::create([
            'delivery_zone_id' => $zoneId,
            'product_id' => $productId,
            'product_variant_id' => $variantId,

            'action' => $newStock > $oldStock
                ? 'stock_added'
                : 'stock_reduced',

            'quantity' => abs($newStock - $oldStock),
            'previous_stock' => $oldStock,
            'new_stock' => $newStock,

            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'performed_by' => auth('admin-api')->id(),
            'note' => $note,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DROPDOWNS
    |--------------------------------------------------------------------------
    */
    public function exportExcel(Request $request)
    {
        return Excel::download(
            new ProductsExport(
                $request->all()
            ),
            'products-' . now()->format('Y-m-d') . '.xlsx'
        );
    }
    public function dropdowns()
    {
        return response()->json([
            'status' => true,
            'data' => [

                'categories' => Category::where('is_active', 1)
                    ->orderBy('sort_order')
                    ->get([
                        'id',
                        'name'
                    ]),

                'delivery_zones' => DeliveryZone::where('is_active', 1)
                    ->get([
                        'id',
                        'name',
                        'delivery_charge'
                    ]),

                'cutting_styles' => CuttingStyle::get([
                    'id',
                    'name'
                ]),

                'units' => [
                    'kg',
                    'g',
                    'piece',
                    'pack'
                ]
            ]
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ADMIN PRODUCT LIST
    |--------------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    */

        $request->validate([
            'name'             => 'nullable|string|max:255',
            'category_id'      => 'nullable|integer',
            'delivery_zone_id' => 'nullable|integer',

            'manage_stock'     => 'nullable|in:0,1',

            'availability'     => 'nullable|in:in_stock,out_of_stock',
            'stock_status'     => 'nullable|in:in_stock,out_of_stock',

            'price_from'       => 'nullable|numeric|min:0',
            'price_to'         => 'nullable|numeric|min:0',

            'sale_from'        => 'nullable|numeric|min:0',
            'sale_to'          => 'nullable|numeric|min:0',

            'sort_by' => 'nullable|in:price_low_high,price_high_low,newest,popular,A to Z,Z to A',
        ]);


        /*
    |--------------------------------------------------------------------------
    | VALUES
    |--------------------------------------------------------------------------
    */

        $availability = $request->availability
            ?? $request->stock_status;

        $deliveryZoneId = $request->delivery_zone_id;


        /*
    |--------------------------------------------------------------------------
    | VARIANT FILTER
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | Every condition inside this closure applies to product_variants.
    |
    */

        $variantFilter = function ($variant) use (
            $request,
            $availability,
            $deliveryZoneId
        ) {

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONE
        |--------------------------------------------------------------------------
        */

            if ($deliveryZoneId) {

                $variant->whereHas(
                    'inventories',
                    function ($inventory) use ($deliveryZoneId) {

                        $inventory->where(
                            'delivery_zone_id',
                            $deliveryZoneId
                        );
                    }
                );
            }


            /*
|--------------------------------------------------------------------------
| PRICE FROM
|--------------------------------------------------------------------------
|
| Filter product_variants.price
|
*/

            if ($request->filled('price_from')) {

                $variant->where(
                    'product_variants.price',
                    '>=',
                    $request->price_from
                );
            }


            /*
|--------------------------------------------------------------------------
| PRICE TO
|--------------------------------------------------------------------------
|
| Filter product_variants.price
|
*/

            if ($request->filled('price_to')) {

                $variant->where(
                    'product_variants.price',
                    '<=',
                    $request->price_to
                );
            }




            /*
        |--------------------------------------------------------------------------
        | MANAGE STOCK
        |--------------------------------------------------------------------------
        */

            if ($request->filled('manage_stock')) {

                $variant->where(
                    'manage_stock',
                    (int) $request->manage_stock === 1
                );
            }


            /*
        |--------------------------------------------------------------------------
        | IN STOCK
        |--------------------------------------------------------------------------
        */

            if ($availability === 'in_stock') {

                if ($deliveryZoneId) {

                    /*
                | Selected zone:
                | Variant must have stock > 0 in selected zone.
                */

                    $variant->whereHas(
                        'inventories',
                        function ($inventory) use ($deliveryZoneId) {

                            $inventory
                                ->where(
                                    'delivery_zone_id',
                                    $deliveryZoneId
                                )
                                ->where(
                                    'stock',
                                    '>',
                                    0
                                );
                        }
                    );
                } else {

                    /*
                | No zone:
                | Variant must have stock > 0 in any zone.
                */

                    $variant->whereHas(
                        'inventories',
                        function ($inventory) {

                            $inventory->where(
                                'stock',
                                '>',
                                0
                            );
                        }
                    );
                }
            }


            /*
        |--------------------------------------------------------------------------
        | OUT OF STOCK
        |--------------------------------------------------------------------------
        */

            if ($availability === 'out_of_stock') {

                if ($deliveryZoneId) {

                    /*
                | Selected zone:
                | No positive stock in selected zone.
                */

                    $variant->whereDoesntHave(
                        'inventories',
                        function ($inventory) use ($deliveryZoneId) {

                            $inventory
                                ->where(
                                    'delivery_zone_id',
                                    $deliveryZoneId
                                )
                                ->where(
                                    'stock',
                                    '>',
                                    0
                                );
                        }
                    );
                } else {

                    /*
                | No zone:
                | No positive stock anywhere.
                */

                    $variant->whereDoesntHave(
                        'inventories',
                        function ($inventory) {

                            $inventory->where(
                                'stock',
                                '>',
                                0
                            );
                        }
                    );
                }
            }
        };


        /*
    |--------------------------------------------------------------------------
    | PRODUCT QUERY
    |--------------------------------------------------------------------------
    */

        $query = Product::query()
            ->with([

                /*
            |------------------------------------------------------------------
            | PRODUCT RELATIONS
            |------------------------------------------------------------------
            */

                'categories',

                'images',

                'deliveryZones',

                'inventories.zone',


                /*
            |------------------------------------------------------------------
            | VARIANTS
            |------------------------------------------------------------------
            |
            | Only matching variants are loaded.
            |
            */

                'weightVariants' => $variantFilter,


                /*
            |------------------------------------------------------------------
            | VARIANT INVENTORIES
            |------------------------------------------------------------------
            */

                'weightVariants.inventories' => function ($inventory) use ($deliveryZoneId) {

                    if ($deliveryZoneId) {

                        $inventory->where(
                            'delivery_zone_id',
                            $deliveryZoneId
                        );
                    }

                    $inventory->with('zone');
                },
            ]);


        /*
    |--------------------------------------------------------------------------
    | NAME SEARCH
    |--------------------------------------------------------------------------
    */

        if ($request->filled('name')) {

            $search = $request->name;

            $query->where(function ($q) use ($search) {

                /*
            | Product name
            */

                $q->where(
                    'products.name',
                    'like',
                    '%' . $search . '%'
                )


                    /*
            | Category name
            */

                    ->orWhereHas(
                        'categories',
                        function ($category) use ($search) {

                            $category->where(
                                'categories.name',
                                'like',
                                '%' . $search . '%'
                            );
                        }
                    )


                    /*
            | Delivery zone name
            */

                    ->orWhereHas(
                        'deliveryZones',
                        function ($zone) use ($search) {

                            $zone->where(
                                'delivery_zones.name',
                                'like',
                                '%' . $search . '%'
                            );
                        }
                    );
            });
        }


        /*
    |--------------------------------------------------------------------------
    | CATEGORY FILTER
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
    | DELIVERY ZONE FILTER
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    |
    | Keep products when:
    |
    | 1. Product has a variant with inventory in selected zone
    |
    | OR
    |
    | 2. Product has NO variants at all.
    |
    */

        if ($deliveryZoneId) {

            $query->where(function ($q) use ($deliveryZoneId) {

                /*
            | Product has a matching variant
            */

                $q->whereHas(
                    'weightVariants',
                    function ($variant) use ($deliveryZoneId) {

                        $variant->whereHas(
                            'inventories',
                            function ($inventory) use ($deliveryZoneId) {

                                $inventory->where(
                                    'delivery_zone_id',
                                    $deliveryZoneId
                                );
                            }
                        );
                    }
                )

                    /*
            | OR product has NO variants
            */

                    ->orWhereDoesntHave(
                        'weightVariants'
                    );
            });
        }


        /*
    |--------------------------------------------------------------------------
    | VARIANT-BASED FILTERS
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    |
    | Products are returned when:
    |
    | 1. They have at least one variant matching the filters
    |
    | OR
    |
    | 2. They have NO variants.
    |
    */

        $hasVariantFilters =
            $request->filled('price_from') ||
            $request->filled('price_to') ||
            $request->filled('sale_from') ||
            $request->filled('sale_to') ||
            $request->filled('manage_stock') ||
            !empty($availability);


        if ($hasVariantFilters) {

            $query->where(function ($q) use ($variantFilter) {

                /*
            | Product has at least one matching variant
            */

                $q->whereHas(
                    'weightVariants',
                    $variantFilter
                )

                    /*
            | OR product has NO variants
            */

                    ->orWhereDoesntHave(
                        'weightVariants'
                    );
            });
        }


        /*
    |--------------------------------------------------------------------------
    | SORTING
    |--------------------------------------------------------------------------
    */

        if ($request->sort_by === 'price_low_high') {

            $query->orderBy(
                ProductVariant::selectRaw(
                    'MIN(product_variants.price)'
                )
                    ->whereColumn(
                        'product_variants.product_id',
                        'products.id'
                    ),
                'asc'
            );
        } elseif ($request->sort_by === 'price_high_low') {

            $query->orderBy(
                ProductVariant::selectRaw(
                    'MIN(product_variants.price)'
                )
                    ->whereColumn(
                        'product_variants.product_id',
                        'products.id'
                    ),
                'desc'
            );
        } elseif ($request->sort_by === 'popular') {

            $query
                ->withCount('orderItems')
                ->orderByDesc(
                    'order_items_count'
                );
        } elseif ($request->sort_by === 'A to Z') {

            $query->orderBy(
                'products.name',
                'asc'
            );
        } elseif ($request->sort_by === 'Z to A') {

            $query->orderBy(
                'products.name',
                'desc'
            );
        } else {
            $query->orderBy(
                'products.name',
                'asc'
            );
        }


        /*
    |--------------------------------------------------------------------------
    | PAGINATION
    |--------------------------------------------------------------------------
    */

        $products = $query->paginate(20);


        /*
    |--------------------------------------------------------------------------
    | TRANSFORM
    |--------------------------------------------------------------------------
    */

        $products->getCollection()->transform(
            function ($product) {

                /*
            |--------------------------------------------------------------------------
            | THUMBNAIL
            |--------------------------------------------------------------------------
            */

                $product->thumbnail =
                    $product->thumbnail_url;


                /*
            |--------------------------------------------------------------------------
            | CATEGORY NAMES
            |--------------------------------------------------------------------------
            */

                $product->category_names =
                    $product->categories
                    ->pluck('name')
                    ->values()
                    ->toArray();


                /*
            |--------------------------------------------------------------------------
            | IMAGES
            |--------------------------------------------------------------------------
            */

                $product->images->transform(
                    function ($image) {

                        if (!$image->image) {

                            $image->image =
                                asset('mastya.png');

                            return $image;
                        }


                        if (
                            filter_var(
                                $image->image,
                                FILTER_VALIDATE_URL
                            )
                        ) {

                            return $image;
                        }


                        $path = ltrim(
                            str_replace(
                                'storage/',
                                '',
                                $image->image
                            ),
                            '/'
                        );


                        $image->image =
                            asset(
                                'storage/' . $path
                            );


                        return $image;
                    }
                );


                /*
            |--------------------------------------------------------------------------
            | CATEGORY IMAGES
            |--------------------------------------------------------------------------
            */

                $product->categories->transform(
                    function ($category) {

                        if (!$category->image) {

                            $category->image =
                                asset('mastya.png');

                            return $category;
                        }


                        if (
                            filter_var(
                                $category->image,
                                FILTER_VALIDATE_URL
                            )
                        ) {

                            return $category;
                        }


                        $path = ltrim(
                            str_replace(
                                'storage/',
                                '',
                                $category->image
                            ),
                            '/'
                        );


                        $category->image =
                            asset(
                                'storage/' . $path
                            );


                        return $category;
                    }
                );


                /*
            |--------------------------------------------------------------------------
            | VARIANTS
            |--------------------------------------------------------------------------
            |
            | For variant-less products this will simply be an empty collection.
            |
            */

                $variants =
                    $product->weightVariants;


                /*
            |--------------------------------------------------------------------------
            | CALCULATE VARIANT STOCK
            |--------------------------------------------------------------------------
            */

                $variants->transform(
                    function ($variant) {

                        /*
                    | Convert boolean
                    */

                        $variant->manage_stock =
                            (bool) $variant->manage_stock;


                        /*
                    | Stock from zone inventory
                    */

                        if ($variant->manage_stock) {

                            $variant->stock =
                                (int) $variant
                                    ->inventories
                                    ->sum('stock');

                            $variant->available_stock =
                                $variant->stock;
                        } else {

                            /*
                        | No stock management
                        */

                            $variant->stock = 0;

                            $variant->available_stock = null;
                        }


                        /*
                    |--------------------------------------------------------------------------
                    | STOCK STATUS
                    |--------------------------------------------------------------------------
                    */

                        $variant->stock_status =
                            !$variant->manage_stock
                            ? 'in_stock'
                            : (
                                $variant->stock > 0
                                ? 'in_stock'
                                : 'out_of_stock'
                            );


                        return $variant;
                    }
                );


                /*
            |--------------------------------------------------------------------------
            | VARIANT COUNT
            |--------------------------------------------------------------------------
            */

                $product->variant_count =
                    $variants->count();


                /*
            |--------------------------------------------------------------------------
            | TOTAL STOCK
            |--------------------------------------------------------------------------
            */

                $product->total_stock =
                    (int) $variants->sum(
                        function ($variant) {

                            return $variant->manage_stock
                                ? $variant->stock
                                : 0;
                        }
                    );


                /*
            |--------------------------------------------------------------------------
            | PRODUCT MANAGE STOCK
            |--------------------------------------------------------------------------
            */

                $product->manage_stock =
                    $variants->contains(
                        function ($variant) {

                            return $variant->manage_stock;
                        }
                    );


                /*
            |--------------------------------------------------------------------------
            | PRODUCT STOCK STATUS
            |--------------------------------------------------------------------------
            |
            | A product with NO variants is considered in_stock
            | because there is no variant-level inventory to block it.
            |
            */

                if ($variants->isEmpty()) {

                    $product->stock_status =
                        'in_stock';
                } else {

                    $product->stock_status =
                        !$product->manage_stock
                        ? 'in_stock'
                        : (
                            $variants->contains(
                                function ($variant) {

                                    return $variant->stock > 0;
                                }
                            )
                            ? 'in_stock'
                            : 'out_of_stock'
                        );
                }


                /*
            |--------------------------------------------------------------------------
            | LOWEST VARIANT
            |--------------------------------------------------------------------------
            */

                $lowestVariant =
                    $variants
                    ->sortBy('price')
                    ->first();


                /*
            |--------------------------------------------------------------------------
            | PRODUCT WITHOUT VARIANT
            |--------------------------------------------------------------------------
            */

                if ($lowestVariant) {

                    /*
                | Variant price takes priority
                */

                    $product->price =
                        (float) $lowestVariant->price;

                    $product->price =
                        $lowestVariant->price !== null
                        ? (float) $lowestVariant->price
                        : null;

                    $product->weight =
                        $lowestVariant->weight;
                } else {

                    /*
                | Product table values are used
                */

                    $product->price =
                        $product->getRawOriginal(
                            'price'
                        );

                    $product->price =
                        $product->getRawOriginal(
                            'price'
                        );

                    $product->weight =
                        $product->getRawOriginal(
                            'weight'
                        );
                }


                /*
            |--------------------------------------------------------------------------
            | FRONTEND FIELDS
            |--------------------------------------------------------------------------
            */

                $product->weight_variants =
                    $variants;

                $product->delivery_zones =
                    $product->deliveryZones;


                return $product;
            }
        );


        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([
            'status' => true,
            'data'   => $products,
        ]);
    }
    public function index2(Request $request)
    {
        /*
        |--------------------------------------------------------------------------
        | VALIDATION
        |--------------------------------------------------------------------------
        */

        $request->validate([
            'name'             => 'nullable|string|max:255',
            'category_id'      => 'nullable|integer',
            'delivery_zone_id' => 'nullable|integer',

            'manage_stock'     => 'nullable|in:0,1',

            'availability'     => 'nullable|in:in_stock,out_of_stock',
            'stock_status'     => 'nullable|in:in_stock,out_of_stock',

            'price_from'       => 'nullable|numeric|min:0',
            'price_to'         => 'nullable|numeric|min:0',

            'sale_from'        => 'nullable|numeric|min:0',
            'sale_to'          => 'nullable|numeric|min:0',

            'sort_by'          => 'nullable|in:price_low_high,price_high_low,newest,popular',
        ]);


        /*
        |--------------------------------------------------------------------------
        | VALUES
        |--------------------------------------------------------------------------
        */

        $availability = $request->availability
            ?? $request->stock_status;

        $deliveryZoneId = $request->delivery_zone_id;


        /*
        |--------------------------------------------------------------------------
        | VARIANT FILTER
        |--------------------------------------------------------------------------
        |
        | This is the IMPORTANT part.
        |
        | Every condition here applies to product_variants.
        |
        */

        $variantFilter = function ($variant) use (
            $request,
            $availability,
            $deliveryZoneId
        ) {

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONE
        |--------------------------------------------------------------------------
        |
        | If zone is selected, variant MUST have zone_inventory
        | for that zone.
        |
        */

            if ($deliveryZoneId) {

                $variant->whereHas(
                    'inventories',
                    function ($inventory) use ($deliveryZoneId) {

                        $inventory->where(
                            'delivery_zone_id',
                            $deliveryZoneId
                        );
                    }
                );
            }


            /*
        |--------------------------------------------------------------------------
        | PRICE FROM
        |--------------------------------------------------------------------------
        */

            if ($request->filled('price_from')) {

                $variant->where(
                    'price',
                    '>=',
                    $request->price_from
                );
            }


            /*
        |--------------------------------------------------------------------------
        | PRICE TO
        |--------------------------------------------------------------------------
        */

            if ($request->filled('price_to')) {

                $variant->where(
                    'price',
                    '<=',
                    $request->price_to
                );
            }



            /*
        |--------------------------------------------------------------------------
        | MANAGE STOCK
        |--------------------------------------------------------------------------
        */

            if ($request->filled('manage_stock')) {

                $variant->where(
                    'manage_stock',
                    (int) $request->manage_stock === 1
                );
            }


            /*
        |--------------------------------------------------------------------------
        | STOCK STATUS
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | We DO NOT trust product stock.
        |
        | We check zone_inventory.stock.
        |
        */

            if ($availability === 'in_stock') {

                /*
            | Variant must have positive stock.
            */

                if ($deliveryZoneId) {

                    $variant->whereHas(
                        'inventories',
                        function ($inventory) use ($deliveryZoneId) {

                            $inventory
                                ->where(
                                    'delivery_zone_id',
                                    $deliveryZoneId
                                )
                                ->where(
                                    'stock',
                                    '>',
                                    0
                                );
                        }
                    );
                } else {

                    /*
                | No zone selected:
                | any zone with stock > 0
                */

                    $variant->whereHas(
                        'inventories',
                        function ($inventory) {

                            $inventory->where(
                                'stock',
                                '>',
                                0
                            );
                        }
                    );
                }
            }


            /*
        |--------------------------------------------------------------------------
        | OUT OF STOCK
        |--------------------------------------------------------------------------
        */

            if ($availability === 'out_of_stock') {

                /*
            | Selected zone:
            | variant has NO positive stock in that zone.
            */

                if ($deliveryZoneId) {

                    $variant->whereDoesntHave(
                        'inventories',
                        function ($inventory) use ($deliveryZoneId) {

                            $inventory
                                ->where(
                                    'delivery_zone_id',
                                    $deliveryZoneId
                                )
                                ->where(
                                    'stock',
                                    '>',
                                    0
                                );
                        }
                    );
                } else {

                    /*
                | No zone:
                | variant has no positive stock anywhere.
                */

                    $variant->whereDoesntHave(
                        'inventories',
                        function ($inventory) {

                            $inventory->where(
                                'stock',
                                '>',
                                0
                            );
                        }
                    );
                }
            }
        };


        /*
        |--------------------------------------------------------------------------
        | PRODUCT QUERY
        |--------------------------------------------------------------------------
        */

        $query = Product::query()
            ->with([
                'categories',
                'images',
                'deliveryZones',

                // Product-level inventories if you need them elsewhere
                'inventories.zone',

                // Only variants matching the filters
                'weightVariants' => $variantFilter,

                // IMPORTANT:
                // Only load zone_inventory rows for selected zone
                'weightVariants.inventories' => function ($inventory) use ($deliveryZoneId) {

                    if ($deliveryZoneId) {
                        $inventory->where(
                            'delivery_zone_id',
                            $deliveryZoneId
                        );
                    }

                    $inventory->with('zone');
                },
            ]);
        $results = $query->get();

        print_r([
            'count' => $results->count(),
            'data' => $results,
        ]);
        die();
        /*
        |--------------------------------------------------------------------------
        | NAME
        |--------------------------------------------------------------------------
        */
        if ($request->filled('name')) {

            $search = $request->name;

            $query->where(function ($q) use ($search) {

                // Product name
                $q->where('products.name', 'like', '%' . $search . '%')

                    // Category name
                    ->orWhereHas('categories', function ($category) use ($search) {
                        $category->where(
                            'categories.name',
                            'like',
                            '%' . $search . '%'
                        );
                    })

                    // Delivery zone / store name
                    ->orWhereHas('deliveryZones', function ($zone) use ($search) {
                        $zone->where(
                            'delivery_zones.name',
                            'like',
                            '%' . $search . '%'
                        );
                    });
            });
        }


        /*
        |--------------------------------------------------------------------------
        | CATEGORY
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
        | DELIVERY ZONE
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Do NOT only check product.deliveryZones.
        |
        | Check product_variants -> zone_inventory.
        |
        */

        // if ($deliveryZoneId) {

        //     $query->whereHas(
        //         'weightVariants',
        //         function ($variant) use ($deliveryZoneId) {

        //             $variant->whereHas(
        //                 'inventories',
        //                 function ($inventory) use ($deliveryZoneId) {

        //                     $inventory->where(
        //                         'delivery_zone_id',
        //                         $deliveryZoneId
        //                     );
        //                 }
        //             );
        //         }
        //     );
        // }
        if ($deliveryZoneId) {

            $query->where(function ($q) use ($deliveryZoneId) {

                // Products having a variant available in this zone
                $q->whereHas('weightVariants', function ($variant) use ($deliveryZoneId) {

                    $variant->whereHas('inventories', function ($inventory) use ($deliveryZoneId) {

                        $inventory->where(
                            'delivery_zone_id',
                            $deliveryZoneId
                        );
                    });
                })

                    // OR products that have NO variants
                    ->orWhereDoesntHave('weightVariants');
            });
        }

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | PRODUCT MUST HAVE AT LEAST ONE MATCHING VARIANT
        |--------------------------------------------------------------------------
        */
        if (
            $request->filled('price_from') ||
            $request->filled('price_to') ||
            $request->filled('sale_from') ||
            $request->filled('sale_to') ||
            $request->filled('manage_stock') ||
            $availability
        ) {

            $query->where(function ($q) use ($variantFilter) {

                // Products having at least one matching variant
                $q->whereHas(
                    'weightVariants',
                    $variantFilter
                )

                    // OR products with no variants
                    ->orWhereDoesntHave(
                        'weightVariants'
                    );
            });
        }


        /*
        |--------------------------------------------------------------------------
        | SORTING
        |--------------------------------------------------------------------------
        */

        if ($request->sort_by === 'price_low_high') {

            $query->orderBy(
                ProductVariant::selectRaw(
                    'MIN(product_variants.price)'
                )
                    ->whereColumn(
                        'product_variants.product_id',
                        'products.id'
                    ),
                'asc'
            );
        } elseif ($request->sort_by === 'price_high_low') {

            $query->orderBy(
                ProductVariant::selectRaw(
                    'MIN(product_variants.price)'
                )
                    ->whereColumn(
                        'product_variants.product_id',
                        'products.id'
                    ),
                'desc'
            );
        } elseif ($request->sort_by === 'popular') {

            $query
                ->withCount('orderItems')
                ->orderByDesc('order_items_count');
        } else {

            $query->latest('products.created_at');
        }


        /*
        |--------------------------------------------------------------------------
        | PAGINATION
        |--------------------------------------------------------------------------
        */

        $products = $query->paginate(20);


        /*
        |--------------------------------------------------------------------------
        | TRANSFORM
        |--------------------------------------------------------------------------
        */

        $products->getCollection()->transform(
            function ($product) use ($availability) {

                /*
            |--------------------------------------------------------------------------
            | IMAGE
            |--------------------------------------------------------------------------
            */

                $product->thumbnail =
                    $product->thumbnail_url;
                // Add category names
                $product->category_names = $product->categories
                    ->pluck('name')
                    ->values()
                    ->toArray();


                /*
            |--------------------------------------------------------------------------
            | IMAGES
            |--------------------------------------------------------------------------
            */

                $product->images->transform(
                    function ($image) {

                        if (!$image->image) {

                            $image->image =
                                asset('mastya.png');

                            return $image;
                        }

                        if (
                            filter_var(
                                $image->image,
                                FILTER_VALIDATE_URL
                            )
                        ) {

                            return $image;
                        }

                        $path = ltrim(
                            str_replace(
                                'storage/',
                                '',
                                $image->image
                            ),
                            '/'
                        );

                        $image->image =
                            asset(
                                'storage/' . $path
                            );

                        return $image;
                    }
                );


                /*
            |--------------------------------------------------------------------------
            | CATEGORY IMAGE
            |--------------------------------------------------------------------------
            */

                $product->categories->transform(
                    function ($category) {

                        if (!$category->image) {

                            $category->image =
                                asset('mastya.png');

                            return $category;
                        }

                        if (
                            filter_var(
                                $category->image,
                                FILTER_VALIDATE_URL
                            )
                        ) {

                            return $category;
                        }

                        $path = ltrim(
                            str_replace(
                                'storage/',
                                '',
                                $category->image
                            ),
                            '/'
                        );

                        $category->image =
                            asset(
                                'storage/' . $path
                            );

                        return $category;
                    }
                );


                /*
            |--------------------------------------------------------------------------
            | VARIANTS
            |--------------------------------------------------------------------------
            |
            | These are ALREADY filtered by:
            |
            | - zone
            | - price
            | - sale price
            | - manage stock
            | - stock status
            |
            */

                $variants =
                    $product->weightVariants;


                /*
            |--------------------------------------------------------------------------
            | CALCULATE VARIANT STOCK
            |--------------------------------------------------------------------------
            */

                $variants->transform(
                    function ($variant) {

                        $variant->manage_stock =
                            (bool) $variant->manage_stock;


                        /*
                    | Stock comes from zone_inventory.
                    */

                        if ($variant->manage_stock) {

                            $variant->stock =
                                (int) $variant
                                    ->inventories
                                    ->sum('stock');

                            $variant->available_stock =
                                $variant->stock;
                        } else {

                            /*
                        | If inventory tracking is disabled,
                        | consider it in stock.
                        */

                            $variant->stock = 0;

                            $variant->available_stock =
                                null;
                        }


                        /*
                    |--------------------------------------------------------------------------
                    | CALCULATED STOCK STATUS
                    |--------------------------------------------------------------------------
                    */

                        $variant->stock_status =
                            !$variant->manage_stock
                            ? 'in_stock'
                            : (
                                $variant->stock > 0
                                ? 'in_stock'
                                : 'out_of_stock'
                            );


                        return $variant;
                    }
                );


                /*
            |--------------------------------------------------------------------------
            | VARIANT COUNT
            |--------------------------------------------------------------------------
            |
            | This is the number of FILTERED variants.
            |
            */

                $product->variant_count =
                    $variants->count();


                /*
            |--------------------------------------------------------------------------
            | TOTAL STOCK
            |--------------------------------------------------------------------------
            */

                $product->total_stock =
                    (int) $variants->sum(
                        function ($variant) {

                            return $variant->manage_stock
                                ? $variant->stock
                                : 0;
                        }
                    );


                /*
            |--------------------------------------------------------------------------
            | PRODUCT MANAGE STOCK
            |--------------------------------------------------------------------------
            */

                $product->manage_stock =
                    $variants->contains(
                        function ($variant) {

                            return $variant->manage_stock;
                        }
                    );


                /*
            |--------------------------------------------------------------------------
            | PRODUCT STOCK STATUS
            |--------------------------------------------------------------------------
            */

                $product->stock_status =
                    !$product->manage_stock
                    ? 'in_stock'
                    : (
                        $variants->contains(
                            function ($variant) {

                                return $variant->stock > 0;
                            }
                        )
                        ? 'in_stock'
                        : 'out_of_stock'
                    );


                /*
            |--------------------------------------------------------------------------
            | LOWEST DISPLAYED VARIANT
            |--------------------------------------------------------------------------
            */

                $lowestVariant =
                    $variants
                    ->sortBy('price')
                    ->first();


                if ($lowestVariant) {

                    $product->price =
                        (float) $lowestVariant->price;

                    $product->price =
                        $lowestVariant->price !== null
                        ? (float) $lowestVariant->price
                        : null;

                    $product->weight =
                        $lowestVariant->weight;
                } else {

                    $product->price =
                        $product->getRawOriginal('price');

                    $product->price =
                        $product->getRawOriginal('price');

                    $product->weight =
                        $product->getRawOriginal('weight');
                }


                /*
            |--------------------------------------------------------------------------
            | FRONTEND
            |--------------------------------------------------------------------------
            */

                $product->weight_variants =
                    $variants;

                $product->delivery_zones =
                    $product->deliveryZones;


                return $product;
            }
        );


        /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' => true,
            'data'   => $products,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | STORE
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [

            /*
        |--------------------------------------------------------------------------
        | PRODUCT
        |--------------------------------------------------------------------------
        */

            'name' => 'required|string|max:255',

            'description' => 'nullable|string',

            'is_featured' => 'nullable|boolean',

            /*
        |--------------------------------------------------------------------------
        | CATEGORIES
        |--------------------------------------------------------------------------
        */

            'category_ids' => 'required|array|min:1',

            'category_ids.*' => 'exists:categories,id',

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            'delivery_zone_ids' => 'required|array|min:1',

            'delivery_zone_ids.*' => 'exists:delivery_zones,id',

            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            'cutting_styles' => 'nullable|array',

            'cutting_styles.*.id' =>
            'nullable|exists:cutting_styles,id',

            'cutting_styles.*.extra_charge' =>
            'nullable|numeric|min:0',

            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            'variants' => 'required|array|min:1',

            'variants.*.size' =>
            'nullable|string|max:255',

            'variants.*.weight' =>
            'required|string|max:100',

            'variants.*.price' =>
            'required|numeric|min:0',

            'variants.*.manage_stock' =>
            'required|boolean',

            /*
        | These are calculated again from zone stock.
        | They are accepted from frontend but are NOT trusted.
        */

            'variants.*.stock' =>
            'nullable|integer|min:0',

            'variants.*.stock_status' =>
            'nullable|in:in_stock,out_of_stock',

            'variants.*.is_available' =>
            'nullable|boolean',

            /*
        |--------------------------------------------------------------------------
        | ZONE STOCK
        |--------------------------------------------------------------------------
        */

            'variants.*.zone_stock' =>
            'required|array',

            /*
        |--------------------------------------------------------------------------
        | IMAGES
        |--------------------------------------------------------------------------
        */

            'thumbnail' =>
            'nullable|image|max:5120',

            'images' =>
            'nullable|array',

            'images.*' =>
            'image|max:5120',
        ]);


        /*
    |--------------------------------------------------------------------------
    | VALIDATION RESPONSE
    |--------------------------------------------------------------------------
    */

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }


        DB::beginTransaction();

        try {

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $deliveryZoneIds = collect(
                $request->input('delivery_zone_ids', [])
            )
                ->map(fn($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();


            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            $variants = collect(
                $request->input('variants', [])
            );


            if ($variants->isEmpty()) {

                return response()->json([
                    'status' => false,
                    'message' => 'At least one variant is required.',
                ], 422);
            }


            /*
        |--------------------------------------------------------------------------
        | HELPER
        |--------------------------------------------------------------------------
        |
        | Supports both:
        |
        | zone_stock[5] = 10
        |
        | AND:
        |
        | zone_stock[5] = [
        |     'stock' => 10,
        |     'stock_status' => 'in_stock'
        | ]
        |
        */

            $getZoneStock = function (
                array $zoneStock,
                int $zoneId
            ): int {

                $value =
                    $zoneStock[$zoneId]
                    ?? $zoneStock[(string) $zoneId]
                    ?? 0;


                /*
            | Nested format
            */

                if (is_array($value)) {

                    return max(
                        0,
                        (int) (
                            $value['stock']
                            ?? 0
                        )
                    );
                }


                /*
            | Flat format
            */

                return max(
                    0,
                    (int) $value
                );
            };


            /*
        |--------------------------------------------------------------------------
        | CALCULATE PRODUCT STOCK
        |--------------------------------------------------------------------------
        */

            $productTotalStock = 0;


            /*
        |--------------------------------------------------------------------------
        | LOWEST PRICE
        |--------------------------------------------------------------------------
        */

            $lowestVariant =
                $variants
                ->sortBy(function ($variant) {

                    return (float) (
                        $variant['price'] ?? 0
                    );
                })
                ->first();


            /*
        |--------------------------------------------------------------------------
        | THUMBNAIL
        |--------------------------------------------------------------------------
        */

            $thumbnail = null;

            if ($request->hasFile('thumbnail')) {

                $thumbnail =
                    $request
                    ->file('thumbnail')
                    ->store(
                        'products',
                        'public'
                    );
            }


            /*
        |--------------------------------------------------------------------------
        | SLUG
        |--------------------------------------------------------------------------
        */

            $slug =
                $this->generateUniqueSlug(
                    Product::class,
                    $request->name
                );


            /*
        |--------------------------------------------------------------------------
        | PRODUCT
        |--------------------------------------------------------------------------
        |
        | Stock/status/availability are calculated AFTER variants.
        |
        */

            $product = Product::create([

                'name' =>
                trim($request->name),

                'slug' =>
                $slug,

                'description' =>
                $request->description,

                'price' =>
                (float) (
                    $lowestVariant['price']
                    ?? 0
                ),

                'sale_price' =>
                isset($lowestVariant['price'])
                    ? (float) $lowestVariant['price']
                    : null,

                'thumbnail' =>
                $thumbnail,

                'is_featured' =>
                $request->has('is_featured')
                    ? $request->boolean('is_featured')
                    : false,

                /*
            | Automatic defaults.
            | These are recalculated below.
            */

                'stock' =>
                0,

                'stock_status' =>
                'out_of_stock',

                'is_available' =>
                false,
            ]);


            /*
        |--------------------------------------------------------------------------
        | CATEGORIES
        |--------------------------------------------------------------------------
        */

            $product->categories()->sync(
                $request->input(
                    'category_ids',
                    []
                )
            );


            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $product->deliveryZones()->sync(
                $deliveryZoneIds
            );


            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            foreach ($variants as $variantIndex => $variant) {

                /*
            |--------------------------------------------------------------------------
            | ZONE STOCK
            |--------------------------------------------------------------------------
            */

                $zoneStock =
                    is_array(
                        $variant['zone_stock']
                            ?? null
                    )
                    ? $variant['zone_stock']
                    : [];


                /*
            |--------------------------------------------------------------------------
            | CALCULATE VARIANT TOTAL
            |--------------------------------------------------------------------------
            */

                $variantTotalStock = 0;


                foreach (
                    $deliveryZoneIds
                    as $zoneId
                ) {

                    $zoneId =
                        (int) $zoneId;


                    $stock =
                        $getZoneStock(
                            $zoneStock,
                            $zoneId
                        );


                    $variantTotalStock +=
                        $stock;
                }


                /*
            |--------------------------------------------------------------------------
            | AUTOMATIC VARIANT STATUS
            |--------------------------------------------------------------------------
            */

                $variantStockStatus =
                    $variantTotalStock > 0
                    ? 'in_stock'
                    : 'out_of_stock';


                $variantAvailable =
                    $variantTotalStock > 0
                    ? true
                    : false;


                /*
            |--------------------------------------------------------------------------
            | CREATE VARIANT
            |--------------------------------------------------------------------------
            */

                $productVariant =
                    ProductVariant::create([

                        'product_id' =>
                        $product->id,

                        'price' =>
                        (float) (
                            $variant['price']
                            ?? 0
                        ),

                        'manage_stock' =>
                        isset(
                            $variant['manage_stock']
                        )
                            ? (bool) (
                                $variant['manage_stock']
                            )
                            : true,

                        /*
                    | AUTOMATIC
                    */

                        'stock' =>
                        $variantTotalStock,

                        'stock_status' =>
                        $variantStockStatus,

                        'is_available' =>
                        $variantAvailable,

                        'weight' =>
                        $variant['weight']
                            ?? null,

                        'size' =>
                        $variant['size']
                            ?? null,
                    ]);


                /*
            |--------------------------------------------------------------------------
            | ZONE INVENTORY
            |--------------------------------------------------------------------------
            */

                foreach (
                    $deliveryZoneIds
                    as $zoneId
                ) {

                    $zoneId =
                        (int) $zoneId;


                    $stock =
                        $getZoneStock(
                            $zoneStock,
                            $zoneId
                        );


                    /*
                | IMPORTANT:
                |
                | Stock quantity is the source of truth.
                |
                | > 0 = in_stock
                | 0   = out_of_stock
                */

                    $stockStatus =
                        $stock > 0
                        ? 'in_stock'
                        : 'out_of_stock';


                    $inventory = ZoneInventory::updateOrCreate(
                        [
                            'delivery_zone_id' => $zoneId,
                            'product_id' => $product->id,
                            'product_variant_id' => $productVariant->id,
                        ],
                        [
                            'stock' => $stock,
                            'stock_status' => $stockStatus,
                        ]
                    );

                    $this->logInventoryChange(
                        (int) $zoneId,
                        (int) $product->id,
                        (int) $productVariant->id,
                        0,
                        (int) $stock,
                        'product_created',
                        $product->id,
                        'Initial stock when product was created'
                    );
                }


                /*
            |--------------------------------------------------------------------------
            | PRODUCT TOTAL STOCK
            |--------------------------------------------------------------------------
            */

                $productTotalStock +=
                    $variantTotalStock;
            }


            /*
        |--------------------------------------------------------------------------
        | AUTOMATIC PRODUCT STOCK
        |--------------------------------------------------------------------------
        */

            $productStockStatus =
                $productTotalStock > 0
                ? 'in_stock'
                : 'out_of_stock';


            $productAvailable =
                $productTotalStock > 0;


            /*
        |--------------------------------------------------------------------------
        | UPDATE PRODUCT AUTOMATIC STOCK
        |--------------------------------------------------------------------------
        */

            $product->update([

                'stock' =>
                $productTotalStock,

                'stock_status' =>
                $productStockStatus,

                'is_available' =>
                $productAvailable,
            ]);


            /*
        |--------------------------------------------------------------------------
        | GALLERY IMAGES
        |--------------------------------------------------------------------------
        */

            if ($request->hasFile('images')) {

                foreach (
                    $request->file('images')
                    as $image
                ) {

                    $path =
                        $image->store(
                            'products',
                            'public'
                        );


                    ProductImage::create([

                        'product_id' =>
                        $product->id,

                        'image' =>
                        $path,
                    ]);
                }
            }


            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            $cuttingStyles =
                $request->input(
                    'cutting_styles',
                    []
                );


            if (
                is_array($cuttingStyles)
            ) {

                $syncData = [];


                foreach (
                    $cuttingStyles
                    as $style
                ) {

                    if (
                        empty($style['id'])
                    ) {
                        continue;
                    }


                    $syncData[(int) $style['id']] = [

                        'extra_charge' =>
                        (float) (
                            $style['extra_charge']
                            ?? 0
                        ),
                    ];
                }


                $product->cuttingStyles()->sync(
                    $syncData
                );
            }


            /*
        |--------------------------------------------------------------------------
        | COMMIT
        |--------------------------------------------------------------------------
        */

            DB::commit();


            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' =>
                true,

                'message' =>
                'Product created successfully',

                'data' =>
                $product
                    ->fresh()
                    ->load([

                        'categories',

                        'images',

                        'weightVariants.inventories',

                        'deliveryZones',

                        'cuttingStyles',
                    ]),

            ], 201);
        } catch (\Throwable $e) {

            DB::rollBack();


            return response()->json([

                'status' =>
                false,

                'message' =>
                $e->getMessage(),

                'line' =>
                $e->getLine(),

                'file' =>
                $e->getFile(),

            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    */

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'is_available' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'manage_stock' => 'nullable|boolean',
            'stock_status' => 'nullable|in:in_stock,out_of_stock',

            'zone_stock' => 'nullable|array',
            'zone_stock.*' => 'nullable',

            'zone_stock_status' => 'nullable|array',

            'category_ids' => 'nullable|array',
            'category_ids.*' => 'exists:categories,id',

            'delivery_zone_ids' => 'nullable|array',
            'delivery_zone_ids.*' => 'exists:delivery_zones,id',

            'cutting_styles' => 'nullable|array',
            'cutting_styles.*.id' => 'nullable|exists:cutting_styles,id',
            'cutting_styles.*.extra_charge' => 'nullable|numeric|min:0',

            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer',
            'variants.*.size' => 'nullable|string|max:255',
            'variants.*.weight' => 'nullable|string|max:100',
            'variants.*.price' => 'required|numeric|min:0',
            'variants.*.stock' => 'nullable|integer|min:0',
            'variants.*.manage_stock' => 'nullable|boolean',
            'variants.*.stock_status' => 'nullable|in:in_stock,out_of_stock',
            'variants.*.is_available' => 'nullable|boolean',
            'variants.*.zone_stock' => 'nullable|array',
            'variants.*.zone_stock_status' => 'nullable|array',

            'thumbnail' => 'nullable|image|max:5120',
            'images' => 'nullable|array',
            'images.*' => 'image|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        /*
    |--------------------------------------------------------------------------
    | TRANSACTION
    |--------------------------------------------------------------------------
    */

        DB::beginTransaction();

        try {
            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $deliveryZoneIds = collect(
                $validated['delivery_zone_ids'] ?? []
            )
                ->map(fn($zoneId) => (int) $zoneId)
                ->unique()
                ->values()
                ->toArray();

            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            $variants = collect($validated['variants'] ?? []);

            /*
        |--------------------------------------------------------------------------
        | HELPER: NORMALIZE ZONE STOCK
        |--------------------------------------------------------------------------
        */

            $getZoneStock = function (
                array $zoneStock,
                array $zoneStockStatus,
                int $zoneId
            ) {
                $value = $zoneStock[$zoneId] ?? 0;

                $statusFromFrontend = $zoneStockStatus[$zoneId] ?? null;

                if (is_array($value)) {
                    $stock = (int) ($value['stock'] ?? 0);

                    $status = $value['stock_status']
                        ?? $statusFromFrontend;
                } else {
                    $stock = (int) $value;

                    $status = $statusFromFrontend;
                }

                $stock = max(0, $stock);

                // Quantity is the source of truth.
                $status = $stock > 0
                    ? 'in_stock'
                    : 'out_of_stock';

                return [
                    'stock' => $stock,
                    'stock_status' => $status,
                ];
            };

            /*
        |--------------------------------------------------------------------------
        | HELPER: SAVE ZONE INVENTORY SAFELY
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        | A soft-deleted inventory record still occupies its unique key.
        | Search WITH trashed records, restore if necessary, then update.
        | Insert only when the record truly does not exist.
        |
        */

            $saveZoneInventory = function (
                int $zoneId,
                int $productId,
                ?int $variantId,
                int $stock,
                string $stockStatus
            ) {
                $query = ZoneInventory::withTrashed()
                    ->where('delivery_zone_id', $zoneId)
                    ->where('product_id', $productId);

                if ($variantId === null) {
                    $query->whereNull('product_variant_id');
                } else {
                    $query->where('product_variant_id', $variantId);
                }

                $inventory = $query->first();

                $inventoryData = [
                    'stock' => $stock,
                    'stock_status' => $stockStatus,
                ];

                // if ($inventory) {
                //     if ($inventory->trashed()) {
                //         $inventory->restore();
                //     }

                //     $inventory->fill($inventoryData);
                //     $inventory->save();

                //     return $inventory;
                // }

                // return ZoneInventory::create([
                //     'delivery_zone_id' => $zoneId,
                //     'product_id' => $productId,
                //     'product_variant_id' => $variantId,
                //     'stock' => $stock,
                //     'stock_status' => $stockStatus,
                // ]);

                $oldStock = $inventory ? (int) $inventory->stock : 0;

                if ($inventory) {
                    if ($inventory->trashed()) {
                        $inventory->restore();
                    }

                    $inventory->fill($inventoryData);
                    $inventory->save();
                } else {
                    $inventory = ZoneInventory::create([
                        'delivery_zone_id' => $zoneId,
                        'product_id' => $productId,
                        'product_variant_id' => $variantId,
                        'stock' => $stock,
                        'stock_status' => $stockStatus,
                    ]);
                }

                $this->logInventoryChange(
                    $zoneId,
                    $productId,
                    $variantId,
                    $oldStock,
                    $stock,
                    'admin_adjustment',
                    null,
                    'Stock updated from product management'
                );

                return $inventory;
            };

            /*
        |--------------------------------------------------------------------------
        | THUMBNAIL
        |--------------------------------------------------------------------------
        */

            $thumbnail = $product->thumbnail;

            if ($request->hasFile('thumbnail')) {
                if ($thumbnail) {
                    $oldThumbnail = ltrim(
                        str_replace('storage/', '', $thumbnail),
                        '/'
                    );

                    Storage::disk('public')->delete($oldThumbnail);
                }

                $thumbnail = $request->file('thumbnail')
                    ->store('products', 'public');
            }

            /*
        |--------------------------------------------------------------------------
        | SLUG
        |--------------------------------------------------------------------------
        */

            $slug = $product->slug;

            if ($product->name !== $validated['name']) {
                $slug = $this->generateUniqueSlug(
                    Product::class,
                    $validated['name'],
                    $product->id
                );
            }

            /*
        |--------------------------------------------------------------------------
        | CATEGORY SYNC
        |--------------------------------------------------------------------------
        */

            $product->categories()->sync(
                $validated['category_ids'] ?? []
            );

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONE SYNC
        |--------------------------------------------------------------------------
        */

            $product->deliveryZones()->sync($deliveryZoneIds);

            /*
        |--------------------------------------------------------------------------
        | EXISTING VARIANTS
        |--------------------------------------------------------------------------
        */

            $existingVariants = ProductVariant::where(
                'product_id',
                $product->id
            )
                ->get()
                ->keyBy('id');

            $requestVariantIds = $variants
                ->pluck('id')
                ->filter(fn($variantId) => $variantId !== null)
                ->map(fn($variantId) => (int) $variantId)
                ->unique()
                ->values()
                ->toArray();

            /*
        |--------------------------------------------------------------------------
        | SOFT DELETE REMOVED VARIANTS AND THEIR INVENTORY
        |--------------------------------------------------------------------------
        */

            foreach ($existingVariants as $existingVariant) {
                if (!in_array(
                    (int) $existingVariant->id,
                    $requestVariantIds,
                    true
                )) {
                    ZoneInventory::where(
                        'product_id',
                        $product->id
                    )
                        ->where(
                            'product_variant_id',
                            $existingVariant->id
                        )
                        ->delete();

                    $existingVariant->delete();
                }
            }

            /*
        |--------------------------------------------------------------------------
        | PRODUCT PRICE
        |--------------------------------------------------------------------------
        */

            $lowestPrice = 0;

            if ($variants->isNotEmpty()) {
                $lowestVariant = $variants->sortBy(
                    fn($variant) => (float) ($variant['price'] ?? 0)
                )->first();

                $lowestPrice = (float) ($lowestVariant['price'] ?? 0);
            }

            /*
        |--------------------------------------------------------------------------
        | INITIALIZE TOTALS
        |--------------------------------------------------------------------------
        */

            $productTotalStock = 0;
            $activeVariantIds = [];

            /*
        |--------------------------------------------------------------------------
        | UPDATE / CREATE VARIANTS
        |--------------------------------------------------------------------------
        */

            if ($variants->isNotEmpty()) {
                foreach ($variants as $variantData) {
                    $variantId = isset($variantData['id'])
                        ? (int) $variantData['id']
                        : null;

                    $productVariant = null;

                    if ($variantId !== null) {
                        $productVariant = $existingVariants->get($variantId);
                    }

                    /*
                | SECURITY: Variant must belong to this product.
                */

                    if ($variantId !== null && !$productVariant) {
                        throw new \Exception(
                            'Invalid variant ID ' . $variantId .
                                ' for this product.'
                        );
                    }

                    /*
                |--------------------------------------------------------------------------
                | MANAGE STOCK
                |--------------------------------------------------------------------------
                */

                    $manageStock = array_key_exists(
                        'manage_stock',
                        $variantData
                    )
                        ? (bool) $variantData['manage_stock']
                        : (
                            $productVariant
                            ? (bool) $productVariant->manage_stock
                            : true
                        );

                    /*
                |--------------------------------------------------------------------------
                | CREATE / UPDATE VARIANT
                |--------------------------------------------------------------------------
                */

                    if (!$productVariant) {
                        $productVariant = ProductVariant::create([
                            'product_id' => $product->id,
                            'size' => $variantData['size'] ?? null,
                            'weight' => $variantData['weight'] ?? null,
                            'price' => (float) $variantData['price'],
                            'manage_stock' => $manageStock,
                            'stock' => 0,
                            'stock_status' => 'out_of_stock',
                            'is_available' => false,
                        ]);
                    } else {
                        $productVariant->update([
                            'size' => $variantData['size'] ?? null,
                            'weight' => $variantData['weight'] ?? null,
                            'price' => (float) $variantData['price'],
                            'manage_stock' => $manageStock,
                        ]);
                    }

                    $activeVariantIds[] = $productVariant->id;

                    /*
                |--------------------------------------------------------------------------
                | ZONE STOCK INPUTS
                |--------------------------------------------------------------------------
                */

                    $zoneStock = is_array($variantData['zone_stock'] ?? null)
                        ? $variantData['zone_stock']
                        : [];

                    $zoneStockStatus = is_array(
                        $variantData['zone_stock_status'] ?? null
                    )
                        ? $variantData['zone_stock_status']
                        : [];

                    $variantTotalStock = 0;

                    /*
                |--------------------------------------------------------------------------
                | SAVE INVENTORY FOR SELECTED ZONES
                |--------------------------------------------------------------------------
                */

                    foreach ($deliveryZoneIds as $zoneId) {
                        $zoneData = $getZoneStock(
                            $zoneStock,
                            $zoneStockStatus,
                            $zoneId
                        );

                        $stock = $zoneData['stock'];
                        $stockStatus = $zoneData['stock_status'];

                        if ($manageStock) {
                            $variantTotalStock += $stock;
                        }

                        /*
                    | FIX: Restore/update existing inventory instead of
                    | blindly inserting a duplicate unique key.
                    */

                        $saveZoneInventory(
                            $zoneId,
                            (int) $product->id,
                            (int) $productVariant->id,
                            $stock,
                            $stockStatus
                        );
                    }

                    /*
                |--------------------------------------------------------------------------
                | SOFT DELETE INVENTORY FOR REMOVED ZONES
                |--------------------------------------------------------------------------
                */

                    $removedZoneInventory = ZoneInventory::where(
                        'product_id',
                        $product->id
                    )
                        ->where(
                            'product_variant_id',
                            $productVariant->id
                        );

                    if (!empty($deliveryZoneIds)) {
                        $removedZoneInventory->whereNotIn(
                            'delivery_zone_id',
                            $deliveryZoneIds
                        );
                    }

                    $removedZoneInventory->delete();

                    /*
                |--------------------------------------------------------------------------
                | VARIANT OVERALL STOCK STATUS
                |--------------------------------------------------------------------------
                */

                    if (!$manageStock) {
                        $variantStockStatus = 'in_stock';
                        $variantAvailable = true;
                    } else {
                        $variantStockStatus = $variantTotalStock > 0
                            ? 'in_stock'
                            : 'out_of_stock';

                        $variantAvailable = $variantTotalStock > 0;
                    }

                    /*
                |--------------------------------------------------------------------------
                | UPDATE CALCULATED VARIANT STOCK
                |--------------------------------------------------------------------------
                */

                    $productVariant->update([
                        'stock' => $variantTotalStock,
                        'stock_status' => $variantStockStatus,
                        'is_available' => $variantAvailable,
                    ]);

                    /*
                |--------------------------------------------------------------------------
                | PRODUCT TOTAL STOCK
                |--------------------------------------------------------------------------
                */

                    if ($manageStock) {
                        $productTotalStock += $variantTotalStock;
                    }
                }
            }

            /*
        |--------------------------------------------------------------------------
        | NO-VARIANT PRODUCT
        |--------------------------------------------------------------------------
        */

            if ($variants->isEmpty()) {
                $productZoneStock = is_array(
                    $validated['zone_stock'] ?? null
                )
                    ? $validated['zone_stock']
                    : [];

                $productZoneStockStatus = is_array(
                    $request->input('zone_stock_status', [])
                )
                    ? $request->input('zone_stock_status', [])
                    : [];

                foreach ($deliveryZoneIds as $zoneId) {
                    $zoneData = $getZoneStock(
                        $productZoneStock,
                        $productZoneStockStatus,
                        $zoneId
                    );

                    $stock = $zoneData['stock'];
                    $stockStatus = $zoneData['stock_status'];

                    $productTotalStock += $stock;

                    /*
                | FIX: The same safe inventory-saving helper is used
                | for products without variants.
                */

                    $saveZoneInventory(
                        $zoneId,
                        (int) $product->id,
                        null,
                        $stock,
                        $stockStatus
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | SOFT DELETE INVENTORY FOR REMOVED ZONES
            |--------------------------------------------------------------------------
            */

                $removedProductInventory = ZoneInventory::where(
                    'product_id',
                    $product->id
                )->whereNull('product_variant_id');

                if (!empty($deliveryZoneIds)) {
                    $removedProductInventory->whereNotIn(
                        'delivery_zone_id',
                        $deliveryZoneIds
                    );
                }

                $removedProductInventory->delete();
            }

            /*
        |--------------------------------------------------------------------------
        | REMOVE OLD PRODUCT-LEVEL INVENTORY WHEN VARIANTS EXIST
        |--------------------------------------------------------------------------
        */

            if ($variants->isNotEmpty()) {
                ZoneInventory::where(
                    'product_id',
                    $product->id
                )
                    ->whereNull('product_variant_id')
                    ->delete();
            }

            /*
        |--------------------------------------------------------------------------
        | PRODUCT STOCK STATUS
        |--------------------------------------------------------------------------
        */

            $productStockStatus = $productTotalStock > 0
                ? 'in_stock'
                : 'out_of_stock';

            $productIsAvailable = $productTotalStock > 0;

            /*
        |--------------------------------------------------------------------------
        | PRODUCT MANAGE STOCK
        |--------------------------------------------------------------------------
        */

            $productManageStock = array_key_exists(
                'manage_stock',
                $validated
            )
                ? (bool) $validated['manage_stock']
                : (bool) $product->manage_stock;

            /*
        |--------------------------------------------------------------------------
        | UPDATE PRODUCT
        |--------------------------------------------------------------------------
        */

            $product->update([
                'name' => $validated['name'],
                'slug' => $slug,
                'description' => $validated['description'] ?? null,

                'price' => $lowestPrice,
                'sale_price' => $lowestPrice,

                'manage_stock' => $productManageStock,

                'stock' => $productTotalStock,
                'stock_status' => $productStockStatus,
                'is_available' => $productIsAvailable,

                'is_featured' => array_key_exists(
                    'is_featured',
                    $validated
                )
                    ? (bool) $validated['is_featured']
                    : $product->is_featured,

                'thumbnail' => $thumbnail,
            ]);

            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            $cuttingStyles = [];

            foreach ($request->input('cutting_styles', []) as $style) {
                if (!isset($style['id'])) {
                    continue;
                }

                $cuttingStyles[$style['id']] = [
                    'extra_charge' => (float) (
                        $style['extra_charge'] ?? 0
                    ),
                ];
            }

            $product->cuttingStyles()->sync($cuttingStyles);

            /*
        |--------------------------------------------------------------------------
        | GALLERY IMAGES
        |--------------------------------------------------------------------------
        */

            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $image) {
                    $path = $image->store('products', 'public');

                    ProductImage::create([
                        'product_id' => $product->id,
                        'image' => $path,
                    ]);
                }
            }

            /*
        |--------------------------------------------------------------------------
        | COMMIT TRANSACTION
        |--------------------------------------------------------------------------
        */

            DB::commit();

            /*
        |--------------------------------------------------------------------------
        | SUCCESS RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([
                'status' => true,
                'message' => 'Product updated successfully',
                'data' => $product->fresh()->load([
                    'categories',
                    'images',
                    'weightVariants',
                    'deliveryZones',
                    'cuttingStyles',
                ]),
            ], 200);
        } catch (\Throwable $e) {
            /*
        |--------------------------------------------------------------------------
        | ROLLBACK
        |--------------------------------------------------------------------------
        */

            DB::rollBack();

            \Log::error('Product update failed', [
                'product_id' => $id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ], 500);
        }
    }

    public function variantsDropdown($productId)
    {
        $product = Product::findOrFail($productId);

        $variants = ProductVariant::query()
            ->where('product_id', $product->id)
            ->where('is_available', 1)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get([
                'id',
                'product_id',
                'weight',
                'size',
                'price',
                'stock',
                'stock_status',
                'is_available',
            ]);

        return response()->json([
            'status' => true,
            'data' => $variants,
        ]);
    }

    public function updateold(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    */

        $validator = Validator::make($request->all(), [

            /*
        |--------------------------------------------------------------------------
        | PRODUCT
        |--------------------------------------------------------------------------
        */

            'name' => 'required|string|max:255',

            'description' => 'nullable|string',

            'is_available' => 'nullable|boolean',

            'is_featured' => 'nullable|boolean',

            'manage_stock' => 'nullable|boolean',

            'stock_status' =>
            'nullable|in:in_stock,out_of_stock',

            'zone_stock' => 'nullable|array',

            'zone_stock.*' => 'nullable',

            /*
        |--------------------------------------------------------------------------
        | CATEGORIES
        |--------------------------------------------------------------------------
        */

            'category_ids' => 'nullable|array',

            'category_ids.*' =>
            'exists:categories,id',

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            'delivery_zone_ids' => 'nullable|array',

            'delivery_zone_ids.*' =>
            'exists:delivery_zones,id',

            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            'cutting_styles' => 'nullable|array',

            'cutting_styles.*.id' =>
            'nullable|exists:cutting_styles,id',

            'cutting_styles.*.extra_charge' =>
            'nullable|numeric|min:0',

            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            'variants' => 'nullable|array',

            'variants.*.id' =>
            'nullable|integer',

            'variants.*.size' =>
            'nullable|string|max:255',

            'variants.*.weight' =>
            'nullable|string|max:100',

            'variants.*.price' =>
            'required|numeric|min:0',

            'variants.*.stock' =>
            'nullable|integer|min:0',

            'variants.*.manage_stock' =>
            'nullable|boolean',

            'variants.*.stock_status' =>
            'nullable|in:in_stock,out_of_stock',

            'variants.*.is_available' =>
            'nullable|boolean',

            'variants.*.zone_stock' =>
            'nullable|array',

            'variants.*.zone_stock_status' =>
            'nullable|array',

            /*
        |--------------------------------------------------------------------------
        | IMAGES
        |--------------------------------------------------------------------------
        */

            'thumbnail' =>
            'nullable|image|max:5120',

            'images' =>
            'nullable|array',

            'images.*' =>
            'image|max:5120',
        ]);


        /*
    |--------------------------------------------------------------------------
    | VALIDATION RESPONSE
    |--------------------------------------------------------------------------
    */

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }


        $validated = $validator->validated();


        /*
    |--------------------------------------------------------------------------
    | TRANSACTION
    |--------------------------------------------------------------------------
    */

        DB::beginTransaction();

        try {

            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $deliveryZoneIds = collect(
                $validated['delivery_zone_ids'] ?? []
            )
                ->map(fn($zoneId) => (int) $zoneId)
                ->unique()
                ->values()
                ->toArray();


            /*
        |--------------------------------------------------------------------------
        | VARIANTS FROM REQUEST
        |--------------------------------------------------------------------------
        */

            $variants = collect(
                $validated['variants'] ?? []
            );


            /*
        |--------------------------------------------------------------------------
        | HELPER: NORMALIZE ZONE STOCK
        |--------------------------------------------------------------------------
        */

            $getZoneStock = function (
                array $zoneStock,
                array $zoneStockStatus,
                int $zoneId
            ) {

                $value =
                    $zoneStock[$zoneId] ?? 0;

                $statusFromFrontend =
                    $zoneStockStatus[$zoneId] ?? null;


                /*
            |--------------------------------------------------------------------------
            | NESTED FORMAT
            |--------------------------------------------------------------------------
            */

                if (is_array($value)) {

                    $stock = (int) (
                        $value['stock'] ?? 0
                    );

                    $status =
                        $value['stock_status']
                        ?? $statusFromFrontend;
                } else {

                    /*
                |--------------------------------------------------------------------------
                | FLAT FORMAT
                |--------------------------------------------------------------------------
                */

                    $stock = (int) $value;

                    $status =
                        $statusFromFrontend;
                }


                /*
            |--------------------------------------------------------------------------
            | NORMALIZE
            |--------------------------------------------------------------------------
            */

                if ($stock < 0) {
                    $stock = 0;
                }


                /*
            |--------------------------------------------------------------------------
            | QUANTITY IS SOURCE OF TRUTH
            |--------------------------------------------------------------------------
            */

                if ($stock > 0) {

                    $status = 'in_stock';
                } else {

                    $stock = 0;

                    $status = 'out_of_stock';
                }


                return [
                    'stock' =>
                    $stock,

                    'stock_status' =>
                    $status,
                ];
            };


            /*
        |--------------------------------------------------------------------------
        | THUMBNAIL
        |--------------------------------------------------------------------------
        */

            $thumbnail =
                $product->thumbnail;


            if ($request->hasFile('thumbnail')) {

                if ($thumbnail) {

                    $oldThumbnail = ltrim(
                        str_replace(
                            'storage/',
                            '',
                            $thumbnail
                        ),
                        '/'
                    );

                    Storage::disk('public')
                        ->delete($oldThumbnail);
                }


                $thumbnail =
                    $request
                    ->file('thumbnail')
                    ->store(
                        'products',
                        'public'
                    );
            }


            /*
        |--------------------------------------------------------------------------
        | SLUG
        |--------------------------------------------------------------------------
        */

            $slug =
                $product->slug;


            if (
                $product->name !==
                $validated['name']
            ) {

                $slug =
                    $this->generateUniqueSlug(
                        Product::class,
                        $validated['name'],
                        $product->id
                    );
            }


            /*
        |--------------------------------------------------------------------------
        | CATEGORY SYNC
        |--------------------------------------------------------------------------
        */

            $product->categories()->sync(
                $validated['category_ids'] ?? []
            );


            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONE SYNC
        |--------------------------------------------------------------------------
        */

            $product->deliveryZones()->sync(
                $deliveryZoneIds
            );


            /*
        |--------------------------------------------------------------------------
        | EXISTING VARIANTS
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Do NOT delete these.
        |
        | We update them by ID.
        |
        */

            $existingVariants =
                ProductVariant::where(
                    'product_id',
                    $product->id
                )
                ->get()
                ->keyBy('id');


            /*
        |--------------------------------------------------------------------------
        | REQUEST VARIANT IDS
        |--------------------------------------------------------------------------
        |
        | These are the variants that should remain active.
        |
        */

            $requestVariantIds =
                $variants
                ->pluck('id')
                ->filter()
                ->map(
                    fn($variantId) =>
                    (int) $variantId
                )
                ->unique()
                ->values()
                ->toArray();


            /*
        |--------------------------------------------------------------------------
        | SOFT DELETE REMOVED VARIANTS
        |--------------------------------------------------------------------------
        |
        | Only variants that were actually removed
        | from the submitted product are soft deleted.
        |
        */

            foreach (
                $existingVariants as $existingVariant
            ) {

                if (
                    !in_array(
                        $existingVariant->id,
                        $requestVariantIds
                    )
                ) {

                    /*
                |--------------------------------------------------------------------------
                | Soft delete inventory
                |--------------------------------------------------------------------------
                */

                    ZoneInventory::where(
                        'product_variant_id',
                        $existingVariant->id
                    )->delete();


                    /*
                |--------------------------------------------------------------------------
                | Soft delete variant
                |--------------------------------------------------------------------------
                */

                    $existingVariant->delete();
                }
            }


            /*
        |--------------------------------------------------------------------------
        | PRODUCT PRICE
        |--------------------------------------------------------------------------
        */

            $lowestPrice = 0;


            if ($variants->isNotEmpty()) {

                $lowestVariant =
                    $variants
                    ->sortBy(function ($variant) {

                        return (float) (
                            $variant['price'] ?? 0
                        );
                    })
                    ->first();


                $lowestPrice =
                    (float) (
                        $lowestVariant['price'] ?? 0
                    );
            }


            /*
        |--------------------------------------------------------------------------
        | PRODUCT TOTAL STOCK
        |--------------------------------------------------------------------------
        */

            $productTotalStock = 0;


            /*
        |--------------------------------------------------------------------------
        | ACTIVE VARIANT IDS
        |--------------------------------------------------------------------------
        */

            $activeVariantIds = [];


            /*
        |--------------------------------------------------------------------------
        | UPDATE / CREATE VARIANTS
        |--------------------------------------------------------------------------
        */

            if ($variants->isNotEmpty()) {

                foreach ($variants as $variantData) {

                    /*
                |--------------------------------------------------------------------------
                | Variant ID
                |--------------------------------------------------------------------------
                */

                    $variantId =
                        isset($variantData['id'])
                        ? (int) $variantData['id']
                        : null;


                    /*
                |--------------------------------------------------------------------------
                | Find existing variant
                |--------------------------------------------------------------------------
                */

                    $productVariant = null;


                    if (
                        $variantId &&
                        isset(
                            $existingVariants[$variantId]
                        )
                    ) {

                        $productVariant =
                            $existingVariants[$variantId];
                    }


                    /*
                |--------------------------------------------------------------------------
                | SECURITY:
                |--------------------------------------------------------------------------
                |
                | Variant ID must belong to this product.
                |
                */

                    if (
                        $variantId &&
                        !$productVariant
                    ) {

                        throw new \Exception(
                            'Invalid variant ID ' .
                                $variantId .
                                ' for this product.'
                        );
                    }


                    /*
                |--------------------------------------------------------------------------
                | Manage Stock
                |--------------------------------------------------------------------------
                */

                    $manageStock =
                        array_key_exists(
                            'manage_stock',
                            $variantData
                        )
                        ? (bool)
                        $variantData['manage_stock']
                        : (
                            $productVariant
                            ? (bool)
                            $productVariant
                                ->manage_stock
                            : true
                        );


                    /*
                |--------------------------------------------------------------------------
                | CREATE NEW VARIANT
                |--------------------------------------------------------------------------
                */

                    if (!$productVariant) {

                        $productVariant =
                            ProductVariant::create([

                                'product_id' =>
                                $product->id,

                                'size' =>
                                $variantData['size']
                                    ?? null,

                                'weight' =>
                                $variantData['weight']
                                    ?? null,

                                'price' =>
                                (float) (
                                    $variantData['price']
                                    ?? 0
                                ),

                                'manage_stock' =>
                                $manageStock,

                                'stock' =>
                                0,

                                'stock_status' =>
                                'out_of_stock',

                                'is_available' =>
                                false,
                            ]);
                    } else {

                        /*
                    |--------------------------------------------------------------------------
                    | UPDATE EXISTING VARIANT
                    |--------------------------------------------------------------------------
                    |
                    | IMPORTANT:
                    |
                    | The ID remains unchanged.
                    |
                    */

                        $productVariant->update([

                            'size' =>
                            $variantData['size']
                                ?? null,

                            'weight' =>
                            $variantData['weight']
                                ?? null,

                            'price' =>
                            (float) (
                                $variantData['price']
                                ?? 0
                            ),

                            'manage_stock' =>
                            $manageStock,
                        ]);
                    }


                    /*
                |--------------------------------------------------------------------------
                | Track Active Variant
                |--------------------------------------------------------------------------
                */

                    $activeVariantIds[] =
                        $productVariant->id;


                    /*
                |--------------------------------------------------------------------------
                | ZONE STOCK ARRAYS
                |--------------------------------------------------------------------------
                */

                    $zoneStock =
                        is_array(
                            $variantData['zone_stock']
                                ?? null
                        )
                        ? $variantData['zone_stock']
                        : [];


                    $zoneStockStatus =
                        is_array(
                            $variantData['zone_stock_status'] ?? null
                        )
                        ? $variantData['zone_stock_status']
                        : [];


                    /*
                |--------------------------------------------------------------------------
                | VARIANT TOTAL STOCK
                |--------------------------------------------------------------------------
                */

                    $variantTotalStock = 0;


                    /*
                |--------------------------------------------------------------------------
                | PROCESS DELIVERY ZONES
                |--------------------------------------------------------------------------
                */

                    foreach (
                        $deliveryZoneIds as $zoneId
                    ) {

                        $zoneData =
                            $getZoneStock(
                                $zoneStock,
                                $zoneStockStatus,
                                $zoneId
                            );


                        $stock =
                            $zoneData['stock'];

                        $stockStatus =
                            $zoneData['stock_status'];


                        /*
                    |--------------------------------------------------------------------------
                    | Add to variant total
                    |--------------------------------------------------------------------------
                    */

                        if ($manageStock) {

                            $variantTotalStock +=
                                $stock;
                        }


                        /*
                    |--------------------------------------------------------------------------
                    | FIND EXISTING INVENTORY
                    |--------------------------------------------------------------------------
                    |
                    | IMPORTANT:
                    |
                    | Do NOT delete and recreate.
                    |
                    */

                        $inventory =
                            ZoneInventory::where(
                                'product_id',
                                $product->id
                            )
                            ->where(
                                'product_variant_id',
                                $productVariant->id
                            )
                            ->where(
                                'delivery_zone_id',
                                $zoneId
                            )
                            ->first();


                        /*
                    |--------------------------------------------------------------------------
                    | UPDATE EXISTING INVENTORY
                    |--------------------------------------------------------------------------
                    */

                        if ($inventory) {

                            $inventory->update([

                                'stock' =>
                                $stock,

                                'stock_status' =>
                                $stockStatus,

                            ]);
                        } else {

                            /*
                        |--------------------------------------------------------------------------
                        | CREATE NEW INVENTORY
                        |--------------------------------------------------------------------------
                        */

                            ZoneInventory::create([

                                'delivery_zone_id' =>
                                $zoneId,

                                'product_id' =>
                                $product->id,

                                'product_variant_id' =>
                                $productVariant->id,

                                'stock' =>
                                $stock,

                                'stock_status' =>
                                $stockStatus,

                            ]);
                        }
                    }


                    /*
                |--------------------------------------------------------------------------
                | SOFT DELETE INVENTORY FOR REMOVED ZONES
                |--------------------------------------------------------------------------
                |
                | Example:
                |
                | Existing:
                |   Zone 5
                |   Zone 6
                |
                | Admin removes Zone 6.
                |
                | Zone 6 inventory is soft deleted.
                |
                */

                    ZoneInventory::where(
                        'product_id',
                        $product->id
                    )
                        ->where(
                            'product_variant_id',
                            $productVariant->id
                        )
                        ->whereNotIn(
                            'delivery_zone_id',
                            $deliveryZoneIds
                        )
                        ->delete();


                    /*
                |--------------------------------------------------------------------------
                | VARIANT OVERALL STATUS
                |--------------------------------------------------------------------------
                */

                    if (!$manageStock) {

                        $variantStockStatus =
                            'in_stock';

                        $variantAvailable =
                            true;
                    } else {

                        $variantStockStatus =
                            $variantTotalStock > 0
                            ? 'in_stock'
                            : 'out_of_stock';

                        $variantAvailable =
                            $variantTotalStock > 0;
                    }


                    /*
                |--------------------------------------------------------------------------
                | UPDATE VARIANT CALCULATED STOCK
                |--------------------------------------------------------------------------
                */

                    $productVariant->update([

                        'stock' =>
                        $variantTotalStock,

                        'stock_status' =>
                        $variantStockStatus,

                        'is_available' =>
                        $variantAvailable,

                    ]);


                    /*
                |--------------------------------------------------------------------------
                | PRODUCT TOTAL
                |--------------------------------------------------------------------------
                */

                    if ($manageStock) {

                        $productTotalStock +=
                            $variantTotalStock;
                    }
                }
            }


            /*
        |--------------------------------------------------------------------------
        | NO-VARIANT PRODUCT
        |--------------------------------------------------------------------------
        */

            if ($variants->isEmpty()) {

                /*
            |--------------------------------------------------------------------------
            | Product-level zone stock
            |--------------------------------------------------------------------------
            */

                $productZoneStock =
                    is_array(
                        $validated['zone_stock']
                            ?? null
                    )
                    ? $validated['zone_stock']
                    : [];


                /*
            |--------------------------------------------------------------------------
            | Product zone status
            |--------------------------------------------------------------------------
            */

                $productZoneStockStatus =
                    is_array(
                        $request->input(
                            'zone_stock_status',
                            []
                        )
                    )
                    ? $request->input(
                        'zone_stock_status',
                        []
                    )
                    : [];


                /*
            |--------------------------------------------------------------------------
            | Process zones
            |--------------------------------------------------------------------------
            */

                foreach (
                    $deliveryZoneIds as $zoneId
                ) {

                    $zoneData =
                        $getZoneStock(
                            $productZoneStock,
                            $productZoneStockStatus,
                            $zoneId
                        );


                    $stock =
                        $zoneData['stock'];

                    $stockStatus =
                        $zoneData['stock_status'];


                    /*
                |--------------------------------------------------------------------------
                | Product total
                |--------------------------------------------------------------------------
                */

                    $productTotalStock +=
                        $stock;


                    /*
                |--------------------------------------------------------------------------
                | Find existing product-level inventory
                |--------------------------------------------------------------------------
                */

                    $inventory =
                        ZoneInventory::where(
                            'product_id',
                            $product->id
                        )
                        ->whereNull(
                            'product_variant_id'
                        )
                        ->where(
                            'delivery_zone_id',
                            $zoneId
                        )
                        ->first();


                    /*
                |--------------------------------------------------------------------------
                | Update existing inventory
                |--------------------------------------------------------------------------
                */

                    if ($inventory) {

                        $inventory->update([

                            'stock' =>
                            $stock,

                            'stock_status' =>
                            $stockStatus,

                        ]);
                    } else {

                        /*
                    |--------------------------------------------------------------------------
                    | Create new inventory
                    |--------------------------------------------------------------------------
                    */

                        ZoneInventory::create([

                            'delivery_zone_id' =>
                            $zoneId,

                            'product_id' =>
                            $product->id,

                            'product_variant_id' =>
                            null,

                            'stock' =>
                            $stock,

                            'stock_status' =>
                            $stockStatus,

                        ]);
                    }
                }


                /*
            |--------------------------------------------------------------------------
            | Soft delete removed zone inventory
            |--------------------------------------------------------------------------
            */

                ZoneInventory::where(
                    'product_id',
                    $product->id
                )
                    ->whereNull(
                        'product_variant_id'
                    )
                    ->whereNotIn(
                        'delivery_zone_id',
                        $deliveryZoneIds
                    )
                    ->delete();
            }


            /*
        |--------------------------------------------------------------------------
        | SOFT DELETE OLD PRODUCT-LEVEL INVENTORY
        |--------------------------------------------------------------------------
        |
        | If product changed from:
        |
        | No variants
        |
        | to:
        |
        | Variants
        |
        | then old product-level inventory is no
        | longer active.
        |
        */

            if ($variants->isNotEmpty()) {

                ZoneInventory::where(
                    'product_id',
                    $product->id
                )
                    ->whereNull(
                        'product_variant_id'
                    )
                    ->delete();
            }


            /*
        |--------------------------------------------------------------------------
        | PRODUCT STOCK STATUS
        |--------------------------------------------------------------------------
        */

            $productStockStatus =
                $productTotalStock > 0
                ? 'in_stock'
                : 'out_of_stock';


            $productIsAvailable =
                $productTotalStock > 0;


            /*
        |--------------------------------------------------------------------------
        | PRODUCT MANAGE STOCK
        |--------------------------------------------------------------------------
        */

            $productManageStock =
                array_key_exists(
                    'manage_stock',
                    $validated
                )
                ? (bool) $validated['manage_stock']
                : (bool) $product->manage_stock;


            /*
        |--------------------------------------------------------------------------
        | UPDATE PRODUCT
        |--------------------------------------------------------------------------
        */

            $product->update([

                'name' =>
                $validated['name'],

                'slug' =>
                $slug,

                'description' =>
                $validated['description']
                    ?? null,

                /*
            |--------------------------------------------------------------------------
            | LOWEST PRICE
            |--------------------------------------------------------------------------
            */

                'price' =>
                $lowestPrice,

                'sale_price' =>
                $lowestPrice,

                /*
            |--------------------------------------------------------------------------
            | MANAGE STOCK
            |--------------------------------------------------------------------------
            */

                'manage_stock' =>
                $productManageStock,

                /*
            |--------------------------------------------------------------------------
            | TOTAL STOCK
            |--------------------------------------------------------------------------
            */

                'stock' =>
                $productTotalStock,

                'stock_status' =>
                $productStockStatus,

                'is_available' =>
                $productIsAvailable,

                /*
            |--------------------------------------------------------------------------
            | FEATURED
            |--------------------------------------------------------------------------
            */

                'is_featured' =>
                array_key_exists(
                    'is_featured',
                    $validated
                )
                    ? (bool)
                    $validated['is_featured']
                    : $product->is_featured,

                /*
            |--------------------------------------------------------------------------
            | THUMBNAIL
            |--------------------------------------------------------------------------
            */

                'thumbnail' =>
                $thumbnail,
            ]);


            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            $cuttingStyles = [];


            foreach (
                $request->input(
                    'cutting_styles',
                    []
                ) as $style
            ) {

                if (!isset($style['id'])) {
                    continue;
                }


                $cuttingStyles[$style['id']] = [

                    'extra_charge' =>
                    (float) (
                        $style['extra_charge']
                        ?? 0
                    ),
                ];
            }


            $product->cuttingStyles()->sync(
                $cuttingStyles
            );


            /*
        |--------------------------------------------------------------------------
        | GALLERY IMAGES
        |--------------------------------------------------------------------------
        */

            if ($request->hasFile('images')) {

                foreach (
                    $request->file('images') as $image
                ) {

                    $path =
                        $image->store(
                            'products',
                            'public'
                        );


                    ProductImage::create([

                        'product_id' =>
                        $product->id,

                        'image' =>
                        $path,
                    ]);
                }
            }


            /*
        |--------------------------------------------------------------------------
        | COMMIT
        |--------------------------------------------------------------------------
        */

            DB::commit();


            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        |
        | SAME RESPONSE STRUCTURE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' =>
                true,

                'message' =>
                'Product updated successfully',

                'data' =>
                $product->fresh()->load([

                    'categories',

                    'images',

                    'weightVariants',

                    'deliveryZones',

                    'cuttingStyles',

                ]),

            ], 200);
        } catch (\Throwable $e) {

            /*
        |--------------------------------------------------------------------------
        | ROLLBACK
        |--------------------------------------------------------------------------
        */

            DB::rollBack();


            return response()->json([

                'status' =>
                false,

                'message' =>
                $e->getMessage(),

                'line' =>
                $e->getLine(),

                'file' =>
                $e->getFile(),

            ], 500);
        }
    }
    // public function update(Request $request, $id)
    // {
    //     $product = Product::findOrFail($id);

    //             /*
    //         |--------------------------------------------------------------------------
    //         | VALIDATION
    //         |--------------------------------------------------------------------------
    //         */

    //             $validator = Validator::make($request->all(), [

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | PRODUCT
    //             |--------------------------------------------------------------------------
    //             */

    //                 'name' => 'required|string|max:255',

    //                 'description' => 'nullable|string',

    //                 'is_available' => 'nullable|boolean',

    //                 'is_featured' => 'nullable|boolean',

    //                 'manage_stock' => 'nullable|boolean',

    //                 'stock_status' => 'nullable|in:in_stock,out_of_stock',

    //                 'zone_stock' => 'nullable|array',

    //                 'zone_stock.*' => 'nullable',

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | CATEGORIES
    //             |--------------------------------------------------------------------------
    //             */

    //                 'category_ids' => 'nullable|array',

    //                 'category_ids.*' => 'exists:categories,id',

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | DELIVERY ZONES
    //             |--------------------------------------------------------------------------
    //             */

    //                 'delivery_zone_ids' => 'nullable|array',

    //                 'delivery_zone_ids.*' => 'exists:delivery_zones,id',

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | CUTTING STYLES
    //             |--------------------------------------------------------------------------
    //             */

    //                 'cutting_styles' => 'nullable|array',

    //                 'cutting_styles.*.id' =>
    //                 'nullable|exists:cutting_styles,id',

    //                 'cutting_styles.*.extra_charge' =>
    //                 'nullable|numeric|min:0',

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | VARIANTS
    //             |--------------------------------------------------------------------------
    //             |
    //             | Allow zero variants because your Angular page supports:
    //             | "No variants added"
    //             |
    //             */

    //                 'variants' => 'nullable|array',

    //                 'variants.*.id' =>
    //                 'nullable|integer',

    //                 'variants.*.size' =>
    //                 'nullable|string|max:255',

    //                 'variants.*.weight' =>
    //                 'nullable|string|max:100',

    //                 'variants.*.price' =>
    //                 'required|numeric|min:0',

    //                 'variants.*.stock' =>
    //                 'nullable|integer|min:0',

    //                 'variants.*.manage_stock' =>
    //                 'nullable|boolean',

    //                 'variants.*.stock_status' =>
    //                 'nullable|in:in_stock,out_of_stock',

    //                 'variants.*.is_available' =>
    //                 'nullable|boolean',

    //                 'variants.*.zone_stock' =>
    //                 'nullable|array',

    //                 'variants.*.zone_stock_status' =>
    //                 'nullable|array',

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | IMAGES
    //             |--------------------------------------------------------------------------
    //             */

    //                 'thumbnail' =>
    //                 'nullable|image|max:5120',

    //                 'images' =>
    //                 'nullable|array',

    //                 'images.*' =>
    //                 'image|max:5120',
    //             ]);


    //             /*
    //         |--------------------------------------------------------------------------
    //         | VALIDATION RESPONSE
    //         |--------------------------------------------------------------------------
    //         */

    //             if ($validator->fails()) {

    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Validation failed',
    //                     'errors' => $validator->errors(),
    //                 ], 422);
    //             }


    //             $validated = $validator->validated();


    //             /*
    //         |--------------------------------------------------------------------------
    //         | TRANSACTION
    //         |--------------------------------------------------------------------------
    //         */

    //             DB::beginTransaction();

    //             try {

    //                 /*
    //             |--------------------------------------------------------------------------
    //             | DELIVERY ZONES
    //             |--------------------------------------------------------------------------
    //             */

    //                 $deliveryZoneIds = collect(
    //                     $validated['delivery_zone_ids'] ?? []
    //                 )
    //                     ->map(fn($id) => (int) $id)
    //                     ->unique()
    //                     ->values()
    //                     ->toArray();


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | VARIANTS
    //             |--------------------------------------------------------------------------
    //             */

    //                 $variants = collect(
    //                     $validated['variants'] ?? []
    //                 );


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | HELPER
    //             |--------------------------------------------------------------------------
    //             |
    //             | Supports both formats:
    //             |
    //             | 1. zone_stock:
    //             |
    //             |    [
    //             |        5 => 10,
    //             |        6 => 20
    //             |    ]
    //             |
    //             | 2. zone_stock:
    //             |
    //             |    [
    //             |        5 => [
    //             |            'stock' => 10,
    //             |            'stock_status' => 'in_stock'
    //             |        ]
    //             |    ]
    //             |
    //             */

    //                 $getZoneStock = function (
    //                     array $zoneStock,
    //                     array $zoneStockStatus,
    //                     int $zoneId
    //                 ) {

    //                     $value = $zoneStock[$zoneId] ?? 0;

    //                     $statusFromFrontend =
    //                         $zoneStockStatus[$zoneId]
    //                         ?? null;


    //                     /*
    //                 |--------------------------------------------------------------------------
    //                 | NESTED FORMAT
    //                 |--------------------------------------------------------------------------
    //                 */

    //                     if (is_array($value)) {

    //                         $stock = (int) (
    //                             $value['stock']
    //                             ?? 0
    //                         );

    //                         $status =
    //                             $value['stock_status']
    //                             ?? $statusFromFrontend;
    //                     }

    //                     /*
    //                 |--------------------------------------------------------------------------
    //                 | FLAT FORMAT
    //                 |--------------------------------------------------------------------------
    //                 */ else {

    //                         $stock = (int) $value;

    //                         $status =
    //                             $statusFromFrontend;
    //                     }


    //                     /*
    //                 |--------------------------------------------------------------------------
    //                 | NORMALIZE
    //                 |--------------------------------------------------------------------------
    //                 */

    //                     if ($stock < 0) {
    //                         $stock = 0;
    //                     }


    //                     /*
    //                 |--------------------------------------------------------------------------
    //                 | STOCK STATUS
    //                 |--------------------------------------------------------------------------
    //                 |
    //                 | Quantity is the final source of truth.
    //                 |
    //                 | If quantity > 0:
    //                 |     in_stock
    //                 |
    //                 | If quantity = 0:
    //                 |     out_of_stock
    //                 |
    //                 */

    //                     if ($stock > 0) {

    //                         $status = 'in_stock';
    //                     } else {

    //                         $stock = 0;

    //                         $status = 'out_of_stock';
    //                     }


    //                     return [
    //                         'stock' => $stock,
    //                         'stock_status' => $status,
    //                     ];
    //                 };


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | THUMBNAIL
    //             |--------------------------------------------------------------------------
    //             */

    //                 $thumbnail = $product->thumbnail;


    //                 if ($request->hasFile('thumbnail')) {

    //                     if ($thumbnail) {

    //                         $oldThumbnail = ltrim(
    //                             str_replace(
    //                                 'storage/',
    //                                 '',
    //                                 $thumbnail
    //                             ),
    //                             '/'
    //                         );

    //                         Storage::disk('public')
    //                             ->delete($oldThumbnail);
    //                     }


    //                     $thumbnail = $request
    //                         ->file('thumbnail')
    //                         ->store(
    //                             'products',
    //                             'public'
    //                         );
    //                 }


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | SLUG
    //             |--------------------------------------------------------------------------
    //             */

    //                 $slug = $product->slug;


    //                 if ($product->name !== $validated['name']) {

    //                     $slug = $this->generateUniqueSlug(
    //                         Product::class,
    //                         $validated['name'],
    //                         $product->id
    //                     );
    //                 }


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | CATEGORY SYNC
    //             |--------------------------------------------------------------------------
    //             */

    //                 $product->categories()->sync(
    //                     $validated['category_ids'] ?? []
    //                 );


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | DELIVERY ZONE SYNC
    //             |--------------------------------------------------------------------------
    //             */

    //                 $product->deliveryZones()->sync(
    //                     $deliveryZoneIds
    //                 );


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | DELETE OLD INVENTORY
    //             |--------------------------------------------------------------------------
    //             |
    //             | Delete BOTH:
    //             |
    //             | 1. Variant inventory
    //             | 2. Product-level inventory
    //             |
    //             */

    //                 ZoneInventory::where(
    //                     'product_id',
    //                     $product->id
    //                 )->delete();


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | DELETE OLD VARIANTS
    //             |--------------------------------------------------------------------------
    //             */

    //                 ProductVariant::where(
    //                     'product_id',
    //                     $product->id
    //                 )->delete();


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | PRODUCT PRICE
    //             |--------------------------------------------------------------------------
    //             */

    //                 $lowestPrice = 0;


    //                 if ($variants->isNotEmpty()) {

    //                     $lowestVariant = $variants
    //                         ->sortBy(function ($variant) {

    //                             return (float) (
    //                                 $variant['price']
    //                                 ?? 0
    //                             );
    //                         })
    //                         ->first();


    //                     $lowestPrice = (float) (
    //                         $lowestVariant['price']
    //                         ?? 0
    //                     );
    //                 }


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | VARIANT INVENTORY
    //             |--------------------------------------------------------------------------
    //             */

    //                 $productTotalStock = 0;


    //                 if ($variants->isNotEmpty()) {

    //                     foreach ($variants as $variant) {

    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | ZONE STOCK
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         $zoneStock =
    //                             is_array(
    //                                 $variant['zone_stock']
    //                                     ?? null
    //                             )
    //                             ? $variant['zone_stock']
    //                             : [];


    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | ZONE STOCK STATUS
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         $zoneStockStatus =
    //                             is_array(
    //                                 $variant['zone_stock_status']
    //                                     ?? null
    //                             )
    //                             ? $variant['zone_stock_status']
    //                             : [];


    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | VARIANT TOTAL STOCK
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         $variantTotalStock = 0;


    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | CREATE VARIANT FIRST
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         $productVariant =
    //                             ProductVariant::create([

    //                                 'product_id' =>
    //                                 $product->id,

    //                                 'size' =>
    //                                 $variant['size']
    //                                     ?? null,

    //                                 'weight' =>
    //                                 $variant['weight']
    //                                     ?? null,

    //                                 'price' =>
    //                                 (float) (
    //                                     $variant['price']
    //                                     ?? 0
    //                                 ),

    //                                 'manage_stock' =>
    //                                 isset(
    //                                     $variant['manage_stock']
    //                                 )
    //                                     ? (bool) $variant['manage_stock']
    //                                     : true,

    //                                 /*
    //                             | Will be updated after
    //                             | calculating zone inventory.
    //                             */

    //                                 'stock' => 0,

    //                                 'stock_status' =>
    //                                 'out_of_stock',

    //                                 'is_available' =>
    //                                 false,
    //                             ]);


    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | STORE / ZONE INVENTORY
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         if (!empty($deliveryZoneIds)) {

    //                             foreach (
    //                                 $deliveryZoneIds
    //                                 as $zoneId
    //                             ) {

    //                                 $zoneData =
    //                                     $getZoneStock(
    //                                         $zoneStock,
    //                                         $zoneStockStatus,
    //                                         $zoneId
    //                                     );


    //                                 $stock =
    //                                     $zoneData['stock'];

    //                                 $stockStatus =
    //                                     $zoneData['stock_status'];


    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | TOTAL VARIANT STOCK
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         $variantTotalStock +=
    //                             $stock;


    //                         /*
    //                     |--------------------------------------------------------------------------
    //                     | SAVE ZONE INVENTORY
    //                     |--------------------------------------------------------------------------
    //                     */

    //                         ZoneInventory::create([

    //                             'delivery_zone_id' =>
    //                             $zoneId,

    //                             'product_id' =>
    //                             $product->id,

    //                             'product_variant_id' =>
    //                             $productVariant->id,

    //                             'stock' =>
    //                             $stock,

    //                             'stock_status' =>
    //                             $stockStatus,
    //                         ]);
    //                     }
    //                 }


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | VARIANT OVERALL STATUS
    //             |--------------------------------------------------------------------------
    //             */

    //                 $variantStockStatus =
    //                     $variantTotalStock > 0
    //                     ? 'in_stock'
    //                     : 'out_of_stock';


    //                 $variantAvailable =
    //                     $variantTotalStock > 0;


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | UPDATE VARIANT WITH CALCULATED STOCK
    //             |--------------------------------------------------------------------------
    //             */

    //                 $productVariant->update([

    //                     'stock' =>
    //                     $variantTotalStock,

    //                     'stock_status' =>
    //                     $variantStockStatus,

    //                     'is_available' =>
    //                     $variantAvailable,
    //                 ]);


    //                 /*
    //             |--------------------------------------------------------------------------
    //             | PRODUCT TOTAL
    //             |--------------------------------------------------------------------------
    //             */

    //                 $productTotalStock +=
    //                     $variantTotalStock;
    //             }
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | PRODUCT-LEVEL INVENTORY
    //     |--------------------------------------------------------------------------
    //     |
    //     | Used when product has NO variants.
    //     |
    //     */

    //         if ($variants->isEmpty()) {

    //             $productZoneStock =
    //                 is_array(
    //                     $validated['zone_stock']
    //                         ?? null
    //                 )
    //                 ? $validated['zone_stock']
    //                 : [];


    //             /*
    //         |--------------------------------------------------------------------------
    //         | PRODUCT ZONE STOCK STATUS
    //         |--------------------------------------------------------------------------
    //         */

    //             $productZoneStockStatus =
    //                 is_array(
    //                     $request->input(
    //                         'zone_stock_status',
    //                         []
    //                     )
    //                 )
    //                 ? $request->input(
    //                     'zone_stock_status',
    //                     []
    //                 )
    //                 : [];


    //             /*
    //         |--------------------------------------------------------------------------
    //         | CREATE PRODUCT-LEVEL INVENTORY
    //         |--------------------------------------------------------------------------
    //         */

    //             foreach (
    //                 $deliveryZoneIds
    //                 as $zoneId
    //             ) {

    //                 $zoneData =
    //                     $getZoneStock(
    //                         $productZoneStock,
    //                         $productZoneStockStatus,
    //                         $zoneId
    //                     );


    //                 $stock =
    //                     $zoneData['stock'];

    //                 $stockStatus =
    //                     $zoneData['stock_status'];


    //                 $productTotalStock +=
    //                     $stock;


    //                 ZoneInventory::create([

    //                     'delivery_zone_id' =>
    //                     $zoneId,

    //                     'product_id' =>
    //                     $product->id,

    //                     'product_variant_id' =>
    //                     null,

    //                     'stock' =>
    //                     $stock,

    //                     'stock_status' =>
    //                     $stockStatus,
    //                 ]);
    //             }
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | PRODUCT OVERALL STOCK STATUS
    //     |--------------------------------------------------------------------------
    //     */

    //         $productStockStatus =
    //             $productTotalStock > 0
    //             ? 'in_stock'
    //             : 'out_of_stock';


    //         $productIsAvailable =
    //             $productTotalStock > 0;


    //         /*
    //     |--------------------------------------------------------------------------
    //     | UPDATE PRODUCT
    //     |--------------------------------------------------------------------------
    //     */

    //         $product->update([

    //             'name' =>
    //             $validated['name'],

    //             'slug' =>
    //             $slug,

    //             'description' =>
    //             $validated['description']
    //                 ?? null,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | LOWEST VARIANT PRICE
    //         |--------------------------------------------------------------------------
    //         */

    //             'price' =>
    //             $lowestPrice,

    //             'sale_price' =>
    //             $lowestPrice,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | PRODUCT STOCK
    //         |--------------------------------------------------------------------------
    //         |
    //         | Automatically calculated.
    //         |
    //         */

    //             'stock' =>
    //             $productTotalStock,

    //             'stock_status' =>
    //             $productStockStatus,

    //             'is_available' =>
    //             $productIsAvailable,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | FEATURED
    //         |--------------------------------------------------------------------------
    //         */

    //             'is_featured' =>
    //             array_key_exists(
    //                 'is_featured',
    //                 $validated
    //             )
    //                 ? (bool) $validated['is_featured']
    //                 : $product->is_featured,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | THUMBNAIL
    //         |--------------------------------------------------------------------------
    //         */

    //             'thumbnail' =>
    //             $thumbnail,
    //         ]);


    //         /*
    //     |--------------------------------------------------------------------------
    //     | CUTTING STYLES
    //     |--------------------------------------------------------------------------
    //     */

    //         $cuttingStyles = [];


    //         foreach (
    //             $request->input(
    //                 'cutting_styles',
    //                 []
    //             ) as $style
    //         ) {

    //             if (!isset($style['id'])) {
    //                 continue;
    //             }


    //             $cuttingStyles[$style['id']] = [

    //                 'extra_charge' =>
    //                 (float) (
    //                     $style['extra_charge']
    //                     ?? 0
    //                 ),
    //             ];
    //         }


    //         $product->cuttingStyles()->sync(
    //             $cuttingStyles
    //         );


    //         /*
    //     |--------------------------------------------------------------------------
    //     | GALLERY IMAGES
    //     |--------------------------------------------------------------------------
    //     */

    //         if ($request->hasFile('images')) {

    //             foreach (
    //                 $request->file('images')
    //                 as $image
    //             ) {

    //                 $path = $image->store(
    //                     'products',
    //                     'public'
    //                 );


    //                 ProductImage::create([

    //                     'product_id' =>
    //                     $product->id,

    //                     'image' =>
    //                     $path,
    //                 ]);
    //             }
    //         }


    //         /*
    //     |--------------------------------------------------------------------------
    //     | COMMIT
    //     |--------------------------------------------------------------------------
    //     */

    //         DB::commit();


    //         /*
    //     |--------------------------------------------------------------------------
    //     | RESPONSE
    //     |--------------------------------------------------------------------------
    //     */

    //         return response()->json([

    //             'status' =>
    //             true,

    //             'message' =>
    //             'Product updated successfully',

    //             'data' =>
    //             $product->fresh()->load([

    //                 'categories',

    //                 'images',

    //                 'weightVariants',

    //                 'deliveryZones',

    //                 'cuttingStyles',

    //             ]),

    //         ], 200);
    //     } catch (\Throwable $e) {

    //         DB::rollBack();


    //         return response()->json([

    //             'status' =>
    //             false,

    //             'message' =>
    //             $e->getMessage(),

    //             'line' =>
    //             $e->getLine(),

    //             'file' =>
    //             $e->getFile(),

    //         ], 500);
    //     }
    // }

    /*
    |--------------------------------------------------------------------------
    | UNIQUE SLUG
    |--------------------------------------------------------------------------
    */



    public function changeZoneStock(Request $request)
    {
        $validated = $request->validate([
            'product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'product_variant_id' => [
                'nullable',
                'integer',
                'exists:product_variants,id',
            ],

            'delivery_zone_id' => [
                'required',
                'integer',
                'exists:delivery_zones,id',
            ],

            'stock' => [
                'required',
                'integer',
                'min:0',
            ],
        ]);

        try {

            return DB::transaction(function () use ($validated) {

                $product = Product::findOrFail(
                    $validated['product_id']
                );

                $variantId = $validated['product_variant_id'] ?? null;

                /*
            |--------------------------------------------------------------------------
            | Validate variant belongs to product
            |--------------------------------------------------------------------------
            */

                if ($variantId !== null) {

                    $variant = ProductVariant::where('id', $variantId)
                        ->where('product_id', $product->id)
                        ->first();

                    if (!$variant) {
                        return response()->json([
                            'success' => false,
                            'message' =>
                            'The selected variant does not belong to this product.',
                        ], 422);
                    }
                }

                /*
            |--------------------------------------------------------------------------
            | Validate product belongs to delivery zone
            |--------------------------------------------------------------------------
            */

                $zoneExists = $product->deliveryZones()
                    ->where(
                        'delivery_zones.id',
                        $validated['delivery_zone_id']
                    )
                    ->exists();

                if (!$zoneExists) {

                    return response()->json([
                        'success' => false,
                        'message' =>
                        'This product is not assigned to the selected delivery zone.',
                    ], 422);
                }

                /*
            |--------------------------------------------------------------------------
            | Determine stock status
            |--------------------------------------------------------------------------
            */

                $stock = (int) $validated['stock'];

                $stockStatus = $stock > 0
                    ? 'in_stock'
                    : 'out_of_stock';


                /*
|--------------------------------------------------------------------------
| Find zone inventory
|--------------------------------------------------------------------------
*/

                $inventory = ZoneInventory::where(
                    'product_id',
                    $product->id
                )
                    ->where(
                        'delivery_zone_id',
                        $validated['delivery_zone_id']
                    )
                    ->when(
                        $variantId !== null,
                        function ($query) use ($variantId) {
                            $query->where('product_variant_id', $variantId);
                        },
                        function ($query) {
                            $query->whereNull('product_variant_id');
                        }
                    )
                    ->lockForUpdate()
                    ->first();

                /*
|--------------------------------------------------------------------------
| Capture previous stock
|--------------------------------------------------------------------------
*/

                $previousStock = $inventory
                    ? (int) $inventory->stock
                    : 0;

                /*
|--------------------------------------------------------------------------
| Create / Update zone inventory
|--------------------------------------------------------------------------
*/

                if ($inventory) {
                    $inventory->update([
                        'stock' => $stock,
                        'stock_status' => $stockStatus,
                    ]);
                } else {
                    $inventory = ZoneInventory::create([
                        'product_id' => $product->id,
                        'product_variant_id' => $variantId,
                        'delivery_zone_id' => $validated['delivery_zone_id'],
                        'stock' => $stock,
                        'stock_status' => $stockStatus,
                    ]);
                }

                /*
|--------------------------------------------------------------------------
| Log inventory change
|--------------------------------------------------------------------------
*/

                $this->logInventoryChange(
                    (int) $validated['delivery_zone_id'],
                    (int) $product->id,
                    $variantId !== null ? (int) $variantId : null,
                    $previousStock,
                    $stock,
                    'admin_adjustment',
                    null,
                    'Stock updated through changeZoneStock'
                );


                /*
            |--------------------------------------------------------------------------
            | Update variant's own stock status
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            | Do not update variant stock quantity here.
            |
            | ZoneInventory is the source of truth for zone stock.
            | Variant status is calculated from all zones.
            |--------------------------------------------------------------------------
            */

                $variantTotalStock = null;
                $variantStockStatus = null;

                if ($variantId !== null) {

                    $variantTotalStock = (int) ZoneInventory::where(
                        'product_variant_id',
                        $variantId
                    )->sum('stock');

                    $variantStockStatus = $variantTotalStock > 0
                        ? 'in_stock'
                        : 'out_of_stock';
                }

                /*
            |--------------------------------------------------------------------------
            | Product total stock
            |--------------------------------------------------------------------------
            */

                $productTotalStock = (int) ZoneInventory::where(
                    'product_id',
                    $product->id
                )->sum('stock');

                /*
            |--------------------------------------------------------------------------
            | Reload inventory
            |--------------------------------------------------------------------------
            */

                $inventory->refresh();
                $inventory->load([
                    'zone',
                    'variant',
                ]);

                /*
            |--------------------------------------------------------------------------
            | Response
            |--------------------------------------------------------------------------
            */

                return response()->json([
                    'success' => true,

                    'message' =>
                    'Zone stock updated successfully.',

                    'data' => [

                        'inventory' => $inventory,

                        'product_id' =>
                        $product->id,

                        'product_variant_id' =>
                        $variantId,

                        'delivery_zone_id' =>
                        $validated['delivery_zone_id'],

                        'stock' =>
                        (int) $inventory->stock,

                        'stock_status' =>
                        $inventory->stock_status,

                        'variant_total_stock' =>
                        $variantTotalStock,

                        'variant_stock_status' =>
                        $variantStockStatus,

                        'product_total_stock' =>
                        $productTotalStock,
                    ],
                ]);
            });
        } catch (\Throwable $e) {

            \Log::error(
                'Change zone stock failed',
                [
                    'request' => $request->all(),
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]
            );

            return response()->json([
                'success' => false,
                'message' =>
                'Unable to update zone stock.',
                'error' =>
                config('app.debug')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }



    private function generateUniqueSlug(
        string $model,
        string $name,
        ?int $ignoreId = null
    ): string {

        $baseSlug = Str::slug($name);

        if ($baseSlug === '') {
            $baseSlug = 'product';
        }

        $slug = $baseSlug;
        $counter = 1;

        while (true) {

            $query = DB::table('products')
                ->where('slug', $slug);

            if ($ignoreId !== null) {
                $query->where('id', '!=', $ignoreId);
            }

            if (!$query->exists()) {
                break;
            }

            $slug = $baseSlug . '-' . $counter;

            $counter++;
        }

        return $slug;
    }
    /*
    |--------------------------------------------------------------------------
    | SHOW
    |--------------------------------------------------------------------------
    */

    public function show($id)
    {
        $product = Product::with([
            'categories',
            'images',
            'weightVariants',
            'deliveryZones',
            'cuttingStyles'
        ])->findOrFail($id);

        $this->setProductBaseValues($product);

        return response()->json([
            'status' => true,
            'data' => $product
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | EDIT DATA
    |--------------------------------------------------------------------------
    */

    public function geteditdata($id)
    {
        $product = Product::with([
            'categories',
            'images',
            'weightVariants',
            'deliveryZones',
            'cuttingStyles'
        ])->findOrFail($id);

        /*
        |--------------------------------------------------------------------------
        | THUMBNAIL
        |--------------------------------------------------------------------------
        */

        $product->thumbnail = $product->thumbnail
            ? asset(
                'storage/' .
                    ltrim(
                        str_replace(
                            'storage/',
                            '',
                            $product->thumbnail
                        ),
                        '/'
                    )
            )
            : null;

        /*
        |--------------------------------------------------------------------------
        | GALLERY
        |--------------------------------------------------------------------------
        */

        $product->images->transform(
            function ($image) {

                $image->image_url = $image->image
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

                return $image;
            }
        );

        /*
        |--------------------------------------------------------------------------
        | CATEGORY IMAGE
        |--------------------------------------------------------------------------
        */

        $product->categories->transform(
            function ($category) {

                $category->image_url =
                    $category->image
                    ? asset(
                        'storage/' .
                            ltrim(
                                str_replace(
                                    'storage/',
                                    '',
                                    $category->image
                                ),
                                '/'
                            )
                    )
                    : null;

                return $category;
            }
        );

        /*
        |--------------------------------------------------------------------------
        | VARIANT INVENTORY
        |--------------------------------------------------------------------------
        */

        $product->weightVariants->transform(
            function ($variant) {

                $variant->zone_stock =
                    ZoneInventory::where(
                        'product_variant_id',
                        $variant->id
                    )
                    ->pluck(
                        'stock',
                        'delivery_zone_id'
                    );

                $variant->total_zone_stock =
                    ZoneInventory::where(
                        'product_variant_id',
                        $variant->id
                    )->sum('stock');

                return $variant;
            }
        );

        /*
        |--------------------------------------------------------------------------
        | BASE VALUES
        |--------------------------------------------------------------------------
        */

        $this->setProductBaseValues($product);

        return response()->json([
            'status' => true,
            'data' => $product
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | SET PRODUCT BASE VALUES FROM LOWEST VARIANT
    |--------------------------------------------------------------------------
    */
    public function updateVariantStockStatus(
        Request $request,
        $id
    ) {
        $validated = $request->validate([
            'delivery_zone_id' => [
                'required',
                'exists:delivery_zones,id'
            ],

            'stock_status' => [
                'required',
                'in:in_stock,out_of_stock'
            ],
        ]);

        try {

            return DB::transaction(function () use (
                $validated,
                $id
            ) {

                $variant = ProductVariant::findOrFail($id);

                /*
            |--------------------------------------------------------------------------
            | SELECTED STORE / ZONE
            |--------------------------------------------------------------------------
            */

                $inventory = ZoneInventory::where(
                    'product_variant_id',
                    $variant->id
                )
                    ->where(
                        'delivery_zone_id',
                        $validated['delivery_zone_id']
                    )
                    ->firstOrFail();


                /*
            |--------------------------------------------------------------------------
            | UPDATE ONLY SELECTED STORE
            |--------------------------------------------------------------------------
            */

                if ($validated['stock_status'] === 'out_of_stock') {

                    $inventory->update([
                        'stock' => 0,
                        'stock_status' => 'out_of_stock',
                    ]);
                } else {

                    /*
                |--------------------------------------------------------------
                | IN STOCK
                |--------------------------------------------------------------
                |
                | Do not automatically add stock.
                | If existing stock is greater than 0, mark in stock.
                |
                */

                    $inventory->update([
                        'stock_status' => $inventory->stock > 0
                            ? 'in_stock'
                            : 'out_of_stock',
                    ]);
                }


                /*
            |--------------------------------------------------------------------------
            | RECALCULATE VARIANT TOTAL STOCK
            |--------------------------------------------------------------------------
            |
            | Variant stock is the total of all stores.
            |
            */

                $totalStock = ZoneInventory::where(
                    'product_variant_id',
                    $variant->id
                )->sum('stock');

                $totalStock = (int) $totalStock;


                /*
            |--------------------------------------------------------------------------
            | VARIANT STATUS
            |--------------------------------------------------------------------------
            |
            | Variant is in stock if at least one store has stock.
            |
            */

                $variant->update([
                    'stock' => $totalStock,

                    'stock_status' => $totalStock > 0
                        ? 'in_stock'
                        : 'out_of_stock',
                ]);


                /*
            |--------------------------------------------------------------------------
            | RELOAD
            |--------------------------------------------------------------------------
            */

                $variant->load([
                    'inventories.zone'
                ]);


                return response()->json([

                    'success' => true,

                    'message' =>
                    'Stock status updated successfully.',

                    'data' => [

                        'variant' => $variant,

                        'stock' => (int) $variant->stock,

                        'stock_status' =>
                        $variant->stock_status,

                        'inventory' => $inventory,
                    ],
                ]);
            });
        } catch (\Throwable $e) {

            \Log::error(
                'Variant stock status update failed',
                [
                    'variant_id' => $id,
                    'delivery_zone_id' =>
                    $request->delivery_zone_id,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]
            );

            return response()->json([

                'success' => false,

                'message' =>
                'Unable to update stock status.',

                'error' =>
                config('app.debug')
                    ? $e->getMessage()
                    : null,

            ], 500);
        }
    }
    //    public function updateVariant(Request $request, $id)
    // {
    //     $validated = $request->validate([
    //         'price' => 'required|numeric|min:0',
    //         'manage_stock' => 'required|boolean',
    //         'stock_status' => 'required|in:in_stock,out_of_stock',
    //         'weight' => 'nullable|string|max:100',
    //         'size' => 'nullable|string|max:100',
    //         'is_available' => 'required|boolean',

    //         /*
    //         |--------------------------------------------------------------------------
    //         | STORE / DELIVERY ZONE
    //         |--------------------------------------------------------------------------
    //         */
    //         'delivery_zone_id' => 'required|exists:delivery_zones,id',
    //     ]);

    //     return DB::transaction(function () use ($validated, $id) {

    //         /*
    //         |--------------------------------------------------------------------------
    //         | FIND VARIANT
    //         |--------------------------------------------------------------------------
    //         */

    //         $variant = ProductVariant::findOrFail($id);


    //         /*
    //         |--------------------------------------------------------------------------
    //         | UPDATE VARIANT BASIC DETAILS
    //         |--------------------------------------------------------------------------
    //         */

    //         $variant->update([
    //             'price' => $validated['price'],

    //             'manage_stock' =>
    //                 $validated['manage_stock'],

    //             'weight' =>
    //                 $validated['weight'] ?? null,

    //             'size' =>
    //                 $validated['size'] ?? null,

    //             'is_available' =>
    //                 $validated['is_available'],
    //         ]);


    //         /*
    //         |--------------------------------------------------------------------------
    //         | FIND SELECTED STORE INVENTORY
    //         |--------------------------------------------------------------------------
    //         |
    //         | IMPORTANT:
    //         | Only the selected delivery zone/store is modified.
    //         |
    //         */

    //         $inventory = ZoneInventory::where(
    //             'product_variant_id',
    //             $variant->id
    //         )
    //             ->where(
    //                 'delivery_zone_id',
    //                 $validated['delivery_zone_id']
    //             )
    //             ->first();


    //         /*
    //         |--------------------------------------------------------------------------
    //         | CREATE INVENTORY IF IT DOES NOT EXIST
    //         |--------------------------------------------------------------------------
    //         */

    //         if (!$inventory) {

    //             $inventory = ZoneInventory::create([
    //                 'delivery_zone_id' =>
    //                     $validated['delivery_zone_id'],

    //                 'product_id' =>
    //                     $variant->product_id,

    //                 'product_variant_id' =>
    //                     $variant->id,

    //                 'stock' => 0,

    //                 'stock_status' =>
    //                     'out_of_stock',
    //             ]);
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | STOCK MANAGEMENT
    //         |--------------------------------------------------------------------------
    //         */

    //         if ($validated['manage_stock']) {

    //             /*
    //             |--------------------------------------------------------------------------
    //             | OUT OF STOCK
    //             |--------------------------------------------------------------------------
    //             |
    //             | Only selected store becomes out of stock.
    //             |
    //             */

    //             if (
    //                 $validated['stock_status'] ===
    //                 'out_of_stock'
    //             ) {

    //                 $inventory->update([
    //                     'stock' => 0,

    //                     'stock_status' =>
    //                         'out_of_stock',
    //                 ]);
    //             }


    //             /*
    //             |--------------------------------------------------------------------------
    //             | IN STOCK
    //             |--------------------------------------------------------------------------
    //             |
    //             | Do NOT automatically add stock.
    //             |
    //             | If this store already has quantity > 0,
    //             | mark it as in_stock.
    //             |
    //             | If quantity is 0, keep it out_of_stock.
    //             |
    //             */

    //             else {

    //                 $inventory->update([
    //                     'stock_status' =>
    //                         ((int) $inventory->stock > 0)
    //                             ? 'in_stock'
    //                             : 'out_of_stock',
    //                 ]);
    //             }
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | RECALCULATE TOTAL VARIANT STOCK
    //         |--------------------------------------------------------------------------
    //         |
    //         | ProductVariant stock = total stock from ALL stores.
    //         |
    //         */

    //         if ($validated['manage_stock']) {

    //             $totalStock = ZoneInventory::where(
    //                 'product_variant_id',
    //                 $variant->id
    //             )->sum('stock');

    //             $totalStock = (int) $totalStock;


    //             /*
    //             |--------------------------------------------------------------------------
    //             | VARIANT STATUS
    //             |--------------------------------------------------------------------------
    //             |
    //             | If at least one store has stock:
    //             |
    //             |     variant = in_stock
    //             |
    //             | If every store has zero stock:
    //             |
    //             |     variant = out_of_stock
    //             |
    //             */

    //             $variant->update([
    //                 'stock' =>
    //                     $totalStock,

    //                 'stock_status' =>
    //                     $totalStock > 0
    //                         ? 'in_stock'
    //                         : 'out_of_stock',
    //             ]);
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | STOCK MANAGEMENT DISABLED
    //         |--------------------------------------------------------------------------
    //         */

    //         else {

    //             $variant->update([
    //                 'stock_status' =>
    //                     'in_stock',
    //             ]);
    //         }


    //         /*
    //         |--------------------------------------------------------------------------
    //         | LOAD INVENTORIES
    //         |--------------------------------------------------------------------------
    //         */

    //         $variant->load([
    //             'inventories.zone'
    //         ]);


    //         /*
    //         |--------------------------------------------------------------------------
    //         | RESPONSE
    //         |--------------------------------------------------------------------------
    //         */

    //         return response()->json([

    //             'success' => true,

    //             'message' =>
    //                 'Variant updated successfully.',

    //             'data' => $variant,

    //         ]);
    //     });
    // }
    public function updateVariant(Request $request, $id)
    {
        $validated = $request->validate([
            'price' => 'required|numeric|min:0',
            'manage_stock' => 'required|boolean',
            'stock_status' => 'required|in:in_stock,out_of_stock',
            'weight' => 'nullable|string|max:100',
            'size' => 'nullable|string|max:100',
            'is_available' => 'required|boolean',
        ]);

        return DB::transaction(function () use ($validated, $id) {

            /*
        |--------------------------------------------------------------------------
        | FIND VARIANT
        |--------------------------------------------------------------------------
        */

            $variant = ProductVariant::findOrFail($id);


            /*
        |--------------------------------------------------------------------------
        | UPDATE BASIC DETAILS ONLY
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        | Delivery-zone inventory is NOT modified here.
        |
        | Zone stock is handled separately through:
        |
        | POST /admin/products/change-zone-stock
        |
        */

            $variant->update([
                'price' => $validated['price'],

                'manage_stock' =>
                $validated['manage_stock'],

                'weight' =>
                $validated['weight'] ?? null,

                'size' =>
                $validated['size'] ?? null,

                'is_available' =>
                $validated['is_available'],
            ]);


            /*
        |--------------------------------------------------------------------------
        | RECALCULATE TOTAL STOCK
        |--------------------------------------------------------------------------
        |
        | Total stock comes from ALL delivery zones.
        |
        */

            if ($validated['manage_stock']) {

                $totalStock = ZoneInventory::where(
                    'product_variant_id',
                    $variant->id
                )->sum('stock');

                $totalStock = (int) $totalStock;


                /*
            |--------------------------------------------------------------------------
            | VARIANT STOCK STATUS
            |--------------------------------------------------------------------------
            */

                $variant->update([
                    'stock' => $totalStock,

                    'stock_status' =>
                    $totalStock > 0
                        ? 'in_stock'
                        : 'out_of_stock',

                    /*
                | Availability follows total stock.
                */
                    'is_available' =>
                    $totalStock > 0,
                ]);
            } else {

                /*
            |--------------------------------------------------------------------------
            | STOCK MANAGEMENT DISABLED
            |--------------------------------------------------------------------------
            |
            | When stock is not tracked, variant is considered available.
            |
            */

                $variant->update([
                    'stock_status' => 'in_stock',
                ]);
            }


            /*
        |--------------------------------------------------------------------------
        | LOAD INVENTORIES
        |--------------------------------------------------------------------------
        */

            $variant->load([
                'inventories.zone'
            ]);


            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'success' => true,

                'message' =>
                'Variant updated successfully.',

                'data' =>
                $variant,

            ]);
        });
    }
    private function setProductBaseValues(Product $product)
    {
        $variants = $product->weightVariants;

        if ($variants->isEmpty()) {
            return $product;
        }

        $lowestVariant = $variants
            ->sortBy('price')
            ->first();

        $product->price =
            (float) $lowestVariant->price;

        $product->price =
            $lowestVariant->price !== null
            ? (float) $lowestVariant->price
            : null;

        $product->weight =
            $lowestVariant->weight;

        $product->lowest_price =
            (float) $variants->min('price');

        $salePrices = $variants
            ->whereNotNull('price')
            ->where('price', '>', 0)
            ->pluck('price');

        $product->lowest_price =
            $salePrices->isNotEmpty()
            ? (float) $salePrices->min()
            : null;

        $product->total_stock =
            $variants->sum(function ($variant) {
                return (int) $variant->stock;
            });

        return $product;
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE THUMBNAIL
    |--------------------------------------------------------------------------
    */

    public function deleteThumbnail(Product $product)
    {
        try {

            if ($product->thumbnail) {

                Storage::disk('public')->delete(
                    ltrim(
                        str_replace(
                            'storage/',
                            '',
                            $product->thumbnail
                        ),
                        '/'
                    )
                );

                $product->update([
                    'thumbnail' => null
                ]);
            }

            return response()->json([
                'status' => true,
                'message' =>
                'Thumbnail deleted successfully.'
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE GALLERY IMAGE
    |--------------------------------------------------------------------------
    */

    public function deleteGalleryImage(ProductImage $image)
    {
        try {

            if ($image->image) {

                Storage::disk('public')->delete(
                    ltrim(
                        str_replace(
                            'storage/',
                            '',
                            $image->image
                        ),
                        '/'
                    )
                );
            }

            $image->delete();

            return response()->json([
                'status' => true,
                'message' =>
                'Image deleted successfully.'
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE PRODUCT
    |--------------------------------------------------------------------------
    */

    public function destroy($id)
    {
        /*
    |--------------------------------------------------------------------------
    | Find product
    |--------------------------------------------------------------------------
    */

        $product = Product::findOrFail($id);

        DB::beginTransaction();

        try {

            /*
        |--------------------------------------------------------------------------
        | Get product variant IDs
        |--------------------------------------------------------------------------
        */

            $variantIds = ProductVariant::where(
                'product_id',
                $product->id
            )->pluck('id');


            /*
        |--------------------------------------------------------------------------
        | Soft delete zone inventories
        |--------------------------------------------------------------------------
        |
        | Delete ALL inventory belonging to this product.
        |
        | This includes:
        |
        | 1. Variant products
        | 2. Products without variants
        |
        */

            ZoneInventory::where(
                'product_id',
                $product->id
            )->delete();


            /*
        |--------------------------------------------------------------------------
        | Soft delete product variants
        |--------------------------------------------------------------------------
        */

            if ($variantIds->isNotEmpty()) {

                ProductVariant::whereIn(
                    'id',
                    $variantIds
                )->delete();
            }


            /*
        |--------------------------------------------------------------------------
        | Soft delete product
        |--------------------------------------------------------------------------
        */

            $product->delete();


            /*
        |--------------------------------------------------------------------------
        | Commit transaction
        |--------------------------------------------------------------------------
        */

            DB::commit();


            /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

            return response()->json([
                'status' => true,
                'message' => 'Product deleted successfully'
            ]);
        } catch (\Throwable $e) {

            /*
        |--------------------------------------------------------------------------
        | Rollback
        |--------------------------------------------------------------------------
        */

            DB::rollBack();


            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PRODUCT ACTIVE STATUS
    |--------------------------------------------------------------------------
    */

    public function changeStatus(Request $request)
    {
        $request->validate([
            'id' =>
            'required|exists:products,id',

            'status' =>
            'required|boolean'
        ]);

        $product = Product::findOrFail(
            $request->id
        );

        $product->update([
            'is_available' =>
            $request->boolean('status')
        ]);

        return response()->json([
            'status' => true,
            'message' =>
            'Status updated successfully'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE PRODUCT STOCK STATUS
    |--------------------------------------------------------------------------
    */

    public function changeStockStatus(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:products,id',
            'stock_status' => 'required|in:in_stock,out_of_stock',
        ]);

        ProductVariant::where('product_id', $request->id)->update([
            'stock_status' => $request->stock_status,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Product stock status updated successfully',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE PRODUCT INVENTORY TRACKING
    |--------------------------------------------------------------------------
    */

    public function changeManageStock(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:products,id',
            'manage_stock' => 'required|boolean',
        ]);

        ProductVariant::where('id', $request->id)->update([
            'manage_stock' => $request->boolean('manage_stock'),
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Product inventory setting updated successfully',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE VARIANT STOCK STATUS
    |--------------------------------------------------------------------------
    */

    public function changeVariantStockStatus(Request $request)
    {
        $validated = $request->validate([
            'id' => 'required|integer|exists:product_variants,id',
            'stock_status' => 'required|in:in_stock,out_of_stock',
        ]);

        $variant = ProductVariant::findOrFail($validated['id']);
        $variant->update([
            'stock_status' => $validated['stock_status'],
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Variant stock status updated successfully',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE VARIANT MANAGE STOCK
    |--------------------------------------------------------------------------
    */

    public function changeVariantManageStock(
        Request $request
    ) {
        $request->validate([
            'id' =>
            'required|exists:product_variants,id',

            'manage_stock' =>
            'required|boolean'
        ]);

        $variant = ProductVariant::findOrFail(
            $request->id
        );

        $variant->update([
            'manage_stock' =>
            $request->boolean('manage_stock')
        ]);

        return response()->json([
            'status' => true,
            'message' =>
            'Variant inventory setting updated successfully'
        ]);
    }

    public function changeVariantAvailability(Request $request)
    {
        $validated = $request->validate([
            'id' => 'required|integer|exists:product_variants,id',
            'is_available' => 'required|boolean',
        ]);

        $variant = ProductVariant::findOrFail($validated['id']);
        $variant->update([
            'is_available' => (bool) $validated['is_available'],
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Variant availability updated successfully',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CHANGE VARIANT STOCK
    |--------------------------------------------------------------------------
    */

    public function changeVariantStock(Request $request)
    {
        $validated = $request->validate([
            'id' => 'required|integer|exists:product_variants,id',
            'stock' => 'required|integer|min:0',
        ]);

        $stock = (int) $validated['stock'];
        $variant = ProductVariant::findOrFail($validated['id']);
        $variant->update([
            'stock' => $stock,
            'stock_status' => $stock > 0 ? 'in_stock' : 'out_of_stock',
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Variant stock updated successfully',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | MOBILE - PRODUCTS
    |--------------------------------------------------------------------------
    */
    public function products(Request $request)
    {
        $request->validate([
            'latitude'       => 'required|numeric',
            'longitude'      => 'required|numeric',
            'availability'   => 'nullable|in:in_stock,out_of_stock',
            'sort_by'        => 'nullable|string',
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

        if (!$availability['success']) {

            return response()->json([
                'success'           => true,
                'delivery_available' => false,
                'message'           => $availability['message'],
                'available_slots'   => $availability['slots'] ?? [],
                'count'             => 0,
                'data'              => []
            ]);
        }

        $availableZoneIds = $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {

            return response()->json([
                'success' => true,
                'message' => 'No products available for your location.',
                'count'   => 0,
                'data'    => []
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | AVAILABILITY VALUE
    |--------------------------------------------------------------------------
    */

        $stockAvailability = $request->availability;

        /*
    |--------------------------------------------------------------------------
    | BASE QUERY
    |--------------------------------------------------------------------------
    */

        $query = Product::query()
            ->with([
                'categories'
            ])
            ->withSum(
                'orderItems as sold_quantity',
                'quantity'
            )

            /*
        |--------------------------------------------------------------------------
        | PRODUCT MUST BELONG TO AVAILABLE DELIVERY ZONE
        |--------------------------------------------------------------------------
        */
            ->whereHas(
                'deliveryZones',
                function ($q) use ($availableZoneIds) {

                    $q->whereIn(
                        'delivery_zones.id',
                        $availableZoneIds
                    );
                }
            );

        /*
    |--------------------------------------------------------------------------
    | AVAILABILITY FILTER
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    |
    | We check zone_inventory, NOT product_variants.stock_status.
    |
    */

        if ($stockAvailability) {

            $query->whereHas(
                'weightVariants',
                function ($variantQuery) use (
                    $availableZoneIds,
                    $stockAvailability
                ) {

                    $variantQuery->whereHas(
                        'inventories',
                        function ($inventoryQuery) use (
                            $availableZoneIds,
                            $stockAvailability
                        ) {

                            $inventoryQuery
                                ->whereIn(
                                    'delivery_zone_id',
                                    $availableZoneIds
                                )
                                ->where(
                                    'stock_status',
                                    $stockAvailability
                                );
                        }
                    );
                }
            );

            /*
        |--------------------------------------------------------------------------
        | LOAD ONLY VARIANTS MATCHING ZONE INVENTORY STATUS
        |--------------------------------------------------------------------------
        */

            $query->with([
                'weightVariants' => function ($variantQuery) use (
                    $availableZoneIds,
                    $stockAvailability
                ) {

                    $variantQuery->whereHas(
                        'inventories',
                        function ($inventoryQuery) use (
                            $availableZoneIds,
                            $stockAvailability
                        ) {

                            $inventoryQuery
                                ->whereIn(
                                    'delivery_zone_id',
                                    $availableZoneIds
                                )
                                ->where(
                                    'stock_status',
                                    $stockAvailability
                                );
                        }
                    );

                    /*
                |--------------------------------------------------------------------------
                | Load matching zone inventory
                |--------------------------------------------------------------------------
                */

                    $variantQuery->with([
                        'inventories' => function ($inventoryQuery) use (
                            $availableZoneIds,
                            $stockAvailability
                        ) {

                            $inventoryQuery
                                ->whereIn(
                                    'delivery_zone_id',
                                    $availableZoneIds
                                )
                                ->where(
                                    'stock_status',
                                    $stockAvailability
                                );
                        }
                    ]);
                },

                'categories'
            ]);
        } else {

            /*
        |--------------------------------------------------------------------------
        | NO AVAILABILITY FILTER
        |--------------------------------------------------------------------------
        |
        | Return ALL variants.
        |
        */

            $query->with([
                'weightVariants' => function ($variantQuery) use (
                    $availableZoneIds
                ) {

                    /*
                |--------------------------------------------------------------------------
                | Load zone inventory for the user's zone
                |--------------------------------------------------------------------------
                */

                    $variantQuery->with([
                        'inventories' => function ($inventoryQuery) use (
                            $availableZoneIds
                        ) {

                            $inventoryQuery->whereIn(
                                'delivery_zone_id',
                                $availableZoneIds
                            );
                        }
                    ]);
                },

                'categories'
            ]);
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
                        function ($category) use ($search) {

                            $category->where(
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
    | CATEGORY
    |--------------------------------------------------------------------------
    */
        if ($request->filled('category') && $request->category != 'all') {
            $category_id = Category::where('slug', $request->category)->value('id');
            $query->whereHas(
                'categories',
                function ($q) use ($category_id) {

                    $q->where(
                        'categories.id',
                        $category_id
                    );
                }
            );
        }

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
| When no availability filter is selected:
| 1. Products having at least one IN STOCK variant come first
| 2. OUT OF STOCK products come after
|
| When availability=in_stock/out_of_stock is selected,
| this priority is not applied.
|
*/

        if (!$stockAvailability) {

            $query->orderByRaw(
                'CASE
            WHEN EXISTS (
                SELECT 1
                FROM product_variants pv
                INNER JOIN zone_inventory zi
                    ON zi.product_variant_id = pv.id
                WHERE pv.product_id = products.id
                AND pv.deleted_at IS NULL
                AND zi.delivery_zone_id IN (' . $availableZoneIds->implode(',') . ')
                AND zi.stock_status = "in_stock"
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
                        SELECT MIN(price)
                        FROM product_variants
                        WHERE product_variants.product_id = products.id
                        AND product_variants.deleted_at IS NULL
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
                        SELECT MAX(price)
                        FROM product_variants
                        WHERE product_variants.product_id = products.id
                        AND product_variants.deleted_at IS NULL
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
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        $data = $products->map(
            function ($product) use ($availableZoneIds) {

                return $this->mobileProductData(
                    $product,
                    $availableZoneIds
                );
            }
        );

        return response()->json([
            'success' => true,
            'message' => 'Products fetched successfully',
            'count'   => $data->count(),
            'data'    => $data
        ]);
    }
    public function products3(Request $request)
    {
        $request->validate([
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $availability = app(DeliveryAvailabilityService::class)
            ->check(
                $request->latitude,
                $request->longitude
            );

        if (!$availability['success']) {

            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' => $availability['message'],
                'available_slots' => $availability['slots'] ?? [],
                'count' => 0,
                'data' => []
            ]);
        }

        $availableZoneIds = $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {

            return response()->json([
                'success' => true,
                'message' => 'No products available for your location.',
                'count' => 0,
                'data' => []
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | BASE QUERY
    |--------------------------------------------------------------------------
    */

        $query = Product::with([
            'categories',
            'weightVariants'
        ])
            ->withSum(
                'orderItems as sold_quantity',
                'quantity'
            )

            /*
    |--------------------------------------------------------------------------
    | DELIVERY ZONE
    |--------------------------------------------------------------------------
    */
            ->whereHas(
                'deliveryZones',
                function ($q) use ($availableZoneIds) {
                    $q->whereIn(
                        'delivery_zones.id',
                        $availableZoneIds
                    );
                }
            );

        /*
|--------------------------------------------------------------------------
| AVAILABILITY FILTER
|--------------------------------------------------------------------------
|
| Check stock status from zone_inventory for the user's available zones.
|
*/
        if ($request->filled('availability')) {

            if (in_array(
                $request->availability,
                ['in_stock', 'out_of_stock']
            )) {

                $query->whereHas(
                    'weightVariants',
                    function ($variantQuery) use (
                        $availableZoneIds,
                        $request
                    ) {

                        $variantQuery->whereHas(
                            'inventories',
                            function ($inventoryQuery) use (
                                $availableZoneIds,
                                $request
                            ) {

                                $inventoryQuery
                                    ->whereIn(
                                        'delivery_zone_id',
                                        $availableZoneIds
                                    )
                                    ->where(
                                        'stock_status',
                                        $request->availability
                                    );
                            }
                        );
                    }
                );
            }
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
                        function ($category) use ($search) {

                            $category->where(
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
    | CATEGORY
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
    | SORT
    |--------------------------------------------------------------------------
    */

        switch ($request->sort_by) {

            case 'price_low_high':

                $query->orderByRaw(
                    'COALESCE(
                    (
                        SELECT MIN(price)
                        FROM product_variants
                        WHERE product_variants.product_id = products.id
                        AND product_variants.is_available = 1
                    ),
                    0
                ) ASC'
                );

                break;

            case 'price_high_low':

                $query->orderByRaw(
                    'COALESCE(
                    (
                        SELECT MAX(price)
                        FROM product_variants
                        WHERE product_variants.product_id = products.id
                        AND product_variants.is_available = 1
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

                $query->latest();

                break;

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
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        $data = $products->map(
            function ($product) {

                return $this->mobileProductData(
                    $product
                );
            }
        );

        return response()->json([
            'success' => true,
            'message' => 'Products fetched successfully',
            'count' => $data->count(),
            'data' => $data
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

    /*
    |--------------------------------------------------------------------------
    | POPULAR PRODUCTS
    |--------------------------------------------------------------------------
    */
    public function popularProducts(Request $request)
    {
        $request->validate([
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $limit = 6;

        /*
    |--------------------------------------------------------------------------
    | DELIVERY AVAILABILITY
    |--------------------------------------------------------------------------
    */

        $availability = app(DeliveryAvailabilityService::class)
            ->check(
                $request->latitude,
                $request->longitude
            );

        if (!$availability['success']) {

            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' => $availability['message'],

                'available_slots' =>
                $availability['slots'] ?? [],

                'count' => 0,
                'data' => []
            ]);
        }

        $availableZoneIds = $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {

            return response()->json([
                'success' => true,
                'message' =>
                'No products available for your location.',
                'count' => 0,
                'data' => []
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | POPULAR PRODUCTS
    |--------------------------------------------------------------------------
    |
    | Product availability is now controlled by product_variants.
    |
    */

        $orderedProducts = Product::with([
            'categories',
            'weightVariants'
        ])
            ->withSum(
                'orderItems as total_sold',
                'quantity'
            )

            /*
        |--------------------------------------------------------------------------
        | Product must have at least one available variant
        |--------------------------------------------------------------------------
        */

            ->whereHas('weightVariants', function ($variant) {

                $variant
                    ->where('is_available', 1);
            })

            /*
        |--------------------------------------------------------------------------
        | Product must belong to an available delivery zone
        |--------------------------------------------------------------------------
        */

            ->whereHas(
                'deliveryZones',
                function ($q) use ($availableZoneIds) {

                    $q->whereIn(
                        'delivery_zones.id',
                        $availableZoneIds
                    );
                }
            )

            ->orderByDesc('total_sold')
            ->limit($limit)
            ->get();

        /*
    |--------------------------------------------------------------------------
    | Fill remaining products randomly
    |--------------------------------------------------------------------------
    */

        if ($orderedProducts->count() < $limit) {

            $remaining =
                $limit - $orderedProducts->count();

            $randomProducts = Product::with([
                'categories',
                'weightVariants'
            ])

                /*
            |--------------------------------------------------------------------------
            | Must have available variant
            |--------------------------------------------------------------------------
            */

                ->whereHas('weightVariants', function ($variant) {

                    $variant
                        ->where('is_available', 1);
                })

                /*
            |--------------------------------------------------------------------------
            | Must be available in delivery zone
            |--------------------------------------------------------------------------
            */

                ->whereHas(
                    'deliveryZones',
                    function ($q) use ($availableZoneIds) {

                        $q->whereIn(
                            'delivery_zones.id',
                            $availableZoneIds
                        );
                    }
                )

                ->whereNotIn(
                    'id',
                    $orderedProducts->pluck('id')
                )

                ->inRandomOrder()
                ->limit($remaining)
                ->get();

            $products =
                $orderedProducts->concat(
                    $randomProducts
                );
        } else {

            $products =
                $orderedProducts;
        }

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        $data = $products->map(function ($product) {

            return $this->mobileProductData(
                $product
            );
        });

        return response()->json([
            'success' => true,

            'message' =>
            'Popular products fetched successfully.',

            'count' =>
            $data->count(),

            'data' => $data
        ]);
    }
    // public function popularProducts(
    //     Request $request
    // ) {
    //     $request->validate([
    //         'latitude' =>
    //         'required|numeric',

    //         'longitude' =>
    //         'required|numeric',
    //     ]);

    //     $limit = 6;

    //     $availability =
    //         app(DeliveryAvailabilityService::class)
    //         ->check(
    //             $request->latitude,
    //             $request->longitude
    //         );

    //     if (!$availability['success']) {

    //         return response()->json([
    //             'success' => true,
    //             'delivery_available' => false,
    //             'message' =>
    //             $availability['message'],

    //             'available_slots' =>
    //             $availability['slots'] ?? [],

    //             'count' => 0,
    //             'data' => []
    //         ]);
    //     }

    //     $availableZoneIds =
    //         $availability['zone_ids'];

    //     if ($availableZoneIds->isEmpty()) {

    //         return response()->json([
    //             'success' => true,
    //             'message' =>
    //             'No products available for your location.',
    //             'count' => 0,
    //             'data' => []
    //         ]);
    //     }

    //     $orderedProducts =
    //         Product::with([
    //             'categories',
    //             'weightVariants'
    //         ])
    //         ->withSum(
    //             'orderItems as total_sold',
    //             'quantity'
    //         )
    //         ->where(
    //             'is_available',
    //             1
    //         )
    //         ->whereHas(
    //             'deliveryZones',
    //             function ($q) use ($availableZoneIds) {

    //                 $q->whereIn(
    //                     'delivery_zones.id',
    //                     $availableZoneIds
    //                 );
    //             }
    //         )
    //         ->orderByDesc('total_sold')
    //         ->limit($limit)
    //         ->get();

    //     if ($orderedProducts->count() < $limit) {

    //         $remaining =
    //             $limit -
    //             $orderedProducts->count();

    //         $randomProducts =
    //             Product::with([
    //                 'categories',
    //                 'weightVariants'
    //             ])
    //             ->where(
    //                 'is_available',
    //                 1
    //             )
    //             ->whereHas(
    //                 'deliveryZones',
    //                 function ($q) use ($availableZoneIds) {

    //                     $q->whereIn(
    //                         'delivery_zones.id',
    //                         $availableZoneIds
    //                     );
    //                 }
    //             )
    //             ->whereNotIn(
    //                 'id',
    //                 $orderedProducts->pluck('id')
    //             )
    //             ->inRandomOrder()
    //             ->limit($remaining)
    //             ->get();

    //         $products =
    //             $orderedProducts->concat(
    //                 $randomProducts
    //             );
    //     } else {

    //         $products =
    //             $orderedProducts;
    //     }

    //     $data =
    //         $products->map(function ($product) {

    //             return $this->mobileProductData(
    //                 $product
    //             );
    //         });

    //     return response()->json([
    //         'success' => true,
    //         'message' =>
    //         'Popular products fetched successfully.',

    //         'count' =>
    //         $data->count(),

    //         'data' => $data
    //     ]);
    // }

    /*
    |--------------------------------------------------------------------------
    | PRODUCT DETAILS
    |--------------------------------------------------------------------------
    */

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
        |
        | Same category.
        | No delivery-zone filtering.
        |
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

                            return
                                (bool) $variant->is_available;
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
                | If no available variant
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
        | AVERAGE RATING
        |--------------------------------------------------------------------------
        */

            $averageRating = round(
                $product->reviews()
                    ->where('status', 1)
                    ->avg('rating'),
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
                    $averageRating ?: 0,

                    'review_count' =>
                    $product->reviews
                        ->where('status', 1)
                        ->count(),

                    'reviews' =>
                    $product->reviews
                        ->where('status', 1)
                        ->map(function ($review) {

                            return [

                                'id' =>
                                $review->id,

                                'customer_name' =>
                                $review->user->name ?? '',

                                'rating' =>
                                $review->rating,

                                'review' =>
                                $review->review,

                                'created_at' =>
                                $review->created_at
                                    ? $review->created_at
                                    ->format('d M Y')
                                    : null,
                            ];
                        })
                        ->values(),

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


    public function productDetails(Request $request, $id)
    {
        try {
            /*
        |--------------------------------------------------------------------------
        | 1. CURRENT LOCATION
        |--------------------------------------------------------------------------
        | Coordinates are optional.
        | If provided, use them to determine which zone inventory to display.
        */

            $hasLocation =
                $request->filled('latitude') &&
                $request->filled('longitude') &&
                is_numeric($request->latitude) &&
                is_numeric($request->longitude);

            $deliveryAvailable = false;
            $availableZoneIds = [];

            if ($hasLocation) {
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
        | 2. PRODUCT
        |--------------------------------------------------------------------------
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
        | 3. YOU MAY ALSO LIKE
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
        | 4. ALL VARIANTS
        |--------------------------------------------------------------------------
        | Do not remove variants when delivery is unavailable.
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
        | 5. PRICE VARIANTS
        |--------------------------------------------------------------------------
        */

            $lowestVariant = $variants
                ->filter(fn($variant) => $variant->price !== null)
                ->sortBy(fn($variant) => $variant->effective_price)
                ->first();

            $highestVariant = $variants
                ->filter(fn($variant) => $variant->price !== null)
                ->sortByDesc(fn($variant) => $variant->effective_price)
                ->first();

            /*
        |--------------------------------------------------------------------------
        | 6. FORMAT VARIANTS USING CURRENT LOCATION
        |--------------------------------------------------------------------------
        */

            $variantData = $variants
                ->map(function ($variant) use (
                    $deliveryAvailable,
                    $availableZoneIds
                ) {
                    /*
                | All active inventory locations for this variant.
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
                | When delivery is available, use only matching zones.
                | Otherwise, retain all active zone inventories for display.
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
                | Prefer in-stock inventory; otherwise use the first location.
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
                | Preserve global stock when no delivery location is selected.
                */

                    if ($deliveryAvailable && (bool) $variant->manage_stock) {
                        if ($selectedInventory) {
                            $stock = (int) ($selectedInventory->stock ?? 0);

                            $stockStatus = $selectedInventory->stock_status
                                ?? ($stock > 0 ? 'in_stock' : 'out_of_stock');

                            $isAvailable = $stock > 0
                                && $stockStatus === 'in_stock';
                        } else {
                            $stock = 0;
                            $stockStatus = 'out_of_stock';
                            $isAvailable = false;
                        }
                    } else {
                        $stock = (int) ($variant->stock ?? 0);

                        $stockStatus = $variant->stock_status
                            ?? ($stock > 0 ? 'in_stock' : 'out_of_stock');

                        $isAvailable = (bool) $variant->is_available;
                    }

                    /*
                | Location selected for this request.
                */

                    $selectedLocation = null;

                    if ($deliveryAvailable && $selectedInventory?->deliveryZone) {
                        $zone = $selectedInventory->deliveryZone;

                        $selectedLocation = [
                            'id' => (int) $zone->id,
                            'name' => $zone->name,
                            'pincode' => $zone->pincode,
                            'address' => $zone->address,
                        ];
                    }

                    /*
                | Pricing.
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

                    return [
                        'id' => $variant->id,
                        'name' => $variant->name,
                        'weight' => $variant->weight,
                        'size' => $variant->size,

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

                        /*
                    | These fields are additional fields; the original
                    | response fields remain unchanged.
                    */

                        'delivery_location' => $selectedLocation,

                        'delivery_locations' => $matchingInventories
                            ->map(function ($inventory) {
                                $zone = $inventory->deliveryZone;

                                if (!$zone) {
                                    return null;
                                }

                                $locationStock = (int) ($inventory->stock ?? 0);

                                $locationStatus = $inventory->stock_status
                                    ?? (
                                        $locationStock > 0
                                        ? 'in_stock'
                                        : 'out_of_stock'
                                    );

                                return [
                                    'id' => (int) $zone->id,
                                    'name' => $zone->name,
                                    'pincode' => $zone->pincode,
                                    'address' => $zone->address,
                                    'stock' => $locationStock,
                                    'stock_status' => $locationStatus,
                                    'is_available' => $locationStock > 0
                                        && $locationStatus === 'in_stock',
                                ];
                            })
                            ->filter()
                            ->values(),

                        'delivery_zone_ids' => $matchingInventories
                            ->pluck('delivery_zone_id')
                            ->map(fn($zoneId) => (int) $zoneId)
                            ->unique()
                            ->values(),
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | 7. WEIGHTS AND TOTAL STOCK
        |--------------------------------------------------------------------------
        */

            $weights = $variants
                ->pluck('weight')
                ->filter()
                ->unique()
                ->implode(', ');

            $totalStock = $variants->sum(
                fn($variant) => (int) ($variant->stock ?? 0)
            );

            /*
        |--------------------------------------------------------------------------
        | 8. REVIEWS
        |--------------------------------------------------------------------------
        */

            $approvedReviews = $product->reviews
                ->where('status', 1)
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
                        'rating' => (int) $review->rating,
                        'review' => $review->review,
                        'created_at' => $review->created_at
                            ? $review->created_at->format('d M Y')
                            : null,
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | 9. RESPONSE
        |--------------------------------------------------------------------------
        | Existing app response keys are retained.
        | New delivery fields are included inside data.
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

                    'variants' => $variantData,

                    'categories' => $product->categories
                        ->pluck('name')
                        ->values(),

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

                    'average_rating' => $averageRating,
                    'review_count' => $approvedReviews->count(),
                    'reviews' => $reviewsData,

                    'you_may_like' => $youMayLikeData,

                    /*
                | Extra location status for the app.
                */

                    'delivery_available' => $deliveryAvailable,
                    'has_location' => $hasLocation,
                    'available_zone_ids' => $availableZoneIds,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('App product details error', [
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

    // public function productDetails(
    //     Request $request,
    //     $id
    // ) {
    //     $request->validate([
    //         'latitude' =>
    //         'required|numeric',

    //         'longitude' =>
    //         'required|numeric',
    //     ]);

    //     $availability =
    //         app(DeliveryAvailabilityService::class)
    //         ->check(
    //             $request->latitude,
    //             $request->longitude
    //         );

    //     if (!$availability['success']) {

    //         return response()->json([
    //             'success' => true,
    //             'delivery_available' => false,
    //             'message' =>
    //             $availability['message'],

    //             'available_slots' =>
    //             $availability['slots'] ?? [],

    //             'count' => 0,
    //             'data' => []
    //         ]);
    //     }

    //     $availableZoneIds =
    //         $availability['zone_ids'];

    //     if ($availableZoneIds->isEmpty()) {

    //         return response()->json([
    //             'success' => true,
    //             'message' =>
    //             'Sorry, this product is not available in your delivery area.',
    //             'count' => 0,
    //             'data' => []
    //         ]);
    //     }

    //     $product = Product::with([
    //         'categories',
    //         'images',
    //         'weightVariants',
    //         'reviews.user',
    //         'cuttingStyles'
    //     ])
    //         ->where(
    //             'is_available',
    //             1
    //         )
    //         ->findOrFail($id);

    //     $variants =
    //         $product->weightVariants
    //         ->where(
    //             'is_available',
    //             true
    //         )
    //         ->values();

    //     $lowestVariant =
    //         $variants
    //         ->sortBy(function ($variant) {

    //             return $variant->effective_price;
    //         })
    //         ->first();

    //     $averageRating =
    //         round(
    //             $product->reviews()
    //                 ->where('status', 1)
    //                 ->avg('rating'),
    //             1
    //         );

    //     /*
    //     |--------------------------------------------------------------------------
    //     | VARIANT RESPONSE
    //     |--------------------------------------------------------------------------
    //     */

    //     $variantData =
    //         $variants->map(function ($variant) {

    //             $discount = 0;

    //             if (
    //                 $variant->price !== null &&
    //                 $variant->price >
    //                 $variant->price
    //             ) {

    //                 $discount = round(
    //                     (
    //                         (
    //                             $variant->price -
    //                             $variant->price
    //                         )
    //                         /
    //                         $variant->price
    //                     ) * 100
    //                 );
    //             }

    //             return [

    //                 'id' =>
    //                 $variant->id,

    //                 'name' =>
    //                 $variant->name,

    //                 'weight' =>
    //                 $variant->weight,

    //                 'price' =>
    //                 (float) $variant->price,

    //                 'price' =>
    //                 $variant->price !== null
    //                     ? (float) $variant->price
    //                     : null,

    //                 'effective_price' =>
    //                 (float) $variant->effective_price,

    //                 'discount_percentage' =>
    //                 $discount,

    //                 'stock' =>
    //                 (int) $variant->stock,

    //                 'is_available' =>
    //                 (bool) $variant->is_available,

    //                 'manage_stock' =>
    //                 (bool) $variant->manage_stock,

    //                 'stock_status' =>
    //                 $variant->stock_status,
    //             ];
    //         })->values();

    //     /*
    //     |--------------------------------------------------------------------------
    //     | RESPONSE
    //     |--------------------------------------------------------------------------
    //     */

    //     return response()->json([
    //         'success' => true,

    //         'data' => [

    //             'id' =>
    //             $product->id,

    //             'name' =>
    //             $product->name,

    //             'description' =>
    //             $product->description,

    //             /*
    //             |--------------------------------------------------------------------------
    //             | LOWEST VARIANT VALUES
    //             |--------------------------------------------------------------------------
    //             */

    //             'price' =>
    //             $lowestVariant
    //                 ? (float) $lowestVariant->price
    //                 : null,

    //             'price' =>
    //             $lowestVariant &&
    //                 $lowestVariant->price !== null
    //                 ? (float) $lowestVariant->price
    //                 : null,

    //             'lowest_price' =>
    //             $lowestVariant
    //                 ? (float) $lowestVariant->effective_price
    //                 : null,

    //             'weight' =>
    //             $lowestVariant
    //                 ? $lowestVariant->weight
    //                 : null,

    //             /*
    //             |--------------------------------------------------------------------------
    //             | VARIANTS
    //             |--------------------------------------------------------------------------
    //             */

    //             'variants' =>
    //             $variantData,

    //             /*
    //             |--------------------------------------------------------------------------
    //             | CATEGORIES
    //             |--------------------------------------------------------------------------
    //             */

    //             'categories' =>
    //             $product->categories
    //                 ->pluck('name')
    //                 ->values(),

    //             /*
    //             |--------------------------------------------------------------------------
    //             | IMAGES
    //             |--------------------------------------------------------------------------
    //             */

    //             'gallery_images' =>
    //             $product->images
    //                 ->map(function ($image) {

    //                     return asset(
    //                         'storage/' .
    //                             ltrim(
    //                                 str_replace(
    //                                     'storage/',
    //                                     '',
    //                                     $image->image
    //                                 ),
    //                                 '/'
    //                             )
    //                     );
    //                 })
    //                 ->values(),

    //             /*
    //             |--------------------------------------------------------------------------
    //             | TOTAL STOCK
    //             |--------------------------------------------------------------------------
    //             */

    //             'stock' =>
    //             $variants->sum(
    //                 function ($variant) {

    //                     return (int) $variant->stock;
    //                 }
    //             ),

    //             /*
    //             |--------------------------------------------------------------------------
    //             | CUTTING STYLES
    //             |--------------------------------------------------------------------------
    //             */

    //             'cutting_styles' =>
    //             CuttingStyle::query()
    //                 ->select(
    //                     'id',
    //                     'name'
    //                 )
    //                 ->orderBy('name')
    //                 ->get(),

    //             /*
    //             |--------------------------------------------------------------------------
    //             | REVIEWS
    //             |--------------------------------------------------------------------------
    //             */

    //             'average_rating' =>
    //             $averageRating ?: 0,

    //             'review_count' =>
    //             $product->reviews
    //                 ->where('status', 1)
    //                 ->count(),

    //             'reviews' =>
    //             $product->reviews
    //                 ->where('status', 1)
    //                 ->map(function ($review) {

    //                     return [
    //                         'id' =>
    //                         $review->id,

    //                         'customer_name' =>
    //                         $review->user->name ?? '',

    //                         'rating' =>
    //                         $review->rating,

    //                         'review' =>
    //                         $review->review,

    //                         'created_at' =>
    //                         $review->created_at
    //                             ? $review->created_at
    //                             ->format('d M Y')
    //                             : null,
    //                     ];
    //                 })
    //                 ->values(),

    //             'thumbnail' =>
    //             $product->thumbnail_url,
    //         ]
    //     ]);
    // }

    /*
    |--------------------------------------------------------------------------
    | PRODUCT OPTIONS
    |--------------------------------------------------------------------------
    */
    public function productOptions(Product $product, Request $request)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | VALIDATE LOCATION
        |--------------------------------------------------------------------------
        |
        | Same location logic as product listing.
        |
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
        | NO DELIVERY AVAILABLE
        |--------------------------------------------------------------------------
        */

            if (!$availability['success']) {

                return response()->json([
                    'status' => true,

                    'message' =>
                    'Product options fetched successfully',

                    'data' => [

                        'product_id' =>
                        $product->id,

                        'product_name' =>
                        $product->name,

                        'weight_variants' => [],

                        'cutting_styles' =>
                        CuttingStyle::select(
                            'id',
                            'name'
                        )
                            ->orderBy('name')
                            ->get(),
                    ]
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | AVAILABLE DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $availableZoneIds =
                $availability['zone_ids'];

            /*
        |--------------------------------------------------------------------------
        | LOAD PRODUCT VARIANTS
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | Do NOT use product_variants.stock_status here.
        |
        | Stock is determined from zone_inventory.
        |
        */

            $product->load([
                'weightVariants' => function ($query) use (
                    $availableZoneIds
                ) {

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
                            'inventories' => function ($inventoryQuery) use (
                                $availableZoneIds
                            ) {

                                $inventoryQuery
                                    ->whereIn(
                                        'delivery_zone_id',
                                        $availableZoneIds
                                    )
                                    ->select(
                                        'id',
                                        'delivery_zone_id',
                                        'product_variant_id',
                                        'stock',
                                        'stock_status'
                                    );
                            }
                        ]);
                }
            ]);

            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            $cuttingStyles =
                CuttingStyle::select(
                    'id',
                    'name'
                )
                ->orderBy('name')
                ->get();

            /*
        |--------------------------------------------------------------------------
        | WEIGHT VARIANTS
        |--------------------------------------------------------------------------
        */

            $weightVariants =
                $product->weightVariants
                ->map(function ($variant) {

                    /*
                    |--------------------------------------------------------------------------
                    | FIND ZONE INVENTORY
                    |--------------------------------------------------------------------------
                    |
                    | If multiple delivery zones are available, use the first
                    | matching inventory record.
                    |
                    */

                    $inventory =
                        $variant->inventories->first();

                    /*
                    |--------------------------------------------------------------------------
                    | ZONE STOCK
                    |--------------------------------------------------------------------------
                    */

                    if ($inventory) {

                        $stock =
                            (int) $inventory->stock;

                        $stockStatus =
                            $inventory->stock_status;

                        /*
                        |--------------------------------------------------------------------------
                        | AVAILABLE
                        |--------------------------------------------------------------------------
                        */

                        $isAvailable =
                            $stockStatus === 'in_stock'
                            && $stock > 0;
                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | NO INVENTORY RECORD
                        |--------------------------------------------------------------------------
                        |
                        | Treat as out of stock for this location.
                        |
                        */

                        $stock = 0;

                        $stockStatus =
                            'out_of_stock';

                        $isAvailable = false;
                    }

                    return [

                        'id' =>
                        $variant->id,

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
                        | ZONE INVENTORY STOCK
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
                    ];
                })
                ->values();

            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        |
        | Response structure remains exactly the same.
        |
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

                    'weight_variants' =>
                    $weightVariants,

                    'cutting_styles' =>
                    $cuttingStyles,
                ]
            ]);
        } catch (\Throwable $e) {

            \Log::error(
                'Product options error',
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

            return response()->json([
                'status' => false,

                'message' =>
                'Something went wrong.',

                'error' =>
                $e->getMessage()
            ], 500);
        }
    }
    /*
    |--------------------------------------------------------------------------
    | HOME SECTIONS
    |--------------------------------------------------------------------------
    */
    public function homeSections(Request $request)
    {
        try {

            $request->validate([
                'latitude'  => 'required|numeric',
                'longitude' => 'required|numeric',
            ]);

            /*
        |--------------------------------------------------------------------------
        | DELIVERY AVAILABILITY
        |--------------------------------------------------------------------------
        */

            $availability = app(DeliveryAvailabilityService::class)
                ->check(
                    $request->latitude,
                    $request->longitude
                );

            if (!$availability['success']) {

                return response()->json([
                    'success' => true,
                    'delivery_available' => false,
                    'message' => $availability['message'],

                    'available_slots' =>
                    $availability['slots'] ?? [],

                    'count' => 0,
                    'data' => []
                ]);
            }

            $availableZoneIds = $availability['zone_ids'];

            if ($availableZoneIds->isEmpty()) {

                return response()->json([
                    'success' => true,
                    'message' =>
                    'No products available for your location.',
                    'data' => []
                ]);
            }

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

                        // Show products assigned to this section
                        // even when they are out of stock.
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


            $data = $sections->map(function ($section) {

                return [

                    'id' => $section->id,

                    'title' => $section->title,

                    'sub_title' => $section->sub_title,

                    'products' => $section->products
                        ->values()
                        ->map(function ($product) {

                            return $this->mobileProductData($product);
                        })
                ];
            });

            return response()->json([
                'success' => true,

                'message' =>
                'Home sections fetched successfully',

                'data' =>
                $data
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,

                'message' =>
                'Something went wrong.',

                'error' =>
                $e->getMessage()
            ], 500);
        }
    }
    // public function homeSections(
    //     Request $request
    // ) {
    //     try {

    //         $request->validate([
    //             'latitude' =>
    //             'required|numeric',

    //             'longitude' =>
    //             'required|numeric',
    //         ]);

    //         $availability =
    //             app(DeliveryAvailabilityService::class)
    //             ->check(
    //                 $request->latitude,
    //                 $request->longitude
    //             );

    //         if (!$availability['success']) {

    //             return response()->json([
    //                 'success' => true,
    //                 'delivery_available' => false,
    //                 'message' =>
    //                 $availability['message'],

    //                 'available_slots' =>
    //                 $availability['slots'] ?? [],

    //                 'count' => 0,
    //                 'data' => []
    //             ]);
    //         }

    //         $availableZoneIds =
    //             $availability['zone_ids'];

    //         if ($availableZoneIds->isEmpty()) {

    //             return response()->json([
    //                 'success' => true,
    //                 'message' =>
    //                 'No products available for your location.',
    //                 'data' => []
    //             ]);
    //         }

    //         $sections =
    //             HomeSection::with([
    //                 'products' => function ($query) use (
    //                     $availableZoneIds
    //                 ) {

    //                     $query
    //                         ->with([
    //                             'weightVariants'
    //                         ])
    //                         ->where(
    //                             'is_available',
    //                             1
    //                         )
    //                         ->whereHas(
    //                             'deliveryZones',
    //                             function ($q) use (
    //                                 $availableZoneIds
    //                             ) {

    //                                 $q->whereIn(
    //                                     'delivery_zones.id',
    //                                     $availableZoneIds
    //                                 );
    //                             }
    //                         );
    //                 },

    //                 'products.categories'
    //             ])
    //             ->where(
    //                 'is_active',
    //                 1
    //             )
    //             ->orderBy(
    //                 'sort_order'
    //             )
    //             ->get();

    //         $data =
    //             $sections->map(
    //                 function ($section) {

    //                     return [

    //                         'id' =>
    //                         $section->id,

    //                         'title' =>
    //                         $section->title,

    //                         'sub_title' =>
    //                         $section->sub_title,

    //                         'products' =>
    //                         $section->products
    //                             ->where(
    //                                 'is_available',
    //                                 1
    //                             )
    //                             ->values()
    //                             ->map(
    //                                 function ($product) {

    //                                     return $this
    //                                         ->mobileProductData(
    //                                             $product
    //                                         );
    //                                 }
    //                             )
    //                     ];
    //                 }
    //             );

    //         return response()->json([
    //             'success' => true,

    //             'message' =>
    //             'Home sections fetched successfully',

    //             'data' =>
    //             $data
    //         ]);
    //     } catch (\Throwable $e) {

    //         return response()->json([
    //             'status' => false,
    //             'message' =>
    //             'Something went wrong.',
    //             'error' =>
    //             $e->getMessage()
    //         ], 500);
    //     }
    // }
}
