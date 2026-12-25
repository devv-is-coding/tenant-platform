<?php

use App\Actions\Customers\ReleaseCustomerTransferAction;
use App\Enums\ItemType;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\BookingQuestion;
use App\Models\CustomerTransfer;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\Media;
use App\Models\Option;
use App\Models\Settings;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\json;
use function Pest\Laravel\travelTo;

/**
 * Call the agency's API as the token's customer, with any extra headers.
 *
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function callApiWith(Tenant $tenant, string $method, string $path, string $token, array $body = [], array $headers = []): TestResponse
{
    tenancy()->end();
    app('auth')->forgetGuards();

    return json($method, "http://{$tenant->id}.localhost/api/v1/{$path}", $body, ['Authorization' => "Bearer {$token}", ...$headers]);
}

/**
 * Book the option from the app, with an Idempotency-Key.
 *
 * @param  array<string, mixed>  $line
 */
function bookFromApp(Tenant $tenant, string $token, Option $option, array $line = [], string $key = 'key-1'): TestResponse
{
    return callApiWith($tenant, 'POST', 'bookings', $token, ['lines' => [['option_id' => $option->id, ...$line]]], ['Idempotency-Key' => $key]);
}

beforeEach(function () {
    // Before the seat's tour departs, 1 December (seatOnTour()).
    travelTo('2026-11-02 04:00:00');
    $this->agency = tenantOnDomain(tier: PlanTier::Basic);
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->create(['contact_number' => '09171234567']);
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
    $this->seat = withinTenant($this->agency, fn (): Option => seatOnTour(5));
});

test('a customer books a seat, once per Idempotency-Key, and sees what is owed', function () {
    $booking = bookFromApp($this->agency, $this->token, $this->seat, ['quantity' => 2])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.payment_status', 'unpaid')
        ->assertJsonPath('data.total.amount_minor', 99800)
        ->assertJsonPath('data.balance.amount_minor', 99800)
        ->assertJsonPath('data.lines.0.option_name', 'Solo')
        ->assertJsonPath('data.lines.0.quantity', 2)
        ->json('data.reference');

    // The test cache is an array store, rebuilt each time tenancy starts, so
    // the retry stays in the first request's tenancy: Redis keeps it across
    // requests in production.
    app('auth')->forgetGuards();
    json('POST', "http://{$this->agency->id}.localhost/api/v1/bookings", ['lines' => [['option_id' => $this->seat->id, 'quantity' => 2]]], ['Authorization' => "Bearer {$this->token}", 'Idempotency-Key' => 'key-1'])
        ->assertOk()
        ->assertJsonPath('data.reference', $booking);

    expect(withinTenant($this->agency, fn (): int => Booking::count()))->toBe(1);
});

test('a booking without an Idempotency-Key is refused', function () {
    callApiWith($this->agency, 'POST', 'bookings', $this->token, ['lines' => [['option_id' => $this->seat->id]]])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'idempotency_key_required');
});

test('asking for more than is left is a clean 409, not an error', function () {
    bookFromApp($this->agency, $this->token, $this->seat, ['quantity' => 6])
        ->assertConflict()
        ->assertJsonPath('error.code', 'option_unavailable')
        ->assertJsonPath('error.available', 5);
});

test('an option that is not open for booking is refused on its line', function (Closure $option) {
    $closed = withinTenant($this->agency, $option);

    callApiWith($this->agency, 'POST', 'bookings', $this->token, ['lines' => [['option_id' => $this->seat->id], ['option_id' => $closed]]], ['Idempotency-Key' => 'k'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('lines.1.option_id');
})->with([
    'unknown' => [fn (): int => 9999],
    'inactive' => [fn (): int => Option::factory()->for(Item::factory()->published())->create(['is_active' => false])->id],
    'on an unpublished listing' => [fn (): int => Option::factory()->for(Item::factory())->create()->id],
]);

test('a booking question left unanswered is refused under its key, and answered it books', function () {
    $question = withinTenant($this->agency, fn (): BookingQuestion => BookingQuestion::factory()->required()->create(['item_id' => $this->seat->item_id, 'label' => 'Passport number']));

    bookFromApp($this->agency, $this->token, $this->seat)
        ->assertUnprocessable()
        ->assertJsonValidationErrors("lines.0.answers.{$question->id}");
    bookFromApp($this->agency, $this->token, $this->seat, ['answers' => [$question->id => 'P1234567']], 'key-2')->assertCreated();
});

test('a room booked without its stay is refused with the reason', function () {
    $room = withinTenant($this->agency, fn (): Option => bookableRoom());

    bookFromApp($this->agency, $this->token, $room)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'booking_not_possible');
    bookFromApp($this->agency, $this->token, $room, ['starts_on' => '2027-01-10', 'ends_on' => '2027-01-12'], 'key-2')
        ->assertCreated()
        ->assertJsonPath('data.lines.0.nights', 2);
});

test('more guests than the listing takes for what is booked are refused with the reason', function (Closure $option, array $line, string $message) {
    $option = withinTenant($this->agency, $option);

    bookFromApp($this->agency, $this->token, $option, $line)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'booking_not_possible')
        ->assertJsonPath('error.message', $message);

    expect(withinTenant($this->agency, fn (): int => Booking::count()))->toBe(0);
})->with([
    'adults on a tour' => [fn (): Option => seatOnTour(), ['adults' => 5], 'Solo takes at most 4 adults for the 1 booked.'],
    'kids on a tour' => [fn (): Option => seatOnTour(), ['quantity' => 2, 'kids' => 5], 'Solo takes at most 4 children for the 2 booked.'],
    'kids on a tour that takes none' => [function (): Option {
        $seat = seatOnTour();
        $seat->item->tourProfile->update(['max_kids' => 0]);

        return $seat;
    }, ['kids' => 1], 'Solo does not take children.'],
    'adults in a room' => [fn (): Option => bookableRoom(), ['starts_on' => '2027-01-10', 'ends_on' => '2027-01-12', 'adults' => 3], 'Room 101 takes at most 2 adults for the 1 booked.'],
]);

