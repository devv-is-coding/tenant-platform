<?php

declare(strict_types=1);

use App\Enums\PlanFeature;
use App\Http\Controllers\ChatTokenController;
use App\Http\Middleware\EnsureTenantHasFeature;
use App\Http\Middleware\EnsureUserBelongsToTenant;
use App\Http\Middleware\RedirectAgencyStaffToDashboard;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here you can register the tenant routes for your application.
| These routes are loaded by the TenantRouteServiceProvider.
|
| Feel free to customize them however you want. Good luck!
|
*/

// The `tenant` group (bootstrap/app.php) also makes a suspended agency read-only.
Route::middleware('tenant')->group(function () {
    /*
    | The agency's first page: public, and where a guest opening any agency
    | page is sent, one step before the login. Its staff, once signed in, go
    | on to the dashboard.
    */
    Route::view('/', 'pages::tenant.homepage')
        ->middleware(RedirectAgencyStaffToDashboard::class)
        ->name('tenant.homepage');

    // Login itself is Fortify's /login, which serves the tenant portal on tenant domains.
    Route::middleware(['auth', EnsureUserBelongsToTenant::class])->group(function () {
        Route::livewire('dashboard', 'pages::tenant.dashboard')->name('tenant.dashboard');
        Route::livewire('team', 'pages::tenant.team')->name('tenant.team');
        Route::livewire('devices', 'pages::tenant.devices')->name('tenant.devices');
        Route::livewire('chats', 'pages::tenant.chats')->name('tenant.chats');
        Route::get('chat/token', ChatTokenController::class)->name('tenant.chat.token');
        Route::livewire('settings', 'pages::tenant.settings')->name('tenant.settings');
        Route::livewire('branding', 'pages::tenant.branding')->name('tenant.branding');
        Route::livewire('audit', 'pages::tenant.audit')->name('tenant.audit');
        Route::livewire('restore-requests', 'pages::tenant.restore-requests')->name('tenant.restore-requests');
        Route::livewire('billing', 'pages::tenant.billing')->name('tenant.billing');
        Route::livewire('listing-approvals', 'pages::tenant.listing-approvals')->name('tenant.listing-approvals');
        Route::livewire('bookings', 'pages::tenant.bookings')->name('tenant.bookings');
        Route::livewire('bookings/new', 'pages::tenant.new-booking')->name('tenant.bookings.create');
        Route::livewire('bookings/{booking}', 'pages::tenant.booking')->whereNumber('booking')->name('tenant.bookings.show');
        Route::livewire('refunds', 'pages::tenant.refunds')->name('tenant.refunds');
        Route::livewire('payments', 'pages::tenant.payments')->name('tenant.payments');
        Route::livewire('analytics', 'pages::tenant.analytics')
            ->middleware(EnsureTenantHasFeature::using(PlanFeature::Analytics))
            ->name('tenant.analytics');
        Route::livewire('reviews', 'pages::tenant.reviews')->name('tenant.reviews');
        Route::livewire('customer-transfers', 'pages::tenant.customer-transfers')->name('tenant.customer-transfers');

        Route::livewire('catalog', 'pages::tenant.catalog.index')->name('tenant.catalog');
        Route::livewire('catalog/new', 'pages::tenant.catalog.listing')->name('tenant.catalog.create');
        Route::livewire('catalog/{listing}', 'pages::tenant.catalog.listing')->whereNumber('listing')->name('tenant.catalog.show');
        Route::livewire('catalog/{listing}/options/{option}/stock', 'pages::tenant.catalog.inventory')->whereNumber(['listing', 'option'])->name('tenant.catalog.inventory');
        Route::middleware(EnsureTenantHasFeature::using(PlanFeature::QrCheckIn))->group(function () {
            Route::livewire('check-in', 'pages::tenant.check-in.scan')->name('tenant.check-in');
            Route::livewire('check-in/stops', 'pages::tenant.check-in.stop-codes')->name('tenant.check-in.stops');
            Route::livewire('check-in/stops/{stop}/qr', 'pages::tenant.check-in.stop-qr')->whereNumber('stop')->name('tenant.check-in.stops.qr');
        });
        Route::livewire('catalog/{listing}/map', 'pages::tenant.catalog.map')
            ->whereNumber('listing')
            ->middleware(EnsureTenantHasFeature::using(PlanFeature::ItineraryMap))
            ->name('tenant.catalog.map');
    });
});
