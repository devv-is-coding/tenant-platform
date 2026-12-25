<?php

use App\Enums\AvailabilityMode;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\PlanTier;
use App\Models\BookingQuestion;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Option;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\TourProfile;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\DB;

/**
 * A published listing with one option at the given price, inside the agency.
 */
function listing(Tenant $agency, string $name, string $price, array $attributes = [], ?string $departsOn = null): Item
{
    return withinTenant($agency, function () use ($name, $price, $attributes, $departsOn): Item {
        $item = Item::factory()->published()->create(['name' => $name, ...$attributes]);
        Option::factory()->for($item)->create(['price' => Money::parse($price, 'PHP')]);

        if ($departsOn !== null) {
            TourProfile::factory()->for($item)->create(['departs_on' => $departsOn, 'returns_on' => date('Y-m-d', strtotime($departsOn.' +3 days'))]);
        }

        return $item;
    });
}

/**
 * @return list<string>
 */
function listedNames(Tenant $agency, string $query = ''): array
{
    return collect(callApi($agency, 'GET', 'listings'.$query)->assertOk()->json('data'))->pluck('name')->all();
}

test('guests browse only the agency\'s published, active listings, a page at a time, money as integers', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    listing($agency, 'Apo Island', '1299.00');
    listing($agency, 'Bohol Countryside', '2500.00');
    listing($agency, 'Draft Tour', '100.00', ['item_status' => ItemStatus::Draft, 'published_at' => null]);
    listing($agency, 'Retired Tour', '100.00', ['is_active' => false]);

    $page = callApi($agency, 'GET', 'listings?sort=name&per_page=1')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Apo Island')
        ->assertJsonPath('data.0.from_price.amount_minor', 129900)
        ->assertJsonPath('data.0.from_price.currency', 'PHP')
        ->assertJsonPath('meta.total', 2);

    expect($page->json('data.0.from_price.formatted'))->toContain('1,299.00')
        ->and($page->json('links.next'))->toContain('sort=name');
});

test('the catalog filters by type, price, place and departure, and sorts', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $apo = listing($agency, 'Apo Island', '1299.00', departsOn: '2027-03-10');
    listing($agency, 'Bohol Countryside', '2500.00', departsOn: '2027-01-05');
    listing($agency, 'Japan Visa', '3000.00', ['item_type' => ItemType::Visa]);
    withinTenant($agency, fn () => ItineraryStop::factory()->create(['item_id' => $apo->id, 'location' => 'Apo Island, Negros', 'country_code' => 'PH']));

    expect(listedNames($agency, '?type=visa'))->toBe(['Japan Visa'])
        ->and(listedNames($agency, '?min_price=200000&max_price=280000'))->toBe(['Bohol Countryside'])
        ->and(listedNames($agency, '?locality=negros'))->toBe(['Apo Island'])
        ->and(listedNames($agency, '?locality=ph'))->toBe(['Apo Island'])
        ->and(listedNames($agency, '?from=2027-03-01&to=2027-03-31&sort=name'))->toBe(['Apo Island', 'Japan Visa'])
        ->and(listedNames($agency, '?sort=price'))->toBe(['Apo Island', 'Bohol Countryside', 'Japan Visa'])
        ->and(listedNames($agency, '?sort=-price'))->toBe(['Japan Visa', 'Bohol Countryside', 'Apo Island'])
        ->and(listedNames($agency, '?type=tour&sort=departure'))->toBe(['Bohol Countryside', 'Apo Island']);

    callApi($agency, 'GET', 'listings?sort=cheapest')->assertUnprocessable()->assertJsonValidationErrors('sort');
    callApi($agency, 'GET', 'listings?from=2027-03-31&to=2027-03-01')->assertUnprocessable()->assertJsonValidationErrors('to');
});

test('a search finds listings of any type by name, and tours by the places they go, only those on sale', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $korea = listing($agency, 'Winter Escape', '39900.00', departsOn: '2027-01-10');
    listing($agency, 'Seoul Tourist Visa', '3000.00', ['item_type' => ItemType::Visa]);
    listing($agency, 'Bohol Countryside', '2500.00', departsOn: '2027-01-05');
    listing($agency, 'Seoul Draft', '100.00', ['item_status' => ItemStatus::Draft, 'published_at' => null]);
    withinTenant($agency, fn () => ItineraryStop::factory()->create(['item_id' => $korea->id, 'location' => 'Seoul', 'country_code' => 'KR']));

    expect(listedNames($agency, '?search=seoul&sort=name'))->toBe(['Seoul Tourist Visa', 'Winter Escape'])
        ->and(listedNames($agency, '?search=seoul&type=visa'))->toBe(['Seoul Tourist Visa'])
        ->and(listedNames($agency, '?search=%25'))->toBe([]);
});

