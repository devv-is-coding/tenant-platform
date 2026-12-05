<?php

use App\Enums\PlanFeature;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Review\ReviewService;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
| Review moderation (TM-4): the agency's staff, as well as its Managers and
| its Admin (CP-4), read what customers wrote, hide a review, show a hidden one again, and feature or stop
| featuring one. Reviews show on arrival, faithful to the legacy, so this is
| moderation after the fact. ReviewService keeps each listing's rating true.
|
| Showing and featuring need Reviews; hiding and unfeaturing never do, so a
| downgraded agency can still take an abusive review down. Each action
| authorizes again, because Livewire's update requests do not re-run the
| route's middleware. Customers' names are wrapped in <x-tenant.masked>.
*/
new #[Title('Reviews')] class extends Component {
    use WithPagination;

    /**
     * Each moderation step, keyed by its ReviewPolicy ability.
     */
    private const STEPS = ['showReview', 'hideReview', 'featureReview', 'unfeatureReview'];

    #[Url(except: '')]
    public string $search = '';

    /**
     * Which reviews to list: showing, hidden, featured, or empty for all.
     */
    #[Url(except: '')]
    public string $visibility = '';

    /**
     * The review the confirmation is open for, and the step it confirms.
     * Set only by confirmStep(), never by the browser.
     */
    #[Locked]
    public ?int $moderating_id = null;

    #[Locked]
    public string $step = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', Review::class);
    }

    /**
     * Return to the first page when the search changes.
     */
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Return to the first page when the filter changes.
     */
    public function updatedVisibility(): void
    {
        $this->resetPage();
    }

    /**
     * Open the confirmation for one moderation step on a review.
     */
    public function confirmStep(string $step, int $id): void
    {
        abort_unless(in_array($step, self::STEPS, true), 404);

        $review = Review::query()->findOrFail($id);
        $this->authorize($step, $review);

        $this->resetErrorBag();
        $this->moderating_id = $review->id;
        $this->step = $step;
        unset($this->moderating);

        Flux::modal('moderate-review')->show();
    }

    /**
     * Take the step the confirmation is open for.
     */
    public function moderate(ReviewService $reviews): void
    {
        $review = Review::query()->findOrFail($this->moderating_id);
        $this->authorize($this->step, $review);

        match ($this->step) {
            'showReview' => $reviews->approve($review),
            'hideReview' => $reviews->reject($review),
            'featureReview' => $reviews->feature($review),
            'unfeatureReview' => $reviews->unfeature($review),
        };

        $item = ['item' => $this->moderating?->item?->name];
        $message = match ($this->step) {
            'showReview' => __('The review is showing again and counts toward the rating of :item.', $item),
            'hideReview' => __('The review is hidden from customers and from the rating of :item.', $item),
            'featureReview' => __('The review is featured on the page of :item.', $item),
            default => __('The review is no longer featured.'),
        };

        $this->reset('moderating_id', 'step');
        $this->resetErrorBag();
        unset($this->reviews, $this->moderating);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: $message);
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
     * Get one page of the agency's reviews, newest first.
     *
     * @return LengthAwarePaginator<int, Review>
     */
    #[Computed]
    public function reviews(): LengthAwarePaginator
    {
        $this->authorize('viewAny', Review::class);

        $search = trim($this->search);

        return Review::query()
            ->with(['item' => fn ($query) => $query->withTrashed(), 'booking'])
            ->when($this->visibility === 'showing', fn (Builder $query) => $query->where('is_approved', true))
            ->when($this->visibility === 'hidden', fn (Builder $query) => $query->where('is_approved', false))
            ->when($this->visibility === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('customer_name', 'like', "%{$search}%")
                ->orWhereHas('item', fn (Builder $query) => $query->withTrashed()->where('name', 'like', "%{$search}%"))
                ->orWhereHas('booking', fn (Builder $query) => $query->where('reference', 'like', "%{$search}%"))))
            ->latest('id')
            ->paginate(15);
    }

    /**
     * Get the review the confirmation is open for, with its item.
     */
    #[Computed]
    public function moderating(): ?Review
    {
        return $this->moderating_id === null ? null : Review::query()->with(['item' => fn ($query) => $query->withTrashed()])->find($this->moderating_id);
    }
}; ?>

