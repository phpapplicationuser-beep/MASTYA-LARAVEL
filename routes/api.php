<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\AdminNotificationController;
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
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\DeliveryAgentController;
use App\Http\Controllers\Admin\DeliveryZoneController;
use App\Http\Controllers\Admin\DeliverySlotController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\ComplaintController;
use App\Http\Controllers\Admin\SupportRequestController;
use App\Http\Controllers\Admin\CallbackRequestController;
use App\Http\Controllers\Admin\CuttingStyleController;
// use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\ManageOrdersController;
use App\Http\Controllers\Admin\WebSettingController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\NotificationCampaignController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\RazorpayWebhookController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\GalleryController;
use App\Http\Controllers\Admin\ReviewController;

use App\Http\Controllers\Admin\InventoryHistoryController;


Route::get(
  '/admin/products/{productId}/variants-dropdown',
  [ProductController::class, 'variantsDropdown']
);

Route::prefix('/admin/reviews')->group(function () {

  Route::get('/', [
    ReviewController::class,
    'index'
  ]);

  Route::post('/promotional', [
    ReviewController::class,
    'storePromotional'
  ]);

  Route::post('/{id}/approve', [
    ReviewController::class,
    'approve'
  ]);

  Route::post('/{id}/reject', [
    ReviewController::class,
    'reject'
  ]);

  Route::delete('/{id}', [
    ReviewController::class,
    'destroy'
  ]);
});
Route::get('/gallery', [GalleryController::class, 'index']);
Route::get('/gallery/sections', [GalleryController::class, 'sections']);
Route::get('/home', [HomeController::class, 'index']);
Route::post(
  '/razorpay/webhook',
  [RazorpayWebhookController::class, 'handle']
);
Route::post(
  '/orders/{orderId}/payment/recheck',
  [PaymentController::class, 'recheckRazorpayPayment']
);
Route::post('/web/products', [
  HomeController::class,
  'webProducts'
]);

Route::get('/web/products/{product}/options', [
  HomeController::class,
  'webProductOptions'
]);
Route::get('/web/categories/list', [CategoryController::class, 'weblist']);
Route::get('/footer/delivery-zones', [DeliveryZoneController::class, 'footer']);
Route::middleware(['auth:admin-api'])->prefix('admin')->group(function () {

  Route::get('notification-campaigns', [NotificationCampaignController::class, 'index']);
  Route::post('notification-campaigns', [NotificationCampaignController::class, 'store']);
  Route::get('notification-campaigns/{id}', [NotificationCampaignController::class, 'show']);
  Route::post('notification-campaigns/{id}', [NotificationCampaignController::class, 'update']);
  Route::delete('notification-campaigns/{id}', [NotificationCampaignController::class, 'destroy']);
  Route::post('notification-campaigns/{id}/send', [NotificationCampaignController::class, 'sendNotification']);
  Route::get(
    '/inventory-history/{product}',
    [InventoryHistoryController::class, 'index']
  );
});


Route::prefix('admin')
  // ->middleware(['auth:sanctum'])
  ->group(function () {
    Route::get(
      '/products/export-excel',
      [ProductController::class, 'exportExcel']
    );
    Route::get('/reports/sales', [ReportController::class, 'salesReport']);
    Route::get('/reports/invoices', [ReportController::class, 'invoiceReport']);
    Route::get('/reports/orders', [ReportController::class, 'orderReport']);
    Route::get('/reports/product-sales', [ReportController::class, 'productSalesReport']);
    Route::get('/reports/customers', [ReportController::class, 'customerReport']);
    Route::get('/reports/payments', [ReportController::class, 'paymentReport']);
    Route::get('/reports/inventory', [ReportController::class, 'inventoryReport']);



    Route::get('/reports/export/sales/pdf', [ReportController::class, 'salesPdf']);
    Route::get('/reports/export/sales/excel', [ReportController::class, 'salesExcel']);

    Route::get('/home-sections', [DashboardController::class, 'homeSections']);

    Route::get('/home-sections/{id}', [DashboardController::class, 'showHomeSection']);

    Route::post('/home-sections', [DashboardController::class, 'storeHomeSection']);

    Route::put('/home-sections/{id}', [DashboardController::class, 'updateHomeSection']);

    Route::delete('/home-sections/{id}', [DashboardController::class, 'deleteHomeSection']);

    Route::get('/products-dropdown', [DashboardController::class, 'productsDropdown']);

    Route::get('/notifications', [AdminNotificationController::class, 'index']);
    Route::get('/notifications/types', [AdminNotificationController::class, 'types']);
    Route::get('/notifications/unread-count', [AdminNotificationController::class, 'unreadCount']);

    Route::post('/notifications/{id}/read', [AdminNotificationController::class, 'markAsRead']);

    Route::post('/notifications/read-all', [AdminNotificationController::class, 'markAllRead']);
    Route::get(
      '/orders/{order}/tracking',
      [OrderController::class, 'trackOrder']
    );


    Route::post('/orders/{order}/update-payment', [ManageOrdersController::class, 'updatePayment']);
  });



