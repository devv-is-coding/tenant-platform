<?php

use App\Enums\PlanFeature;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Http\Middleware\EnsureTenantHasFeature;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\getJson;
use function Pest\Laravel\options;
use function Pest\Laravel\postJson;

beforeEach(function () {
    // Probes on the customer API's own stack; the real routes come with the
    // endpoints that need them.
    Route::middleware(['tenant-api', 'auth:sanctum', 'customer', 'throttle:api'])->prefix('api/v1')->group(function () {
        Route::get('probe', fn () => ['data' => 'ok']);
        Route::post('probe', fn () => ['data' => 'saved']);
        Route::get('reviews-probe', fn () => ['data' => 'reviews'])->middleware(EnsureTenantHasFeature::using(PlanFeature::Reviews));
    });
});

/**
 * Call the probe on the agency's domain with a real bearer token, as the app
 * does: tenancy and the guards are reset first, as at the start of a request.
 */
function callProbeOn(Tenant $tenant, ?string $token = null, string $method = 'GET'): TestResponse
{
    tenancy()->end();
    app('auth')->forgetGuards();
    $headers = $token === null ? [] : ['Authorization' => "Bearer {$token}"];
    $url = "http://{$tenant->id}.localhost/api/v1/probe";

    return $method === 'GET' ? getJson($url, $headers) : postJson($url, [], $headers);
}

/**
 * A token for the user, bound to the agency it was issued on.
 */
function tokenOn(Tenant $tenant, User $user): string
{
    return $user->createToken('Pixel 8', ['agency:'.$tenant->id])->plainTextToken;
}

test('a guest is refused with a stable error', function () {
    callProbeOn(tenantOnDomain())
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');
});

test('a customer of the agency, with a token issued on it, gets through', function () {
    $tenant = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();

    callProbeOn($tenant, tokenOn($tenant, $customer))->assertOk()->assertExactJson(['data' => 'ok']);
});

test('a token never works on another agency\'s domain', function () {
    $dumaguete = tenantOnDomain();
    $tanjay = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($dumaguete)->create();

    callProbeOn($tanjay, tokenOn($dumaguete, $customer))
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');
});

test('a token issued before the customer moved to another agency stops working', function () {
    $dumaguete = tenantOnDomain();
    $tanjay = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($dumaguete)->create();
    $oldToken = tokenOn($dumaguete, $customer);
    $customer->forceFill(['tenant_id' => $tanjay->id])->save();

    callProbeOn($dumaguete, $oldToken)->assertUnauthorized();
    callProbeOn($tanjay, $oldToken)->assertUnauthorized();
});

test('agency staff and the super admin cannot use the customer API', function (Role $role) {
    $tenant = tenantOnDomain();
    $user = $role === Role::SuperAdmin
        ? User::factory()->superAdmin()->create()
        : User::factory()->role($role)->for($tenant)->create();

    callProbeOn($tenant, tokenOn($tenant, $user))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'not_a_customer');
})->with([Role::Admin, Role::Manager, Role::Staff, Role::SuperAdmin]);

test('an inactive customer is refused', function () {
    $tenant = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->inactive()->create();

    callProbeOn($tenant, tokenOn($tenant, $customer))
        ->assertForbidden()
        ->assertJsonPath('error.code', 'account_inactive');
});

test('the customer API does not exist on the platform\'s own domain', function () {
    getJson('http://localhost/api/v1/probe')->assertNotFound();
});

test('a suspended agency\'s app can read but not write', function () {
    $tenant = tenantOnDomain(TenantStatus::Suspended);
    $token = tokenOn($tenant, User::factory()->role(Role::Customer)->for($tenant)->create());

    callProbeOn($tenant, $token)->assertOk();
    callProbeOn($tenant, $token, 'POST')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'agency_read_only')
        ->assertJsonPath('error.message', TenantStatus::Suspended->readOnlyNotice());
});

test('a feature outside the agency\'s plan is refused in the shared error shape', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    asCustomer($tenant);

    getJson("http://{$tenant->id}.localhost/api/v1/reviews-probe")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'feature_not_in_plan')
        ->assertJsonPath('error.feature', 'reviews');
});

test('a customer making too many requests is slowed down', function () {
    $tenant = tenantOnDomain();
    $token = tokenOn($tenant, User::factory()->role(Role::Customer)->for($tenant)->create());

    foreach (range(1, 60) as $request) {
        callProbeOn($tenant, $token)->assertOk();
    }

    callProbeOn($tenant, $token)
        ->assertTooManyRequests()
        ->assertJsonPath('error.code', 'too_many_requests');
});

test('a browser remembers its permission check for the app key header for a day', function () {
    $agency = tenantOnDomain();

    options("http://{$agency->id}.localhost/api/v1/app-config", [], [
        'Origin' => 'https://landing.example',
        'Access-Control-Request-Method' => 'GET',
        'Access-Control-Request-Headers' => 'x-app-key',
    ])->assertNoContent()->assertHeader('Access-Control-Max-Age', '86400');
});
