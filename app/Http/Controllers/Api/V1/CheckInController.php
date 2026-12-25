<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\ResolvesCustomerBookings;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CheckInResource;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Fulfilment\QrTokenSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checking in from the app (CU-10), in both directions. At a tour stop the
 * customer scans the QR on the guide's device and the app sends it with the
 * booking it is for; FulfilmentService checks the code and the rest, and
 * records the check-in at the stop time the code carries: 201 for a new one,
 * 200 with the first when they already checked in there. At a hotel the app
 * shows the booking's own signed code for staff to scan. Either way the
 * booking is found among the customer's own only, so another customer's
 * reference is simply not found.
 */
class CheckInController extends Controller
{
    use ResolvesCustomerBookings;

    public function store(Request $request, FulfilmentService $fulfilment): JsonResponse
    {
        $input = $request->validate([
            'booking' => ['required', 'string', 'max:40'],
            'code' => ['required', 'string', 'max:1000'],
        ]);

        $customer = $this->customer($request);
        $booking = $this->ownBookings($customer)->where('reference', $input['booking'])->firstOrFail();

        $checkIn = $fulfilment->checkInAtStop($booking, $input['code'], $customer);

        return CheckInResource::make($checkIn->setRelation('booking', $booking))
            ->response()
            ->setStatusCode($checkIn->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * The booking's signed code, for staff to scan at the hotel. It lives
     * ten minutes (QrTokenSigner::BOOKING_TTL_SECONDS), so the app fetches a
     * fresh one each time it shows it, and only while the booking can be
     * checked in.
     */
    public function bookingQr(Request $request, string $reference, FulfilmentService $fulfilment, QrTokenSigner $signer): JsonResponse
    {
        $booking = $this->ownBooking($request, $reference);

        if (! $fulfilment->canCheckIn($booking)) {
            throw new ApiException(409, 'qr_unavailable', __(':reference cannot be checked in: it is not approved, or it is over.', ['reference' => $booking->reference]));
        }

        return response()->json(['data' => [
            'code' => $signer->forBooking($booking),
            'expires_at' => now()->addSeconds(QrTokenSigner::BOOKING_TTL_SECONDS)->toIso8601String(),
        ]]);
    }
}
