<?php

namespace App\Http\Resources\V1;

use App\Models\WishlistItem;
use Illuminate\Http\Request;

/**
 * A listing the customer saved, as a listing card, and when they saved it.
 * Fetch the item through FindsPublishedListings::listingCards().
 *
 * @mixin WishlistItem
 */
class WishlistItemResource extends ApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'saved_at' => $this->updated_at?->toIso8601String(),
            'listing' => ListingResource::make($this->item),
        ];
    }
}
