<?php

use App\Enums\ItemStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Item;
use App\Models\User;
use App\Models\WishlistItem;

beforeEach(function () {
    $this->agency = tenantOnDomain(tier: PlanTier::Advanced);
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->create();
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
    $this->tour = withinTenant($this->agency, fn (): Item => Item::query()->findOrFail(seatOnTour()->item_id));
});

test('a customer saves a listing, sees it with its price, and takes it off again', function () {
    callApi($this->agency, 'POST', 'wishlist', ['listing' => $this->tour->slug], $this->token)
        ->assertCreated()
        ->assertJsonPath('data.listing.slug', $this->tour->slug)
        ->assertJsonPath('data.listing.from_price.amount_minor', 49900);
    callApi($this->agency, 'POST', 'wishlist', ['listing' => $this->tour->slug], $this->token)->assertCreated();

    callApi($this->agency, 'GET', 'wishlist', token: $this->token)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.listing.slug', $this->tour->slug);

    callApi($this->agency, 'DELETE', "wishlist/{$this->tour->slug}", token: $this->token)->assertNoContent();
    callApi($this->agency, 'GET', 'wishlist', token: $this->token)->assertJsonCount(0, 'data');
});

test('an unpublished or unknown listing cannot be saved', function () {
    withinTenant($this->agency, fn () => $this->tour->forceFill(['item_status' => ItemStatus::Pending])->save());

    callApi($this->agency, 'POST', 'wishlist', ['listing' => $this->tour->slug], $this->token)->assertNotFound();
    callApi($this->agency, 'POST', 'wishlist', ['listing' => 'no-such-trip'], $this->token)->assertNotFound();
});

test('a listing taken off sale drops out of the wishlist, and the customer\'s wishlist is their own', function () {
    callApi($this->agency, 'POST', 'wishlist', ['listing' => $this->tour->slug], $this->token)->assertCreated();
    $other = User::factory()->role(Role::Customer)->for($this->agency)->create();

    callApi($this->agency, 'GET', 'wishlist', token: $other->createToken('iPad', ['agency:'.$this->agency->id])->plainTextToken)
        ->assertJsonCount(0, 'data');

    withinTenant($this->agency, fn () => $this->tour->forceFill(['is_active' => false])->save());

    callApi($this->agency, 'GET', 'wishlist', token: $this->token)->assertJsonCount(0, 'data');
});

test('without the plan\'s reviews nothing can be saved, but the wishlist can still be read and emptied', function () {
    callApi($this->agency, 'POST', 'wishlist', ['listing' => $this->tour->slug], $this->token)->assertCreated();
    $this->agency->subscriptions()->delete();

    callApi($this->agency, 'POST', 'wishlist', ['listing' => $this->tour->slug], $this->token)
        ->assertForbidden()
        ->assertJsonPath('error.feature', 'reviews');
    callApi($this->agency, 'GET', 'wishlist', token: $this->token)->assertOk()->assertJsonCount(1, 'data');
    callApi($this->agency, 'DELETE', "wishlist/{$this->tour->slug}", token: $this->token)->assertNoContent();

    expect(withinTenant($this->agency, fn (): int => WishlistItem::query()->count()))->toBe(0);
});
