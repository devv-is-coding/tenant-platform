<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Ask the transfer policy as the user, from within the agency, about a
 * customer's request to move from one agency to another.
 */
function transferPolicyAnswer(Tenant $within, User $user, string $ability, CustomerTransfer $transfer): Response
{
    return withinTenant($within, fn (): Response => Gate::forUser($user)->inspect(
        $ability,
        $ability === 'viewAny' ? CustomerTransfer::class : $transfer,
    ));
}

test('only the managers and admin of the agency a customer is leaving decide the request', function (Closure $makeUser, bool $decides) {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $joining = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => $joining->id]);
    [$user, $within] = $makeUser($leaving, $joining);

    expect([
        'viewAny' => transferPolicyAnswer($within, $user, 'viewAny', $transfer)->allowed(),
        'decide' => transferPolicyAnswer($within, $user, 'decide', $transfer)->allowed(),
    ])->toBe(['viewAny' => $decides, 'decide' => $decides]);
})->with([
    'its admin' => [fn (Tenant $leaving) => [User::factory()->role(Role::Admin)->for($leaving)->create(), $leaving], true],
    'its manager' => [fn (Tenant $leaving) => [User::factory()->role(Role::Manager)->for($leaving)->create(), $leaving], true],
    'its staff' => [fn (Tenant $leaving) => [User::factory()->role(Role::Staff)->for($leaving)->create(), $leaving], false],
    'its customer' => [fn (Tenant $leaving) => [User::factory()->role(Role::Customer)->for($leaving)->create(), $leaving], false],
]);

test('the agency the customer is joining cannot decide the request, though its managers see their own queue', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $joining = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => $joining->id]);
    $theirManager = User::factory()->role(Role::Manager)->for($joining)->create();

    expect(transferPolicyAnswer($joining, $theirManager, 'decide', $transfer)->allowed())->toBeFalse()
        ->and(transferPolicyAnswer($joining, $theirManager, 'viewAny', $transfer)->allowed())->toBeTrue();
});

test('an agency with no plan still decides its customers\' requests to leave', function () {
    $leaving = tenantOnDomain(tier: null);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => tenantOnDomain()->id]);

    expect(transferPolicyAnswer($leaving, User::factory()->role(Role::Manager)->for($leaving)->create(), 'decide', $transfer)->allowed())->toBeTrue();
});

test('a read-only agency\'s manager sees the requests but cannot decide them', function () {
    $leaving = tenantOnDomain(TenantStatus::Suspended, PlanTier::Basic);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => tenantOnDomain()->id]);
    $manager = User::factory()->role(Role::Manager)->for($leaving)->create();

    expect(transferPolicyAnswer($leaving, $manager, 'viewAny', $transfer)->allowed())->toBeTrue()
        ->and(transferPolicyAnswer($leaving, $manager, 'decide', $transfer)->message())->toBe('This agency is suspended, so its records are read-only.');
});
