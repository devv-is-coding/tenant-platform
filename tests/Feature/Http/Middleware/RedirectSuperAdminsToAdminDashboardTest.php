<?php

use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

test('a super admin already signed in skips the admin homepage for the dashboard', function () {
    actingAs(User::factory()->superAdmin()->create())
        ->get(route('admin.homepage'))
        ->assertRedirect(route('admin.dashboard'));
});

test('guests see the admin homepage, one step before the login', function () {
    get(route('admin.homepage'))->assertOk();
});
