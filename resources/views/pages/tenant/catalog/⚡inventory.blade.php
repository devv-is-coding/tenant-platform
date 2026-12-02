<?php

use App\Actions\Inventory\AddInventoryBatchAction;
use App\Enums\InventoryBatchReason;
use App\Enums\PlanFeature;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\Option;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Inventory\AvailabilityService;
use App\ValueObjects\DateRange;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| An option's stock (TS-2): a month's calendar of what is left each day, and
| the batches that make up the stock, newest first. Staff add a batch to put
| units in, or take them out with a correction or for maintenance, from a
| date, to a date, or for good; a batch is never changed once written.
|
| Adding a batch needs Inventory; the calendar stays readable on every tier.
| A per-night option counts each night; a fixed-capacity one, such as a
| tour's seats, counts each departure date.
*/
new #[Title('Stock')] class extends Component {
    #[Locked]
    public int $listing_id;

    #[Locked]
    public int $option_id;

    /**
     * The month the calendar shows, as "Y-m".
     */
    #[Url]
    public string $month = '';

    public string $quantity = '';

    public int $reason = 1;

    public string $effective_from = '';

    public string $effective_to = '';

    public string $notes = '';

    /**
     * Mount the component on one of the listing's stocked options.
     */
    public function mount(int $listing, int $option): void
    {
        $this->authorize('viewAny', InventoryBatch::class);

        $stocked = Option::query()->where('item_id', Item::query()->findOrFail($listing)->id)->findOrFail($option);
        abort_unless($stocked->availability_mode->consumesInventory(), 404);

        $this->listing_id = $listing;
        $this->option_id = $stocked->id;
        $this->month = $this->validMonth($this->month)->format('Y-m');
    }

    /**
     * Show the month before or after.
     */
    public function moveMonth(int $by): void
    {
        $this->month = $this->validMonth($this->month)->addMonths($by)->format('Y-m');
        unset($this->calendar);
    }

    /**
     * Open the add-stock form.
     */
    public function openBatch(): void
    {
        $this->authorize('create', InventoryBatch::class);

        $this->resetErrorBag();
        $this->reset('quantity', 'reason', 'effective_from', 'effective_to', 'notes');

        Flux::modal('add-batch')->show();
    }

    /**
     * Add the batch the form describes.
     */
    public function addBatch(AddInventoryBatchAction $batches): void
    {
        $this->resetErrorBag();
        $batch = $batches->handle(Auth::user(), $this->option, $this->only('quantity', 'reason', 'effective_from', 'effective_to', 'notes'));

        $this->reset('quantity', 'reason', 'effective_from', 'effective_to', 'notes');
        unset($this->calendar, $this->batches, $this->adders);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: $batch->quantity > 0
            ? __(':count units added.', ['count' => $batch->quantity])
            : __(':count units taken out.', ['count' => abs($batch->quantity)]));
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
     * Get the listing the option belongs to.
     */
    #[Computed]
    public function listing(): Item
    {
        return Item::query()->findOrFail($this->listing_id);
    }

    /**
     * Get the option whose stock this is.
     */
    #[Computed]
    public function option(): Option
    {
        return Option::query()->where('item_id', $this->listing_id)->findOrFail($this->option_id);
    }

    /**
     * Get the month's days, each with what it holds, led by blanks so the
     * first day falls under its weekday (weeks start on Monday).
     *
     * @return list<array{night: CarbonImmutable, capacity: int, held: int, available: int}|null>
     */
    #[Computed]
    public function calendar(): array
    {
        $first = $this->validMonth($this->month);
        $nights = app(AvailabilityService::class)->nightlyBreakdown($this->option, DateRange::of($first, $first->addMonth()));

        return [...array_fill(0, $first->dayOfWeekIso - 1, null), ...$nights];
    }

    /**
     * Get the option's batches, newest first.
     *
     * @return Collection<int, InventoryBatch>
     */
    #[Computed]
    public function batches(): Collection
    {
        return $this->option->inventoryBatches()->latest('id')->get();
    }

    /**
     * Get the names of the staff who added the batches, by user id.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function adders(): array
    {
        return User::withTrashed()
            ->whereIn('id', $this->batches->pluck('added_by')->filter()->unique())
            ->get()
            ->mapWithKeys(fn (User $user): array => [$user->id => $user->full_name])
            ->all();
    }

    /**
     * Read the month, or this month for anything that is not one.
     */
    private function validMonth(string $month): CarbonImmutable
    {
        $parsed = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? CarbonImmutable::createFromFormat('!Y-m', $month) : null;

        return $parsed ?: CarbonImmutable::now()->startOfMonth();
    }
}; ?>

