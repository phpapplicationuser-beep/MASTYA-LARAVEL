<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class UserController extends Controller
{
    /**
     * User Listing
     */
    public function index(Request $request)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | CUSTOMER QUERY
        |--------------------------------------------------------------------------
        |
        | Keep the customer listing calculations consistent with show().
        |
        | Spending orders:
        | - paid
        | - partial
        | - partially_paid
        |
        */

            $query = User::query()

                /*
            |--------------------------------------------------------------------------
            | TOTAL ORDERS
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'orders as orders_count'
                ])


                /*
            |--------------------------------------------------------------------------
            | SPENDING ORDERS COUNT
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'orders as spending_orders_count' => function ($query) {

                        $query->whereIn(
                            'payment_status',
                            [
                                'paid',
                                'partial',
                                'partially_paid',
                            ]
                        );
                    }
                ])


                /*
            |--------------------------------------------------------------------------
            | TOTAL SPENDING
            |--------------------------------------------------------------------------
            |
            | Same calculation rule as show().
            |
            */

                ->withSum([
                    'orders as total_spending' => function ($query) {

                        $query->whereIn(
                            'payment_status',
                            [
                                'paid',
                                'partial',
                                'partially_paid',
                            ]
                        );
                    }
                ], 'total_amount')


                /*
            |--------------------------------------------------------------------------
            | PENDING ORDER AMOUNT
            |--------------------------------------------------------------------------
            */

                ->withSum([
                    'orders as pending_orders_amount' => function ($query) {

                        $query->where(
                            'payment_status',
                            'pending'
                        );
                    }
                ], 'total_amount')


                /*
            |--------------------------------------------------------------------------
            | COMPLAINTS
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'complaints as complaints_count'
                ])


                /*
            |--------------------------------------------------------------------------
            | CALLBACK REQUESTS
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'callbackRequests as callback_requests_count'
                ])


                /*
            |--------------------------------------------------------------------------
            | COUPON USAGE
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'couponUsages as coupon_usages_count'
                ])


                /*
            |--------------------------------------------------------------------------
            | REVIEWS
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'reviews as reviews_count'
                ])


                /*
            |--------------------------------------------------------------------------
            | FAVOURITES
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'favourites as favourites_count'
                ])


                /*
            |--------------------------------------------------------------------------
            | ADDRESSES
            |--------------------------------------------------------------------------
            */

                ->withCount([
                    'addresses as addresses_count'
                ]);


            /*
        |--------------------------------------------------------------------------
        | SEARCH
        |--------------------------------------------------------------------------
        */

            if ($request->filled('search')) {

                $search = $request->search;

                $query->where(function ($q) use ($search) {

                    $q->where(
                        'name',
                        'like',
                        "%{$search}%"
                    )

                        ->orWhere(
                            'email',
                            'like',
                            "%{$search}%"
                        )

                        ->orWhere(
                            'phone',
                            'like',
                            "%{$search}%"
                        );
                });
            }


            /*
        |--------------------------------------------------------------------------
        | STATUS FILTER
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
        | PAGINATION
        |--------------------------------------------------------------------------
        */

            $users = $query
                ->latest()
                ->paginate(20);


            /*
        |--------------------------------------------------------------------------
        | FORMAT CUSTOMER DATA
        |--------------------------------------------------------------------------
        |
        | Calculate:
        | - average order value
        | - last order
        |
        | without changing the pagination structure.
        |
        */

            $users->getCollection()->transform(
                function ($user) {

                    /*
                |--------------------------------------------------------------------------
                | TOTAL SPENDING
                |--------------------------------------------------------------------------
                */

                    $totalSpending =
                        (float) (
                            $user->total_spending ?? 0
                        );


                    /*
                |--------------------------------------------------------------------------
                | SPENDING ORDER COUNT
                |--------------------------------------------------------------------------
                */

                    $spendingOrdersCount =
                        (int) (
                            $user->spending_orders_count ?? 0
                        );


                    /*
                |--------------------------------------------------------------------------
                | AVERAGE ORDER VALUE
                |--------------------------------------------------------------------------
                */

                    $averageOrderValue =
                        $spendingOrdersCount > 0

                        ? $totalSpending /
                        $spendingOrdersCount

                        : 0;


                    /*
                |--------------------------------------------------------------------------
                | LAST ORDER
                |--------------------------------------------------------------------------
                */

                    $lastOrder = $user->orders()
                        ->latest()
                        ->first();


                    /*
                |--------------------------------------------------------------------------
                | NORMALIZE RESPONSE
                |--------------------------------------------------------------------------
                */

                    $user->orders =
                        (int) (
                            $user->orders_count ?? 0
                        );

                    $user->total_spending =
                        round(
                            $totalSpending,
                            2
                        );

                    $user->average_order_value =
                        round(
                            $averageOrderValue,
                            2
                        );

                    $user->last_order =
                        $lastOrder?->created_at;

                    $user->last_order_id =
                        $lastOrder?->id;

                    $user->last_order_number =
                        $lastOrder?->order_number;

                    $user->member_since =
                        $user->created_at;

                    $user->complaints =
                        (int) (
                            $user->complaints_count ?? 0
                        );

                    $user->callback_requests =
                        (int) (
                            $user->callback_requests_count ?? 0
                        );

                    $user->coupon_usages =
                        (int) (
                            $user->coupon_usages_count ?? 0
                        );

                    $user->reviews =
                        (int) (
                            $user->reviews_count ?? 0
                        );

                    $user->favourites =
                        (int) (
                            $user->favourites_count ?? 0
                        );

                    $user->addresses =
                        (int) (
                            $user->addresses_count ?? 0
                        );


                    /*
                |--------------------------------------------------------------------------
                | OPTIONAL COUNTS USED INTERNALLY
                |--------------------------------------------------------------------------
                */

                    $user->spending_orders =
                        $spendingOrdersCount;

                    $user->pending_orders_amount =
                        round(
                            (float) (
                                $user->pending_orders_amount ?? 0
                            ),
                            2
                        );


                    /*
                |--------------------------------------------------------------------------
                | CLEAN INTERNAL FIELDS
                |--------------------------------------------------------------------------
                */

                    unset(
                        $user->orders_count,
                        $user->spending_orders_count,
                        $user->total_spending,
                        $user->complaints_count,
                        $user->callback_requests_count,
                        $user->coupon_usages_count,
                        $user->reviews_count,
                        $user->favourites_count,
                        $user->addresses_count
                    );


                    return $user;
                }
            );


            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' => true,

                'message' =>
                'Users fetched successfully',

                'data' => $users,

            ]);
        } catch (\Throwable $e) {

            \Log::error(
                'Failed to fetch customers',
                [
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
                'Failed to fetch customers',

                'error' =>
                config('app.debug')
                    ? $e->getMessage()
                    : null,

            ], 500);
        }
    }

    /**
     * User Details
     */
    public function show($id)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | FIND CUSTOMER
        |--------------------------------------------------------------------------
        */

            $customer = User::query()
                ->find($id);

            if (!$customer) {

                return response()->json([

                    'status' => false,

                    'message' =>
                    'Customer not found',

                ], 404);
            }


            /*
        |--------------------------------------------------------------------------
        | ADDRESSES
        |--------------------------------------------------------------------------
        */

            $addresses = $customer->addresses()
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | ORDERS
        |--------------------------------------------------------------------------
        |
        | Load everything required by the customer details page.
        |
        */

            $orders = $customer->orders()
                ->with([
                    'items',
                    'payment.transactions',
                    'payment.refunds',
                    'statusHistories',
                    'deliveryZone',
                    'deliveryAgent',
                ])
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | PAID / VALID ORDERS
        |--------------------------------------------------------------------------
        |
        | Do not count cancelled/failed orders as customer spending.
        |
        */

            $spendingOrders = $orders->filter(function ($order) {

                return in_array(
                    strtolower((string) $order->payment_status),
                    [
                        'paid',
                        'partial',
                        'partially_paid',
                    ],
                    true
                );
            });


            /*
        |--------------------------------------------------------------------------
        | TOTAL SPENDING
        |--------------------------------------------------------------------------
        */

            $totalSpending = $spendingOrders->sum(
                function ($order) {

                    return (float) $order->total_amount;
                }
            );


            /*
        |--------------------------------------------------------------------------
        | REFUNDS
        |--------------------------------------------------------------------------
        */

            $totalRefunded = 0;

            foreach ($orders as $order) {

                if (
                    $order->payment &&
                    $order->payment->refunds
                ) {

                    $totalRefunded += $order->payment->refunds
                        ->where('status', 'processed')
                        ->sum(function ($refund) {

                            return (float) $refund->amount;
                        });
                }
            }


            /*
        |--------------------------------------------------------------------------
        | NET SPENDING
        |--------------------------------------------------------------------------
        */

            $netSpending =
                max(
                    0,
                    $totalSpending - $totalRefunded
                );


            /*
        |--------------------------------------------------------------------------
        | ORDER STATISTICS
        |--------------------------------------------------------------------------
        */

            $totalOrders = $orders->count();

            $deliveredOrders = $orders
                ->where('status', 'delivered')
                ->count();

            $cancelledOrders = $orders
                ->where('status', 'cancelled')
                ->count();

            $activeOrders = $orders
                ->filter(function ($order) {

                    return in_array(
                        strtolower((string) $order->status),
                        [
                            'pending',
                            'confirmed',
                            'processing',
                            'pickup',
                            'out_for_delivery',
                        ],
                        true
                    );
                })
                ->count();


            /*
        |--------------------------------------------------------------------------
        | AVERAGE ORDER VALUE
        |--------------------------------------------------------------------------
        */

            $averageOrderValue =
                $spendingOrders->count() > 0

                ? $totalSpending /
                $spendingOrders->count()

                : 0;


            /*
        |--------------------------------------------------------------------------
        | LAST ORDER
        |--------------------------------------------------------------------------
        */

            $lastOrder = $orders->first();


            /*
        |--------------------------------------------------------------------------
        | COMPLAINTS
        |--------------------------------------------------------------------------
        */

            $complaints = $customer->complaints()
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | CALLBACK REQUESTS
        |--------------------------------------------------------------------------
        */

            $callbackRequests =
                $customer->callbackRequests()
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | SUPPORT REQUESTS
        |--------------------------------------------------------------------------
        */

            $supportRequests =
                $customer->supportRequests()
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | FAVOURITES
        |--------------------------------------------------------------------------
        */

            $favourites =
                $customer->favourites()
                ->with('product')
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | REVIEWS
        |--------------------------------------------------------------------------
        */

            $reviews =
                $customer->reviews()
                ->with([
                    'product',
                    'images',
                ])
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | COUPON USAGES
        |--------------------------------------------------------------------------
        */

            $couponUsages =
                $customer->couponUsages()
                ->with([
                    'coupon',
                    'order',
                ])
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | DEVICES
        |--------------------------------------------------------------------------
        */

            $devices =
                $customer->devices()
                ->latest()
                ->get();


            /*
        |--------------------------------------------------------------------------
        | PAYMENT SUMMARY
        |--------------------------------------------------------------------------
        */

            $paymentSummary = [

                'total_paid' => 0,

                'total_pending' => 0,

                'total_failed' => 0,

                'total_refunded' =>
                round($totalRefunded, 2),

            ];


            foreach ($orders as $order) {

                if (!$order->payment) {
                    continue;
                }

                $payment =
                    $order->payment;

                $amount =
                    (float) (
                        $payment->paid_amount
                        ?? $payment->amount
                        ?? 0
                    );

                switch (strtolower(
                        (string) $payment->status
                    )) {

                    case 'paid':

                        $paymentSummary['total_paid']
                            += $amount;

                        break;

                    case 'pending':

                        $paymentSummary['total_pending']
                            += $amount;

                        break;

                    case 'failed':

                        $paymentSummary['total_failed']
                            += $amount;

                        break;
                }
            }


            /*
        |--------------------------------------------------------------------------
        | CUSTOMER SUMMARY
        |--------------------------------------------------------------------------
        */

            $summary = [

                'orders' =>
                $totalOrders,

                'total_orders' =>
                $totalOrders,

                'delivered_orders' =>
                $deliveredOrders,

                'cancelled_orders' =>
                $cancelledOrders,

                'active_orders' =>
                $activeOrders,

                'total_spending' =>
                round($totalSpending, 2),

                'total_refunded' =>
                round($totalRefunded, 2),

                'net_spending' =>
                round($netSpending, 2),

                'average_order_value' =>
                round($averageOrderValue, 2),

                'last_order' =>
                $lastOrder?->created_at,

                'last_order_id' =>
                $lastOrder?->id,

                'last_order_number' =>
                $lastOrder?->order_number,

                'member_since' =>
                $customer->created_at,

                'wallet_balance' =>
                (float) (
                    $customer->wallet_balance ?? 0
                ),

                'addresses_count' =>
                $addresses->count(),

                'favourites_count' =>
                $favourites->count(),

                'reviews_count' =>
                $reviews->count(),

                'complaints_count' =>
                $complaints->count(),

                'callback_requests_count' =>
                $callbackRequests->count(),

                'support_requests_count' =>
                $supportRequests->count(),

                'coupon_usages_count' =>
                $couponUsages->count(),

            ];


            /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

            return response()->json([

                'status' => true,

                'message' =>
                'Customer details retrieved successfully',

                'data' => [

                    /*
                |--------------------------------------------------------------------------
                | CUSTOMER
                |--------------------------------------------------------------------------
                */

                    'customer' => $customer,


                    /*
                |--------------------------------------------------------------------------
                | SUMMARY
                |--------------------------------------------------------------------------
                */

                    'summary' => $summary,


                    /*
                |--------------------------------------------------------------------------
                | PAYMENT SUMMARY
                |--------------------------------------------------------------------------
                */

                    'payment_summary' =>
                    $paymentSummary,


                    /*
                |--------------------------------------------------------------------------
                | ADDRESSES
                |--------------------------------------------------------------------------
                */

                    'addresses' =>
                    $addresses,


                    /*
                |--------------------------------------------------------------------------
                | ORDERS
                |--------------------------------------------------------------------------
                */

                    'orders' =>
                    $orders,


                    /*
                |--------------------------------------------------------------------------
                | COMPLAINTS
                |--------------------------------------------------------------------------
                */

                    'complaints' =>
                    $complaints,


                    /*
                |--------------------------------------------------------------------------
                | CALLBACK REQUESTS
                |--------------------------------------------------------------------------
                */

                    'callback_requests' =>
                    $callbackRequests,


                    /*
                |--------------------------------------------------------------------------
                | SUPPORT REQUESTS
                |--------------------------------------------------------------------------
                */

                    'support_requests' =>
                    $supportRequests,


                    /*
                |--------------------------------------------------------------------------
                | FAVOURITES
                |--------------------------------------------------------------------------
                */

                    'favourites' =>
                    $favourites,


                    /*
                |--------------------------------------------------------------------------
                | REVIEWS
                |--------------------------------------------------------------------------
                */

                    'reviews' =>
                    $reviews,


                    /*
                |--------------------------------------------------------------------------
                | COUPON USAGES
                |--------------------------------------------------------------------------
                */

                    'coupon_usages' =>
                    $couponUsages,


                    /*
                |--------------------------------------------------------------------------
                | DEVICES
                |--------------------------------------------------------------------------
                */

                    'devices' =>
                    $devices,

                ],

            ], 200);
        } catch (\Throwable $e) {

            \Log::error(
                'Failed to retrieve customer details',
                [
                    'customer_id' => $id,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]
            );

            return response()->json([

                'status' => false,

                'message' =>
                'Failed to retrieve customer details',

                'error' =>
                config('app.debug')
                    ? $e->getMessage()
                    : null

            ], 500);
        }
    }

    /**
     * Delete User
     */
    public function destroy($id)
    {
        $user = User::find($id);

        if (!$user) {

            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        $user->delete();

        return response()->json([
            'status' => true,
            'message' => 'User deleted successfully'
        ]);
    }

    /**
     * Change User Status
     */
    public function changeStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|boolean'
        ]);

        $user = User::find($id);

        if (!$user) {

            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        $user->update([
            'is_active' => $request->status
        ]);

        return response()->json([
            'status' => true,
            'message' => $request->status
                ? 'User activated successfully'
                : 'User deactivated successfully',
            'data' => $user
        ]);
    }
}
