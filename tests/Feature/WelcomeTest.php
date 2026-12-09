<?php

use App\Enums\Role;
use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

test('guests are offered the super admin\'s sign-in and told where everyone else signs in', function () {
    get(route('home'))
        ->assertOk()
        ->assertSee(config('app.name'))
        ->assertSee(route('admin.homepage'))
        ->assertSee(__('Agency staff sign in on their agency\'s own address; customers book in their agency\'s app.'));
});

test('super admins are pointed at their dashboard', function () {
    actingAs(User::factory()->superAdmin()->create())
        ->get(route('home'))
        ->assertOk()
        ->assertSee(route('admin.dashboard'));
});

/*
 * Staff belong on their agency's domain, and route('tenant.dashboard') resolves
 * to a central URL from here, so the landing page tells them where to go
 * rather than linking them into the central app.
 */
test('anyone else signed in here is told where they sign in, never shown the console', function (Role $role) {
    actingAs(User::factory()->role($role)->create())
        ->get(route('home'))
        ->assertOk()
        ->assertSee(__('Agency staff sign in on their agency\'s own address; customers book in their agency\'s app.'))
        ->assertDontSee(route('admin.dashboard'));
})->with([
    'customer' => Role::Customer,
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
]);
