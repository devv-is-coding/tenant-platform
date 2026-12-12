<?php

declare(strict_types=1);

use App\Enums\PlanFeature;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AssistantContextController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChatRequestController;
use App\Http\Controllers\Api\V1\CheckInController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\MeController;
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

// What the app reads as it opens: anyone, and never plan-gated, since it is
// how the app learns what the agency's plan includes.
Route::get('app-config', AppConfigController::class)->middleware('throttle:api')->name('app-config');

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

    // Checking in at a tour stop with the code scanned from the guide's device.
    Route::post('check-ins', [CheckInController::class, 'store'])
        ->middleware(EnsureTenantHasFeature::using(PlanFeature::QrCheckIn))
        ->name('check-ins.store');
});
