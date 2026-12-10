<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

test('staff get a firestore token as themselves, carrying their agency and role', function (Role $role, string $claim) {
    $firebase = fakeFirebase();
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $member = User::factory()->role($role)->for($tenant)->create();

    actingAs($member)->getJson("http://{$tenant->id}.localhost/chat/token")
        ->assertOk()
        ->assertExactJson(['token' => "custom-token-for-staff:{$member->id}"]);

    expect($firebase->customTokens)->toBe([['uid' => "staff:{$member->id}", 'claims' => ['tenant' => $tenant->id, 'role' => $claim]]]);
})->with([
    'admin' => [Role::Admin, 'admin'],
    'staff' => [Role::Staff, 'staff'],
]);

test('a guest gets no firestore token', function () {
    $firebase = fakeFirebase();
    $tenant = tenantOnDomain();

    getJson("http://{$tenant->id}.localhost/chat/token")->assertUnauthorized();

    expect($firebase->customTokens)->toBe([]);
});
