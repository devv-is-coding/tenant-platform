<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\FindsPublishedListings;
use App\Enums\AvailabilityMode;
use App\Enums\ItemType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListListingsRequest;
use App\Http\Resources\V1\ListingDetailResource;
use App\Http\Resources\V1\ListingResource;
use App\Models\Option;
use App\Models\TourProfile;
use App\Services\Inventory\AvailabilityService;
use App\ValueObjects\DateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * The agency's catalog in its app (CU-4): its published listings, one
 * listing's page, and what is left to book. Read straight from the agency's
 * own database, so a price or a seat count is never stale. Guests may browse.
 */
class ListingController extends Controller
{
    use FindsPublishedListings;

    /**
     * The longest date range the availability calendar answers at once.
     */
    public const MAX_AVAILABILITY_NIGHTS = 62;

    public function index(ListListingsRequest $request): AnonymousResourceCollection
    {
        $query = $this->listingCards();

        if ($request->filled('type')) {
            $query->where('item_type', match ($request->string('type')->toString()) {
                'visa' => ItemType::Visa,
                'hotel' => ItemType::Hotel,
                default => ItemType::Tour,
            });
        }

        if ($request->filled('min_price') || $request->filled('max_price')) {
            $query->whereHas('options', fn (Builder $options) => $options
                ->where('is_active', true)
                ->when($request->filled('min_price'), fn (Builder $q) => $q->where('price_minor', '>=', $request->integer('min_price')))
                ->when($request->filled('max_price'), fn (Builder $q) => $q->where('price_minor', '<=', $request->integer('max_price'))));
        }

        if ($request->filled('search')) {
            $term = '%'.addcslashes($request->string('search')->trim()->toString(), '%_\\').'%';
            $query->where(fn (Builder $found) => $found
                ->where('name', 'like', $term)
                ->orWhereHas('itineraryStops', fn (Builder $stops) => $stops->where('location', 'like', $term)));
        }

        if ($request->filled('locality')) {
            $locality = $request->string('locality')->trim()->toString();
            $query->whereHas('itineraryStops', fn (Builder $stops) => $stops
                ->where('location', 'like', '%'.addcslashes($locality, '%_\\').'%')
                ->orWhere('country_code', strtoupper($locality)));
        }

        if ($request->filled('from') || $request->filled('to')) {
            // Stays and visas are not dated, so a date window narrows only the tours.
            $query->where(fn (Builder $dated) => $dated
                ->where('item_type', '!=', ItemType::Tour)
                ->orWhereHas('tourProfile', fn (Builder $tour) => $tour
                    ->when($request->filled('from'), fn (Builder $q) => $q->whereDate('departs_on', '>=', $request->string('from')->toString()))
                    ->when($request->filled('to'), fn (Builder $q) => $q->whereDate('departs_on', '<=', $request->string('to')->toString()))));
        }

        match ($request->sort()) {
            'price' => $query->orderBy('lowest_price_minor'),
            '-price' => $query->orderByDesc('lowest_price_minor'),
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('reviews_count'),
            'name' => $query->orderBy('name'),
            'departure' => $query->orderBy(TourProfile::query()->select('departs_on')->whereColumn('tour_profiles.item_id', 'items.id')),
            default => $query->orderByDesc('published_at'),
        };

        return ListingResource::collection($query->orderBy('id')->paginate($request->perPage())->withQueryString());
    }

    public function show(string $slug): ListingDetailResource
    {
        $item = $this->published()
            ->where('slug', $slug)
            ->withMin(['options as lowest_price_minor' => fn (Builder $options) => $options->where('is_active', true)], 'price_minor')
            ->with([
                'featuredMedia', 'tourProfile', 'hotelProfile', 'visaProfile',
                'options' => fn ($options) => $options->where('is_active', true)->orderBy('price_minor')->orderBy('id'),
                'media' => fn ($media) => $media->orderBy('sort_order')->orderBy('id'),
                'reviews' => fn ($reviews) => $reviews->where('is_approved', true)->latest()->limit(ListingDetailResource::REVIEWS_SHOWN),
                'bookingQuestions' => fn ($questions) => $questions->orderBy('sequence'),
                'itineraryStops' => fn ($stops) => $stops->orderBy('sequence'),
            ])
            ->firstOrFail();

        return ListingDetailResource::make($item);
    }

    /**
     * What is left of each option: a number for a tour's seats, night by
     * night for rooms over `from` to `to`, and none for what never runs out.
     */
    public function availability(Request $request, string $slug, AvailabilityService $availability): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after:from'],
        ]);

        $range = DateRange::of($input['from'], $input['to']);

        if ($range->nights() > self::MAX_AVAILABILITY_NIGHTS) {
            throw ValidationException::withMessages(['to' => __('Ask for at most :nights nights at once.', ['nights' => self::MAX_AVAILABILITY_NIGHTS])]);
        }

        $item = $this->publishedListing($slug);
        $options = $item->options()->with('item.tourProfile')->where('is_active', true)->orderBy('price_minor')->orderBy('id')->get();

        return response()->json(['data' => $options->map(fn (Option $option): array => [
            'option_id' => $option->id,
            'availability' => match ($option->availability_mode) {
                AvailabilityMode::Unlimited => 'unlimited',
                AvailabilityMode::Capacity => 'capacity',
                AvailabilityMode::Nightly => 'nightly',
            },
            'available' => $option->availability_mode === AvailabilityMode::Capacity ? $availability->availableFor($option) : null,
            'nights' => $option->availability_mode !== AvailabilityMode::Nightly ? null : array_map(fn (array $night): array => [
                'date' => $night['night']->toDateString(),
                'available' => $night['available'],
            ], $availability->nightlyBreakdown($option, $range)),
        ])->all()]);
    }
}
