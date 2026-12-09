<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Category;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use App\Models\DeliveryZone;
use App\Services\DeliveryAvailabilityService;

class CategoryController extends Controller
{

    public function index()
    {
        $categories = Category::latest()->paginate(20);

        $categories->getCollection()->transform(function ($category) {

            $category->image = $category->image
                ? asset('storage/' . $category->image)
                : null;

            return $category;
        });

        return response()->json([
            'status' => true,
            'data' => $categories
        ]);
    }

    public function store(Request $request)
    {

        $request->validate([
            'name' => 'required',
            'image' => 'nullable|image'
        ]);

        $image = null;

        if ($request->hasFile('image')) {

            $image = $request->file('image')
                ->store('categories', 'public');
        }

        $category = Category::create([
            'name' => $request->name,
            'slug' => Str::slug($request->name),
            'image' => $image,
            'is_active' => $request->is_active ?? true,
            'sort_order' => $request->sort_order ?? 0
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Category created successfully',
            'data' => $category
        ]);
    }

    public function show($id)
    {
        $category = Category::findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $category
        ]);
    }

    public function update(Request $request, $id)
    {
        $category = Category::findOrFail($id);

        $request->validate([
            'name' => 'required'
        ]);

        $image = $category->image;

        if ($request->hasFile('image')) {

            $image = $request->file('image')
                ->store('categories', 'public');
        }

        $category->update([
            'name' => $request->name,
            'slug' => Str::slug($request->name),
            'image' => $image,
            'is_active' => $request->is_active,
            'sort_order' => $request->sort_order
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Category updated successfully'
        ]);
    }

    public function destroy($id)
    {
        $category = Category::findOrFail($id);

        $category->delete();

        return response()->json([
            'status' => true,
            'message' => 'Category deleted successfully'
        ]);
    }

    // ========================= MOBILE APP APIS ==============================

    public function list(Request $request)
    {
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
                (float) $request->latitude,
                (float) $request->longitude
            );

        if (!$availability['success']) {
            return response()->json([
                'success'           => true,
                'delivery_available' => false,
                'message'           => $availability['message'],
                'count'             => 0,
                'data'              => []
            ]);
        }

        $availableZoneIds = $availability['zone_ids'];

        if ($availableZoneIds->isEmpty()) {
            return response()->json([
                'success'            => true,
                'delivery_available' => false,
                'message'            => 'No delivery zone available for your location.',
                'count'              => 0,
                'data'               => []
            ]);
        }

        /*
    |--------------------------------------------------------------------------
    | CATEGORY QUERY
    |--------------------------------------------------------------------------
    |
    | Product availability is now controlled by product_variants.is_available
    |
    */

        $query = Category::withCount([
            'products' => function ($q) use ($availableZoneIds) {

                // Product must have at least one available variant
                $q->whereHas('weightVariants', function ($variant) {
                    $variant->where('is_available', 1);
                })

                    // Product must be available in user's delivery zone
                    ->whereHas('deliveryZones', function ($zone) use ($availableZoneIds) {
                        $zone->whereIn(
                            'delivery_zones.id',
                            $availableZoneIds
                        );
                    });
            }
        ])
            ->where('is_active', 1)

            // Only categories having available products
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
            ->orderBy('sort_order');

        /*
    |--------------------------------------------------------------------------
    | LIMIT
    |--------------------------------------------------------------------------
    */

        $limit = $request->limit;

        if ($limit && $limit !== 'all') {
            $categories = $query
                ->limit((int) $limit)
                ->get();
        } else {
            $categories = $query->get();
        }

        /*
    |--------------------------------------------------------------------------
    | DEFAULT IMAGE
    |--------------------------------------------------------------------------
    */

        $defaultImage = asset('mastya.png');

        /*
    |--------------------------------------------------------------------------
    | RESPONSE DATA
    |--------------------------------------------------------------------------
    */

        $data = $categories->map(function ($category) use ($defaultImage) {

            return [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,

                'image' => $category->image
                    ? asset('storage/' . ltrim($category->image, '/'))
                    : $defaultImage,

                'product_count' => $category->products_count,
            ];
        });

        return response()->json([
            'success'            => true,
            'delivery_available' => true,
            'message'            => 'Categories fetched successfully',
            'count'              => $data->count(),
            'data'               => $data
        ]);
    }
    public function weblist(Request $request)
    {
        /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    |
    | Latitude / longitude are intentionally NOT required.
    |
    */

        $request->validate([
            'limit' => 'nullable',
        ]);

        /*
    |--------------------------------------------------------------------------
    | CATEGORY QUERY
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    |
    | No delivery-zone filtering.
    | No latitude/longitude.
    | No DeliveryAvailabilityService.
    |
    | A category is included when it has at least one product with
    | an available weight variant.
    |
    */

        $query = Category::withCount([
            'products' => function ($q) {

                /*
            |--------------------------------------------------------------------------
            | PRODUCT MUST HAVE AT LEAST ONE AVAILABLE VARIANT
            |--------------------------------------------------------------------------
            */

                $q->whereHas(
                    'weightVariants',
                    function ($variant) {

                        $variant->where(
                            'is_available',
                            1
                        );
                    }
                );
            }
        ])

            /*
    |--------------------------------------------------------------------------
    | ACTIVE CATEGORIES ONLY
    |--------------------------------------------------------------------------
    */

            ->where(
                'is_active',
                1
            )

            /*
    |--------------------------------------------------------------------------
    | ONLY CATEGORIES HAVING AVAILABLE PRODUCTS
    |--------------------------------------------------------------------------
    */

            ->whereHas(
                'products',
                function ($q) {

                    $q->whereHas(
                        'weightVariants',
                        function ($variant) {

                            $variant->where(
                                'is_available',
                                1
                            );
                        }
                    );
                }
            )

            /*
    |--------------------------------------------------------------------------
    | SORT
    |--------------------------------------------------------------------------
    */

            ->orderBy(
                'sort_order',
                'ASC'
            );

        /*
    |--------------------------------------------------------------------------
    | LIMIT
    |--------------------------------------------------------------------------
    */

        $limit = $request->limit;

        if (
            $limit &&
            $limit !== 'all'
        ) {

            $categories = $query
                ->limit((int) $limit)
                ->get();
        } else {

            $categories = $query->get();
        }

        /*
    |--------------------------------------------------------------------------
    | DEFAULT IMAGE
    |--------------------------------------------------------------------------
    */

        $defaultImage = asset(
            'mastya.png'
        );

        /*
    |--------------------------------------------------------------------------
    | RESPONSE DATA
    |--------------------------------------------------------------------------
    */

        $data = $categories->map(
            function ($category) use ($defaultImage) {

                return [

                    'id' =>
                    $category->id,

                    'name' =>
                    $category->name,

                    'slug' =>
                    $category->slug,

                    'image' =>
                    $category->image
                        ? asset(
                            'storage/' .
                                ltrim(
                                    $category->image,
                                    '/'
                                )
                        )
                        : $defaultImage,

                    'product_count' =>
                    (int) $category->products_count,
                ];
            }
        )->values();

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

        return response()->json([

            'success' => true,

            'message' =>
            'Categories fetched successfully',

            'count' =>
            $data->count(),

            'data' =>
            $data,
        ]);
    }
    /**
     * Category dropdown list
     */
    public function adminlist()
    {
        $categories = Category::where('is_active', 1)
            ->orderBy('sort_order')
            ->select(
                'id',
                'name'
            )
            ->get();

        return response()->json([
            'success' => true,
            'data' => $categories
        ]);
    }

    /**
     * Products by category
     */
    public function adminproducts($id)
    {
        $category = Category::findOrFail($id);

        $products = $category->products()
            ->select(
                'products.id',
                'products.name',
                'products.price',
                'products.thumbnail'
            )
            ->get();

        return response()->json([
            'success' => true,
            'data' => $products
        ]);
    }
}