Route::get(
  '/reports/export/sales/excel',
  [ReportController::class, 'salesExcel']
);


Route::post('/admin/test-update-item', function () {
  return response()->json([
    'status' => true,
    'message' => 'Route works'
  ]);
});

Route::get('/order/export/excel', [ManageOrdersController::class, 'exportExcel']);

Route::get('/order/export/pdf', [ManageOrdersController::class, 'exportPdf']);
Route::prefix('admin')->group(function () {
  Route::post('/login', [AuthController::class, 'login']);
  Route::get('/login', function () {
    return response()->json([
      'success' => false,
      'message' => 'Unauthenticated.'
    ], 401);
  })->name('login');
  Route::get('categories/list', [CategoryController::class, 'adminlist']);
  Route::get('categories/{id}/products', [CategoryController::class, 'adminproducts']);
  Route::get('/products/dropdowns', [ProductController::class, 'dropdowns']);

  Route::apiResource('categories', CategoryController::class);
  Route::middleware(['auth:admin-api'])->group(function () {

    Route::post('/save-fcm-token', [AuthController::class, 'saveFcmToken']);

    // Admin Users
    Route::get('admins', [AdminController::class, 'index']);
    Route::post('admins', [AdminController::class, 'store']);
    Route::get('admins/{id}', [AdminController::class, 'show']);
    Route::put('admins/{id}', [AdminController::class, 'update']);
    Route::delete('admins/{id}', [AdminController::class, 'destroy']);

    // Dropdown Roles
    Route::get('roles-dropdown', [AdminController::class, 'roles']);

    // Assign Role
    Route::post('admins/{id}/assign-role', [AdminController::class, 'assignRole']);



    // role and permissions

    // Role
    Route::get('roles', [RoleController::class, 'index']);
    Route::post('roles', [RoleController::class, 'store']);
    Route::get('roles/{id}', [RoleController::class, 'show']);
    Route::put('roles/{id}', [RoleController::class, 'update']);
    Route::delete('roles/{id}', [RoleController::class, 'destroy']);

    // Permission
    Route::get('permissions', [RoleController::class, 'permissions']);
    Route::post('permissions', [RoleController::class, 'storePermission']);
    Route::put('permissions/{id}', [RoleController::class, 'updatePermission']);
    Route::delete('permissions/{id}', [RoleController::class, 'deletePermission']);

    // Assign Role
    Route::post('admins/{admin}/assign-role', [RoleController::class, 'assignRole']);

    // Remove Role
    Route::post('admins/{admin}/remove-role', [RoleController::class, 'removeRole']);

    // Sync Permissions to Role
    Route::post('roles/{role}/sync-permissions', [RoleController::class, 'syncPermissions']);

    // Get Admin Permissions
    Route::get('admins/{admin}/permissions', [RoleController::class, 'adminPermissions']);

    Route::post('/logout', [AuthController::class, 'logout']);

    Route::post('/change-password', [AuthController::class, 'changePassword']);

    Route::get('/dashboard', [DashboardController::class, 'dashboard']);
    Route::get('/inventory-alerts', [DashboardController::class, 'lowstock']);


    Route::post('/products/change-status', [ProductController::class, 'changeStatus']);
    Route::get('web-settings', [WebSettingController::class, 'show']);
    Route::post('web-settings', [WebSettingController::class, 'update']);
    Route::get('google-map-key', [WebSettingController::class, 'googglemapkey']);
    Route::post(
      'products/change-stock-status',
      [ProductController::class, 'changeStockStatus']
    );
    Route::post(
      'products/change-manage-stock',
      [ProductController::class, 'changeManageStock']
    );
    Route::post(
      'products/change-variant-stock-status',
      [ProductController::class, 'changeVariantStockStatus']
    );
    Route::put(
      '/products/variants/{id}/stock-status',
      [ProductController::class, 'updateVariantStockStatus']
    );
    Route::post(
      'products/change-variant-manage-stock',
      [ProductController::class, 'changeVariantManageStock']
    );
    Route::post(
      'products/change-variant-availability',
      [ProductController::class, 'changeVariantAvailability']
    );
    Route::post(
      'products/change-variant-stock',
      [ProductController::class, 'changeVariantStock']
    );
    Route::put(
      '/products/variants/{id}',
      [ProductController::class, 'updateVariant']
    );

    Route::post(
      '/products/change-zone-stock',
      [ProductController::class, 'changeZoneStock']
    );
    Route::delete('/products/{product}/thumbnail', [ProductController::class, 'deleteThumbnail']);

    Route::delete('/products/image/{image}', [ProductController::class, 'deleteGalleryImage']);
    Route::get('/delivery-zones', [DeliveryZoneController::class, 'index']);
    Route::apiResource('products', ProductController::class);
    Route::get('/edit/products/{id}', [ProductController::class, 'geteditdata']);
    Route::post('/banners', [BannerController::class, 'store']);
    Route::post('/banners/{id}', [BannerController::class, 'update']);
    Route::get('/banners', [BannerController::class, 'index']);
    Route::get('/banners/{id}', [BannerController::class, 'show']);
    Route::delete('/banners/{id}', [BannerController::class, 'destroy']);


    // Orders
    // Route::get('orders', [OrderController::class, 'index']);
    // Route::get('orders/{id}', [OrderController::class, 'show']);
    // Route::post('orders/{id}/status', [OrderController::class, 'updateStatus']);
    // Route::post('orders/{id}/assign-agent', [OrderController::class, 'assignAgent']);

    // Users
    Route::apiResource('users', UserController::class)->only([
      'index',
      'show',
      'destroy'
    ]);
    Route::post('users/{id}/status', [UserController::class, 'changeStatus']);

    // Delivery Agents
    Route::apiResource('delivery-agents', DeliveryAgentController::class);
    Route::get('delivery-agent/{id}', [DeliveryAgentController::class, 'showDelivaryDetails']);
    // Delivery Zones
    Route::apiResource('delivery-zones', DeliveryZoneController::class);
    Route::put(
      '/delivery-zones/{id}/order-pause',
      [DeliveryZoneController::class, 'toggleOrderPause']
    );
    // Delivery Slots
    Route::apiResource('delivery-slots', DeliverySlotController::class);

    // Coupons
    Route::apiResource('coupons', CouponController::class);

    // Complaints
    Route::get('complaints', [ComplaintController::class, 'index']);
    Route::get('complaints/{id}', [ComplaintController::class, 'show']);
    Route::post('complaints/{id}/reply', [ComplaintController::class, 'reply']);
    Route::post('complaints/{id}/status', [ComplaintController::class, 'changeStatus']);
    Route::delete(
      'complaints/{id}',
      [ComplaintController::class, 'destroy']
    );
    // Support Requests
    Route::get('support-requests', [SupportRequestController::class, 'index']);
    Route::post(
      'support-requests/{id}/status',
      [SupportRequestController::class, 'changeStatus']
    );

    // Callback Requests
    Route::get('callback-requests', [CallbackRequestController::class, 'index']);
    Route::post(
      'callback-requests/{id}/status',
      [CallbackRequestController::class, 'changeStatus']
    );

    // Cutting Styles
    Route::apiResource('cutting-styles', CuttingStyleController::class);

    // Activity Logs
    // Route::get('activity-logs', [ActivityLogController::class, 'index']);

    // Route::prefix('orders')->group(function () {
    //   Route::get('/stats', [ManageOrdersController::class, 'stats']);
    //   Route::get('/', [ManageOrdersController::class, 'index']);

    //   Route::get('/{id}', [ManageOrdersController::class, 'show']);

    //   Route::put('/{id}', [ManageOrdersController::class, 'updateOrder']);

    //   Route::post(
    //     '/{id}/status',
    //     [ManageOrdersController::class, 'changeStatus']
    //   );

    //   Route::post(
    //     '/{id}/assign-agent',
    //     [ManageOrdersController::class, 'assignAgent']
    //   );

    //   Route::post(
    //     '/{id}/update-address',
    //     [ManageOrdersController::class, 'updateAddress']
    //   );

    //   Route::post(
    //     '/{id}/update-pricing',
    //     [ManageOrdersController::class, 'updatePricing']
    //   );

    //   Route::post(
    //     '/{id}/add-product',
    //     [ManageOrdersController::class, 'addProduct']
    //   );

    //   Route::post(
    //     '/{id}/update-item',
    //     [ManageOrdersController::class, 'updateItem']
    //   );

    //   Route::delete(
    //     '/items/{itemId}',
    //     [ManageOrdersController::class, 'removeItem']
    //   );

    //   Route::get(
    //     '/{id}/timeline',
    //     [ManageOrdersController::class, 'timeline']
    //   );

    //   Route::get(
    //     '/{id}/invoice',
    //     [ManageOrdersController::class, 'invoice']
    //   );

    //   Route::get(
    //     '/{id}/payment-details',
    //     [ManageOrdersController::class, 'paymentDetails']
    //   );

    //   Route::post(
    //     '/{id}/refund',
    //     [ManageOrdersController::class, 'refund']
    //   );

    //   Route::get(
    //     '/order-delivery-agents',
    //     [OrderController::class, 'deliveryAgents']
    //   );
    // });

    Route::get(
      '/delivery-partners',
      [ManageOrdersController::class, 'deliveryPartners']
    );
    Route::post(
      '/orders/{order}/update-time-slot',
      [ManageOrdersController::class, 'updateTimeSlot']
    );
    Route::get(
      '/time-slots',
      [ManageOrdersController::class, 'deliverySlots']
    );
    Route::get('/pincodes', [ManageOrdersController::class, 'pincodes']);
    Route::prefix('orders')->group(function () {

      // ✅ ALWAYS PUT STATIC ROUTES FIRST
      Route::get('/stats', [ManageOrdersController::class, 'stats']);

      Route::get('/', [ManageOrdersController::class, 'index']);

      // -----------------------------
      // ❌ dynamic routes BELOW
      // -----------------------------

      Route::get('/{id}', [ManageOrdersController::class, 'show']);
      Route::post('/{id}/refund', [ManageOrdersController::class, 'refund']);
      Route::put('/{id}', [ManageOrdersController::class, 'updateOrder']);

      Route::put('/{id}/status', [ManageOrdersController::class, 'changeStatus']);

      Route::post('/bulk-status', [ManageOrdersController::class, 'bulkUpdateStatus']);
      Route::post('/{id}/assign-agent', [ManageOrdersController::class, 'assignAgent']);

      Route::post('/{id}/update-address', [ManageOrdersController::class, 'updateAddress']);

      Route::post('/{id}/update-pricing', [ManageOrdersController::class, 'updatePricing']);

      Route::post('/{id}/add-product', [ManageOrdersController::class, 'addProduct']);

      Route::post('/{id}/update-item', [ManageOrdersController::class, 'updateItem']);




      Route::delete('/items/{itemId}', [ManageOrdersController::class, 'removeItem']);
    });
    // dropdowns
    Route::get('order-form-data', [ManageOrdersController::class, 'orderFormData']);

    Route::get('delivery-agents-list', [ManageOrdersController::class, 'deliveryAgentsList']);

    Route::get('products-list', [ManageOrdersController::class, 'productsList']);

    Route::get('categories-list', [ManageOrdersController::class, 'categoriesList']);

    Route::get('products-by-category/{id}', [ManageOrdersController::class, 'productsByCategory']);
  });
});
Route::get('/products/{product}/options', [ProductController::class, 'productOptions']);

