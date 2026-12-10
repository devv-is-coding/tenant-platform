<?php

namespace App\Policies;

use App\Enums\ChatRequestStatus;
use App\Enums\PlanFeature;
use App\Enums\Role;
use App\Models\ChatRequest;
use App\Models\User;

/**
 * Chats with the agency's staff (CP-16): a customer asks, any active member
 * of staff takes it, and either side ends it.
 *
 * Asking and taking need the Chat feature and an agency that is not
 * read-only. Ending a chat needs neither, so a downgraded or paused agency
 * is never left with a chat nobody can close; reading is never gated.
 */
class ChatRequestPolicy extends AgencyPolicy
{
    protected function feature(): ?PlanFeature
    {
        return PlanFeature::Chat;
    }

    /**
     * Ending a chat is allowed whatever the agency's status and plan.
     *
     * @return list<string>
     */
    protected function securityAbilities(): array
    {
        return ['close', 'cancel'];
    }

    /**
     * Determine whether the user can see the agency's chats: its staff.
     */
    public function viewAny(User $user): bool
    {
        return $this->isStaffOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can see one chat: the agency's staff, or the customer who asked.
     */
    public function view(User $user, ChatRequest $chat): bool
    {
        return $this->isStaffOfCurrentAgency($user) || $this->isCustomerWhoAsked($user, $chat);
    }

    /**
     * Determine whether the user can ask to chat: a customer of this agency.
     */
    public function create(User $user): bool
    {
        return $this->isCustomerOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can take a chat nobody has taken yet: any active member of staff.
     */
    public function accept(User $user, ChatRequest $chat): bool
    {
        return $this->isStaffOfCurrentAgency($user)
            && $user->is_active
            && $chat->status === ChatRequestStatus::Waiting;
    }

    /**
     * Determine whether the user can end an open chat: the customer who
     * asked, the member of staff who took it, or a Manager or the Admin.
     */
    public function close(User $user, ChatRequest $chat): bool
    {
        if (! $chat->status->isOpen()) {
            return false;
        }

        return $this->isCustomerWhoAsked($user, $chat)
            || ($this->isStaffOfCurrentAgency($user) && $chat->accepted_by === $user->id)
            || $this->isDeciderOfCurrentAgency($user);
    }

    /**
     * Determine whether the user can withdraw a request: the customer who
     * asked, while nobody has taken it.
     */
    public function cancel(User $user, ChatRequest $chat): bool
    {
        return $this->isCustomerWhoAsked($user, $chat) && $chat->status === ChatRequestStatus::Waiting;
    }

    private function isCustomerOfCurrentAgency(User $user): bool
    {
        return $user->role === Role::Customer
            && tenancy()->initialized
            && $user->tenant_id === tenant('id');
    }

    private function isCustomerWhoAsked(User $user, ChatRequest $chat): bool
    {
        return $this->isCustomerOfCurrentAgency($user) && $chat->customer_id === $user->id;
    }
}
