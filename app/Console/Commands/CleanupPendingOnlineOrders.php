<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\RazorpayPaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CleanupPendingOnlineOrders extends Command
{
    protected $signature =
        'orders:cleanup-pending-online';

    protected $description =
        'Re-check pending Razorpay orders and finalize captured payments';

    public function handle(
        RazorpayPaymentService $razorpayService
    ): int {

        /*
        |--------------------------------------------------------------------------
        | Orders older than this are eligible for reconciliation.
        |--------------------------------------------------------------------------
        |
        | IMPORTANT:
        |
        | This is NOT automatically a cancellation time.
        |
        | A Razorpay payment which is still created/authorized/pending
        | must not be treated as failed merely because 15 minutes passed.
        |--------------------------------------------------------------------------
        */

        $checkAfterMinutes = 15;

        $cutoff =
            now()->subMinutes(
                $checkAfterMinutes
            );

        /*
        |--------------------------------------------------------------------------
        | Find pending online orders.
        |--------------------------------------------------------------------------
        */

        $orders =
            Order::with('payment')
                ->where(
                    'payment_method',
                    'online'
                )
                ->where(
                    'payment_status',
                    'pending'
                )
                ->where(
                    'status',
                    'pending'
                )
                ->where(
                    'created_at',
                    '<',
                    $cutoff
                )
                ->orderBy(
                    'id'
                )
                ->get();

        if ($orders->isEmpty()) {

            $this->info(
                'No pending online orders found for Razorpay reconciliation.'
            );

            return self::SUCCESS;
        }

        $paidCount = 0;

        $pendingCount = 0;

        $failedCount = 0;

        $errorCount = 0;

        foreach ($orders as $order) {

            try {

                $this->info(
                    "Checking order {$order->order_number}..."
                );

                /*
                |--------------------------------------------------------------------------
                | Order may have been processed between query and now.
                |--------------------------------------------------------------------------
                */

                $currentOrder =
                    Order::with('payment')
                        ->find(
                            $order->id
                        );

                if (!$currentOrder) {
                    continue;
                }

                if (
                    $currentOrder->payment_method !==
                    'online'
                ) {
                    continue;
                }

                if (
                    $currentOrder->payment_status !==
                    'pending'
                ) {
                    continue;
                }

                if (
                    $currentOrder->status !==
                    'pending'
                ) {
                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | No payment record.
                |--------------------------------------------------------------------------
                */

                if (!$currentOrder->payment) {

                    Log::warning(
                        'Pending online order has no payment record',
                        [
                            'order_id' =>
                                $currentOrder->id,

                            'order_number' =>
                                $currentOrder->order_number,
                        ]
                    );

                    $pendingCount++;

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Verify directly with Razorpay.
                |--------------------------------------------------------------------------
                |
                | This uses exactly the same flow as Admin Recheck.
                |--------------------------------------------------------------------------
                */

                $result =
                    $razorpayService->verifyOrder(
                        $currentOrder
                    );

                $state =
                    $result['state'] ?? 'pending';

                /*
                |--------------------------------------------------------------------------
                | Captured / Paid
                |--------------------------------------------------------------------------
                */

                if (
                    $state === 'paid' ||
                    $state === 'already_paid'
                ) {

                    $paidCount++;

                    $this->info(
                        "Payment confirmed: {$currentOrder->order_number}"
                    );

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Failed attempt
                |--------------------------------------------------------------------------
                |
                | IMPORTANT:
                |
                | We do not cancel the order here.
                |
                | The Razorpay order can have another payment attempt.
                |--------------------------------------------------------------------------
                */

                if (
                    $state === 'failed'
                ) {

                    $failedCount++;

                    $this->warn(
                        "Payment attempt failed but order remains pending: {$currentOrder->order_number}"
                    );

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Authorized
                |--------------------------------------------------------------------------
                */

                if (
                    $state === 'authorized'
                ) {

                    $pendingCount++;

                    $this->warn(
                        "Payment authorized but not captured: {$currentOrder->order_number}"
                    );

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Pending / Created / Unknown
                |--------------------------------------------------------------------------
                */

                $pendingCount++;

                $this->line(
                    "Still pending: {$currentOrder->order_number}"
                );

            } catch (\Throwable $e) {

                $errorCount++;

                Log::error(
                    'Failed to reconcile pending Razorpay order',
                    [
                        'order_id' =>
                            $order->id,

                        'order_number' =>
                            $order->order_number,

                        'error' =>
                            $e->getMessage(),

                        'trace' =>
                            $e->getTraceAsString(),
                    ]
                );

                $this->error(
                    "Failed {$order->order_number}: " .
                    $e->getMessage()
                );

                /*
                |--------------------------------------------------------------------------
                | IMPORTANT
                |--------------------------------------------------------------------------
                |
                | Gateway/API error must NEVER cause automatic cancellation.
                |--------------------------------------------------------------------------
                */
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        $this->info(
            'Razorpay reconciliation completed. ' .
            $paidCount .
            ' paid, ' .
            $failedCount .
            ' failed attempts, ' .
            $pendingCount .
            ' still pending, ' .
            $errorCount .
            ' errors.'
        );

        return self::SUCCESS;
    }
}