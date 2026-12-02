<?php

use App\Actions\Customers\ReleaseCustomerTransferAction;
use App\Enums\AuditAction;
use App\Enums\CustomerTransferStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\AuditEvent;
use App\Models\Booking;
use App\Models\CustomerTransfer;
use App\Models\PersonalAccessToken;
use App\Models\PlatformAuditEvent;
use App\Models\Refund;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\CustomerTransferDecided;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Notification::fake();
});

/**
 * A pending request from Maria Santos, a customer of the leaving agency, to
 * move to the joining one.
 */
function pendingTransfer(Tenant $leaving, Tenant $joining): CustomerTransfer
{
    $customer = User::factory()->role(Role::Customer)->for($leaving)->create(['first_name' => 'Maria', 'middle_name' => null, 'last_name' => 'Santos']);

    return CustomerTransfer::factory()->create(['user_id' => $customer->id, 'from_tenant_id' => $leaving->id, 'to_tenant_id' => $joining->id]);
}

/**
 * An API token the customer holds, as the agency's app would.
 */
function tokenFor(User $customer): PersonalAccessToken
{
    return PersonalAccessToken::query()->forceCreate([
        'tokenable_type' => $customer->getMorphClass(),
        'tokenable_id' => $customer->id,
        'name' => 'Maria\'s phone',
        'token' => hash('sha256', fake()->uuid()),
        'abilities' => ['*'],
    ]);
}

/**
 * The validation messages the call failed with, under the given key.
 *
 * @return list<string>
 */
function transferErrors(Closure $call, string $key = 'transfer'): array
{
    try {
        $call();
    } catch (ValidationException $refused) {
        return $refused->errors()[$key] ?? [];
    }

    return [];
}

test('a manager releases a customer: the account moves, every token dies, both logs record it and the customer is emailed', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $joining = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = pendingTransfer($leaving, $joining);
    $customer = $transfer->customer()->firstOrFail();
    tokenFor($customer);
    tokenFor($customer);
    $manager = User::factory()->role(Role::Manager)->for($leaving)->create();

    withinTenant($leaving, fn (): CustomerTransfer => app(ReleaseCustomerTransferAction::class)->release($manager, $transfer));

    expect($customer->fresh()?->tenant_id)->toBe($joining->id)
        ->and(PersonalAccessToken::query()->where('tokenable_id', $customer->id)->count())->toBe(0)
        ->and($transfer->fresh()?->only(['status', 'pending_for_user_id', 'decided_by']))->toBe(['status' => CustomerTransferStatus::Released, 'pending_for_user_id' => null, 'decided_by' => $manager->id])
        ->and(PlatformAuditEvent::query()->where('action', AuditAction::CustomerTransferReleased)->sole()->only(['tenant_id', 'actor_id']))->toBe(['tenant_id' => $leaving->id, 'actor_id' => $manager->id])
        ->and(withinTenant($leaving, fn (): ?string => AuditEvent::query()->where('action', AuditAction::CustomerTransferReleased)->sole()->description))->toBe('Maria Santos released to '.$joining->name.'.');

    Notification::assertSentTo($customer, CustomerTransferDecided::class, fn (CustomerTransferDecided $sent): bool => $sent->transfer->status === CustomerTransferStatus::Released);
});

test('release is refused while the customer still has business open with the agency', function (Closure $open, string $message) {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = pendingTransfer($leaving, tenantOnDomain());
    $customer = $transfer->customer()->firstOrFail();
    withinTenant($leaving, fn () => $open($customer));
    $manager = User::factory()->role(Role::Manager)->for($leaving)->create();

    $errors = transferErrors(fn () => withinTenant($leaving, fn (): CustomerTransfer => app(ReleaseCustomerTransferAction::class)->release($manager, $transfer)));

    expect($errors)->toBe(["Maria Santos cannot leave yet. {$message}"])
        ->and($customer->fresh()?->tenant_id)->toBe($leaving->id)
        ->and($transfer->fresh()?->status)->toBe(CustomerTransferStatus::Pending);
    Notification::assertNothingSent();
})->with([
    'a booking waiting for approval' => [
        fn (User $customer) => Booking::factory()->create(['customer_id' => $customer->id, 'reference' => 'DGTE-2026-0007']),
        'DGTE-2026-0007 is waiting for approval.',
    ],
    'an approved trip not over yet' => [
        fn (User $customer) => Booking::factory()->approved()->paid()->create(['customer_id' => $customer->id, 'reference' => 'DGTE-2026-0007']),
        'DGTE-2026-0007 is booked and its trip is not over.',
    ],
    'a balance still owed on a finished trip' => [
        fn (User $customer) => Booking::factory()->approved()->completed()->create(['customer_id' => $customer->id, 'reference' => 'DGTE-2026-0007']),
        'DGTE-2026-0007 has ₱499.00 still to pay.',
    ],
    'a refund not paid out yet' => [
        fn (User $customer) => Refund::factory()->for(Booking::factory()->approved()->paid()->completed()->state(['customer_id' => $customer->id, 'reference' => 'DGTE-2026-0007']))->create(),
        'A refund of ₱100.00 on DGTE-2026-0007 is not paid out yet.',
    ],
]);

