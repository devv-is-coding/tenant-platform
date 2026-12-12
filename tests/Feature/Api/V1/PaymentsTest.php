<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\User;
use App\ValueObjects\Money;
use Stripe\Exception\ApiConnectionException;

/**
 * Stripe's answers for a balance invoice of the given amount, in_app.
 *
 * @return array<string, array<string, mixed>>
 */
function appBalanceInvoice(int $amountMinor): array
{
    return [
        'POST /v1/customers' => ['id' => 'cus_app', 'object' => 'customer'],
        'POST /v1/invoices' => ['id' => 'in_app', 'object' => 'invoice', 'status' => 'draft'],
        'POST /v1/invoiceitems' => ['id' => 'ii_app', 'object' => 'invoiceitem'],
        'POST /v1/invoices/in_app/finalize' => [
            'id' => 'in_app',
            'object' => 'invoice',
            'status' => 'open',
            'amount_remaining' => $amountMinor,
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/in_app',
        ],
    ];
}

beforeEach(function () {
    $this->agency = tenantOnDomain(tier: PlanTier::Advanced);
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->create();
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
    $this->booking = withinTenant($this->agency, fn (): Booking => Booking::factory()->create([
        'customer_id' => $this->customer->id,
        'total' => Money::parse('599.00', 'PHP'),
    ]));
});

test('the payment link charges the balance, and coming back from it changes nothing', function () {
    takeCash($this->agency, $this->booking, '400.00', User::factory()->role(Role::Staff)->for($this->agency)->create());
    $sent = fakeStripe(appBalanceInvoice(19900));

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/payment-link", token: $this->token)
        ->assertOk()
        ->assertJsonPath('data.url', 'https://invoice.stripe.com/i/in_app')
        ->assertJsonPath('data.amount.amount_minor', 19900);

    expect(collect($sent->getArrayCopy())->keyBy(0)['POST /v1/invoiceitems'][2]['amount'])->toBe(19900);
    callApi($this->agency, 'GET', "bookings/{$this->booking->reference}", token: $this->token)
        ->assertJsonPath('data.payment_status', 'partially_paid')
        ->assertJsonPath('data.balance.amount_minor', 19900);
});

test('a customer sees the payments made on their own booking only', function () {
    takeCash($this->agency, $this->booking, '400.00', User::factory()->role(Role::Staff)->for($this->agency)->create());
    $theirs = withinTenant($this->agency, fn (): Booking => Booking::factory()->create());
    fakeStripe();

    callApi($this->agency, 'GET', "bookings/{$this->booking->reference}/payments", token: $this->token)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.amount.amount_minor', 40000)
        ->assertJsonPath('data.0.method', 'cash')
        ->assertJsonPath('data.0.status', 'succeeded');
    callApi($this->agency, 'GET', "bookings/{$theirs->reference}/payments", token: $this->token)->assertNotFound();
    callApi($this->agency, 'POST', "bookings/{$theirs->reference}/payment-link", token: $this->token)->assertNotFound();
});

test('no link is made when nothing is owed', function () {
    withinTenant($this->agency, fn () => $this->booking->forceFill(['amount_paid_minor' => 59900])->save());
    $sent = fakeStripe();

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/payment-link", token: $this->token)
        ->assertConflict()
        ->assertJsonPath('error.code', 'nothing_to_pay');
    expect($sent->count())->toBe(0);
});

test('Stripe being down is a clean 503', function () {
    fakeStripe(['POST /v1/customers' => fn () => throw ApiConnectionException::factory('Could not connect to Stripe.')]);

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/payment-link", token: $this->token)
        ->assertServiceUnavailable()
        ->assertJsonPath('error.code', 'payment_provider_unavailable');
});

test('without card payments in the plan there is no link, but the payments stay readable', function () {
    $this->agency->subscriptions()->delete();
    $sent = fakeStripe();

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/payment-link", token: $this->token)
        ->assertForbidden()
        ->assertJsonPath('error.feature', 'stripe_payments');
    callApi($this->agency, 'GET', "bookings/{$this->booking->reference}/payments", token: $this->token)->assertOk();
    expect($sent->count())->toBe(0);
});
