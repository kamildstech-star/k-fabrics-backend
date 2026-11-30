<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CheckoutDeliveryController;
use App\Http\Controllers\Api\V1\CheckoutOtpController;
use App\Http\Controllers\Api\V1\CouponController;
use App\Http\Controllers\Api\V1\CustomerAddressController;
use App\Http\Controllers\Api\V1\CustomerMeasurementController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderReceiptController;
use App\Http\Controllers\Api\V1\OrderReturnController;
use App\Http\Controllers\Api\V1\OrderTrackingController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductReviewController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\StitchingServiceController;
use App\Http\Controllers\Api\V1\StockAlertController;
use App\Http\Controllers\Api\V1\StorefrontRecoveryController;
use App\Http\Controllers\Api\V1\WhatsAppWebhookController;
use App\Http\Controllers\Api\V1\WishlistController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 1. Catalog & Stitching Services
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/facets', [ProductController::class, 'facets']);
    Route::get('/products/{slug}', [ProductController::class, 'show']);
    Route::get('/products/{slug}/related', [ProductController::class, 'related']);
    Route::get('/reviews/{review}/photo', [ProductReviewController::class, 'publicPhoto'])->name('products.reviews.photo');
    Route::get('/products/{slug}/reviews', [ProductReviewController::class, 'index']);
    Route::post('/products/{slug}/reviews', [ProductReviewController::class, 'store'])->middleware('throttle:6,1,reviews');
    Route::get('/stitching-services', [StitchingServiceController::class, 'index']);
    Route::get('/search/suggest', [SearchController::class, 'suggest']);
    Route::post('/stock-alerts', [StockAlertController::class, 'store'])->middleware('throttle:6,1,stock-alerts');

    // 2. Coupons, Checkout & Order Tracking
    Route::post('/coupons/validate', [CouponController::class, 'validateCoupon']);
    Route::get('/checkout/delivery', CheckoutDeliveryController::class)->middleware('throttle:30,1,checkout-delivery');
    Route::post('/checkout/quote', [OrderController::class, 'quote'])->middleware('throttle:30,1,checkout-quote');
    Route::post('/checkout/attempt', [OrderController::class, 'registerAttempt'])->middleware('throttle:10,1,checkout-attempt-create');
    Route::post('/checkout/attempt/status', [OrderController::class, 'attemptStatus'])->middleware('throttle:30,1,checkout-attempt-status');
    Route::post('/checkout/attempt/discard', [OrderController::class, 'discardAttempt'])->middleware('throttle:10,1,checkout-attempt-discard');
    Route::post('/checkout/send-otp', [CheckoutOtpController::class, 'sendOtp'])->middleware('throttle:8,1,checkout-send-otp');
    Route::post('/checkout/verify-otp', [CheckoutOtpController::class, 'verifyOtp'])->middleware('throttle:12,1,checkout-verify-otp');
    Route::post('/orders', [OrderController::class, 'store'])->middleware('throttle:12,1,checkout-order');
    Route::post('/orders/track', OrderTrackingController::class)->middleware('throttle:10,1,order-track');
    Route::post('/orders/receipt', OrderReceiptController::class)->middleware('throttle:10,1,order-receipt');
    Route::post('/orders/returns/request', [OrderReturnController::class, 'store'])->middleware('throttle:6,1,order-return');
    Route::post('/orders/returns/options', [OrderReturnController::class, 'options'])->middleware('throttle:10,1,order-return-options');
    Route::post('/orders/returns/status', [OrderReturnController::class, 'status'])->middleware('throttle:10,1,order-return-status');
    Route::match(['get', 'post'], '/webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle']);

    // 3. Authentication and safe account/order recovery
    Route::get('/recovery/options', [StorefrontRecoveryController::class, 'options'])->middleware('throttle:30,1,recovery-options');
    Route::post('/password/forgot', [StorefrontRecoveryController::class, 'forgotPassword'])->middleware('throttle:6,1,recovery-password-start');
    Route::post('/password/reset', [StorefrontRecoveryController::class, 'resetPassword'])->middleware('throttle:8,1,recovery-password-complete');
    Route::post('/orders/recover-tracking', [StorefrontRecoveryController::class, 'recoverTracking'])->middleware('throttle:6,1,recovery-tracking');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-entry');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-entry');

    // 4. Authenticated Storefront Session Endpoints
    Route::middleware(['auth:web', 'cache.headers:private;no_store'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/user/me', [AuthController::class, 'me']);
        Route::get('/user', [AuthController::class, 'me']);

        // Orders (History & Reorder)
        Route::get('/user/orders', [OrderController::class, 'userOrders']);

        // Saved Customer Measurements
        Route::get('/user/measurements', [CustomerMeasurementController::class, 'index']);
        Route::post('/user/measurements', [CustomerMeasurementController::class, 'store']);
        Route::put('/user/measurements/{id}', [CustomerMeasurementController::class, 'update']);
        Route::delete('/user/measurements/{id}', [CustomerMeasurementController::class, 'destroy']);

        // Wishlist
        Route::get('/user/wishlist', [WishlistController::class, 'index']);
        Route::get('/user/wishlist/ids', [WishlistController::class, 'productIds']);
        Route::post('/user/wishlist/toggle', [WishlistController::class, 'toggle']);

        // Saved Shipping Addresses
        Route::get('/user/addresses', [CustomerAddressController::class, 'index']);
        Route::post('/user/addresses', [CustomerAddressController::class, 'store']);
        Route::put('/user/addresses/{id}', [CustomerAddressController::class, 'update']);
        Route::delete('/user/addresses/{id}', [CustomerAddressController::class, 'destroy']);
    });
});
