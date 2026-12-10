<?php

use App\Enums\ItemStatus;
use App\Models\CheckIn;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use App\Services\Fulfilment\QrCodeSvg;
use App\Services\Fulfilment\QrTokenSigner;
use App\ValueObjects\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| The guide's tour stop QR, full screen and on its own (TS-5). Generate QR on
| the stop codes page opens it in a new tab with the stop and its stop time.
| The code is signed once, when the page opens, and the whole group scans it
| for five minutes (QrTokenSigner); each check-in is recorded at the stop time,
| so a group can scan before it leaves for somewhere with no signal.
|
| When the five minutes are up a phone closes the tab, and a bigger screen
| turns into the showcase: the agency's published listings, one at a time.
|
| Needs QrCheckIn, on the route and again in every action.
*/
new #[Layout('layouts::kiosk'), Title('Tour stop QR')] class extends Component {
    /**
     * How far from now the stop time may be, either way.
     */
    private const STOP_TIME_RANGE_HOURS = 12;

    /**
     * How many listings the showcase cycles through.
     */
    private const SHOWCASE_SIZE = 12;

    #[Locked]
    public int $stopId;

    /**
     * When the guests are at the stop, as a Unix time.
     */
    #[Locked]
    public int $stopTime;

    /**
     * When the page signed its code, as a Unix time.
     */
    #[Locked]
    public int $signedAt;

    /**
     * The signed code the QR shows.
     */
    #[Locked]
    public string $code;

    /**
     * Whether the code ran out and the page is showing the listings.
     */
    public bool $showingShowcase = false;

    /**
     * Sign the stop's code for the stop time in the link, or now.
     */
    public function mount(ItineraryStop $stop): void
    {
        $this->authorize('showStopCodes', CheckIn::class);

        $requested = request()->query('at');
        $stopTime = is_string($requested) && ctype_digit($requested) ? Carbon::createFromTimestamp((int) $requested) : now();

        abort_if(abs($stopTime->diffInHours(now())) > self::STOP_TIME_RANGE_HOURS, 422, __('The stop time must be within :hours hours of now.', ['hours' => self::STOP_TIME_RANGE_HOURS]));

        $this->stopId = $stop->id;
        $this->stopTime = $stopTime->getTimestamp();
        $this->signedAt = now()->getTimestamp();
        $this->code = app(QrTokenSigner::class)->forStop($stop, $stopTime);
    }

    /**
     * Turn the page into the showcase, once the code has run out.
     */
    public function showShowcase(): void
    {
        $this->authorize('showStopCodes', CheckIn::class);

        if ($this->secondsLeft() === 0) {
            $this->showingShowcase = true;
        }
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

    #[Computed]
    public function stop(): ItineraryStop
    {
        return ItineraryStop::query()->findOrFail($this->stopId);
    }

    /**
     * How long the code has left, in whole seconds.
     */
    public function secondsLeft(): int
    {
        return max(0, $this->signedAt + QrTokenSigner::STOP_TTL_SECONDS - now()->getTimestamp());
    }

    /**
     * How many guests checked in at the stop since the code was signed.
     */
    #[Computed]
    public function checkedIn(): int
    {
        return CheckIn::query()
            ->where('itinerary_stop_id', $this->stopId)
            ->where('created_at', '>=', Carbon::createFromTimestamp($this->signedAt))
            ->count();
    }

    public function codeSvg(): string
    {
        return app(QrCodeSvg::class)->render($this->code);
    }

    /**
     * The agency's published listings with a featured image, each with the
     * price of its cheapest active option.
     *
     * @return list<array{name: string, type: string, image: string, from_price: string|null}>
     */
    #[Computed]
    public function showcase(): array
    {
        $currency = (string) $this->agency->currency;

        return array_values(Item::query()
            ->where('item_status', ItemStatus::Published)
            ->where('is_active', true)
            ->whereHas('featuredMedia')
            ->with('featuredMedia')
            ->withMin(['options as lowest_price_minor' => fn (Builder $options) => $options->where('is_active', true)], 'price_minor')
            ->latest('published_at')
            ->limit(self::SHOWCASE_SIZE)
            ->get()
            ->map(function (Item $item) use ($currency): array {
                $lowest = $item->getAttribute('lowest_price_minor');

                return [
                    'name' => $item->name,
                    'type' => $item->item_type->label(),
                    'image' => (string) $item->featuredMedia?->url(),
                    'from_price' => is_numeric($lowest) ? Money::ofMinor((int) $lowest, $currency)->format() : null,
                ];
            })
            ->all());
    }
}; ?>

