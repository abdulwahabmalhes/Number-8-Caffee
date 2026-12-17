<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\TableController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OrderController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

use App\Http\Controllers\Api\CustomerAuthController;

// Phase 4 APIs
Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [CustomerAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/auth/firebase-login', [CustomerAuthController::class, 'firebaseLogin'])->middleware('throttle:10,1');
    Route::post('/auth/send-otp', [CustomerAuthController::class, 'sendOtp'])->middleware('throttle:5,1');
    Route::post('/auth/verify-otp', [CustomerAuthController::class, 'verifyOtp'])->middleware('throttle:5,1');
    Route::delete('/customer/account', [CustomerAuthController::class, 'deleteAccount'])->middleware('auth:sanctum');

    Route::post('/scan-qr', [TableController::class, 'scanQr']);
    Route::get('/menu', [MenuController::class, 'index']);
    Route::get('/offers', [\App\Http\Controllers\Api\OfferApiController::class, 'index']);
    Route::post('/coupons/validate', [\App\Http\Controllers\Api\OfferApiController::class, 'validateCoupon'])->middleware('throttle:20,1');
    Route::get('/loyalty/config', function () {
        $target = (int)\App\Models\Setting::get('loyalty_target_cups', 8);
        if ($target <= 0) $target = 8;
        return response()->json([
            'success' => true,
            'target_cups' => $target,
            'free_cup_number' => $target + 1,
        ]);
    });
    // Provider-neutral payment routes (Nomod / mock / legacy Stripe via PAYMENT_PROVIDER)
    Route::get('/payments/config', [\App\Http\Controllers\Api\PaymentController::class, 'getConfig']);
    Route::post('/payments/checkout', [\App\Http\Controllers\Api\PaymentController::class, 'createCheckoutSession'])->middleware(['auth:sanctum', 'throttle:10,1']);
    Route::post('/payments/verify', [\App\Http\Controllers\Api\PaymentController::class, 'verifyPayment'])->middleware('throttle:30,1');
    Route::get('/payments/return', [\App\Http\Controllers\Api\PaymentController::class, 'paymentReturn'])->middleware('throttle:30,1');
    Route::post('/payments/webhook/nomod', [\App\Http\Controllers\Api\PaymentController::class, 'nomodWebhook'])->middleware('throttle:120,1');
    Route::get('/payments/mock/{id}', [\App\Http\Controllers\Api\PaymentController::class, 'mockCheckoutPage']);
    Route::post('/payments/mock/{id}', [\App\Http\Controllers\Api\PaymentController::class, 'mockCheckoutAction']);

    // Legacy paths kept so already-published app builds keep working.
    // create-checkout-session / verify-payment now go through the active provider.
    Route::get('/loyalty/status', function (Request $request) {
        return response()->json(['success' => true] + app(\App\Services\Orders\LoyaltyService::class)->status($request->user()));
    })->middleware('auth:sanctum');

    Route::get('/stripe/config', [\App\Http\Controllers\Api\PaymentController::class, 'getConfig']);
    Route::post('/stripe/update-keys', [\App\Http\Controllers\Api\PaymentController::class, 'updateKeys'])->middleware('auth:sanctum');
    Route::post('/stripe/process-card-payment', [\App\Http\Controllers\Api\PaymentController::class, 'processCardPayment'])->middleware('auth:sanctum');
    Route::post('/stripe/process-wallet-payment', [\App\Http\Controllers\Api\PaymentController::class, 'processWalletPayment'])->middleware('auth:sanctum');
    Route::post('/stripe/create-payment-intent', [\App\Http\Controllers\Api\PaymentController::class, 'createPaymentIntent'])->middleware('auth:sanctum');
    Route::post('/stripe/create-checkout-session', [\App\Http\Controllers\Api\PaymentController::class, 'createCheckoutSession'])->middleware(['auth:sanctum', 'throttle:10,1']);
    Route::post('/stripe/verify-payment', [\App\Http\Controllers\Api\PaymentController::class, 'verifyPayment'])->middleware('throttle:30,1');
    Route::get('/stripe/checkout-return', [\App\Http\Controllers\Api\PaymentController::class, 'checkoutReturn']);
    Route::post('/checkout', [OrderController::class, 'checkout'])->middleware('auth:sanctum');
    Route::get('/orders', [OrderController::class, 'index'])->middleware('auth:sanctum');
    Route::get('/orders/{order_number}/status', [OrderController::class, 'status']);
});
