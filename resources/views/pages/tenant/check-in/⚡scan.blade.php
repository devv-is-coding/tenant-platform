<?php

use App\Models\Booking;
use App\Models\CheckIn;
use App\Models\Tenant;
use App\Services\Fulfilment\FulfilmentService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| The desk scanner (TS-5, the hotel direction): staff scan the booking code
| the guest's app shows, and the guest is checked in. A handheld scanner
| types the code and presses Enter; on a phone or tablet whose browser can
| read QR codes, the camera does the same. Nothing is installed for it.
|
| FulfilmentService checks the code (this agency's signature, a booking's,
| not expired) and the booking (approved, not yet checked in) under the
| booking's lock, and records who scanned. Needs QrCheckIn, on the route and
| again here, as Livewire's requests skip the route's middleware.
*/
new #[Title('Check-in')] class extends Component {
    public string $code = '';

    /**
     * The booking last checked in here, to show who came in. Set only by
     * scan(), never by the browser.
     */
    #[Locked]
    public ?int $checked_in_booking_id = null;

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('scan', CheckIn::class);
    }

    /**
     * Check in the guest whose code was scanned.
     */
    public function scan(FulfilmentService $fulfilment): void
    {
        $this->authorize('scan', CheckIn::class);
        $this->resetErrorBag();
        $this->checked_in_booking_id = null;

        $this->validate(['code' => ['required', 'string', 'max:2000']], ['code.required' => __('Scan or type the guest\'s booking code.')]);

        $checkIn = $fulfilment->checkInWithBookingQr(trim($this->code), Auth::user());

        $this->reset('code');
        $this->checked_in_booking_id = $checkIn->booking_id;
        unset($this->checkedIn);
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
     * Get the booking last checked in here, with its lines.
     */
    #[Computed]
    public function checkedIn(): ?Booking
    {
        return $this->checked_in_booking_id === null ? null : Booking::query()->with('lines')->find($this->checked_in_booking_id);
    }
}; ?>

<div class="flex flex-col gap-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Check-in') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Scan the booking code the guest\'s app shows. A code works once, and only at this agency.') }}</flux:text>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    <div class="grid gap-6 lg:grid-cols-2">
        <flux:card class="flex flex-col gap-4">
            <form wire:submit="scan" class="flex flex-col gap-4">
                <flux:input wire:model="code" :label="__('Booking code')" :description="__('A handheld scanner fills this in and checks the guest in.')" autofocus autocomplete="off" />

                <flux:error name="qr" />
                <flux:error name="booking" />

                <div class="flex flex-wrap justify-end gap-2">
                    <flux:button type="button" icon="camera" data-camera-toggle hidden>{{ __('Use the camera') }}</flux:button>
                    <flux:button type="submit" variant="primary">{{ __('Check in') }}</flux:button>
                </div>
            </form>

            <div wire:ignore>
                <video data-camera class="hidden w-full rounded-lg bg-black" muted playsinline></video>
            </div>
        </flux:card>

        @if ($this->checkedIn)
            <flux:card class="flex flex-col gap-3" data-test="checked-in">
                <flux:callout variant="success" icon="check-circle" :heading="__(':reference is checked in.', ['reference' => $this->checkedIn->reference])" />

                <div>
                    <span class="font-medium"><x-tenant.masked>{{ $this->checkedIn->customer_name }}</x-tenant.masked></span>
                    @foreach ($this->checkedIn->lines as $line)
                        <flux:text size="sm" wire:key="line-{{ $line->id }}">{{ $line->item_name }} · {{ $line->option_name }}@if ($line->starts_on) · {{ $line->starts_on->toFormattedDateString() }}@endif</flux:text>
                    @endforeach
                </div>

                <flux:link :href="route('tenant.bookings.show', $this->checkedIn->id)" wire:navigate class="text-sm">{{ __('Open the booking') }}</flux:link>
            </flux:card>
        @endif
    </div>
</div>

@script
<script>
    const toggle = $wire.$el.querySelector('[data-camera-toggle]');
    const video = $wire.$el.querySelector('[data-camera]');

    if ('BarcodeDetector' in window && navigator.mediaDevices?.getUserMedia) {
        toggle.hidden = false;
        const detector = new BarcodeDetector({ formats: ['qr_code'] });
        let stream = null;

        const stop = () => {
            stream?.getTracks().forEach((track) => track.stop());
            stream = null;
            video.classList.add('hidden');
        };

        const look = async () => {
            if (stream === null) {
                return;
            }

            const [found] = await detector.detect(video).catch(() => []);

            if (found?.rawValue) {
                stop();
                $wire.code = found.rawValue;
                $wire.scan();

                return;
            }

            requestAnimationFrame(look);
        };

        toggle.addEventListener('click', async () => {
            if (stream !== null) {
                stop();

                return;
            }

            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).catch(() => null);

            if (stream === null) {
                return;
            }

            video.srcObject = stream;
            video.classList.remove('hidden');
            await video.play();
            look();
        });
    }
</script>
@endscript