test('an agency never shows another agency\'s listings, even one with the same slug and id', function () {
    $dumaguete = tenantOnDomain(tier: PlanTier::Basic);
    $tanjay = tenantOnDomain(tier: PlanTier::Basic);
    $ours = listing($dumaguete, 'Apo Island', '1299.00', ['slug' => 'island-day']);
    $theirs = listing($tanjay, 'Tanjay River Cruise', '800.00', ['slug' => 'island-day']);

    expect($ours->id)->toBe($theirs->id)
        ->and(listedNames($dumaguete))->toBe(['Apo Island']);
    callApi($dumaguete, 'GET', 'listings/island-day')->assertJsonPath('data.name', 'Apo Island');
});

test('a listing\'s page has its options, profile, photos, approved reviews and booking questions', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $tour = listing($agency, 'Apo Island', '1299.00', ['slug' => 'apo-island'], departsOn: '2027-03-10');
    withinTenant($agency, function () use ($tour) {
        Option::factory()->for($tour)->create(['name' => 'Retired seat', 'is_active' => false]);
        Media::factory()->for($tour)->featured()->create();
        Review::factory()->create(['item_id' => $tour->id, 'rating' => 5, 'title' => 'Turtles!']);
        Review::factory()->hidden()->create(['item_id' => $tour->id, 'title' => 'Hidden']);
        BookingQuestion::factory()->required()->create(['item_id' => $tour->id, 'label' => 'Passport number']);
    });

    $page = callApi($agency, 'GET', 'listings/apo-island')
        ->assertOk()
        ->assertJsonCount(1, 'data.options')
        ->assertJsonPath('data.options.0.price.amount_minor', 129900)
        ->assertJsonPath('data.profile.departs_on', '2027-03-10')
        ->assertJsonCount(1, 'data.media')
        ->assertJsonPath('data.media.0.featured', true)
        ->assertJsonCount(1, 'data.reviews')
        ->assertJsonPath('data.reviews.0.title', 'Turtles!')
        ->assertJsonPath('data.booking_questions.0.label', 'Passport number')
        ->assertJsonPath('data.booking_questions.0.required', true);

    expect($page->json('data.options.0.id'))->toBeInt();
});

test('an unknown or unpublished listing is not found', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    listing($agency, 'Draft Tour', '100.00', ['slug' => 'draft-tour', 'item_status' => ItemStatus::Pending]);

    callApi($agency, 'GET', 'listings/draft-tour')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    callApi($agency, 'GET', 'listings/no-such-tour')->assertNotFound();
});

test('a tour\'s itinerary lists every stop in order, and its map route only the stops with coordinates', function () {
    $agency = tenantOnDomain(tier: PlanTier::Advanced);
    $tour = listing($agency, 'Japan Discovery', '49900.00', ['slug' => 'japan'], departsOn: '2027-03-10');
    withinTenant($agency, function () use ($tour) {
        ItineraryStop::factory()->create(['item_id' => $tour->id, 'sequence' => 2, 'location' => 'Hokkaido', 'latitude' => null, 'longitude' => null]);
        ItineraryStop::factory()->create(['item_id' => $tour->id, 'sequence' => 3, 'location' => 'Okinawa', 'latitude' => '26.2124', 'longitude' => '127.6809']);
        ItineraryStop::factory()->create(['item_id' => $tour->id, 'sequence' => 1, 'location' => 'Tokyo', 'latitude' => '35.6762', 'longitude' => '139.6503']);
    });

    $itinerary = callApi($agency, 'GET', 'listings/japan')->assertOk()->json('data.itinerary');

    expect(collect($itinerary['stops'])->pluck('location')->all())->toBe(['Tokyo', 'Hokkaido', 'Okinawa'])
        ->and($itinerary['route'])->toBe([
            ['sequence' => 1, 'latitude' => 35.6762, 'longitude' => 139.6503],
            ['sequence' => 3, 'latitude' => 26.2124, 'longitude' => 127.6809],
        ]);
});

