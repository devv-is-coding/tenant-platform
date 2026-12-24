<?php

declare(strict_types=1);

use App\Enums\PlanFeature;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AssistantContextController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\ChatRequestController;
use App\Http\Controllers\Api\V1\CheckInController;
use App\Http\Controllers\Api\V1\DestinationController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\ListingController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\RefundController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\TransferRequestController;
use App\Http\Controllers\Api\V1\WishlistController;
use App\Http\Middleware\EnsureTenantHasFeature;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Customer API Routes
|--------------------------------------------------------------------------
|
| What the agency's own app talks to, at /api/v1 on the agency's domain only
| (CU-1). Loaded by TenancyServiceProvider inside the `tenant-api` group, so
| a paused or suspended agency's app is read-only, and named `api.v1.*`.
|
| Signed-in routes go in the `auth:sanctum` + `customer` group: the token's
| agency, the customer's agency and this agency must all agree.
|
*/

// Signing up and in: no token yet, so throttled by IP.
Route::middleware('throttle:api-auth')->prefix('auth')->name('auth.')->controller(AuthController::class)->group(function () {
    Route::post('register', 'register')->name('register');
    Route::post('login', 'login')->name('login');
    Route::post('firebase', 'firebase')->name('firebase');
    Route::post('google', 'google')->name('google');
    Route::post('forgot-password', 'forgotPassword')->name('forgot-password');
});

// Another agency's customer asking to move here (CU-3): proven by their
// credentials, then followed with the token that answer carries. Never
// plan-gated, so a customer can always leave or arrive.
Route::post('auth/transfer-requests', [TransferRequestController::class, 'store'])
    ->middleware('throttle:api-auth')
    ->name('auth.transfer-requests.store');

Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('auth/transfer-requests')->name('auth.transfer-requests.')->controller(TransferRequestController::class)->group(function () {
    Route::get('{transfer}', 'show')->whereNumber('transfer')->name('show');
    Route::delete('{transfer}', 'destroy')->whereNumber('transfer')->name('destroy');
});

// What the app reads as it opens: anyone, and never plan-gated, since it is
// how the app learns what the agency's plan includes.
Route::get('app-config', AppConfigController::class)->middleware('throttle:api')->name('app-config');

// The agency's catalog: guests may browse (CU-4).
Route::middleware(['throttle:api', EnsureTenantHasFeature::using(PlanFeature::Catalog)])->prefix('listings')->name('listings.')->controller(ListingController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('{slug}', 'show')->name('show');
    Route::get('{slug}/availability', 'availability')->middleware(EnsureTenantHasFeature::using(PlanFeature::Inventory))->name('availability');
});

// The places its tours go, for the app's Explore screen.
Route::get('destinations', DestinationController::class)
    ->middleware(['throttle:api', EnsureTenantHasFeature::using(PlanFeature::Catalog)])
    ->name('destinations');

// What the app's assistant answers from: anyone using the app, signed in or not.
Route::get('assistant/context', AssistantContextController::class)
    ->middleware(['throttle:api', EnsureTenantHasFeature::using(PlanFeature::Chat)])
    ->name('assistant.context');

Route::middleware(['auth:sanctum', 'customer', 'throttle:api'])->group(function () {
    Route::controller(MeController::class)->group(function () {
        Route::get('me', 'show')->name('me.show');
        Route::patch('me', 'update')->name('me.update');
        Route::delete('me', 'destroy')->name('me.destroy');
        Route::put('me/password', 'updatePassword')->name('me.password');
        Route::post('me/email/verification-notification', 'sendVerificationEmail')->name('me.verification-notification');
        Route::post('auth/logout', 'logout')->name('auth.logout');
    });

    Route::get('auth/sessions', [DeviceController::class, 'index'])->name('auth.sessions');
    Route::post('auth/logout-all', [DeviceController::class, 'logoutOthers'])->name('auth.logout-all');

    // Asking for a chat needs the plan; seeing, cancelling and closing one
    // does not, so a chat still open when the agency moves down a tier can end.
    Route::prefix('chat-requests')->name('chat-requests.')->controller(ChatRequestController::class)->group(function () {
        Route::get('current', 'current')->name('current');
        Route::post('/', 'store')->middleware(EnsureTenantHasFeature::using(PlanFeature::Chat))->name('store');
        Route::delete('{chat}', 'destroy')->name('destroy');
        Route::post('{chat}/close', 'close')->name('close');
    });

    // A customer's bookings (CU-5). Booking needs the plan; seeing and
    // cancelling one's own bookings never does.
    Route::prefix('bookings')->name('bookings.')->controller(BookingController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware(EnsureTenantHasFeature::using(PlanFeature::Bookings))->name('store');
        Route::get('{reference}', 'show')->name('show');
        Route::post('{reference}/cancel', 'cancel')->name('cancel');
    });

    // Paying for a booking (CU-6). The payments made are always readable;
    // the card page needs the plan's Stripe payments.
    Route::prefix('bookings/{reference}')->name('bookings.')->controller(PaymentController::class)->group(function () {
        Route::get('payments', 'index')->name('payments.index');
        Route::post('payment-link', 'link')->middleware(EnsureTenantHasFeature::using(PlanFeature::StripePayments))->name('payment-link');
    });

    // Asking for money back (CU-7). The agency decides, and how to pay it.
    Route::post('bookings/{reference}/refunds', [RefundController::class, 'store'])
        ->middleware(EnsureTenantHasFeature::using(PlanFeature::Bookings))
        ->name('bookings.refunds.store');

    // Reviewing one's booking (CU-8), and the wishlist. Writing a review or
    // saving a listing needs the plan's reviews; reading and emptying the
    // wishlist never does.
    Route::post('bookings/{reference}/review', [ReviewController::class, 'store'])
        ->middleware(EnsureTenantHasFeature::using(PlanFeature::Reviews))
        ->name('bookings.review.store');

    Route::prefix('wishlist')->name('wishlist.')->controller(WishlistController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware(EnsureTenantHasFeature::using(PlanFeature::Reviews))->name('store');
        Route::delete('{slug}', 'destroy')->name('destroy');
    });

    // The customer's notification feed (CU-9).
    Route::prefix('notifications')->name('notifications.')->controller(NotificationController::class)
        ->middleware(EnsureTenantHasFeature::using(PlanFeature::Notifications))
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('read-all', 'readAll')->name('read-all');
            Route::post('{notification}/read', 'read')->whereNumber('notification')->name('read');
        });

    // Checking in at a tour stop with the code scanned from the guide's device.
    Route::post('check-ins', [CheckInController::class, 'store'])
        ->middleware(EnsureTenantHasFeature::using(PlanFeature::QrCheckIn))
        ->name('check-ins.store');

    // The booking's own code, for staff to scan at the hotel (CU-10).
    Route::get('bookings/{reference}/qr', [CheckInController::class, 'bookingQr'])
        ->middleware(EnsureTenantHasFeature::using(PlanFeature::QrCheckIn))
        ->name('bookings.qr');
});
