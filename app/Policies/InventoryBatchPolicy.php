<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\User;

/**
 * Stock (TS-2): every member of the agency's staff reads an option's stock
 * and its availability calendar, and adds to or takes from it with a batch.
 *
 * Adding a batch needs Inventory; the calendar stays readable on every tier.
 * AgencyPolicy refuses a batch while the agency is read-only. A batch is
 * never changed once written: a mistake gets a correcting batch.
 */
class InventoryBatchPolicy extends AgencyPolicy
{
    /**
     * Get the plan feature stock belongs to.
     */
    protected function feature(): ?PlanFeature
    {
        return PlanFeature::Inventory;
    }

    /**
     * Determine whether the user can see an option's stock and availability.
     */
    public function viewAny(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can add a batch to an option's stock.
     */
    public function create(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }
}
