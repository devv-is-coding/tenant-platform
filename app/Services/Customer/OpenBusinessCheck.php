<?php

namespace App\Services\Customer;

use App\Enums\BookingApprovalStatus;
use App\Enums\FulfilmentStatus;
use App\Models\Booking;
use App\Models\Refund;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a customer still has open with the agency of the current request, so
 * it cannot release them to another agency yet (ROADMAP → Customer
 * transfers). The one place the rule lives:
 *
 *  - a booking still waiting for a decision, or approved and its trip not
 *    over (not yet Completed or a No-show);
 *  - an approved booking with money still owed on it, the trip over or not;
 *  - a refund asked for, approved and not yet paid out, or failed at Stripe.
 *
 * Rejected, cancelled and expired bookings hold nothing and owe nothing.
 * Run it inside the agency the customer is leaving.
 */
class OpenBusinessCheck
{
    /**
     * Describe each thing the customer still has open, one line each, or
     * nothing when they may leave.
     *
     * @return list<string>
     */
    public function for(int $customerId): array
    {
        $open = [];

        $bookings = Booking::query()
            ->where('customer_id', $customerId)
            ->where(fn (Builder $query) => $query
                ->where('approval_status', BookingApprovalStatus::Pending)
                ->orWhere(fn (Builder $query) => $query
                    ->where('approval_status', BookingApprovalStatus::Approved)
                    ->where(fn (Builder $query) => $query
                        ->whereNotIn('fulfilment_status', [FulfilmentStatus::Completed, FulfilmentStatus::NoShow])
                        ->orWhereColumn('amount_paid_minor', '<', 'total_minor'))))
            ->orderBy('id')
            ->get();

        foreach ($bookings as $booking) {
            if ($booking->approval_status === BookingApprovalStatus::Pending) {
                $open[] = __(':reference is waiting for approval.', ['reference' => $booking->reference]);

                continue;
            }

            if (! in_array($booking->fulfilment_status, [FulfilmentStatus::Completed, FulfilmentStatus::NoShow], true)) {
                $open[] = __(':reference is booked and its trip is not over.', ['reference' => $booking->reference]);
            }

            if (! $booking->isPaidInFull()) {
                $open[] = __(':reference has :balance still to pay.', ['reference' => $booking->reference, 'balance' => $booking->balance()->format()]);
            }
        }

        $refunds = Refund::query()
            ->outstanding()
            ->whereHas('booking', fn (Builder $query) => $query->where('customer_id', $customerId))
            ->with('booking')
            ->orderBy('id')
            ->get();

        foreach ($refunds as $refund) {
            $open[] = __('A refund of :amount on :reference is not paid out yet.', ['amount' => $refund->amount->format(), 'reference' => $refund->booking?->reference]);
        }

        return $open;
    }
}
