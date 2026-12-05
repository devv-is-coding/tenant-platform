<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\Review;
use App\Models\User;

/**
 * Review moderation (TM-4): the agency's staff, its Managers and its Admin
 * see its customers' reviews, hide one, show a hidden one again, and feature
 * or stop featuring one. Staff moderate too, as in the capstone (CP-4).
 *
 * Showing a review and featuring one need Reviews. Hiding a review and taking
 * it off the featured spot are never gated, so a downgraded agency can still
 * take down an abusive review. AgencyPolicy refuses all of them while the
 * agency is read-only.
 *
 * The abilities end in "Review" because AgencyPolicy::feature() already names
 * the plan feature.
 */
class ReviewPolicy extends AgencyPolicy
{
    /**
     * Get the plan feature reviews belong to.
     */
    protected function feature(): ?PlanFeature
    {
        return PlanFeature::Reviews;
    }

    /**
     * Get the plan feature one ability needs: taking a review down needs none.
     */
    protected function featureFor(string $ability): ?PlanFeature
    {
        return match ($ability) {
            'hideReview', 'unfeatureReview' => null,
            default => $this->feature(),
        };
    }

    /**
     * Determine whether the user can list the agency's reviews.
     */
    public function viewAny(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can show a hidden review again.
     */
    public function showReview(User $user, Review $review): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can hide a review from customers and the
     * rating.
     */
    public function hideReview(User $user, Review $review): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can feature a review on its item's page.
     */
    public function featureReview(User $user, Review $review): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can stop featuring a review.
     */
    public function unfeatureReview(User $user, Review $review): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }
}
