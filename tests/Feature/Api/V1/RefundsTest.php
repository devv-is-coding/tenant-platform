<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Refund;
use App\Models\User;
use App\ValueObjects\Money;

beforeEach(function () {
    $this->agency = tenantOnDomain(tier: PlanTier::Basic);
    $this->staff = User::factory()->role(Role::Staff)->for($this->agency)->create();
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->create();
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
    $this->booking = withinTenant($this->agency, fn (): Booking => Booking::factory()->create([
        'customer_id' => $this->customer->id,
        'total' => Money::parse('599.00', 'PHP'),
    ]));
});

test('a customer asks for everything back on a booking paid in full, and sees it waiting', function () {
    takeCash($this->agency, $this->booking, '599.00', $this->staff);

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/refunds", ['reason' => 'The trip was moved.'], $this->token)
        ->assertCreated()
        ->assertJsonPath('data.status', 'requested')
        ->assertJsonPath('data.type', 'full')
        ->assertJsonPath('data.amount.amount_minor', 59900)
        ->assertJsonPath('data.reason', 'The trip was moved.');

    callApi($this->agency, 'GET', "bookings/{$this->booking->reference}", token: $this->token)
        ->assertJsonPath('data.refunds.0.status', 'requested');
    expect(withinTenant($this->agency, fn (): ?int => Refund::query()->value('requested_by')))->toBe($this->customer->id);
});

test('a customer may ask for less, one request at a time, and never more than was paid', function () {
    takeCash($this->agency, $this->booking, '599.00', $this->staff);
    $path = "bookings/{$this->booking->reference}/refunds";

    callApi($this->agency, 'POST', $path, ['reason' => 'Too much', 'amount' => 60000], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
    callApi($this->agency, 'POST', $path, ['reason' => 'Skipped the lunch', 'amount' => 20000], $this->token)
        ->assertCreated()
        ->assertJsonPath('data.type', 'partial');
    callApi($this->agency, 'POST', $path, ['reason' => 'And the boat'], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('refund');
});

test('a refund needs a reason, and a booking paid in full', function () {
    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/refunds", ['reason' => 'Plans changed'], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('refund');

    takeCash($this->agency, $this->booking, '599.00', $this->staff);

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/refunds", [], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');
});

test('another customer\'s booking is not found', function () {
    $theirs = withinTenant($this->agency, fn (): Booking => Booking::factory()->create());

    callApi($this->agency, 'POST', "bookings/{$theirs->reference}/refunds", ['reason' => 'Mine now'], $this->token)->assertNotFound();
});

test('without the plan\'s bookings no refund can be asked', function () {
    takeCash($this->agency, $this->booking, '599.00', $this->staff);
    $this->agency->subscriptions()->delete();

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/refunds", ['reason' => 'Plans changed'], $this->token)
        ->assertForbidden()
        ->assertJsonPath('error.feature', 'bookings');
});
