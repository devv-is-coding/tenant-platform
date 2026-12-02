<?php

use App\Actions\Catalog\SaveItineraryStopAction;
use App\Exceptions\GeocodingUnavailableException;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use App\Services\Geocoding\NominatimGeocoder;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| A tour's stops on the map (TS-3, defect 11: the legacy had coordinate
| columns and never filled one). Staff pick a stop, then click where it is on
| the map, or search for it by name; nothing is kept until they save.
|
| The page is the ItineraryMap feature (route middleware); saving checks it
| again in the policy, as Livewire's update requests skip the route's
| middleware. Searching goes through the server's cached geocoder, never
| from the browser. Leaflet and OpenStreetMap's tiles load from their CDN
| on this page only: no key, no package.
*/
new #[Title('Itinerary map')] class extends Component {
    #[Locked]
    public int $listing_id;

    /**
     * The stop being placed. Set only by choose(), never by the browser.
     */
    #[Locked]
    public ?int $stop_id = null;

    public string $latitude = '';

    public string $longitude = '';

    public string $place = '';

    /**
     * Mount the component on one of the agency's tours.
     */
    public function mount(int $listing): void
    {
        $this->authorize('viewAny', Item::class);

        $tour = Item::query()->findOrFail($listing);
        abort_unless($tour->item_type->allowsItinerary(), 404);

        $this->listing_id = $tour->id;
    }

    /**
     * Pick a stop to place, starting from where it is now.
     */
    public function choose(int $id): void
    {
        $this->authorize('mapStops', $this->tour);
        $stop = $this->stops->findOrFail($id);

        $this->resetErrorBag();
        $this->stop_id = $stop->id;
        $this->latitude = $stop->latitude ?? '';
        $this->longitude = $stop->longitude ?? '';
        $this->place = trim($stop->location.($stop->country_code ? ", {$stop->country_code}" : ''));
    }

    /**
     * Look the place up and move the pin there, unsaved.
     */
    public function find(NominatimGeocoder $geocoder): void
    {
        $this->authorize('mapStops', $this->tour);

        try {
            $found = $geocoder->find($this->place);
        } catch (GeocodingUnavailableException) {
            Flux::toast(variant: 'warning', text: __('The map search is busy. Try again in a moment, or click the map.'));

            return;
        }

        if ($found === null) {
            $this->addError('place', __('Nothing found for that. Try the city and country, or click the map.'));

            return;
        }

        $this->resetErrorBag('place');
        $this->latitude = (string) $found['latitude'];
        $this->longitude = (string) $found['longitude'];
        $this->dispatch('pin-moved', latitude: $found['latitude'], longitude: $found['longitude']);
    }

    /**
     * Save where the chosen stop is.
     */
    public function save(SaveItineraryStopAction $stops): void
    {
        $stop = $this->stops->findOrFail($this->stop_id);

        $this->resetErrorBag();
        $stops->placeOnMap(Auth::user(), $stop, $this->only('latitude', 'longitude'));

        $this->afterSaving(__(':stop is on the map.', ['stop' => $stop->location]));
    }

    /**
     * Take the chosen stop off the map.
     */
    public function clear(SaveItineraryStopAction $stops): void
    {
        $stop = $this->stops->findOrFail($this->stop_id);

        $stops->placeOnMap(Auth::user(), $stop, ['latitude' => null, 'longitude' => null]);

        $this->afterSaving(__(':stop is off the map.', ['stop' => $stop->location]));
    }

    /**
     * Get the agency of the current request.
     */
    #[Computed]
    public function agency(): Tenant
    {
        $agency = tenant();

        abort_unless($agency instanceof Tenant, 404);

        return $agency;
    }

    /**
     * Get the tour.
     */
    #[Computed]
    public function tour(): Item
    {
        return Item::query()->findOrFail($this->listing_id);
    }

    /**
     * Get the tour's stops in route order.
     *
     * @return Collection<int, ItineraryStop>
     */
    #[Computed]
    public function stops(): Collection
    {
        return $this->tour->itineraryStops()->get();
    }

    /**
     * Get the stops placed on the map, in route order, for the map to draw.
     *
     * @return list<array{id: int, number: int, label: string, latitude: float, longitude: float}>
     */
    #[Computed]
    public function points(): array
    {
        return $this->stops->values()
            ->map(fn (ItineraryStop $stop, int $index): ?array => $stop->latitude === null || $stop->longitude === null ? null : [
                'id' => $stop->id,
                'number' => $index + 1,
                'label' => $stop->location,
                'latitude' => (float) $stop->latitude,
                'longitude' => (float) $stop->longitude,
            ])
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Forget the chosen stop, redraw the map and say what happened.
     */
    private function afterSaving(string $message): void
    {
        $this->reset('stop_id', 'latitude', 'longitude', 'place');
        unset($this->stops, $this->points);
        $this->dispatch('points-changed', points: $this->points);
        Flux::toast(variant: 'success', text: $message);
    }
}; ?>