test('without the itinerary map the stops still show, but no route; a visa has no itinerary at all', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $tour = listing($agency, 'Japan Discovery', '49900.00', ['slug' => 'japan'], departsOn: '2027-03-10');
    listing($agency, 'Japan Visa', '3000.00', ['slug' => 'japan-visa', 'item_type' => ItemType::Visa]);
    withinTenant($agency, fn () => ItineraryStop::factory()->create(['item_id' => $tour->id, 'location' => 'Tokyo', 'latitude' => '35.6762', 'longitude' => '139.6503']));

    callApi($agency, 'GET', 'listings/japan')
        ->assertJsonPath('data.itinerary.stops.0.location', 'Tokyo')
        ->assertJsonPath('data.itinerary.route', null);
    callApi($agency, 'GET', 'listings/japan-visa')->assertJsonPath('data.itinerary', null);
});

test('availability gives seats left, rooms night by night, and nothing for what never runs out', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $hotel = listing($agency, 'Seaside Inn', '2000.00', ['slug' => 'seaside-inn', 'item_type' => ItemType::Hotel]);
    withinTenant($agency, function () use ($hotel) {
        $room = Option::factory()->nightly()->for($hotel)->create(['price' => Money::parse('2500.00', 'PHP')]);
        InventoryBatch::factory()->for($room)->create(['quantity' => 4]);
        $hotel->options()->where('id', '!=', $room->id)->update(['availability_mode' => AvailabilityMode::Unlimited]);
        seatOnTour(12)->item->update(['slug' => 'japan']);
    });

    callApi($agency, 'GET', 'listings/seaside-inn/availability?from=2027-01-10&to=2027-01-12')
        ->assertOk()
        ->assertJsonPath('data.0.availability', 'unlimited')
        ->assertJsonPath('data.0.available', null)
        ->assertJsonPath('data.1.availability', 'nightly')
        ->assertJsonPath('data.1.nights', [['date' => '2027-01-10', 'available' => 4], ['date' => '2027-01-11', 'available' => 4]]);
    callApi($agency, 'GET', 'listings/japan/availability?from=2026-12-01&to=2026-12-02')
        ->assertJsonPath('data.0.availability', 'capacity')
        ->assertJsonPath('data.0.available', 12);
});

test('availability counts each option of a tour on the day it departs', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    withinTenant($agency, function () {
        $tour = seatOnTour(12)->item;
        $tour->update(['slug' => 'japan']);
        InventoryBatch::factory()->for(Option::factory()->for($tour)->create(['price' => Money::parse('899.00', 'PHP')]))->create(['quantity' => 3]);
    });

    callApi($agency, 'GET', 'listings/japan/availability?from=2026-12-01&to=2026-12-02')
        ->assertOk()
        ->assertJsonPath('data.*.available', [12, 3]);
});

test('an inverted or too long date range is refused', function (string $query) {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    listing($agency, 'Seaside Inn', '2000.00', ['slug' => 'seaside-inn']);

    callApi($agency, 'GET', "listings/seaside-inn/availability?{$query}")->assertUnprocessable()->assertJsonValidationErrors('to');
})->with([
    'inverted' => 'from=2027-01-12&to=2027-01-10',
    'over 62 nights' => 'from=2027-01-01&to=2027-04-01',
]);

test('the catalog needs the plan\'s catalog', function () {
    callApi(tenantOnDomain(), 'GET', 'listings')->assertForbidden()->assertJsonPath('error.code', 'feature_not_in_plan');
});

test('browsing costs the same queries for two listings as for six', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $count = function () use ($agency): int {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        callApi($agency, 'GET', 'listings');

        return $queries;
    };

    foreach (range(1, 2) as $i) {
        listing($agency, "Tour {$i}", '100.00', departsOn: '2027-03-10');
    }
    callApi($agency, 'GET', 'listings'); // the plan's features are read once per run
    $withTwo = $count();

    foreach (range(3, 6) as $i) {
        listing($agency, "Tour {$i}", '100.00', departsOn: '2027-03-10');
    }

    expect($count())->toBe($withTwo);
});
