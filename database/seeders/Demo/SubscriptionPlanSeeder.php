<?php

namespace Database\Seeders\Demo;

use App\Actions\Subscriptions\SaveSubscriptionPlanAction;
use App\Enums\BillingInterval;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Put the three plans on sale, each billed yearly at ten months' price.
     *
     * What a plan unlocks is its tier's, from PlanFeature's defaults, which
     * the super admin can move on the Plans page. Run SuperAdminSeeder first.
     */
    public function run(SaveSubscriptionPlanAction $savePlan): void
    {
        $superAdmin = User::query()->where('role', Role::SuperAdmin)->orderBy('id')->firstOrFail();

        $yearlyPrices = [
            [PlanTier::Basic, '18000'],
            [PlanTier::Advanced, '25000'],
            [PlanTier::Pro, '35000'],
        ];

        foreach ($yearlyPrices as [$tier, $amount]) {
            if (SubscriptionPlan::query()->where('name', $tier->name)->exists()) {
                continue;
            }

            $savePlan->handle($superAdmin, [
                'name' => $tier->name,
                'tier' => $tier->value,
                'amount' => $amount,
                'interval' => BillingInterval::Annual->value,
            ]);
        }
    }
}
