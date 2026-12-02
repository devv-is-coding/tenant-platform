<?php

use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\PlanFeature;
use App\Models\Item;
use App\Models\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
| The agency's catalog (TS-1): every listing, whatever its status, for every
| member of staff. A new listing starts here, by type; each opens on its own
| page for its details, stops, options and gallery.
*/
new #[Title('Catalog')] class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    /**
     * An ItemStatus value, or empty for every status.
     */
    #[Url(except: '')]
    public string $status = '';

    /**
     * An ItemType value, or empty for every type.
     */
    #[Url(except: '')]
    public string $type = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', Item::class);
    }

    /**
     * Return to the first page when the search or a filter changes.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'type'], true)) {
            $this->resetPage();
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

    /**
     * Get one page of the agency's listings, most recently changed first.
     *
     * @return LengthAwarePaginator<int, Item>
     */
    #[Computed]
    public function listings(): LengthAwarePaginator
    {
        $this->authorize('viewAny', Item::class);

        $search = trim($this->search);
        $status = $this->status === '' ? null : ItemStatus::tryFrom((int) $this->status);
        $type = $this->type === '' ? null : ItemType::tryFrom((int) $this->type);

        return Item::query()
            ->withCount('options')
            ->when($status, fn (Builder $query, ItemStatus $status) => $query->where('item_status', $status))
            ->when($type, fn (Builder $query, ItemType $type) => $query->where('item_type', $type))
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
            ->latest('updated_at')
            ->latest('id')
            ->paginate(15);
    }
}; ?>

<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Catalog') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Every tour, visa and hotel the agency sells or is preparing. A listing reaches customers once a manager approves and publishes it.') }}</flux:text>
        </div>

        @can('create', Item::class)
            <flux:dropdown position="bottom" align="end">
                <flux:button variant="primary" icon="plus" icon:trailing="chevron-down">{{ __('New listing') }}</flux:button>

                <flux:menu>
                    @foreach (ItemType::cases() as $itemType)
                        <flux:menu.item :href="route('tenant.catalog.create', ['type' => $itemType->value])" wire:navigate>{{ $itemType->label() }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
        @endcan
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Catalog)
            <x-tenant.feature-locked :feature="PlanFeature::Catalog" />
        @endfeature
    @endif

    <div class="flex flex-col gap-3 sm:flex-row">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            :placeholder="__('Search by name')"
            :aria-label="__('Search listings')"
            clearable
            class="sm:max-w-sm"
        />

        <flux:select wire:model.live="type" :aria-label="__('Filter by type')" class="sm:max-w-44">
            <flux:select.option value="">{{ __('All types') }}</flux:select.option>
            @foreach (ItemType::cases() as $itemType)
                <flux:select.option :value="$itemType->value">{{ $itemType->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="status" :aria-label="__('Filter by status')" class="sm:max-w-56">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            @foreach (ItemStatus::cases() as $itemStatus)
                <flux:select.option :value="$itemStatus->value">{{ $itemStatus->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:table :paginate="$this->listings">
        <flux:table.columns>
            <flux:table.column>{{ __('Listing') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column class="max-sm:hidden" align="end">{{ __('Options') }}</flux:table.column>
            <flux:table.column class="max-md:hidden">{{ __('Changed') }}</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->listings as $listing)
                <flux:table.row :key="$listing->id">
                    <flux:table.cell class="whitespace-normal">
                        <flux:link :href="route('tenant.catalog.show', $listing->id)" wire:navigate class="font-medium">{{ $listing->name }}</flux:link>
                        <flux:text size="sm">{{ $listing->item_type->label() }}</flux:text>
                    </flux:table.cell>

                    <flux:table.cell>
                        <flux:badge :color="$listing->item_status->color()" size="sm" inset="top bottom">{{ $listing->item_status->label() }}</flux:badge>
                    </flux:table.cell>

                    <flux:table.cell class="max-sm:hidden" align="end">{{ $listing->options_count }}</flux:table.cell>

                    <flux:table.cell class="max-md:hidden">{{ $listing->updated_at?->diffForHumans() }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4" class="py-12 text-center">{{ __('No listings match.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