<div class="flex flex-col gap-8">
    @assets
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="" />
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
    @endassets

    <div>
        <flux:link :href="route('tenant.catalog.show', $listing_id)" wire:navigate class="text-sm">{{ $this->tour->name }}</flux:link>
        <flux:heading size="xl" level="1" class="mt-1">{{ __('Itinerary map') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Where each stop is, so the app can draw the route. Pick a stop, then click the map or search for the place.') }}</flux:text>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <div wire:ignore data-map class="h-[28rem] w-full overflow-hidden rounded-xl border border-zinc-200 dark:border-white/10" aria-label="{{ __('Map of the tour\'s stops') }}"></div>
        </div>

        <div class="flex flex-col gap-4">
            <flux:heading size="lg" level="2">{{ __('Stops') }}</flux:heading>

            @forelse ($this->stops as $stop)
                <flux:card @class(['flex flex-col gap-3 p-3!', 'ring-2 ring-accent' => $stop_id === $stop->id]) wire:key="stop-{{ $stop->id }}">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <span class="font-medium">{{ $loop->iteration }}. {{ $stop->location }}</span>
                            <flux:text size="sm">{{ $stop->latitude !== null ? __('On the map') : __('Not on the map yet') }}</flux:text>
                        </div>

                        @if ($stop_id !== $stop->id)
                            @can('mapStops', $this->tour)
                                <flux:button size="xs" variant="ghost" wire:click="choose({{ $stop->id }})">{{ __('Place') }}</flux:button>
                            @endcan
                        @endif
                    </div>

                    @if ($stop_id === $stop->id)
                        <form wire:submit="save" class="flex flex-col gap-3">
                            <flux:input.group>
                                <flux:input wire:model="place" :aria-label="__('Place to search for')" />
                                <flux:button wire:click="find" icon="magnifying-glass">{{ __('Find') }}</flux:button>
                            </flux:input.group>
                            <flux:error name="place" />

                            <div class="grid grid-cols-2 gap-2">
                                <flux:input wire:model="latitude" :label="__('Latitude')" inputmode="decimal" size="sm" />
                                <flux:input wire:model="longitude" :label="__('Longitude')" inputmode="decimal" size="sm" />
                            </div>

                            <div class="flex flex-wrap justify-end gap-2">
                                @if ($stop->latitude !== null)
                                    <flux:button size="sm" variant="ghost" wire:click="clear">{{ __('Take off the map') }}</flux:button>
                                @endif
                                <flux:button size="sm" type="submit" variant="primary">{{ __('Save') }}</flux:button>
                            </div>
                        </form>
                    @endif
                </flux:card>
            @empty
                <flux:text>{{ __('This tour has no stops yet. Add them on the listing\'s page.') }}</flux:text>
            @endforelse
        </div>
    </div>
</div>

@script
<script>
    const element = $wire.$el.querySelector('[data-map]');
    const map = L.map(element, { scrollWheelZoom: false }).setView([20, 0], 2);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    }).addTo(map);

    const placed = L.layerGroup().addTo(map);
    let pin = null;

    const draw = (points) => {
        placed.clearLayers();

        points.forEach((point) => {
            L.marker([point.latitude, point.longitude], { title: `${point.number}. ${point.label}` })
                .bindTooltip(`${point.number}. ${point.label}`)
                .addTo(placed);
        });

        if (points.length > 1) {
            L.polyline(points.map((point) => [point.latitude, point.longitude]), { weight: 3 }).addTo(placed);
        }

        if (points.length > 0) {
            map.fitBounds(L.latLngBounds(points.map((point) => [point.latitude, point.longitude])), { padding: [40, 40], maxZoom: 10 });
        }
    };

    const movePin = (latitude, longitude) => {
        if (pin === null) {
            pin = L.circleMarker([latitude, longitude], { radius: 9, weight: 3 }).addTo(map);
        } else {
            pin.setLatLng([latitude, longitude]);
        }

        map.panTo([latitude, longitude]);
    };

    map.on('click', (event) => {
        if (! $wire.stop_id) {
            return;
        }

        $wire.latitude = event.latlng.lat.toFixed(6);
        $wire.longitude = event.latlng.lng.toFixed(6);
        movePin(event.latlng.lat, event.latlng.lng);
    });

    $wire.$on('pin-moved', ({ latitude, longitude }) => movePin(latitude, longitude));

    $wire.$on('points-changed', ({ points }) => {
        if (pin !== null) {
            pin.remove();
            pin = null;
        }

        draw(points);
    });

    draw(@js($this->points));
</script>
@endscript
