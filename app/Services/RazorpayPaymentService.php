<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\OrderStatusHistory;
use App\Models\WebSetting;
use App\Models\CartItem;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Api\OrderController;

class RazorpayPaymentService
{
    /**
     * Get Razorpay credentials.
     */
    private function credentials(): array
    {
        $settings = WebSetting::first();

        if (
            !$settings ||
            !$settings->razorpay_key ||
            !$settings->razorpay_secret
        ) {
            throw new \RuntimeException(
                'Razorpay credentials are not configured.'
            );
        }

        return [
            'key' => $settings->razorpay_key,
            'secret' => $settings->razorpay_secret,
        ];
    }

    /**
     * Fetch Razorpay order.
     */
    public function fetchRazorpayOrder(string $razorpayOrderId): array
    {
        $credentials = $this->credentials();

        $response = Http::withBasicAuth(
            $credentials['key'],
            $credentials['secret']
        )
            ->acceptJson()
            ->timeout(30)
            ->get(
                'https://api.razorpay.com/v1/orders/' .
                    $razorpayOrderId
            );

        if (!$response->successful()) {
            throw new \RuntimeException(
                'Unable to fetch Razorpay order. HTTP ' .
                    $response->status()
            );
        }

        return $response->json() ?: [];
    }

    /**
     * Fetch all payments belonging to a Razorpay order.
     */
    public function fetchRazorpayPayments(
        string $razorpayOrderId
    ): array {
        $credentials = $this->credentials();

        $response = Http::withBasicAuth(
            $credentials['key'],
            $credentials['secret']
        )
            ->acceptJson()
            ->timeout(30)
            ->get(
                'https://api.razorpay.com/v1/orders/' .
                    $razorpayOrderId .
                    '/payments'
            );

        if (!$response->successful()) {
            throw new \RuntimeException(
                'Unable to fetch Razorpay payments. HTTP ' .
                    $response->status()
            );
        }

        return $response->json('items', []);
    }

    /**
     * Find the latest payment from Razorpay.
     */
    public function latestPayment(
        array $razorpayPayments
    ): ?array {
        return collect($razorpayPayments)
            ->sortByDesc(function ($item) {
                return $item['created_at'] ?? 0;
            })
            ->first();
    }

    /**
     * Find latest successful/captured payment.
     *
     * Captured is the definitive success state.
     */
    public function successfulPayment(
        array $razorpayPayments
    ): ?array {
        return collect($razorpayPayments)
            ->filter(function ($item) {

                return strtolower(
                    $item['status'] ?? ''
                ) === 'captured';
            })
            ->sortByDesc(function ($item) {
                return $item['created_at'] ?? 0;
            })
            ->first();
    }

    /**
     * Convert Razorpay paise to rupees.
     */
    public function amountInRupees($paise): float
    {
        return round(
            ((float) $paise) / 100,
            2
        );
    }

