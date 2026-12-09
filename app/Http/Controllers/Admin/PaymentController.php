<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\RazorpayPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    /**
     * Re-check Razorpay payment status for an order.
     *
     * This uses the exact same payment verification service
     * used by the scheduler.
     */
    public function recheckRazorpayPayment(
        Request $request,
        $orderId,
        RazorpayPaymentService $razorpayService
    ) {

        try {

            /*
            |--------------------------------------------------------------------------
            | Find order
            |--------------------------------------------------------------------------
            */

            $order =
                Order::with('payment')
                    ->findOrFail(
                        $orderId
                    );

            /*
            |--------------------------------------------------------------------------
            | Validate online payment
            |--------------------------------------------------------------------------
            */

            if (
                $order->payment_method !==
                'online'
            ) {

                return response()->json([
                    'status' =>
                        false,

                    'message' =>
                        'Razorpay verification is only available for online payments.',
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Validate payment
            |--------------------------------------------------------------------------
            */

            if (!$order->payment) {

                return response()->json([
                    'status' =>
                        false,

                    'message' =>
                        'Payment record not found for this order.',
                ], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | Common Razorpay verification
            |--------------------------------------------------------------------------
            */

            $result =
                $razorpayService->verifyOrder(
                    $order
                );

            /*
            |--------------------------------------------------------------------------
            | Return response
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status' =>
                    $result['status'] ?? false,

                'message' =>
                    $result['message'] ??
                    'Razorpay payment status checked.',

                'data' => [
                    'order_id' =>
                        $order->id,

                    'order_number' =>
                        $order->order_number,

                    'razorpay_order_id' =>
                        $order->payment->transaction_id,

                    'payment_status' =>
                        $result['payment_status']
                        ?? $order->fresh()->payment_status,

                    'order_payment_status' =>
                        $order->fresh()->payment_status,

                    'order_status' =>
                        $order->fresh()->status,

                    'paid_amount' =>
                        (float) (
                            $order->payment
                                ->fresh()
                                ->paid_amount
                            ?? 0
                        ),

                    'balance_amount' =>
                        (float) (
                            $order->payment
                                ->fresh()
                                ->balance_amount
                            ?? $order->payment->amount
                        ),

                    'state' =>
                        $result['state'] ?? null,

                    'razorpay_payment_id' =>
                        $result['razorpay_payment_id']
                        ?? null,

                    'razorpay_order' =>
                        $result['razorpay_order']
                        ?? null,

                    'razorpay_payments' =>
                        $result['razorpay_payments']
                        ?? [],
                ],
            ]);

        } catch (\Throwable $e) {

            Log::error(
                'Razorpay payment re-check failed',
                [
                    'order_id' =>
                        $orderId,

                    'message' =>
                        $e->getMessage(),

                    'trace' =>
                        $e->getTraceAsString(),
                ]
            );

            return response()->json([
                'status' =>
                    false,

                'message' =>
                    'Unable to verify payment with Razorpay.',

                'error' =>
                    $e->getMessage(),
            ], 500);
        }
    }
}