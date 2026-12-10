<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CheckInResource;
use App\Models\Booking;
use App\Models\User;
use App\Services\Fulfilment\FulfilmentService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checking in at a tour stop from the app (CU-10): the customer scans the QR
 * on the guide's device and the app sends it with the booking it is for. The
 * booking is found among the customer's own only, so another customer's
 * reference is simply not found; FulfilmentService checks the code and the
 * rest, and records the check-in at the stop time the code carries.
 */
class CheckInController extends Controller
{
    public function store(Request $request, FulfilmentService $fulfilment): JsonResponse
    {
        $input = $request->validate([
            'booking' => ['required', 'string', 'max:40'],
            'code' => ['required', 'string', 'max:1000'],
        ]);

        $customer = $this->customer($request);

        $booking = Booking::query()
            ->where('reference', $input['booking'])
            ->where('customer_id', $customer->id)
            ->firstOrFail();

        $checkIn = $fulfilment->checkInAtStop($booking, $input['code'], $customer);

        return CheckInResource::make($checkIn->setRelation('booking', $booking))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * @throws AuthenticationException
     */
    private function customer(Request $request): User
    {
        $customer = $request->user();

        if (! $customer instanceof User) {
            throw new AuthenticationException;
        }

        return $customer;
    }
}
