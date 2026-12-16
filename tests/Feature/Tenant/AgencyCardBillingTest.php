<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\SubscriptionInvoiceStatus;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\InvalidArgumentException as StripeConfigurationException;

use function Pest\Laravel\travelTo;

/**
 * Open the plan & billing page as a new admin of the agency, from within it,
 * arriving with the query string given.
 *
 * @param  array<string, string>  $query
 */
function cardBillingPage(Tenant $tenant, array $query = []): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::withQueryParams($query)
        ->actingAs(User::factory()->role(Role::Admin)->for($tenant)->create())
        ->test('pages::tenant.billing');
}

/**
 * Put the agency on a ₱600.00 Basic plan for November 2026, its invoice paid.
 */
function basicPaidForNovember(Tenant $tenant): Subscription
{
    $subscription = Subscription::factory()->for($tenant)->create([
        'plan_name' => 'Agency Basic Monthly',
        'tier' => PlanTier::Basic,
        'amount_minor' => 60000,
        'current_period_start_on' => '2026-11-01',
        'current_period_end_on' => '2026-11-30',
        'next_billing_on' => '2026-12-01',
    ]);
    SubscriptionInvoice::factory()->paid()->for($subscription)->create([
        'period_start_on' => '2026-11-01',
        'period_end_on' => '2026-11-30',
        'amount_minor' => 60000,
    ]);

    return $subscription;
}

