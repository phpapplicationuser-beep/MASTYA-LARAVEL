<?php

namespace App\Http\Controllers;

use App\Services\RazorpayPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class RazorpayWebhookController extends Controller
{
    /**
     * Handle Razorpay webhook.
     */
    public function handle(
        Request $request,
        RazorpayPaymentService $razorpayService
    ) {

        /*
        |--------------------------------------------------------------------------
        | Raw body
        |--------------------------------------------------------------------------
        */

        $payload =
            $request->getContent();

        /*
        |--------------------------------------------------------------------------
        | Razorpay signature
        |--------------------------------------------------------------------------
        */

        $signature =
            $request->header(
                'X-Razorpay-Signature'
            );

        /*
        |--------------------------------------------------------------------------
        | Webhook secret
        |--------------------------------------------------------------------------
        */

        $webhookSecret =
            config(
                'services.razorpay.webhook_secret'
            );

        if (!$webhookSecret) {

            Log::error(
                'Razorpay webhook secret is not configured.'
            );

            return response()->json([
                'status' =>
                    false,

                'message' =>
                    'Webhook configuration missing.',
            ], 500);
        }

        /*
        |--------------------------------------------------------------------------
        | Signature required
        |--------------------------------------------------------------------------
        */

        if (!$signature) {

            Log::warning(
                'Razorpay webhook signature missing.'
            );

            return response()->json([
                'status' =>
                    false,

                'message' =>
                    'Signature missing.',
            ], 400);
        }

        /*
        |--------------------------------------------------------------------------
        | Verify signature
        |--------------------------------------------------------------------------
        */

        $expectedSignature =
            hash_hmac(
                'sha256',
                $payload,
                $webhookSecret
            );

        if (
            !hash_equals(
                $expectedSignature,
                $signature
            )
        ) {

            Log::warning(
                'Invalid Razorpay webhook signature.'
            );

            return response()->json([
                'status' =>
                    false,

                'message' =>
                    'Invalid signature.',
            ], 400);
        }

        /*
        |--------------------------------------------------------------------------
        | Decode payload
        |--------------------------------------------------------------------------
        */

        $data =
            json_decode(
                $payload,
                true
            );

        if (!is_array($data)) {

            Log::warning(
                'Invalid Razorpay webhook JSON.'
            );

            return response()->json([
                'status' =>
                    false,

                'message' =>
                    'Invalid payload.',
            ], 400);
        }

        /*
        |--------------------------------------------------------------------------
        | Event
        |--------------------------------------------------------------------------
        */

        $event =
            $data['event'] ?? null;

        Log::info(
            'Razorpay webhook received',
            [
                'event' =>
                    $event,
            ]
        );

        try {

            switch ($event) {

                /*
                |--------------------------------------------------------------------------
                | PAYMENT CAPTURED
                |--------------------------------------------------------------------------
                */

                case 'payment.captured':

                    $this->handleCaptured(
                        $data,
                        $razorpayService
                    );

                    break;

                /*
                |--------------------------------------------------------------------------
                | PAYMENT AUTHORIZED
                |--------------------------------------------------------------------------
                */

                case 'payment.authorized':

                    $this->handleAuthorized(
                        $data,
                        $razorpayService
                    );

                    break;

                /*
                |--------------------------------------------------------------------------
                | PAYMENT FAILED
                |--------------------------------------------------------------------------
                */

                case 'payment.failed':

                    $this->handleFailed(
                        $data,
                        $razorpayService
                    );

                    break;

                /*
                |--------------------------------------------------------------------------
                | REFUND CREATED
                |--------------------------------------------------------------------------
                */

                case 'refund.created':

                    $razorpayService->processRefund(
                        data_get(
                            $data,
                            'payload.refund.entity',
                            []
                        ),
                        'created'
                    );

                    break;

                /*
                |--------------------------------------------------------------------------
                | REFUND PROCESSED
                |--------------------------------------------------------------------------
                */

                case 'refund.processed':

                    $razorpayService->processRefund(
                        data_get(
                            $data,
                            'payload.refund.entity',
                            []
                        ),
                        'processed'
                    );

                    break;

                /*
                |--------------------------------------------------------------------------
                | REFUND FAILED
                |--------------------------------------------------------------------------
                */

                case 'refund.failed':

                    $razorpayService->processRefund(
                        data_get(
                            $data,
                            'payload.refund.entity',
                            []
                        ),
                        'failed'
                    );

                    break;

                /*
                |--------------------------------------------------------------------------
                | Other event
                |--------------------------------------------------------------------------
                */

                default:

                    Log::info(
                        'Razorpay webhook event ignored',
                        [
                            'event' =>
                                $event,
                        ]
                    );

                    break;
            }

        } catch (\Throwable $e) {

            Log::error(
                'Razorpay webhook processing failed',
                [
                    'event' =>
                        $event,

                    'error' =>
                        $e->getMessage(),

                    'file' =>
                        $e->getFile(),

                    'line' =>
                        $e->getLine(),
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | IMPORTANT
            |--------------------------------------------------------------------------
            |
            | Return non-2xx.
            |
            | Razorpay can retry the webhook.
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status' =>
                    false,

                'message' =>
                    'Webhook processing failed.',
            ], 500);
        }

        /*
        |--------------------------------------------------------------------------
        | Success
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' =>
                true,
        ], 200);
    }

    /**
     * Payment captured.
     */
    private function handleCaptured(
        array $data,
        RazorpayPaymentService $razorpayService
    ): void {

        $paymentEntity =
            data_get(
                $data,
                'payload.payment.entity',
                []
            );

        /*
        |--------------------------------------------------------------------------
        | The service performs:
        |
        | - local payment lookup
        | - amount verification
        | - DB transaction
        | - duplicate protection
        | - payment update
        | - order confirmation
        | - stock reduction
        | - cart clearing
        | - transaction history
        |--------------------------------------------------------------------------
        */

        $result =
            $razorpayService->processCapturedPayment(
                $this->findOrderFromRazorpayPayment(
                    $paymentEntity
                ),
                $paymentEntity,
                'webhook'
            );

        Log::info(
            'Razorpay captured webhook processed',
            [
                'state' =>
                    $result['state'] ?? null,

                'order_id' =>
                    $result['order_id'] ?? null,

                'razorpay_payment_id' =>
                    $paymentEntity['id'] ?? null,
            ]
        );
    }

    /**
     * Payment authorized.
     *
     * DO NOT mark paid.
     */
    private function handleAuthorized(
        array $data,
        RazorpayPaymentService $razorpayService
    ): void {

        $paymentEntity =
            data_get(
                $data,
                'payload.payment.entity',
                []
            );

        $order =
            $this->findOrderFromRazorpayPayment(
                $paymentEntity
            );

        /*
        |--------------------------------------------------------------------------
        | Record authorized attempt.
        |--------------------------------------------------------------------------
        */

        $razorpayService->processNonCapturedPayment(
            $order,
            $paymentEntity,
            'authorized',
            'webhook'
        );

        Log::info(
            'Razorpay payment authorized - waiting for capture',
            [
                'order_id' =>
                    $order->id,

                'order_number' =>
                    $order->order_number,

                'razorpay_order_id' =>
                    $paymentEntity['order_id']
                    ?? null,

                'razorpay_payment_id' =>
                    $paymentEntity['id']
                    ?? null,
            ]
        );
    }

    /**
     * Payment failed.
     *
     * A failed attempt does NOT automatically mean the
     * entire local order has failed.
     */
    private function handleFailed(
        array $data,
        RazorpayPaymentService $razorpayService
    ): void {

        $paymentEntity =
            data_get(
                $data,
                'payload.payment.entity',
                []
            );

        $order =
            $this->findOrderFromRazorpayPayment(
                $paymentEntity
            );

        $razorpayService->processNonCapturedPayment(
            $order,
            $paymentEntity,
            'failed',
            'webhook'
        );

        Log::warning(
            'Razorpay payment attempt failed',
            [
                'order_id' =>
                    $order->id,

                'order_number' =>
                    $order->order_number,

                'razorpay_order_id' =>
                    $paymentEntity['order_id']
                    ?? null,

                'razorpay_payment_id' =>
                    $paymentEntity['id']
                    ?? null,

                'error_code' =>
                    $paymentEntity['error_code']
                    ?? null,

                'error_description' =>
                    $paymentEntity['error_description']
                    ?? null,
            ]
        );
    }

    /**
     * Find local order from Razorpay payment entity.
     */
    private function findOrderFromRazorpayPayment(
        array $paymentEntity
    ) {

        $razorpayOrderId =
            $paymentEntity['order_id']
            ?? null;

        if (!$razorpayOrderId) {

            throw new \RuntimeException(
                'Razorpay payment does not contain an order ID.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | payments.transaction_id contains Razorpay Order ID.
        |--------------------------------------------------------------------------
        */

        $payment =
            \App\Models\Payment::where(
                'transaction_id',
                $razorpayOrderId
            )
            ->where(
                'gateway',
                'razorpay'
            )
            ->first();

        if (!$payment) {

            throw new \RuntimeException(
                'Local payment not found for Razorpay Order ID: ' .
                $razorpayOrderId
            );
        }

        $order =
            \App\Models\Order::find(
                $payment->order_id
            );

        if (!$order) {

            throw new \RuntimeException(
                'Local order not found for payment ID: ' .
                $payment->id
            );
        }

        return $order;
    }
}