test('finished business does not hold a customer back, and their history stays with the agency they left', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = pendingTransfer($leaving, tenantOnDomain());
    $customer = $transfer->customer()->firstOrFail();
    withinTenant($leaving, function () use ($customer): void {
        Booking::factory()->approved()->paid()->completed()->create(['customer_id' => $customer->id, 'reference' => 'DGTE-2026-0001']);
        Booking::factory()->cancelled()->create(['customer_id' => $customer->id, 'reference' => 'DGTE-2026-0002']);
    });

    withinTenant($leaving, fn (): CustomerTransfer => app(ReleaseCustomerTransferAction::class)->release(User::factory()->role(Role::Admin)->for($leaving)->create(), $transfer));

    expect($customer->fresh()?->tenant_id)->not->toBe($leaving->id)
        ->and(withinTenant($leaving, fn (): array => Booking::query()->where('customer_id', $customer->id)->orderBy('reference')->pluck('reference')->all()))->toBe(['DGTE-2026-0001', 'DGTE-2026-0002']);
});

test('declining needs a reason, then keeps the customer, is audited and is emailed', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = pendingTransfer($leaving, tenantOnDomain());
    $customer = $transfer->customer()->firstOrFail();
    $manager = User::factory()->role(Role::Manager)->for($leaving)->create();
    $action = app(ReleaseCustomerTransferAction::class);

    expect(transferErrors(fn () => withinTenant($leaving, fn (): CustomerTransfer => $action->decline($manager, $transfer, ['decline_reason' => ' '])), 'decline_reason'))
        ->toBe(['Tell the customer why they cannot move yet.']);

    withinTenant($leaving, fn (): CustomerTransfer => $action->decline($manager, $transfer, ['decline_reason' => 'Your Kyoto trip next month is still on.']));

    expect($transfer->fresh()?->only(['status', 'decline_reason', 'pending_for_user_id']))->toBe(['status' => CustomerTransferStatus::Declined, 'decline_reason' => 'Your Kyoto trip next month is still on.', 'pending_for_user_id' => null])
        ->and($customer->fresh()?->tenant_id)->toBe($leaving->id)
        ->and(withinTenant($leaving, fn (): int => AuditEvent::query()->where('action', AuditAction::CustomerTransferDeclined)->count()))->toBe(1);
    Notification::assertSentTo($customer, CustomerTransferDecided::class, fn (CustomerTransferDecided $sent): bool => $sent->transfer->status === CustomerTransferStatus::Declined);
});

test('a request already decided cannot be decided again', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = pendingTransfer($leaving, tenantOnDomain());
    $manager = User::factory()->role(Role::Manager)->for($leaving)->create();
    $action = app(ReleaseCustomerTransferAction::class);
    withinTenant($leaving, fn (): CustomerTransfer => $action->decline($manager, $transfer, ['decline_reason' => 'Trip still on.']));

    expect(transferErrors(fn () => withinTenant($leaving, fn (): CustomerTransfer => $action->release($manager, $transfer))))
        ->toBe(['This request has already been decided.']);
});

test('staff cannot release a customer', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = pendingTransfer($leaving, tenantOnDomain());

    expect(fn () => withinTenant($leaving, fn (): CustomerTransfer => app(ReleaseCustomerTransferAction::class)->release(User::factory()->role(Role::Staff)->for($leaving)->create(), $transfer)))
        ->toThrow(AuthorizationException::class);

    expect($transfer->customer()->firstOrFail()->tenant_id)->toBe($leaving->id);
});

test('a super admin releases a closed agency\'s customer, recorded centrally and in the agency\'s own log', function () {
    $closed = tenantOnDomain(TenantStatus::Closed);
    $joining = tenantOnDomain();
    $transfer = pendingTransfer($closed, $joining);
    $superAdmin = User::factory()->superAdmin()->create();

    app(ReleaseCustomerTransferAction::class)->release($superAdmin, $transfer);

    expect($transfer->customer()->firstOrFail()->tenant_id)->toBe($joining->id)
        ->and(PlatformAuditEvent::query()->where('action', AuditAction::CustomerTransferReleased)->sole()->actor_id)->toBe($superAdmin->id)
        ->and(withinTenant($closed, fn (): ?int => AuditEvent::query()->where('action', AuditAction::TenantCustomerReleased)->sole()->actor_id))->toBe($superAdmin->id);
});

test('a super admin cannot release the customer of an agency that is not closed', function () {
    $active = tenantOnDomain();
    $transfer = pendingTransfer($active, tenantOnDomain());

    expect(fn () => app(ReleaseCustomerTransferAction::class)->release(User::factory()->superAdmin()->create(), $transfer))
        ->toThrow(AuthorizationException::class);

    expect($transfer->fresh()?->status)->toBe(CustomerTransferStatus::Pending);
});
