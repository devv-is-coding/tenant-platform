<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\FindsPublishedListings;
use App\Enums\ItemType;
use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * The places the agency's tours go, for the app's Explore screen: every stop
 * of a published tour, once per place, the most visited first. Guests may
 * browse. `GET listings?locality=` with a place's name lists its tours.
 */
class DestinationController extends Controller
{
    use FindsPublishedListings;

    /**
     * A place is a stop's name, whatever its letter case. It has no picture of
     * its own, so it shows the newest tour's that goes there and has one.
     */
    public function __invoke(): JsonResponse
    {
        /** @var array<string, array{name: string, country_code: string|null, image_url: string|null, trips: int}> $destinations */
        $destinations = [];

        $this->published()
            ->where('item_type', ItemType::Tour)
            ->with(['featuredMedia', 'itineraryStops'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->each(function (Item $tour) use (&$destinations): void {
                foreach ($tour->itineraryStops->unique(fn ($stop): string => $this->placeKey($stop->location)) as $stop) {
                    $key = $this->placeKey($stop->location);
                    $destinations[$key] ??= ['name' => Str::squish($stop->location), 'country_code' => null, 'image_url' => null, 'trips' => 0];
                    $destinations[$key]['country_code'] ??= $stop->country_code;
                    $destinations[$key]['image_url'] ??= $tour->featuredMedia?->url();
                    $destinations[$key]['trips']++;
                }
            });

        return response()->json([
            'data' => collect($destinations)->sortBy([['trips', 'desc'], ['name', 'asc']])->values()->all(),
        ]);
    }

    private function placeKey(string $location): string
    {
        return Str::lower(Str::squish($location));
    }
}
