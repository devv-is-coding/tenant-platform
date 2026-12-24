<?php

namespace Database\Seeders\Demo;

use App\Actions\Agency\SaveTeamMemberAction;
use App\Enums\Role;
use App\Models\Tenant;
use App\Models\User;

/**
 * Adds each agency's managers and staff, as its admin would on the Team page.
 * The admin itself came with the agency (TenantSeeder).
 */
class TenantEmployeeSeeder extends DemoAgencySeeder
{
    public function run(SaveTeamMemberAction $saveMember): void
    {
        $this->inEachDemoAgency(function (Tenant $tenant, array $agency) use ($saveMember): void {
            $admin = $this->team($tenant, Role::Admin)[0];

            // Onboarding does not ask for the first admin's number.
            if ($admin->contact_number === null) {
                $admin->update(['contact_number' => $agency['team'][0]['contact_number']]);
            }

            foreach (array_slice($agency['team'], 1) as $member) {
                $identity = DemoAgencies::identityOf($member['first_name'], $member['last_name'], $agency);

                if (User::withTrashed()->where('email', $identity['email'])->exists()) {
                    continue;
                }

                $role = $member['role'] === 'manager' ? Role::Manager : Role::Staff;
                $password = DemoAgencies::passwordFor($role);

                $this->as($admin, $this->daysFromToday(-self::OPENED_DAYS_AGO, 13), fn (): User => $saveMember->create($tenant, [
                    ...$identity,
                    'first_name' => $member['first_name'],
                    'last_name' => $member['last_name'],
                    'contact_number' => $member['contact_number'],
                    'role' => $role->value,
                    'password' => $password,
                    'password_confirmation' => $password,
                ]));
            }
        });
    }
}
