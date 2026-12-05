<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\Booking;
use App\Models\User;

/**
 * The booking approval workflow (TM-2) and the bookings desk (TS-4): all of
 * the agency's staff see its bookings, take cash and bank transfers against
 * them, and mark by hand whether the guest came; its Managers and its Admin
 * approve, reject and cancel them.
 *
 * Approving, rejecting and recording a payment need Bookings. Cancelling and
 * marking whether the guest came never do: an agency that lost the feature
 * must still release a customer's hold, and finish a booking so its guest
 * can review it. AgencyPolicy refuses every one of them while the agency is
 * read-only.
 */
class BookingPolicy extends AgencyPolicy
{
    /**
     * Get the plan feature bookings belong to.
     */
    protected function feature(): ?PlanFeature
    {
        return PlanFeature::Bookings;
    }

    /**
     * Get the plan feature one ability needs: cancelling and marking whether
     * the guest came need none; a card payment link needs StripePayments.
     */
    protected function featureFor(string $ability): ?PlanFeature
    {
        return match ($ability) {
            'cancel', 'markFulfilment' => null,
            'sendPaymentLink' => PlanFeature::StripePayments,
            default => $this->feature(),
        };
    }

    /**
     * Determine whether the user can register a walk-in guest and book for
     * them at the desk (CP-2).
     */
    public function createAtDesk(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can make a card payment link for what a
     * booking still owes.
     */
    public function sendPaymentLink(User $user, Booking $booking): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can open a booking.
     */
    public function view(User $user, Booking $booking): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can record cash or a bank transfer against a
     * booking.
     */
    public function recordPayment(User $user, Booking $booking): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can mark by hand that the guest checked in,
     * was served, or never came.
     */
    public function markFulfilment(User $user, Booking $booking): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can list the agency's bookings.
     */
    public function viewAny(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can approve or reject a booking.
     */
    public function decide(User $user, Booking $booking): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can cancel a booking.
     */
    public function cancel(User $user, Booking $booking): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }
}
