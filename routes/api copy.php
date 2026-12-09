<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\UserAuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\FaqController;
use App\Http\Controllers\Api\FavouriteController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\DeliveryAgent\ProfileController;
use App\Http\Controllers\Api\DeliveryAgent\LocationController;



Route::get('/products/{product}/options', [ProductController::class, 'productOptions']);
Route::prefix('admin')->group(function () {

  Route::post('/login', [AuthController::class, 'login']);
  // routes/web.php
  Route::get('/login', function () {
    return response()->json([
      'success' => false,
      'message' => 'Unauthenticated.'
    ], 401);
  })->name('login');
  Route::get('/products/dropdowns', [ProductController::class, 'dropdowns']);
  Route::middleware('auth:admin')->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);

         Route::post('/change-password', [AuthController::class, 'changePassword']);

    Route::get('/dashboard', [DashboardController::class, 'dashboard']);

    Route::apiResource('categories', CategoryController::class);

    Route::post('/products/change-status', [ProductController::class, 'changeStatus']);

    Route::apiResource('products', ProductController::class);
 Route::get('/edit/products/{id}', [ProductController::class, 'geteditdata']);
    Route::post('/banners', [BannerController::class, 'store']);
    Route::post('/banners/{id}', [BannerController::class, 'update']);
    Route::get('/banners', [BannerController::class, 'index']);
    Route::get('/banners/{id}', [BannerController::class, 'show']);
    Route::delete('/banners/{id}', [BannerController::class, 'destroy']);
  });
});



//   ==================== mobile app apis =======================================
Route::get('/faqs', [FaqController::class, 'index']);
Route::get('site/{type}', [FaqController::class, 'cmsPage']);
Route::get('app-settings', [FaqController::class, 'appSettings']);

Route::get('/banners', [BannerController::class, 'appBanners']);
Route::get('/categories', [CategoryController::class, 'list']);
Route::get('/products', [ProductController::class, 'products']);
Route::get('/popular-products', [ProductController::class, 'popularProducts']);
Route::get('/product-details/{id}', [ProductController::class, 'productDetails']);

// ********* login **************
Route::get('/products/{product}/options', [ProductController::class, 'productOptions']);
Route::post('/send-otp', [UserAuthController::class, 'sendOtp']);
Route::post('/verify-otp', [UserAuthController::class, 'verifyOtp']);
Route::middleware('auth:sanctum')->post(
  '/logout',
  [UserAuthController::class, 'logout']
);

Route::middleware('auth:sanctum')->group(function () {
  Route::get('/profile', [UserAuthController::class, 'profile']);
  Route::post('/profile/update', [UserAuthController::class, 'updateProfile']);


  Route::post('/cart/add', [CartController::class, 'add']);

  Route::post('/cart/update', [CartController::class, 'updateQuantity']);

  Route::delete('/cart/delete/{id}', [CartController::class, 'remove']);

  Route::get('/cart', [CartController::class, 'listing']);
  Route::post('/address/save', [UserAuthController::class, 'save']);
  Route::get('/addresses', [UserAuthController::class, 'listAddress']);
  Route::post('/addresses/set-default', [UserAuthController::class, 'setDefault']);
  Route::get('/addresses/{id}', [UserAuthController::class, 'show']);

  Route::get('/coupons', [CartController::class, 'coupons']);
  Route::post('/apply-coupon', [CartController::class, 'applyCoupon']);
  Route::get('/checkout', [OrderController::class, 'checkout']);
  Route::post('/address/store', [UserAuthController::class, 'saveAddress']);
  Route::post('/order/create', [OrderController::class, 'createOrder']);
  Route::post('/payment/verify', [OrderController::class, 'verifyPayment']);
  Route::post('/remove-coupon', [CartController::class, 'removeCoupon']);

  Route::get('/orders', [OrderController::class, 'index']);
  Route::get('orders/{id}', [OrderController::class, 'show']);
  Route::post('reviews', [OrderController::class, 'store']);

  Route::post('/favourite/toggle', [FavouriteController::class, 'toggle']);
  Route::get('/favourites', [FavouriteController::class, 'index']);
  Route::post('/logout', [UserAuthController::class, 'logout']);

  Route::get('/home-sections', [ProductController::class, 'homeSections']);
  Route::post('/cart/update-note', [CartController::class, 'updateCartNote']);
  Route::post('/update/cart', [CartController::class, 'updateCartItem']);

  Route::post('order/cancel', [OrderController::class, 'cancelOrder']);

  Route::post('/callback-request', [CustomerAuthController::class, 'store']);
  Route::post('/complaints', [CustomerAuthController::class, 'complaints']);
  Route::post('/fcm-token', [UserAuthController::class, 'updateFcmToken']);


  Route::get('notifications', [NotificationController::class, 'index']);

  Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);

  Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead']);

  Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
});

// ==================== DELIVARY BOY API ============================== 
Route::prefix('delivery-agent')->group(function () {

  /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    */

  Route::post('/send-otp', [ProfileController::class, 'sendOtp']);
  Route::post('/verify-otp', [ProfileController::class, 'verifyOtp']);

  Route::middleware('auth:sanctum')->group(function () {
    Route::post('/fcm-token', [ProfileController::class, 'updateFcmToken']);
    /*
        |--------------------------------------------------------------------------
        | Profile
        |--------------------------------------------------------------------------
        */

    Route::get('/profile', [ProfileController::class, 'profile']);

    Route::post('/availability', [ProfileController::class, 'updateAvailability']);

    /*
        |--------------------------------------------------------------------------
        | Orders
        |--------------------------------------------------------------------------
        */

    // active/completed
    Route::get('/orders', [ProfileController::class, 'index']);

    Route::get('/orders/{id}', [ProfileController::class, 'show']);
    Route::post('/orders/{id}/update-status', [ProfileController::class, 'updateStatus']);

    Route::post('/orders/{id}/out-for-delivery', [ProfileController::class, 'outForDelivery']);

    Route::post('/orders/{id}/deliver', [ProfileController::class, 'deliver']);

    /*
        |--------------------------------------------------------------------------
        | Notifications
        |--------------------------------------------------------------------------
        */

    Route::get('/notifications', [ProfileController::class, 'notifications']);

    Route::post('/notifications/{id}/read', [ProfileController::class, 'markAsRead']);

    Route::post('/notifications/read-all', [ProfileController::class, 'markAllAsRead']);

    /*
        |--------------------------------------------------------------------------
        | Live Location
        |--------------------------------------------------------------------------
        */

    Route::post('/location/update', [LocationController::class, 'update']);
    Route::post('/orders/{id}/start-processing', [ProfileController::class, 'startProcessing']);
    /*
        |--------------------------------------------------------------------------
        | Logout
        |--------------------------------------------------------------------------
        */
    Route::post('/logout', [ProfileController::class, 'logout']);
  });
});
