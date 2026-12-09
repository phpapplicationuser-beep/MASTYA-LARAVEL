<?php

namespace App\Services;

use App\Models\User;
use App\Models\Admin;
use App\Models\Notification;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as FirebaseNotification;
use App\Models\DeliveryAgent;

class NotificationService
{
    protected $messaging;

    public function __construct()
    {
        $this->messaging = (new Factory)
            ->withServiceAccount(
                storage_path('app/firebase/firebase.json')
            )
            ->createMessaging();
    }

    /**
     * Save notification + Send FCM
     */
    public function send(
        ?int $userId,
        string $receiverType,
        string $type,
        string $title,
        string $message,
        ?int $referenceId = null,
        ?string $referenceType = null,
        array $data = []
    ) {

        // Save Notification History
        $notification = Notification::create([
            'user_id' => $userId,
            'receiver_type' => $receiverType,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'reference_id' => $referenceId,
            'reference_type' => $referenceType,
            'push_sent' => false
        ]);

        if (!$userId) {
            return $notification;
        }

        $user = User::find($userId);

        if (!$user || empty($user->device_tokens)) {
            return $notification;
        }

        $tokens = is_array($user->device_tokens)
            ? $user->device_tokens
            : json_decode($user->device_tokens, true);

        if (empty($tokens)) {
            return $notification;
        }

        foreach ($tokens as $token) {

            try {

                $firebaseNotification =
                    FirebaseNotification::create(
                        $title,
                        $message
                    );

                $cloudMessage = CloudMessage::withTarget(
                    'token',
                    $token
                )
                    ->withNotification($firebaseNotification)
                    ->withData([
                        'type' => $type,
                        'reference_id' => (string) $referenceId,
                        'reference_type' => $referenceType ?? '',
                        ...$data
                    ]);

                $this->messaging->send($cloudMessage);
            } catch (\Exception $e) {
                \Log::error($e->getMessage());
            }
        }

        $notification->update([
            'push_sent' => true
        ]);

        return $notification;
    }

    /**
     * Send to all admins
     */
    public function sendToAdmins(
        string $type,
        string $title,
        string $message,
        ?int $referenceId = null,
        ?string $referenceType = null
    ) {

        $admins = Admin::get();

        foreach ($admins as $admin) {

            $this->send(
                $admin->id,
                'admin',
                $type,
                $title,
                $message,
                $referenceId,
                $referenceType
            );
        }
    }
}