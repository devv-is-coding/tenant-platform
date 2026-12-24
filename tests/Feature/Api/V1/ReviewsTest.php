<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\Item;
use App\Models\Review;
use App\Models\User;
use App\Services\Review\ReviewService;

beforeEach(function () {
    $this->agency = tenantOnDomain(tier: PlanTier::Advanced);
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->create();
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
    [$this->booking, $this->tour] = withinTenant($this->agency, function (): array {
        $seat = seatOnTour();
        $booking = Booking::factory()->approved()->paid()->create(['customer_id' => $this->customer->id]);
        BookingLine::factory()->for($booking)->create(['option_id' => $seat->id]);

        return [$booking, Item::query()->findOrFail($seat->item_id)];
    });
});

test('a customer reviews their booking paid in full, once, and the listing\'s rating counts it', function () {
    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 4, 'title' => 'Lovely day', 'content' => 'Turtles everywhere.'], $this->token)
        ->assertCreated()
        ->assertJsonPath('data.listing.slug', $this->tour->slug)
        ->assertJsonPath('data.rating', 4)
        ->assertJsonPath('data.title', 'Lovely day');

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 5], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('booking');
    callApi($this->agency, 'GET', "listings/{$this->tour->slug}")
        ->assertJsonPath('data.rating.count', 1)
        ->assertJsonPath('data.reviews.0.title', 'Lovely day');
});

test('a booking says whether it is already reviewed, and still does once the agency hides or deletes the review', function () {
    $theOther = withinTenant($this->agency, fn (): Booking => Booking::factory()->approved()->paid()->create(['customer_id' => $this->customer->id]));
    $reviewed = fn (): array => callApi($this->agency, 'GET', 'bookings', token: $this->token)->assertOk()->collect('data')->pluck('reviewed', 'reference')->all();

    expect($reviewed())->toBe([$theOther->reference => false, $this->booking->reference => false]);

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 4], $this->token)->assertCreated();
    expect($reviewed())->toBe([$theOther->reference => false, $this->booking->reference => true]);

    withinTenant($this->agency, fn () => app(ReviewService::class)->reject(Review::query()->sole()));
    expect($reviewed()[$this->booking->reference])->toBeTrue();

    withinTenant($this->agency, fn () => app(ReviewService::class)->delete(Review::query()->sole()));
    callApi($this->agency, 'GET', "bookings/{$this->booking->reference}", token: $this->token)
        ->assertOk()
        ->assertJsonPath('data.reviewed', true);
});

test('a booking not paid in full cannot be reviewed', function () {
    withinTenant($this->agency, fn () => $this->booking->forceFill(['amount_paid_minor' => 0])->save());

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 5], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('booking');
});

test('another customer\'s booking cannot be reviewed', function () {
    $theirs = withinTenant($this->agency, fn (): Booking => Booking::factory()->approved()->paid()->create());

    callApi($this->agency, 'POST', "bookings/{$theirs->reference}/review", ['rating' => 5], $this->token)->assertNotFound();
});

test('a rating from 1 to 5 is required', function (mixed $rating) {
    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => $rating], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('rating');
})->with([0, 6, null]);

test('a booking of several listings names the one reviewed', function () {
    $visa = withinTenant($this->agency, function (): Item {
        $option = bookableVisa();
        BookingLine::factory()->for($this->booking)->create(['option_id' => $option->id]);

        return Item::query()->findOrFail($option->item_id);
    });

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 5], $this->token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('listing');
    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 5, 'listing' => $visa->slug], $this->token)
        ->assertCreated()
        ->assertJsonPath('data.listing.slug', $visa->slug);
});

test('without the plan\'s reviews no review can be written', function () {
    $this->agency->subscriptions()->delete();

    callApi($this->agency, 'POST', "bookings/{$this->booking->reference}/review", ['rating' => 5], $this->token)
        ->assertForbidden()
        ->assertJsonPath('error.feature', 'reviews');
});
