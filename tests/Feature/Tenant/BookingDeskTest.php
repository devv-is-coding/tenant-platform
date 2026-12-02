<?php

use App\Enums\BookingPaymentStatus;
use App\Enums\FulfilmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\CheckIn;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\ValueObjects\Money;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Open a booking at the desk as the user, from within the agency.
 */
function bookingDesk(Tenant $tenant, User $user, Booking $booking): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.booking', ['booking' => $booking->id]);
}

/**
 * An approved, unpaid ₱599.00 booking. Call inside the agency.
 */
function approvedBookingOf599(): Booking
{
    return Booking::factory()->approved()->create(['reference' => 'DGTE-2026-0599', 'subtotal' => Money::parse('599.00', 'PHP'), 'total' => Money::parse('599.00', 'PHP')]);
}

/**
 * Record a cash payment of the amount from the open desk page.
 */
function takeAtDesk(Testable $desk, string $amount): Testable
{
    return $desk->call('openPayment')->set(['amount' => $amount, 'method' => PaymentMethod::Cash->value, 'paid_on' => today()->toDateString()])->call('recordPayment');
}

test('staff open a booking at the desk on the agency\'s domain', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/bookings/{$booking->id}")
        ->assertOk()
        ->assertSee('DGTE-2026-0599')
        ->assertSee('₱599.00');
});

test('another agency\'s booking is not found', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $elsewhere = withinTenant(tenantOnDomain(tier: PlanTier::Basic), fn (): Booking => approvedBookingOf599());
    withinTenant($tenant, fn () => Booking::query()->whereKey($elsewhere->id)->forceDelete());

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/bookings/{$elsewhere->id}")
        ->assertNotFound();
});

test('recording 400 then 199 on a 599 booking walks it from unpaid to partly paid to paid', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());
    $desk = bookingDesk($tenant, $staff, $booking);

    $walk = [$booking->fresh()?->payment_status];
    takeAtDesk($desk, '400.00')->assertHasNoErrors();
    $walk[] = $booking->fresh()?->payment_status;
    takeAtDesk($desk, '199.00')->assertHasNoErrors();
    $walk[] = $booking->fresh()?->payment_status;

    expect($walk)->toBe([BookingPaymentStatus::Unpaid, BookingPaymentStatus::PartiallyPaid, BookingPaymentStatus::Paid])
        ->and(Payment::query()->pluck('recorded_by')->unique()->all())->toBe([$staff->id])
        ->and($booking->fresh()?->balance()->minor)->toBe(0);
});

test('more than is owed is refused with the balance, and nothing is recorded', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());

    takeAtDesk(bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking), '600.00')
        ->assertHasErrors(['amount' => 'The amount is more than the ₱599.00 still owed.']);

    expect(Payment::query()->count())->toBe(0);
});

test('staff check a guest in by hand, then mark the booking completed', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());

    $desk = bookingDesk($tenant, $staff, $booking)->call('markFulfilment', 'checkIn')->assertHasNoErrors();
    $checkedIn = [$booking->fresh()?->fulfilment_status, CheckIn::query()->sole()->recorded_by];

    $desk->call('markFulfilment', 'checkIn')->assertHasErrors(['booking' => 'DGTE-2026-0599 is already checked in.']);
    $desk->call('markFulfilment', 'completed')->assertHasNoErrors();

    expect($checkedIn)->toBe([FulfilmentStatus::CheckedIn, $staff->id])
        ->and($booking->fresh()?->fulfilment_status)->toBe(FulfilmentStatus::Completed);
});

test('without Bookings in its plan staff cannot take a payment, but can still mark a no-show', function () {
    $tenant = tenantOnDomain(tier: null);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->assertDontSee('Record payment')
        ->call('markFulfilment', 'noShow')
        ->assertHasNoErrors()
        ->call('openPayment')
        ->assertForbidden();

    expect($booking->fresh()?->fulfilment_status)->toBe(FulfilmentStatus::NoShow);
});
