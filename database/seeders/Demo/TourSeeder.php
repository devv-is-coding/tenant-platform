<?php

namespace Database\Seeders\Demo;

use App\Actions\Catalog\SaveItineraryStopAction;
use App\Enums\AvailabilityMode;
use App\Enums\ItemType;
use App\Enums\PlanFeature;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Date;

/**
 * Puts each agency's ten tours on sale, each departing two weeks or more
 * after the day it is seeded. Where the agency's plan has the itinerary map,
 * the stops are placed on it.
 */
class TourSeeder extends ListingSeeder
{
    public function run(SaveItineraryStopAction $saveStop): void
    {
        $this->inEachDemoAgency(function (Tenant $tenant, array $agency) use ($saveStop): void {
            $onMap = $tenant->hasFeature(PlanFeature::ItineraryMap);

            foreach ($agency['tours'] as $position => $tour) {
                $departsOn = Date::today('Asia/Manila')->addDays($tour['departs_in']);

                if (isset($tour['weekday']) && ! $departsOn->is($tour['weekday'])) {
                    $departsOn = $departsOn->next($tour['weekday']);
                }

                $details = [
                    'name' => $tour['name'],
                    'description' => $this->describe($tour['description'], $tour['exclusions'], $agency['policies']['tour']),
                    'max_adults' => $tour['max_adults'],
                    'max_kids' => $tour['max_kids'],
                    'baggage_allowance_kg' => $tour['baggage'],
                    'meeting_point' => $tour['meeting_point'],
                    'inclusions' => implode("\n", $tour['inclusions']),
                    'departs_on' => $departsOn->toDateString(),
                    'returns_on' => $departsOn->addDays($tour['days'] - 1)->toDateString(),
                ];

                $this->publish($tenant, ItemType::Tour, $details, $position, function (User $writer, Item $item) use ($tour, $departsOn, $saveStop, $onMap): void {
                    foreach ($tour['stops'] as [$location, $day, $latitude, $longitude]) {
                        $date = $departsOn->addDays($day - 1)->toDateString();
                        $stop = $saveStop->add($writer, $item, ['location' => $location, 'country_code' => 'PH', 'starts_on' => $date, 'ends_on' => $date]);

                        if ($onMap) {
                            $saveStop->placeOnMap($writer, $stop, ['latitude' => $latitude, 'longitude' => $longitude]);
                        }
                    }

                    foreach ($tour['options'] as [$name, $price, $units]) {
                        $this->sell($writer, $item, AvailabilityMode::Capacity, $name, $price, $units);
                    }

                    $this->picture($item, $tour['photo'], $tour['photo_description']);
                });
            }
        });
    }
}
