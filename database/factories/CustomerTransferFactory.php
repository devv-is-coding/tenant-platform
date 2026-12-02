<?php

namespace Database\Factories;

use App\Enums\CustomerTransferStatus;
use App\Enums\Role;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerTransfer>
 */
class CustomerTransferFactory extends Factory
{
    /**
     * A pending request, from a customer of one agency, to move to another.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'from_tenant_id' => Tenant::factory(),
            'to_tenant_id' => Tenant::factory(),
            'user_id' => fn (array $attributes): int => User::factory()->role(Role::Customer)->create([
                'tenant_id' => $attributes['from_tenant_id'],
            ])->id,
            'pending_for_user_id' => fn (array $attributes): mixed => $attributes['user_id'],
            'status' => CustomerTransferStatus::Pending,
            'requested_at' => now(),
        ];
    }

    /**
     * Indicate that the old agency released the customer.
     */
    public function released(): static
    {
        return $this->state(fn () => [
            'pending_for_user_id' => null,
            'status' => CustomerTransferStatus::Released,
            'decided_at' => now(),
        ]);
    }

    /**
     * Indicate that the old agency declined the request.
     */
    public function declined(): static
    {
        return $this->state(fn () => [
            'pending_for_user_id' => null,
            'status' => CustomerTransferStatus::Declined,
            'decided_at' => now(),
            'decline_reason' => fake()->sentence(),
        ]);
    }
}
