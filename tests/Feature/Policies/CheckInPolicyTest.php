<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\CheckIn;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Ask the check-in policy as the user, from within the agency.
 */
function checkInPolicyAnswer(Tenant $tenant, User $user, string $ability): Response
{
    return withinTenant($tenant, fn (): Response => Gate::forUser($user)->inspect($ability, CheckIn::class));
}

test('any of the agency\'s staff scan bookings and show stop codes; customers and outsiders do not', function (Closure $makeUser, bool $allowed) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $user = $makeUser($tenant);

    expect([checkInPolicyAnswer($tenant, $user, 'scan')->allowed(), checkInPolicyAnswer($tenant, $user, 'showStopCodes')->allowed()])
        ->toBe([$allowed, $allowed]);
})->with([
    'its admin' => [fn (Tenant $tenant) => User::factory()->role(Role::Admin)->for($tenant)->create(), true],
    'its manager' => [fn (Tenant $tenant) => User::factory()->role(Role::Manager)->for($tenant)->create(), true],
    'its staff' => [fn (Tenant $tenant) => User::factory()->role(Role::Staff)->for($tenant)->create(), true],
    'its customer' => [fn (Tenant $tenant) => User::factory()->role(Role::Customer)->for($tenant)->create(), false],
    'another agency\'s staff' => [fn () => User::factory()->role(Role::Staff)->for(tenantOnDomain(tier: PlanTier::Basic))->create(), false],
]);

test('without QR check-in in its plan, or while read-only, nobody scans', function (?PlanTier $tier, TenantStatus $status, string $message) {
    $tenant = tenantOnDomain($status, $tier);

    expect(checkInPolicyAnswer($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), 'scan')->message())->toBe($message);
})->with([
    'no plan' => [null, TenantStatus::Active, 'QR check-in is available on Basic.'],
    'suspended' => [PlanTier::Basic, TenantStatus::Suspended, 'This agency is suspended, so its records are read-only.'],
]);