test('the guest limit counts for each one booked, and a hotel sets none for kids', function (Closure $option, array $line) {
    bookFromApp($this->agency, $this->token, withinTenant($this->agency, $option), $line)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.adults', $line['adults'])
        ->assertJsonPath('data.lines.0.kids', $line['kids']);
})->with([
    'two tour seats' => [fn (): Option => seatOnTour(), ['quantity' => 2, 'adults' => 8, 'kids' => 4]],
    'two rooms' => [fn (): Option => bookableRoom(), ['starts_on' => '2027-01-10', 'ends_on' => '2027-01-12', 'quantity' => 2, 'adults' => 4, 'kids' => 9]],
    'a visa, which has no limit' => [fn (): Option => bookableVisa(), ['adults' => 9, 'kids' => 9]],
]);

test('a tour\'s line carries its dates, its listing\'s picture, and its slug only while the listing is on sale', function () {
    withinTenant($this->agency, function (): void {
        $this->seat->item->update(['slug' => 'japan-discovery']);
        Media::factory()->for($this->seat->item)->featured()->create();
    });

    $line = bookFromApp($this->agency, $this->token, $this->seat)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.starts_on', '2026-12-01')
        ->assertJsonPath('data.lines.0.ends_on', '2026-12-12')
        ->assertJsonPath('data.lines.0.listing_slug', 'japan-discovery')
        ->json('data.lines.0');

    expect($line['image_url'])->toBeString()
        ->toBe(callApi($this->agency, 'GET', 'listings/japan-discovery')->json('data.image_url'));

    withinTenant($this->agency, fn () => $this->seat->item->delete());

    callApiWith($this->agency, 'GET', 'bookings', $this->token)
        ->assertOk()
        ->assertJsonPath('data.0.lines.0.listing_slug', null)
        ->assertJsonPath('data.0.lines.0.image_url', $line['image_url']);
});

test('a hotel\'s fixed-capacity package is booked for one day, with starts_on alone', function () {
    $package = withinTenant($this->agency, function (): Option {
        $hotel = Item::factory()->published()->create(['item_type' => ItemType::Hotel]);
        $package = Option::factory()->for($hotel)->create(['name' => 'New Year package']);
        InventoryBatch::factory()->for($package)->create(['quantity' => 1]);

        return $package;
    });

    bookFromApp($this->agency, $this->token, $package)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'booking_not_possible');
    bookFromApp($this->agency, $this->token, $package, ['starts_on' => '2026-12-31'], 'key-2')
        ->assertCreated()
        ->assertJsonPath('data.lines.0.starts_on', '2026-12-31')
        ->assertJsonPath('data.lines.0.ends_on', '2026-12-31')
        ->assertJsonPath('data.lines.0.nights', null);
    bookFromApp($this->agency, $this->token, $package, ['starts_on' => '2026-12-31'], 'key-3')->assertConflict();
    bookFromApp($this->agency, $this->token, $package, ['starts_on' => '2027-01-01'], 'key-4')->assertCreated();
});