    /**
     * Verify a local order directly with Razorpay.
     *
     * This is used by:
     *
     * - Admin recheck
     * - Scheduler
     *
     * Webhook does not need to call this because webhook already
     * contains the payment entity.
     */
    public function verifyOrder(
        Order $order
    ): array {

        $order->load('payment');

        if (
            $order->payment_method !== 'online'
        ) {
            return [
                'status' => false,
                'state' => 'invalid',
                'message' =>
                    'Razorpay verification is only available for online payments.',
            ];
        }

        $payment = $order->payment;

        if (!$payment) {
            return [
                'status' => false,
                'state' => 'missing_payment',
                'message' =>
                    'Payment record not found for this order.',
            ];
        }

        $razorpayOrderId =
            $payment->transaction_id;

        if (!$razorpayOrderId) {
            return [
                'status' => false,
                'state' => 'missing_razorpay_order',
                'message' =>
                    'Razorpay Order ID is missing.',
            ];
        }

        try {

            $razorpayOrder =
                $this->fetchRazorpayOrder(
                    $razorpayOrderId
                );

            $razorpayPayments =
                $this->fetchRazorpayPayments(
                    $razorpayOrderId
                );

        } catch (\Throwable $e) {

            Log::error(
                'Razorpay verification API request failed',
                [
                    'order_id' =>
                        $order->id,

                    'order_number' =>
                        $order->order_number,

                    'razorpay_order_id' =>
                        $razorpayOrderId,

                    'error' =>
                        $e->getMessage(),
                ]
            );

            return [
                'status' => false,
                'state' => 'gateway_error',
                'message' =>
                    'Unable to verify payment with Razorpay.',
                'error' =>
                    $e->getMessage(),
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Captured payment
        |--------------------------------------------------------------------------
        */

        $successfulPayment =
            $this->successfulPayment(
                $razorpayPayments
            );

        if ($successfulPayment) {

            $result =
                $this->processCapturedPayment(
                    $order,
                    $successfulPayment,
                    'server_verification'
                );

            return [
                ...$result,

                'razorpay_order' =>
                    $razorpayOrder,

                'razorpay_payments' =>
                    $razorpayPayments,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | No captured payment
        |--------------------------------------------------------------------------
        */

        $latestPayment =
            $this->latestPayment(
                $razorpayPayments
            );

        $razorpayStatus = strtolower(
            $latestPayment['status'] ?? 'pending'
        );

        /*
        |--------------------------------------------------------------------------
        | Process latest non-captured state
        |--------------------------------------------------------------------------
        */

        $result =
            $this->processNonCapturedPayment(
                $order,
                $latestPayment,
                $razorpayStatus,
                'server_verification'
            );

        return [
            ...$result,

            'razorpay_order' =>
                $razorpayOrder,

            'razorpay_payments' =>
                $razorpayPayments,
        ];
    }

    /**
     * Process a payment.captured webhook.
     */
    public function processCapturedPayment(
        Order $order,
        array $paymentEntity,
        string $source = 'webhook'
    ): array {

        $razorpayPaymentId =
            $paymentEntity['id'] ?? null;

        $razorpayOrderId =
            $paymentEntity['order_id'] ?? null;

        $amount =
            $this->amountInRupees(
                $paymentEntity['amount'] ?? 0
            );

        if (!$razorpayPaymentId) {

            return [
                'status' => false,
                'state' => 'invalid',
                'message' =>
                    'Razorpay payment ID is missing.',
            ];
        }

        if (!$razorpayOrderId) {

            return [
                'status' => false,
                'state' => 'invalid',
                'message' =>
                    'Razorpay order ID is missing.',
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Find local payment
        |--------------------------------------------------------------------------
        */

        $payment =
            Payment::where(
                'transaction_id',
                $razorpayOrderId
            )
            ->where(
                'gateway',
                'razorpay'
            )
            ->first();

        if (!$payment) {

            Log::warning(
                'Local payment not found for captured Razorpay payment',
                [
                    'razorpay_order_id' =>
                        $razorpayOrderId,

                    'razorpay_payment_id' =>
                        $razorpayPaymentId,
                ]
            );

            return [
                'status' => false,
                'state' => 'local_payment_not_found',
                'message' =>
                    'Local payment record not found.',
            ];
        }

        $order =
            Order::find(
                $payment->order_id
            );

        if (!$order) {

            return [
                'status' => false,
                'state' => 'order_not_found',
                'message' =>
                    'Order not found.',
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Amount verification
        |--------------------------------------------------------------------------
        */

        $expectedAmount =
            round(
                (float) $payment->amount,
                2
            );

        if (
            abs(
                $amount -
                $expectedAmount
            ) > 0.01
        ) {

            Log::error(
                'Razorpay payment amount mismatch',
                [
                    'order_id' =>
                        $order->id,

                    'order_number' =>
                        $order->order_number,

                    'payment_id' =>
                        $payment->id,

                    'expected_amount' =>
                        $expectedAmount,

                    'received_amount' =>
                        $amount,

                    'razorpay_order_id' =>
                        $razorpayOrderId,

                    'razorpay_payment_id' =>
                        $razorpayPaymentId,
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Save mismatch transaction.
            |--------------------------------------------------------------------------
            */

            DB::transaction(function () use (
                $payment,
                $razorpayPaymentId,
                $amount,
                $paymentEntity
            ) {

                $exists =
                    PaymentTransaction::where(
                        'payment_id',
                        $payment->id
                    )
                    ->where(
                        'transaction_id',
                        $razorpayPaymentId
                    )
                    ->exists();

                if (!$exists) {

                    PaymentTransaction::create([
                        'payment_id' =>
                            $payment->id,

                        'payment_method' =>
                            'online',

                        'gateway' =>
                            'razorpay',

                        'transaction_id' =>
                            $razorpayPaymentId,

                        'amount' =>
                            $amount,

                        'status' =>
                            'failed',

                        'remarks' =>
                            'Razorpay payment captured amount does not match the order amount.',

                        'received_at' =>
                            now(),

                        'response' =>
                            $paymentEntity,
                    ]);
                }
            });

            return [
                'status' => false,
                'state' => 'amount_mismatch',
                'message' =>
                    'Razorpay payment amount does not match the order amount.',
                'razorpay_payment_id' =>
                    $razorpayPaymentId,
                'received_amount' =>
                    $amount,
                'expected_amount' =>
                    $expectedAmount,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT
        |
        | Everything below happens inside ONE transaction.
        |
        | This protects against:
        |
        | Webhook + Scheduler
        | Webhook + Admin recheck
        | Scheduler + Admin recheck
        |
        |--------------------------------------------------------------------------
        */

        return DB::transaction(function () use (
            $order,
            $payment,
            $paymentEntity,
            $razorpayPaymentId,
            $amount,
            $source
        ) {

            /*
            |--------------------------------------------------------------------------
            | Lock payment
            |--------------------------------------------------------------------------
            */

            $lockedPayment =
                Payment::where(
                    'id',
                    $payment->id
                )
                ->lockForUpdate()
                ->first();

            if (!$lockedPayment) {

                return [
                    'status' => false,
                    'state' => 'payment_not_found',
                    'message' =>
                        'Payment record not found.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Lock order
            |--------------------------------------------------------------------------
            */

            $lockedOrder =
                Order::where(
                    'id',
                    $order->id
                )
                ->lockForUpdate()
                ->first();

            if (!$lockedOrder) {

                return [
                    'status' => false,
                    'state' => 'order_not_found',
                    'message' =>
                        'Order not found.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Check if already paid
            |--------------------------------------------------------------------------
            */

            $alreadyPaid =
                $lockedPayment->status === 'paid' &&
                $lockedOrder->payment_status === 'paid';

            /*
            |--------------------------------------------------------------------------
            | Payment transaction
            |--------------------------------------------------------------------------
            */

            $transactionExists =
                PaymentTransaction::where(
                    'payment_id',
                    $lockedPayment->id
                )
                ->where(
                    'transaction_id',
                    $razorpayPaymentId
                )
                ->exists();

            if (!$transactionExists) {

                PaymentTransaction::create([
                    'payment_id' =>
                        $lockedPayment->id,

                    'payment_method' =>
                        'online',

                    'gateway' =>
                        'razorpay',

                    'transaction_id' =>
                        $razorpayPaymentId,

                    'amount' =>
                        $amount,

                    'status' =>
                        'paid',

                    'remarks' =>
                        'Payment captured and verified through ' .
                        $source .
                        '.',

                    'received_at' =>
                        now(),

                    'response' =>
                        $paymentEntity,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | If already paid
            |--------------------------------------------------------------------------
            |
            | Do NOT reduce stock again.
            |
            */

            if ($alreadyPaid) {

                $lockedPayment->update([
                    'gateway_response' =>
                        $paymentEntity,

                    'paid_at' =>
                        $lockedPayment->paid_at ?? now(),
                ]);

                return [
                    'status' => true,
                    'state' => 'already_paid',
                    'message' =>
                        'Payment was already processed.',
                    'order_id' =>
                        $lockedOrder->id,
                    'order_number' =>
                        $lockedOrder->order_number,
                    'payment_status' =>
                        'paid',
                    'order_status' =>
                        $lockedOrder->status,
                    'paid_amount' =>
                        (float) $lockedPayment->paid_amount,
                    'razorpay_payment_id' =>
                        $razorpayPaymentId,
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Update Payment
            |--------------------------------------------------------------------------
            */

            $lockedPayment->update([
                'status' =>
                    'paid',

                'paid_amount' =>
                    $amount,

                'balance_amount' =>
                    max(
                        0,
                        round(
                            (float) $lockedPayment->amount -
                            $amount,
                            2
                        )
                    ),

                'gateway' =>
                    'razorpay',

                'gateway_response' =>
                    $paymentEntity,

                'paid_at' =>
                    $lockedPayment->paid_at ?? now(),
            ]);

            /*
            |--------------------------------------------------------------------------
            | Update Order
            |--------------------------------------------------------------------------
            */

            $oldPaymentStatus =
                $lockedOrder->payment_status;

            $orderUpdate = [
                'payment_status' =>
                    'paid',
            ];

            /*
            |--------------------------------------------------------------------------
            | Only move pending order to confirmed.
            |--------------------------------------------------------------------------
            |
            | Never overwrite processing/pickup/delivery/etc.
            |--------------------------------------------------------------------------
            */

            if (
                $lockedOrder->status === 'pending'
            ) {

                $orderUpdate['status'] =
                    'confirmed';

                $orderUpdate['confirmed_at'] =
                    $lockedOrder->confirmed_at ?? now();
            }

            $lockedOrder->update(
                $orderUpdate
            );

            /*
            |--------------------------------------------------------------------------
            | Order status history
            |--------------------------------------------------------------------------
            */

            if (
                $oldPaymentStatus !== 'paid'
            ) {

                OrderStatusHistory::create([
                    'order_id' =>
                        $lockedOrder->id,

                    'status' =>
                        $lockedOrder->status,

                    'remarks' =>
                        'Payment captured and verified through ' .
                        $source .
                        '.',

                    'updated_by_admin_id' =>
                        null,

                    'updated_by_delivery_agent_id' =>
                        null,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | REDUCE STOCK
            |--------------------------------------------------------------------------
            |
            | No stock_reduced_at column is required.
            |
            | Because the payment + order are locked, another concurrent
            | webhook/scheduler/recheck will see payment_status = paid
            | and will NOT execute this section.
            |--------------------------------------------------------------------------
            */

            app(OrderController::class)
                ->reduceOrderStock(
                    $lockedOrder
                );

            /*
            |--------------------------------------------------------------------------
            | Clear cart
            |--------------------------------------------------------------------------
            */

            CartItem::whereHas(
                'cart',
                function ($query) use ($lockedOrder) {

                    $query->where(
                        'user_id',
                        $lockedOrder->user_id
                    );
                }
            )->delete();

            /*
            |--------------------------------------------------------------------------
            | Notifications
            |--------------------------------------------------------------------------
            |
            | Notification failure should not rollback payment.
            |
            */

            try {

                app(NotificationService::class)->send(
                    $lockedOrder->user_id,
                    'customer',
                    'order_confirmed',
                    'Order Placed Successfully',
                    'Your order #' .
                        $lockedOrder->order_number .
                        ' has been placed successfully.',
                    $lockedOrder->id,
                    'order'
                );

                app(NotificationService::class)->send(
                    $lockedOrder->user_id,
                    'customer',
                    'payment_received',
                    'Payment Successful',
                    'Payment received for Order #' .
                        $lockedOrder->order_number,
                    $lockedOrder->id,
                    'order'
                );

                app(NotificationService::class)->sendToAdmins(
                    'payment_received',
                    'Payment Received',
                    'Payment received for Order #' .
                        $lockedOrder->order_number,
                    $lockedOrder->id,
                    'order',
                    [
                        'order_id' =>
                            (string) $lockedOrder->id,

                        'order_number' =>
                            $lockedOrder->order_number,

                        'user_id' =>
                            (string) $lockedOrder->user_id,

                        'payment_method' =>
                            'online',

                        'payment_status' =>
                            'paid',

                        'order_status' =>
                            $lockedOrder->status,

                        'payment_id' =>
                            (string) $lockedPayment->id,

                        'razorpay_order_id' =>
                            $lockedPayment->transaction_id,

                        'razorpay_payment_id' =>
                            $razorpayPaymentId,

                        'amount' =>
                            (string) $amount,

                        'currency' =>
                            'INR',
                    ],
                    $lockedOrder->delivery_zone_id,
                    false
                );

            } catch (\Throwable $notificationException) {

                Log::error(
                    'Payment notification failed',
                    [
                        'order_id' =>
                            $lockedOrder->id,

                        'error' =>
                            $notificationException->getMessage(),
                    ]
                );
            }

            Log::info(
                'Razorpay payment successfully processed',
                [
                    'order_id' =>
                        $lockedOrder->id,

                    'order_number' =>
                        $lockedOrder->order_number,

                    'razorpay_order_id' =>
                        $lockedPayment->transaction_id,

                    'razorpay_payment_id' =>
                        $razorpayPaymentId,

                    'amount' =>
                        $amount,

                    'source' =>
                        $source,
                ]
            );

            return [
                'status' => true,
                'state' => 'paid',
                'message' =>
                    'Payment verified successfully.',
                'order_id' =>
                    $lockedOrder->id,
                'order_number' =>
                    $lockedOrder->order_number,
                'payment_status' =>
                    'paid',
                'order_status' =>
                    $lockedOrder->status,
                'paid_amount' =>
                    $amount,
                'razorpay_payment_id' =>
                    $razorpayPaymentId,
            ];
        });
    }

    /**
     * Process non-captured Razorpay payment.
     *
     * IMPORTANT:
     *
     * created / pending / authorized:
     *     Keep local order/payment pending.
     *
     * failed:
     *     Record failed attempt.
     *
     * Never turn a paid order back into failed.
     */
    public function processNonCapturedPayment(
        Order $order,
        ?array $razorpayPayment,
        string $razorpayStatus,
        string $source = 'server_verification'
    ): array {

        $razorpayStatus =
            strtolower(
                $razorpayStatus ?: 'pending'
            );

        /*
        |--------------------------------------------------------------------------
        | No Razorpay payment attempt
        |--------------------------------------------------------------------------
        */

        if (!$razorpayPayment) {

            return [
                'status' => true,
                'state' => 'pending',
                'message' =>
                    'No successful Razorpay payment found. Order remains pending.',
                'order_id' =>
                    $order->id,
                'order_number' =>
                    $order->order_number,
                'payment_status' =>
                    $order->payment_status,
                'order_status' =>
                    $order->status,
            ];
        }

        $razorpayPaymentId =
            $razorpayPayment['id'] ?? null;

        /*
        |--------------------------------------------------------------------------
        | CREATED / PENDING
        |--------------------------------------------------------------------------
        */

        if (
            in_array(
                $razorpayStatus,
                [
                    'created',
                    'pending',
                ],
                true
            )
        ) {

            $this->savePaymentAttemptStatus(
                $order,
                $razorpayPayment,
                'pending',
                'Razorpay payment is still pending.',
                $source
            );

            return [
                'status' => true,
                'state' => 'pending',
                'message' =>
                    'Razorpay payment is still pending. Order was not cancelled.',
                'order_id' =>
                    $order->id,
                'order_number' =>
                    $order->order_number,
                'payment_status' =>
                    'pending',
                'order_status' =>
                    $order->status,
                'razorpay_payment_id' =>
                    $razorpayPaymentId,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | AUTHORIZED
        |--------------------------------------------------------------------------
        |
        | DO NOT mark as paid.
        | DO NOT cancel.
        |--------------------------------------------------------------------------
        */

        if (
            $razorpayStatus === 'authorized'
        ) {

            $this->savePaymentAttemptStatus(
                $order,
                $razorpayPayment,
                'authorized',
                'Razorpay payment is authorized but not captured. Waiting for capture.',
                $source
            );

            return [
                'status' => true,
                'state' => 'authorized',
                'message' =>
                    'Razorpay payment is authorized but not captured. Order remains pending.',
                'order_id' =>
                    $order->id,
                'order_number' =>
                    $order->order_number,
                'payment_status' =>
                    'pending',
                'order_status' =>
                    $order->status,
                'razorpay_payment_id' =>
                    $razorpayPaymentId,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | FAILED
        |--------------------------------------------------------------------------
        */

        if (
            $razorpayStatus === 'failed'
        ) {

            $this->savePaymentAttemptStatus(
                $order,
                $razorpayPayment,
                'failed',
                'Razorpay payment attempt failed.',
                $source
            );

            return [
                'status' => true,
                'state' => 'failed',
                'message' =>
                    'Razorpay payment attempt failed.',
                'order_id' =>
                    $order->id,
                'order_number' =>
                    $order->order_number,
                'payment_status' =>
                    $order->payment_status,
                'order_status' =>
                    $order->status,
                'razorpay_payment_id' =>
                    $razorpayPaymentId,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | REFUNDED
        |--------------------------------------------------------------------------
        */

        if (
            $razorpayStatus === 'refunded'
        ) {

            $this->savePaymentAttemptStatus(
                $order,
                $razorpayPayment,
                'refunded',
                'Razorpay payment is refunded.',
                $source
            );

            return [
                'status' => true,
                'state' => 'refunded',
                'message' =>
                    'Razorpay payment is refunded.',
                'order_id' =>
                    $order->id,
                'order_number' =>
                    $order->order_number,
                'payment_status' =>
                    $order->payment_status,
                'order_status' =>
                    $order->status,
                'razorpay_payment_id' =>
                    $razorpayPaymentId,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Unknown status
        |--------------------------------------------------------------------------
        */

        Log::warning(
            'Unknown Razorpay payment status',
            [
                'order_id' =>
                    $order->id,

                'razorpay_payment_id' =>
                    $razorpayPaymentId,

                'razorpay_status' =>
                    $razorpayStatus,
            ]
        );

        return [
            'status' => true,
            'state' => 'pending',
            'message' =>
                'Razorpay returned an unresolved payment status. Order remains pending.',
            'order_id' =>
                $order->id,
            'order_number' =>
                $order->order_number,
            'payment_status' =>
                $order->payment_status,
            'order_status' =>
                $order->status,
            'razorpay_payment_id' =>
                $razorpayPaymentId,
        ];
    }

    /**
     * Save payment attempt status.
     *
     * We do not create duplicate rows for the same Razorpay payment.
     */
    private function savePaymentAttemptStatus(
        Order $order,
        array $razorpayPayment,
        string $status,
        string $remarks,
        string $source
    ): void {

        $payment =
            $order->payment;

        if (!$payment) {
            return;
        }

        $razorpayPaymentId =
            $razorpayPayment['id'] ?? null;

        if (!$razorpayPaymentId) {
            return;
        }

        DB::transaction(function () use (
            $payment,
            $razorpayPaymentId,
            $razorpayPayment,
            $status,
            $remarks,
            $source
        ) {

            $lockedPayment =
                Payment::where(
                    'id',
                    $payment->id
                )
                ->lockForUpdate()
                ->first();

            if (!$lockedPayment) {
                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Never downgrade an already paid payment.
            |--------------------------------------------------------------------------
            */

            if (
                $lockedPayment->status === 'paid'
            ) {

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Save gateway response.
            |--------------------------------------------------------------------------
            */

            $lockedPayment->update([
                'gateway' =>
                    'razorpay',

                'gateway_response' =>
                    $razorpayPayment,
            ]);

            /*
            |--------------------------------------------------------------------------
            | For authorized, don't mark local payment as paid.
            |
            | Your payments.status enum does not contain authorized,
            | so keep it pending.
            |--------------------------------------------------------------------------
            */

            if (
                in_array(
                    $status,
                    [
                        'pending',
                        'authorized',
                    ],
                    true
                )
            ) {

                $lockedPayment->update([
                    'status' =>
                        'pending',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | For failed attempt:
            |
            | Keep main payment pending because the customer may retry
            | using the same Razorpay order.
            |--------------------------------------------------------------------------
            */

            if (
                $status === 'failed'
            ) {

                $lockedPayment->update([
                    'status' =>
                        'pending',
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Save transaction if not already saved.
            |--------------------------------------------------------------------------
            */

            $exists =
                PaymentTransaction::where(
                    'payment_id',
                    $lockedPayment->id
                )
                ->where(
                    'transaction_id',
                    $razorpayPaymentId
                )
                ->exists();

            if (!$exists) {

                PaymentTransaction::create([
                    'payment_id' =>
                        $lockedPayment->id,

                    'payment_method' =>
                        'online',

                    'gateway' =>
                        'razorpay',

                    'transaction_id' =>
                        $razorpayPaymentId,

                    'amount' =>
                        $this->amountInRupees(
                            $razorpayPayment['amount'] ?? 0
                        ),

                    'status' =>
                        $status,

                    'remarks' =>
                        $remarks .
                        ' Source: ' .
                        $source,

                    'received_at' =>
                        now(),

                    'response' =>
                        $razorpayPayment,
                ]);
            }
        });
    }

    /**
     * Process a refund webhook.
     */
    public function processRefund(
        array $refundEntity,
        string $state
    ): void {

        $refundId =
            $refundEntity['id'] ?? null;

        $paymentId =
            $refundEntity['payment_id'] ?? null;

        Log::info(
            'Razorpay refund event received',
            [
                'state' =>
                    $state,

                'refund_id' =>
                    $refundId,

                'payment_id' =>
                    $paymentId,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Refund implementation depends on your refund model.
        |--------------------------------------------------------------------------
        |
        | This intentionally does not automatically change the order
        | because your existing refund structure was not provided.
        |--------------------------------------------------------------------------
        */
    }
}