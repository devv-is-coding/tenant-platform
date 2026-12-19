<?php

use App\Enums\PlanTier;
use App\Models\Tenant;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\json;

/**
 * Call the agency's API with the app key given, or none.
 */
function callApiWithKey(Tenant $agency, ?string $key, string $method = 'GET', string $path = 'app-config'): TestResponse
{
    return json($method, "http://{$agency->id}.localhost/api/v1/{$path}", [], $key === null ? [] : ['X-App-Key' => $key]);
}

test('the api is open to any caller while no key is configured', function () {
    config(['services.customer_api.key' => '']);

    callApiWithKey(tenantOnDomain(tier: PlanTier::Basic), null)->assertOk();
});

test('a caller without the right key is refused, on public and sign-in endpoints alike', function (?string $key, string $method, string $path) {
    config(['services.customer_api.key' => 'the-key']);

    callApiWithKey(tenantOnDomain(tier: PlanTier::Basic), $key, $method, $path)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'invalid_app_key');
})->with([
    'no key' => [null],
    'wrong key' => ['not-the-key'],
])->with([
    'catalog' => ['GET', 'listings'],
    'sign-in' => ['POST', 'auth/login'],
    'signed-in endpoint' => ['GET', 'me'],
]);

test('a caller with the key gets through, and still has to sign in where that is asked', function () {
    config(['services.customer_api.key' => 'the-key']);
    $agency = tenantOnDomain(tier: PlanTier::Basic);

    callApiWithKey($agency, 'the-key', path: 'listings')->assertOk();
    callApiWithKey($agency, 'the-key', path: 'me')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');
});
