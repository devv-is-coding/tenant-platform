<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\CustomerTransfer;
use App\Models\User;

/**
 * Customer transfers (TM-5): the agency's Managers and its Admin see the
 * requests of its customers to move to another agency, and release or
 * decline them. Staff never decide, and no agency decides another's.
 *
 * Never plan-gated: leaving is a customer's right (SA-16). AgencyPolicy still
 * refuses a decision while the agency is read-only; a closed agency's
 * customers are released by the super admin instead (TenantPolicy).
 */
class CustomerTransferPolicy extends AgencyPolicy
{
    /**
     * Transfers belong to no plan feature.
     */
    protected function feature(): ?PlanFeature
    {
        return null;
    }

    /**
     * Determine whether the user can list the requests to leave the agency.
     */
    public function viewAny(User $user): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can release or decline a request to leave the
     * agency.
     */
    public function decide(User $user, CustomerTransfer $transfer): bool
    {
        return $this->isDeciderOfCurrentAgency($user)
            && $transfer->from_tenant_id === tenant('id');
    }

    /**
     * Determine whether the user can see and withdraw a request: the customer
     * who asked, from the app of the agency they asked to move to (CU-3).
     */
    public function view(User $user, CustomerTransfer $transfer): bool
    {
        return $transfer->user_id === $user->id
            && $transfer->to_tenant_id === tenant('id');
    }
}
