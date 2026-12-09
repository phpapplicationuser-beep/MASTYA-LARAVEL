<?php

namespace App\Services;

use App\Models\User;
use App\Models\Admin;
use App\Models\DeliveryAgent;
use App\Models\Notification;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as FirebaseNotification;

class NotificationService
{
    protected $messaging;

    public function __construct()
    {
        $this->messaging = (new Factory)
            ->withServiceAccount(
                base_path(env('FIREBASE_CREDENTIALS'))
            )
            ->createMessaging();
    }

    /*
    |--------------------------------------------------------------------------
    | Send Notification To All Active Admins
    |--------------------------------------------------------------------------
    |
    | Supports:
    | - Store-wise notifications
    | - All-store notifications
    | - Low stock notifications
    | - Out of stock notifications
    |
    */

    public function sendToAdmins(
        string $type,
        string $title,
        string $message,
        ?int $referenceId = null,
        ?string $referenceType = null,
        array $data = [],
        ?int $deliveryZoneId = null,
        bool $isLowStock = false
    ) {
        $admins = Admin::where('is_active', 1)->get();

        foreach ($admins as $admin) {

            $this->send(
                $admin->id,
                'admin',
                $type,
                $title,
                $message,
                $referenceId,
                $referenceType,
                $data,
                $deliveryZoneId,
                $isLowStock
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Send Notification
    |--------------------------------------------------------------------------
    */

    public function send(
        ?int $receiverId,
        string $receiverType,
        string $type,
        string $title,
        string $message,
        ?int $referenceId = null,
        ?string $referenceType = null,
        array $data = [],
        ?int $deliveryZoneId = null,
        bool $isLowStock = false
    ) {

        /*
        |--------------------------------------------------------------------------
        | Notification Scope
        |--------------------------------------------------------------------------
        |
        | delivery_zone_id exists
        |     => store notification
        |
        | delivery_zone_id is null
        |     => all-store/global notification
        |
        */

        $notificationScope = $deliveryZoneId
            ? 'store'
            : 'all_stores';


        /*
        |--------------------------------------------------------------------------
        | Create Database Notification
        |--------------------------------------------------------------------------
        */

        $notification = Notification::create([
            'user_id' => $receiverId,

            'delivery_zone_id' => $deliveryZoneId,

            'receiver_type' => $receiverType,

            'notification_scope' => $notificationScope,

            'type' => $type,

            'title' => $title,

            'message' => $message,

            'reference_id' => $referenceId,

            'reference_type' => $referenceType,

            'push_sent' => false,

            'is_low_stock' => $isLowStock,
        ]);


        /*
        |--------------------------------------------------------------------------
        | No Receiver
        |--------------------------------------------------------------------------
        */

        if (!$receiverId) {
            return $notification;
        }


        /*
        |--------------------------------------------------------------------------
        | Find Receiver & FCM Tokens
        |--------------------------------------------------------------------------
        */

        $receiver = null;

        $tokens = [];


        switch ($receiverType) {

            /*
            |--------------------------------------------------------------------------
            | Customer
            |--------------------------------------------------------------------------
            */

            case 'customer':

                $receiver = User::find($receiverId);

                $tokens = $receiver?->device_tokens ?? [];

                /*
                | In case device_tokens is stored as a JSON string
                */

                if (is_string($tokens)) {

                    $decodedTokens = json_decode(
                        $tokens,
                        true
                    );

                    $tokens = is_array($decodedTokens)
                        ? $decodedTokens
                        : [];
                }

                break;


            /*
            |--------------------------------------------------------------------------
            | Delivery Driver
            |--------------------------------------------------------------------------
            */

            case 'driver':

                $receiver = DeliveryAgent::find(
                    $receiverId
                );

                $tokens = $receiver?->fcm_token
                    ? [$receiver->fcm_token]
                    : [];

                break;


            /*
            |--------------------------------------------------------------------------
            | Admin
            |--------------------------------------------------------------------------
            */

            // case 'admin':

            //     $receiver = Admin::find(
            //         $receiverId
            //     );

            //     $tokens = $receiver?->fcm_token
            //         ? [$receiver->fcm_token]
            //         : [];

            //     break;

            case 'admin':
                $receiver = Admin::find($receiverId);

                $tokens = $receiver?->fcm_token ?? [];

                if (is_string($tokens)) {
                    $decoded = json_decode($tokens, true);
                    $tokens = is_array($decoded) ? $decoded : [];
                }

                if (!is_array($tokens)) {
                    $tokens = [];
                }

                $tokens = array_values(array_unique(array_filter(
                    $tokens,
                    fn($token) => is_string($token) && $token !== ''
                )));

                break;
            /*
            |--------------------------------------------------------------------------
            | Unknown Receiver
            |--------------------------------------------------------------------------
            */

            default:

                $tokens = [];

                break;
        }


        /*
        |--------------------------------------------------------------------------
        | No FCM Token
        |--------------------------------------------------------------------------
        */

        if (empty($tokens)) {
            return $notification;
        }


        /*
        |--------------------------------------------------------------------------
        | FCM Data
        |--------------------------------------------------------------------------
        */

        $firebaseData = [
            'type' => $type,

            'reference_id' => $referenceId
                ? (string) $referenceId
                : '',

            'reference_type' =>
            $referenceType ?? '',

            'delivery_zone_id' => $deliveryZoneId
                ? (string) $deliveryZoneId
                : '',

            'notification_scope' =>
            $notificationScope,

            'is_low_stock' =>
            $isLowStock ? '1' : '0',

            ...$data
        ];


        /*
        |--------------------------------------------------------------------------
        | Send FCM Notification
        |--------------------------------------------------------------------------
        */

        $pushSent = false;


        foreach ($tokens as $token) {

            if (empty($token)) {
                continue;
            }

            try {

                $firebaseNotification =
                    FirebaseNotification::create(
                        $title,
                        $message
                    );


                $cloudMessage =
                    CloudMessage::withTarget(
                        'token',
                        $token
                    )
                    ->withNotification(
                        $firebaseNotification
                    )
                    ->withData(
                        $firebaseData
                    );


                $this->messaging->send(
                    $cloudMessage
                );


                $pushSent = true;
            } catch (\Exception $e) {

                \Log::error(
                    'FCM Notification Error',
                    [
                        'receiver_type' =>
                        $receiverType,

                        'receiver_id' =>
                        $receiverId,

                        'notification_type' =>
                        $type,

                        'delivery_zone_id' =>
                        $deliveryZoneId,

                        'error' =>
                        $e->getMessage(),
                    ]
                );
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Update Push Status
        |--------------------------------------------------------------------------
        */

        if ($pushSent) {

            $notification->update([
                'push_sent' => true
            ]);
        }


        return $notification;
    }
}
