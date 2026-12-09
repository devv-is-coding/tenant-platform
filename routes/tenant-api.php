<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AuthController;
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
});

Route::middleware(['auth:sanctum', 'customer', 'throttle:api'])->group(function () {
    //
});
