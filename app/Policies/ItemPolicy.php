<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Models\Item;
use App\Models\User;

/**
 * The catalog (TS-1) and the listing approval workflow (TM-1): any of the
 * agency's staff writes listings and sends them for approval; its Managers
 * and its Admin (who can do everything a manager can) approve, reject,
 * publish and unpublish. Staff never decide, so nobody on staff can approve
 * their own listing; a manager may approve a listing they wrote themselves.
 *
 * A listing is edited only while it is a draft or was rejected
 * (ItemStatus::isEditable()), so nothing reaches customers unapproved; its
 * stops, options and gallery follow the listing. Placing its stops on the
 * map (TS-3) is not a sales term, so it works whatever the status.
 *
 * Every step needs Catalog, except the map, which needs ItineraryMap; and
 * AgencyPolicy refuses them all while the agency is read-only. Reading the
 * catalog is never gated.
 */
class ItemPolicy extends AgencyPolicy
{
    /**
     * Get the plan feature listings belong to.
     */
    protected function feature(): ?PlanFeature
    {
        return PlanFeature::Catalog;
    }

    /**
     * Get the plan feature one ability needs: the map needs ItineraryMap.
     */
    protected function featureFor(string $ability): ?PlanFeature
    {
        return $ability === 'mapStops' ? PlanFeature::ItineraryMap : $this->feature();
    }

    /**
     * Get the abilities that only read: the approval queue is one.
     *
     * @return list<string>
     */
    protected function readAbilities(): array
    {
        return [...parent::readAbilities(), 'viewApprovalQueue'];
    }

    /**
     * Determine whether the user can list the agency's listings.
     */
    public function viewAny(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can open the listings waiting for a
     * decision or for publishing.
     */
    public function viewApprovalQueue(User $user): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can write a new listing.
     */
    public function create(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can change a listing, its stops, options and
     * gallery: only a draft or a rejected one.
     */
    public function update(User $user, Item $item): bool
    {
        return $this->isStaffOfCurrentAgency($user) && $item->item_status->isEditable();
    }

    /**
     * Determine whether the user can delete a listing, whatever its status
     * (CP-5, as in the capstone).
     */
    public function delete(User $user, Item $item): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can place a tour's stops on the map.
     */
    public function mapStops(User $user, Item $item): bool
    {
        return $this->isStaffOfCurrentAgency($user) && $item->item_type->allowsItinerary();
    }

    /**
     * Determine whether the user can send a listing for approval.
     */
    public function submit(User $user, Item $item): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can take a listing they wrote back from
     * waiting for approval, to change it (UX-7). Only its writer can.
     */
    public function recall(User $user, Item $item): bool
    {
        return $this->isStaffOfCurrentAgency($user) && $item->created_by === $user->id;
    }

    /**
     * Determine whether the user can approve or reject a listing.
     */
    public function decide(User $user, Item $item): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can publish an approved listing, or take a
     * published one back off sale.
     */
    public function publish(User $user, Item $item): bool
    {
        return $this->isDeciderOfCurrentAgency($user);
    }
}
