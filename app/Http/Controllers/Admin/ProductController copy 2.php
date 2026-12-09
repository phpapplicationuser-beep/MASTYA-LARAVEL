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

class ProductController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | DROPDOWNS
    |--------------------------------------------------------------------------
    */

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

    // public function index(Request $request)
    // {
    //     $products = Product::with([
    //         'categories',
    //         'images',
    //         'weightVariants',
    //         'inventories'
    //     ])

    //         ->when($request->filled('name'), function ($q) use ($request) {

    //             $q->where(
    //                 'name',
    //                 'like',
    //                 '%' . $request->name . '%'
    //             );
    //         })

    //         ->when($request->filled('category_id'), function ($q) use ($request) {

    //             $q->whereHas('categories', function ($sub) use ($request) {

    //                 $sub->where(
    //                     'categories.id',
    //                     $request->category_id
    //                 );
    //             });
    //         })

    //         /*
    //         |--------------------------------------------------------------------------
    //         | PRICE FILTER - VARIANT BASED
    //         |--------------------------------------------------------------------------
    //         */

    //         ->when($request->filled('price_from'), function ($q) use ($request) {

    //             $q->whereHas('weightVariants', function ($sub) use ($request) {

    //                 $sub->where('price', '>=', $request->price_from);
    //             });
    //         })

    //         ->when($request->filled('price_to'), function ($q) use ($request) {

    //             $q->whereHas('weightVariants', function ($sub) use ($request) {

    //                 $sub->where('price', '<=', $request->price_to);
    //             });
    //         })

    //         /*
    //         |--------------------------------------------------------------------------
    //         | SALE PRICE FILTER - VARIANT BASED
    //         |--------------------------------------------------------------------------
    //         */

    //         ->when($request->filled('sale_from'), function ($q) use ($request) {

    //             $q->whereHas('weightVariants', function ($sub) use ($request) {

    //                 $sub->whereNotNull('sale_price')
    //                     ->where('sale_price', '>=', $request->sale_from);
    //             });
    //         })

    //         ->when($request->filled('sale_to'), function ($q) use ($request) {

    //             $q->whereHas('weightVariants', function ($sub) use ($request) {

    //                 $sub->whereNotNull('sale_price')
    //                     ->where('sale_price', '<=', $request->sale_to);
    //             });
    //         })

    //         /*
    //         |--------------------------------------------------------------------------
    //         | STOCK FILTER - VARIANT BASED
    //         |--------------------------------------------------------------------------
    //         */

    //         ->when($request->filled('stock_from'), function ($q) use ($request) {

    //             $q->whereHas('weightVariants', function ($sub) use ($request) {

    //                 $sub->where('stock', '>=', $request->stock_from);
    //             });
    //         })

    //         ->when($request->filled('stock_to'), function ($q) use ($request) {

    //             $q->whereHas('weightVariants', function ($sub) use ($request) {

    //                 $sub->where('stock', '<=', $request->stock_to);
    //             });
    //         })

    //         ->latest()
    //         ->paginate(20);

    //     $products->getCollection()->transform(function ($product) {

    //         $product->thumbnail = $product->thumbnail
    //             ? asset('storage/' . ltrim(
    //                 str_replace('storage/', '', $product->thumbnail),
    //                 '/'
    //             ))
    //             : null;

    //         $product->images->transform(function ($image) {

    //             $image->image = $image->image
    //                 ? asset('storage/' . ltrim(
    //                     str_replace('storage/', '', $image->image),
    //                     '/'
    //                 ))
    //                 : null;

    //             return $image;
    //         });

    //         $product->categories->transform(function ($category) {

    //             $category->image = $category->image
    //                 ? asset('storage/' . ltrim(
    //                     str_replace('storage/', '', $category->image),
    //                     '/'
    //                 ))
    //                 : null;

    //             return $category;
    //         });

    //         /*
    //         |--------------------------------------------------------------------------
    //         | VARIANT SUMMARY
    //         |--------------------------------------------------------------------------
    //         */

    //         $variants = $product->weightVariants;

    //         $product->variant_count = $variants->count();

    //         $product->lowest_price = $variants->min('price');

    //         $salePrices = $variants
    //             ->whereNotNull('sale_price')
    //             ->where('sale_price', '>', 0)
    //             ->pluck('sale_price');

    //         $product->lowest_sale_price = $salePrices->isNotEmpty()
    //             ? $salePrices->min()
    //             : null;

    //         $product->total_stock = $variants->sum(function ($variant) {
    //             return (int) $variant->stock;
    //         });

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Product Base Values
    //         |--------------------------------------------------------------------------
    //         */

    //         $lowestVariant = $variants
    //             ->sortBy('price')
    //             ->first();

    //         if ($lowestVariant) {

    //             $product->price = (float) $lowestVariant->price;

    //             $product->sale_price = $lowestVariant->sale_price !== null
    //                 ? (float) $lowestVariant->sale_price
    //                 : null;

    //             $product->weight = $lowestVariant->weight;
    //         }

    //         return $product;
    //     });

    //     return response()->json([
    //         'status' => true,
    //         'data' => $products
    //     ]);
    // }

    /*
    |--------------------------------------------------------------------------
    | STORE
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        //  print_r($request->all());die();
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

            'delivery_zone_ids' => 'nullable|array',

            'delivery_zone_ids.*' => 'exists:delivery_zones,id',


            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            'cutting_styles' => 'nullable|array',

            'cutting_styles.*.id' => 'nullable|exists:cutting_styles,id',

            'cutting_styles.*.extra_charge' => 'nullable|numeric|min:0',


            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            'variants' => 'required|array|min:1',

            'variants.*.size' => 'nullable|string|max:255',

            /*
        | Your frontend is sending values such as "kg".
        | Therefore weight is treated as a string.
        */
            'variants.*.weight' => 'required|string|max:100',

            'variants.*.price' => 'required|numeric|min:0',

            'variants.*.sale_price' =>
            'nullable|numeric|min:0',

            'variants.*.stock' =>
            'nullable|integer|min:0',

            'variants.*.manage_stock' =>
            'required|boolean',

            'variants.*.stock_status' =>
            'required|in:in_stock,out_of_stock',

            'variants.*.is_available' =>
            'nullable|boolean',


            /*
        |--------------------------------------------------------------------------
        | ZONE STOCK
        |--------------------------------------------------------------------------
        */

            'variants.*.zone_stock' => 'nullable|array',


            /*
        |--------------------------------------------------------------------------
        | IMAGES
        |--------------------------------------------------------------------------
        */

            'thumbnail' => 'nullable|image|max:5120',

            'images' => 'nullable|array',

            'images.*' => 'image|max:5120',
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
        | THUMBNAIL
        |--------------------------------------------------------------------------
        */

            $thumbnail = null;

            if ($request->hasFile('thumbnail')) {

                $thumbnail = $request
                    ->file('thumbnail')
                    ->store('products', 'public');
            }


            /*
        |--------------------------------------------------------------------------
        | SLUG
        |--------------------------------------------------------------------------
        */

            $slug = $this->generateUniqueSlug(
                Product::class,
                $request->name
            );


            /*
        |--------------------------------------------------------------------------
        | FIND LOWEST PRICE VARIANT
        |--------------------------------------------------------------------------
        */

            $variants = collect($request->input('variants', []));

            $lowestVariant = $variants
                ->sortBy(function ($variant) {
                    return (float) ($variant['price'] ?? 0);
                })
                ->first();


            /*
        |--------------------------------------------------------------------------
        | PRODUCT
        |--------------------------------------------------------------------------
        */

            $product = Product::create([

                'name' => $request->name,

                'slug' => $slug,

                'description' => $request->description,

                /*
            | Automatically use lowest variant price
            */

                'price' => (float) ($lowestVariant['price'] ?? 0),

                'sale_price' =>
                isset($lowestVariant['sale_price']) &&
                    $lowestVariant['sale_price'] !== ''
                    ? (float) $lowestVariant['sale_price']
                    : null,

                // 'weight' =>
                //     $lowestVariant['weight'] ?? null,

                /*
            | Product itself does not manage stock.
            | Stock is managed at variant level.
            */

                // 'manage_stock' => false,

                // 'stock_status' => 'in_stock',

                'thumbnail' => $thumbnail,

                // 'is_available' =>
                //     $request->has('is_available')
                //         ? $request->boolean('is_available')
                //         : true,

                'is_featured' =>
                $request->has('is_featured')
                    ? $request->boolean('is_featured')
                    : false,
            ]);


            /*
        |--------------------------------------------------------------------------
        | CATEGORIES
        |--------------------------------------------------------------------------
        */

            $product->categories()->sync(
                $request->input('category_ids', [])
            );


            /*
        |--------------------------------------------------------------------------
        | DELIVERY ZONES
        |--------------------------------------------------------------------------
        */

            $deliveryZoneIds = $request->input(
                'delivery_zone_ids',
                []
            );

            $product->deliveryZones()->sync(
                $deliveryZoneIds
            );


            /*
        |--------------------------------------------------------------------------
        | VARIANTS
        |--------------------------------------------------------------------------
        */

            foreach ($variants as $variant) {

                /*
            | Frontend:
            |
            | variants[0][size] = small
            |
            | Existing DB:
            |
            | ProductVariant.name
            |
            | Therefore size is stored in name.
            */

                $productVariant = ProductVariant::create([

                    'product_id' => $product->id,



                    'price' =>
                    (float) ($variant['price'] ?? 0),


                    'manage_stock' =>
                    isset($variant['manage_stock'])
                        ? (bool) $variant['manage_stock']
                        : true,

                    'stock_status' =>
                    $variant['stock_status']
                        ?? 'in_stock',

                    'stock' =>
                    isset($variant['stock'])
                        ? (int) $variant['stock']
                        : 0,

                    'weight' =>
                    $variant['weight']
                        ?? null,

                    'size' =>
                    $variant['size']
                        ?? null,
                    /*
                | IMPORTANT
                |
                | Do NOT use ?? here for manage_stock
                | because 0 is a valid value.
                */


                    'is_available' =>
                    isset($variant['is_available'])
                        ? (bool) $variant['is_available']
                        : true,
                ]);


                /*
            |--------------------------------------------------------------------------
            | ZONE INVENTORY
            |--------------------------------------------------------------------------
            */
                $totalvariantstock = 0;
                $zoneStock = $variant['zone_stock'] ?? [];

                if (
                    !empty($deliveryZoneIds) &&
                    is_array($zoneStock)
                ) {

                    foreach ($deliveryZoneIds as $zoneId) {
                        $totalvariantstock += $zoneStock[$zoneId];
                        ZoneInventory::updateOrCreate(

                            [
                                'delivery_zone_id' => $zoneId,

                                'product_id' => $product->id,

                                'product_variant_id' =>
                                $productVariant->id,
                            ],

                            [
                                'stock' =>
                                (int) (
                                    $zoneStock[$zoneId]
                                    ?? 0
                                ),
                            ]
                        );
                    }
                }
            }
            $productVariant->update(['stock' => $totalvariantstock]);

            /*
        |--------------------------------------------------------------------------
        | GALLERY IMAGES
        |--------------------------------------------------------------------------
        */

            if ($request->hasFile('images')) {

                foreach ($request->file('images') as $image) {

                    $path = $image->store(
                        'products',
                        'public'
                    );

                    ProductImage::create([

                        'product_id' => $product->id,

                        'image' => $path,
                    ]);
                }
            }


            /*
        |--------------------------------------------------------------------------
        | CUTTING STYLES
        |--------------------------------------------------------------------------
        */

            if ($request->filled('cutting_styles')) {

                $cuttingStyles = [];

                foreach (
                    $request->input('cutting_styles', [])
                    as $style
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

                'status' => true,

                'message' =>
                'Product created successfully',

                'data' => $product->load([

                    'categories',

                    'images',

                    'weightVariants',

                    'deliveryZones',

                    'cuttingStyles',
                ]),

            ], 201);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([

                'status' => false,

                'message' => $e->getMessage(),

                'line' => $e->getLine(),

                'file' => $e->getFile(),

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

        $validator = Validator::make($request->all(), [

            'category_ids' => 'required|array',
            'category_ids.*' => 'exists:categories,id',

            'delivery_zone_ids' => 'nullable|array',
            'delivery_zone_ids.*' => 'exists:delivery_zones,id',

            'cutting_styles' => 'nullable|array',

            'name' => 'required|string|max:255',

            'description' => 'nullable|string',

            'variants' => 'required|array|min:1',

            'variants.*.name' => 'nullable|string|max:255',

            'variants.*.weight' =>
            'required|numeric|min:0',

            'variants.*.price' =>
            'required|numeric|min:0',

            'variants.*.sale_price' =>
            'nullable|numeric|min:0',

            'variants.*.stock' =>
            'nullable|integer|min:0',

            'variants.*.is_available' =>
            'nullable|boolean',

            'variants.*.manage_stock' =>
            'required|boolean',

            'variants.*.stock_status' =>
            'required|in:in_stock,out_of_stock',

            'variants.*.zone_stock' =>
            'nullable|array',

            'thumbnail' =>
            'nullable|image|max:5120',

            'images' =>
            'nullable|array',

            'images.*' =>
            'image|max:5120',
        ]);

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {

            /*
            |--------------------------------------------------------------------------
            | THUMBNAIL
            |--------------------------------------------------------------------------
            */

            $thumbnail = $product->thumbnail;

            if ($request->hasFile('thumbnail')) {

                if ($thumbnail) {

                    Storage::disk('public')
                        ->delete(
                            ltrim(
                                str_replace(
                                    'storage/',
                                    '',
                                    $thumbnail
                                ),
                                '/'
                            )
                        );
                }

                $thumbnail = $request
                    ->file('thumbnail')
                    ->store('products', 'public');
            }

            /*
            |--------------------------------------------------------------------------
            | SLUG
            |--------------------------------------------------------------------------
            */

            $slug = $this->generateUniqueSlug(
                Product::class,
                $request->name,
                $product->id
            );

            /*
            |--------------------------------------------------------------------------
            | LOWEST PRICE VARIANT
            |--------------------------------------------------------------------------
            */

            $variants = collect($request->variants);

            $lowestVariant = $variants
                ->sortBy(function ($variant) {
                    return (float) $variant['price'];
                })
                ->first();

            /*
            |--------------------------------------------------------------------------
            | UPDATE PRODUCT BASE VALUES
            |--------------------------------------------------------------------------
            */

            $product->update([

                'name' => $request->name,

                'slug' => $slug,

                'description' =>
                $request->description,

                /*
                |--------------------------------------------------------------------------
                | Automatically from lowest-price variant
                |--------------------------------------------------------------------------
                */

                'price' =>
                (float) $lowestVariant['price'],

                'sale_price' =>
                isset($lowestVariant['sale_price']) &&
                    $lowestVariant['sale_price'] !== ''
                    ? (float) $lowestVariant['sale_price']
                    : null,

                'weight' =>
                $lowestVariant['weight'] ?? null,

                /*
                |--------------------------------------------------------------------------
                | Product inventory disabled
                |--------------------------------------------------------------------------
                */

                'manage_stock' => false,

                'stock_status' => 'in_stock',

                'thumbnail' => $thumbnail,

                'is_available' =>
                $request->has('is_available')
                    ? $request->boolean('is_available')
                    : $product->is_available,

                'is_featured' =>
                $request->has('is_featured')
                    ? $request->boolean('is_featured')
                    : $product->is_featured,
            ]);

            /*
            |--------------------------------------------------------------------------
            | CATEGORIES
            |--------------------------------------------------------------------------
            */

            $product->categories()->sync(
                $request->category_ids
            );

            /*
            |--------------------------------------------------------------------------
            | DELIVERY ZONES
            |--------------------------------------------------------------------------
            */

            $product->deliveryZones()->sync(
                $request->delivery_zone_ids ?? []
            );

            /*
            |--------------------------------------------------------------------------
            | DELETE OLD VARIANT INVENTORY
            |--------------------------------------------------------------------------
            */

            $oldVariantIds = $product
                ->weightVariants()
                ->pluck('id');

            if ($oldVariantIds->isNotEmpty()) {

                ZoneInventory::whereIn(
                    'product_variant_id',
                    $oldVariantIds
                )->delete();
            }

            /*
            |--------------------------------------------------------------------------
            | DELETE OLD VARIANTS
            |--------------------------------------------------------------------------
            */

            ProductVariant::where(
                'product_id',
                $product->id
            )->delete();

            /*
            |--------------------------------------------------------------------------
            | CREATE NEW VARIANTS
            |--------------------------------------------------------------------------
            */

            foreach ($request->variants as $variant) {

                $productVariant = ProductVariant::create([

                    'product_id' =>
                    $product->id,

                    'name' =>
                    $variant['name'] ?? null,

                    'weight' =>
                    $variant['weight'] ?? null,

                    'price' =>
                    (float) $variant['price'],

                    'sale_price' =>
                    isset($variant['sale_price']) &&
                        $variant['sale_price'] !== ''
                        ? (float) $variant['sale_price']
                        : null,

                    'stock' =>
                    isset($variant['stock'])
                        ? (int) $variant['stock']
                        : 0,

                    'is_available' =>
                    $variant['is_available'] ?? true,

                    'manage_stock' =>
                    $variant['manage_stock'] ?? true,

                    'stock_status' =>
                    $variant['stock_status'] ?? 'in_stock',
                ]);

                /*
                |--------------------------------------------------------------------------
                | VARIANT INVENTORY BY DELIVERY ZONE
                |--------------------------------------------------------------------------
                */

                if (
                    !empty($request->delivery_zone_ids) &&
                    isset($variant['zone_stock']) &&
                    is_array($variant['zone_stock'])
                ) {

                    foreach (
                        $request->delivery_zone_ids as $zoneId
                    ) {

                        ZoneInventory::create([

                            'delivery_zone_id' =>
                            $zoneId,

                            'product_id' =>
                            $product->id,

                            'product_variant_id' =>
                            $productVariant->id,

                            'stock' =>
                            (int) (
                                $variant['zone_stock'][$zoneId]
                                ?? 0
                            ),
                        ]);
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | NEW GALLERY IMAGES
            |--------------------------------------------------------------------------
            */

            if ($request->hasFile('images')) {

                foreach ($request->file('images') as $image) {

                    $path = $image
                        ->store('products', 'public');

                    ProductImage::create([
                        'product_id' => $product->id,
                        'image' => $path
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | CUTTING STYLES
            |--------------------------------------------------------------------------
            */

            $cuttingStyles = [];

            if ($request->filled('cutting_styles')) {

                foreach ($request->cutting_styles as $style) {

                    if (!isset($style['id'])) {
                        continue;
                    }

                    $cuttingStyles[$style['id']] = [
                        'extra_charge' =>
                        $style['extra_charge'] ?? 0
                    ];
                }
            }

            $product->cuttingStyles()->sync(
                $cuttingStyles
            );

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Product updated successfully',
                'data' => $product->load([
                    'categories',
                    'images',
                    'weightVariants',
                    'deliveryZones',
                    'cuttingStyles'
                ])
            ]);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | UNIQUE SLUG
    |--------------------------------------------------------------------------
    */

    private function generateUniqueSlug(
        $model,
        $name,
        $ignoreId = null
    ) {
        $baseSlug = Str::slug($name);

        $slug = $baseSlug;

        $counter = 1;

        while (
            $model::where('slug', $slug)
            ->when(
                $ignoreId,
                fn($q) => $q->where('id', '!=', $ignoreId)
            )
            ->exists()
        ) {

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

        $product->sale_price =
            $lowestVariant->sale_price !== null
            ? (float) $lowestVariant->sale_price
            : null;

        $product->weight =
            $lowestVariant->weight;

        $product->lowest_price =
            (float) $variants->min('price');

        $salePrices = $variants
            ->whereNotNull('sale_price')
            ->where('sale_price', '>', 0)
            ->pluck('sale_price');

        $product->lowest_sale_price =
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
        $product = Product::findOrFail($id);

        DB::beginTransaction();

        try {

            $variantIds = ProductVariant::where(
                'product_id',
                $product->id
            )->pluck('id');

            if ($variantIds->isNotEmpty()) {

                ZoneInventory::whereIn(
                    'product_variant_id',
                    $variantIds
                )->delete();
            }

            ProductVariant::where(
                'product_id',
                $product->id
            )->delete();

            $product->delete();

            DB::commit();

            return response()->json([
                'status' => true,
                'message' =>
                'Product deleted successfully'
            ]);
        } catch (\Throwable $e) {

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
    | CHANGE VARIANT STOCK STATUS
    |--------------------------------------------------------------------------
    */

    public function changeVariantStockStatus(
        Request $request
    ) {
        $request->validate([
            'id' =>
            'required|exists:product_variants,id',

            'stock_status' =>
            'required|in:in_stock,out_of_stock'
        ]);

        $variant = ProductVariant::findOrFail(
            $request->id
        );

        $variant->update([
            'stock_status' =>
            $request->stock_status
        ]);

        return response()->json([
            'status' => true,
            'message' =>
            'Variant stock status updated successfully'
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

    /*
    |--------------------------------------------------------------------------
    | CHANGE VARIANT STOCK
    |--------------------------------------------------------------------------
    */

    public function changeVariantStock(
        Request $request
    ) {
        $request->validate([
            'id' =>
            'required|exists:product_variants,id',

            'stock' =>
            'required|integer|min:0'
        ]);

        $variant = ProductVariant::findOrFail(
            $request->id
        );

        $variant->update([
            'stock' =>
            $request->stock,

            'stock_status' =>
            $request->stock > 0
                ? 'in_stock'
                : 'out_of_stock'
        ]);

        return response()->json([
            'status' => true,
            'message' =>
            'Variant stock updated successfully'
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
            'latitude' =>
            'required|numeric',

            'longitude' =>
            'required|numeric',
        ]);

        $availability =
            app(DeliveryAvailabilityService::class)
            ->check(
                $request->latitude,
                $request->longitude
            );

        if (!$availability['success']) {

            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' =>
                $availability['message'],

                'available_slots' =>
                $availability['slots'] ?? [],

                'count' => 0,

                'data' => []
            ]);
        }

        $availableZoneIds =
            $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {

            return response()->json([
                'success' => true,
                'message' =>
                'No products available for your location.',
                'count' => 0,
                'data' => []
            ]);
        }

        $query = Product::with([
            'categories',
            'weightVariants'
        ])
            ->withSum(
                'orderItems as sold_quantity',
                'quantity'
            )
            ->where('is_available', 1)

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
        | SEARCH
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = trim(
                $request->search
            );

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
        | VARIANT PRICE FILTER
        |--------------------------------------------------------------------------
        */

        if ($request->filled('min_price')) {

            $query->whereHas(
                'weightVariants',
                function ($q) use ($request) {

                    $q->where(function ($price) use ($request) {

                        $price->where(
                            'sale_price',
                            '>=',
                            $request->min_price
                        )

                            ->orWhere(function ($normal) use ($request) {

                                $normal->whereNull('sale_price')
                                    ->where(
                                        'price',
                                        '>=',
                                        $request->min_price
                                    );
                            });
                    });
                }
            );
        }

        if ($request->filled('max_price')) {

            $query->whereHas(
                'weightVariants',
                function ($q) use ($request) {

                    $q->where(function ($price) use ($request) {

                        $price->where(
                            'sale_price',
                            '<=',
                            $request->max_price
                        )

                            ->orWhere(function ($normal) use ($request) {

                                $normal->whereNull('sale_price')
                                    ->where(
                                        'price',
                                        '<=',
                                        $request->max_price
                                    );
                            });
                    });
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | STOCK FILTER - VARIANT
        |--------------------------------------------------------------------------
        */

        if ($request->availability === 'in_stock') {

            $query->whereHas(
                'weightVariants',
                function ($q) {

                    $q->where(
                        'is_available',
                        1
                    )
                        ->where(
                            'stock',
                            '>',
                            0
                        )
                        ->where(
                            'stock_status',
                            'in_stock'
                        );
                }
            );
        }

        if ($request->availability === 'out_of_stock') {

            $query->whereDoesntHave(
                'weightVariants',
                function ($q) {

                    $q->where(
                        'is_available',
                        1
                    )
                        ->where(
                            'stock',
                            '>',
                            0
                        )
                        ->where(
                            'stock_status',
                            'in_stock'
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
                            SELECT MIN(
                                COALESCE(
                                    sale_price,
                                    price
                                )
                            )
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
                            SELECT MIN(
                                COALESCE(
                                    sale_price,
                                    price
                                )
                            )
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

                $query->orderByDesc(
                    'sold_quantity'
                );

                break;

            case 'newest':

                $query->latest();

                break;

            default:

                $query->latest();

                break;
        }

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
            'message' =>
            'Products fetched successfully',

            'count' =>
            $data->count(),

            'data' => $data
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | MOBILE PRODUCT FORMAT
    |--------------------------------------------------------------------------
    */

    private function mobileProductData(
        Product $product
    ) {
        $variants = $product
            ->weightVariants
            ->where('is_available', true);

        $lowestVariant = $variants
            ->sortBy(function ($variant) {

                return $variant->effective_price;
            })
            ->first();

        $lowestPrice = null;
        $lowestRegularPrice = null;
        $lowestSalePrice = null;

        if ($lowestVariant) {

            $lowestRegularPrice =
                (float) $lowestVariant->price;

            $lowestPrice =
                (float) $lowestVariant->effective_price;

            $salePrices = $variants
                ->whereNotNull('sale_price')
                ->where('sale_price', '>', 0)
                ->pluck('sale_price');

            if ($salePrices->isNotEmpty()) {

                $lowestSalePrice =
                    (float) $salePrices->min();
            }
        }

        $discountPercentage = 0;

        if (
            $lowestVariant &&
            $lowestVariant->sale_price !== null &&
            $lowestVariant->price >
            $lowestVariant->sale_price
        ) {

            $discountPercentage = round(
                (
                    (
                        $lowestVariant->price -
                        $lowestVariant->sale_price
                    )
                    /
                    $lowestVariant->price
                ) * 100
            );
        }

        $totalStock = $variants->sum(
            function ($variant) {

                return (int) $variant->stock;
            }
        );

        return [

            'id' =>
            $product->id,

            'name' =>
            $product->name,

            'description' =>
            $product->description,

            'categories' =>
            $product->categories
                ->map(function ($category) {

                    return [
                        'id' =>
                        $category->id,

                        'name' =>
                        $category->name,
                    ];
                })
                ->values(),

            /*
            |--------------------------------------------------------------------------
            | LOWEST VARIANT PRICE
            |--------------------------------------------------------------------------
            */

            'price' =>
            $lowestRegularPrice,

            'sale_price' =>
            $lowestSalePrice,

            'lowest_price' =>
            $lowestPrice,

            'discount_percentage' =>
            $discountPercentage,

            /*
            |--------------------------------------------------------------------------
            | BASE WEIGHT FROM LOWEST PRICE VARIANT
            |--------------------------------------------------------------------------
            */

            'weight' =>
            $lowestVariant
                ? $lowestVariant->weight
                : null,

            /*
            |--------------------------------------------------------------------------
            | VARIANTS
            |--------------------------------------------------------------------------
            */

            'variants' =>
            $variants
                ->map(function ($variant) {

                    $effectivePrice =
                        $variant->effective_price;

                    $discount = 0;

                    if (
                        $variant->sale_price !== null &&
                        $variant->price >
                        $variant->sale_price
                    ) {

                        $discount = round(
                            (
                                (
                                    $variant->price -
                                    $variant->sale_price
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
                        (float) $variant->price,

                        'sale_price' =>
                        $variant->sale_price !== null
                            ? (float) $variant->sale_price
                            : null,

                        'effective_price' =>
                        (float) $effectivePrice,

                        'discount_percentage' =>
                        $discount,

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

            'stock' =>
            $totalStock,

            'sold_quantity' =>
            (int) (
                $product->sold_quantity ?? 0
            ),

            'thumbnail' =>
            $product->thumbnail_url,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | POPULAR PRODUCTS
    |--------------------------------------------------------------------------
    */

    public function popularProducts(
        Request $request
    ) {
        $request->validate([
            'latitude' =>
            'required|numeric',

            'longitude' =>
            'required|numeric',
        ]);

        $limit = 6;

        $availability =
            app(DeliveryAvailabilityService::class)
            ->check(
                $request->latitude,
                $request->longitude
            );

        if (!$availability['success']) {

            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' =>
                $availability['message'],

                'available_slots' =>
                $availability['slots'] ?? [],

                'count' => 0,
                'data' => []
            ]);
        }

        $availableZoneIds =
            $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {

            return response()->json([
                'success' => true,
                'message' =>
                'No products available for your location.',
                'count' => 0,
                'data' => []
            ]);
        }

        $orderedProducts =
            Product::with([
                'categories',
                'weightVariants'
            ])
            ->withSum(
                'orderItems as total_sold',
                'quantity'
            )
            ->where(
                'is_available',
                1
            )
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

        if ($orderedProducts->count() < $limit) {

            $remaining =
                $limit -
                $orderedProducts->count();

            $randomProducts =
                Product::with([
                    'categories',
                    'weightVariants'
                ])
                ->where(
                    'is_available',
                    1
                )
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

        $data =
            $products->map(function ($product) {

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

    /*
    |--------------------------------------------------------------------------
    | PRODUCT DETAILS
    |--------------------------------------------------------------------------
    */

    public function productDetails(
        Request $request,
        $id
    ) {
        $request->validate([
            'latitude' =>
            'required|numeric',

            'longitude' =>
            'required|numeric',
        ]);

        $availability =
            app(DeliveryAvailabilityService::class)
            ->check(
                $request->latitude,
                $request->longitude
            );

        if (!$availability['success']) {

            return response()->json([
                'success' => true,
                'delivery_available' => false,
                'message' =>
                $availability['message'],

                'available_slots' =>
                $availability['slots'] ?? [],

                'count' => 0,
                'data' => []
            ]);
        }

        $availableZoneIds =
            $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {

            return response()->json([
                'success' => true,
                'message' =>
                'Sorry, this product is not available in your delivery area.',
                'count' => 0,
                'data' => []
            ]);
        }

        $product = Product::with([
            'categories',
            'images',
            'weightVariants',
            'reviews.user',
            'cuttingStyles'
        ])
            ->where(
                'is_available',
                1
            )
            ->findOrFail($id);

        $variants =
            $product->weightVariants
            ->where(
                'is_available',
                true
            )
            ->values();

        $lowestVariant =
            $variants
            ->sortBy(function ($variant) {

                return $variant->effective_price;
            })
            ->first();

        $averageRating =
            round(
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

        $variantData =
            $variants->map(function ($variant) {

                $discount = 0;

                if (
                    $variant->sale_price !== null &&
                    $variant->price >
                    $variant->sale_price
                ) {

                    $discount = round(
                        (
                            (
                                $variant->price -
                                $variant->sale_price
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
                    (float) $variant->price,

                    'sale_price' =>
                    $variant->sale_price !== null
                        ? (float) $variant->sale_price
                        : null,

                    'effective_price' =>
                    (float) $variant->effective_price,

                    'discount_percentage' =>
                    $discount,

                    'stock' =>
                    (int) $variant->stock,

                    'is_available' =>
                    (bool) $variant->is_available,

                    'manage_stock' =>
                    (bool) $variant->manage_stock,

                    'stock_status' =>
                    $variant->stock_status,
                ];
            })->values();

        /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,

            'data' => [

                'id' =>
                $product->id,

                'name' =>
                $product->name,

                'description' =>
                $product->description,

                /*
                |--------------------------------------------------------------------------
                | LOWEST VARIANT VALUES
                |--------------------------------------------------------------------------
                */

                'price' =>
                $lowestVariant
                    ? (float) $lowestVariant->price
                    : null,

                'sale_price' =>
                $lowestVariant &&
                    $lowestVariant->sale_price !== null
                    ? (float) $lowestVariant->sale_price
                    : null,

                'lowest_price' =>
                $lowestVariant
                    ? (float) $lowestVariant->effective_price
                    : null,

                'weight' =>
                $lowestVariant
                    ? $lowestVariant->weight
                    : null,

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

                        return asset(
                            'storage/' .
                                ltrim(
                                    str_replace(
                                        'storage/',
                                        '',
                                        $image->image
                                    ),
                                    '/'
                                )
                        );
                    })
                    ->values(),

                /*
                |--------------------------------------------------------------------------
                | TOTAL STOCK
                |--------------------------------------------------------------------------
                */

                'stock' =>
                $variants->sum(
                    function ($variant) {

                        return (int) $variant->stock;
                    }
                ),

                /*
                |--------------------------------------------------------------------------
                | CUTTING STYLES
                |--------------------------------------------------------------------------
                */

                'cutting_styles' =>
                CuttingStyle::query()
                    ->select(
                        'id',
                        'name'
                    )
                    ->orderBy('name')
                    ->get(),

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

                'thumbnail' =>
                $product->thumbnail_url,
            ]
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | PRODUCT OPTIONS
    |--------------------------------------------------------------------------
    */

    public function productOptions(
        Product $product
    ) {
        try {

            $product->load([
                'weightVariants' => function ($query) {

                    $query->select(
                        'id',
                        'product_id',
                        'name',
                        'weight',
                        'price',
                        'sale_price',
                        'stock',
                        'is_available',
                        'manage_stock',
                        'stock_status'
                    );
                }
            ]);

            $cuttingStyles =
                CuttingStyle::select(
                    'id',
                    'name'
                )
                ->orderBy('name')
                ->get();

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
                    $product->weightVariants
                        ->map(function ($variant) {

                            return [

                                'id' =>
                                $variant->id,

                                'name' =>
                                $variant->name,

                                'weight' =>
                                $variant->weight,

                                'price' =>
                                (float) $variant->price,

                                'sale_price' =>
                                $variant->sale_price !== null
                                    ? (float) $variant->sale_price
                                    : null,

                                'stock' =>
                                (int) $variant->stock,

                                'is_available' =>
                                (bool) $variant->is_available,

                                'manage_stock' =>
                                (bool) $variant->manage_stock,

                                'stock_status' =>
                                $variant->stock_status,
                            ];
                        }),

                    'cutting_styles' =>
                    $cuttingStyles
                ]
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

    /*
    |--------------------------------------------------------------------------
    | HOME SECTIONS
    |--------------------------------------------------------------------------
    */

    public function homeSections(
        Request $request
    ) {
        try {

            $request->validate([
                'latitude' =>
                'required|numeric',

                'longitude' =>
                'required|numeric',
            ]);

            $availability =
                app(DeliveryAvailabilityService::class)
                ->check(
                    $request->latitude,
                    $request->longitude
                );

            if (!$availability['success']) {

                return response()->json([
                    'success' => true,
                    'delivery_available' => false,
                    'message' =>
                    $availability['message'],

                    'available_slots' =>
                    $availability['slots'] ?? [],

                    'count' => 0,
                    'data' => []
                ]);
            }

            $availableZoneIds =
                $availability['zone_ids'];

            if ($availableZoneIds->isEmpty()) {

                return response()->json([
                    'success' => true,
                    'message' =>
                    'No products available for your location.',
                    'data' => []
                ]);
            }

            $sections =
                HomeSection::with([
                    'products' => function ($query) use (
                        $availableZoneIds
                    ) {

                        $query
                            ->with([
                                'weightVariants'
                            ])
                            ->where(
                                'is_available',
                                1
                            )
                            ->whereHas(
                                'deliveryZones',
                                function ($q) use (
                                    $availableZoneIds
                                ) {

                                    $q->whereIn(
                                        'delivery_zones.id',
                                        $availableZoneIds
                                    );
                                }
                            );
                    },

                    'products.categories'
                ])
                ->where(
                    'is_active',
                    1
                )
                ->orderBy(
                    'sort_order'
                )
                ->get();

            $data =
                $sections->map(
                    function ($section) {

                        return [

                            'id' =>
                            $section->id,

                            'title' =>
                            $section->title,

                            'sub_title' =>
                            $section->sub_title,

                            'products' =>
                            $section->products
                                ->where(
                                    'is_available',
                                    1
                                )
                                ->values()
                                ->map(
                                    function ($product) {

                                        return $this
                                            ->mobileProductData(
                                                $product
                                            );
                                    }
                                )
                        ];
                    }
                );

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
}
