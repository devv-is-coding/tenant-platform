<?php

namespace App\Concerns;

use App\Enums\ItemStatus;
use App\Models\Item;
use Illuminate\Database\Eloquent\Builder;

/**
 * For the customer API's controllers: the agency's listings a customer may
 * see, published and active, and what a listing card needs loaded.
 */
trait FindsPublishedListings
{
    /**
     * @return Builder<Item>
     */
    protected function published(): Builder
    {
        return Item::query()->where('item_status', ItemStatus::Published)->where('is_active', true);
    }

    /**
     * A listing a customer may see, by slug; any other is not found.
     */
    protected function publishedListing(string $slug): Item
    {
        return $this->published()->where('slug', $slug)->firstOrFail();
    }

    /**
     * The published listings with what ListingResource shows on a card: the
     * cheapest active option, the featured picture, the tour's dates.
     *
     * @return Builder<Item>
     */
    protected function listingCards(): Builder
    {
        return $this->published()
            ->withMin(['options as lowest_price_minor' => fn (Builder $options) => $options->where('is_active', true)], 'price_minor')
            ->with(['featuredMedia', 'tourProfile']);
    }
}
