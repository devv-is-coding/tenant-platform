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
