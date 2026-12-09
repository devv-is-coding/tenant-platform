<?php

use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Passkeys;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

test('the super admin login screen can be rendered', function () {
    get(route('admin.login'))
        ->assertOk()
        ->assertSee(route('admin.login.store'));
});

test('super admins can log in through the super admin login', function () {
    $superAdmin = User::factory()->superAdmin()->create();

    post(route('admin.login.store'), ['email' => $superAdmin->email, 'password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    assertAuthenticatedAs($superAdmin);
});

test('the super admin login refuses other roles', function (Role $role) {
    $user = User::factory()->role($role)->create();

    post(route('admin.login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);

    assertGuest();
})->with([
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
    'customer' => Role::Customer,
]);

test('the platform\'s own login is the super admin\'s: customers have no web portal', function (Role $role) {
    $user = User::factory()->role($role)->create();

    post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);

    assertGuest();
})->with([
    'customer' => Role::Customer,
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
]);

test('the platform\'s login page leads to the super admin\'s', function () {
    get(route('login'))->assertRedirect(route('admin.login'));
});

test('passkey sign-in follows the same portal and active rules as a password', function (string $route, Closure $makeUser, bool $allowed) {
    $request = Request::create(route($route), 'POST');
    $request->setRouteResolver(fn () => Route::getRoutes()->match($request));
    $passkey = (new Passkey)->setRelation('user', $makeUser());

    $allowsLogin = Passkeys::allowsLogin($request, $passkey);

    expect($allowsLogin)->toBe($allowed);
})->with([
    'customer on the platform route' => ['passkey.login', fn () => User::factory()->create(), false],
    'staff on the platform route' => ['passkey.login', fn () => User::factory()->role(Role::Staff)->create(), false],
    'super admin on the platform route' => ['passkey.login', fn () => User::factory()->superAdmin()->create(), true],
    'super admin on the admin route' => ['admin.passkey.login', fn () => User::factory()->superAdmin()->create(), true],
    'inactive super admin on the admin route' => ['admin.passkey.login', fn () => User::factory()->superAdmin()->inactive()->create(), false],
    'customer on the admin route' => ['admin.passkey.login', fn () => User::factory()->create(), false],
]);

test('the super admin login sends passkeys to the super admin endpoint', function () {
    get(route('admin.login'))
        ->assertSee("submit: '".route('admin.passkey.login')."'", false);
});

test('inactive users cannot log in', function () {
    $user = User::factory()->inactive()->create();

    post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);

    assertGuest();
});

test('the tenant login screen shows the tenant, with its own panel rather than the defaults', function () {
    $tenant = tenantOnDomain();

    get("http://{$tenant->id}.localhost/login")
        ->assertOk()
        ->assertSee($tenant->name)
        ->assertSee('The staff portal for '.e($tenant->name).'&#039;s administrators, managers and staff', escape: false)
        ->assertSee('Staff only. Activity is attributable to your account.')
        ->assertDontSee('Staff portal for administrators, managers and staff of this agency.');
});

test('tenant users can log in on their own tenant domain', function (Role $role) {
    $tenant = tenantOnDomain();
    $user = User::factory()->role($role)->for($tenant)->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect("http://{$tenant->id}.localhost/dashboard");

    assertAuthenticatedAs($user);
})->with([
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
]);

test('the tenant login refuses users of another tenant', function () {
    $tenant = tenantOnDomain();
    $otherTenantAdmin = User::factory()->role(Role::Admin)->for(tenantOnDomain())->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $otherTenantAdmin->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);

    assertGuest();
});

test('the tenant login refuses platform-wide roles', function (Role $role) {
    $tenant = tenantOnDomain();
    $user = User::factory()->role($role)->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);

    assertGuest();
})->with([
    'super admin' => Role::SuperAdmin,
    'customer' => Role::Customer,
]);

test('the agency\'s own customers can neither sign in to its staff portal nor open its staff pages', function () {
    $tenant = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $customer->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);
    assertGuest();

    actingAs($customer)->get("http://{$tenant->id}.localhost/dashboard")->assertForbidden();
});

test('nobody from a pending agency can sign in or keep using a session, since it is not live yet', function () {
    $tenant = tenantOnDomain(TenantStatus::Pending);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $admin->email, 'password' => 'password'])
        ->assertSessionHasErrors(['email' => __('auth.failed')]);
    assertGuest();

    actingAs($admin)->get("http://{$tenant->id}.localhost/dashboard")->assertForbidden();
});

test('a closed agency\'s staff still sign in, read-only, and are told what is hidden until it resubscribes', function () {
    $tenant = tenantOnDomain(TenantStatus::Closed);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $staff->email, 'password' => 'password'])
        ->assertSessionHasNoErrors();
    assertAuthenticatedAs($staff);

    get("http://{$tenant->id}.localhost/dashboard")
        ->assertOk()
        ->assertSee('This agency is closed. You can view its records but not change them.')
        ->assertSee('details and money figures are hidden until the agency is on a plan again', escape: false);
});

test('tenant users can open their tenant dashboard', function () {
    $tenant = tenantOnDomain();
    actingAsTenantUser($tenant);

    get("http://{$tenant->id}.localhost/dashboard")
        ->assertOk()
        ->assertSee($tenant->name);
});

/*
 * The settings routes carry the central domain, so route() returns a central
 * URL on a tenant domain rather than failing. Nothing but an assertion catches
 * a link leaking across the boundary.
 */
test('the tenant dashboard navigation links nowhere central', function () {
    $tenant = tenantOnDomain();
    actingAsTenantUser($tenant);

    get("http://{$tenant->id}.localhost/dashboard")
        ->assertOk()
        ->assertDontSee(route('profile.edit'))
        ->assertDontSee(route('security.edit'))
        ->assertDontSee(route('appearance.edit'))
        ->assertDontSee(route('admin.dashboard'));
});

test('the tenant dashboard is forbidden to users of another tenant', function () {
    $tenant = tenantOnDomain();
    actingAsTenantUser(tenantOnDomain(), Role::Admin);

    get("http://{$tenant->id}.localhost/dashboard")
        ->assertForbidden();
});

test('the tenant dashboard sends guests to the agency\'s homepage, one step before its login', function () {
    $tenant = tenantOnDomain();

    get("http://{$tenant->id}.localhost/dashboard")
        ->assertRedirect("http://{$tenant->id}.localhost");
});