<div class="min-h-svh">
    @if (! $showingShowcase)
        <div
            class="flex min-h-svh flex-col items-center justify-center gap-5 p-6 text-center"
            wire:poll.5s
            data-seconds-left="{{ $this->secondsLeft() }}"
            {{--
                Nothing in this x-data changes between renders, so the poll that refreshes the count
                never restarts the timer. It reads the seconds left once, turns them into a deadline on
                this device's clock, and shows the time to it. What Alpine writes is wire:ignore'd, so
                the poll does not write over it either.
            --}}
            x-data="{
                deadline: 0,
                secondsLeft: 0,
                ticker: null,
                retry: null,
                stopTime: new Date(@js($stopTime) * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }),
                get clock() {
                    return Math.floor(this.secondsLeft / 60) + ':' + String(this.secondsLeft % 60).padStart(2, '0');
                },
                init() {
                    this.deadline = Date.now() + Number(this.$root.dataset.secondsLeft) * 1000;
                    this.tick();
                    this.ticker = setInterval(() => this.tick(), 250);
                },
                tick() {
                    this.secondsLeft = Math.max(0, Math.ceil((this.deadline - Date.now()) / 1000));

                    if (this.secondsLeft === 0 && this.retry === null) {
                        clearInterval(this.ticker);
                        this.finish();
                    }
                },
                finish() {
                    if (window.matchMedia('(max-width: 1023px)').matches) {
                        this.retry = 0;
                        window.close();
                        setTimeout(() => window.location.assign(@js(route('tenant.check-in.stops', ['tour' => $this->stop->item_id, 'stop' => $stopId]))), 300);

                        return;
                    }

                    // The server switches only once its own clock says the code ran out, so ask until it does.
                    $wire.showShowcase();
                    this.retry = setInterval(() => $wire.showShowcase(), 1000);
                },
                destroy() {
                    clearInterval(this.ticker);
                    clearInterval(this.retry);
                },
            }"
            data-test="stop-qr"
        >
            <flux:text class="text-sm uppercase tracking-widest">{{ $this->agency->name }}</flux:text>
            <flux:heading size="xl" level="1">{{ $this->stop->location }}</flux:heading>
            <flux:text>{{ __('Stop time') }} <span class="font-medium text-zinc-800 dark:text-white" x-text="stopTime" wire:ignore></span></flux:text>

            <div class="size-[min(80vw,56svh)] rounded-xl bg-white p-3 [&>svg]:size-full">{!! $this->codeSvg() !!}</div>

            <div class="font-mono text-5xl font-semibold tabular-nums text-zinc-800 dark:text-white" x-text="clock" wire:ignore aria-live="off" data-test="countdown">{{ intdiv($this->secondsLeft(), 60) }}:{{ str_pad((string) ($this->secondsLeft() % 60), 2, '0', STR_PAD_LEFT) }}</div>

            <flux:text class="max-w-md">
                {{ __('Scan this in the app to check in here. It works for five minutes.') }}
                <span class="font-medium text-zinc-800 dark:text-white" data-test="checked-in">{{ trans_choice(':count guest checked in.|:count guests checked in.', $this->checkedIn) }}</span>
            </flux:text>
        </div>
    @else
        @php($listings = $this->showcase)

        <div
            class="relative flex min-h-svh flex-col justify-end overflow-hidden bg-zinc-950"
            x-data="{ index: 0, count: @js(count($listings)), init() { if (this.count > 1) { setInterval(() => this.index = (this.index + 1) % this.count, 6000); } } }"
            data-test="showcase"
        >
            @forelse ($listings as $listing)
                <div
                    class="absolute inset-0 transition-opacity duration-1000"
                    style="opacity: {{ $loop->first ? 1 : 0 }}"
                    :style="{ opacity: index === {{ $loop->index }} ? 1 : 0 }"
                    wire:key="showcase-{{ $loop->index }}"
                >
                    <img src="{{ $listing['image'] }}" alt="" class="size-full object-cover" x-on:error="$el.remove()" />
                    <div class="absolute inset-0 bg-linear-to-t from-black/85 via-black/20 to-transparent"></div>

                    <div class="absolute inset-x-0 bottom-0 flex flex-col gap-2 p-8 text-white lg:p-16">
                        <p class="text-sm uppercase tracking-widest text-white/80">{{ $this->agency->name }} · {{ $listing['type'] }}</p>
                        <div class="font-serif text-4xl font-semibold lg:text-6xl">{{ $listing['name'] }}</div>
                        @if ($listing['from_price'] !== null)
                            <p class="text-xl text-white/90 lg:text-2xl">{{ __('From :price', ['price' => $listing['from_price']]) }}</p>
                        @endif
                    </div>
                </div>
            @empty
                <div class="flex min-h-svh flex-col items-center justify-center gap-3 p-8 text-center text-white">
                    <div class="font-serif text-5xl font-semibold">{{ $this->agency->name }}</div>
                    <p class="text-xl text-white/80">{{ __('Thank you for travelling with us.') }}</p>
                </div>
            @endforelse

            <div class="absolute end-4 top-4">
                <flux:button size="sm" variant="ghost" class="text-white/70! hover:text-white!" :href="route('tenant.check-in.stops', ['tour' => $this->stop->item_id, 'stop' => $stopId])">{{ __('New code for this stop') }}</flux:button>
            </div>
        </div>
    @endif
</div>
