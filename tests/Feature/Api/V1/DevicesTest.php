<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\User;

test('the customer sees the devices they are signed in on, this one marked, never anyone else\'s', function () {
    $agency = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($agency)->create();
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;
    $customer->createToken('iPad', ['agency:'.$agency->id]);
    User::factory()->role(Role::Customer)->for($agency)->create()->createToken('Someone else', ['agency:'.$agency->id]);

    $devices = callApi($agency, 'GET', 'auth/sessions', token: $token)->assertOk()->json('data');

    expect(collect($devices)->pluck('current', 'device')->all())->toBe(['Pixel 8' => true, 'iPad' => false]);
});

test('the device list comes a page at a time in the API\'s list shape', function () {
    $agency = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($agency)->create();
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;
    $customer->createToken('iPad', ['agency:'.$agency->id]);
    $customer->createToken('Galaxy Tab', ['agency:'.$agency->id]);

    $page = callApi($agency, 'GET', 'auth/sessions?per_page=2', token: $token)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('links.prev', null)
        ->assertJsonMissingPath('meta.links');

    expect($page->json('links.next'))->toContain('page=2');
    callApi($agency, 'GET', 'auth/sessions', token: $token)->assertJsonPath('meta.per_page', 20);
    callApi($agency, 'GET', 'auth/sessions?per_page=2&page=2', token: $token)->assertOk()->assertJsonCount(1, 'data');
});

test('a page size the API does not allow is refused', function (string $query) {
    $agency = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($agency)->create();
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;

    callApi($agency, 'GET', "auth/sessions?{$query}", token: $token)->assertUnprocessable()->assertJsonValidationErrors(explode('=', $query)[0]);
})->with([
    'more than 100 a page' => 'per_page=101',
    'none a page' => 'per_page=0',
    'page 0' => 'page=0',
]);

test('signing out everywhere else keeps only this device signed in', function () {
    $agency = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($agency)->create();
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;
    $ipad = $customer->createToken('iPad', ['agency:'.$agency->id])->plainTextToken;

    callApi($agency, 'POST', 'auth/logout-all', token: $token)->assertOk()->assertJsonPath('data.signed_out', 1);

    callApi($agency, 'GET', 'me', token: $ipad)->assertUnauthorized();
    callApi($agency, 'GET', 'auth/sessions', token: $token)->assertOk()->assertJsonCount(1, 'data');
    tenancy()->initialize($agency);
    expect(AuditEvent::query()->where('action', AuditAction::AuthLogout)->value('context'))
        ->toBe(['scope' => 'other_devices', 'signed_out' => 1]);
});