<div class="flex flex-col gap-8">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:link :href="route('tenant.catalog.show', $listing_id)" wire:navigate class="text-sm">{{ $this->listing->name }}</flux:link>
            <flux:heading size="xl" level="1" class="mt-1">{{ __('Stock of :option', ['option' => $this->option->name]) }}</flux:heading>
            <flux:text class="mt-1">{{ $this->option->availability_mode->isGuestDated() ? __('What is left each night, after the rooms already booked.') : __('What is left on each date, after the places already booked.') }}</flux:text>
        </div>

        @can('create', InventoryBatch::class)
            <flux:button variant="primary" icon="plus" wire:click="openBatch">{{ __('Add stock') }}</flux:button>
        @endcan
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Inventory)
            <x-tenant.feature-locked :feature="PlanFeature::Inventory" />
        @endfeature
    @endif

    <section class="flex flex-col gap-4">
        <div class="flex items-center justify-between gap-3">
            <flux:heading size="lg" level="2">{{ CarbonImmutable::createFromFormat('!Y-m', $month)?->format('F Y') }}</flux:heading>

            <div class="flex gap-1">
                <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="moveMonth(-1)" :aria-label="__('Previous month')" />
                <flux:button size="sm" variant="ghost" icon="chevron-right" wire:click="moveMonth(1)" :aria-label="__('Next month')" />
            </div>
        </div>

        <div class="grid grid-cols-7 gap-1 text-center" aria-label="{{ __('Availability') }}" data-test="availability-calendar">
            @foreach ([__('Mon'), __('Tue'), __('Wed'), __('Thu'), __('Fri'), __('Sat'), __('Sun')] as $weekday)
                <flux:text size="sm" class="py-1 font-medium">{{ $weekday }}</flux:text>
            @endforeach

            @foreach ($this->calendar as $day)
                @if ($day === null)
                    <div></div>
                @else
                    <div @class([
                        'flex min-h-16 flex-col items-center justify-center gap-0.5 rounded-lg border p-1',
                        'border-zinc-200 dark:border-white/10' => $day['available'] > 0,
                        'border-red-200 bg-red-50 dark:border-red-400/30 dark:bg-red-400/10' => $day['capacity'] > 0 && $day['available'] === 0,
                        'border-dashed border-zinc-200 dark:border-white/10' => $day['capacity'] === 0,
                    ]) wire:key="night-{{ $day['night']->toDateString() }}" data-night="{{ $day['night']->toDateString() }}">
                        <flux:text size="sm">{{ $day['night']->day }}</flux:text>
                        @if ($day['capacity'] > 0)
                            <span class="text-sm font-semibold tabular-nums" data-available>{{ $day['available'] }}</span>
                            <flux:text size="sm" class="tabular-nums">{{ __('of :capacity', ['capacity' => $day['capacity']]) }}</flux:text>
                        @else
                            <flux:text size="sm">—</flux:text>
                        @endif
                    </div>
                @endif
            @endforeach
        </div>
    </section>

    <section class="flex flex-col gap-4">
        <div>
            <flux:heading size="lg" level="2">{{ __('Batches') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Everything that has gone into or come out of the stock. A batch is never changed: correct a mistake with another batch.') }}</flux:text>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Change') }}</flux:table.column>
                <flux:table.column class="max-sm:hidden">{{ __('Dates') }}</flux:table.column>
                <flux:table.column class="max-md:hidden">{{ __('Added') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->batches as $batch)
                    <flux:table.row :key="$batch->id">
                        <flux:table.cell class="whitespace-normal">
                            <span class="font-medium tabular-nums">{{ $batch->quantity > 0 ? '+'.$batch->quantity : $batch->quantity }}</span>
                            {{ $batch->reason->label() }}
                            @if ($batch->notes)
                                <flux:text size="sm">{{ $batch->notes }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="max-sm:hidden">
                            @if ($batch->effective_from || $batch->effective_to)
                                {{ $batch->effective_from?->toFormattedDateString() ?? __('Any time') }} – {{ $batch->effective_to?->toFormattedDateString() ?? __('for good') }}
                            @else
                                {{ __('Always') }}
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="max-md:hidden">
                            {{ $batch->created_at?->toFormattedDateString() }}
                            <flux:text size="sm">{{ $this->adders[$batch->added_by] ?? __('Opening stock') }}</flux:text>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="3" class="py-8 text-center">{{ __('No stock yet. Add some so customers can book.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    <flux:modal name="add-batch" class="md:w-[32rem]">
        <form wire:submit="addBatch" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Add stock to :option', ['option' => $this->option->name]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('A correction or a withdrawal takes the units away; the rest add them.') }}</flux:text>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="reason" :label="__('Why')">
                    @foreach (InventoryBatchReason::cases() as $batchReason)
                        <flux:select.option :value="$batchReason->value">{{ $batchReason->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="quantity" type="number" min="1" :label="__('Units')" required />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="effective_from" type="date" :label="__('From (optional)')" />
                <flux:input wire:model="effective_to" type="date" :label="__('To (optional)')" />
            </div>

            <flux:textarea wire:model="notes" :label="__('Notes')" rows="2" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary">{{ __('Add stock') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
