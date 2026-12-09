<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Payment;
use App\Models\InventoryLog;
use App\Exports\SalesReportExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\WebSetting;
use App\Models\Category;
use App\Models\ZoneInventory;
use Illuminate\Support\Collection;
use App\Models\DeliveryZone;
use Illuminate\Support\Facades\Storage;
class ReportController extends Controller
{
    /**
     * ---------------------------------------------------------
     * Parse Date Filters
     * ---------------------------------------------------------
     */
    private function getDateRange(Request $request)
    {
        $from = $request->filled('from_date')
            ? Carbon::parse($request->from_date)->startOfDay()
            : now()->startOfMonth();

        $to = $request->filled('to_date')
            ? Carbon::parse($request->to_date)->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }

    /**
     * ---------------------------------------------------------
     * Apply Common Order Filters
     * ---------------------------------------------------------
     */
    private function applyOrderFilters($query, Request $request)
    {
        [$from, $to] = $this->getDateRange($request);

        $query->whereBetween('created_at', [$from, $to]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->payment_method);
        }

        return $query;
    }

    /**
     * ---------------------------------------------------------
     * Sales Report
     * ---------------------------------------------------------
     *
     * GET /api/admin/reports/sales
     *
     * Filters:
     * from_date
     * to_date
     * payment_status
     * payment_method
     * status
     */

