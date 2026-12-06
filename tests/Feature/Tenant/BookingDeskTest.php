<?php

use App\Enums\AuditAction;
use App\Enums\BookingPaymentStatus;
use App\Enums\BookingQuestionType;
use App\Enums\FulfilmentStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\AuditEvent;
use App\Models\Booking;
use App\Models\BookingAnswer;
use App\Models\CheckIn;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\ValueObjects\Money;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Exception\InvalidRequestException;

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

test('staff make a card link for what is still owed, and are shown it to copy', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());
    $sent = fakeStripe([
        'POST /v1/customers' => ['id' => 'cus_new', 'object' => 'customer'],
        'POST /v1/invoices' => ['id' => 'in_new', 'object' => 'invoice', 'status' => 'draft'],
        'POST /v1/invoiceitems' => ['id' => 'ii_new', 'object' => 'invoiceitem'],
        'POST /v1/invoices/in_new/finalize' => ['id' => 'in_new', 'object' => 'invoice', 'status' => 'open', 'amount_remaining' => 59900, 'hosted_invoice_url' => 'https://invoice.stripe.com/i/in_new'],
    ]);

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->call('makePaymentLink')
        ->assertSet('payment_link', 'https://invoice.stripe.com/i/in_new')
        ->assertDispatched('modal-show', name: 'payment-link');

    expect(collect($sent->getArrayCopy())->firstWhere(0, 'POST /v1/invoiceitems')[2]['amount'])->toBe(59900);
});

test('a booking with nothing owed gets no card link, and Stripe is not asked', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());
    takeCash($tenant, $booking, '599.00', $staff);
    $sent = fakeStripe();

    $desk = bookingDesk($tenant, $staff, $booking)->call('makePaymentLink');

    expect($desk->errors()->first('booking'))->toBe('DGTE-2026-0599 takes no card payment now: it is closed, or nothing is owed.');
    expect($sent->count())->toBe(0);
});

test('without Card payments in its plan the desk offers no card link', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->assertDontSee('Card payment link')
        ->call('makePaymentLink')
        ->assertForbidden();
});

test('when Stripe refuses, the desk says so and keeps no link', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());
    fakeStripe(['POST /v1/customers' => fn (): array => throw InvalidRequestException::factory('No such customer')]);

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->call('makePaymentLink')
        ->assertSet('payment_link', '')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === 'Stripe did not make the link. Try again in a moment, or take the payment another way.');
});

test('staff have Stripe email the guest the invoice for what is still owed; it is audited and the guest told', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $booking = withinTenant($tenant, function (): Booking {
        $booking = approvedBookingOf599();
        $booking->forceFill(['stripe_customer_id' => 'cus_1', 'stripe_invoice_id' => 'in_open', 'stripe_invoice_url' => 'https://invoice.stripe.com/i/in_open'])->save();

        return $booking;
    });
    $sent = fakeStripe([
        'GET /v1/invoices/in_open' => ['id' => 'in_open', 'object' => 'invoice', 'status' => 'open', 'amount_remaining' => 59900, 'hosted_invoice_url' => 'https://invoice.stripe.com/i/in_open'],
        'POST /v1/invoices/in_open/send' => ['id' => 'in_open', 'object' => 'invoice', 'status' => 'open'],
    ]);

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->call('emailInvoice')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === "Stripe emailed the invoice to {$booking->customer_email}.");

    expect(collect($sent->getArrayCopy())->pluck(0)->all())->toBe(['GET /v1/invoices/in_open', 'POST /v1/invoices/in_open/send'])
        ->and(AuditEvent::query()->where('action', AuditAction::PaymentInvoiceEmailed)->sole()->context)->toBe(['stripe_invoice_id' => 'in_open', 'email' => $booking->customer_email])
        ->and(Notification::query()->where('notification_type', NotificationType::InvoiceSent)->sole()->only(['user_id', 'message']))
        ->toBe(['user_id' => $booking->customer_id, 'message' => "The invoice for {$booking->reference} was sent to {$booking->customer_email}."]);
});

test('without Card payments in its plan the desk offers no invoice to email', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $booking = withinTenant($tenant, fn (): Booking => approvedBookingOf599());

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->assertDontSee('Email invoice')
        ->call('emailInvoice')
        ->assertForbidden();
});

test('a booking paid through its Stripe invoice opens Stripe\'s receipt', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $booking = withinTenant($tenant, function (): Booking {
        $booking = approvedBookingOf599();
        $booking->forceFill(['stripe_invoice_id' => 'in_paid'])->save();
        Payment::factory()->viaStripe()->for($booking)->amount(Money::parse('599.00', 'PHP'))->create(['idempotency_key' => 'stripe:invoice:in_paid']);
        $booking->recomputeMoney();

        return $booking;
    });
    fakeStripe(['GET /v1/invoices/in_paid' => ['id' => 'in_paid', 'object' => 'invoice', 'status' => 'paid', 'amount_paid' => 59900, 'currency' => 'php', 'invoice_pdf' => 'https://pay.stripe.com/invoice/in_paid/pdf', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/in_paid']]);

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->assertSee('Card receipt')
        ->call('openReceipt')
        ->assertSet('receipt_url', 'https://pay.stripe.com/invoice/in_paid/pdf')
        ->assertDispatched('modal-show', name: 'card-receipt');
});

test('a booking paid in cash has no card receipt, and a Closed agency shows none', function (TenantStatus $status, bool $byCard) {
    $tenant = tenantOnDomain($status, PlanTier::Basic);
    $booking = withinTenant($tenant, function () use ($byCard): Booking {
        $booking = approvedBookingOf599();
        $booking->forceFill(['stripe_invoice_id' => 'in_paid'])->save();
        ($byCard ? Payment::factory()->viaStripe()->state(['idempotency_key' => 'stripe:invoice:in_paid']) : Payment::factory())
            ->for($booking)->amount(Money::parse('599.00', 'PHP'))->create();
        $booking->recomputeMoney();

        return $booking;
    });
    $sent = fakeStripe();

    bookingDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $booking)
        ->assertDontSee('Card receipt')
        ->call('openReceipt')
        ->assertNotFound();

    expect($sent->count())->toBe(0);
})->with([
    'paid in cash' => [TenantStatus::Active, false],
    'a Closed agency' => [TenantStatus::Closed, true],
]);

test('the booking shows what the guest answered, under the line they answered it for, but a closed agency\'s hides the answers', function (TenantStatus $status, bool $answersShown) {
    $tenant = tenantOnDomain($status, PlanTier::Basic);
    $booking = withinTenant($tenant, fn (): Booking => BookingAnswer::factory()
        ->create(['question_label' => 'Travel insurance?', 'question_type' => BookingQuestionType::YesNo, 'value' => 'yes'])
        ->line->booking);

    $desk = bookingDesk($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), $booking)
        ->assertSee('Travel insurance?');

    $answersShown ? $desk->assertSeeInOrder(['Travel insurance?', 'Yes']) : $desk->assertDontSee('Yes');
})->with([
    'an active agency' => [TenantStatus::Active, true],
    'a closed agency' => [TenantStatus::Closed, false],
]);