//   ==================== mobile app apis =======================================
Route::get('/faqs', [FaqController::class, 'index']);
Route::get('site/{type}', [FaqController::class, 'cmsPage']);
Route::get('app-settings', [FaqController::class, 'appSettings']);

Route::get('/banners', [BannerController::class, 'appBanners']);
Route::get('/categories', [CategoryController::class, 'list']);

Route::get('/web/product-details/{id}', [HomeController::class, 'productDetails']);
Route::get('/product-details/{id}', [ProductController::class, 'productDetails']);

// ********* login **************
Route::get('/products/{product}/options', [ProductController::class, 'productOptions']);
Route::post('/send-otp', [UserAuthController::class, 'sendOtp']);
Route::post('/verify-otp', [UserAuthController::class, 'verifyOtp']);

Route::get(
  '/orders/{order}/invoice',
  [OrderController::class, 'invoice']
);
Route::middleware('auth:sanctum')->post(
  '/logout',
  [UserAuthController::class, 'logout']
);
Route::get('/popular-products', [ProductController::class, 'popularProducts']);
Route::post('/products', [ProductController::class, 'products']);
Route::post('/login', [UserAuthController::class, 'login']);
Route::get('/home-sections', [ProductController::class, 'homeSections']);
Route::middleware('auth:sanctum')->group(function () {


  Route::get('/profile', [UserAuthController::class, 'profile']);
  Route::post('/profile/update', [UserAuthController::class, 'updateProfile']);

  Route::post('/save-location', [UserAuthController::class, 'saveLocation']);
  Route::post('/cart/add', [CartController::class, 'add']);

  Route::post('/cart/update', [CartController::class, 'updateQuantity']);
  Route::post('/remove-offer', [CartController::class, 'removeOffer']);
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


  Route::post('/cart/update-note', [CartController::class, 'updateCartNote']);
  Route::post('/update/cart', [CartController::class, 'updateCartItem']);

  Route::post('order/cancel', [OrderController::class, 'cancelOrder']);

  Route::post('/callback-request', [CustomerAuthController::class, 'store']);
  Route::post('/complaints', [CustomerAuthController::class, 'complaints']);
  Route::post('/fcm-token', [UserAuthController::class, 'updateFcmToken']);
  Route::post(
    '/orders/{id}/cancel-payment',
    [OrderController::class, 'cancelPayment']
  );

  Route::get('notifications', [NotificationController::class, 'index']);

  Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);

  Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead']);

  Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
});
Route::middleware('auth:sanctum')->get('/cart/count', [CartController::class, 'count']);
// ==================== DELIVARY BOY API ============================== 
Route::prefix('delivery-agent')->group(function () {
  Route::post('/login', [ProfileController::class, 'login']);


  /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    */

  Route::post('/send-otp', [ProfileController::class, 'sendOtp']);
  Route::post('/verify-otp', [ProfileController::class, 'verifyOtp']);

  Route::middleware('auth:sanctum')->group(function () {
    Route::post('/fcm-token', [ProfileController::class, 'updateFcmToken']);
    Route::post('/orders/{order}/payment', [OrderController::class, 'updatePayment']);
    Route::get('/orders/payment-qr', [OrderController::class, 'paymentQr']);
    /*
        |--------------------------------------------------------------------------
        | Profile
        |--------------------------------------------------------------------------
        */

    Route::get('/profile', [ProfileController::class, 'profile']);
    Route::post('/profile/update', [ProfileController::class, 'updateProfile']);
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
    Route::get('/tracking/{order}', [LocationController::class, 'tracking']);
    Route::post('/orders/{id}/start-processing', [ProfileController::class, 'startProcessing']);
    /*
        |--------------------------------------------------------------------------
        | Logout
        |--------------------------------------------------------------------------
        */
    Route::post('/logout', [ProfileController::class, 'logout']);
  });
});