test('a move up shows its price, the credit for the unused days and what is due, and is paid on Stripe', function () {
    travelTo('2026-11-21 10:00:00');
    $tenant = tenantOnDomain();
    basicPaidForNovember($tenant);
    $advanced = SubscriptionPlan::factory()->create(['name' => 'Agency Advanced Monthly', 'tier' => PlanTier::Advanced, 'amount_minor' => 90000]);
    fakeStripe([
        'POST /v1/customers' => ['id' => 'cus_platform', 'object' => 'customer'],
        'POST /v1/checkout/sessions' => ['id' => 'cs_new', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_new'],
    ]);

    cardBillingPage($tenant)
        ->call('openPlanChange')
        ->set('change_plan_id', (string) $advanced->id)
        ->assertSee(['Credit for unused days', '−₱200.00', 'To pay now', '₱700.00'])
        ->call('changePlan')
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_new');
});

test('within five days of paying, a move up shows only the difference, and that it finishes the period', function () {
    travelTo('2026-11-21 10:00:00');
    $tenant = tenantOnDomain();
    $invoice = basicPaidForNovember($tenant)->invoices()->sole();
    SubscriptionPayment::factory()->for($invoice, 'invoice')->create(['amount_minor' => 60000, 'paid_at' => '2026-11-18 09:00:00']);
    $advanced = SubscriptionPlan::factory()->create(['name' => 'Agency Advanced Monthly', 'tier' => PlanTier::Advanced, 'amount_minor' => 90000]);
    fakeStripe();

    cardBillingPage($tenant)
        ->call('openPlanChange')
        ->set('change_plan_id', (string) $advanced->id)
        ->assertSee(['Already paid for this period', '−₱600.00', 'To pay now', '₱300.00', 'Agency Advanced Monthly runs until Nov 30, 2026, then renews as usual.'])
        ->assertDontSee('Credit for unused days');
});

test('a move down is scheduled for the end of the paid period, and shown until then', function () {
    travelTo('2026-11-21 10:00:00');
    $tenant = tenantOnDomain();
    $subscription = basicPaidForNovember($tenant);
    $subscription->update(['tier' => PlanTier::Advanced, 'plan_name' => 'Agency Advanced Monthly']);
    $basic = SubscriptionPlan::factory()->create(['name' => 'Agency Basic Monthly', 'tier' => PlanTier::Basic]);
    fakeStripe();

    cardBillingPage($tenant)
        ->call('openPlanChange')
        ->set('change_plan_id', (string) $basic->id)
        ->assertSee('Starts on Dec 1, 2026. Until then the agency keeps Agency Advanced Monthly.')
        ->call('changePlan')
        ->assertHasNoErrors()
        ->assertSee('Moving to Agency Basic Monthly on Dec 1, 2026.');

    expect($subscription->fresh()?->scheduled_plan_id)->toBe($basic->id);
});

test('the admin keeps the current plan instead of the scheduled move', function () {
    $tenant = tenantOnDomain();
    $subscription = basicPaidForNovember($tenant);
    $subscription->update(['tier' => PlanTier::Advanced, 'scheduled_plan_id' => SubscriptionPlan::factory()->create(['name' => 'Agency Basic Monthly'])->id]);

    cardBillingPage($tenant)
        ->assertSee('Moving to Agency Basic Monthly')
        ->call('cancelScheduledChange')
        ->assertDontSee('Moving to Agency Basic Monthly');

    expect($subscription->fresh()?->scheduled_plan_id)->toBeNull();
});

test('an invoice still owed is paid on Stripe, and one already paid offers no payment', function () {
    $tenant = tenantOnDomain();
    $subscription = Subscription::factory()->for($tenant)->create();
    $owed = SubscriptionInvoice::factory()->for($subscription)->create(['status' => SubscriptionInvoiceStatus::Open]);
    $paid = SubscriptionInvoice::factory()->paid()->for($subscription)->create(['period_start_on' => now()->subMonth()]);
    fakeStripe([
        'POST /v1/customers' => ['id' => 'cus_platform', 'object' => 'customer'],
        'POST /v1/checkout/sessions' => ['id' => 'cs_new', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_new'],
    ]);

    cardBillingPage($tenant)
        ->assertSeeHtml("data-test=\"pay-invoice-{$owed->id}\"")
        ->assertDontSeeHtml("data-test=\"pay-invoice-{$paid->id}\"")
        ->call('payInvoice', $owed->id)
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_new');
});

test('paying by card without a Stripe key says card payments are not set up, and reports it', function (?string $secret, string $reported) {
    $tenant = tenantOnDomain();
    $owed = SubscriptionInvoice::factory()->for(Subscription::factory()->for($tenant))->create(['status' => SubscriptionInvoiceStatus::Open]);
    config(['cashier.secret' => $secret]);
    Exceptions::fake();

    cardBillingPage($tenant)
        ->call('payInvoice', $owed->id)
        ->assertNoRedirect()
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === 'Card payments are not set up on the platform yet. Contact the platform to pay another way.'
            && $params['dataset']['variant'] === 'danger');

    Exceptions::assertReported($reported);
    expect($tenant->fresh()?->stripe_customer_id)->toBeNull();
})->with([
    'an empty key' => ['', StripeConfigurationException::class],
    'no key' => [null, AuthenticationException::class],
]);

test('removing the card without a Stripe key still forgets it', function () {
    $tenant = withSavedCard(tenantOnDomain(), autoPay: true);
    config(['cashier.secret' => '']);

    cardBillingPage($tenant)
        ->call('removeCard')
        ->assertSeeHtml('data-test="save-card-button"');

    expect([$tenant->fresh()?->stripe_payment_method_id, $tenant->fresh()?->hasAutoPay()])->toBe([null, false]);
});

test('another agency\'s invoice cannot be paid from this agency\'s page', function () {
    $tenant = tenantOnDomain();
    $theirs = SubscriptionInvoice::factory()->for(Subscription::factory()->for(Tenant::factory()))->create();
    fakeStripe();

    cardBillingPage($tenant)->call('payInvoice', $theirs->id)->assertNotFound();
});

test('coming back from Stripe says whether the payment went through', function (string $checkout, string $message) {
    $tenant = tenantOnDomain();

    cardBillingPage($tenant, ['checkout' => $checkout])->assertSee($message);
})->with([
    'paid' => ['paid', 'Payment received.'],
    'card saved' => ['card', 'Card saved.'],
    'cancelled' => ['cancelled', 'Payment cancelled. Nothing was charged.'],
]);

/**
 * Give the agency a saved Visa ending 4242, with auto-pay on or off.
 */
function withSavedCard(Tenant $tenant, bool $autoPay): Tenant
{
    $tenant->forceFill([
        'stripe_customer_id' => 'cus_1',
        'stripe_payment_method_id' => 'pm_1',
        'card_brand' => 'visa',
        'card_last4' => '4242',
        'auto_pay_since' => $autoPay ? now() : null,
    ])->save();

    return $tenant;
}

test('saving a card for auto-pay goes to Stripe, which charges nothing', function () {
    $tenant = tenantOnDomain();
    $sent = fakeStripe([
        'POST /v1/customers' => ['id' => 'cus_platform', 'object' => 'customer'],
        'POST /v1/checkout/sessions' => ['id' => 'cs_card', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/setup/cs_card'],
    ]);

    cardBillingPage($tenant)
        ->assertSeeHtml('data-test="save-card-button"')
        ->call('saveCard')
        ->assertRedirect('https://checkout.stripe.com/c/setup/cs_card');

    expect(collect($sent->getArrayCopy())->keyBy(0)['POST /v1/checkout/sessions'][2])
        ->toMatchArray(['mode' => 'setup', 'customer' => 'cus_platform', 'payment_method_types' => ['card']]);
});

test('the admin turns auto-pay off, and back on, keeping the saved card', function () {
    $tenant = withSavedCard(tenantOnDomain(), autoPay: true);
    $page = cardBillingPage($tenant)->assertSee('Saved card: Visa ending 4242');

    $page->call('turnOffAutoPay');
    $off = $tenant->fresh()?->hasAutoPay();
    $page->call('turnOnAutoPay');

    expect([$off, $tenant->fresh()?->hasAutoPay(), $tenant->fresh()?->stripe_payment_method_id])->toBe([false, true, 'pm_1']);
});

test('removing the card turns auto-pay off and lets Stripe let it go', function () {
    $tenant = withSavedCard(tenantOnDomain(), autoPay: true);
    $sent = fakeStripe(['POST /v1/payment_methods/pm_1/detach' => ['id' => 'pm_1', 'object' => 'payment_method']]);

    cardBillingPage($tenant)
        ->call('removeCard')
        ->assertSeeHtml('data-test="save-card-button"')
        ->assertDontSee('Saved card:');

    expect([$tenant->fresh()?->stripe_payment_method_id, $tenant->fresh()?->hasAutoPay(), $sent->count()])->toBe([null, false, 1]);
});

test('auto-pay cannot be turned on before a card is saved', function () {
    $tenant = tenantOnDomain();

    cardBillingPage($tenant)
        ->call('turnOnAutoPay')
        ->assertHasErrors(['auto_pay' => 'Save a card first. Auto-pay charges the saved card.']);

    expect($tenant->fresh()?->auto_pay_since)->toBeNull();
});