<div class="flex flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Reviews') }}</flux:heading>
        <flux:text class="mt-1">{{ __('What customers wrote about their trips. A review shows as soon as it is written; hide one that should not, or feature one worth reading first. Only showing reviews count toward a listing\'s rating.') }}</flux:text>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Reviews)
            <x-tenant.feature-locked :feature="PlanFeature::Reviews" :heading="__('You can still hide reviews and stop featuring them, but not show or feature them.')" />
        @endfeature
    @endif

    <div class="flex flex-col gap-3 sm:flex-row">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            :placeholder="__('Search by listing, customer or booking')"
            :aria-label="__('Search reviews')"
            clearable
            class="sm:max-w-sm"
        />

        <flux:select wire:model.live="visibility" :aria-label="__('Filter reviews')" class="sm:max-w-56">
            <flux:select.option value="">{{ __('All reviews') }}</flux:select.option>
            <flux:select.option value="showing">{{ __('Showing') }}</flux:select.option>
            <flux:select.option value="hidden">{{ __('Hidden') }}</flux:select.option>
            <flux:select.option value="featured">{{ __('Featured') }}</flux:select.option>
        </flux:select>
    </div>

    <flux:table :paginate="$this->reviews">
        <flux:table.columns>
            <flux:table.column>{{ __('Review') }}</flux:table.column>
            <flux:table.column class="max-md:hidden">{{ __('Listing') }}</flux:table.column>
            <flux:table.column class="max-lg:hidden">{{ __('Customer') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->reviews as $review)
                <flux:table.row :key="$review->id">
                    <flux:table.cell class="whitespace-normal">
                        <span class="font-medium">{{ __(':rating of 5', ['rating' => $review->rating]) }}@if ($review->title) · {{ $review->title }}@endif</span>
                        @if ($review->content)
                            <flux:text size="sm" class="line-clamp-3">{{ $review->content }}</flux:text>
                        @endif
                    </flux:table.cell>

                    <flux:table.cell class="max-md:hidden whitespace-normal">
                        {{ $review->item?->name }}
                        <flux:text size="sm">{{ $review->created_at?->diffForHumans() }}</flux:text>
                    </flux:table.cell>

                    <flux:table.cell class="max-lg:hidden">
                        <x-tenant.masked>{{ $review->customer_name }}</x-tenant.masked>
                        <flux:text size="sm">{{ $review->booking?->reference }}</flux:text>
                    </flux:table.cell>

                    <flux:table.cell>
                        <div class="flex flex-wrap gap-1">
                            <flux:badge :color="$review->is_approved ? 'green' : 'zinc'" size="sm" inset="top bottom">{{ $review->is_approved ? __('Showing') : __('Hidden') }}</flux:badge>
                            @if ($review->is_featured)
                                <flux:badge color="amber" size="sm" inset="top bottom">{{ __('Featured') }}</flux:badge>
                            @endif
                        </div>
                    </flux:table.cell>

                    <flux:table.cell align="end">
                        <div class="flex justify-end gap-1">
                            @if ($review->is_approved)
                                @if ($review->is_featured)
                                    @can('unfeatureReview', $review)
                                        <flux:button size="xs" variant="ghost" inset="top bottom" wire:click="confirmStep('unfeatureReview', {{ $review->id }})">{{ __('Unfeature') }}</flux:button>
                                    @endcan
                                @else
                                    @can('featureReview', $review)
                                        <flux:button size="xs" variant="ghost" inset="top bottom" wire:click="confirmStep('featureReview', {{ $review->id }})">{{ __('Feature') }}</flux:button>
                                    @endcan
                                @endif
                                @can('hideReview', $review)
                                    <flux:button size="xs" variant="ghost" inset="top bottom" wire:click="confirmStep('hideReview', {{ $review->id }})">{{ __('Hide') }}</flux:button>
                                @endcan
                            @else
                                @can('showReview', $review)
                                    <flux:button size="xs" variant="primary" inset="top bottom" wire:click="confirmStep('showReview', {{ $review->id }})">{{ __('Show again') }}</flux:button>
                                @endcan
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="py-12 text-center">{{ __('No reviews match.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="moderate-review" class="md:w-[28rem]">
        @if ($this->moderating)
            <form wire:submit="moderate" class="space-y-6">
                <div>
                    <flux:heading size="lg">
                        {{ match ($step) {
                            'showReview' => __('Show this review again?'),
                            'hideReview' => __('Hide this review?'),
                            'featureReview' => __('Feature this review?'),
                            default => __('Stop featuring this review?'),
                        } }}
                    </flux:heading>
                    <flux:text class="mt-2">
                        {{ match ($step) {
                            'showReview' => __('Customers see it again, and it counts toward the rating of :item.', ['item' => $this->moderating->item?->name]),
                            'hideReview' => __('Customers stop seeing it, and it no longer counts toward the rating of :item. A featured review stops being featured. You can show it again later.', ['item' => $this->moderating->item?->name]),
                            'featureReview' => __('It is highlighted on the page of :item in the app.', ['item' => $this->moderating->item?->name]),
                            default => __('It keeps showing among the other reviews.'),
                        } }}
                    </flux:text>
                </div>

                <flux:error name="review" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" :variant="$step === 'hideReview' ? 'danger' : 'primary'">
                        {{ match ($step) {
                            'showReview' => __('Show again'),
                            'hideReview' => __('Hide'),
                            'featureReview' => __('Feature'),
                            default => __('Unfeature'),
                        } }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
