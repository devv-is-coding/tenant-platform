<?php

use App\Enums\AuditAction;
use App\Enums\BookingPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PlanTier;
use App\Enums\RefundStatus;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\AuditEvent;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Tenant;
use App\Models\User;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Exception\ApiConnectionException;

use function Pest\Laravel\actingAs;

/**
 * Open the agency's payments page as the user, from within the agency.
 */
function agencyPayments(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.payments');
}

/**
 * A booking of the decimal total with an open Stripe invoice for what it
 * owes. Call inside the agency.
 */
function bookingWithStripeInvoice(string $invoiceId, string $total = '1000.00', string $reference = 'DGTE-2026-0002'): Booking
{
    return Booking::factory()->approved()->create([
        'reference' => $reference,
        'total' => Money::parse($total, 'PHP'),
        'stripe_invoice_id' => $invoiceId,
        'stripe_invoice_url' => "https://invoice.stripe.com/i/{$invoiceId}",
    ]);
}

/**
 * Stripe's answer for one of the agency's invoices, paid for the amount in
 * minor units, or still open.
 *
 * @return array<string, mixed>
 */
function stripeInvoice(string $id, ?int $paidMinor = null): array
{
    return [
        'id' => $id,
        'object' => 'invoice',
        'status' => $paidMinor === null ? 'open' : 'paid',
        'amount_paid' => $paidMinor ?? 0,
        'currency' => 'php',
        'status_transitions' => ['paid_at' => $paidMinor === null ? null : 1_764_806_400],
        'invoice_pdf' => null,
        'hosted_invoice_url' => "https://invoice.stripe.com/i/{$id}",
    ];
}

test('a manager opens the payments page on the agency\'s domain; staff are refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    actingAs(User::factory()->role(Role::Manager)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/payments")
        ->assertOk()
        ->assertSee('Every payment');

    tenancy()->end();

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/payments")
        ->assertForbidden();
});

test('the totals count money received and refunded, and what live bookings still owe', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    tenancy()->initialize($tenant);
    $partlyPaid = Booking::factory()->approved()->create(['total' => Money::parse('1000.00', 'PHP')]);
    Payment::factory()->for($partlyPaid)->amount(Money::parse('400.00', 'PHP'))->create();
    $partlyPaid->recomputeMoney();
    $refunded = Booking::factory()->approved()->create(['total' => Money::parse('500.00', 'PHP')]);
    $card = Payment::factory()->viaStripe()->for($refunded)->amount(Money::parse('500.00', 'PHP'))->create();
    Refund::factory()->for($refunded)->for($card)->create(['amount' => Money::parse('200.00', 'PHP'), 'status' => RefundStatus::Processed]);
    $refunded->recomputeMoney();
    Booking::factory()->create(['total' => Money::parse('300.00', 'PHP')])->forceFill(['approval_status' => 2])->save();

    agencyPayments($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->assertSeeInOrder(['Received', '₱900.00', 'Refunded', '₱200.00', 'Still owed', '₱600.00'])
        ->assertSeeHtml('data-test="live-'.BookingPaymentStatus::PartiallyPaid->value.'">1<')
        ->assertSeeHtml('data-test="live-'.BookingPaymentStatus::PartiallyRefunded->value.'">1<')
        ->assertSeeHtml('data-test="live-'.BookingPaymentStatus::Unpaid->value.'">0<');
});

test('payments are listed newest first, and filter by method and by booking reference', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    tenancy()->initialize($tenant);
    $first = Booking::factory()->approved()->create(['reference' => 'DGTE-2026-0001']);
    $second = Booking::factory()->approved()->create(['reference' => 'DGTE-2026-0002']);
    Payment::factory()->for($first)->create(['reference' => 'DGTE-2026-0001-P1', 'paid_at' => now()->subDays(2)]);
    Payment::factory()->viaStripe()->for($second)->create(['reference' => 'DGTE-2026-0002-P1', 'paid_at' => now()->subDay()]);

    agencyPayments($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->assertSeeInOrder(['DGTE-2026-0002-P1', 'DGTE-2026-0001-P1'])
        ->set('method', (string) PaymentMethod::Cash->value)
        ->assertSee('DGTE-2026-0001-P1')
        ->assertDontSee('DGTE-2026-0002-P1')
        ->set('method', '')
        ->set('search', 'DGTE-2026-0002')
        ->assertSee('DGTE-2026-0002-P1')
        ->assertDontSee('DGTE-2026-0001-P1');
});

