<?php

use App\Enums\ItemType;
use App\Models\CheckIn;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use App\Services\Fulfilment\QrCodeSvg;
use App\Services\Fulfilment\QrTokenSigner;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The guide's stop code (TS-5, the tour direction): at each stop the guide
| shows this page and guests scan it in the agency's app to check in there.
| The code is signed for this stop and lives 30 seconds (QrTokenSigner), so
| the page signs a new one every 20, and a photo of it is useless later.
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

    /**
     * Get the stop's code, freshly signed, as an SVG QR image. Signed again on
     * every render, which the page's poll brings every 20 seconds.
     */
    public function codeSvg(): ?string
    {
        $this->authorize('showStopCodes', CheckIn::class);

        $stop = $this->chosenStop;

        return $stop === null ? null : app(QrCodeSvg::class)->render(app(QrTokenSigner::class)->forStop($stop));
    }
}; ?>

<div class="flex flex-col gap-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Tour stop codes') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Show this at each stop: guests scan it in the app to check in there. It changes every 20 seconds, so only someone at the stop can use it.') }}</flux:text>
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
        <flux:card class="mx-auto flex w-full max-w-md flex-col items-center gap-4" wire:poll.20s data-test="stop-code">
            <flux:heading size="lg" level="2">{{ $this->chosenStop->location }}</flux:heading>
            <div class="w-full max-w-80 [&>svg]:h-auto [&>svg]:w-full">{!! $this->codeSvg() !!}</div>
            <flux:text size="sm">{{ __('Changes every 20 seconds.') }}</flux:text>
        </flux:card>
    @endif
</div>
