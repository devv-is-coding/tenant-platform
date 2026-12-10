<?php

use App\Enums\Role;
use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

test('the customer dashboard is gone: customers use their agency\'s app', function () {
    get('/dashboard')->assertNotFound();
});

test('the console navigation is shown to super admins only', function () {
    actingAs(User::factory()->superAdmin()->create())
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee(route('admin.tenants.create'));

    actingAs(User::factory()->role(Role::Customer)->create())
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertDontSee(route('admin.tenants.create'))
        ->assertDontSee(route('admin.dashboard'));
});
