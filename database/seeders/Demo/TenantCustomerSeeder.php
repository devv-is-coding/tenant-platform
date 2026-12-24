<?php

namespace Database\Seeders\Demo;

use App\Enums\Role;
use App\Events\CustomerRegistered;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Date;

/**
 * Signs up each agency's fifteen customers, over the weeks since it opened.
 *
 * The same account a sign-up in the app makes (CustomerAccountSync), minus
 * the one step that leaves this database: creating their Firebase user. The
 * app makes that by itself the first time each of them signs in, so seeding
 * never touches the Firebase project.
 */
class TenantCustomerSeeder extends DemoAgencySeeder
{
    public function run(): void
    {
        $this->inEachDemoAgency(function (Tenant $tenant, array $agency): void {
            foreach ($agency['customers'] as $index => [$firstName, $lastName]) {
                $identity = DemoAgencies::identityOf($firstName, $lastName);

                if (User::withTrashed()->where('email', $identity['email'])->exists()) {
                    continue;
                }

                Date::withTestNow($this->daysFromToday(-self::LISTED_DAYS_AGO + $index, 15), function () use ($tenant, $agency, $identity, $firstName, $lastName, $index): void {
                    $customer = User::create([
                        ...$identity,
                        'password' => DemoAgencies::passwordFor(Role::Customer),
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        // The team's number block, from 101 up: 0900 numbers no network has issued.
                        'contact_number' => mb_substr($agency['team'][0]['contact_number'], 0, -3).(101 + $index),
                        'role' => Role::Customer,
                        'tenant_id' => $tenant->id,
                        'is_active' => true,
                    ]);

                    $customer->forceFill(['email_verified_at' => now()])->save();

                    CustomerRegistered::dispatch($customer);
                });
            }
        });
    }
}
