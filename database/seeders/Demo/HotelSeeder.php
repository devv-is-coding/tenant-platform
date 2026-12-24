<?php

namespace Database\Seeders\Demo;

use App\Enums\AvailabilityMode;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;

/**
 * Puts each agency's ten hotels on sale, each room sold by the night. The
 * hotels are made up; the places they are in are real.
 */
class HotelSeeder extends ListingSeeder
{
    public function run(): void
    {
        $this->inEachDemoAgency(function (Tenant $tenant, array $agency): void {
            foreach ($agency['hotels'] as $position => $hotel) {
                $details = [
                    'name' => $hotel['name'],
                    'description' => $this->describe($hotel['description'], [], $agency['policies']['hotel']),
                    'max_adults' => $hotel['max_adults'],
                    'amenities' => implode("\n", $hotel['amenities']),
                    'check_in_time' => '14:00',
                    'check_out_time' => '12:00',
                ];

                $this->publish($tenant, ItemType::Hotel, $details, $position + 5, function (User $writer, Item $item) use ($hotel): void {
                    foreach ($hotel['options'] as [$name, $price, $rooms]) {
                        $this->sell($writer, $item, AvailabilityMode::Nightly, $name, $price, $rooms, ['min_nights' => 1, 'max_nights' => 14]);
                    }

                    $this->picture($item, $hotel['photo'], $hotel['photo_description']);
                });
            }
        });
    }
}
