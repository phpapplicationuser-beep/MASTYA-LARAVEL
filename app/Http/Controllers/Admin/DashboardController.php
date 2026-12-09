<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Models\HomeSection;
use Illuminate\Http\Request;
use App\Models\ZoneInventory;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Log;

class DashboardController extends Controller
{
   public function dashboard()
{
    $today = today();
    $month = now()->month;
    $year = now()->year;
 $inventoryAlertThreshold = 5;
    /*
    |--------------------------------------------------------------------------
    | Inventory Alert Threshold
    |--------------------------------------------------------------------------
    |
    | Any active inventory record with:
    |
    | stock <= 0  => Out of Stock
    | stock 1-5   => Low Stock
    |
    | This same threshold is used by the Inventory Alerts page.
    |
    */

    $inventoryAlertThreshold = 5;


    /*
    |--------------------------------------------------------------------------
    | Summary Cards
    |--------------------------------------------------------------------------
    */

    $totalProducts = Product::count();

    $totalOrders = Order::count();

    $totalCustomers = User::count();

    $totalRevenue = Order::where(
        'payment_status',
        'paid'
    )->sum('total_amount');

    $todayOrders = Order::whereDate(
        'created_at',
        $today
    )->count();

    $todayRevenue = Order::whereDate(
        'created_at',
        $today
    )
        ->where(
            'payment_status',
            'paid'
        )
        ->sum('total_amount');

    $monthlyRevenue = Order::whereMonth(
        'created_at',
        $month
    )
        ->whereYear(
            'created_at',
            $year
        )
        ->where(
            'payment_status',
            'paid'
        )
        ->sum('total_amount');

    $monthlyOrders = Order::whereMonth(
        'created_at',
        $month
    )
        ->whereYear(
            'created_at',
            $year
        )
        ->count();

    $newCustomersToday = User::whereDate(
        'created_at',
        $today
    )->count();


    /*
    |--------------------------------------------------------------------------
    | Revenue Chart
    |--------------------------------------------------------------------------
    */

    $revenueChart = Order::selectRaw("
        MONTH(created_at) as month,
        SUM(total_amount) as revenue
    ")
        ->whereYear(
            'created_at',
            $year
        )
        ->where(
            'payment_status',
            'paid'
        )
        ->groupBy('month')
        ->pluck(
            'revenue',
            'month'
        );

    $monthlyRevenueChart = [];

    for ($i = 1; $i <= 12; $i++) {

        $monthlyRevenueChart[] = [
            'month' => date(
                'M',
                mktime(
                    0,
                    0,
                    0,
                    $i,
                    1
                )
            ),

            'revenue' => (float) (
                $revenueChart[$i] ?? 0
            )
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Customer Growth Chart
    |--------------------------------------------------------------------------
    */

    $customerGrowth = User::selectRaw("
        MONTH(created_at) as month,
        COUNT(*) as total
    ")
        ->whereYear(
            'created_at',
            $year
        )
        ->groupBy('month')
        ->pluck(
            'total',
            'month'
        );

    $customerChart = [];

    for ($i = 1; $i <= 12; $i++) {

        $customerChart[] = [
            'month' => date(
                'M',
                mktime(
                    0,
                    0,
                    0,
                    $i,
                    1
                )
            ),

            'customers' => (int) (
                $customerGrowth[$i] ?? 0
            ),
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Recent Orders
    |--------------------------------------------------------------------------
    */

    $recentOrders = Order::with([
        'user:id,name,phone',
        'items'
    ])
        ->latest()
        ->take(5)
        ->get()
        ->map(function ($order) {

            $item = $order->items->first();

            return [
                'id' => $order->id,

                'order_number' =>
                $order->order_number,

                'customer_name' =>
                $order->user?->name,

                'phone' =>
                $order->user?->phone,

                'product_name' =>
                $item?->product_name,

                'quantity' =>
                $item?->quantity,

                'amount' =>
                $order->total_amount,

                'status' =>
                $order->status,

                'created_at' =>
                $order->created_at,
            ];
        });


    /*
    |--------------------------------------------------------------------------
    | Top Selling Products
    |--------------------------------------------------------------------------
    */

    $topProducts = OrderItem::select(
        'product_id',
        'product_name',
        DB::raw(
            'SUM(quantity) as total_orders'
        ),
        DB::raw(
            'SUM(total) as revenue'
        )
    )
        ->groupBy(
            'product_id',
            'product_name'
        )
        ->orderByDesc(
            'total_orders'
        )
        ->take(5)
        ->get();


    /*
    |--------------------------------------------------------------------------
    | Order Status
    |--------------------------------------------------------------------------
    */

    $orderStatus = [
        'pending' =>
        Order::where(
            'status',
            'pending'
        )->count(),

        'confirmed' =>
        Order::where(
            'status',
            'confirmed'
        )->count(),

        'processing' =>
        Order::where(
            'status',
            'processing'
        )->count(),

        'out_for_delivery' =>
        Order::where(
            'status',
            'out_for_delivery'
        )->count(),

        'delivered' =>
        Order::where(
            'status',
            'delivered'
        )->count(),

        'cancelled' =>
        Order::where(
            'status',
            'cancelled'
        )->count(),
    ];


    /*
    |--------------------------------------------------------------------------
    | Category Wise Products
    |--------------------------------------------------------------------------
    */

    $categoryWiseProducts =
        Category::withCount('products')
        ->get();


    /*
    |--------------------------------------------------------------------------
    | Products With Stock
    |--------------------------------------------------------------------------
    |
    | Product-level stock summary.
    |
    */

    $productsWithStock = Product::query()
        ->withSum(
            'inventories as total_stock',
            'stock'
        )
        ->get([
            'id',
            'name',
            'thumbnail'
        ])
        ->each(function ($product) {

            $product->total_stock =
                (int) (
                    $product->total_stock ?? 0
                );
        });


    /*
    |--------------------------------------------------------------------------
    | LOW STOCK INVENTORIES
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    |
    | Low stock is calculated per active inventory record.
    |
    | 1 - 5 = Low Stock
    | 0 or less = Out of Stock
    |
    | Deleted inventory records are excluded.
    |
    */

    $lowStockInventories = ZoneInventory::query()
        ->whereNull('deleted_at')
        ->where('stock', '>', 0)
        ->where(
            'stock',
            '<=',
            $inventoryAlertThreshold
        )
        ->with([
            'product:id,name,thumbnail',
            'variant:id,product_id,weight,size',
            'deliveryZone:id,name'
        ])
        ->orderBy('stock', 'asc')
        ->orderBy('product_id', 'asc')
        ->get()
        ->map(function ($inventory) use($inventoryAlertThreshold) {

            $variantLabel = collect([
                $inventory->variant?->weight,
                $inventory->variant?->size
            ])
                ->filter()
                ->implode(' • ');

            return [
                'id' =>
                $inventory->id,

                'inventory_id' =>
                $inventory->id,

                'product_id' =>
                $inventory->product_id,

                'product_variant_id' =>
                $inventory->product_variant_id,

                'variant_id' =>
                $inventory->product_variant_id,

                'product_name' =>
                $inventory->product?->name,

                'weight' =>
                $inventory->variant?->weight,

                'size' =>
                $inventory->variant?->size,

                'variant_label' =>
                $variantLabel ?: 'Default Variant',

                'stock' =>
                (int) $inventory->stock,

                'stock_status' =>
                $inventory->stock_status,

                'delivery_zone_id' =>
                $inventory->delivery_zone_id,

                'store_id' =>
                $inventory->delivery_zone_id,

                'store_name' =>
                $inventory->deliveryZone?->name ?? 'Store',

                'thumbnail' =>
                $inventory->product?->thumbnail_url,

                'thumbnail_url' =>
                $inventory->product?->thumbnail_url,

                'image' =>
                $inventory->product?->thumbnail_url,

                'status' =>
                'low_stock',

                'status_label' =>
                'Low Stock',

                'alert_type' =>
                'low_stock',

                'threshold' =>
                $inventoryAlertThreshold,
            ];
        })
        ->values();


    /*
    |--------------------------------------------------------------------------
    | OUT OF STOCK INVENTORIES
    |--------------------------------------------------------------------------
    |
    | Any active inventory record with stock <= 0.
    |
    */

    $outOfStockInventories = ZoneInventory::query()
        ->whereNull('deleted_at')
        ->where('stock', '<=', 0)
        ->with([
            'product:id,name,thumbnail',
            'variant:id,product_id,weight,size',
            'deliveryZone:id,name'
        ])
        ->orderBy('product_id', 'asc')
        ->orderBy('delivery_zone_id', 'asc')
        ->get()
        ->map(function ($inventory) use($inventoryAlertThreshold) {

            $variantLabel = collect([
                $inventory->variant?->weight,
                $inventory->variant?->size
            ])
                ->filter()
                ->implode(' • ');

            return [
                'id' =>
                $inventory->id,

                'inventory_id' =>
                $inventory->id,

                'product_id' =>
                $inventory->product_id,

                'product_variant_id' =>
                $inventory->product_variant_id,

                'variant_id' =>
                $inventory->product_variant_id,

                'product_name' =>
                $inventory->product?->name,

                'weight' =>
                $inventory->variant?->weight,

                'size' =>
                $inventory->variant?->size,

                'variant_label' =>
                $variantLabel ?: 'Default Variant',

                'stock' =>
                0,

                'stock_status' =>
                'out_of_stock',

                'delivery_zone_id' =>
                $inventory->delivery_zone_id,

                'store_id' =>
                $inventory->delivery_zone_id,

                'store_name' =>
                $inventory->deliveryZone?->name ?? 'Store',

                'thumbnail' =>
                $inventory->product?->thumbnail_url,

                'thumbnail_url' =>
                $inventory->product?->thumbnail_url,

                'image' =>
                $inventory->product?->thumbnail_url,

                'status' =>
                'out_of_stock',

                'status_label' =>
                'Out of Stock',

                'alert_type' =>
                'out_of_stock',

                'threshold' =>
                $inventoryAlertThreshold,
            ];
        })
        ->values();


    /*
    |--------------------------------------------------------------------------
    | Combined Stock Alerts
    |--------------------------------------------------------------------------
    */

    $stockAlerts = $lowStockInventories
        ->concat($outOfStockInventories)
        ->values();


    /*
    |--------------------------------------------------------------------------
    | Stock Summary
    |--------------------------------------------------------------------------
    */

    $stockSummary = [

        'total_products' =>
        $productsWithStock->count(),

        'in_stock' =>
        $productsWithStock
            ->filter(function ($product) {

                return $product->total_stock > 0;
            })
            ->count(),

        'out_of_stock' =>
        $productsWithStock
            ->filter(function ($product) {

                return $product->total_stock <= 0;
            })
            ->count(),

        /*
        |----------------------------------------------------------------------
        | Low Stock Inventory Records
        |----------------------------------------------------------------------
        */

        'low_stock' =>
        $lowStockInventories->count(),

        /*
        |----------------------------------------------------------------------
        | Out Of Stock Inventory Records
        |----------------------------------------------------------------------
        */

        'store_out_of_stock' =>
        $outOfStockInventories->count(),

        /*
        |----------------------------------------------------------------------
        | Total Alerts
        |----------------------------------------------------------------------
        */

        'total_stock_alerts' =>
        $stockAlerts->count(),

        /*
        |----------------------------------------------------------------------
        | Alert Threshold
        |----------------------------------------------------------------------
        */

        'alert_threshold' =>
        $inventoryAlertThreshold,

        /*
        |----------------------------------------------------------------------
        | Stock Not Managed
        |----------------------------------------------------------------------
        */

        'stock_not_managed' =>
        ProductVariant::where(
            'manage_stock',
            false
        )->count(),
    ];


    /*
    |--------------------------------------------------------------------------
    | Return Response
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'status' => true,

        'message' =>
        'Dashboard data fetched successfully',

        'data' => [

            /*
            |--------------------------------------------------------------------------
            | Summary
            |--------------------------------------------------------------------------
            */

            'summary' => [

                'menus' =>
                $totalProducts,

                'orders' =>
                $totalOrders,

                'customers' =>
                $totalCustomers,

                'income' =>
                round(
                    $totalRevenue,
                    2
                ),

                'today_orders' =>
                $todayOrders,

                'today_revenue' =>
                round(
                    $todayRevenue,
                    2
                ),

                'monthly_orders' =>
                $monthlyOrders,

                'monthly_revenue' =>
                round(
                    $monthlyRevenue,
                    2
                ),

                'new_customers_today' =>
                $newCustomersToday,
            ],

            /*
            |--------------------------------------------------------------------------
            | Revenue Chart
            |--------------------------------------------------------------------------
            */

            'revenue_chart' =>
            $monthlyRevenueChart,

            /*
            |--------------------------------------------------------------------------
            | Customer Chart
            |--------------------------------------------------------------------------
            */

            'customer_chart' =>
            $customerChart,

            /*
            |--------------------------------------------------------------------------
            | Order Status
            |--------------------------------------------------------------------------
            */

            'order_status' =>
            $orderStatus,

            /*
            |--------------------------------------------------------------------------
            | Recent Orders
            |--------------------------------------------------------------------------
            */

            'recent_orders' =>
            $recentOrders,

            /*
            |--------------------------------------------------------------------------
            | Top Products
            |--------------------------------------------------------------------------
            */

            'top_products' =>
            $topProducts,

            /*
            |--------------------------------------------------------------------------
            | Category Analytics
            |--------------------------------------------------------------------------
            */

            'category_wise_products' =>
            $categoryWiseProducts,

            /*
            |--------------------------------------------------------------------------
            | Stock Summary
            |--------------------------------------------------------------------------
            */

            'stock_summary' =>
            $stockSummary,

            /*
            |--------------------------------------------------------------------------
            | Alert Threshold
            |--------------------------------------------------------------------------
            */

            'inventory_alert_threshold' =>
            $inventoryAlertThreshold,

            /*
            |--------------------------------------------------------------------------
            | Low Stock
            |--------------------------------------------------------------------------
            */

            'low_stock_products' =>
            $lowStockInventories,

            /*
            |--------------------------------------------------------------------------
            | Out Of Stock
            |--------------------------------------------------------------------------
            */

            'out_of_stock_products' =>
            $outOfStockInventories,

            /*
            |--------------------------------------------------------------------------
            | All Alerts
            |--------------------------------------------------------------------------
            */

            'stock_alerts' =>
            $stockAlerts,
        ]
    ]);
}
  public function lowstock(Request $request)
{
    try {

        /*
        |--------------------------------------------------------------------------
        | Threshold
        |--------------------------------------------------------------------------
        |
        | Default threshold = 5.
        |
        | 1 - 5  = Low Stock
        | 0       = Out of Stock
        |
        */

        $threshold = (int) $request->get(
            'threshold',
            5
        );

        if ($threshold < 1) {
            $threshold = 5;
        }


        /*
        |--------------------------------------------------------------------------
        | Status
        |--------------------------------------------------------------------------
        */

        $status = $request->get(
            'status',
            'all'
        );


        /*
        |--------------------------------------------------------------------------
        | Base Inventory Query
        |--------------------------------------------------------------------------
        |
        | This same base condition is used for:
        |
        | - Alert list
        | - Total count
        | - Low stock count
        | - Out of stock count
        |
        | This keeps Dashboard and Inventory Alerts consistent.
        |
        */

        $baseQuery = DB::table(
            'zone_inventory as zi'
        )
            ->whereNull(
                'zi.deleted_at'
            );


        /*
        |--------------------------------------------------------------------------
        | Inventory Alert Query
        |--------------------------------------------------------------------------
        */

        $query = (clone $baseQuery)
            ->join(
                'products as p',
                'p.id',
                '=',
                'zi.product_id'
            )
            ->leftJoin(
                'product_variants as pv',
                'pv.id',
                '=',
                'zi.product_variant_id'
            )
            ->leftJoin(
                'delivery_zones as dz',
                'dz.id',
                '=',
                'zi.delivery_zone_id'
            )
            ->where(
                'zi.stock',
                '<=',
                $threshold
            );


        /*
        |--------------------------------------------------------------------------
        | Status Filter
        |--------------------------------------------------------------------------
        */

        if ($status === 'out_of_stock') {

            $query->where(
                'zi.stock',
                '<=',
                0
            );
        }

        elseif ($status === 'low_stock') {

            $query
                ->where(
                    'zi.stock',
                    '>',
                    0
                )
                ->where(
                    'zi.stock',
                    '<=',
                    $threshold
                );
        }


        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {

            $search = trim(
                $request->get('search')
            );

            $query->where(function ($q) use ($search) {

                $q->where(
                    'p.name',
                    'like',
                    '%' . $search . '%'
                )
                    ->orWhere(
                        'dz.name',
                        'like',
                        '%' . $search . '%'
                    )
                    ->orWhere(
                        'pv.weight',
                        'like',
                        '%' . $search . '%'
                    )
                    ->orWhere(
                        'pv.size',
                        'like',
                        '%' . $search . '%'
                    );
            });
        }


        /*
        |--------------------------------------------------------------------------
        | Inventory Alerts
        |--------------------------------------------------------------------------
        */

        $alerts = $query
            ->select([

                'zi.id as inventory_id',

                'p.id as product_id',

                'p.name as product_name',

                'pv.id as variant_id',

                'pv.weight as variant_weight',

                'pv.size as variant_size',

                'zi.stock',

                'zi.stock_status',

                'zi.delivery_zone_id',

                'dz.name as store_name',

                'p.thumbnail as product_thumbnail',

            ])
            ->orderBy(
                'zi.stock',
                'asc'
            )
            ->orderBy(
                'p.name',
                'asc'
            )
            ->paginate(
                max(
                    1,
                    (int) $request->get(
                        'per_page',
                        20
                    )
                )
            );


        /*
        |--------------------------------------------------------------------------
        | Transform Alerts
        |--------------------------------------------------------------------------
        */

        $alerts->getCollection()
            ->transform(function ($item) use ($threshold) {

                /*
                |----------------------------------------------------------------------
                | Product Image
                |----------------------------------------------------------------------
                */

                $image = null;

                if (!empty(
                    $item->product_thumbnail
                )) {

                    $decoded = json_decode(
                        $item->product_thumbnail,
                        true
                    );

                    if (
                        json_last_error() === JSON_ERROR_NONE &&
                        is_array($decoded)
                    ) {

                        if (
                            !empty($decoded[0])
                        ) {

                            $image =
                                $decoded[0];
                        }
                    }

                    else {

                        $image =
                            $item->product_thumbnail;
                    }
                }


                /*
                |----------------------------------------------------------------------
                | Image URL
                |----------------------------------------------------------------------
                */

                if ($image) {

                    if (
                        !str_starts_with(
                            $image,
                            'http://'
                        ) &&
                        !str_starts_with(
                            $image,
                            'https://'
                        )
                    ) {

                        $image = asset(
                            'uploads/product/' .
                                ltrim(
                                    $image,
                                    '/'
                                )
                        );
                    }
                }


                /*
                |----------------------------------------------------------------------
                | Alert Status
                |----------------------------------------------------------------------
                */

                if (
                    (int) $item->stock <= 0
                ) {

                    $alertStatus =
                        'out_of_stock';

                    $alertLabel =
                        'Out of Stock';
                }

                else {

                    $alertStatus =
                        'low_stock';

                    $alertLabel =
                        'Low Stock';
                }


                /*
                |----------------------------------------------------------------------
                | Variant Label
                |----------------------------------------------------------------------
                */

                $variantParts = [];

                if (
                    !empty(
                        $item->variant_weight
                    )
                ) {

                    $variantParts[] =
                        $item->variant_weight;
                }

                if (
                    !empty(
                        $item->variant_size
                    )
                ) {

                    $variantParts[] =
                        $item->variant_size;
                }

                $variantLabel =
                    !empty($variantParts)
                    ? implode(
                        ' • ',
                        $variantParts
                    )
                    : 'Default Variant';


                /*
                |----------------------------------------------------------------------
                | Response
                |----------------------------------------------------------------------
                */

                return [

                    'id' =>
                    $item->inventory_id,

                    'inventory_id' =>
                    $item->inventory_id,

                    'product_id' =>
                    $item->product_id,

                    'product_name' =>
                    $item->product_name,

                    'variant_id' =>
                    $item->variant_id,

                    'product_variant_id' =>
                    $item->variant_id,

                    'variant_label' =>
                    $variantLabel,

                    'weight' =>
                    $item->variant_weight,

                    'size' =>
                    $item->variant_size,

                    'stock' =>
                    (int) $item->stock,

                    'stock_status' =>
                    $item->stock_status,

                    'store_id' =>
                    $item->delivery_zone_id,

                    'delivery_zone_id' =>
                    $item->delivery_zone_id,

                    'store_name' =>
                    $item->store_name ?? 'Store',

                    'image' =>
                    $image,

                    'thumbnail' =>
                    $image,

                    'thumbnail_url' =>
                    $image,

                    'status' =>
                    $alertStatus,

                    'status_label' =>
                    $alertLabel,

                    'alert_type' =>
                    $alertStatus,

                    'threshold' =>
                    $threshold,
                ];
            });


        /*
        |--------------------------------------------------------------------------
        | Summary Queries
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        | All summary queries use whereNull(deleted_at).
        |
        */

        $summaryBaseQuery = DB::table(
            'zone_inventory'
        )
            ->whereNull(
                'deleted_at'
            )
            ->where(
                'stock',
                '<=',
                $threshold
            );


        /*
        |--------------------------------------------------------------------------
        | Total Alerts
        |--------------------------------------------------------------------------
        */

        $totalAlerts =
            (clone $summaryBaseQuery)
            ->count();


        /*
        |--------------------------------------------------------------------------
        | Out Of Stock
        |--------------------------------------------------------------------------
        */

        $outOfStock =
            (clone $summaryBaseQuery)
            ->where(
                'stock',
                '<=',
                0
            )
            ->count();


        /*
        |--------------------------------------------------------------------------
        | Low Stock
        |--------------------------------------------------------------------------
        */

        $lowStock =
            (clone $summaryBaseQuery)
            ->where(
                'stock',
                '>',
                0
            )
            ->where(
                'stock',
                '<=',
                $threshold
            )
            ->count();


        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json([

            'status' => true,

            'message' =>
            'Inventory alerts fetched successfully',

            'data' =>
            $alerts,

            'summary' => [

                'total' =>
                $totalAlerts,

                'total_alerts' =>
                $totalAlerts,

                'out_of_stock' =>
                $outOfStock,

                'low_stock' =>
                $lowStock,

                'threshold' =>
                $threshold,
            ],

        ]);

    } catch (\Throwable $e) {

        Log::error(
            'Inventory Alerts Error',
            [

                'message' =>
                $e->getMessage(),

                'file' =>
                $e->getFile(),

                'line' =>
                $e->getLine(),

                'trace' =>
                $e->getTraceAsString(),
            ]
        );

        return response()->json([

            'status' => false,

            'message' =>
            'Failed to fetch inventory alerts',

            'error' =>
            $e->getMessage(),

        ], 500);
    }
}
   public function homeSections()
{
    $sections = HomeSection::with([
        'products' => function ($query) {
            $query->select([
                'products.id',
                'products.name',
                'products.thumbnail',
            ]);
        }
    ])
    ->orderBy('sort_order')
    ->get();

    return response()->json([
        'status' => true,
        'data' => $sections
    ]);
}

    public function showHomeSection($id)
    {
        $section = HomeSection::with('products')
            ->findOrFail($id);

        return response()->json([
            'status' => true,
            'data' => $section
        ]);
    }

    public function storeHomeSection(Request $request)
    {
        $validated = $request->validate([

            'title' => 'required|max:255',

            'sub_title' => 'nullable|max:255',

            'sort_order' => 'nullable|integer',

            'is_active' => 'required|boolean',

            'products' => 'nullable|array',

            'products.*.product_id' => 'required|exists:products,id',

            'products.*.sort_order' => 'nullable|integer'

        ]);

        DB::transaction(function () use ($validated) {

            $section = HomeSection::create([

                'title' => $validated['title'],

                'sub_title' => $validated['sub_title'] ?? null,

                'sort_order' => $validated['sort_order'] ?? 0,

                'is_active' => $validated['is_active']

            ]);

            if (!empty($validated['products'])) {

                foreach ($validated['products'] as $item) {

                    $section->products()->attach(

                        $item['product_id'],

                        [

                            'sort_order' => $item['sort_order'] ?? 0

                        ]

                    );
                }
            }
        });

        return response()->json([

            'status' => true,

            'message' => 'Home section created successfully.'

        ]);
    }



    public function updateHomeSection(Request $request, $id)
    {
        $section = HomeSection::findOrFail($id);

        $validated = $request->validate([

            'title' => 'required',

            'sub_title' => 'nullable',

            'sort_order' => 'nullable|integer',

            'is_active' => 'required|boolean',

            'products' => 'nullable|array',

            'products.*.product_id' => 'required|exists:products,id',

            'products.*.sort_order' => 'nullable|integer'

        ]);

        DB::transaction(function () use ($section, $validated) {

            $section->update([

                'title' => $validated['title'],

                'sub_title' => $validated['sub_title'],

                'sort_order' => $validated['sort_order'] ?? 0,

                'is_active' => $validated['is_active']

            ]);

            $section->products()->detach();

            if (!empty($validated['products'])) {

                foreach ($validated['products'] as $item) {

                    $section->products()->attach(

                        $item['product_id'],

                        [

                            'sort_order' => $item['sort_order'] ?? 0

                        ]

                    );
                }
            }
        });

        return response()->json([

            'status' => true,

            'message' => 'Home section updated successfully.'

        ]);
    }
    public function deleteHomeSection($id)
    {
        $section = HomeSection::findOrFail($id);

        $section->products()->detach();

        $section->delete();

        return response()->json([

            'status' => true,

            'message' => 'Section deleted successfully.'

        ]);
    }
    public function productsDropdown()
    {
        $products = Product::select(

            'id',

            'name',

            'thumbnail'

        )
            ->orderBy('name')
            ->get()
            ->map(function ($product) {

                return [

                    'id' => $product->id,

                    'name' => $product->name,

                    'thumbnail' => $product->thumbnail_url

                ];
            });

        return response()->json([

            'status' => true,

            'data' => $products

        ]);
    }
}