test('a room given only its check-in is refused with the reason', function () {
    $room = withinTenant($this->agency, fn (): Option => bookableRoom());

    bookFromApp($this->agency, $this->token, $room, ['starts_on' => '2027-01-10'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'booking_not_possible');
});

test('a stay or a package cannot start before today, on the agency\'s own calendar', function () {
    [$room, $package] = withinTenant($this->agency, function (): array {
        Settings::current()->update(['timezone' => 'Asia/Manila']);
        $package = Option::factory()->for(Item::factory()->published()->create(['item_type' => ItemType::Hotel]))->create();
        InventoryBatch::factory()->for($package)->create(['quantity' => 5]);

        return [bookableRoom(), $package];
    });

    // 1 AM on 3 November in Manila, still the 2nd in UTC.
    travelTo('2026-11-02 17:00:00');

    bookFromApp($this->agency, $this->token, $room, ['starts_on' => '2026-11-02', 'ends_on' => '2026-11-04'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.starts_on' => 'The booking cannot start in the past.']);
    bookFromApp($this->agency, $this->token, $package, ['starts_on' => '2026-11-02'], 'key-2')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('lines.0.starts_on');
    bookFromApp($this->agency, $this->token, $room, ['starts_on' => '2026-11-03', 'ends_on' => '2026-11-05'], 'key-3')->assertCreated();
    bookFromApp($this->agency, $this->token, $package, ['starts_on' => '2026-11-03'], 'key-4')->assertCreated();
});

test('a tour is booked up to the day it departs, and refused once it has left', function () {
    travelTo('2026-12-01 04:00:00');
    bookFromApp($this->agency, $this->token, $this->seat)->assertCreated();

    travelTo('2026-12-02 04:00:00');
    bookFromApp($this->agency, $this->token, $this->seat, key: 'key-2')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lines.0.option_id' => 'This tour has already departed.']);
});

test('a customer sees only their own bookings', function () {
    $mine = bookFromApp($this->agency, $this->token, $this->seat)->json('data.reference');
    $other = User::factory()->role(Role::Customer)->for($this->agency)->create();
    $theirs = bookFromApp($this->agency, $other->createToken('iPad', ['agency:'.$this->agency->id])->plainTextToken, $this->seat)->json('data.reference');

    callApiWith($this->agency, 'GET', 'bookings', $this->token)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reference', $mine)
        ->assertJsonPath('meta.total', 1);
    callApiWith($this->agency, 'GET', "bookings/{$mine}", $this->token)->assertOk();
    callApiWith($this->agency, 'GET', "bookings/{$theirs}", $this->token)->assertNotFound();
    callApiWith($this->agency, 'POST', "bookings/{$theirs}/cancel", $this->token)->assertNotFound();
});

test('a customer cancels while the booking is live, and only once', function () {
    $reference = bookFromApp($this->agency, $this->token, $this->seat)->json('data.reference');

    callApiWith($this->agency, 'POST', "bookings/{$reference}/cancel", $this->token, ['reason' => 'Plans changed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
    callApiWith($this->agency, 'POST', "bookings/{$reference}/cancel", $this->token)->assertUnprocessable()->assertJsonValidationErrors('approval');
});

test('without the plan\'s bookings nothing can be booked, but one\'s bookings stay readable', function () {
    $reference = bookFromApp($this->agency, $this->token, $this->seat)->json('data.reference');
    $this->agency->subscriptions()->delete();

    bookFromApp($this->agency, $this->token, $this->seat, key: 'key-2')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'feature_not_in_plan');
    callApiWith($this->agency, 'GET', 'bookings', $this->token)->assertOk()->assertJsonPath('data.0.reference', $reference);
    callApiWith($this->agency, 'POST', "bookings/{$reference}/cancel", $this->token)->assertOk();
});

test('a customer who moves away and back finds their old bookings again', function () {
    fakeFirebase();
    $reference = bookFromApp($this->agency, $this->token, $this->seat)->json('data.reference');
    callApiWith($this->agency, 'POST', "bookings/{$reference}/cancel", $this->token)->assertOk();
    $tanjay = tenantOnDomain(tier: PlanTier::Basic);
    $move = function (Tenant $from, Tenant $to): void {
        callApi($to, 'POST', 'auth/transfer-requests', ['email' => $this->customer->email, 'password' => 'password'])->assertCreated();
        $manager = User::factory()->role(Role::Manager)->for($from)->create();
        withinTenant($from, fn () => app(ReleaseCustomerTransferAction::class)->release($manager, CustomerTransfer::query()->where('pending_for_user_id', $this->customer->id)->sole()));
    };

    $move($this->agency, $tanjay);
    $tanjayToken = $this->customer->refresh()->createToken('Pixel 8', ['agency:'.$tanjay->id])->plainTextToken;
    callApiWith($tanjay, 'GET', 'bookings', $tanjayToken)->assertOk()->assertJsonCount(0, 'data');

    $move($tanjay, $this->agency);
    $backToken = $this->customer->refresh()->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
    callApiWith($this->agency, 'GET', 'bookings', $backToken)->assertOk()->assertJsonPath('data.0.reference', $reference);
});
