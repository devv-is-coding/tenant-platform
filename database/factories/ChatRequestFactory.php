<?php

namespace Database\Factories;

use App\Enums\ChatRequestStatus;
use App\Enums\Role;
use App\Models\ChatRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Chat requests live in an agency's own database: create them inside
 * tenancy. A factory chat skips the actions' checks and writes nothing to
 * Firestore; go through RequestChatAction and its siblings for both.
 *
 * @extends Factory<ChatRequest>
 */
class ChatRequestFactory extends Factory
{
    /**
     * A new customer of the current agency, waiting for someone to take their chat.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => fn (): int => User::factory()->role(Role::Customer)->create(['tenant_id' => tenant()?->getTenantKey()])->id,
            'open_for_customer_id' => fn (array $attributes): int => $attributes['customer_id'],
            'opening_message' => 'Is the island hopping tour still on this Saturday?',
            'status' => ChatRequestStatus::Waiting,
        ];
    }

    /**
     * A chat the member of staff has taken.
     */
    public function acceptedBy(User $staff): static
    {
        return $this->state(fn (): array => [
            'status' => ChatRequestStatus::Active,
            'accepted_by' => $staff->id,
            'accepted_at' => now(),
        ]);
    }

    /**
     * A chat that has ended, its open slot freed.
     */
    public function closed(): static
    {
        return $this->state(fn (): array => [
            'status' => ChatRequestStatus::Closed,
            'open_for_customer_id' => null,
            'closed_at' => now(),
        ]);
    }

    /**
     * A request the customer withdrew before anyone took it.
     */
    public function cancelled(): static
    {
        return $this->state(fn (): array => [
            'status' => ChatRequestStatus::Cancelled,
            'open_for_customer_id' => null,
            'closed_at' => now(),
        ]);
    }
}
