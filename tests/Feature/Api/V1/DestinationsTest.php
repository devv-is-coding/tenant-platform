<?php

use App\Enums\ItemStatus;
use App\Enums\PlanTier;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Tenant;

/**
 * A tour stopping at the places given, in order, inside the agency.
 *
 * @param  list<string>  $places
 * @param  array<string, mixed>  $attributes
 */
function tourTo(Tenant $agency, array $places, array $attributes = [], bool $pictured = false): Item
{
    return withinTenant($agency, function () use ($places, $attributes, $pictured): Item {
        $tour = Item::factory()->published()->create($attributes);

        foreach ($places as $index => $place) {
            ItineraryStop::factory()->create(['item_id' => $tour->id, 'sequence' => $index + 1, 'location' => $place, 'country_code' => 'JP']);
        }

        if ($pictured) {
            Media::factory()->for($tour)->featured()->create();
        }

        return $tour;
    });
}

test('guests see each place once, the most visited first, with its trips and its newest pictured tour\'s photo', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    tourTo($agency, ['Tokyo', 'Osaka'], ['slug' => 'old', 'published_at' => '2026-01-01'], pictured: true);
    tourTo($agency, ['Kyoto', 'tokyo ', 'Tokyo'], ['slug' => 'new', 'published_at' => '2026-06-01'], pictured: true);
    tourTo($agency, ['Nara'], ['slug' => 'plain', 'published_at' => '2026-03-01']);
    $photo = fn (string $slug): string => callApi($agency, 'GET', "listings/{$slug}")->json('data.image_url');

    callApi($agency, 'GET', 'destinations')->assertOk()->assertExactJson(['data' => [
        ['name' => 'tokyo', 'country_code' => 'JP', 'image_url' => $photo('new'), 'trips' => 2],
        ['name' => 'Kyoto', 'country_code' => 'JP', 'image_url' => $photo('new'), 'trips' => 1],
        ['name' => 'Nara', 'country_code' => 'JP', 'image_url' => null, 'trips' => 1],
        ['name' => 'Osaka', 'country_code' => 'JP', 'image_url' => $photo('old'), 'trips' => 1],
    ]]);
});

test('a tour not on sale, a deleted stop and another agency\'s tour add no destination', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    tourTo($agency, ['Draft Town'], ['item_status' => ItemStatus::Draft, 'published_at' => null]);
    tourTo($agency, ['Retired Town'], ['is_active' => false]);
    $tour = tourTo($agency, ['Cancelled Town', 'Tokyo']);
    withinTenant($agency, fn () => $tour->itineraryStops()->where('location', 'Cancelled Town')->first()->delete());
    tourTo(tenantOnDomain(tier: PlanTier::Basic), ['Elsewhere']);

    callApi($agency, 'GET', 'destinations')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Tokyo');
});

test('destinations need the plan\'s catalog', function () {
    callApi(tenantOnDomain(), 'GET', 'destinations')->assertForbidden()->assertJsonPath('error.code', 'feature_not_in_plan');
});
