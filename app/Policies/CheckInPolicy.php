<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\User;

/**
 * QR check-in at the agency (TS-5): any of its staff scans a guest's booking
 * code at a hotel desk, and a tour guide shows each stop's rotating code for
 * guests to scan.
 *
 * Both need QrCheckIn, which the pages' route middleware checks too;
 * Livewire's update requests skip that middleware, so the policy is what
 * holds there. AgencyPolicy refuses both while the agency is read-only.
 * Checking a guest in by hand (TS-4) needs neither: it is how an agency
 * without QR check-in finishes a booking.
 */
class CheckInPolicy extends AgencyPolicy
{
    /**
     * Get the plan feature QR check-in belongs to.
     */
    protected function feature(): ?PlanFeature
    {
        return PlanFeature::QrCheckIn;
    }

    /**
     * Determine whether the user can check a guest in by scanning their
     * booking code.
     */
    public function scan(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can show a tour stop's rotating code.
     */
    public function showStopCodes(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }
}
