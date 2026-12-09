<?php

declare(strict_types=1);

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

Route::middleware(['auth:sanctum', 'customer', 'throttle:api'])->group(function () {
    //
});
