<?php

namespace App\Services;

use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging;
use Kreait\Firebase\Auth;

class FirebaseService
{
    protected Auth $auth;
    protected Messaging $messaging;

    public function __construct()
    {
          $credentialPath = base_path(env('FIREBASE_CREDENTIALS'));

        if (!file_exists($credentialPath)) {
            throw new \Exception("Firebase credentials file not found: {$credentialPath}");
        }

        $factory = (new Factory)
            ->withServiceAccount($credentialPath);
        // $factory = (new Factory)
        //     ->withServiceAccount(storage_path('app/firebase/firebase-credendials.json'));

        $this->auth = $factory->createAuth();
        $this->messaging = $factory->createMessaging();
    }

    public function verifyIdToken(string $idToken)
    {
        return $this->auth->verifyIdToken($idToken);
    }

  public function sendPush($token, $title, $body, $data = [], $image = null)
{
    try {

        $message = [
            'token' => $token,

            'notification' => [
                'title' => $title,
                'body'  => $body,
                'image' => $image,
            ],

            'data' => $data,

            'android' => [
                'priority' => 'high',
                'notification' => [
                    'sound' => 'default',
                ],
            ],

            'apns' => [
                'payload' => [
                    'aps' => [
                        'sound' => 'default',
                    ],
                ],
            ],
        ];

        return $this->messaging->send($message);

    } catch (\Throwable $e) {

        \Log::error('Firebase Push Error', [
            'token' => $token,
            'message' => $e->getMessage(),
        ]);

        return false;
    }
}
}
