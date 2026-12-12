<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\ResolvesCustomerBookings;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ReviewResource;
use App\Models\Item;
use App\Services\Review\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A customer reviewing their own booking (CU-8). ReviewService holds the
 * rules (CP-7): once the booking is paid in full, whether or not the trip
 * has happened; never one that ended with nothing refunded; once per
 * booking. Shown at once; staff moderate afterwards (TM-4).
 */
class ReviewController extends Controller
{
    use ResolvesCustomerBookings;

    /**
     * Review the booking's listing. A booking of several listings names the
     * one reviewed by its slug in `listing`.
     */
    public function store(Request $request, string $reference, ReviewService $reviews): JsonResponse
    {
        $booking = $this->ownBooking($request, $reference);

        $input = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'title' => ['sometimes', 'nullable', 'string', 'max:'.ReviewService::MAX_TITLE_LENGTH],
            'content' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'listing' => ['sometimes', 'string', 'max:255'],
        ]);

        $listings = Item::query()->whereIn('id', $booking->lines()->select('item_id'))->get();
        $item = isset($input['listing']) ? $listings->firstWhere('slug', $input['listing']) : ($listings->count() === 1 ? $listings->first() : null);

        if ($item === null) {
            throw ValidationException::withMessages(['listing' => $listings->count() > 1 && ! isset($input['listing'])
                ? __('Name the listing reviewed: :reference has several.', ['reference' => $booking->reference])
                : __('That listing is not on :reference.', ['reference' => $booking->reference])]);
        }

        $review = $reviews->submit($booking, $item, $this->customer($request), (int) $input['rating'], $input['title'] ?? null, $input['content'] ?? null);

        return ReviewResource::make($review->setRelation('item', $item))->response()->setStatusCode(201);
    }
}