public function salesReport(Request $request)
{
    $request->validate([
        'period'         => 'nullable|in:date,week,month,custom',
        'date'           => 'nullable|date',
        'from_date'      => 'nullable|date',
        'to_date'        => 'nullable|date|after_or_equal:from_date',
        'store_id'       => 'nullable|integer|min:1',
        'page'           => 'nullable|integer|min:1',
        'per_page'       => 'nullable|integer|min:1|max:500',
        'search'         => 'nullable|string|max:255',
        'payment_status' => 'nullable|string|max:50',
        'payment_method' => 'nullable|string|max:50',
        'status'         => 'nullable|string|max:50',
    ]);

    [$from, $to] = $this->salesReportDateRange($request);

    /*
    |--------------------------------------------------------------------------
    | Store dropdown
    |--------------------------------------------------------------------------
    */

    $stores = DB::table('delivery_zones')
        ->select('id', 'name')
        ->orderBy('name')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | Apply identical filters to the table, summary and chart
    |--------------------------------------------------------------------------
    */

    $baseQuery = Order::query();

    $this->applySalesReportFilters($baseQuery, $request, $from, $to);

    /*
    |--------------------------------------------------------------------------
    | Summary
    |--------------------------------------------------------------------------
    */

    $summary = [
        'total_orders' => (clone $baseQuery)->count(),

        'paid_orders' => (clone $baseQuery)
            ->where('payment_status', 'paid')
            ->count(),

        'pending_orders' => (clone $baseQuery)
            ->where('payment_status', 'pending')
            ->count(),

        'cancelled_orders' => (clone $baseQuery)
            ->where('status', 'cancelled')
            ->count(),

        'subtotal' => round(
            (clone $baseQuery)->sum('subtotal'),
            2
        ),

        'tax' => round(
            (clone $baseQuery)->sum('tax_amount'),
            2
        ),

        'delivery_charge' => round(
            (clone $baseQuery)->sum('delivery_charge'),
            2
        ),

        'discount' => round(
            (clone $baseQuery)->sum('discount_amount'),
            2
        ),

        'grand_total' => round(
            (clone $baseQuery)->sum('total_amount'),
            2
        ),
    ];

    $summary['average_order_value'] = $summary['total_orders'] > 0
        ? round(
            $summary['grand_total'] / $summary['total_orders'],
            2
        )
        : 0;

    /*
    |--------------------------------------------------------------------------
    | Daily sales chart
    |--------------------------------------------------------------------------
    */

    $chartQuery = Order::query();

    $this->applySalesReportFilters(
        $chartQuery,
        $request,
        $from,
        $to
    );

    $chart = $chartQuery
        ->selectRaw('DATE(created_at) as sales_date')
        ->selectRaw('SUM(total_amount) as sales')
        ->groupByRaw('DATE(created_at)')
        ->orderBy('sales_date')
        ->get()
        ->map(function ($row) {
            return [
                'sales_date' => $row->sales_date,
                'sales' => (float) $row->sales,
            ];
        });

    /*
    |--------------------------------------------------------------------------
    | Order data
    |--------------------------------------------------------------------------
    */

    $ordersQuery = Order::with([
        'user',
        'items',
        'deliveryZone',
    ]);

    $this->applySalesReportFilters(
        $ordersQuery,
        $request,
        $from,
        $to
    );

    $ordersQuery->latest('created_at');

    /*
    |--------------------------------------------------------------------------
    | Store names for the selected orders
    |--------------------------------------------------------------------------
    */

    $formatOrders = function (Collection $orders) {
        $storeIds = $orders
            ->map(fn ($order) => $order->deliveryZone?->store_id)
            ->filter()
            ->unique()
            ->values();

        $storeNames = $storeIds->isEmpty()
            ? collect()
            : DB::table('stores')
                ->whereIn('id', $storeIds)
                ->pluck('name', 'id');

        return $orders->map(function ($order) use ($storeNames) {
            $storeId = $order->deliveryZone?->store_id;

            return [
                'id' => $order->id,
                'order_number' => $order->order_number,

                'store_id' => $order->delivery_zone_id,
                'store_name' => $order->deliveryZone?->name,

                'delivery_zone_id' => $order->delivery_zone_id,
                'delivery_zone_name' => $order->deliveryZone?->name,

                'customer' => [
                    'id' => $order->user?->id,
                    'name' => $order->user?->name ?? 'Guest',
                    'phone' => $order->user?->phone,
                ],

                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
                'status' => $order->status,

                'subtotal' => (float) $order->subtotal,
                'tax' => (float) $order->tax_amount,
                'delivery_charge' => (float) $order->delivery_charge,
                'discount' => (float) $order->discount_amount,
                'grand_total' => (float) $order->total_amount,

                'items_count' => $order->items->count(),

                'ordered_at' => $order->created_at?->format('d M Y h:i A'),
            ];
        });
    };

    /*
    |--------------------------------------------------------------------------
    | Export mode: return every matching order, not just the current page
    |--------------------------------------------------------------------------
    */

    if ($request->boolean('export_all')) {
        $allOrders = $ordersQuery->get();

        return response()->json([
            'status' => true,
            'message' => 'Sales export data fetched successfully.',
            'filters' => [
                'period' => $request->input('period', 'date'),
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'store_id' => $request->input('store_id'),
                'payment_status' => $request->input('payment_status'),
                'payment_method' => $request->input('payment_method'),
                'status' => $request->input('status'),
            ],
            'summary' => $summary,
            'chart' => $chart,
            'stores' => $stores,
            'orders' => $formatOrders($allOrders),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Paginated table
    |--------------------------------------------------------------------------
    */

    $perPage = (int) $request->input('per_page', 20);

    $orders = $ordersQuery->paginate($perPage);

    $orders->setCollection(
        $formatOrders($orders->getCollection())
    );

    return response()->json([
        'status' => true,
        'message' => 'Sales report fetched successfully.',

        'filters' => [
            'period' => $request->input('period', 'date'),
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'store_id' => $request->input('store_id'),
            'payment_status' => $request->input('payment_status'),
            'payment_method' => $request->input('payment_method'),
            'status' => $request->input('status'),
        ],

        'stores' => $stores,
        'summary' => $summary,
        'chart' => $chart,
        'orders' => $orders,
    ]);
}

/**
 * Resolve the reporting date range.
 */
private function salesReportDateRange(Request $request): array
{
    $period = $request->input('period', 'date');

    switch ($period) {
        case 'week':
            $date = Carbon::parse(
                $request->input('date', now()->toDateString())
            );

            return [
                $date->copy()->startOfWeek()->startOfDay(),
                $date->copy()->endOfWeek()->endOfDay(),
            ];

        case 'month':
            $date = Carbon::parse(
                $request->input('date', now()->toDateString())
            );

            return [
                $date->copy()->startOfMonth()->startOfDay(),
                $date->copy()->endOfMonth()->endOfDay(),
            ];

        case 'custom':
            $from = Carbon::parse(
                $request->input('from_date', now()->toDateString())
            )->startOfDay();

            $to = Carbon::parse(
                $request->input('to_date', now()->toDateString())
            )->endOfDay();

            return [$from, $to];

        case 'date':
        default:
            $date = Carbon::parse(
                $request->input('date', now()->toDateString())
            );

            return [
                $date->copy()->startOfDay(),
                $date->copy()->endOfDay(),
            ];
    }
}

/**
 * Shared filters for summary, chart, table and exports.
 */
private function applySalesReportFilters(
    $query,
    Request $request,
    Carbon $from,
    Carbon $to
): void {
    $query->whereBetween('created_at', [$from, $to]);

    if ($request->filled('store_id')) {
        $storeId = (int) $request->input('store_id');

        $query->whereIn(
            'delivery_zone_id',
            DB::table('delivery_zones')
                ->select('id')
                ->where('store_id', $storeId)
        );
    }

    if ($request->filled('search')) {
        $search = trim($request->input('search'));

        $query->where(function ($q) use ($search) {
            $q->where('order_number', 'like', "%{$search}%")
                ->orWhereHas('user', function ($userQuery) use ($search) {
                    $userQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
        });
    }

    if ($request->filled('payment_status')) {
        $query->where(
            'payment_status',
            $request->input('payment_status')
        );
    }

    if ($request->filled('payment_method')) {
        $query->where(
            'payment_method',
            $request->input('payment_method')
        );
    }

    if ($request->filled('status')) {
        $query->where('status', $request->input('status'));
    }
}


// /**
// |--------------------------------------------------------------------------
// | Sales Report PDF
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/export/sales/pdf
// |
// */
public function salesPdf(Request $request)
{
    $query = Order::with([
        'user:id,name,phone',
        'items'
    ]);

    $this->applyOrderFilters($query, $request);

    $orders = $query
        ->latest()
        ->get();

    $summaryQuery = Order::query();

    $this->applyOrderFilters(
        $summaryQuery,
        $request
    );

    $summary = [

        'total_orders' => (clone $summaryQuery)->count(),

        'subtotal' => (clone $summaryQuery)->sum('subtotal'),

        'tax' => (clone $summaryQuery)->sum('tax_amount'),

        'delivery_charge' => (clone $summaryQuery)->sum('delivery_charge'),

        'discount' => (clone $summaryQuery)->sum('discount_amount'),

        'grand_total' => (clone $summaryQuery)->sum('total_amount'),

    ];

    $pdf = Pdf::loadView(
        'reports.sales-pdf',
        [

            'orders' => $orders,

            'summary' => $summary,

            'from' => $request->from_date,

            'to' => $request->to_date

        ]
    );

    $pdf->setPaper(
        'a4',
        'landscape'
    );

    return $pdf->download(
        'Sales_Report_'.now()->format('YmdHis').'.pdf'
    );
}

// /**
// |--------------------------------------------------------------------------
// | Sales Report Excel
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/export/sales/excel
// |
// */
public function salesExcel(Request $request)
{
    return Excel::download(

        new SalesReportExport($request),

        'Sales_Report_'.now()->format('YmdHis').'.xlsx'

    );
}

// /**
// |--------------------------------------------------------------------------
// | Invoice Report
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/invoices
// |
// | Filters
// |---------
// | from_date
// | to_date
// | status
// | payment_status
// | payment_method
// | search
// |
// */
public function invoiceReport(Request $request)
{
    
    $query = Order::with([
        'user:id,name,phone',
        'address'
    ]);

    /*
    |--------------------------------------------------------------------------
    | Date Filter
    |--------------------------------------------------------------------------
    */

    if ($request->filled('from_date')) {

        $query->whereDate(
            'created_at',
            '>=',
            $request->from_date
        );
    }

    if ($request->filled('to_date')) {

        $query->whereDate(
            'created_at',
            '<=',
            $request->to_date
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Order Status
    |--------------------------------------------------------------------------
    */

    if ($request->filled('status')) {

        $query->where(
            'status',
            $request->status
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Payment Status
    |--------------------------------------------------------------------------
    */

    if ($request->filled('payment_status')) {

        $query->where(
            'payment_status',
            $request->payment_status
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Payment Method
    |--------------------------------------------------------------------------
    */

    if ($request->filled('payment_method')) {

        $query->where(
            'payment_method',
            $request->payment_method
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Search
    |--------------------------------------------------------------------------
    */

    if ($request->filled('search')) {

        $search = trim($request->search);

        $query->where(function ($q) use ($search) {

            $q->where(
                'order_number',
                'LIKE',
                "%{$search}%"
            )

            ->orWhereHas('user', function ($user) use ($search) {

                $user->where(
                    'name',
                    'LIKE',
                    "%{$search}%"
                )

                ->orWhere(
                    'phone',
                    'LIKE',
                    "%{$search}%"
                );

            });

        });

    }

    /*
    |--------------------------------------------------------------------------
    | Summary Query
    |--------------------------------------------------------------------------
    */

    $summaryQuery = clone $query;

    $summary = [

        'total_invoices' => $summaryQuery->count(),

        'paid' => (clone $summaryQuery)
            ->where(
                'payment_status',
                'paid'
            )
            ->count(),

        'pending' => (clone $summaryQuery)
            ->where(
                'payment_status',
                'pending'
            )
            ->count(),

        'cancelled' => (clone $summaryQuery)
            ->where(
                'status',
                'cancelled'
            )
            ->count(),

        'total_sales' => round(

            (clone $summaryQuery)
                ->sum('total_amount'),

            2

        )

    ];

    /*
    |--------------------------------------------------------------------------
    | Invoice Listing
    |--------------------------------------------------------------------------
    */

    $invoices = $query
        ->latest()
        ->paginate(
            $request->get(
                'per_page',
                20
            )
        );

    /*
    |--------------------------------------------------------------------------
    | Format
    |--------------------------------------------------------------------------
    */

    $invoices->getCollection()->transform(function ($order) {

        return [

            'id' => $order->id,

            'invoice_number' => $order->order_number,

            'order_number' => $order->order_number,

            'customer_name' => $order->user?->name,

            'phone' => $order->user?->phone,

            'address' => optional($order->address)->address,

            'payment_method' => strtoupper(
                $order->payment_method
            ),

            'payment_status' => ucfirst(
                $order->payment_status
            ),

            'order_status' => ucfirst(
                str_replace(
                    '_',
                    ' ',
                    $order->status
                )
            ),

            'subtotal' => (float)
                $order->subtotal,

            'tax' => (float)
                $order->tax_amount,

            'delivery_charge' => (float)
                $order->delivery_charge,

            'discount' => (float)
                $order->discount_amount,

            'grand_total' => (float)
                $order->total_amount,

            'invoice_date' => $order
                ->created_at
                ->format(
                    'd M Y h:i A'
                ),

            'view_url' =>
                url(
                    "/api/admin/reports/invoices/{$order->id}"
                ),

            'download_url' =>
                url(
                    "/api/orders/{$order->id}/invoice"
                )

        ];

    });

    return response()->json([

        'status' => true,

        'message' => 'Invoice report fetched successfully.',

        'filters' => [

            'from_date' =>
                $request->from_date,

            'to_date' =>
                $request->to_date,

            'status' =>
                $request->status,

            'payment_status' =>
                $request->payment_status,

            'payment_method' =>
                $request->payment_method,

            'search' =>
                $request->search,

        ],

        'summary' => $summary,

        'invoices' => $invoices

    ]);

}



// /**
// |--------------------------------------------------------------------------
// | Order Report
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/orders
// |
// | Filters
// |---------
// | from_date
// | to_date
// | status
// | payment_status
// | payment_method
// | customer
// |
// */
public function orderReport(Request $request)
{
    $query = Order::with([
        'user:id,name,phone',
        'items'
    ]);

    /*
    |--------------------------------------------------------------------------
    | Date Filter
    |--------------------------------------------------------------------------
    */

    if ($request->filled('from_date')) {

        $query->whereDate(
            'created_at',
            '>=',
            $request->from_date
        );

    }

    if ($request->filled('to_date')) {

        $query->whereDate(
            'created_at',
            '<=',
            $request->to_date
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Order Status
    |--------------------------------------------------------------------------
    */

    if ($request->filled('status')) {

        $query->where(
            'status',
            $request->status
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Payment Status
    |--------------------------------------------------------------------------
    */

    if ($request->filled('payment_status')) {

        $query->where(
            'payment_status',
            $request->payment_status
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Payment Method
    |--------------------------------------------------------------------------
    */

    if ($request->filled('payment_method')) {

        $query->where(
            'payment_method',
            $request->payment_method
        );

    }

    /*
    |--------------------------------------------------------------------------
    | Customer Search
    |--------------------------------------------------------------------------
    */

    if ($request->filled('customer')) {

        $customer = trim($request->customer);

        $query->whereHas('user', function ($q) use ($customer) {

            $q->where('name', 'LIKE', "%{$customer}%")
                ->orWhere('phone', 'LIKE', "%{$customer}%");

        });

    }

    /*
    |--------------------------------------------------------------------------
    | Summary
    |--------------------------------------------------------------------------
    */

    $summaryQuery = clone $query;

    $summary = [

        'total_orders' => (clone $summaryQuery)->count(),

        'pending' => (clone $summaryQuery)
            ->where('status', 'pending')
            ->count(),

        'confirmed' => (clone $summaryQuery)
            ->where('status', 'confirmed')
            ->count(),

        'processing' => (clone $summaryQuery)
            ->where('status', 'processing')
            ->count(),

        'out_for_delivery' => (clone $summaryQuery)
            ->where('status', 'out_for_delivery')
            ->count(),

        'delivered' => (clone $summaryQuery)
            ->where('status', 'delivered')
            ->count(),

        'cancelled' => (clone $summaryQuery)
            ->where('status', 'cancelled')
            ->count(),

        'paid_orders' => (clone $summaryQuery)
            ->where('payment_status', 'paid')
            ->count(),

        'pending_payments' => (clone $summaryQuery)
            ->where('payment_status', 'pending')
            ->count(),

        'total_sales' => round(
            (clone $summaryQuery)->sum('total_amount'),
            2
        ),

    ];

    /*
    |--------------------------------------------------------------------------
    | Status Chart
    |--------------------------------------------------------------------------
    */

    $statusChart = [

        [
            'status' => 'Pending',
            'count' => $summary['pending']
        ],

        [
            'status' => 'Confirmed',
            'count' => $summary['confirmed']
        ],

        [
            'status' => 'Processing',
            'count' => $summary['processing']
        ],

        [
            'status' => 'Out For Delivery',
            'count' => $summary['out_for_delivery']
        ],

        [
            'status' => 'Delivered',
            'count' => $summary['delivered']
        ],

        [
            'status' => 'Cancelled',
            'count' => $summary['cancelled']
        ],

    ];

    /*
    |--------------------------------------------------------------------------
    | Orders
    |--------------------------------------------------------------------------
    */

    $orders = $query
        ->latest()
        ->paginate(
            $request->get('per_page', 20)
        );

    $orders->getCollection()->transform(function ($order) {

        return [

            'id' => $order->id,

            'order_number' => $order->order_number,

            'customer_name' => $order->user?->name,

            'phone' => $order->user?->phone,

            'items' => $order->items->count(),

            'quantity' => $order->items->sum('quantity'),

            'subtotal' => (float) $order->subtotal,

            'delivery_charge' => (float) $order->delivery_charge,

            'tax' => (float) $order->tax_amount,

            'discount' => (float) $order->discount_amount,

            'total' => (float) $order->total_amount,

            'payment_method' => strtoupper(
                $order->payment_method
            ),

            'payment_status' => ucfirst(
                $order->payment_status
            ),

            'status' => ucfirst(
                str_replace(
                    '_',
                    ' ',
                    $order->status
                )
            ),

            'ordered_at' => $order
                ->created_at
                ->format('d M Y h:i A'),

            'view_invoice' => url(
                "/api/admin/reports/invoices/{$order->id}"
            ),

            'download_invoice' => url(
                "/api/admin/reports/invoices/{$order->id}/download"
            )

        ];

    });

    /*
    |--------------------------------------------------------------------------
    | Response
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'status' => true,

        'message' => 'Order report fetched successfully.',

        'filters' => [

            'from_date' => $request->from_date,

            'to_date' => $request->to_date,

            'status' => $request->status,

            'payment_status' => $request->payment_status,

            'payment_method' => $request->payment_method,

            'customer' => $request->customer,

        ],

        'summary' => $summary,

        'status_chart' => $statusChart,

        'orders' => $orders

    ]);

}

// /**
// |--------------------------------------------------------------------------
// | Product Sales Report
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/product-sales
// |
// | Filters:
// | from_date
// | to_date
// | category_id
// | product
// |
// **/

public function productSalesReport(Request $request)
{
    $validated = $request->validate([
        'from_date'   => 'nullable|date_format:Y-m-d',
        'to_date'     => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
        'category_id' => 'nullable|integer|min:1',
        'product'     => 'nullable|string|max:255',
        'page'        => 'nullable|integer|min:1',
        'per_page'    => 'nullable|integer|min:1|max:100',
    ]);

    try {
        /*
        |--------------------------------------------------------------------------
        | Base Query
        |--------------------------------------------------------------------------
        | Do not join category_product directly. A product can have multiple
        | categories, which would duplicate order items and inflate revenue.
        |--------------------------------------------------------------------------
        */

        $baseQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id');

        /*
        |--------------------------------------------------------------------------
        | Date Filters
        |--------------------------------------------------------------------------
        */

        if (!empty($validated['from_date'])) {
            $baseQuery->where(
                'orders.created_at',
                '>=',
                $validated['from_date'] . ' 00:00:00'
            );
        }

        if (!empty($validated['to_date'])) {
            $baseQuery->where(
                'orders.created_at',
                '<',
                \Carbon\Carbon::parse($validated['to_date'])
                    ->addDay()
                    ->startOfDay()
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Category Filter
        |--------------------------------------------------------------------------
        | EXISTS avoids duplicate order-item rows for multi-category products.
        |--------------------------------------------------------------------------
        */

        if (!empty($validated['category_id'])) {
            $categoryId = (int) $validated['category_id'];

            $baseQuery->whereExists(function ($subQuery) use ($categoryId) {
                $subQuery->selectRaw('1')
                    ->from('category_product')
                    ->whereColumn(
                        'category_product.product_id',
                        'order_items.product_id'
                    )
                    ->where(
                        'category_product.category_id',
                        $categoryId
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Product Search
        |--------------------------------------------------------------------------
        */

        if (!empty($validated['product'])) {
            $search = trim($validated['product']);

            $baseQuery->where(
                'order_items.product_name',
                'LIKE',
                '%' . $search . '%'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        | Orders are counted distinctly across the filtered report.
        |--------------------------------------------------------------------------
        */

        $summaryRow = (clone $baseQuery)
            ->selectRaw('
                COUNT(DISTINCT order_items.product_id) AS products,
                COALESCE(SUM(order_items.quantity), 0) AS quantity_sold,
                COUNT(DISTINCT order_items.order_id) AS orders,
                COALESCE(SUM(order_items.total), 0) AS revenue
            ')
            ->first();

        $summary = [
            'products' => (int) ($summaryRow->products ?? 0),
            'quantity_sold' => (int) ($summaryRow->quantity_sold ?? 0),
            'orders' => (int) ($summaryRow->orders ?? 0),
            'revenue' => round((float) ($summaryRow->revenue ?? 0), 2),
        ];

        /*
        |--------------------------------------------------------------------------
        | Product Aggregation
        |--------------------------------------------------------------------------
        */

        $query = (clone $baseQuery)
            ->select([
                'order_items.product_id',
                'order_items.product_name',
            ])
            ->selectRaw('MAX(products.thumbnail) AS thumbnail')
            ->selectRaw('
                (
                    SELECT MAX(categories.name)
                    FROM category_product
                    INNER JOIN categories
                        ON categories.id = category_product.category_id
                    WHERE category_product.product_id = order_items.product_id
                ) AS category
            ')
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) AS quantity_sold')
            ->selectRaw('COUNT(DISTINCT order_items.order_id) AS total_orders')
            ->selectRaw('COALESCE(SUM(order_items.total), 0) AS revenue')
            ->selectRaw('COALESCE(AVG(order_items.price), 0) AS average_price')
            ->groupBy(
                'order_items.product_id',
                'order_items.product_name'
            );

        /*
        |--------------------------------------------------------------------------
        | Top Products Chart
        |--------------------------------------------------------------------------
        */

        $chart = (clone $query)
            ->orderByDesc('quantity_sold')
            ->orderBy('order_items.product_name')
            ->limit(10)
            ->get()
            ->map(function ($item) {
                return [
                    'product' => $item->product_name,
                    'quantity' => (int) $item->quantity_sold,
                    'revenue' => round((float) $item->revenue, 2),
                ];
            })
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $perPage = (int) ($validated['per_page'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $products = $query
            ->orderByDesc('quantity_sold')
            ->orderBy('order_items.product_name')
            ->paginate($perPage, ['*'], 'page', $page);

        /*
        |--------------------------------------------------------------------------
        | Format Product Data
        |--------------------------------------------------------------------------
        | Use the same public-storage URL conventions as Product's accessor.
        |--------------------------------------------------------------------------
        */

        $products->getCollection()->transform(function ($item) {
            $thumbnail = $item->thumbnail;
            $thumbnailUrl = asset('mastya.png');

            if (!empty($thumbnail)) {
                if (filter_var($thumbnail, FILTER_VALIDATE_URL)) {
                    $thumbnailUrl = $thumbnail;
                } else {
                    $path = ltrim(
                        str_replace('storage/', '', $thumbnail),
                        '/'
                    );

                    if (Storage::disk('public')->exists($path)) {
                        $thumbnailUrl = asset('storage/' . $path);
                    }
                }
            }

            return [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'category' => $item->category ?? 'Uncategorized',
                'thumbnail' => $thumbnailUrl,
                'quantity_sold' => (int) $item->quantity_sold,
                'orders' => (int) $item->total_orders,
                'average_price' => round(
                    (float) $item->average_price,
                    2
                ),
                'revenue' => round((float) $item->revenue, 2),
            ];
        });

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' => true,
            'message' => 'Product sales report fetched successfully.',

            'filters' => [
                'from_date' => $validated['from_date'] ?? null,
                'to_date' => $validated['to_date'] ?? null,
                'category_id' => $validated['category_id'] ?? null,
                'product' => $validated['product'] ?? '',
            ],

            'summary' => $summary,
            'top_products_chart' => $chart,
            'products' => $products,
        ]);
   }catch (\Throwable $e) {
    \Log::error('Product sales report failed', [
        'message' => $e->getMessage(),
        'file'    => $e->getFile(),
        'line'    => $e->getLine(),
        'trace'   => $e->getTraceAsString(),
    ]);

    return response()->json([
        'status'  => false,
        'message' => $e->getMessage(),
        'file'    => $e->getFile(),
        'line'    => $e->getLine(),
        'trace'   => $e->getTraceAsString(),
        'error'   => config('app.debug')
            ? $e->getMessage()
            : null,
    ], 500);
}
}


// /**
// |--------------------------------------------------------------------------
// | Customer Report
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/customers
// |
// | Filters:
// | from_date
// | to_date
// | customer
// |
// */
public function customerReport(Request $request)
{
    /*
    |--------------------------------------------------------------------------
    | BASE QUERY
    |--------------------------------------------------------------------------
    |
    | Spending follows the same rule as customer details:
    | paid + partial + partially_paid
    |
    */

    $query = User::query()

        // Total orders
        ->withCount('orders')

        // Orders which are considered spending orders
        ->withCount([
            'orders as spending_orders_count' => function ($q) {
                $q->whereIn('payment_status', [
                    'paid',
                    'partial',
                    'partially_paid',
                ]);
            }
        ])

        // Total spending - SAME AS show()
        ->withSum([
            'orders as total_spending' => function ($q) {
                $q->whereIn('payment_status', [
                    'paid',
                    'partial',
                    'partially_paid',
                ]);
            }
        ], 'total_amount')

        // Complaints
        ->withCount([
            'complaints as complaints_count'
        ])

        // Callback requests
        ->withCount([
            'callbackRequests as callback_requests_count'
        ])

        // Coupon usages
        ->withCount([
            'couponUsages as coupon_usages_count'
        ])

        // Reviews
        ->withCount([
            'reviews as reviews_count'
        ])

        // Favourites
        ->withCount([
            'favourites as favourites_count'
        ])

        // Addresses
        ->withCount([
            'addresses as addresses_count'
        ])

        // Last order
        ->withMax('orders', 'created_at');


    /*
    |--------------------------------------------------------------------------
    | CUSTOMER SEARCH
    |--------------------------------------------------------------------------
    */

    if ($request->filled('customer')) {

        $search = trim($request->customer);

        $query->where(function ($q) use ($search) {

            $q->where('name', 'LIKE', "%{$search}%")
                ->orWhere('phone', 'LIKE', "%{$search}%")
                ->orWhere('email', 'LIKE', "%{$search}%");

        });
    }


    /*
    |--------------------------------------------------------------------------
    | DATE FILTER
    |--------------------------------------------------------------------------
    |
    | Customer must have at least one order within selected date range.
    |
    */

    if ($request->filled('from_date') || $request->filled('to_date')) {

        $query->whereHas('orders', function ($q) use ($request) {

            if ($request->filled('from_date')) {

                $q->whereDate(
                    'created_at',
                    '>=',
                    $request->from_date
                );
            }

            if ($request->filled('to_date')) {

                $q->whereDate(
                    'created_at',
                    '<=',
                    $request->to_date
                );
            }

        });
    }


    /*
    |--------------------------------------------------------------------------
    | SUMMARY
    |--------------------------------------------------------------------------
    */

    $summaryUsers = (clone $query)->get();

    $summary = [

        'customers' => $summaryUsers->count(),

        'total_orders' => $summaryUsers->sum('orders_count'),

        'total_sales' => round(
            $summaryUsers->sum(function ($customer) {
                return (float) ($customer->total_spending ?? 0);
            }),
            2
        ),

        'average_spending' => round(

            $summaryUsers->count()
                ? $summaryUsers->avg(function ($customer) {
                    return (float) ($customer->total_spending ?? 0);
                })
                : 0,

            2
        ),

    ];


    /*
    |--------------------------------------------------------------------------
    | TOP CUSTOMERS CHART
    |--------------------------------------------------------------------------
    */

    $topCustomersChart = (clone $query)

        ->orderByDesc('total_spending')

        ->take(10)

        ->get()

        ->map(function ($customer) {

            return [

                'customer' => $customer->name,

                'orders' => $customer->orders_count,

                'spending' => round(
                    (float) ($customer->total_spending ?? 0),
                    2
                ),

            ];

        });


    /*
    |--------------------------------------------------------------------------
    | PAGINATION
    |--------------------------------------------------------------------------
    */

    $customers = $query

        ->orderByDesc('total_spending')

        ->paginate(
            $request->get('per_page', 20)
        );


    /*
    |--------------------------------------------------------------------------
    | TRANSFORM CUSTOMER LIST
    |--------------------------------------------------------------------------
    */

    $customers->getCollection()->transform(function ($customer) {

        /*
        |--------------------------------------------------------------------------
        | Average Order Value
        |--------------------------------------------------------------------------
        |
        | Same spending order rule as customer details.
        |
        */

        $averageOrderValue = 0;

        if ($customer->spending_orders_count > 0) {

            $averageOrderValue =
                ((float) ($customer->total_spending ?? 0))
                / $customer->spending_orders_count;
        }


        return [

            'id' => $customer->id,

            'name' => $customer->name,

            'phone' => $customer->phone,

            'email' => $customer->email,

            'profile_image' => $customer->profile_image
                ? asset('storage/' . $customer->profile_image)
                : asset('user.png'),


            /*
            |--------------------------------------------------------------------------
            | Orders
            |--------------------------------------------------------------------------
            */

            'orders' => $customer->orders_count,

            /*
            |--------------------------------------------------------------------------
            | Spending
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            | Only paid / partial / partially_paid orders.
            |
            */

            'total_spending' => round(
                (float) ($customer->total_spending ?? 0),
                2
            ),

            'average_order_value' => round(
                $averageOrderValue,
                2
            ),


            /*
            |--------------------------------------------------------------------------
            | Last Order
            |--------------------------------------------------------------------------
            */

            'last_order' => $customer->orders_max_created_at

                ? Carbon::parse(
                    $customer->orders_max_created_at
                )->format('d M Y')

                : null,


            /*
            |--------------------------------------------------------------------------
            | Customer Statistics
            |--------------------------------------------------------------------------
            */

            'complaints' => $customer->complaints_count,

            'callback_requests' => $customer->callback_requests_count,

            'coupon_usages' => $customer->coupon_usages_count,

            'reviews' => $customer->reviews_count,

            'favourites' => $customer->favourites_count,

            'addresses' => $customer->addresses_count,


            /*
            |--------------------------------------------------------------------------
            | Member Since
            |--------------------------------------------------------------------------
            */

            'member_since' => $customer->created_at
                ? $customer->created_at->format('d M Y')
                : null,

        ];
    });


    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'status' => true,

        'message' => 'Customer report fetched successfully.',

        'filters' => [

            'from_date' => $request->from_date,

            'to_date' => $request->to_date,

            'customer' => $request->customer,

        ],

        'summary' => $summary,

        'top_customers_chart' => $topCustomersChart,

        'customers' => $customers,

    ]);
}

// /**
// |--------------------------------------------------------------------------
// | Payment Report
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/payments
// |
// | Filters
// |--------
// | from_date
// | to_date
// | payment_method
// | payment_status
// |
// */

public function paymentReport(Request $request)
{
    $validated = $request->validate([
        'from_date'      => 'nullable|date_format:Y-m-d',
        'to_date'        => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
        'payment_method' => 'nullable|string|max:50',
        'payment_status' => 'nullable|string|max:50',
        'store_id'       => 'nullable|integer|min:1',
        'page'           => 'nullable|integer|min:1',
        'per_page'       => 'nullable|integer|min:1|max:100',
    ]);

    $successStatuses = [
        'paid', 'success', 'successful', 'captured', 'completed',
    ];

    $failedStatuses = [
        'failed', 'failure', 'declined',
    ];

    $pendingStatuses = [
        'pending', 'created', 'initiated', 'processing',
    ];

    /*
    |--------------------------------------------------------------------------
    | Base query and filters
    |--------------------------------------------------------------------------
    */

    $makeQuery = function () use ($validated) {
        $query = Order::query()
            ->with([
                'user:id,name,phone',
                'deliveryZone:id,name',
                'payments.transactions',
            ]);

        if (!empty($validated['from_date'])) {
            $query->where(
                'orders.created_at',
                '>=',
                $validated['from_date'] . ' 00:00:00'
            );
        }

        if (!empty($validated['to_date'])) {
            $query->where(
                'orders.created_at',
                '<',
                Carbon::parse($validated['to_date'])
                    ->addDay()
                    ->startOfDay()
            );
        }

        // Each delivery zone is treated as a store.
        if (!empty($validated['store_id'])) {
            $query->where(
                'orders.delivery_zone_id',
                (int) $validated['store_id']
            );
        }

        if (!empty($validated['payment_method'])) {
            $method = strtolower(trim($validated['payment_method']));

            $query->whereRaw(
                'LOWER(COALESCE(orders.payment_method, ?)) = ?',
                ['', $method]
            );
        }

        return $query;
    };

    /*
    |--------------------------------------------------------------------------
    | Effective successful payment condition
    |--------------------------------------------------------------------------
    | A successful payment or transaction overrides a stale order-level
    | pending status in this report.
    |--------------------------------------------------------------------------
    */

    $applyPaid = function ($query) use ($successStatuses) {
        $query->where(function ($q) use ($successStatuses) {
            $q->whereIn(
                DB::raw("LOWER(COALESCE(orders.payment_status, ''))"),
                $successStatuses
            )
            ->orWhereHas('payments', function ($payment) use ($successStatuses) {
                $payment->whereIn(
                    DB::raw("LOWER(COALESCE(payments.status, ''))"),
                    $successStatuses
                );
            })
            ->orWhereHas(
                'payments.transactions',
                function ($transaction) use ($successStatuses) {
                    $transaction->whereIn(
                        DB::raw("LOWER(COALESCE(payment_transactions.status, ''))"),
                        $successStatuses
                    );
                }
            );
        });
    };

    /*
    |--------------------------------------------------------------------------
    | Effective failed payment condition
    |--------------------------------------------------------------------------
    */

    $applyFailed = function ($query) use (
        $failedStatuses,
        $applyPaid
    ) {
        $query->where(function ($q) use ($failedStatuses) {
            $q->whereIn(
                DB::raw("LOWER(COALESCE(orders.payment_status, ''))"),
                $failedStatuses
            )
            ->orWhereHas('payments', function ($payment) use ($failedStatuses) {
                $payment->whereIn(
                    DB::raw("LOWER(COALESCE(payments.status, ''))"),
                    $failedStatuses
                );
            })
            ->orWhereHas(
                'payments.transactions',
                function ($transaction) use ($failedStatuses) {
                    $transaction->whereIn(
                        DB::raw("LOWER(COALESCE(payment_transactions.status, ''))"),
                        $failedStatuses
                    );
                }
            );
        });

        // A successful payment takes priority over an old failed attempt.
        $query->whereDoesntHave('payments', function ($payment) use ($failedStatuses) {
            $payment->whereIn(
                DB::raw("LOWER(COALESCE(payments.status, ''))"),
                ['paid', 'success', 'successful', 'captured', 'completed']
            );
        });

        $query->whereDoesntHave(
            'payments.transactions',
            function ($transaction) {
                $transaction->whereIn(
                    DB::raw("LOWER(COALESCE(payment_transactions.status, ''))"),
                    ['paid', 'success', 'successful', 'captured', 'completed']
                );
            }
        );

        $query->whereNotIn(
            DB::raw("LOWER(COALESCE(orders.payment_status, ''))"),
            ['paid', 'success', 'successful', 'captured', 'completed']
        );
    };

    /*
    |--------------------------------------------------------------------------
    | Effective pending payment condition
    |--------------------------------------------------------------------------
    */

    $applyPending = function ($query) use ($applyPaid, $applyFailed) {
        $query->where(function ($q) {
            $q->whereIn(
                DB::raw("LOWER(COALESCE(orders.payment_status, ''))"),
                ['', 'pending', 'created', 'initiated', 'processing']
            )
            ->orWhereNull('orders.payment_status');
        });

        // Do not count successful or failed transactions as pending.
        $query->whereDoesntHave('payments', function ($payment) {
            $payment->whereIn(
                DB::raw("LOWER(COALESCE(payments.status, ''))"),
                ['paid', 'success', 'successful', 'captured', 'completed',
                 'failed', 'failure', 'declined']
            );
        });

        $query->whereDoesntHave(
            'payments.transactions',
            function ($transaction) {
                $transaction->whereIn(
                    DB::raw("LOWER(COALESCE(payment_transactions.status, ''))"),
                    ['paid', 'success', 'successful', 'captured', 'completed',
                     'failed', 'failure', 'declined']
                );
            }
        );
    };

    /*
    |--------------------------------------------------------------------------
    | Apply optional status filter
    |--------------------------------------------------------------------------
    */

    $base = $makeQuery();

    $requestedStatus = strtolower(
        trim($validated['payment_status'] ?? '')
    );

    if (in_array($requestedStatus, $successStatuses, true)) {
        $applyPaid($base);
    } elseif (in_array($requestedStatus, $failedStatuses, true)) {
        $applyFailed($base);
    } elseif (in_array($requestedStatus, $pendingStatuses, true)) {
        $applyPending($base);
    }

    /*
    |--------------------------------------------------------------------------
    | Summary
    |--------------------------------------------------------------------------
    */

    $summaryQuery = $makeQuery();

    $totalTransactions = (clone $summaryQuery)->count('orders.id');

    $paidTransactions = (clone $summaryQuery)
        ->where(function ($q) use ($applyPaid) {
            $applyPaid($q);
        })
        ->count('orders.id');

    $pendingTransactions = (clone $summaryQuery)
        ->where(function ($q) use ($applyPending) {
            $applyPending($q);
        })
        ->count('orders.id');

    $failedTransactions = (clone $summaryQuery)
        ->where(function ($q) use ($applyFailed) {
            $applyFailed($q);
        })
        ->count('orders.id');

    $paidAmount = (clone $summaryQuery)
        ->where(function ($q) use ($applyPaid) {
            $applyPaid($q);
        })
        ->sum('orders.total_amount');

    $pendingAmount = (clone $summaryQuery)
        ->where(function ($q) use ($applyPending) {
            $applyPending($q);
        })
        ->sum('orders.total_amount');

    $summary = [
        'total_transactions' => (int) $totalTransactions,
        'paid_transactions' => (int) $paidTransactions,
        'pending_transactions' => (int) $pendingTransactions,
        'failed_transactions' => (int) $failedTransactions,

        'cod_orders' => (clone $summaryQuery)
            ->whereRaw("LOWER(COALESCE(orders.payment_method, '')) IN ('cod', 'cash_on_delivery')")
            ->count('orders.id'),

        'online_orders' => (clone $summaryQuery)
            ->whereRaw("LOWER(COALESCE(orders.payment_method, '')) NOT IN ('cod', 'cash_on_delivery', '')")
            ->count('orders.id'),

        'paid_amount' => round((float) $paidAmount, 2),
        'pending_amount' => round((float) $pendingAmount, 2),
    ];

    /*
    |--------------------------------------------------------------------------
    | Charts
    |--------------------------------------------------------------------------
    */

    $methodChart = [
        ['label' => 'COD', 'value' => $summary['cod_orders']],
        ['label' => 'Online', 'value' => $summary['online_orders']],
    ];

    $statusChart = [
        ['label' => 'Paid', 'value' => $summary['paid_transactions']],
        ['label' => 'Pending', 'value' => $summary['pending_transactions']],
        ['label' => 'Failed', 'value' => $summary['failed_transactions']],
    ];

    $dailyQuery = $makeQuery();
    $applyPaid($dailyQuery);

    $dailyCollection = $dailyQuery
        ->selectRaw('DATE(orders.created_at) as collection_date')
        ->selectRaw('SUM(orders.total_amount) as amount')
        ->groupBy('collection_date')
        ->orderBy('collection_date')
        ->get()
        ->map(function ($row) {
            return [
                'date' => Carbon::parse($row->collection_date)->format('d M'),
                'amount' => round((float) $row->amount, 2),
            ];
        })
        ->values();

    /*
    |--------------------------------------------------------------------------
    | Store list for dropdown
    |--------------------------------------------------------------------------
    */

    $stores = DeliveryZone::query()
        ->select('id', 'name')
        ->orderBy('name')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | Paginated payment report
    |--------------------------------------------------------------------------
    */

    $perPage = (int) ($validated['per_page'] ?? 20);

    $payments = $base
        ->orderByDesc('orders.created_at')
        ->paginate($perPage);

    $payments->getCollection()->transform(function ($order) use (
        $successStatuses,
        $failedStatuses
    ) {
        $paymentRecords = $order->payments ?? collect();

        $transactionRecords = $paymentRecords->flatMap(
            fn ($payment) => $payment->transactions ?? collect()
        );

        $orderStatus = strtolower($order->payment_status ?? 'pending');

        $hasSuccessfulPayment =
            in_array($orderStatus, $successStatuses, true)
            || $paymentRecords->contains(
                fn ($payment) => in_array(
                    strtolower($payment->status ?? ''),
                    $successStatuses,
                    true
                )
            )
            || $transactionRecords->contains(
                fn ($transaction) => in_array(
                    strtolower($transaction->status ?? ''),
                    $successStatuses,
                    true
                )
            );

        $hasFailedPayment =
            in_array($orderStatus, $failedStatuses, true)
            || $paymentRecords->contains(
                fn ($payment) => in_array(
                    strtolower($payment->status ?? ''),
                    $failedStatuses,
                    true
                )
            )
            || $transactionRecords->contains(
                fn ($transaction) => in_array(
                    strtolower($transaction->status ?? ''),
                    $failedStatuses,
                    true
                )
            );

        // Successful payment wins if there was an earlier failed attempt.
        $effectiveStatus = $hasSuccessfulPayment
            ? 'Paid'
            : ($hasFailedPayment ? 'Failed' : 'Pending');

        $latestPayment = $paymentRecords
            ->sortByDesc('id')
            ->first();

        $latestTransaction = $transactionRecords
            ->sortByDesc('id')
            ->first();

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'customer' => $order->user?->name,
            'phone' => $order->user?->phone,

            'store_id' => $order->delivery_zone_id,
            'store_name' => $order->deliveryZone?->name ?? 'Unknown store',

            'payment_method' => strtoupper(
                $order->payment_method
                    ?? $latestPayment?->payment_method
                    ?? 'UNKNOWN'
            ),

            'payment_status' => $effectiveStatus,
            'order_payment_status' => $order->payment_status,

            'gateway' => $latestPayment?->gateway
                ?? $latestTransaction?->gateway,

            'transaction_id' => $latestTransaction?->transaction_id
                ?? $latestPayment?->transaction_id,

            'amount' => round((float) $order->total_amount, 2),

            'gateway_paid_amount' => round(
                (float) ($latestPayment?->paid_amount
                    ?? $latestPayment?->amount
                    ?? 0),
                2
            ),

            'gateway_status' => $latestTransaction?->status
                ?? $latestPayment?->status,

            'order_status' => ucfirst(
                str_replace('_', ' ', $order->status ?? '')
            ),

            'date' => $order->created_at
                ? $order->created_at->format('d M Y h:i A')
                : null,
        ];
    });

    return response()->json([
        'status' => true,
        'message' => 'Payment report fetched successfully.',

        'filters' => [
            'from_date' => $validated['from_date'] ?? null,
            'to_date' => $validated['to_date'] ?? null,
            'payment_method' => $validated['payment_method'] ?? '',
            'payment_status' => $validated['payment_status'] ?? '',
            'store_id' => $validated['store_id'] ?? '',
        ],

        'stores' => $stores,
        'summary' => $summary,
        'payment_method_chart' => $methodChart,
        'payment_status_chart' => $statusChart,
        'daily_collection_chart' => $dailyCollection,
        'payments' => $payments,
    ]);
}



// /**
// |--------------------------------------------------------------------------
// | Inventory Report
// |--------------------------------------------------------------------------
// |
// | GET /api/admin/reports/inventory
// |
// | Filters:
// | category_id
// | stock_status
// | search
// |
// */
public function inventoryReport(Request $request)
{
    /*
    |--------------------------------------------------------------------------
    | Filters
    |--------------------------------------------------------------------------
    */

    $zoneId = $request->input('delivery_zone_id');
    $search = $request->input('search');

    /*
    |--------------------------------------------------------------------------
    | Product Query
    |--------------------------------------------------------------------------
    */

    $query = Product::with([
        'categories',
        'weightVariants',
        'inventories.deliveryZone',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Search
    |--------------------------------------------------------------------------
    */

    if ($request->filled('search')) {
        $query->where('name', 'LIKE', '%' . $search . '%');
    }

    /*
    |--------------------------------------------------------------------------
    | Category
    |--------------------------------------------------------------------------
    */

    if ($request->filled('category_id')) {
        $query->whereHas('categories', function ($q) use ($request) {
            $q->where(
                'categories.id',
                $request->category_id
            );
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Store / Delivery Zone
    |--------------------------------------------------------------------------
    */

    if ($zoneId) {
        $query->whereHas('inventories', function ($q) use ($zoneId) {
            $q->where(
                'delivery_zone_id',
                $zoneId
            );
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Products
    |--------------------------------------------------------------------------
    */

    $products = $query
        ->latest()
        ->paginate(
            $request->input('per_page', 20)
        );

    /*
    |--------------------------------------------------------------------------
    | Transform Products
    |--------------------------------------------------------------------------
    */

    $products->getCollection()->transform(
        function ($product) use ($zoneId) {

            /*
            |--------------------------------------------------------------------------
            | Product Inventories
            |--------------------------------------------------------------------------
            */

            $inventories = $product->inventories;

            if ($zoneId) {
                $inventories = $inventories->where(
                    'delivery_zone_id',
                    $zoneId
                );
            }

            /*
            |--------------------------------------------------------------------------
            | TOTAL PRODUCT STOCK
            |--------------------------------------------------------------------------
            */

            $totalStock = (int) $inventories->sum('stock');

            /*
            |--------------------------------------------------------------------------
            | PRODUCT STATUS
            |--------------------------------------------------------------------------
            |
            | < 10  = Low Stock
            | <= 0  = Out of Stock
            */

            if ($totalStock <= 0) {

                $productStatus = 'Out of Stock';

            } elseif ($totalStock < 10) {

                $productStatus = 'Low Stock';

            } else {

                $productStatus = 'Available';
            }

            /*
            |--------------------------------------------------------------------------
            | VARIANTS
            |--------------------------------------------------------------------------
            */

            $variants = $product->weightVariants
                ->map(function ($variant) use ($inventories) {

                    /*
                    |--------------------------------------------------------------------------
                    | Variant Inventory
                    |--------------------------------------------------------------------------
                    */

                    $variantInventories = $inventories->where(
                        'product_variant_id',
                        $variant->id
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Variant Total Stock
                    |--------------------------------------------------------------------------
                    */

                    $variantStock = (int) $variantInventories->sum(
                        'stock'
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Variant Status
                    |--------------------------------------------------------------------------
                    |
                    | < 5 = Low Stock
                    | <= 0 = Out of Stock
                    */

                    if ($variantStock <= 0) {

                        $variantStatus = 'Out of Stock';

                    } elseif ($variantStock < 5) {

                        $variantStatus = 'Low Stock';

                    } else {

                        $variantStatus = 'Available';
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Store Wise Variant Stock
                    |--------------------------------------------------------------------------
                    */

                    $storeStocks = $variantInventories
                        ->map(function ($inventory) {

                            $stock = (int) $inventory->stock;

                            if ($stock <= 0) {

                                $status = 'Out of Stock';

                            } elseif ($stock < 5) {

                                $status = 'Low Stock';

                            } else {

                                $status = 'Available';
                            }

                            return [
                                'delivery_zone_id' =>
                                    $inventory->delivery_zone_id,

                                'store_name' =>
                                    optional(
                                        $inventory->deliveryZone
                                    )->name,

                                'stock' =>
                                    $stock,

                                'status' =>
                                    $status,
                            ];
                        })
                        ->values();

                    return [
                        'id' =>
                            $variant->id,

                        'variant_name' =>
                            $variant->weight ??
                            $variant->size ??
                            'Variant',

                        'price' =>
                            (float) $variant->price,

                        'stock' =>
                            $variantStock,

                        'status' =>
                            $variantStatus,

                        'stores' =>
                            $storeStocks,
                    ];
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | PRODUCT INVENTORY VALUE
            |--------------------------------------------------------------------------
            */

            $inventoryValue = $inventories->sum(
                function ($inventory) use ($product) {

                    return
                        ((float) $inventory->stock) *
                        ((float) $product->price);
                }
            );

            /*
            |--------------------------------------------------------------------------
            | STORE-WISE PRODUCT STOCK
            |--------------------------------------------------------------------------
            */

            $stores = $inventories
                ->groupBy('delivery_zone_id')
                ->map(function ($items) {

                    $first = $items->first();

                    $stock = (int) $items->sum('stock');

                    if ($stock <= 0) {

                        $status = 'Out of Stock';

                    } elseif ($stock < 10) {

                        $status = 'Low Stock';

                    } else {

                        $status = 'Available';
                    }

                    return [

                        'delivery_zone_id' =>
                            $first->delivery_zone_id,

                        'store_name' =>
                            optional(
                                $first->deliveryZone
                            )->name,

                        'stock' =>
                            $stock,

                        'status' =>
                            $status,
                    ];
                })
                ->values();

            /*
            |--------------------------------------------------------------------------
            | RETURN PRODUCT
            |--------------------------------------------------------------------------
            */

            return [

                'id' =>
                    $product->id,

                'name' =>
                    $product->name,

                'thumbnail' =>
                    $product->thumbnail
                        ? asset(
                            'storage/' .
                            $product->thumbnail
                        )
                        : null,

                'price' =>
                    (float) $product->price,

                'stock' =>
                    $totalStock,

                'inventory_value' =>
                    round(
                        (float) $inventoryValue,
                        2
                    ),

                'status' =>
                    $productStatus,

                'categories' =>
                    $product->categories
                        ->pluck('name')
                        ->values(),

                'variants' =>
                    $variants,

                'stores' =>
                    $stores,
            ];
        }
    );

    /*
    |--------------------------------------------------------------------------
    | SUMMARY
    |--------------------------------------------------------------------------
    */

    $allProductsQuery = Product::with([
        'inventories'
    ]);

    if ($request->filled('search')) {
        $allProductsQuery->where(
            'name',
            'LIKE',
            '%' . $search . '%'
        );
    }

    if ($request->filled('category_id')) {

        $allProductsQuery->whereHas(
            'categories',
            function ($q) use ($request) {

                $q->where(
                    'categories.id',
                    $request->category_id
                );
            }
        );
    }

    $allProducts = $allProductsQuery->get();

    $totalProducts = $allProducts->count();

    $availableProducts = 0;
    $lowStockProducts = 0;
    $outOfStockProducts = 0;

    foreach ($allProducts as $product) {

        $inventories = $product->inventories;

        if ($zoneId) {

            $inventories = $inventories->where(
                'delivery_zone_id',
                $zoneId
            );
        }

        $stock = (int) $inventories->sum('stock');

        if ($stock <= 0) {

            $outOfStockProducts++;

        } elseif ($stock < 10) {

            $lowStockProducts++;

        } else {

            $availableProducts++;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | INVENTORY QUANTITY
    |--------------------------------------------------------------------------
    */

    $inventoryQuery = ZoneInventory::query();

    if ($zoneId) {

        $inventoryQuery->where(
            'delivery_zone_id',
            $zoneId
        );
    }

    $inventoryQuantity = (int) $inventoryQuery->sum('stock');

    /*
    |--------------------------------------------------------------------------
    | INVENTORY VALUE
    |--------------------------------------------------------------------------
    */

    $inventoryValueQuery = ZoneInventory::query()
        ->join(
            'products',
            'products.id',
            '=',
            'zone_inventory.product_id'
        )
        ->whereNull(
            'products.deleted_at'
        );

    if ($zoneId) {

        $inventoryValueQuery->where(
            'zone_inventory.delivery_zone_id',
            $zoneId
        );
    }

    if ($request->filled('search')) {

        $inventoryValueQuery->where(
            'products.name',
            'LIKE',
            '%' . $search . '%'
        );
    }

    $inventoryValue = $inventoryValueQuery->sum(
        DB::raw(
            'zone_inventory.stock * products.price'
        )
    );

    /*
    |--------------------------------------------------------------------------
    | CATEGORY CHART
    |--------------------------------------------------------------------------
    */

    $categoryChart = Category::with('products')
        ->get()
        ->map(function ($category) use ($zoneId) {

            $productIds = $category->products
                ->pluck('id');

            $stockQuery = ZoneInventory::whereIn(
                'product_id',
                $productIds
            );

            if ($zoneId) {

                $stockQuery->where(
                    'delivery_zone_id',
                    $zoneId
                );
            }

            return [

                'category' =>
                    $category->name,

                'products' =>
                    $productIds->count(),

                'stock' =>
                    (int) $stockQuery->sum('stock'),
            ];
        })
        ->values();

    /*
    |--------------------------------------------------------------------------
    | LOW + OUT OF STOCK WIDGET
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | This uses the CURRENT PAGINATED products.
    |
    */

    $lowStockWidget = $products
        ->getCollection()
        ->flatMap(function ($product) {

            /*
            |--------------------------------------------------------------------------
            | Product Level
            |--------------------------------------------------------------------------
            */

            $items = collect();

            if (
                $product['status'] === 'Low Stock' ||
                $product['status'] === 'Out of Stock'
            ) {

                $items->push([
                    'type' => 'product',

                    'product_id' =>
                        $product['id'],

                    'name' =>
                        $product['name'],

                    'variant_name' =>
                        null,

                    'stock' =>
                        $product['stock'],

                    'status' =>
                        $product['status'],

                    'thumbnail' =>
                        $product['thumbnail'],
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Variant Level
            |--------------------------------------------------------------------------
            */

            foreach ($product['variants'] as $variant) {

                if (
                    $variant['status'] === 'Low Stock' ||
                    $variant['status'] === 'Out of Stock'
                ) {

                    $items->push([
                        'type' => 'variant',

                        'product_id' =>
                            $product['id'],

                        'name' =>
                            $product['name'],

                        'variant_name' =>
                            $variant['variant_name'],

                        'stock' =>
                            $variant['stock'],

                        'status' =>
                            $variant['status'],

                        'thumbnail' =>
                            $product['thumbnail'],
                    ]);
                }
            }

            return $items;
        })
        ->values();

    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    return response()->json([

        'status' =>
            true,

        'message' =>
            'Inventory report fetched successfully.',

        'summary' => [

            'total_products' =>
                $totalProducts,

            'available_products' =>
                $availableProducts,

            'low_stock_products' =>
                $lowStockProducts,

            'out_of_stock_products' =>
                $outOfStockProducts,

            'inventory_quantity' =>
                $inventoryQuantity,

            'inventory_value' =>
                round(
                    (float) $inventoryValue,
                    2
                ),
        ],

        'category_chart' =>
            $categoryChart,

        'low_stock_widget' =>
            $lowStockWidget,

        'products' =>
            $products,
    ]);
}

}