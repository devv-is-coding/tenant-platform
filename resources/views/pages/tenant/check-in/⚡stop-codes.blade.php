<?php

use App\Enums\ItemType;
use App\Models\CheckIn;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The guide's stop code (TS-5, the tour direction): at each stop the guide
| picks the stop and when the group is there (now, unless set), and Generate
| QR opens the code full screen in a new tab (stop-qr), where the group scans
| it in the agency's app for five minutes.
|
| Needs QrCheckIn, on the route and again here, as Livewire's requests skip
| the route's middleware.
*/
new #[Title('Tour stop codes')] class extends Component {
    /**
     * The tour chosen, an item id, or empty.
     */
    #[Url(except: '')]
    public string $tour = '';

    /**
     * The stop chosen, an itinerary stop id, or empty.
     */
    #[Url(except: '')]
    public string $stop = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('showStopCodes', CheckIn::class);
    }

    /**
     * Forget the stop when another tour is chosen.
     */
    public function updatedTour(): void
    {
        $this->reset('stop');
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
     * Get the agency's tours that have stops, by name.
     *
     * @return Collection<int, Item>
     */
    #[Computed]
    public function tours(): Collection
    {
        return Item::query()
            ->where('item_type', ItemType::Tour)
            ->whereHas('itineraryStops')
            ->orderBy('name')
            ->get();
    }

    /**
     * Get the chosen tour's stops in route order.
     *
     * @return Collection<int, ItineraryStop>
     */
    #[Computed]
    public function stops(): Collection
    {
        return $this->tour === ''
            ? new Collection
            : ItineraryStop::query()->where('item_id', (int) $this->tour)->orderBy('sequence')->get();
    }

    /**
     * Get the chosen stop, if it is on the chosen tour.
     */
    #[Computed]
    public function chosenStop(): ?ItineraryStop
    {
        return $this->stop === '' ? null : $this->stops->firstWhere('id', (int) $this->stop);
    }
}; ?>

<div class="flex flex-col gap-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Tour stop codes') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Pick the stop and when the group is there, then generate its QR: guests scan it in the app to check in, for five minutes. Set a later time to let a group scan before it leaves for somewhere with no signal.') }}</flux:text>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    <div class="flex flex-col gap-3 sm:flex-row">
        <flux:select wire:model.live="tour" :label="__('Tour')" class="sm:max-w-sm">
            <flux:select.option value="">{{ __('Choose a tour…') }}</flux:select.option>
            @foreach ($this->tours as $tourOption)
                <flux:select.option :value="$tourOption->id" wire:key="tour-{{ $tourOption->id }}">{{ $tourOption->name }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($tour !== '')
            <flux:select wire:model.live="stop" :label="__('Stop')" class="sm:max-w-sm">
                <flux:select.option value="">{{ __('Choose a stop…') }}</flux:select.option>
                @foreach ($this->stops as $stopOption)
                    <flux:select.option :value="$stopOption->id" wire:key="stop-{{ $stopOption->id }}">{{ $loop->iteration }}. {{ $stopOption->location }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    @if ($this->tours->isEmpty())
        <flux:text>{{ __('No tour has stops yet. Add them on the tour\'s page in the catalog.') }}</flux:text>
    @endif

    @if ($this->chosenStop)
        {{-- The stop time is the guide's local time today, sent as a Unix time, so the server needs no time zone. --}}
        <flux:card
            class="flex w-full max-w-md flex-col gap-4"
            wire:key="generate-{{ $this->chosenStop->id }}"
            x-data="{
                time: new Date().toTimeString().slice(0, 5),
                generate() {
                    const [hours, minutes] = this.time.split(':').map(Number);
                    const at = new Date();
                    at.setHours(hours, minutes, 0, 0);
                    window.open(this.$root.dataset.qrUrl + '?at=' + Math.floor(at.getTime() / 1000), '_blank');
                },
            }"
            data-qr-url="{{ route('tenant.check-in.stops.qr', $this->chosenStop) }}"
            data-test="stop-code"
        >
            <flux:heading size="lg" level="2">{{ $this->chosenStop->location }}</flux:heading>

            <flux:input type="time" x-model="time" :label="__('Stop time')" :description="__('When the group is at this stop, today. Check-ins are recorded at this time.')" required />

            <flux:button variant="primary" icon="qr-code" x-on:click="generate" x-bind:disabled="! time" data-test="generate-qr">{{ __('Generate QR') }}</flux:button>
        </flux:card>
    @endif
</div>
