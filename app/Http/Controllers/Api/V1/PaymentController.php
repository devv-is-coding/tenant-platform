<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\ResolvesCustomerBookings;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\MoneyResource;
use App\Http\Resources\V1\PaymentResource;
use App\Services\Payment\StripeGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use InvalidArgumentException;
use Stripe\Exception\ApiErrorException;

/**
 * Paying for a booking from the app (CU-6): the payments made so far, and a
 * Stripe page for what is still owed. Opening or leaving that page changes
 * nothing here; money counts only once Stripe's signed webhook says it
 * arrived (StripeWebhookController).
 */
class PaymentController extends Controller
{
    use ResolvesCustomerBookings;

    public function index(Request $request, string $reference): AnonymousResourceCollection
    {
        return PaymentResource::collection($this->ownBooking($request, $reference)->payments);
    }

    /**
     * The Stripe-hosted page for the balance, never the total: the desk's
     * own link (StripeGateway::balanceInvoiceUrl()), so asking twice for the
     * same balance gives the same page.
     */
    public function link(Request $request, string $reference, StripeGateway $stripe): JsonResponse
    {
        $booking = $this->ownBooking($request, $reference);

        try {
            $url = $stripe->balanceInvoiceUrl($booking);
        } catch (InvalidArgumentException) {
            throw new ApiException(409, 'nothing_to_pay', __(':reference takes no card payment now: it is closed, or nothing is owed.', ['reference' => $booking->reference]));
        } catch (ApiErrorException $refused) {
            report($refused);

            throw new ApiException(503, 'payment_provider_unavailable', __('Card payments cannot be started right now. Try again in a moment, or pay at the agency.'));
        }

        return response()->json(['data' => [
            'url' => $url,
            'amount' => MoneyResource::make($booking->balance()),
        ]]);
    }
}
