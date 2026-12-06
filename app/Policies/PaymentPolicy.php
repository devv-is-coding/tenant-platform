<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\User;

/**
 * The agency's payments as a whole (CP-11): its Managers and its Admin see
 * every payment taken and the money totals, and ask Stripe for card payments
 * whose webhook never arrived. Staff see a booking's own payments on its page
 * (BookingPolicy), not the agency's money.
 *
 * Neither is plan-gated: reading the agency's records never is, and money
 * Stripe already took is recorded on any tier, as the webhook does.
 * AgencyPolicy refuses the sync while the agency is read-only.
 */
class PaymentPolicy extends AgencyPolicy
{
    /**
     * Get the plan feature payments belong to: none.
     */
    protected function feature(): ?PlanFeature
    {
        return null;
    }

    /**
     * Determine whether the user can list the agency's payments and its money
     * totals.
     */
    public function viewAny(User $user): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can ask Stripe for card payments the agency
     * has not recorded (StripePaymentSync).
     */
    public function sync(User $user): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }
}