test('a Closed agency\'s payments page hides customers and money', function () {
    $tenant = tenantOnDomain(status: TenantStatus::Closed, tier: PlanTier::Basic);
    tenancy()->initialize($tenant);
    $booking = Booking::factory()->approved()->create(['customer_name' => 'Maria Santos', 'total' => Money::parse('1000.00', 'PHP')]);
    Payment::factory()->for($booking)->amount(Money::parse('400.00', 'PHP'))->create();
    $booking->recomputeMoney();

    agencyPayments($tenant, User::factory()->role(Role::Admin)->for($tenant)->create())
        ->assertSee($booking->reference)
        ->assertDontSee('Maria Santos')
        ->assertDontSee('₱400.00')
        ->assertDontSee('Check Stripe for missing payments');
});

test('the sync records a card payment Stripe took whose webhook never came, once, and leaves open invoices alone', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $paid = bookingWithStripeInvoice('in_paid');
    $open = bookingWithStripeInvoice('in_open', reference: 'DGTE-2026-0003');
    $sent = fakeStripe([
        'GET /v1/invoices/in_paid' => stripeInvoice('in_paid', 100000),
        'GET /v1/invoices/in_open' => stripeInvoice('in_open'),
        ...invoicePaidThrough('pi_paid'),
    ]);

    agencyPayments($tenant, $manager)
        ->call('syncWithStripe')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === 'Checked 2 Stripe invoices: 1 payment recorded.');

    $payment = Payment::query()->sole();

    expect($payment->only(['booking_id', 'amount_minor', 'method', 'idempotency_key', 'stripe_payment_intent_id']))->toBe([
        'booking_id' => $paid->id,
        'amount_minor' => 100000,
        'method' => PaymentMethod::Stripe,
        'idempotency_key' => 'stripe:invoice:in_paid',
        'stripe_payment_intent_id' => 'pi_paid',
    ])
        ->and($paid->fresh()?->payment_status)->toBe(BookingPaymentStatus::Paid)
        ->and($open->fresh()?->payment_status)->toBe(BookingPaymentStatus::Unpaid)
        ->and(AuditEvent::query()->where('action', AuditAction::PaymentReceived)->count())->toBe(1);

    $sent->exchangeArray([]);

    agencyPayments($tenant, $manager)->call('syncWithStripe');

    expect(collect($sent->getArrayCopy())->pluck(0)->all())->toBe(['GET /v1/invoices/in_open'])
        ->and(Payment::query()->count())->toBe(1);
});

test('the sync does not ask Stripe about an invoice the webhook already recorded', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    tenancy()->initialize($tenant);
    $booking = bookingWithStripeInvoice('in_part', total: '1000.00');
    Payment::factory()->viaStripe()->for($booking)->amount(Money::parse('600.00', 'PHP'))->create(['idempotency_key' => 'stripe:invoice:in_part']);
    $booking->recomputeMoney();
    $sent = fakeStripe();

    agencyPayments($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->call('syncWithStripe')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === 'No card payment link is waiting on Stripe. Nothing is missing.');

    expect($sent->getArrayCopy())->toBe([]);
});

test('an invoice Stripe cannot answer for is counted as failed, and the others are still recorded', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    tenancy()->initialize($tenant);
    bookingWithStripeInvoice('in_down');
    bookingWithStripeInvoice('in_paid', reference: 'DGTE-2026-0003');
    $unreachable = ApiConnectionException::factory('Stripe is unreachable.');
    fakeStripe([
        'GET /v1/invoices/in_down' => fn (): array => throw $unreachable,
        'GET /v1/invoices/in_paid' => stripeInvoice('in_paid', 100000),
        ...invoicePaidThrough('pi_paid'),
    ]);
    Exceptions::fake();

    agencyPayments($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->call('syncWithStripe')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show'
            && $params['slots']['text'] === 'Checked 2 Stripe invoices: 1 payment recorded. Stripe could not answer for 1; try again in a moment.'
            && $params['dataset']['variant'] === 'warning');

    Exceptions::assertReported(fn (ApiConnectionException $reported): bool => $reported === $unreachable);

    expect(Payment::query()->sole()->idempotency_key)->toBe('stripe:invoice:in_paid');
});

test('the sync works on any plan but is refused while the agency is read-only', function () {
    $active = tenantOnDomain();
    $manager = User::factory()->role(Role::Manager)->for($active)->create();
    tenancy()->initialize($active);
    fakeStripe();

    agencyPayments($active, $manager)->call('syncWithStripe')->assertOk();

    tenancy()->end();
    $paused = tenantOnDomain(status: TenantStatus::Paused, tier: PlanTier::Basic);

    agencyPayments($paused, User::factory()->role(Role::Manager)->for($paused)->create())
        ->call('syncWithStripe')
        ->assertForbidden();
});
