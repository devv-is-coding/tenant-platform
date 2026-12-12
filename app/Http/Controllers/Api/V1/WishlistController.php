<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\FindsPublishedListings;
use App\Concerns\ResolvesCustomerBookings;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\WishlistItemResource;
use App\Models\Item;
use App\Models\WishlistItem;
use App\Services\Wishlist\WishlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The listings a customer saved in the app (CU-8). Only a listing on sale can
 * be saved, and only those still on sale are shown; WishlistService keeps
 * one row per customer and listing.
 */
class WishlistController extends Controller
{
    use FindsPublishedListings;
    use ResolvesCustomerBookings;

    /**
     * What the customer saved that is still on sale, most recent first.
     */
    public function index(Request $request, WishlistService $wishlist): AnonymousResourceCollection
    {
        $saved = $wishlist->savedBy($this->customer($request));
        $cards = $this->listingCards()->whereKey($saved->pluck('item_id'))->get()->keyBy('id');

        return WishlistItemResource::collection($saved
            ->filter(fn (WishlistItem $entry): bool => $cards->has($entry->item_id))
            ->each(fn (WishlistItem $entry) => $entry->setRelation('item', $cards->get($entry->item_id)))
            ->values());
    }

    /**
     * Save a listing on sale. Saving it again is harmless.
     */
    public function store(Request $request, WishlistService $wishlist): JsonResponse
    {
        $input = $request->validate(['listing' => ['required', 'string', 'max:255']]);

        $item = $this->listingCards()->where('slug', $input['listing'])->firstOrFail();
        $saved = $wishlist->save($this->customer($request), $item)->setRelation('item', $item);

        return WishlistItemResource::make($saved)->response()->setStatusCode(201);
    }

    /**
     * Take a listing off the wishlist, on sale or not any more.
     */
    public function destroy(Request $request, string $slug, WishlistService $wishlist): Response
    {
        $item = Item::query()->where('slug', $slug)->firstOrFail();
        $wishlist->remove($this->customer($request), $item);

        return response()->noContent();
    }
}
