<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\ResolvesCustomerBookings;
use App\Enums\ItemStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListRequest;
use App\Http\Requests\Api\V1\StoreBookingRequest;
use App\Http\Resources\V1\BookingResource;
use App\Models\Booking;
use App\Models\Option;
use App\Services\Booking\BookingDraft;
use App\Services\Booking\BookingService;
use App\Services\Catalog\ListingReadiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * A customer's bookings in the agency's app (CU-5): booking, seeing them,
 * cancelling. Booking goes through BookingService, by the same rules as the
 * desk; a customer only ever reaches their own bookings, by reference.
 */
class BookingController extends Controller
{
    use ResolvesCustomerBookings;

    /**
     * How long a booking's Idempotency-Key is remembered.
     */
    public const IDEMPOTENCY_HOURS = 24;

    /**
     * Book, once per Idempotency-Key: the same key again, from the same
     * customer, returns the booking it made instead of making another, so an
     * app retrying after a dropped connection never books twice. Kept in the
     * cache, under a lock, so two retries racing still make one booking.
     */
    public function store(StoreBookingRequest $request, BookingService $bookings): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));

        if ($key === '' || mb_strlen($key) > 200) {
            throw new ApiException(400, 'idempotency_key_required', __('Send an Idempotency-Key header (up to 200 characters) with every booking, the same one when retrying.'));
        }

        $customer = $this->customer($request);
        $cacheKey = 'api-booking:'.tenant('id').':'.$customer->id.':'.hash('sha256', $key);

        return Cache::lock($cacheKey.':lock', 30)->block(10, function () use ($request, $bookings, $customer, $cacheKey): JsonResponse {
            $earlier = Cache::get($cacheKey);

            if (is_int($earlier) && ($booking = $this->ownBookings($customer)->whereKey($earlier)->first()) !== null) {
                return BookingResource::make($booking->load(BookingResource::RELATIONS))->response()->setStatusCode(200);
            }

            $this->ensureOptionsAreOpen($request);

            try {
                $booking = $bookings->create(new BookingDraft($customer, $request->draftLines()));
            } catch (InvalidArgumentException $refused) {
                throw new ApiException(422, 'booking_not_possible', str_replace(['[', ']'], '', $refused->getMessage()));
            }

            Cache::put($cacheKey, $booking->id, now()->addHours(self::IDEMPOTENCY_HOURS));

            return BookingResource::make($booking->load(BookingResource::RELATIONS))->response()->setStatusCode(201);
        });
    }

    public function index(ListRequest $request): AnonymousResourceCollection
    {
        return BookingResource::collection(
            $this->ownBookings($this->customer($request))->with(BookingResource::RELATIONS)->latest()->latest('id')->paginate($request->perPage()),
        );
    }

    public function show(Request $request, string $reference): BookingResource
    {
        return BookingResource::make($this->ownBooking($request, $reference)->load(BookingResource::RELATIONS));
    }

    /**
     * Cancel, at any time while the booking is still live (CP-8): there is
     * no cancellation window.
     */
    public function cancel(Request $request, string $reference, BookingService $bookings): BookingResource
    {
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        $cancelled = $bookings->cancel($this->ownBooking($request, $reference), $input['reason'] ?? null);

        return BookingResource::make($cancelled->load(BookingResource::RELATIONS));
    }

    /**
     * Refuse, line by line, an option that is not open for booking: unknown
     * here, inactive, on a listing that is not published, or on a tour that
     * has already departed.
     *
     * @throws ValidationException
     */
    private function ensureOptionsAreOpen(StoreBookingRequest $request): void
    {
        $ids = $request->optionIds();
        $readiness = app(ListingReadiness::class);

        $open = Option::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->whereHas('item', fn (Builder $item) => $item->where('item_status', ItemStatus::Published)->where('is_active', true))
            ->with('item.tourProfile')
            ->get()
            ->keyBy('id');

        $closed = [];

        foreach ($ids as $index => $id) {
            $item = $open->get($id)?->item;

            if ($item === null) {
                $closed["lines.{$index}.option_id"] = __('This option cannot be booked.');
            } elseif ($readiness->departedOn($item) !== null) {
                $closed["lines.{$index}.option_id"] = __('This tour has already departed.');
            }
        }

        if ($closed !== []) {
            throw ValidationException::withMessages($closed);
        }
    }
}
