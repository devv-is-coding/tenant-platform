<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\ResolvesCustomerBookings;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\RefundResource;
use App\Services\Payment\RefundService;
use App\ValueObjects\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A customer asking for money back on their booking (CU-7). The request goes
 * to the agency's refunds page; a manager approves (all or less) or rejects
 * it, and decides how it is paid back (TM-3).
 */
class RefundController extends Controller
{
    use ResolvesCustomerBookings;

    /**
     * Ask for a refund, with a reason: of everything that can still be
     * refunded, unless `amount` (minor units) asks for less. RefundService
     * holds the rules (CP-6): paid in full, one request at a time, never
     * more back than came in.
     */
    public function store(Request $request, string $reference, RefundService $refunds): JsonResponse
    {
        $booking = $this->ownBooking($request, $reference);

        $input = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'amount' => ['sometimes', 'integer', 'min:1'],
        ]);

        $amountMinor = isset($input['amount']) ? (int) $input['amount'] : $refunds->refundableMinor($booking);

        if ($amountMinor === 0) {
            throw ValidationException::withMessages(['refund' => __('Nothing paid on :reference is left to refund.', ['reference' => $booking->reference])]);
        }

        $refund = $refunds->request($booking, Money::ofMinor($amountMinor, $booking->currency), $input['reason'], $this->customer($request));

        return RefundResource::make($refund)->response()->setStatusCode(201);
    }
}
