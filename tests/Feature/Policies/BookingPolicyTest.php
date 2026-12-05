<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Booking;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Ask the booking policy as the user, from within the agency, about a new
 * pending booking (or the Booking class for viewAny and createAtDesk).
 */
function bookingPolicyAnswer(Tenant $tenant, User $user, string $ability): Response
{
    return withinTenant($tenant, fn (): Response => Gate::forUser($user)->inspect(
        $ability,
        in_array($ability, ['viewAny', 'createAtDesk'], true) ? Booking::class : Booking::factory()->create(),
    ));
}

test('all the agency\'s staff see its bookings, take payments and mark whether the guest came, but only managers and the admin decide or cancel them', function (Closure $makeUser, bool $isStaff, bool $decides) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $user = $makeUser($tenant);

    expect([
        'viewAny' => bookingPolicyAnswer($tenant, $user, 'viewAny')->allowed(),
        'view' => bookingPolicyAnswer($tenant, $user, 'view')->allowed(),
        'createAtDesk' => bookingPolicyAnswer($tenant, $user, 'createAtDesk')->allowed(),
        'recordPayment' => bookingPolicyAnswer($tenant, $user, 'recordPayment')->allowed(),
        'markFulfilment' => bookingPolicyAnswer($tenant, $user, 'markFulfilment')->allowed(),
        'decide' => bookingPolicyAnswer($tenant, $user, 'decide')->allowed(),
        'cancel' => bookingPolicyAnswer($tenant, $user, 'cancel')->allowed(),
    ])->toBe(['viewAny' => $isStaff, 'view' => $isStaff, 'createAtDesk' => $isStaff, 'recordPayment' => $isStaff, 'markFulfilment' => $isStaff, 'decide' => $decides, 'cancel' => $decides]);
})->with([
    'its admin' => [fn (Tenant $tenant) => User::factory()->role(Role::Admin)->for($tenant)->create(), true, true],
    'its manager' => [fn (Tenant $tenant) => User::factory()->role(Role::Manager)->for($tenant)->create(), true, true],
    'its staff' => [fn (Tenant $tenant) => User::factory()->role(Role::Staff)->for($tenant)->create(), true, false],
    'its customer' => [fn (Tenant $tenant) => User::factory()->role(Role::Customer)->for($tenant)->create(), false, false],
    'another agency\'s manager' => [fn () => User::factory()->role(Role::Manager)->for(tenantOnDomain(tier: PlanTier::Basic))->create(), false, false],
    'a super admin' => [fn () => User::factory()->superAdmin()->create(), false, false],
]);

test('without Bookings in its plan the agency cannot approve or reject, but can still cancel to release a hold', function () {
    $tenant = tenantOnDomain(tier: null);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();

    $decide = bookingPolicyAnswer($tenant, $manager, 'decide');

    expect($decide->allowed())->toBeFalse()
        ->and($decide->message())->toBe('Bookings desk is available on Basic.')
        ->and(bookingPolicyAnswer($tenant, $manager, 'cancel')->allowed())->toBeTrue()
        ->and(bookingPolicyAnswer($tenant, $manager, 'viewAny')->allowed())->toBeTrue();
});

test('a read-only agency\'s manager sees its bookings but can neither decide nor cancel them', function () {
    $tenant = tenantOnDomain(TenantStatus::Suspended, PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();

    expect(bookingPolicyAnswer($tenant, $manager, 'viewAny')->allowed())->toBeTrue()
        ->and(bookingPolicyAnswer($tenant, $manager, 'decide')->allowed())->toBeFalse()
        ->and(bookingPolicyAnswer($tenant, $manager, 'cancel')->message())->toBe('This agency is suspended, so its records are read-only.');
});

test('without Bookings in its plan staff cannot take a payment, but can still mark whether the guest came', function () {
    $tenant = tenantOnDomain(tier: null);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    $payment = bookingPolicyAnswer($tenant, $staff, 'recordPayment');

    expect($payment->allowed())->toBeFalse()
        ->and($payment->message())->toBe('Bookings desk is available on Basic.')
        ->and(bookingPolicyAnswer($tenant, $staff, 'markFulfilment')->allowed())->toBeTrue();
});

test('without Bookings in its plan staff cannot book for a walk-in guest', function () {
    $tenant = tenantOnDomain(tier: null);

    $answer = bookingPolicyAnswer($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), 'createAtDesk');

    expect($answer->message())->toBe('Bookings desk is available on Basic.');
});

test('a card payment link needs Card payments in the agency\'s plan, and is for its staff only', function (PlanTier $tier, Role $role, bool $allowed) {
    $tenant = tenantOnDomain(tier: $tier);

    $answer = bookingPolicyAnswer($tenant, User::factory()->role($role)->for($tenant)->create(), 'sendPaymentLink');

    expect($answer->allowed())->toBe($allowed);
})->with([
    'staff on Advanced' => [PlanTier::Advanced, Role::Staff, true],
    'staff on Basic' => [PlanTier::Basic, Role::Staff, false],
    'a customer on Advanced' => [PlanTier::Advanced, Role::Customer, false],
]);
