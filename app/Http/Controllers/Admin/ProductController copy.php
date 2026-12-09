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
                    'name',
                    // 'extra_charge'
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
    public function index(Request $request)
    {
        $products = Product::with([
            'categories',
            'images',
            'weightVariants',
            'inventories'
        ])

            ->when($request->filled('name'), function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->name . '%');
            })

            ->when($request->filled('category_id'), function ($q) use ($request) {
                $q->whereHas('categories', function ($sub) use ($request) {
                    $sub->where('categories.id', $request->category_id);
                });
            })

            ->when($request->manage_stock !== null && $request->manage_stock !== '', function ($q) use ($request) {
                $q->where('manage_stock', (int)$request->manage_stock);
            })

            ->when($request->filled('stock_status'), function ($q) use ($request) {
                $q->where('stock_status', $request->stock_status);
            })

            ->when($request->filled('price_from'), function ($q) use ($request) {
                $q->where('price', '>=', $request->price_from);
            })

            ->when($request->filled('price_to'), function ($q) use ($request) {
                $q->where('price', '<=', $request->price_to);
            })

            ->when($request->filled('sale_from'), function ($q) use ($request) {
                $q->where('sale_price', '>=', $request->sale_from);
            })

            ->when($request->filled('sale_to'), function ($q) use ($request) {
                $q->where('sale_price', '<=', $request->sale_to);
            })

            // Optional stock filter
            ->when($request->filled('stock_from'), function ($q) use ($request) {
                $q->whereHas('inventories', function ($sub) use ($request) {
                    $sub->selectRaw('product_id,SUM(stock) as total_stock')
                        ->groupBy('product_id')
                        ->havingRaw('SUM(stock) >= ?', [$request->stock_from]);
                });
            })

            ->when($request->filled('stock_to'), function ($q) use ($request) {
                $q->whereHas('inventories', function ($sub) use ($request) {
                    $sub->selectRaw('product_id,SUM(stock) as total_stock')
                        ->groupBy('product_id')
                        ->havingRaw('SUM(stock) <= ?', [$request->stock_to]);
                });
            })

            ->latest()
            ->paginate(20);

        $products->getCollection()->transform(function ($product) {

            $product->thumbnail = $product->thumbnail
                ? asset('storage/' . $product->thumbnail)
                : null;

            if ($product->images) {
                $product->images->transform(function ($image) {
                    $image->image = $image->image
                        ? asset('storage/' . $image->image)
                        : null;
                    return $image;
                });
            }

            if ($product->categories) {
                $product->categories->transform(function ($category) {
                    $category->image = $category->image
                        ? asset('storage/' . $category->image)
                        : null;
                    return $category;
                });
            }

            // Total inventory stock
            $product->total_stock = $product->inventories->sum('stock');

            return $product;
        });

        return response()->json([
            'status' => true,
            'data' => $products
        ]);
    }

    public function store(Request $request)
    {

        $validator = Validator::make($request->all(), [

            'category_ids' => 'required|array',
            'category_ids.*' => 'exists:categories,id',

            'delivery_zone_ids' => 'nullable|array',
            'delivery_zone_ids.*' => 'exists:delivery_zones,id',

            'cutting_styles' => 'nullable|array',

            'name' => 'required',
            'price' => 'required|numeric',
            'manage_stock' => 'required|boolean',

            'stock_status' => 'required|in:in_stock,out_of_stock',

            'zone_stock' => 'nullable|array',

            'zone_stock.*' => 'nullable|integer|min:0',

            'variants' => 'nullable|array',

            'variants.*.size' => 'nullable|string',

            'variants.*.weight' => 'nullable',

            'variants.*.price' => 'required|numeric',

            'variants.*.is_available' => 'nullable|boolean',
            'variants.*.manage_stock' => 'required|boolean',

            'variants.*.stock_status' => 'required|in:in_stock,out_of_stock',

        ]);

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {

            $thumbnail = null;

            if ($request->hasFile('thumbnail')) {

                $thumbnail = $request->file('thumbnail')
                    ->store('products', 'public');
            }

            /*
        |--------------------------------------------------------------------------
        | Generate Unique Slug
        |--------------------------------------------------------------------------
        */

            $baseSlug = Str::slug($request->name);
            $slug = $baseSlug;

            // $counter = 1;

            // while (Product::where('slug', $slug)->exists()) {

            //     $slug = $baseSlug . '-' . $counter;
            //     $counter++;
            // }

            //  print_r([
            //                 'name' => $request->name,
            //                 'slug' => $slug,
            //                 'description' => $request->description,
            //                 'price' => $request->price,
            //                 'sale_price' => $request->sale_price,
            //                 'weight' => $request->weight,
            //                 'unit' => $request->unit ?? 'kg',
            //                 'stock' => $request->stock,
            //                 'thumbnail' => $thumbnail,
            //                 'is_available' => $request->is_available ?? true,
            //                 'is_featured' => $request->is_featured ?? false
            //             ]);die();
            $product = Product::create([

                'name' => $request->name,

                'slug' => $slug,

                'description' => $request->description,

                'price' => $request->price,

                'sale_price' => $request->sale_price,

                'weight' => $request->weight,

                'unit' => $request->unit ?? 'kg',

                'manage_stock' => $request->manage_stock,

                'stock_status' => $request->stock_status,

                'thumbnail' => $thumbnail,

                'is_available' => $request->boolean('is_available'),

                'is_featured' => $request->boolean('is_featured'),
            ]);



            /*
            |--------------------------------------------------------------------------
            | Attach Multiple Categories
            |--------------------------------------------------------------------------
            */

            $product->categories()->attach($request->category_ids);


            if ($request->filled('delivery_zone_ids')) {

                $product->deliveryZones()->attach(
                    $request->delivery_zone_ids
                );
                foreach ($request->delivery_zone_ids as $zoneId) {

                    ZoneInventory::create([

                        'delivery_zone_id' => $zoneId,

                        'product_id' => $product->id,

                        'stock' => $request->zone_stock[$zoneId] ?? 0
                    ]);
                }
            }
            /*
            |--------------------------------------------------------------------------
            | Variants
            |--------------------------------------------------------------------------
            */
            if ($request->variants && is_array($request->variants)) {

                foreach ($request->variants as $variant) {

                    $productVariant = ProductVariant::create([

                        'product_id' => $product->id,

                        'size' => $variant['size'] ?? null,

                        'weight' => $variant['weight'] ?? null,

                        'price' => $variant['price'],

                        'stock' => 0,

                        'is_available' => $variant['is_available'] ?? true,
                        'manage_stock' => $variant['manage_stock'] ?? 1,
                        'stock_status' => $variant['stock_status'] ?? 'in_stock',
                    ]);

                    foreach ($request->delivery_zone_ids as $zoneId) {

                        ZoneInventory::create([

                            'delivery_zone_id' => $zoneId,

                            'product_id' => $product->id,

                            'product_variant_id' => $productVariant->id,

                            'stock' => $variant['zone_stock'][$zoneId] ?? 0
                        ]);
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Multiple Images
            |--------------------------------------------------------------------------
            */

            if ($request->hasFile('images')) {

                foreach ($request->file('images') as $image) {

                    $path = $image->store('products', 'public');

                    ProductImage::create([
                        'product_id' => $product->id,
                        'image' => $path
                    ]);
                }
            }
            if ($request->filled('cutting_styles')) {

                $cuttingStyles = [];

                foreach ($request->cutting_styles as $style) {

                    $cuttingStyles[$style['id']] = [
                        'extra_charge' => $style['extra_charge'] ?? 0
                    ];
                }

                $product->cuttingStyles()->attach(
                    $cuttingStyles
                );
            }
            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Product created successfully',
                'data' => $product->load([
                    'categories',
                    'images',
                    'weightVariants',
                    'deliveryZones',
                    'cuttingStyles'
                ])
            ]);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ]);
        }
    }
    public function update(Request $request, $id)
    {

        $product = Product::findOrFail($id);

        $validator = Validator::make($request->all(), [

            'category_ids' => 'required|array',
            'category_ids.*' => 'exists:categories,id',

            'delivery_zone_ids' => 'nullable|array',
            'delivery_zone_ids.*' => 'exists:delivery_zones,id',

            'cutting_styles' => 'nullable|array',

            'name' => 'required',
            'price' => 'required|numeric',
            'manage_stock' => 'required|boolean',

            'stock_status' => 'required|in:in_stock,out_of_stock',

            'zone_stock' => 'nullable|array',

            'zone_stock.*' => 'nullable|integer|min:0',

            'variants' => 'nullable|array',

            'variants.*.size' => 'nullable|string',

            'variants.*.weight' => 'nullable',

            'variants.*.price' => 'required|numeric',

            'variants.*.is_available' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {

            return response()->json([
                'status' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();

        try {

            $thumbnail = $product->thumbnail;

            if ($request->hasFile('thumbnail')) {

                $thumbnail = $request->file('thumbnail')
                    ->store('products', 'public');
            }

            $baseSlug = Str::slug($request->name);
            $slug = $baseSlug;

            $count = Product::where('slug', 'LIKE', "{$baseSlug}%")
                ->where('id', '!=', $product->id)
                ->count();

            if ($count > 0) {
                $slug = $baseSlug . '-' . ($count + 1);
            }

            $product->update([
                'name' => $request->name,
                'slug' => $slug,
                'description' => $request->description,
                'price' => $request->price,
                'sale_price' => $request->sale_price,
                'weight' => $request->weight,
                'unit' => $request->unit ?? 'kg',

                'manage_stock' => $request->manage_stock,
                'stock_status' => $request->stock_status,

                'thumbnail' => $thumbnail,

                'is_available' => $request->boolean('is_available'),
                'is_featured' => $request->boolean('is_featured'),
            ]);

            /*
        |--------------------------------------------------------------------------
        | Categories
        |--------------------------------------------------------------------------
        */

            $product->categories()->sync($request->category_ids);

            /*
        |--------------------------------------------------------------------------
        | Delivery Zones
        |--------------------------------------------------------------------------
        */

            $product->deliveryZones()->sync(
                $request->delivery_zone_ids ?? []
            );

            /*
        |--------------------------------------------------------------------------
        | Product Inventory
        |--------------------------------------------------------------------------
        */

            ZoneInventory::where('product_id', $product->id)
                ->whereNull('product_variant_id')
                ->delete();

            if ($request->filled('delivery_zone_ids')) {

                foreach ($request->delivery_zone_ids as $zoneId) {

                    ZoneInventory::updateOrCreate(

                        [
                            'product_id' => $product->id,
                            'delivery_zone_id' => $zoneId,
                            'product_variant_id' => null
                        ],

                        [
                            'stock' => $request->zone_stock[$zoneId] ?? 0
                        ]
                    );
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Variants
        |--------------------------------------------------------------------------
        */
            /*
        |--------------------------------------------------------------------------
        | Variants
        |--------------------------------------------------------------------------
        */

            $product->weightVariants()->delete();

            ZoneInventory::where('product_id', $product->id)
                ->whereNotNull('product_variant_id')
                ->delete();

            if ($request->variants && is_array($request->variants)) {

                foreach ($request->variants as $variant) {

                    $productVariant = ProductVariant::create([

                        'product_id'   => $product->id,
                        'size'         => $variant['size'] ?? null,
                        'weight'       => $variant['weight'] ?? null,
                        'price'        => $variant['price'],
                        'stock'        => 0,
                        'is_available' => $variant['is_available'] ?? 1,

                    ]);

                    foreach ($request->delivery_zone_ids as $zoneId) {

                        ZoneInventory::updateOrCreate(

                            [
                                'product_id'         => $product->id,
                                'delivery_zone_id'   => $zoneId,
                                'product_variant_id' => $productVariant->id
                            ],

                            [
                                'stock' => $variant['zone_stock'][$zoneId] ?? 0
                            ]
                        );
                    }
                }
            }

            /*
        |--------------------------------------------------------------------------
        | New Images
        |--------------------------------------------------------------------------
        */

            if ($request->hasFile('images')) {

                foreach ($request->file('images') as $image) {

                    $path = $image->store('products', 'public');

                    ProductImage::create([
                        'product_id' => $product->id,
                        'image' => $path
                    ]);
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Cutting Styles
        |--------------------------------------------------------------------------
        */

            $cuttingStyles = [];

            if ($request->filled('cutting_styles')) {

                foreach ($request->cutting_styles as $style) {

                    $cuttingStyles[$style['id']] = [
                        'extra_charge' => $style['extra_charge'] ?? 0
                    ];
                }
            }

            $product->cuttingStyles()->sync($cuttingStyles);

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
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ], 500);
        }
    }
    private function generateUniqueSlug($model, $name)
    {
        $slug = Str::slug($name);

        $originalSlug = $slug;

        $count = 1;

        while ($model::where('slug', $slug)->exists()) {

            $slug = $originalSlug . '-' . $count;

            $count++;
        }

        return $slug;
    }
    public function show($id)
    {
        $product = Product::with([
            'categories',
            'images',
            'weightVariants'
        ])
            ->findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $product
        ]);
    }



    public function deleteThumbnail(Product $product)
    {
        try {

            if ($product->thumbnail) {

                Storage::disk('public')->delete($product->thumbnail);

                $product->update([
                    'thumbnail' => null
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Thumbnail deleted successfully.'
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function deleteGalleryImage(ProductImage $image)
    {
        try {

            if ($image->image) {

                Storage::disk('public')->delete($image->image);
            }

            $image->delete();

            return response()->json([
                'status' => true,
                'message' => 'Image deleted successfully.'
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function destroy($id)
    {
        $product = Product::findOrFail($id);

        $product->delete();

        return response()->json([
            'status' => true,
            'message' => 'Product deleted successfully'
        ]);
    }

    public function changeStatus(Request $request)
    {
        $request->validate([
            'id' => 'required',
            'status' => 'required|boolean'
        ]);

        $product = Product::findOrFail($request->id);

        $product->is_available = $request->status;

        $product->save();

        return response()->json([
            'status' => true,
            'message' => 'Status updated successfully'
        ]);
    }

    // =============================  MOBILE APP API ==============================

    public function products(Request $request)
    {
        $request->validate([
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);



        $userLat = $request->latitude;
        $userLng = $request->longitude;

        $availability = app(DeliveryAvailabilityService::class)
            ->check($request->latitude, $request->longitude);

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
        $categoryId = $request->category_id;

        // $query = Product::with('categories')
        //     ->withSum('orderItems as sold_quantity', 'quantity')
        //     ->where('is_available', 1);
        $query = Product::with('categories')
            ->withSum('orderItems as sold_quantity', 'quantity')
            ->where('is_available', 1)
            ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
                $q->whereIn('delivery_zones.id', $availableZoneIds);
            });


        /*
        |--------------------------------------------------------------------------
        | Search Filter (Product Name / Category)
        |--------------------------------------------------------------------------
        */
        if ($request->filled('search')) {

            $search = trim($request->search);

            $query->where(function ($q) use ($search) {

                // Search by product name
                $q->where('name', 'LIKE', "%{$search}%")

                    // Search by category name
                    ->orWhereHas('categories', function ($category) use ($search) {
                        $category->where('name', 'LIKE', "%{$search}%");
                    });
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Category Filter
        |--------------------------------------------------------------------------
        */
        if ($categoryId) {
            $query->whereHas('categories', function ($q) use ($categoryId) {
                $q->where('categories.id', $categoryId);
            });
        }


        /*
        |--------------------------------------------------------------------------
        | Home Section Filter
        |--------------------------------------------------------------------------
        |
        | Example:
        | /api/products?home_section_id=1
        |
        */
        if ($request->filled('home_section_id')) {

            $query->whereHas('homeSections', function ($q) use ($request) {
                $q->where('home_sections.id', $request->home_section_id);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Price Filter
        |--------------------------------------------------------------------------
        */
        if ($request->filled('min_price')) {
            $query->where(function ($q) use ($request) {
                $q->where('sale_price', '>=', $request->min_price)
                    ->orWhere(function ($sub) use ($request) {
                        $sub->whereNull('sale_price')
                            ->where('price', '>=', $request->min_price);
                    });
            });
        }

        if ($request->filled('max_price')) {
            $query->where(function ($q) use ($request) {
                $q->where('sale_price', '<=', $request->max_price)
                    ->orWhere(function ($sub) use ($request) {
                        $sub->whereNull('sale_price')
                            ->where('price', '<=', $request->max_price);
                    });
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Availability Filter
        |--------------------------------------------------------------------------
        */
        if ($request->availability == 'in_stock') {
            $query->where('stock', '>', 0);
        }

        if ($request->availability == 'out_of_stock') {
            $query->where('stock', '<=', 0);
        }

        /*
        |--------------------------------------------------------------------------
        | Sorting
        |--------------------------------------------------------------------------
        */
        switch ($request->sort_by) {

            case 'price_low_high':
                $query->orderByRaw('COALESCE(sale_price, price) ASC');
                break;

            case 'price_high_low':
                $query->orderByRaw('COALESCE(sale_price, price) DESC');
                break;

            case 'newest':
                $query->latest();
                break;

            case 'most_discounted':
                $query->orderByRaw('
                ((price - COALESCE(sale_price, price)) / price) DESC
            ');
                break;

            case 'popular':
            case 'popularity':
                $query->orderByDesc('sold_quantity');
                break;

            default:
                $query->orderBy('id', 'desc');
                break;
        }

        $products = $query->get();

        $data = $products->map(function ($product) {

            $discountPercentage = 0;

            if (
                $product->sale_price &&
                $product->sale_price > 0 &&
                $product->price > $product->sale_price
            ) {
                $discountPercentage = round(
                    (($product->price - $product->sale_price)
                        / $product->price) * 100
                );
            }

            return [
                'id' => $product->id,
                'name' => $product->name,

                'categories' => $product->categories->map(function ($category) {
                    return [
                        'id' => $category->id,
                        'name' => $category->name,
                    ];
                })->values(),

                'price' => (float) $product->price,

                'sale_price' => $product->sale_price
                    ? (float) $product->sale_price
                    : null,

                'discount_percentage' => $discountPercentage,

                'weight' => $product->weight,
                'unit' => $product->unit,

                'stock' => $product->stock,

                'sold_quantity' => (int) ($product->sold_quantity ?? 0),

                'thumbnail' => $product->thumbnail_url,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Products fetched successfully',
            'count' => $data->count(),
            'data' => $data
        ]);
    }
    public function popularProducts(Request $request)
    {
        $request->validate([
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        $limit = 6;

        $userLat = $request->latitude;
        $userLng = $request->longitude;

        // Find delivery zones for current location
        $availability = app(DeliveryAvailabilityService::class)
            ->check($request->latitude, $request->longitude);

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

        // Get top selling products in available zones
        $orderedProducts = Product::with('categories')
            ->withSum('orderItems as total_sold', 'quantity')
            ->where('is_available', 1)
            ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
                $q->whereIn('delivery_zones.id', $availableZoneIds);
            })
            ->orderByDesc('total_sold')
            ->limit($limit)
            ->get();

        // Fill remaining with random products from same zones
        if ($orderedProducts->count() < $limit) {

            $remaining = $limit - $orderedProducts->count();

            $randomProducts = Product::with('categories')
                ->where('is_available', 1)
                ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
                    $q->whereIn('delivery_zones.id', $availableZoneIds);
                })
                ->whereNotIn('id', $orderedProducts->pluck('id'))
                ->inRandomOrder()
                ->limit($remaining)
                ->get();

            $products = $orderedProducts->concat($randomProducts);
        } else {

            $products = $orderedProducts;
        }

        // If no ordered products found, return random products from same zones
        if ($products->isEmpty()) {

            $products = Product::with('categories')
                ->where('is_available', 1)
                ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
                    $q->whereIn('delivery_zones.id', $availableZoneIds);
                })
                ->inRandomOrder()
                ->limit($limit)
                ->get();
        }

        $data = $products->map(function ($product) {

            $discountPercentage = 0;

            if (
                $product->sale_price &&
                $product->sale_price > 0 &&
                $product->price > $product->sale_price
            ) {
                $discountPercentage = round(
                    (($product->price - $product->sale_price) / $product->price) * 100
                );
            }

            return [
                'id' => $product->id,
                'name' => $product->name,

                'categories' => $product->categories->map(function ($category) {
                    return [
                        'id' => $category->id,
                        'name' => $category->name,
                    ];
                })->values(),

                'price' => (float) $product->price,
                'sale_price' => $product->sale_price
                    ? (float) $product->sale_price
                    : null,
                'discount_percentage' => $discountPercentage,
                'weight' => $product->weight,
                'unit' => $product->unit,
                'thumbnail' => $product->thumbnail_url,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Popular products fetched successfully.',
            'count' => $data->count(),
            'data' => $data,
        ]);
    }



    public function productDetails(Request $request, $id)
    {

        $request->validate([
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);



        $userLat = $request->latitude;
        $userLng = $request->longitude;

        $availability = app(DeliveryAvailabilityService::class)
            ->check($request->latitude, $request->longitude);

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
                'message' => 'Sorry, this product is not available in your delivery area.',
                'count' => 0,
                'data' => []
            ]);
        }

        $product = Product::with([
            'categories',
            'images',
            'weightVariants',
            'reviews.user'
        ])
            ->where('is_available', 1)
            ->findOrFail($id);

        $discountPercentage = 0;

        if (
            $product->sale_price &&
            $product->price > $product->sale_price
        ) {
            $discountPercentage = round(
                (($product->price - $product->sale_price) / $product->price) * 100
            );
        }

        $avgRating = round(
            $product->reviews()
                ->where('status', 1)
                ->avg('rating'),
            1
        );

        return response()->json([
            'success' => true,
            'data' => [

                'id' => $product->id,

                'name' => $product->name,

                'description' => $product->description,

                'price' => (float) $product->price,

                'sale_price' => $product->sale_price
                    ? (float) $product->sale_price
                    : null,

                'discount_percentage' => $discountPercentage,

                'weight' => $product->weight,

                'unit' => $product->unit,

                'stock' => $product->stock,

                'thumbnail' => $product->thumbnail_url,

                'categories' => $product->categories
                    ->pluck('name')
                    ->values(),

                'gallery_images' => $product->images
                    ->map(function ($image) {
                        return asset('storage/' . $image->image);
                    })
                    ->values(),

                // PRODUCT-SPECIFIC WEIGHT VARIANTS
                'weight_variants' => $product->weightVariants
                    ->map(function ($variant) {

                        return [
                            'id' => $variant->id,
                            'weight' => $variant->weight,
                            'price' => (float) $variant->price,
                            'stock' => (int) $variant->stock,
                        ];
                    })
                    ->values(),

                // COMMON CUTTING STYLES
                'cutting_styles' => CuttingStyle::query()
                    ->select('id', 'name')
                    ->orderBy('name')
                    ->get(),

                'average_rating' => $avgRating ?: 0,

                'review_count' => $product->reviews
                    ->where('status', 1)
                    ->count(),

                'reviews' => $product->reviews
                    ->where('status', 1)
                    ->map(function ($review) {

                        return [
                            'id' => $review->id,
                            'customer_name' => $review->user->name ?? '',
                            'rating' => $review->rating,
                            'review' => $review->review,
                            'created_at' => $review->created_at
                                ? $review->created_at->format('d M Y')
                                : null,
                        ];
                    })
                    ->values(),
            ]
        ]);
    }
    // public function products2(Request $request)
    // {
    //     $request->validate([
    //         'latitude'       => 'required|numeric',
    //         'longitude'      => 'required|numeric',
    //         'home_section_id' => 'nullable|exists:home_sections,id',
    //     ]);

    //     $userLat = $request->latitude;
    //     $userLng = $request->longitude;

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Available Delivery Zones
    //     |--------------------------------------------------------------------------
    //     */

    //     $availableZoneIds = DeliveryZone::select('id')
    //         ->where('is_active', 1)
    //         ->whereRaw("
    //         (
    //             6371 * acos(
    //                 cos(radians(?))
    //                 * cos(radians(latitude))
    //                 * cos(radians(longitude) - radians(?))
    //                 + sin(radians(?))
    //                 * sin(radians(latitude))
    //             )
    //         ) <= max_distance_km
    //     ", [
    //             $userLat,
    //             $userLng,
    //             $userLat
    //         ])
    //         ->pluck('id');

    //     if ($availableZoneIds->isEmpty()) {
    //         return response()->json([
    //             'success' => true,
    //             'message' => 'No products available for your location.',
    //             'count' => 0,
    //             'data' => []
    //         ]);
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Product Query
    //     |--------------------------------------------------------------------------
    //     */

    //     $query = Product::with([
    //         'categories',
    //         'homeSections:id,title'
    //     ])
    //         ->withSum('orderItems as sold_quantity', 'quantity')
    //         ->where('is_available', 1)
    //         ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
    //             $q->whereIn('delivery_zones.id', $availableZoneIds);
    //         });

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Home Section Filter
    //     |--------------------------------------------------------------------------
    //     */

    //     if ($request->filled('home_section_id')) {

    //         $query->whereHas('homeSections', function ($q) use ($request) {
    //             $q->where('home_sections.id', $request->home_section_id);
    //         });
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Search
    //     |--------------------------------------------------------------------------
    //     */

    //     if ($request->filled('search')) {

    //         $search = trim($request->search);

    //         $query->where(function ($q) use ($search) {

    //             $q->where('name', 'LIKE', "%{$search}%")

    //                 ->orWhereHas('categories', function ($category) use ($search) {
    //                     $category->where('name', 'LIKE', "%{$search}%");
    //                 });
    //         });
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Category Filter
    //     |--------------------------------------------------------------------------
    //     */

    //     if ($request->filled('category_id')) {

    //         $query->whereHas('categories', function ($q) use ($request) {
    //             $q->where('categories.id', $request->category_id);
    //         });
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Price Filter
    //     |--------------------------------------------------------------------------
    //     */

    //     if ($request->filled('min_price')) {

    //         $query->where(function ($q) use ($request) {

    //             $q->where('sale_price', '>=', $request->min_price)

    //                 ->orWhere(function ($sub) use ($request) {

    //                     $sub->whereNull('sale_price')
    //                         ->where('price', '>=', $request->min_price);
    //                 });
    //         });
    //     }

    //     if ($request->filled('max_price')) {

    //         $query->where(function ($q) use ($request) {

    //             $q->where('sale_price', '<=', $request->max_price)

    //                 ->orWhere(function ($sub) use ($request) {

    //                     $sub->whereNull('sale_price')
    //                         ->where('price', '<=', $request->max_price);
    //                 });
    //         });
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Stock Filter
    //     |--------------------------------------------------------------------------
    //     */

    //     if ($request->availability == 'in_stock') {
    //         $query->where('stock', '>', 0);
    //     }

    //     if ($request->availability == 'out_of_stock') {
    //         $query->where('stock', '<=', 0);
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Sorting
    //     |--------------------------------------------------------------------------
    //     */

    //     switch ($request->sort_by) {

    //         case 'price_low_high':
    //             $query->orderByRaw('COALESCE(sale_price, price) ASC');
    //             break;

    //         case 'price_high_low':
    //             $query->orderByRaw('COALESCE(sale_price, price) DESC');
    //             break;

    //         case 'newest':
    //             $query->latest();
    //             break;

    //         case 'most_discounted':
    //             $query->orderByRaw('((price - COALESCE(sale_price, price)) / price) DESC');
    //             break;

    //         case 'popular':
    //         case 'popularity':
    //             $query->orderByDesc('sold_quantity');
    //             break;

    //         default:
    //             $query->latest();
    //             break;
    //     }

    //     $products = $query->get();

    //     $data = $products->map(function ($product) {

    //         $discountPercentage = 0;

    //         if (
    //             $product->sale_price &&
    //             $product->price > $product->sale_price
    //         ) {
    //             $discountPercentage = round(
    //                 (($product->price - $product->sale_price) / $product->price) * 100
    //             );
    //         }

    //         return [

    //             'id' => $product->id,

    //             'name' => $product->name,

    //             'categories' => $product->categories->map(function ($category) {
    //                 return [
    //                     'id' => $category->id,
    //                     'name' => $category->name,
    //                 ];
    //             })->values(),

    //             'price' => (float) $product->price,

    //             'sale_price' => $product->sale_price
    //                 ? (float) $product->sale_price
    //                 : null,

    //             'discount_percentage' => $discountPercentage,

    //             'weight' => $product->weight,

    //             'unit' => $product->unit,

    //             'stock' => $product->stock,

    //             'sold_quantity' => (int) ($product->sold_quantity ?? 0),

    //             'thumbnail' => $product->thumbnail_url,

    //             // Home Section Information
    //             'is_home_section_product' => $product->homeSections->isNotEmpty(),

    //             'home_sections' => $product->homeSections->map(function ($section) {
    //                 return [
    //                     'id' => $section->id,
    //                     'title' => $section->title,
    //                 ];
    //             })->values(),
    //         ];
    //     });

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Products fetched successfully',
    //         'count' => $data->count(),
    //         'data' => $data,
    //     ]);
    // }





    public function productOptions(Product $product)
    {
        try {
            $product->load([
                'weightVariants' => function ($query) {
                    $query->select(
                        'id',
                        'product_id',
                        'weight',
                        'price',
                        'stock',
                        'is_available'
                    );
                }
            ]);

            $cuttingStyles = CuttingStyle::select(
                'id',
                'name'
            )->orderBy('name')->get();

            return response()->json([
                'status' => true,
                'message' => 'Product options fetched successfully',
                'data' => [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'weight_variants' => $product->weightVariants->map(function ($variant) {
                        return [
                            'id' => $variant->id,
                            'name' => $variant->name,
                            'weight' => $variant->weight,
                            'price' => (float) $variant->price,
                            'stock' => $variant->stock,
                            'is_available' => (bool) $variant->is_available,
                        ];
                    }),
                    'cutting_styles' => $cuttingStyles
                ]
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    public function homeSections(Request $request)
    {

        try {
            $request->validate([
                'latitude' => 'required|numeric',
                'longitude' => 'required|numeric',
            ]);

            $userLat = $request->latitude;
            $userLng = $request->longitude;

            $availability = app(DeliveryAvailabilityService::class)
                ->check($request->latitude, $request->longitude);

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
                    'data' => []
                ]);
            }


            $sections = HomeSection::with([
                'products' => function ($query) use ($availableZoneIds) {
                    $query->where('is_available', 1)
                        ->whereHas('deliveryZones', function ($q) use ($availableZoneIds) {
                            $q->whereIn('delivery_zones.id', $availableZoneIds);
                        });
                },
                'products.categories'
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
                        ->where('is_available', 1)
                        ->values()
                        ->map(function ($product) {

                            $discountPercentage = 0;

                            if (
                                $product->sale_price &&
                                $product->sale_price > 0 &&
                                $product->price > $product->sale_price
                            ) {
                                $discountPercentage = round(
                                    (($product->price - $product->sale_price) / $product->price) * 100
                                );
                            }

                            return [
                                'id' => $product->id,
                                'name' => $product->name,

                                'categories' => $product->categories->map(function ($category) {
                                    return [
                                        'id' => $category->id,
                                        'name' => $category->name,
                                    ];
                                })->values(),

                                'price' => (float) $product->price,

                                'sale_price' => $product->sale_price
                                    ? (float) $product->sale_price
                                    : null,

                                'discount_percentage' => $discountPercentage,

                                'weight' => $product->weight,

                                'unit' => $product->unit,

                                'thumbnail' => $product->thumbnail_url,
                            ];
                        })
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Home sections fetched successfully',
                'data' => $data
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function geteditdata($id)
    {
        $product = Product::with([
            'categories',
            'images',
            'weightVariants',
            'deliveryZones',
            'cuttingStyles',
            'inventories'
        ])->findOrFail($id);

        /*
    |--------------------------------------------------------------------------
    | Thumbnail URL
    |--------------------------------------------------------------------------
    */
        $product->thumbnail = $product->thumbnail
            ? asset('storage/' . ltrim(str_replace('storage/', '', $product->thumbnail), '/'))
            : null;

        /*
    |--------------------------------------------------------------------------
    | Gallery Images
    |--------------------------------------------------------------------------
    */
        $product->images->transform(function ($image) {

            $image->image_url = $image->image
                ? asset('storage/' . ltrim(str_replace('storage/', '', $image->image), '/'))
                : null;

            return $image;
        });

        /*
    |--------------------------------------------------------------------------
    | Category Images
    |--------------------------------------------------------------------------
    */
        $product->categories->transform(function ($category) {

            $category->image_url = $category->image
                ? asset('storage/' . ltrim(str_replace('storage/', '', $category->image), '/'))
                : null;

            return $category;
        });

        /*
    |--------------------------------------------------------------------------
    | Product Zone Stock
    |--------------------------------------------------------------------------
    */
        $product->zone_stock = ZoneInventory::where('product_id', $product->id)
            ->whereNull('product_variant_id')
            ->pluck('stock', 'delivery_zone_id');

        /*
    |--------------------------------------------------------------------------
    | Variant Zone Stock
    |--------------------------------------------------------------------------
    */
        $product->weightVariants->transform(function ($variant) {

            $variant->zone_stock = ZoneInventory::where('product_variant_id', $variant->id)
                ->pluck('stock', 'delivery_zone_id');

            return $variant;
        });

        return response()->json([
            'status' => true,
            'data'   => $product
        ]);
    }
   public function updateVariantStockStatus(
    Request $request,
    $id
) {
    $validated = $request->validate([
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
            | OUT OF STOCK
            |--------------------------------------------------------------------------
            */

            if (
                $validated['stock_status'] ===
                'out_of_stock'
            ) {

                /*
                | Set EVERY store/zone quantity
                | for this variant to zero.
                */

                ZoneInventory::where(
                    'product_variant_id',
                    $variant->id
                )->update([
                    'stock' => 0
                ]);

                /*
                | Update variant cached values.
                */

                $variant->update([
                    'stock' => 0,
                    'stock_status' => 'out_of_stock',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | IN STOCK
            |--------------------------------------------------------------------------
            |
            | Don't create/add stock automatically.
            | Calculate from existing store quantities.
            |
            */

            else {

                $totalStock = ZoneInventory::where(
                    'product_variant_id',
                    $variant->id
                )->sum('stock');

                $totalStock = (int) $totalStock;

                $variant->update([
                    'stock' => $totalStock,

                    'stock_status' =>
                        $totalStock > 0
                            ? 'in_stock'
                            : 'out_of_stock',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Reload inventories
            |--------------------------------------------------------------------------
            */

            $variant->load([
                'inventories.zone'
            ]);

            return response()->json([
                'success' => true,

                'message' =>
                    $validated['stock_status'] === 'out_of_stock'
                        ? 'Variant marked as out of stock. All store stock has been set to 0.'
                        : 'Variant stock status updated successfully.',

                'data' => [
                    'variant' => $variant,

                    'stock' =>
                        (int) $variant->stock,

                    'stock_status' =>
                        $variant->stock_status,
                ],
            ]);
        });

    } catch (\Throwable $e) {

        \Log::error(
            'Variant stock status update failed',
            [
                'variant_id' => $id,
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
                    : null
        ], 500);
    }
}
    public function changeManageStock(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:products,id',
            'manage_stock' => 'required|boolean'
        ]);

        $product = Product::findOrFail($request->id);

        $product->update([
            'manage_stock' => $request->manage_stock
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Inventory setting updated successfully'
        ]);
    }
}
