<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\Admin;

class AuthController extends Controller
{
    public function login(Request $request)
    {
   $request->validate([
    'email' => 'required|email',
    'password' => 'required',
    'fcm_token' => 'nullable|string',
]);

        $admin = Admin::where('email', $request->email)->first();

        if (!$admin || !Hash::check($request->password, $admin->password)) {

            return response()->json([
                'status' => false,
                'message' => 'Invalid credentials'
            ], 401);
        }
if ($request->filled('fcm_token')) {
    $this->addFcmToken($admin, $request->fcm_token);
}
        // Load roles and permissions after confirming admin exists
        $admin->load('roles.permissions');

        $token = $admin->createToken('admin-token')->plainTextToken;

        return response()->json([
            'status' => true,
            'token' => $token,
            'admin' => $admin,
            'roles' => $admin->getRoleNames(),
            'permissions' => $admin->getAllPermissions()->pluck('name')->values()
        ]);
    }


    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|min:8|confirmed'
        ]);

        $admin = $request->user();

        if (!Hash::check($request->current_password, $admin->password)) {

            return response()->json([
                'status' => false,
                'message' => 'Current password is incorrect'
            ], 422);
        }

        $admin->update([
            'password' => Hash::make($request->new_password)
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Password changed successfully'
        ]);
    }
  public function logout(Request $request)
{
    $request->validate([
        'fcm_token' => 'required|string',
    ]);

    $admin = $request->user();

    $tokens = $admin->fcm_token ?? [];

    if (is_string($tokens)) {
        $decoded = json_decode($tokens, true);
        $tokens = is_array($decoded) ? $decoded : [];
    }

    $tokens = array_values(array_filter(
        $tokens,
        fn ($token) => $token !== $request->fcm_token
    ));

    $admin->update([
        'fcm_token' => $tokens,
    ]);

    $admin->currentAccessToken()?->delete();

    return response()->json([
        'status' => true,
        'message' => 'Logout successful',
    ]);
}
public function saveFcmToken(Request $request)
{
    $request->validate([
        'fcm_token' => 'required|string',
    ]);

    $admin = $request->user();

    $this->addFcmToken($admin, $request->fcm_token);

    return response()->json([
        'status' => true,
        'message' => 'FCM token saved successfully.',
    ]);
}

    private function addFcmToken(Admin $admin, string $token): void
{
    $tokens = $admin->fcm_token ?? [];

    if (is_string($tokens)) {
        $decoded = json_decode($tokens, true);
        $tokens = is_array($decoded) ? $decoded : [];
    }

    $tokens = array_values(array_unique(array_filter(
        array_merge($tokens, [$token]),
        fn ($value) => is_string($value) && $value !== ''
    )));

    $admin->update([
        'fcm_token' => $tokens,
    ]);
}
}
