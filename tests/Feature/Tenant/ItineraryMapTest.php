<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Open the tour's map as the user, from within the agency.
 */
function tourMap(Tenant $tenant, User $user, Item $tour): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.catalog.map', ['listing' => $tour->id]);
}

/**
 * A published tour with one stop, Sapporo, not yet on the map. Call inside
 * the agency.
 *
 * @return array{0: Item, 1: ItineraryStop}
 */
function tourWithUnplacedStop(): array
{
    $tour = Item::factory()->published()->create();
    $stop = ItineraryStop::factory()->for($tour)->create(['location' => 'Sapporo', 'country_code' => 'JP', 'latitude' => null, 'longitude' => null]);

    return [$tour, $stop];
}

test('the map is part of Itinerary map: an agency without it is refused the page', function (?PlanTier $tier, int $status) {
    $tenant = tenantOnDomain(tier: $tier);
    [$tour] = withinTenant($tenant, fn (): array => tourWithUnplacedStop());

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/catalog/{$tour->id}/map")
        ->assertStatus($status);
})->with([
    'on Advanced' => [PlanTier::Advanced, 200],
    'on Basic' => [PlanTier::Basic, 403],
]);

test('searching asks the geocoder from the server, once per place, with a real User-Agent and no key', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([['lat' => '43.0618', 'lon' => '141.3545', 'display_name' => 'Sapporo, Hokkaido, Japan']])]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    [$tour, $stop] = withinTenant($tenant, fn (): array => tourWithUnplacedStop());

    tourMap($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $tour)
        ->call('choose', $stop->id)
        ->assertSet('place', 'Sapporo, JP')
        ->call('find')
        ->assertSet('latitude', '43.0618')
        ->assertDispatched('pin-moved')
        ->call('choose', $stop->id)
        ->call('find')
        ->assertSet('longitude', '141.3545');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('User-Agent', 'TenantPlatform/1.0 (staff itinerary map)')
        && $request['q'] === 'Sapporo, JP'
        && ! isset($request['key']));
});

test('a coordinate off the globe is refused, and a real one is saved on a published tour', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    [$tour, $stop] = withinTenant($tenant, fn (): array => tourWithUnplacedStop());

    $page = tourMap($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $tour)
        ->call('choose', $stop->id)
        ->set(['latitude' => '91', 'longitude' => '141.3545'])
        ->call('save')
        ->assertHasErrors(['latitude' => 'The latitude must be between -90 and 90.']);

    $page->set(['latitude' => '43.0618', 'longitude' => '141.3545'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('points-changed');

    expect($stop->fresh()?->only(['latitude', 'longitude']))->toBe(['latitude' => '43.061800', 'longitude' => '141.354500']);
});

test('a longitude off the globe is refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    [$tour, $stop] = withinTenant($tenant, fn (): array => tourWithUnplacedStop());

    tourMap($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $tour)
        ->call('choose', $stop->id)
        ->set(['latitude' => '43.0618', 'longitude' => '-181'])
        ->call('save')
        ->assertHasErrors(['longitude' => 'The longitude must be between -180 and 180.']);

    expect($stop->fresh()?->latitude)->toBeNull();
});

test('a place the geocoder cannot find says so', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([])]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    [$tour, $stop] = withinTenant($tenant, fn (): array => tourWithUnplacedStop());

    tourMap($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $tour)
        ->call('choose', $stop->id)
        ->set('place', 'Nowhere at all')
        ->call('find')
        ->assertHasErrors(['place' => 'Nothing found for that. Try the city and country, or click the map.']);
});

test('a visa has no map', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $visa = withinTenant($tenant, fn (): Item => Item::factory()->visa()->create());

    tourMap($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $visa)->assertNotFound();
});
