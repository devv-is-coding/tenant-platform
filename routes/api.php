<?php

use App\Http\Controllers\ScheduledJobsPingController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Middleware\VerifyStripeWebhookSignature;
use Illuminate\Support\Facades\Route;

/*
| Stripe's webhook, on the platform's domain only: the platform collects for
| every agency, and each event names its agency in its metadata. Here rather
| than in web.php, so no session starts and no CSRF token is asked for.
| Cashier's own routes are off (AppServiceProvider); the name is kept so
| `php artisan cashier:webhook` finds this endpoint.
*/
Route::domain((string) parse_url((string) config('app.url'), PHP_URL_HOST))
    ->post('stripe/webhook', StripeWebhookController::class)
    ->middleware(VerifyStripeWebhookSignature::class)
    ->name('cashier.webhook');

/*
| The daily ping that wakes the app and queues the scheduled jobs that are due,
| while the hosting's scheduler is off (ScheduledJobsPingController). On the
| platform's domain only, and throttled.
*/
Route::domain((string) parse_url((string) config('app.url'), PHP_URL_HOST))
    ->post('scheduled-jobs/ping', ScheduledJobsPingController::class)
    ->middleware('throttle:10,1')
    ->name('scheduled-jobs.ping');
